<?php

declare(strict_types=1);

require_once __DIR__ . '/PbxMcpOAuth.php';
require_once dirname(__DIR__, 2) . '/web/src/asterisk_sync.php';
require_once dirname(__DIR__, 2) . '/web/src/repositories/MyPhoneRepository.php';

final class PbxMcpProposals
{
    public const TOOL = 'propose_extension_dnd';
    public const DESCRIPTOR = [
        'name' => self::TOOL,
        'description' => 'Request a Do Not Disturb change for an internal SIP extension. The PBX write policy determines whether it requires approval or runs automatically.',
        'inputSchema' => [
            'type' => 'object', 'properties' => ['extension' => ['type' => 'string', 'pattern' => '^[0-9]{2,10}$'], 'enabled' => ['type' => 'boolean']],
            'required' => ['extension', 'enabled'], 'additionalProperties' => false,
        ],
        'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false],
    ];
    public const STATUS_TOOL = 'dnd_proposal_status';
    public const STATUS_DESCRIPTOR = [
        'name' => self::STATUS_TOOL,
        'description' => 'Check the approval, saved DND value and Asterisk synchronization of your proposal.',
        'inputSchema' => ['type' => 'object', 'properties' => [
            'proposal_id' => ['type' => 'string', 'pattern' => '^[0-9a-f]{32}$'],
        ], 'required' => ['proposal_id'], 'additionalProperties' => false],
        'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
    ];
    private const SLUG = 'pbx-mcp';
    private const COLLECTION = 'proposals';
    private const TTL = 900;
    public const MODES = ['disabled', 'approval', 'automatic'];

    public static function enabled(): bool
    {
        return self::mode() !== 'disabled';
    }

    public static function mode(): string
    {
        $fallback = PluginManager::getSetting(self::SLUG, 'allow_dnd_proposals', '0') === '1' ? 'approval' : 'disabled';
        $mode = PluginManager::getSetting(self::SLUG, 'write_mode', $fallback);
        return in_array($mode, self::MODES, true) ? $mode : 'disabled';
    }

    public static function pending(): array
    {
        $now = time();
        return array_filter(PluginManager::kvList(self::SLUG, self::COLLECTION, 500), static fn(array $row): bool =>
            is_array($row['value']) && ($row['value']['state'] ?? '') === 'pending' && ($row['value']['expires'] ?? 0) > $now);
    }

