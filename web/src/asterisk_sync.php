<?php
/**
 * Master Asterisk Sync Orchestrator (/etc/asterisk/pbx/)
 * Facade linking domain-driven sync modules in src/sync/
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/pending_sync.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/file_helper.php';
require_once __DIR__ . '/asterisk_helper.php';
require_once __DIR__ . '/priv_helper.php';
require_once __DIR__ . '/sync/ConfWriter.php';     // writePBXConf(), writeConfWithRollback(), withSyncLock(): below the modules

// PENDING_SYNC_DOMAIN_MAP, markPendingSync(), getPendingSyncCount(), getPendingSyncList(),
// currentUserExtension(), and pendingSyncAutoApplyNow() live in src/pending_sync.php.

/**
 * Runs when "Apply" is pressed: calls the real syncXxx() function once for
 * EVERY pending domain (ONE regen per domain however many records changed
 * in it — syncAllQueues() already generates all queues in one go, and the
 * withSyncLock() lock applies here too). A successful domain's rows are
 * deleted (only those read before its sync, at the revision read); if a domain fails its rows STAY (retried on the next Apply) and
 * the other domains are NOT AFFECTED.
 * Returns: ['domain' => ['success' => bool, 'error' => string|null]].
 */
function applyPendingSync($user_id = null) {
    $db = getDB();
    $domains = $db->query("SELECT DISTINCT domain FROM sys_pending_sync")->fetchAll(PDO::FETCH_COLUMN);
    // In the order of PENDING_SYNC_DOMAIN_MAP (not alphabetical): a domain that is not in the list comes last and fails there.
    $position = array_flip(array_keys(PENDING_SYNC_DOMAIN_MAP));
    usort($domains, static fn ($a, $b) => ($position[$a] ?? PHP_INT_MAX) <=> ($position[$b] ?? PHP_INT_MAX) ?: strcmp((string) $a, (string) $b));

    if (is_file(__DIR__ . '/services/WebhookService.php')) {
        require_once __DIR__ . '/services/WebhookService.php';
    }
    if (is_file(__DIR__ . '/core/PluginManager.php')) {
        require_once __DIR__ . '/core/PluginManager.php';
    }

    $results = [];
    foreach ($domains as $domain) {
        $fn = PENDING_SYNC_DOMAIN_MAP[$domain] ?? null;
        if (!$fn || !function_exists($fn)) {
            $results[$domain] = ['success' => false, 'error' => "Unknown domain: {$domain}"];
            continue;
        }
        // What this run applies: a row saved (or saved again) while the sync runs has
        // another id or revision and stays pending for the next Apply.
        $snap = $db->prepare('SELECT id, revision FROM sys_pending_sync WHERE domain = ?');
        $snap->execute([$domain]);
        $applied = $snap->fetchAll(PDO::FETCH_KEY_PAIR);
        try {
            $fn();
            if ($domain === 'general_dialplan' && class_exists('PluginManager')) {
                PluginManager::syncAllEnabledPlugins();
            }
            $del = $db->prepare('DELETE FROM sys_pending_sync WHERE id = ? AND revision = ?');
            foreach ($applied as $rowId => $rev) {
                $del->execute([$rowId, $rev]);
            }
            $results[$domain] = ['success' => true, 'error' => null];
            writeAuditLog($domain, 'sync_apply', $domain, $domain, 'apply', $user_id);
            if (class_exists('WebhookService')) {
                WebhookService::emit('config.sync_applied', ['domain' => $domain]);
            }
        } catch (\Throwable $e) {
            $results[$domain] = ['success' => false, 'error' => $e->getMessage()];
            // 2026-08-25: only the domain name ("queues") used to be written
            // here — the REAL text of the rollback/reload error (including
            // writeConfWithRollback()'s "AUTOMATICALLY ROLLED BACK"/"MANUAL
            // INTERVENTION NEEDED" messages) only appeared in that HTTP
            // response and was lost from the permanent record.
            // entity_label is varchar(255) — raw Asterisk output can exceed
            // it, so it is trimmed safely.
            $label = "{$domain}: " . mb_substr($e->getMessage(), 0, 230);
            writeAuditLog($domain, 'sync_apply', $domain, $label, 'apply_failed', $user_id);
            if (class_exists('WebhookService')) {
                WebhookService::emit('config.sync_failed', ['domain' => $domain, 'error' => $e->getMessage()]);
            }
        }
    }
    return $results;
}

