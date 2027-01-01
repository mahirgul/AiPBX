<?php
/**
 * AI → Cloud services API (admin only).
 *   POST action=test provider=   → a cheap authenticated call; form fields typed but not yet saved override the stored account
 *   POST action=discover provider= [refresh=1] → the provider's models and what each is for (cached 15 minutes)
 *   POST action=voices provider= [voice_kind=realtime|tts] → the voices for the account's Realtime or TTS model
 */
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../src/core/PluginManager.php';
require_once __DIR__ . '/../src/services/ai/CloudAiService.php';
require_once __DIR__ . '/../src/services/ai/AiAccountTester.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if (!hasModulePermission('ai_cloud', 'edit') && !userHasRole('admin')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method Not Allowed']);
    exit;
}
if (!verifyCSRFToken($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => t('common.invalid_csrf')]);
    exit;
}
session_write_close();

try {
    $action = (string) ($_POST['action'] ?? '');
    $id = (string) ($_POST['provider'] ?? '');
    $isNew = !empty($_POST['is_new']);
    if (!in_array($action, ['test', 'discover', 'voices'], true)) {
        throw new CloudAiException('Unknown action');
    }
    $isLocalLoopback = AiAccountStore::isLoopbackLocal($id, $_POST);
    if ($isLocalLoopback ? !PluginManager::isEnabled('ailocal') : !PluginManager::isEnabled('aicloud')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => $isLocalLoopback ? t('ai_local.plugin_disabled', 'Local AI plugin is disabled.') : t('ai_cloud.plugin_disabled', 'Cloud AI plugin is disabled.')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!CloudAiService::configuredForTest($id, $_POST, $isNew)) {
        throw new CloudAiException(t('ai_tts.not_configured'));
    }
    if ($action === 'voices') {
        $kind = ($_POST['voice_kind'] ?? '') === 'tts' ? 'tts' : 'realtime';
        $voices = $kind === 'tts'
            ? CloudAiService::ttsVoices($id, $_POST, $isNew)
            : CloudAiService::realtimeVoices($id, $_POST, $isNew);
        echo json_encode(['success' => true, 'voices' => $voices], JSON_UNESCAPED_UNICODE);
    } elseif ($action === 'discover') {
        $res = CloudAiService::discoverModels($id, $_POST, !empty($_POST['refresh']), $isNew);
        echo json_encode(['success' => true, 'models' => $res['models'], 'kinds' => (object) $res['kinds'], 'cached' => $res['cached']], JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode(['success' => true, 'message' => AiAccountTester::test($id, $_POST, $isNew)], JSON_UNESCAPED_UNICODE);
    }
} catch (AiGatewayException $e) {
    echo json_encode(['success' => false, 'error' => mb_substr($e->userMessage(), 0, 300)], JSON_UNESCAPED_UNICODE);
} catch (CloudAiException|TtsException $e) {
    echo json_encode(['success' => false, 'error' => mb_substr($e->getMessage(), 0, 300)], JSON_UNESCAPED_UNICODE);
} catch (\Throwable $e) {
    error_log('ai_cloud API error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => t('ai_gateway.error_unavailable')], JSON_UNESCAPED_UNICODE);
}
