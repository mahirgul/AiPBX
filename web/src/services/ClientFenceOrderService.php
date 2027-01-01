<?php

declare(strict_types=1);

require_once __DIR__ . '/ExtensionService.php';
require_once __DIR__ . '/MobilePairingService.php';
require_once __DIR__ . '/RegistrationService.php';
require_once dirname(__DIR__) . '/pending_sync.php';
require_once dirname(__DIR__) . '/sip_helper.php';
require_once dirname(__DIR__) . '/asterisk_helper.php';
require_once dirname(__DIR__) . '/core/PluginManager.php';
require_once dirname(__DIR__) . '/sync/SyncExtensions.php';

final class ClientFenceLiveSipException extends DomainException
{
    public function __construct(public readonly array $order)
    {
        parent::__construct('The order was disabled in the PBX database, but live SIP deactivation could not be confirmed. Retry the same order operation.', 503);
    }
}

final class ClientFenceOrderService
{
    public static function process(int $tokenId, int $orderId, string $action, string $csrf, ?Closure $removeLiveSip = null): array
    {
        if ($action === 'status') {
            return self::status($tokenId, $orderId);
        }

        $provider = PluginManager::configurationProvider('clientfence_sip_orders');
        if ($provider !== null && !$provider['enabled'] && in_array($action, ['activate', 'resume', 'pairing'], true)) {
            throw new DomainException('ClientFence provisioning is disabled on this PBX.', 503);
        }
        $db = getDB();
        $lock = 'aipbx_clientfence_' . substr(hash('sha256', DB_NAME), 0, 24);
        if ((int) DBHelper::fetchColumn('SELECT GET_LOCK(?, 5)', [$lock]) !== 1) {
            throw new DomainException('Provisioning is busy. Retry this order.', 503);
        }

        $pendingBefore = $_SESSION['pending_sync_marked'] ?? null;
        try {
            $db->beginTransaction();
            $mapping = DBHelper::fetchOne(
                'SELECT user_id, extension, state, live_sip_deactivation FROM sys_clientfence_orders WHERE token_id = ? AND order_id = ?',
                [$tokenId, $orderId]
            );
            if (!$mapping && in_array($action, ['cancel', 'delete'], true)) {
                $mapping = ['user_id' => null, 'extension' => null, 'state' => 'cancelled'];
                DBHelper::insert('sys_clientfence_orders', ['token_id' => $tokenId, 'order_id' => $orderId] + $mapping);
            }
            if (!$mapping && $action !== 'activate') {
                throw new DomainException('No SIP account has been provisioned for this order.', 404);
            }
            if (!$mapping) {
                $mapping = self::allocate($orderId, $csrf, $provider['settings'] ?? []);
                DBHelper::insert('sys_clientfence_orders', ['token_id' => $tokenId, 'order_id' => $orderId] + $mapping);
            } elseif ($mapping['user_id'] === null && $action === 'resume') {
                $mapping = self::allocate($orderId, $csrf, $provider['settings'] ?? []);
                $db->prepare('UPDATE sys_clientfence_orders SET user_id = ?, extension = ?, state = ?, live_sip_deactivation = NULL WHERE token_id = ? AND order_id = ?')
                    ->execute([$mapping['user_id'], $mapping['extension'], $mapping['state'], $tokenId, $orderId]);
            }
            if ($mapping['user_id'] === null) {
                if (in_array($action, ['activate', 'pairing'], true)) {
                    throw new DomainException('This SIP service is not active. Resume the order to enable it again.', 409);
                }
                $db->commit();
                return [
                    'extension' => null, 'state' => 'cancelled', 'enabled' => false, 'pending_apply' => false,
                    'live_sip_deactivation' => $mapping['live_sip_deactivation'] ?? 'not_required',
                ];
            }
            $account = self::ownedAccount($mapping);
            $result = self::applyAction($tokenId, $orderId, $action, $mapping, $account);
            $deactivating = in_array($action, ['suspend', 'cancel', 'delete'], true);
            if ($deactivating) {
                self::setLiveSipStatus($tokenId, $orderId, 'pending');
            } elseif ($action === 'resume') {
                self::setLiveSipStatus($tokenId, $orderId, null);
            }
            $db->commit();

            if ($deactivating) {
                try {
                    ($removeLiveSip ?? removeLiveSipExtension(...))((string) $mapping['extension']);
                } catch (Throwable $e) {
                    error_log('ClientFence SIP deactivation: ' . $e->getMessage());
                    self::setLiveSipStatus($tokenId, $orderId, 'unconfirmed');
                    throw new ClientFenceLiveSipException($result + ['live_sip_deactivation' => 'unconfirmed']);
                }
                self::setLiveSipStatus($tokenId, $orderId, 'confirmed');
                $result['live_sip_deactivation'] = 'confirmed';
            }
            if ($action === 'delete') {
                self::releaseExtension($tokenId, $orderId, $mapping, $csrf);
                $result['extension'] = null;
            }
            return $result;
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        } finally {
            if ($pendingBefore === null) {
                unset($_SESSION['pending_sync_marked']);
            } else {
                $_SESSION['pending_sync_marked'] = $pendingBefore;
            }
            DBHelper::fetchColumn('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    private static function status(int $tokenId, int $orderId): array
    {
        $row = DBHelper::fetchOne(
            "SELECT o.extension, o.state, o.user_id, o.live_sip_deactivation, u.is_active,
                    EXISTS (SELECT 1 FROM sys_pending_sync p
                            WHERE p.domain = 'extensions' AND p.entity_type = 'extension' AND p.entity_id = BINARY o.extension) AS pending_apply
             FROM sys_clientfence_orders o
             LEFT JOIN sys_users u ON u.id = o.user_id AND u.extension = BINARY o.extension
               AND u.role = 'user' AND u.is_device = 0 AND u.extension_type = 'sip'
               AND NOT EXISTS (SELECT 1 FROM sys_users other WHERE other.extension = BINARY o.extension AND other.id <> u.id)
             WHERE o.token_id = ? AND o.order_id = ?",
            [$tokenId, $orderId]
        );
        if (!$row) {
            throw new DomainException('No SIP account has been provisioned for this order.', 404);
        }
        if ($row['user_id'] !== null && $row['is_active'] === null) {
            throw new DomainException('The linked account was changed in AiPBX. Ask the PBX administrator to review the order.', 409);
        }
        return [
            'extension' => $row['extension'],
            'state' => $row['state'],
            'enabled' => (bool) $row['is_active'],
            'pending_apply' => (bool) $row['pending_apply'],
            'live_sip_deactivation' => $row['live_sip_deactivation'] ?? ($row['user_id'] === null ? 'not_required' : null),
        ];
    }

    private static function setLiveSipStatus(int $tokenId, int $orderId, ?string $status): void
    {
        getDB()->prepare('UPDATE sys_clientfence_orders SET live_sip_deactivation = ? WHERE token_id = ? AND order_id = ?')
            ->execute([$status, $tokenId, $orderId]);
    }

    private static function settings(array $plugin): array
    {
        $settings = [];
        foreach (['extension_start', 'extension_end', 'permission_group', 'outbound_group'] as $key) {
            $settings[$key] = $plugin[$key] ?? '';
        }
        if (array_filter($settings, static fn($value): bool => trim((string) $value) !== '') !== []) {
            return $settings;
        }
        foreach ($settings as $key => $_) {
            $settings[$key] = getSystemSetting('clientfence_' . $key, portalEnv('AIPBX_CLIENTFENCE_' . strtoupper($key)));
        }
        return $settings;
    }

    /** @return array{int, int, int, int} */
    public static function validateSettings(array $settings): array
    {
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

        return [$start, $end, $group, $outbound];
    }

    private static function allocate(int $orderId, string $csrf, array $pluginSettings): array
    {
        [$start, $end, $group, $outbound] = self::validateSettings(self::settings($pluginSettings));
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
        ], true);
        if (empty($result['success'])) {
            throw new DomainException('The PBX could not reserve a SIP extension for this order.', 409);
        }

        $userId = (int) DBHelper::fetchColumn(
            "SELECT id FROM sys_users WHERE extension = ? AND COALESCE(extension_type, 'sip') = 'sip' LIMIT 1",
            [$extension]
        );
        if ($userId <= 0) {
            throw new DomainException('The PBX could not verify the reserved SIP extension.', 500);
        }

        return ['user_id' => $userId, 'extension' => $extension, 'state' => 'active'];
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
            // Revoke prior unused QR pairing tokens for this account before issuing a fresh link.
            getDB()->prepare('DELETE FROM sys_user_qr_tokens WHERE user_id = ? AND used_at IS NULL')
                ->execute([(int) $account['id']]);
            $pairing = MobilePairingService::issueForUserId((int) $account['id']);
            if (!$pairing['success']) {
                throw new DomainException((string) ($pairing['error'] ?? 'Mobile pairing is unavailable.'), $pairing['status']);
            }
            return $pairing['data'] ?? [];
        }

        $state = match ($action) {
            'suspend' => $mapping['state'] === 'cancelled' ? 'cancelled' : 'suspended',
            'resume' => 'active',
            'cancel', 'delete' => 'cancelled',
            default => $mapping['state'],
        };
        $active = (bool) $account['is_active'];
        if ($action === 'activate' && ($state !== 'active' || !$active)) {
            throw new DomainException('This SIP service is not active. Resume the order to enable it again.', 409);
        }
        if (in_array($action, ['resume', 'suspend', 'cancel', 'delete'], true)) {
            $newActive = $state === 'active';
            if ($active !== $newActive || $state !== $mapping['state']) {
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

    private static function releaseExtension(int $tokenId, int $orderId, array $mapping, string $csrf): void
    {
        $extension = (string) $mapping['extension'];
        $registrar = AsteriskHelper::execCLI('database show registrar', true);
        if (!$registrar['success']) {
            throw new DomainException('The SIP registration state is unavailable. Retry the deletion.', 503);
        }
        $contacts = RegistrationService::parseRegistrar($registrar['output']);
        foreach ([$extension, $extension . '-sip', $extension . '-webrtc', $extension . '-mob-webrtc'] as $aor) {
            foreach ($contacts[$aor] ?? [] as $contact) {
                if ($contact['expires'] <= 0 || $contact['expires'] > time()) {
                    throw new DomainException('Wait for the old SIP registrations to expire, then retry deletion.', 409);
                }
            }
        }

        $db = getDB();
        $db->beginTransaction();
        $account = self::ownedAccount($mapping);
        if (!empty($account['is_active'])) {
            throw new DomainException('The extension was re-enabled. Retry deletion after reviewing it.', 409);
        }
        $result = ExtensionService::removeExtension((int) $mapping['user_id'], $csrf);
        if (empty($result['success'])) {
            throw new DomainException('AiPBX could not release the SIP extension. Retry deletion.', 503);
        }
        $db->prepare('UPDATE sys_clientfence_orders SET user_id = NULL, extension = NULL WHERE token_id = ? AND order_id = ?')
            ->execute([$tokenId, $orderId]);
        $db->commit();
    }

    private static function setActive(int $userId, string $extension, bool $active): void
    {
        $secret = bin2hex(random_bytes(24));
        getDB()->prepare('UPDATE sys_users SET is_active = ?, sip_password = ?, token_epoch = token_epoch + 1 WHERE id = ?')
            ->execute([(int) $active, $secret, $userId]);
        SIPHelper::setSettings($extension, ['secret' => $secret]);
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
