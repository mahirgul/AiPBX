<?php

declare(strict_types=1);

require_once __DIR__ . '/auth_helper.php';
mobileApiStart('GET, POST, OPTIONS');

require_once __DIR__ . '/../../auth.php';
require_once __DIR__ . '/../../src/core/BaseRepository.php';
require_once __DIR__ . '/../../src/queue_helper.php';
require_once __DIR__ . '/../../src/services/CcAsteriskSnapshot.php';
require_once __DIR__ . '/../../src/services/CcLiveSignal.php';
require_once __DIR__ . '/../../src/repositories/PauseReasonRepository.php';

define('CC_DISPATCH_ACTIVE', true);
require_once __DIR__ . '/../cc_actions/cc_lib.php';
require_once __DIR__ . '/../cc_actions/agent_state.php';

$user = requireMobileAuth();
$db = getDB();
$userId = (int)($user['id'] ?? 0);
$mainRole = (string)($user['role'] ?? '');
$roles = $mainRole !== '' ? [$mainRole] : [];
try {
    $rStmt = $db->prepare('SELECT role_key FROM sys_user_roles WHERE user_id = ? ORDER BY role_key');
    $rStmt->execute([$userId]);
    foreach ($rStmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $sr) {
        $sr = (string)$sr;
        if ($sr !== '' && !in_array($sr, $roles, true)) {
            $roles[] = $sr;
        }
    }
} catch (Throwable) {
}
$userExt = preg_replace('/[^0-9]/', '', (string)($user['extension'] ?? ''));
$_SESSION['user_id'] = $userId;
$_SESSION['user_role'] = $mainRole;
$_SESSION['user_roles'] = $roles;
$_SESSION['extension'] = $userExt;

$userName = (string)($user['full_name'] ?? ('Agent ' . $userExt));
$canOperate = canOperateOwnCallCenterAgent($userExt);
$canView = $canOperate || hasModulePermission('cc_agent', 'view');

if (!$canView || $userExt === '') {
    mobileJson([
        'success'         => true,
        'can_operate'     => false,
        'agent_extension' => $userExt,
        'is_logged_in'    => false,
        'is_paused'       => false,
        'pause_reason'    => null,
        'pause_duration'  => 0,
        'queues'          => [],
        'reasons'         => [],
        'reason_icons'    => new stdClass(),
    ]);
}

$buildSnapshot = static function (string $message = '') use ($db, $userExt, $canOperate): array {
    $parsed = parseAsteriskQueuesOutput(CcAsteriskSnapshot::lines('queue show'));
    $status = ccAgentBreakStatus($db, $userExt, $parsed);
    $qData = ccAgentQueues($db, $userExt, $parsed);

    $stmt = $db->query("SELECT setting_key, setting_value FROM sys_settings WHERE setting_key IN ('cc_break_reasons')");
    $rawReasons = (string)($stmt->fetchAll(PDO::FETCH_KEY_PAIR)['cc_break_reasons'] ?? '');

    $reasons = [];
    $reasonIcons = [];
    if (class_exists('PauseReasonRepository')) {
        try {
            foreach (PauseReasonRepository::activeOrdered() as $br) {
                $bName = trim((string)($br['name'] ?? ''));
                if ($bName === '') {
                    continue;
                }
                $reasons[] = $bName;
                $reasonIcons[$bName] = !empty($br['icon']) ? (string)$br['icon'] : '☕';
            }
        } catch (Throwable) {
            $reasons = [];
            $reasonIcons = [];
        }
    }
    if ($reasons === []) {
        $fallback = $rawReasons !== '' ? $rawReasons : t('api_cc.default_break_reasons');
        $reasons = array_values(array_filter(array_map('trim', explode(',', $fallback))));
    }

    $isLoggedIn = false;
    foreach ($qData['queues'] as &$q) {
        $qName = (string)($q['queue_name'] ?? '');
        $q['waiting_count'] = (int)($parsed[$qName]['waiting_count'] ?? 0);
        if (!empty($q['in_queue'])) {
            $isLoggedIn = true;
        }
    }
    unset($q);

    $pauseDuration = 0;
    if (!empty($status['is_paused']) && !empty($status['pause_start'])) {
        $pauseTs = strtotime((string)$status['pause_start']);
        if ($pauseTs !== false) {
            $pauseDuration = max(0, time() - $pauseTs);
        }
    }

    $out = [
        'success'         => true,
        'can_operate'     => $canOperate,
        'agent_extension' => $userExt,
        'is_logged_in'    => $isLoggedIn,
        'is_paused'       => !empty($status['is_paused']),
        'pause_reason'    => $status['pause_reason'] ?? null,
        'pause_duration'  => $pauseDuration,
        'queues'          => $qData['queues'],
        'reasons'         => $reasons,
        'reason_icons'    => $reasonIcons !== [] ? $reasonIcons : new stdClass(),
    ];
    if ($message !== '') {
        $out['message'] = $message;
    }
    return $out;
};

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    mobileJson($buildSnapshot());
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    mobileJson(['success' => false, 'error' => t('api.err_post_only')], 405);
}

