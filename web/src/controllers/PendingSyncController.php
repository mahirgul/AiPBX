<?php
/**
 * The "Apply" page — deferred Asterisk reload system (2026-08-24).
 * PBX changes saved in the admin panel no longer reach Asterisk the moment
 * they are saved; this page lists the pending changes and "Apply" triggers
 * the real regen+reload (applyPendingSync()).
 */
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../asterisk_sync.php';

class PendingSyncController extends BaseController
{
    public static function index(): void
    {
        static::requireRole('admin');

        $applied_results = null;

        // The server's address changed outside the portal: the move waits here, to apply or discard.
        require_once __DIR__ . '/../services/NetworkSettingsService.php';
        if (static::isPost() && isset($_POST['discard_readdress']) && userHasRole('admin')) {
            if (static::verifyCsrf()) {
                NetworkSettingsService::discardReaddress((string) $_POST['discard_readdress']);
                static::notifySuccess(t('netset.readdress_discarded'));
            }
        } elseif (userHasRole('admin')) {
            NetworkSettingsService::queueReaddress();
        }

        if (static::isPost() && isset($_POST['save_auto_apply']) && userHasRole('admin')) {
            if (static::verifyCsrf()) {
                setSystemSetting('pending_sync_auto_apply', !empty($_POST['auto_apply']) ? '1' : '0');
                static::notifySuccess(t('pending_sync.auto_apply_saved'));
            }
        }

        if (static::isPost() && isset($_POST['apply'])) {
            if (!static::verifyCsrf()) {
                static::notifyError(t('pending_sync.msg_csrf_error'));
            } elseif (!userHasRole('admin') && array_intersect(array_column(getPendingSyncList(), 'domain'), ['readdress', 'transports', 'pjsip_acl', 'advanced_pjsip']) !== []) {
                static::notifyError(t('api.err_no_permission'));
            } else {
                $applied_results = applyPendingSync($_SESSION['user_id'] ?? null);
                $ok_count = count(array_filter($applied_results, fn($r) => $r['success']));
                $fail_count = count($applied_results) - $ok_count;

                if ($ok_count > 0) {
                    static::notifySuccess(sprintf(t('pending_sync.msg_applied'), $ok_count));
                }
                if ($fail_count > 0) {
                    // 2026-08-24: the admin now sees not just "how many domains
                    // failed" but Asterisk's REAL error output too
                    // (AsteriskHelper::assertReloadsOk() embeds the raw output in
                    // the Exception message) — this information used to be
                    // captured nowhere, and the admin always saw "success".
                    $fail_details = [];
                    foreach ($applied_results as $domain => $r) {
                        if (!$r['success']) {
                            $domain_label = t('pending_sync.domain_' . $domain, $domain);
                            $fail_details[] = "{$domain_label}: " . ($r['error'] ?? '?');
                        }
                    }
                    static::notifyError(sprintf(t('pending_sync.msg_apply_failed'), $fail_count) . ' ' . implode(' | ', $fail_details));
                }
                if ($ok_count === 0 && $fail_count === 0) {
                    static::notifySuccess(t('pending_sync.msg_nothing_pending'));
                }
            }
        }

        $pending = getPendingSyncList();

        $page_title = t('pending_sync.title');
        static::renderPage('pending_sync/index', [
            'pending' => $pending,
            'domain_map' => PENDING_SYNC_DOMAIN_MAP,
            'auto_apply' => getSystemSetting('pending_sync_auto_apply', '0') === '1',
        ], ['title' => $page_title]);
    }
}
