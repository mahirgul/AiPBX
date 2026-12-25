<?php
/**
 * Pending Sync API endpoint — apply to Asterisk directly from the header or JS
 */
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../src/asterisk_sync.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'GET') {
    if (!hasModulePermission('pending_sync', 'view') && !userHasRole('admin')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => t('api.err_no_permission')]);
        return;
    }
    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $action = $_GET['action'] ?? 'count';
    if ($action === 'count') {
        $count = getPendingSyncCount();
        echo json_encode(['success' => true, 'count' => $count]);
        return;
    }
    if ($action === 'list') {
        $pending = getPendingSyncList();
        $count = getPendingSyncCount();
        echo json_encode(['success' => true, 'count' => $count, 'pending' => $pending]);
        return;
    }
    echo json_encode(['success' => false, 'error' => t('api.err_invalid_action')]);
    return;
}

if ($method === 'POST') {
    if (!hasModulePermission('pending_sync', 'edit') && !userHasRole('admin')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => t('api.err_no_permission')]);
        return;
    }

    $rawInput = (string) file_get_contents('php://input', false, null, 0, 16385);
    if (strlen($rawInput) > 16384) {
        http_response_code(413);
        echo json_encode(['success' => false, 'error' => t('common.action_failed')]);
        return;
    }
    $input = json_decode($rawInput, true);
    if (!is_array($input)) {
        $input = [];
    }

    $csrf = $input['csrf_token'] ?? $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!verifyCSRFToken($csrf)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => t('pending_sync.msg_csrf_error')]);
        return;
    }

    $adminOnlyDomains = ['readdress', 'transports', 'pjsip_acl', 'advanced_pjsip', 'trunks', 'outbound_dialplan', 'inbound_dialplan', 'widgets', 'ai_apps'];
    if (!userHasRole('admin') && array_intersect(array_keys(getPendingSyncList()), $adminOnlyDomains) !== []) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => t('api.err_no_permission')]);
        return;
    }

    $actorUserId = $_SESSION['user_id'] ?? null;
    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    $applied_results = applyPendingSync($actorUserId);
    $ok_count = count(array_filter($applied_results, fn($r) => $r['success']));
    $fail_count = count($applied_results) - $ok_count;

    if ($fail_count > 0) {
        $fail_details = [];
        foreach ($applied_results as $domain => $r) {
            if (!$r['success']) {
                $domain_label = t('pending_sync.domain_' . $domain, $domain);
                $fail_details[] = "{$domain_label}: " . ($r['error'] ?? '?');
            }
        }
        $errorMsg = sprintf(t('pending_sync.msg_apply_failed'), $fail_count) . ' ' . implode(' | ', $fail_details);
        echo json_encode([
            'success' => false,
            'ok_count' => $ok_count,
            'fail_count' => $fail_count,
            'error' => $errorMsg,
            'remaining_count' => getPendingSyncCount()
        ]);
        return;
    }

    if ($ok_count > 0) {
        $msg = sprintf(t('pending_sync.msg_applied'), $ok_count);
    } else {
        $msg = t('pending_sync.msg_nothing_pending');
    }

    echo json_encode([
        'success' => true,
        'ok_count' => $ok_count,
        'fail_count' => 0,
        'message' => $msg,
        'remaining_count' => 0,
        'user_extension' => currentUserExtension(),
    ]);
    return;
}

http_response_code(405);
echo json_encode(['success' => false, 'error' => t('api.err_post_only')]);
return;
