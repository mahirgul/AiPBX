<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../src/services/CdrAiService.php';
requireLogin();

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

$user = getCurrentUser();
$role = userEffectiveRole();

if ($role !== 'admin'
    && !hasModulePermission('cdr_reports', 'view')
    && !hasModulePermission('cc_reports', 'view')
    && !hasModulePermission('my_phone', 'view')) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Access denied']);
    exit;
}

$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
if ($id <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid ID']);
    exit;
}

$cdr = CdrAiService::resolveRecording($id);
if (!$cdr) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Record not found']);
    exit;
}

$userExt = (string) ($user['extension'] ?? '');
$isOwnCall = ($userExt !== '' && ($cdr['agent_extension'] === $userExt || $cdr['caller_num'] === $userExt));
$canListenGlobal = ($role === 'admin')
    || (!empty($user['can_listen_recordings']) && !empty($user['can_view_all_cdrs']));
$canListenSupervised = false;
if (!$canListenGlobal && !$isOwnCall && !empty($user['can_listen_recordings']) && userHasRole('cc_manager')) {
    $supervisedExts = CcBoardRepository::supervisedMemberExtensions($user, $userExt);
    $canListenSupervised = $supervisedExts === null
        || in_array((string) ($cdr['agent_extension'] ?? ''), $supervisedExts, true)
        || in_array((string) ($cdr['caller_num'] ?? ''), $supervisedExts, true);
}

if (!$canListenGlobal && !$canListenSupervised && !$isOwnCall) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Access denied']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (array_diff(userRoles(), ['read_only_admin']) === []) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Access denied']);
        exit;
    }
    $canTriggerAi = ($role === 'admin')
        || hasModulePermission('cdr_reports', 'edit')
        || hasModulePermission('cc_reports', 'edit')
        || hasModulePermission('ai_call_analysis', 'edit')
        || $isOwnCall;
    if (!$canTriggerAi) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Access denied']);
        exit;
    }
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => t('common.invalid_csrf')]);
        exit;
    }
    session_write_close();
    $lang = (string) ($_POST['lang'] ?? '');
    if (!isset(CloudAiService::languages()[$lang])) {
        $lang = CdrAiService::defaultLanguage();
    }
    $force = !empty($_POST['force']);
    require_once __DIR__ . '/../src/services/ai/AiJobService.php';
    $jobId = CdrAiService::enqueue((string) $id, ['lang' => $lang, 'force' => $force, 'source' => 'manual']);
    $job = AiJobService::claimById($jobId, 'web-cdr:' . getmypid(), 180);
    $item = null;
    $reason = null;
    if ($job !== null) {
        $leaseOwner = (string) ($job['lease_owner'] ?? '');
        try {
            $result = CdrAiService::processJob($job);
            if ($result['status'] === 'succeeded') {
                if (AiJobService::complete($jobId, $result, $leaseOwner)) {
                    $item = CdrAiService::find($id);
                }
            } else {
                $reason = isset($result['reason']) ? (string) $result['reason'] : 'skipped';
                AiJobService::fail($jobId, $reason, false, $leaseOwner);
            }
        } catch (\Throwable $e) {
            $reason = 'provider_error';
            AiJobService::fail($jobId, $e->getMessage(), false, $leaseOwner);
        }
    } elseif (!$force) {
        $found = CdrAiService::find($id);
        if ($found !== null && $found['transcript'] !== '') {
            $item = $found;
        }
    }
    if ($item !== null) {
        // The words of a recorded call were read out (maybe by a cloud service): who, which call, which engine.
        writeAuditLog(null, 'cdr', $id, 'Call record: ' . $cdr['caller_num'] . ' transcribed (' . $item['engine'] . ')', 'create', $user['id'] ?? null);
    }
    $errorMsg = null;
    if ($item === null) {
        $errorMsg = match ($reason) {
            'quota_exceeded' => t('ai_cloud.err_quota_exceeded'),
            'cloud_blocked' => t('ai_gateway.error_privacy'),
            'plugin_disabled' => t('ai_cloud.plugin_disabled'),
            default => t('cdr_reports.ai_failed'),
        };
    }
    echo json_encode([
        'ok' => $item !== null,
        'item' => $item,
        'reason' => $item === null ? $reason : null,
        'error' => $errorMsg,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

session_write_close();
echo json_encode(['ok' => true, 'item' => CdrAiService::find($id)], JSON_UNESCAPED_UNICODE);
