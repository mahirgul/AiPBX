<?php
/**
 * Call-center API dispatcher (DRY split structure)
 * The action logic lives in the files under api/cc_actions/; the URL stays:
 * /api/cc.php?action=<action>
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../src/services/CcAsteriskSnapshot.php';
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

$action = (string) ($_GET['action'] ?? $_POST['action'] ?? '');

// read_only_admin may only call read-only/viewing actions — actions that
// affect the PBX such as hangup/originate/transfer/hold/pause/toggle_queue/
// pickup_call/save_call_note need admin/cc_agent/cc_manager.
// (This role was designed as a "viewer"; being able to see the queue
// monitoring/board pages must not mean those pages can START calls.)
$READ_ONLY_SAFE_ACTIONS = ['live_ticket', 'agent_state', 'get_callbacks', 'get_status', 'break_status', 'get_queues', 'get_live_calls', 'get_supervisor_agents', 'get_board_stats', 'my_cdrs', 'recent_contacts', 'get_call_note', 'get_pending_note', 'own_devices'];
$allowed_roles = ['admin', 'cc_agent', 'cc_manager'];
if (in_array($action, $READ_ONLY_SAFE_ACTIONS, true)) {
    $allowed_roles[] = 'read_only_admin';
}
$ownPhoneCallActions = ['originate', 'own_devices', 'hangup', 'transfer', 'hold'];
$phoneAgentActions = ['get_queues', 'get_status', 'break_status', 'toggle_queue', 'login', 'logout', 'auto_login', 'pause', 'unpause'];
if ($action === 'live_ticket') {
    requireApiLogin();
} elseif (in_array($action, $ownPhoneCallActions, true)) {
    requireApiLogin();
    $canUseOwnPhone = (array_diff(userRoles(), ['read_only_admin']) !== [])
        && (hasNonReadOnlyModulePermission('my_phone', 'edit')
            || canOperateOwnCallCenterAgent()
            || hasNonReadOnlyModulePermission('queue_monitor', 'access')
            || hasNonReadOnlyModulePermission('queue_monitor', 'edit'));
    if (!$canUseOwnPhone) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => t('api.err_no_permission')]);
        exit;
    }
} elseif (in_array($action, $phoneAgentActions, true)) {
    requireApiLogin();
    $canRead = in_array($action, $READ_ONLY_SAFE_ACTIONS, true) && hasModulePermission('cc_agent', 'view');
    if (!canOperateOwnCallCenterAgent() && !$canRead) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => t('api.err_no_permission')]);
        exit;
    }
} else {
    requireRole($allowed_roles);
}

// Every state-changing (NOT read-only) action is accepted ONLY via POST.
// Found in the 2026-08-25 review: the CSRF check used to run only "if the
// request is already a POST" — and since $action is read from GET too
// (above), a request sent with GET skipped the CSRF check ENTIRELY.
// That was a classic GET-based CSRF hole: <img src="...cc.php?action=
// originate&to=..."> could start a real call from a signed-in user's
// browser without a CSRF token. Mutating actions now do NOT RUN AT ALL via
// GET (405); only a POST with the right CSRF token is accepted.
if (!in_array($action, $READ_ONLY_SAFE_ACTIONS, true)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => t('api.err_post_only')]);
        exit;
    }
    $csrf = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!verifyCSRFToken($csrf)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => t('common.invalid_csrf')]);
        exit;
    }
    // The queues or the channels may be different when this action ends: the next read asks Asterisk again.
    register_shutdown_function([CcAsteriskSnapshot::class, 'invalidate']);
}

$db = getDB();
$user = getCurrentUser();
if (!is_array($user)) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => t('api.err_login_required')]);
    exit;
}
// A user without an extension stays empty — the actions reject on
// empty($user_ext). '101' used to be assumed: an admin without an extension
// could start calls and pause as 101 and see 101's call records.
$user_ext = (string) preg_replace('/[^0-9]/', '', (string) ($user['extension'] ?? ''));
$user_name = (string) ($user['full_name'] ?? ('Agent ' . $user_ext));

// Auth, CSRF, and user context are loaded; release the session lock before AMI/CLI/DB queries.
if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

if ($action === 'live_ticket') {
    $canWatch = userHasRole('cc_agent') || !empty($user['can_view_queue_monitor'])
        || hasModulePermission('cc_agent', 'view')
        || hasModulePermission('cc_board', 'view') || hasModulePermission('queue_monitor', 'view')
        || CcAgentRepository::isAssignedQueueAgent($user_ext);
    if (!$canWatch && $user_ext !== '') {
        foreach (CcBoardRepository::activeQueuesForSupervisorScope() as $queue) {
            if (CcBoardRepository::isSupervisorOf($queue, $user_ext)) {
                $canWatch = true;
                break;
            }
        }
    }
    if (!$canWatch) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => t('api.err_no_permission')]);
        exit;
    }
    require_once __DIR__ . '/../src/services/CcLiveSignal.php';
    $ticket = CcLiveSignal::ticket((int) ($user['id'] ?? 0));
    echo json_encode(['ticket' => $ticket]);
    exit;
}

define('CC_DISPATCH_ACTIVE', true);
require_once __DIR__ . '/cc_actions/cc_lib.php';

// Action → file map (exact whitelist)
$ACTION_FILES = [
    'agent_state'           => 'agent_state.php',
    'get_callbacks'         => 'agent_state.php',
    'originate_callback'    => 'calls.php',
    'originate'             => 'calls.php',
    'own_devices'           => 'calls.php',
    'hangup'                => 'calls.php',
    'transfer'              => 'calls.php',
    'hold'                  => 'calls.php',
    'pickup_call'           => 'calls.php',
    'login'                 => 'agent.php',
    'logout'                => 'agent.php',
    'pause'                 => 'agent.php',
    'unpause'               => 'agent.php',
    'get_status'            => 'agent.php',
    'break_status'          => 'agent_state.php',
    'auto_login'            => 'agent.php',
    'get_queues'            => 'agent_state.php',
    'toggle_queue'          => 'queues.php',
    'get_supervisor_agents' => 'queues.php',
    'get_live_calls'        => 'agent_state.php',
    'get_board_stats'       => 'board.php',
    'set_sla_threshold'     => 'board.php',
    'my_cdrs'               => 'cdrs.php',
    'recent_contacts'       => 'cdrs.php',
    'get_call_note'         => 'notes.php',
    'get_pending_note'      => 'notes.php',
    'save_call_note'        => 'notes.php',
    'spy_call'              => 'queues.php',
];

if (!isset($ACTION_FILES[$action])) {
    echo json_encode(['success' => false, 'error' => t('api.err_invalid_action')]);
    exit;
}

require_once __DIR__ . '/cc_actions/' . $ACTION_FILES[$action];

match ($ACTION_FILES[$action]) {
    'agent_state.php' => ccSendAgentState($action, $db, $user_ext, (int) ($user['id'] ?? 0), $user),
    'agent.php'       => ccHandleAgentAction($action, $db, $user_ext, $user_name),
    'board.php'       => ccHandleBoardAction($action, $db, $user, $user_ext),
    'calls.php'       => ccHandleCallAction($action, $db, $user, $user_ext),
    'cdrs.php'        => ccHandleCdrAction($action, $db, $user, $user_ext),
    'notes.php'       => ccHandleNoteAction($action, $db, $user, $user_ext),
    'queues.php'      => ccHandleQueueAction($action, $db, $user, $user_ext),
};