if (!$canOperate) {
    mobileJson(['success' => false, 'error' => t('api.err_no_permission')], 403);
}

$input = mobileInput();
$action = trim((string)($input['action'] ?? $_POST['action'] ?? ''));
$message = '';

switch ($action) {
    case 'login':
        $stmt = $db->query('SELECT queue_name, members_json FROM pbx_queues WHERE is_active = 1');
        $assigned = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $qRow) {
            $mems = json_decode((string)($qRow['members_json'] ?? '[]'), true) ?: [];
            if (in_array((string)$userExt, array_map('strval', $mems), true)) {
                $assigned[] = (string)$qRow['queue_name'];
            }
        }
        if ($assigned === []) {
            mobileJson(['success' => false, 'error' => sprintf(t('api_cc.err_no_queue'), $userExt)], 422);
        }
        $targetQ = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($input['queue_name'] ?? ''));
        $queuesToJoin = ($targetQ !== '' && in_array($targetQ, $assigned, true)) ? [$targetQ] : $assigned;
        // Close lingering breaks BEFORE setMembership() so newly joined dynamic queues are not paused in Asterisk.
        withAgentPauseLock($db, $userExt, static function () use ($db, $userExt): void {
            $db->prepare("UPDATE cc_pause_logs SET end_time = NOW(), duration = TIMESTAMPDIFF(SECOND, start_time, NOW()), status = 'COMPLETED' WHERE agent_extension = ? AND status = 'PAUSED'")
               ->execute([$userExt]);
        });
        foreach ($queuesToJoin as $qn) {
            QueueHelper::setMembership($userExt, $qn, true);
        }
        $message = t('api_cc.logged_in');
        break;

    case 'logout':
        $allQ = $db->query('SELECT queue_name FROM pbx_queues WHERE is_active = 1')->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $targetQ = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($input['queue_name'] ?? ''));
        $staticQ = QueueHelper::staticQueuesOf($userExt);
        if ($targetQ !== '' && in_array($targetQ, $staticQ, true)) {
            mobileJson(['success' => false, 'error' => t('api_cc.err_static')], 422);
        }
        $queuesToLeave = array_diff($targetQ !== '' ? [$targetQ] : $allQ, $staticQ);
        foreach ($queuesToLeave as $qn) {
            QueueHelper::setMembership($userExt, (string)$qn, false);
        }
        $stillLoggedIn = ($staticQ !== []);
        if (!$stillLoggedIn && $targetQ !== '') {
            $remainingOut = [];
            @exec('asterisk -rx ' . escapeshellarg('queue show'), $remainingOut);
            foreach ($remainingOut as $line) {
                if (preg_match('/(?:PJSIP|Local)\/' . preg_quote($userExt, '/') . '\b/i', $line)) {
                    $stillLoggedIn = true;
                    break;
                }
            }
        }
        if (!$stillLoggedIn) {
            withAgentPauseLock($db, $userExt, static function () use ($db, $userExt): void {
                $db->prepare("UPDATE cc_pause_logs SET end_time = NOW(), duration = TIMESTAMPDIFF(SECOND, start_time, NOW()), status = 'COMPLETED' WHERE agent_extension = ? AND status = 'PAUSED'")
                   ->execute([$userExt]);
            });
        }
        $message = ($staticQ === []) ? t('api_cc.logged_out') : t('api_cc.logged_out_dynamic');
        break;

    case 'pause':
        $reason = trim((string)($input['reason'] ?? 'Break'));
        if ($reason === '') {
            $reason = 'Break';
        }
        QueueHelper::pauseInAsterisk($userExt, $reason);
        withAgentPauseLock($db, $userExt, static function () use ($db, $userExt, $userName, $reason): void {
            $db->prepare("UPDATE cc_pause_logs SET end_time = NOW(), duration = TIMESTAMPDIFF(SECOND, start_time, NOW()), status = 'COMPLETED' WHERE agent_extension = ? AND status = 'PAUSED'")
               ->execute([$userExt]);
            $db->prepare("INSERT INTO cc_pause_logs (agent_extension, agent_name, pause_reason, start_time, status) VALUES (?, ?, ?, NOW(), 'PAUSED')")
               ->execute([$userExt, $userName, $reason]);
        });
        require_once __DIR__ . '/../../src/services/LampService.php';
        LampService::refresh();
        try {
            require_once __DIR__ . '/../../src/services/WebhookService.php';
            WebhookService::emit('queue.member_paused', [
                'extension'  => $userExt,
                'paused'     => true,
                'reason'     => $reason,
                'queue_name' => null,
            ]);
        } catch (Throwable) {
        }
        $message = sprintf(t('api_cc.break_started'), $reason);
        break;

    case 'unpause':
        @exec('asterisk -rx ' . escapeshellarg("queue unpause member Local/$userExt@from-internal-pbx/n"));
        @exec('asterisk -rx ' . escapeshellarg("queue unpause member PJSIP/$userExt"));
        withAgentPauseLock($db, $userExt, static function () use ($db, $userExt): void {
            $db->prepare("UPDATE cc_pause_logs SET end_time = NOW(), duration = TIMESTAMPDIFF(SECOND, start_time, NOW()), status = 'COMPLETED' WHERE agent_extension = ? AND status = 'PAUSED'")
               ->execute([$userExt]);
        });
        require_once __DIR__ . '/../../src/services/LampService.php';
        LampService::refresh();
        try {
            require_once __DIR__ . '/../../src/services/WebhookService.php';
            WebhookService::emit('queue.member_paused', [
                'extension'  => $userExt,
                'paused'     => false,
                'queue_name' => null,
            ]);
        } catch (Throwable) {
        }
        $message = t('api_cc.logged_in');
        break;

    case 'toggle_queue':
        $qName = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($input['queue_name'] ?? ''));
        $doLogin = !empty($input['login']);
        if ($qName === '') {
            mobileJson(['success' => false, 'error' => t('api_cc.err_queue_ext')], 422);
        }
        if ($doLogin && !QueueHelper::isAssignedMember($userExt, $qName)) {
            mobileJson(['success' => false, 'error' => sprintf(t('api_cc.err_not_in_queue'), $userExt, $qName)], 422);
        }
        if (!$doLogin && QueueHelper::isStaticMember($userExt, $qName)) {
            mobileJson(['success' => false, 'error' => t('api_cc.err_static')], 422);
        }
        QueueHelper::setMembership($userExt, $qName, $doLogin);
        $message = $doLogin ? sprintf(t('api_cc.queue_login'), $qName) : sprintf(t('api_cc.queue_logout'), $qName);
        break;

    default:
        mobileJson(['success' => false, 'error' => t('api_cc.err_unknown_action')], 400);
}

CcAsteriskSnapshot::invalidate();
CcLiveSignal::publish('agent-edit');
mobileJson($buildSnapshot($message));