    public static function submit(array $args, array $principal): array
    {
        $extension = $args['extension'] ?? null;
        $enabled = $args['enabled'] ?? null;
        $requester = (int) $principal['user_id'];
        if (!is_string($extension) || !preg_match('/^[0-9]{2,10}$/D', $extension) || !is_bool($enabled) || count($args) !== 2) {
            throw new InvalidArgumentException('An internal extension and a boolean enabled value are required');
        }
        if (!self::enabled() || !$principal['propose'] || !PbxMcpOAuth::isActiveAdmin($requester)) {
            throw new InvalidArgumentException('Change proposals are unavailable');
        }
        require_once __DIR__ . '/PbxMcpCallControl.php';
        PbxMcpCallControl::assertExtensionAllowed($extension, is_array($principal['scopes'] ?? null) ? $principal['scopes'] : [], 'dnd_allowed_extensions');
        $row = DBHelper::fetchOne(
            "SELECT id, dnd_enabled FROM sys_users WHERE extension = ? AND is_active = 1 AND COALESCE(extension_type, 'sip') = 'sip' ORDER BY id LIMIT 1",
            [$extension]
        );
        if (!$row) {
            throw new InvalidArgumentException('Active SIP extension not found');
        }
        $previous = (bool) $row['dnd_enabled'];
        if ($previous === $enabled) {
            $pending = DBHelper::fetchColumn("SELECT 1 FROM sys_pending_sync WHERE domain = 'general_dialplan' AND entity_type = 'extension' AND entity_id = ? LIMIT 1", [$extension]);
            return ['status' => $pending ? 'pending_apply' : 'already_set', 'enabled' => $enabled];
        }
        $now = time();
        try {
            getDB()->prepare(
                "DELETE FROM sys_plugin_kv
                 WHERE plugin_slug = ? AND collection = ?
                   AND JSON_UNQUOTE(JSON_EXTRACT(payload_json, '$.state')) = 'pending'
                   AND CAST(JSON_UNQUOTE(JSON_EXTRACT(payload_json, '$.expires')) AS UNSIGNED) <= ?"
            )->execute([self::SLUG, self::COLLECTION, $now]);
        } catch (Throwable) {
        }
        $id = bin2hex(random_bytes(16));
        $expires = $now + self::TTL;
        PluginManager::kvSet(self::SLUG, self::COLLECTION, $id, [
            'state' => 'pending', 'expires' => $expires, 'requester' => $requester,
            'subject' => $principal['subject'], 'issuer' => $principal['issuer'],
            'extension_id' => (int) $row['id'], 'extension' => $extension, 'previous' => $previous, 'enabled' => $enabled,
        ]);
        writeAuditLog('plugins', 'mcp_proposal', $id, "MCP DND change proposed for {$extension}", 'create', $requester);
        $result = ['proposal_id' => $id, 'status' => 'pending_approval', 'extension' => $extension, 'previous' => $previous, 'enabled' => $enabled, 'expires_at' => gmdate('c', $expires)];
        if (self::mode() === 'automatic') {
            // Limit rapid live dialplan reloads per extension (max 3 automatic applies per 60s).
            $coolKey = 'dnd-auto:' . $extension;
            $cool = PluginManager::kvGet(self::SLUG, 'cooldown', $coolKey);
            $recentHits = is_array($cool['value']['hits'] ?? null)
                ? array_values(array_filter($cool['value']['hits'], static fn(mixed $t): bool => is_int($t) && ($now - $t) < 60))
                : [];
            if (count($recentHits) >= 3) {
                throw new InvalidArgumentException('Too many automatic DND updates for this extension; retry shortly');
            }
            $recentHits[] = $now;
            try {
                PluginManager::kvSet(self::SLUG, 'cooldown', $coolKey, ['hits' => $recentHits]);
            } catch (Throwable) {
            }
            try {
                $pending = self::resolve($id, true, $requester, true);
            } catch (Throwable $e) {
                try {
                    getDB()->prepare("DELETE FROM sys_plugin_kv WHERE plugin_slug = ? AND collection = ? AND item_key = ? AND JSON_UNQUOTE(JSON_EXTRACT(payload_json, '$.state')) = 'pending'")
                        ->execute([self::SLUG, self::COLLECTION, $id]);
                } catch (Throwable) {
                }
                throw $e;
            }
            unset($result['expires_at']);
            $result['status'] = $pending !== null && applyIsolatedGeneralDialplanChange((int) $pending['id'], (int) $pending['revision'], $requester, 'MCP')
                ? 'applied' : 'pending_apply';
            if ($result['status'] === 'applied') {
                getDB()->prepare("UPDATE sys_plugin_kv SET payload_json = JSON_SET(payload_json, '$.live_confirmed', TRUE)
                                  WHERE plugin_slug = ? AND collection = ? AND item_key = ?")
                    ->execute([self::SLUG, self::COLLECTION, $id]);
            }
        }
        return $result;
    }

    public static function status(array $args, array $principal): array
    {
        $id = $args['proposal_id'] ?? null;
        if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id) || count($args) !== 1) {
            throw new InvalidArgumentException('A proposal ID is required');
        }
        $proposal = PluginManager::kvGet(self::SLUG, self::COLLECTION, $id)['value'] ?? null;
        if (!is_array($proposal) || ($proposal['issuer'] ?? null) !== ($principal['issuer'] ?? null)
            || ($proposal['subject'] ?? null) !== ($principal['subject'] ?? null)
            || ($proposal['requester'] ?? null) !== ($principal['user_id'] ?? null)) {
            throw new InvalidArgumentException('Proposal is unavailable');
        }
        $decision = $proposal['state'];
        if ($decision === 'pending' && $proposal['expires'] <= time()) {
            $decision = 'expired';
        }
        $result = ['proposal_id' => $id, 'decision' => $decision, 'database' => 'unchanged', 'asterisk' => 'not_requested'];
        if (!in_array($decision, ['approved', 'executed_automatically'], true)) {
            return $result;
        }
        $stored = DBHelper::fetchOne('SELECT dnd_enabled FROM sys_users WHERE id = ? AND extension = ? AND is_active = 1',
            [$proposal['extension_id'], $proposal['extension']]);
        $result['database'] = $stored && (bool) $stored['dnd_enabled'] === $proposal['enabled'] ? 'saved' : 'changed_since_proposal';
        $pending = DBHelper::fetchColumn("SELECT 1 FROM sys_pending_sync WHERE domain = 'general_dialplan' AND entity_type = 'extension' AND entity_id = ?",
            [$proposal['extension']]);
        $result['asterisk'] = $pending ? 'pending_apply' : (($proposal['live_confirmed'] ?? false) ? 'confirmed_at_apply' : 'unverified');
        return $result;
    }

    public static function review(string $id, bool $approved, int $reviewer): string
    {
        self::resolve($id, $approved, $reviewer, false);
        return t($approved ? 'pbx_mcp.proposal_approved' : 'pbx_mcp.proposal_rejected');
    }

    private static function resolve(string $id, bool $approved, int $reviewer, bool $automatic): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id) || !PbxMcpOAuth::isActiveAdmin($reviewer)) {
            throw new InvalidArgumentException(t('pbx_mcp.proposal_unavailable'));
        }
        $db = getDB();
        $pending = null;
        $committed = false;
        $pendingBefore = $_SESSION['pending_sync_marked'] ?? null;
        $db->beginTransaction();
        try {
            $record = DBHelper::fetchColumn(
                'SELECT payload_json FROM sys_plugin_kv WHERE plugin_slug = ? AND collection = ? AND item_key = ? FOR UPDATE',
                [self::SLUG, self::COLLECTION, $id]
            );
            $proposal = json_decode((string) $record, true);
            if (!is_array($proposal) || ($proposal['state'] ?? '') !== 'pending' || ($proposal['expires'] ?? 0) <= time()) {
                throw new InvalidArgumentException(t('pbx_mcp.proposal_unavailable'));
            }
            if ($approved) {
                $config = PbxMcpOAuth::configuration();
                if (!PluginManager::isEnabled(self::SLUG) || !self::enabled() || ($automatic && self::mode() !== 'automatic') || $config === null
                    || $config['issuer'] !== $proposal['issuer'] || ($config['subjects'][$proposal['subject']] ?? null) !== $proposal['requester']
                    || !PbxMcpOAuth::isActiveAdmin((int) $proposal['requester'])) {
                    throw new InvalidArgumentException(t('pbx_mcp.proposal_unavailable'));
                }
                $target = DBHelper::fetchOne(
                    "SELECT id, dnd_enabled FROM sys_users WHERE id = ? AND extension = ? AND is_active = 1 AND COALESCE(extension_type, 'sip') = 'sip' FOR UPDATE",
                    [$proposal['extension_id'], $proposal['extension']]
                );
                if (!$target || (bool) $target['dnd_enabled'] !== $proposal['previous']) {
                    throw new InvalidArgumentException(t('pbx_mcp.proposal_stale'));
                }
                $queueWasEmpty = $automatic && !DBHelper::fetchColumn('SELECT 1 FROM sys_pending_sync LIMIT 1');
                // The stale check above guarantees this is a real change; the
                // write itself stays in MyPhoneRepository.
                MyPhoneRepository::setDnd((int) $target['id'], (bool) $proposal['enabled'], (bool) $target['dnd_enabled']);
                markPendingSync('general_dialplan', 'extension', $proposal['extension'], $automatic ? 'Automatic MCP DND change' : 'Approved MCP DND change', 'update', $reviewer);
                if ($queueWasEmpty) {
                    $pending = DBHelper::fetchOne("SELECT id, revision FROM sys_pending_sync WHERE domain = 'general_dialplan' AND entity_type = 'extension' AND entity_id = ?", [$proposal['extension']]) ?: null;
                }
            }
            $proposal['state'] = $automatic ? 'executed_automatically' : ($approved ? 'approved' : 'rejected');
            $proposal['reviewer'] = $reviewer;
            $db->prepare('UPDATE sys_plugin_kv SET payload_json = ?, updated_at = NOW() WHERE plugin_slug = ? AND collection = ? AND item_key = ?')
                ->execute([json_encode($proposal, JSON_THROW_ON_ERROR), self::SLUG, self::COLLECTION, $id]);
            writeAuditLog('plugins', 'mcp_proposal', $id, 'MCP DND change ' . $proposal['state'], 'update', $reviewer);
            $db->commit();
            $committed = true;
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        } finally {
            if (!$committed || $automatic) {
                if ($pendingBefore === null) {
                    unset($_SESSION['pending_sync_marked']);
                } else {
                    $_SESSION['pending_sync_marked'] = $pendingBefore;
                }
            }
        }
        return $pending;
    }
}
