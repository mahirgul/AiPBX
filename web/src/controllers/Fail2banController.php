<?php
require_once __DIR__ . '/../services/Fail2banService.php';
require_once __DIR__ . '/../services/AsteriskAclService.php';

/**
 * Fail2ban & PJSIP ACL page (/fail2ban).
 * Renders templates/views/fail2ban/index.php.
 * Logic: Fail2banService, AsteriskAclService.
 * POST actions: add_ignoreip, remove_ignoreip, unban_ip, update_jail_config,
 *               save_pjsip_acl, add_acl_block, unblock_acl, toggle_acl_block, delete_acl_block.
 * Admins only.
 */
class Fail2banController extends BaseController
{
    public static function index(): void
    {
        static::requireRole('admin');

        $notices = static::handlePost([
            'unban_ip' => fn() => Fail2banService::unbanIp($_POST['jail'] ?? '', $_POST['ip'] ?? '', static::csrfToken()),
            'update_jail_config' => fn() => Fail2banService::updateJailConfig(
                $_POST['jail'] ?? '',
                intval($_POST['bantime'] ?? 0),
                intval($_POST['findtime'] ?? 0),
                intval($_POST['maxretry'] ?? 0),
                static::csrfToken()
            ),
            'add_ignoreip' => fn() => Fail2banService::addIgnoreIp($_POST['ip'] ?? '', static::csrfToken()),
            'remove_ignoreip' => fn() => Fail2banService::removeIgnoreIp($_POST['ip'] ?? '', static::csrfToken()),
            'save_pjsip_acl' => fn() => AsteriskAclService::saveThresholdSettingsAction($_POST),
            'add_acl_block' => fn() => AsteriskAclService::addManualBlockAction($_POST),
            'unblock_acl' => fn() => AsteriskAclService::unblockAction((int) ($_POST['acl_block_id'] ?? 0), static::csrfToken()),
            'toggle_acl_block' => fn() => AsteriskAclService::toggleBlockAction((int) ($_POST['acl_block_id'] ?? 0), static::csrfToken()),
            'delete_acl_block' => fn() => AsteriskAclService::deleteBlockAction((int) ($_POST['acl_block_id'] ?? 0), static::csrfToken()),
        ]);

        $jail_names = Fail2banService::listJails();
        $jails = [];
        foreach ($jail_names as $jn) {
            $detail = Fail2banService::jailDetail($jn);
            if ($detail) $jails[] = $detail;
        }
        $ignoreips = Fail2banService::getIgnoreIps();

        try {
            $acl_blocks = AsteriskAclService::listBlocks(true);
            $acl_safelist = AsteriskAclService::safelistEntries();
        } catch (\Throwable $e) {
            $acl_blocks = [];
            $acl_safelist = ['127.0.0.0/8', '::1/128'];
        }
        $acl_settings = [
            'failed_reg_acl_enabled' => (string) getSystemSetting('failed_reg_acl_enabled', '0'),
            'failed_reg_threshold' => (string) getSystemSetting('failed_reg_threshold', '10'),
            'failed_reg_acl_duration_min' => (string) getSystemSetting('failed_reg_acl_duration_min', '60'),
        ];

        $page_title = t('fail2ban.title');
        static::renderPage('fail2ban/index', [
            'service_active' => (bool) fail2ban_is_active(),
            'jails' => $jails,
            'ignoreips' => $ignoreips,
            'protected_ignoreips' => Fail2banService::PROTECTED_IGNOREIPS,
            'acl_settings' => $acl_settings,
            'acl_blocks' => $acl_blocks,
            'acl_safelist' => $acl_safelist,
            'csrf_token' => getCSRFToken(),
        ], ['title' => $page_title] + $notices);
    }
}
