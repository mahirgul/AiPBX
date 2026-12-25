<?php
/**
 * Voicemail as text for the voicemail scripts (bin/voicemail_mail.php,
 * bin/voicemail_notify.php), which run as the asterisk user and cannot read
 * the AI keys: they ask here, on this server only, signed (X-AiPBX-Internal,
 * VoicemailAiService::internalToken). Answers {"transcript", "summary"} of the
 * requested queue job or newest INBOX message of the mailbox, or {} when unavailable.
 */
if (!defined('AIPBX_NO_SESSION')) {
    define('AIPBX_NO_SESSION', true);
}
require_once __DIR__ . '/../src/core/LoopbackAuth.php';
header('Content-Type: application/json');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !LoopbackAuth::isStrictLoopback()) {
    http_response_code(403);
    echo '{}';
    exit;
}
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../src/services/VoicemailAiService.php';

try {
    $expected = VoicemailAiService::internalToken();
} catch (\Throwable $e) {
    http_response_code(500);
    echo '{}';
    exit;
}
if (!hash_equals($expected, (string) ($_SERVER['HTTP_X_AIPBX_INTERNAL'] ?? ''))) {
    http_response_code(403);
    echo '{}';
    exit;
}
$mailbox = preg_replace('/[^0-9]/', '', (string) ($_POST['mailbox'] ?? ''));
$jobId = max(0, (int) ($_POST['job_id'] ?? 0));
$r = $mailbox !== '' ? VoicemailAiService::forNewest($mailbox, $jobId) : null;
echo json_encode($r ?? new stdClass(), JSON_UNESCAPED_UNICODE);
