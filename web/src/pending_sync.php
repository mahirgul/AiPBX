<?php
/**
 * Deferred Asterisk sync queue (Layer 1 leaf — no Sync* or ConfWriter dependencies).
 *
 * Extracted from src/asterisk_sync.php to break the circular include chain:
 *   ConfWriter -> helpers -> asterisk_sync -> Sync* -> ConfWriter
 *   PortRegistry -> helpers -> asterisk_sync -> SyncTransports -> PortRegistry
 *
 * Services and helpers include this leaf to queue pending changes in
 * `sys_pending_sync`; only the orchestrator (src/asterisk_sync.php) loads
 * the domain generators in `src/sync/`.
 */

require_once __DIR__ . '/../config.php';

/**
 * Deferred reload system: domain -> real syncXxx() function name, in the order Apply runs them.
 * One list answers both "which domains exist" and "which comes first".
 */
if (!defined('PENDING_SYNC_DOMAIN_MAP')) {
    define('PENDING_SYNC_DOMAIN_MAP', [
        // The ORDER of this list is the order "Apply" runs the domains in (applyPendingSync()), the same order
        // syncEverything() uses: a domain comes after the ones whose files it includes or checks.
        'readdress'         => 'syncReaddress',          // first: it regenerates the extensions itself
        'transports'        => 'syncTransports',
        'permissions'       => 'syncPermissions',
        'extensions'        => 'syncAllExtensions',
        'trunks'            => 'syncAllTrunks',
        'pjsip_acl'         => 'syncPjsipAcl',
        'queues'            => 'syncAllQueues',
        'ivrs'              => 'syncAllIVRs',
        'time_conditions'   => 'syncAllTimeConditions',
        'ring_groups'       => 'syncRingGroups',
        'conferences'       => 'syncConferences',
        'paging'            => 'syncPaging',
        'voicemail'         => 'syncVoicemail',
        'inbound_dialplan'  => 'syncInboundDialplan',
        'outbound_dialplan' => 'syncOutboundDialplan',
        'widgets'           => 'syncWidgets',            // after the outbound routes: it jumps into them
        'ai_apps'           => 'syncAiApps',
        'featurecodes'      => 'syncFeatureCodes',
        'internal_numbers'  => 'syncInternalNumbers',    // internal_numbers and custom_dialplan before general_dialplan,
        'custom_dialplan'   => 'syncCustomDialplan',     // which includes their contexts
        'general_dialplan'  => 'syncGeneralDialplan',    // the enabled plugins' dialplans follow it (applyPendingSync())
        'moh'               => 'syncAsteriskMOH',
        'rtp'               => 'syncRtpSettings',
        'udptl'             => 'syncUdptlSettings',
        'signaling'         => 'syncSignalingCapture',
        'parking'           => 'syncParking',
        'advanced_pjsip'    => 'syncAdvancedPjsip',      // last: checks sections/objects across PJSIP, queues, voicemail, moh, rtp, udptl, confbridge
    ]);
}

/**
 * Marks that a record must be PUSHED to Asterisk — it does NOT run the real
 * regen+reload right away; it waits until the admin presses "Apply" on the
 * /pending-sync page.
 */
function markPendingSync($domain, $entity_type, $entity_id, $entity_label, $action = 'update', $user_id = null)
{
    if (!array_key_exists($domain, PENDING_SYNC_DOMAIN_MAP)) {
        throw new \InvalidArgumentException("Unknown pending-sync domain: {$domain}");
    }
    $db = getDB();
    $stmt = $db->prepare(
        "INSERT INTO sys_pending_sync (domain, entity_type, entity_id, entity_label, action, changed_by, changed_at)
         VALUES (?, ?, ?, ?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE entity_label = VALUES(entity_label), action = VALUES(action), changed_by = VALUES(changed_by), changed_at = NOW(), revision = revision + 1"
    );
    $stmt->execute([$domain, $entity_type, (string) $entity_id, $entity_label, $action, $user_id]);
    // "Apply changes at once": the next page this user opens applies them (pendingSyncAutoApplyNow()).
    if ($domain !== 'readdress' && isset($_SESSION)) {
        $_SESSION['pending_sync_marked'] = 1;
    }

    writeAuditLog($domain, $entity_type, $entity_id, $entity_label, $action, $user_id);

    if (is_file(__DIR__ . '/services/WebhookService.php')) {
        require_once __DIR__ . '/services/WebhookService.php';
        WebhookService::emit('config.pending_created', [
            'domain'       => $domain,
            'entity_type'  => $entity_type,
            'entity_id'    => (string) $entity_id,
            'entity_label' => $entity_label,
            'action'       => $action,
        ]);
    }
}

/**
 * A lightweight counter for the sidebar badge.
 */
function getPendingSyncCount()
{
    try {
        return (int) getDB()->query("SELECT COUNT(*) FROM sys_pending_sync")->fetchColumn();
    } catch (\Exception $e) {
        return 0;
    }
}

/**
 * For the /pending-sync page: all pending rows, grouped by domain.
 */
function getPendingSyncList()
{
    $db = getDB();
    $rows = $db->query(
        "SELECT ps.*, u.full_name AS changed_by_name
         FROM sys_pending_sync ps
         LEFT JOIN sys_users u ON u.id = ps.changed_by
         ORDER BY ps.domain ASC, ps.changed_at DESC"
    )->fetchAll(PDO::FETCH_ASSOC);
    $grouped = [];
    foreach ($rows as $r) {
        $grouped[$r['domain']][] = $r;
    }
    return $grouped;
}

/** The signed-in user's extension as it is now (the web phone follows a change of it). */
function currentUserExtension(): string
{
    $st = getDB()->prepare('SELECT extension FROM sys_users WHERE id = ?');
    $st->execute([(int) ($_SESSION['user_id'] ?? 0)]);
    return (string) $st->fetchColumn();
}

/**
 * True once after this user saved a change, when "apply changes at once" is on and
 * they may apply. A pending server address change is never applied this way.
 */
function pendingSyncAutoApplyNow(): bool
{
    if (empty($_SESSION['pending_sync_marked'])) {
        return false;
    }
    unset($_SESSION['pending_sync_marked']);
    return getSystemSetting('pending_sync_auto_apply', '0') === '1'
        && hasModulePermission('pending_sync', 'edit')
        && !getDB()->query("SELECT 1 FROM sys_pending_sync WHERE domain = 'readdress' LIMIT 1")->fetchColumn()
        && getPendingSyncCount() > 0;
}
