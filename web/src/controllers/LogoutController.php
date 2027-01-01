<?php

class LogoutController extends BaseController
{
    public static function index(): void
    {
        // Require POST + valid CSRF token so cross-site <img src="/logout"> or
        // link prefetches cannot force-logout an authenticated user (and drop
        // their active call-center queue membership).
        if (!static::isPost() || !static::verifyCsrf()) {
            if (!isset($_SESSION['user_id'])) {
                static::redirect('/login');
            }
            static::redirect('/');
        }

        $ext = $_SESSION['extension'] ?? '';
        if (!empty($ext)) {
            require_once __DIR__ . '/../queue_helper.php';
            try {
                $db = getDB();
                // A call center agent's working time ends here.
                require_once __DIR__ . '/../services/AgentShiftService.php';
                AgentShiftService::end($db, (string) $ext);
                $stmt = $db->query("SELECT queue_name FROM pbx_queues WHERE is_active = 1");
                if ($stmt) {
                    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $qn) {
                        QueueHelper::setMembership($ext, $qn, false);
                    }
                }
                // A static agent stays in the queue even after closing the web session; the pause continues too.
                if (empty(QueueHelper::staticQueuesOf($ext))) {
                    $stmt_pause = $db->prepare("UPDATE cc_pause_logs SET end_time = NOW(), duration = TIMESTAMPDIFF(SECOND, start_time, NOW()), status = 'COMPLETED' WHERE agent_extension = ? AND status = 'PAUSED'");
                    $stmt_pause->execute([$ext]);
                    require_once __DIR__ . '/../services/LampService.php';
                    LampService::refreshBreak((string) $ext);
                }
            } catch (\Throwable $e) {
                error_log("Logout queue cleanup failed: " . $e->getMessage());
            }
        }

        $userId = (int) ($_SESSION['user_id'] ?? 0);
        if ($userId > 0) {
            try {
                $db = getDB();
                $pushEndpoint = trim((string) ($_POST['web_push_endpoint'] ?? ''));
                if ($pushEndpoint !== '') {
                    $db->prepare('DELETE FROM web_push_subscriptions WHERE endpoint_hash = ? AND user_id = ?')
                        ->execute([hash('sha256', $pushEndpoint), $userId]);
                } elseif (($_POST['web_push_clear_all'] ?? '') === '1') {
                    $db->prepare('DELETE FROM web_push_subscriptions WHERE user_id = ?')
                        ->execute([$userId]);
                }
            } catch (\Throwable $e) {
                error_log('Logout web push cleanup failed: ' . $e->getMessage());
            }
        }

        // Read before the session goes. Only when this session signed in that way.
        $providerLogout = null;
        try {
            if (($_SESSION['auth_method'] ?? '') === 'saml') {
                require_once __DIR__ . '/../services/SamlAuthService.php';
                $providerLogout = SamlAuthService::buildLogoutUrl((string) ($_SESSION['saml_name_id'] ?? ''), (string) ($_SESSION['saml_session_index'] ?? ''));
            } elseif (($_SESSION['auth_method'] ?? '') === 'oidc') {
                require_once __DIR__ . '/../services/OidcAuthService.php';
                $providerLogout = OidcAuthService::buildLogoutUrl((string) ($_SESSION['oidc_id_token'] ?? ''), (string) preg_replace('#/auth/oidc/callback$#', '', OidcAuthService::getRedirectUri()) . '/login?signed_out=1');
            }
        } catch (\Throwable $e) {
            error_log('Single Logout: ' . $e->getMessage()); // Signing out of AiPBX still works.
        }

        if (class_exists('AuthReturnTo')) {
            AuthReturnTo::clear();
        }
        destroySessionAndCookie();
        static::redirect($providerLogout ?? '/login?signed_out=1');
    }
}
