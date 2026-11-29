<?php

declare(strict_types=1);

require_once __DIR__ . '/ExtensionService.php';
require_once __DIR__ . '/MobilePairingService.php';
require_once dirname(__DIR__) . '/asterisk_sync.php';
require_once dirname(__DIR__) . '/core/PluginManager.php';

final class ClientFenceOrderService
{
    public static function process(int $tokenId, int $orderId, string $action, string $csrf): array
    {
        $db = getDB();
        $lock = 'aipbx_clientfence_' . substr(hash('sha256', DB_NAME), 0, 24);
        if ((int) DBHelper::fetchColumn('SELECT GET_LOCK(?, 5)', [$lock]) !== 1) {
            throw new DomainException('Provisioning is busy. Retry this order.', 503);
        }

        $pendingBefore = $_SESSION['pending_sync_marked'] ?? null;
        try {
            $db->beginTransaction();
            $mapping = DBHelper::fetchOne(
                'SELECT user_id, extension, state FROM sys_clientfence_orders WHERE token_id = ? AND order_id = ?',
                [$tokenId, $orderId]
            );
            if (!$mapping && $action === 'cancel') {
                $mapping = ['user_id' => null, 'extension' => null, 'state' => 'cancelled'];
                DBHelper::insert('sys_clientfence_orders', ['token_id' => $tokenId, 'order_id' => $orderId] + $mapping);
            }
            if (!$mapping && $action !== 'activate') {
                throw new DomainException('No SIP account has been provisioned for this order.', 404);
            }
            if (!$mapping) {
                $mapping = self::allocate($orderId, $csrf);
                DBHelper::insert('sys_clientfence_orders', ['token_id' => $tokenId, 'order_id' => $orderId] + $mapping);
            } elseif ($mapping['user_id'] === null && $action === 'resume') {
                $mapping = self::allocate($orderId, $csrf);
                $db->prepare('UPDATE sys_clientfence_orders SET user_id = ?, extension = ?, state = ? WHERE token_id = ? AND order_id = ?')
                    ->execute([$mapping['user_id'], $mapping['extension'], $mapping['state'], $tokenId, $orderId]);
            }
            if ($mapping['user_id'] === null) {
                if ($action === 'pairing') {
                    throw new DomainException('This SIP service is not active.', 409);
                }
                $db->commit();
                return ['extension' => null, 'state' => 'cancelled', 'enabled' => false, 'pending_apply' => false];
            }
            $account = self::ownedAccount($mapping);
            $result = self::applyAction($tokenId, $orderId, $action, $mapping, $account);
            $db->commit();
            return $result;
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($pendingBefore === null) {
                unset($_SESSION['pending_sync_marked']);
            } else {
                $_SESSION['pending_sync_marked'] = $pendingBefore;
            }
            throw $e;
        } finally {
            DBHelper::fetchColumn('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    private static function settings(): array
    {
        if (PluginManager::isEnabled('clientfence-orders')) {
            return PluginManager::getAllSettings('clientfence-orders');
        }
        return [
            'extension_start' => portalEnv('AIPBX_CLIENTFENCE_EXTENSION_START'),
            'extension_end' => portalEnv('AIPBX_CLIENTFENCE_EXTENSION_END'),
            'permission_group' => portalEnv('AIPBX_CLIENTFENCE_PERMISSION_GROUP'),
            'outbound_group' => portalEnv('AIPBX_CLIENTFENCE_OUTBOUND_GROUP'),
        ];
    }

    private static function allocate(int $orderId, string $csrf): array
    {
        $settings = self::settings();
        $bounds = ['options' => ['min_range' => 100, 'max_range' => 999999]];
        $start = filter_var($settings['extension_start'] ?? '', FILTER_VALIDATE_INT, $bounds);
        $end = filter_var($settings['extension_end'] ?? '', FILTER_VALIDATE_INT, $bounds);
        if ($start === false || $end === false || $end < $start || $end - $start >= 1000) {
            throw new DomainException('ClientFence provisioning is not configured on this PBX.', 503);
        }

        $group = filter_var($settings['permission_group'] ?? '', FILTER_VALIDATE_INT);
        $outbound = filter_var($settings['outbound_group'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 99]]);
        if ($group === false || $group <= 1 || $outbound === false
            || !DBHelper::fetchColumn("SELECT id FROM pbx_permission_groups WHERE id = ? AND is_active = 1 AND default_action = 'deny'", [$group])) {
            throw new DomainException('Set an active default-deny calling permission group and an outbound route group on the PBX.', 503);
        }

        $reservations = getDB()->prepare('SELECT extension FROM sys_clientfence_orders WHERE CAST(extension AS UNSIGNED) BETWEEN ? AND ?');
        $reservations->execute([$start, $end]);
        $reserved = array_fill_keys(array_map('intval', $reservations->fetchAll(PDO::FETCH_COLUMN)), true);
        $extension = null;
        for ($number = $start; $number <= $end; $number++) {
            $candidate = (string) $number;
            if (!isset($reserved[$number]) && internalNumberOwner($candidate) === null) {
                $extension = $candidate;
                break;
            }
        }
        if ($extension === null) {
            throw new DomainException('The configured ClientFence extension range is full.', 409);
        }

        $result = ExtensionService::saveExtension([
            'csrf_token' => $csrf,
            'extension' => $extension,
            'full_name' => "ClientFence order {$orderId}",
            'sip_password' => bin2hex(random_bytes(24)),
            'permission_group_id' => $group,
            'outbound_group' => $outbound,
            'is_active' => 1,
            'is_device' => 0,
            'voicemail_enabled' => 0,
        ]);
        if (empty($result['success'])) {
            throw new DomainException('The PBX could not reserve a SIP extension for this order.', 409);
        }

        return ['user_id' => DBHelper::lastSavedId(), 'extension' => $extension, 'state' => 'active'];
    }

    private static function ownedAccount(array $mapping): array
    {
        $account = DBHelper::fetchOne(
            'SELECT id, extension, role, is_active, is_device, extension_type FROM sys_users WHERE id = ? FOR UPDATE',
            [$mapping['user_id']]
        );
        $conflict = DBHelper::fetchColumn('SELECT id FROM sys_users WHERE extension = ? AND id <> ? LIMIT 1 FOR UPDATE', [$mapping['extension'], $mapping['user_id']]);
        if (!$account || $conflict || $account['extension'] !== $mapping['extension'] || $account['role'] !== 'user' || $account['is_device'] || $account['extension_type'] !== 'sip') {
            throw new DomainException('The linked account was changed in AiPBX. Ask the PBX administrator to review the order.', 409);
        }
        return $account;
    }

    private static function applyAction(int $tokenId, int $orderId, string $action, array $mapping, array $account): array
    {
        if ($action === 'pairing') {
            if ($mapping['state'] !== 'active' || !$account['is_active']) {
                throw new DomainException('This SIP service is not active.', 409);
            }
            $pairing = MobilePairingService::issueForUserId((int) $account['id']);
            if (!$pairing['success']) {
                throw new DomainException((string) ($pairing['error'] ?? 'Mobile pairing is unavailable.'), $pairing['status']);
            }
            return $pairing['data'] ?? [];
        }

        $state = match ($action) {
            'suspend' => $mapping['state'] === 'cancelled' ? 'cancelled' : 'suspended',
            'resume' => 'active',
            'cancel' => 'cancelled',
            default => $mapping['state'],
        };
        $active = (bool) $account['is_active'];
        if (in_array($action, ['resume', 'suspend', 'cancel'], true)) {
            $newActive = $state === 'active';
            if ($active !== $newActive) {
                self::setActive((int) $account['id'], (string) $account['extension'], $newActive);
                $active = $newActive;
            }
            if ($state !== $mapping['state']) {
                getDB()->prepare('UPDATE sys_clientfence_orders SET state = ? WHERE token_id = ? AND order_id = ?')
                    ->execute([$state, $tokenId, $orderId]);
            }
        }
        $pending = DBHelper::fetchColumn(
            "SELECT 1 FROM sys_pending_sync WHERE domain = 'extensions' AND entity_type = 'extension' AND entity_id = ? LIMIT 1",
            [$mapping['extension']]
        );
        return ['extension' => $mapping['extension'], 'state' => $state, 'enabled' => $active, 'pending_apply' => (bool) $pending];
    }

    private static function setActive(int $userId, string $extension, bool $active): void
    {
        getDB()->prepare('UPDATE sys_users SET is_active = ?, token_epoch = token_epoch + 1 WHERE id = ?')
            ->execute([(int) $active, $userId]);
        if (!$active) {
            getDB()->prepare('DELETE FROM sys_user_qr_tokens WHERE user_id = ? AND used_at IS NULL')->execute([$userId]);
        }
        $label = 'ClientFence SIP extension ' . $extension;
        $actor = $_SESSION['user_id'] ?? null;
        markPendingSync('extensions', 'extension', $extension, $label, 'update', $actor);
        markPendingSync('general_dialplan', 'general_dialplan', 'dialplan', $label, 'update', $actor);
        markPendingSync('ivrs', 'ivrs', 'all', $label, 'update', $actor);
        markPendingSync('voicemail', 'voicemail', 'all', $label, 'update', $actor);
        markPendingSync('permissions', 'permissions', 'all', $label, 'update', $actor);
    }
}