// Require Domain Sync Modules
require_once __DIR__ . '/sync/SyncTransports.php';
// SyncDialplan.php was split into four areas on 2026-08-31 (it was 516 lines in one file).
// DialplanBuilders must come FIRST — the others use the line functions it produces.
require_once __DIR__ . '/sync/DialplanBuilders.php';
require_once __DIR__ . '/sync/SyncInboundDialplan.php';
require_once __DIR__ . '/sync/SyncOutboundDialplan.php';
require_once __DIR__ . '/sync/SyncGeneralDialplan.php';
require_once __DIR__ . '/sync/SyncMOH.php';
require_once __DIR__ . '/sync/SyncExtensions.php';
require_once __DIR__ . '/sync/SyncTrunks.php';
require_once __DIR__ . '/sync/SyncQueues.php';
require_once __DIR__ . '/sync/SyncIVRs.php';
require_once __DIR__ . '/sync/SyncIvrDataSteps.php';
require_once __DIR__ . '/sync/SyncTimeConditions.php';
require_once __DIR__ . '/sync/SyncFeatureCodes.php';
require_once __DIR__ . '/sync/SyncInternalNumbers.php';
require_once __DIR__ . '/sync/SyncRtpSettings.php';
require_once __DIR__ . '/sync/SyncUdptlSettings.php';
require_once __DIR__ . '/sync/SyncSignaling.php';
require_once __DIR__ . '/sync/SyncRingGroups.php';
require_once __DIR__ . '/sync/SyncConferences.php';
require_once __DIR__ . '/sync/SyncPaging.php';
require_once __DIR__ . '/sync/SyncVoicemail.php';
require_once __DIR__ . '/sync/SyncPermissions.php';
require_once __DIR__ . '/sync/SyncWidgets.php';
require_once __DIR__ . '/sync/SyncAiApps.php';
require_once __DIR__ . '/sync/SyncCustomDialplan.php';
require_once __DIR__ . '/sync/SyncAdvancedPjsip.php';
require_once __DIR__ . '/sync/SyncPjsipAcl.php';
require_once __DIR__ . '/sync/SyncReaddress.php';
require_once __DIR__ . '/sync/SyncParking.php';

/**
 * Updates the system default language (/etc/asterisk/asterisk.conf [options]
 * defaultlanguage=). CAUTION: unlike every other sync* function this does NOT
 * take effect with "core reload", only with a FULL Asterisk restart
 * (asterisk.conf [options] is read only at startup). So it returns true only
 * when the value REALLY changed, false otherwise — the caller
 * (asterisk_settings.php) must trigger a restart only on true, not on every
 * save.
 */
function syncDefaultLanguage($lang) {
    $lang = preg_replace('/[^a-zA-Z_]/', '', $lang) ?: 'en';
    $conf_path = ASTERISK_CONF_DIR . '/asterisk.conf';
    $content = @file_get_contents($conf_path);
    if ($content === false) return false;
    if (preg_match('/^defaultlanguage\s*=\s*(.*)$/m', $content, $m) && trim($m[1]) === $lang) {
        return false; // same value already, nothing changed
    }
    if (ASTERISK_CONF_DIR !== '/etc/asterisk') {
        // Another config directory (tests): written directly.
        $content = preg_match('/^defaultlanguage\s*=.*$/m', $content)
            ? preg_replace('/^defaultlanguage\s*=.*$/m', "defaultlanguage = {$lang}", $content, 1)
            : preg_replace('/(\[options\][^\[]*)/', "$1defaultlanguage = {$lang}\n", $content, 1);
        return file_put_contents($conf_path, $content) !== false;
    }
    // /etc/asterisk/asterisk.conf is asterisk:asterisk 0640 — the portal cannot
    // write it, so the old file_put_contents() here failed silently and the
    // language never changed although the page asked for a restart. aipbx-priv
    // (root, the path is fixed there) writes it now.
    $res = PrivHelper::run(['asterisk-lang', $lang]);
    if (!$res['success']) {
        throw new RuntimeException(sprintf(t('srv_asterisk.err_lang'), $res['output']));
    }
    return true;
}

/**
 * Full Initial / Bulk System Sync Trigger
 */
function syncEverything() {
    // Every syncXxx() function already calls ITS OWN reload (dialplan/pjsip/
    // queue/moh) — triggering the same reloads again here was redundant (one
    // syncEverything() call reloaded the dialplan 5 times, pjsip 2 times and
    // moh 2 times; found in the 2026-08-21 audit).
    syncTransports();
    syncPermissions();
    syncAllExtensions();
    syncAllTrunks();
    syncPjsipAcl();
    syncAllQueues();
    syncAllIVRs();
    syncAllTimeConditions();
    syncRingGroups();
    syncConferences();
    syncPaging();
    syncVoicemail();
    syncInboundDialplan();
    syncOutboundDialplan();
    // After the outbound routes: a widget's external destination and its
    // call-back jump into [outbound-route-<id>].
    syncWidgets();
    syncAiApps();
    syncFeatureCodes();
    // The number and custom contexts must be generated BEFORE the general
    // dialplan that includes them; otherwise on a fresh install Asterisk includes
    // a context that does not exist.
    syncInternalNumbers();
    syncCustomDialplan();
    syncGeneralDialplan();
    if (is_file(__DIR__ . '/core/PluginManager.php')) {
        require_once __DIR__ . '/core/PluginManager.php';
        PluginManager::syncAllEnabledPlugins();
    }
    syncAsteriskMOH();
    syncRtpSettings();
    syncUdptlSettings();
    syncSignalingCapture();
    syncParking();
    syncAdvancedPjsip();
    if (is_file(__DIR__ . '/services/CustomConfigService.php')) {
        require_once __DIR__ . '/services/CustomConfigService.php';
        CustomConfigService::ensureFilesExist();
    }

    return true;
}

if (php_sapi_name() === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    syncEverything();
    // Install / update: send every BLF lamp once (Asterisk's own store may be
    // new or older than pbx_lamp_states).
    require_once __DIR__ . '/services/LampService.php';
    LampService::refresh(true);
}

