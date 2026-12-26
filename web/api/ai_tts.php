<?php
/**
 * AI → Cloud TTS API (module ai_tts).
 *   GET  ?action=voices&provider=ID[&refresh=1]   voices of a configured provider
 *   GET  ?action=audio&id=N[&download=1]          the MP3 of a history entry
 *   POST action=synthesize         provider, voice, language, text, speed
 *   POST action=generate_music     provider, prompt, duration_sec, instrumental, model_id
 *   POST action=save_announcement  id, sound_name, title
 *   POST action=save_moh           id, moh_class, file_name
 */
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../src/services/AiTtsService.php';

$action = $_GET['action'] ?? $_POST['action'] ?? '';

function aiTtsJson(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!hasModulePermission('ai_tts', 'view')) {
    aiTtsJson(['success' => false, 'error' => 'Unauthorized'], 403);
}

if ($action === 'audio') {
    session_write_close();
    $id = (int) ($_GET['id'] ?? 0);
    $path = AiTtsService::audioPath($id);
    $baseDir = realpath(AiTtsService::audioDir());
    $realPath = ($id > 0 && is_file($path) && !is_link($path)) ? realpath($path) : false;
    if ($id <= 0 || !AiTtsService::get($id) || $baseDir === false || $realPath === false || !str_starts_with($realPath, $baseDir . '/')) {
        http_response_code(404);
        exit;
    }
    header('X-Content-Type-Options: nosniff');
    header('Content-Type: audio/mpeg');
    header('Content-Length: ' . filesize($realPath));
    header('Cache-Control: private, max-age=3600');
    if (!empty($_GET['download'])) {
        header('Content-Disposition: attachment; filename="tts-' . $id . '.mp3"');
    }
    readfile($realPath);
    exit;
}

if ($action === 'voices' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (!PluginState::isEnabled('ai-tts')) {
        aiTtsJson(['success' => false, 'plugin_disabled' => true, 'error' => t('ai_tts.plugin_disabled')]);
    }
    session_write_close();
    try {
        $prov = AiTtsService::resolveProvider((string) ($_GET['provider'] ?? ''));
        aiTtsJson(['success' => true, 'voices' => AiTtsService::voices($prov, false)]);
    } catch (TtsException|CloudAiException|LocalAiException $e) {
        aiTtsJson(['success' => false, 'error' => mb_substr($e->getMessage(), 0, 300)]);
    } catch (\Throwable $e) {
        error_log('ai_tts voices error: ' . $e->getMessage());
        aiTtsJson(['success' => false, 'error' => t('ai_gateway.error_unavailable')]);
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    aiTtsJson(['success' => false, 'error' => 'POST required'], 405);
}
if (!verifyCSRFToken($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
    aiTtsJson(['success' => false, 'error' => t('common.invalid_csrf')], 403);
}
if (!hasModulePermission('ai_tts', 'edit')) {
    aiTtsJson(['success' => false, 'error' => 'Unauthorized'], 403);
}
if (is_file(__DIR__ . '/../src/core/PluginManager.php')) {
    require_once __DIR__ . '/../src/core/PluginManager.php';
    if (!PluginManager::isEnabled('ai-tts')) {
        aiTtsJson(['success' => false, 'error' => t('ai_tts.plugin_disabled')], 403);
    }
}
session_write_close();

try {
    if ($action === 'voices') {
        $prov = AiTtsService::resolveProvider((string) ($_POST['provider'] ?? ''));
        aiTtsJson(['success' => true, 'voices' => AiTtsService::voices($prov, !empty($_POST['refresh']))]);
    }
    if ($action === 'synthesize') {
        // Long texts take several provider calls.
        @set_time_limit(300);
        $row = AiTtsService::synthesize(
            (string) ($_POST['provider'] ?? ''),
            (string) ($_POST['voice'] ?? ''),
            (string) ($_POST['language'] ?? ''),
            (string) ($_POST['text'] ?? ''),
            (float) ($_POST['speed'] ?? 1)
        );
        aiTtsJson(['success' => true, 'item' => $row]);
    }
    if ($action === 'generate_music') {
        @set_time_limit(300);
        $row = AiTtsService::generateMusic(
            (string) ($_POST['provider'] ?? ''),
            (string) ($_POST['prompt'] ?? ''),
            (int) ($_POST['duration_sec'] ?? 60),
            ($_POST['instrumental'] ?? '1') !== '0',
            (string) ($_POST['model_id'] ?? 'music_v1')
        );
        aiTtsJson(['success' => true, 'item' => $row]);
    }
    if ($action === 'save_announcement') {
        if (!userHasRole('admin') && !hasModulePermission('sounds', 'edit')) {
            aiTtsJson(['success' => false, 'error' => 'Unauthorized'], 403);
        }
        $file = AiTtsService::saveAsAnnouncement((int) ($_POST['id'] ?? 0), (string) ($_POST['sound_name'] ?? ''), (string) ($_POST['title'] ?? ''));
        aiTtsJson(['success' => true, 'announcement' => $file, 'message' => sprintf(t('ai_tts.msg_saved_announcement'), $file)]);
    }
    if ($action === 'save_moh') {
        if (!userHasRole('admin') && !hasModulePermission('sounds', 'edit')) {
            aiTtsJson(['success' => false, 'error' => 'Unauthorized'], 403);
        }
        $saved = AiTtsService::saveAsMoh(
            (int) ($_POST['id'] ?? 0),
            (string) ($_POST['moh_class'] ?? 'default'),
            (string) ($_POST['file_name'] ?? '')
        );
        aiTtsJson(['success' => true, 'moh' => $saved, 'message' => sprintf(t('ai_tts.msg_saved_moh'), $saved)]);
    }
} catch (TtsException|CloudAiException|LocalAiException $e) {
    aiTtsJson(['success' => false, 'error' => mb_substr($e->getMessage(), 0, 300)]);
} catch (\Throwable $e) {
    error_log('ai_tts API error: ' . $e->getMessage());
    aiTtsJson(['success' => false, 'error' => t('ai_gateway.error_unavailable')]);
}
aiTtsJson(['success' => false, 'error' => 'Invalid action'], 400);
