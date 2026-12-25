<?php

declare(strict_types=1);

/**
 * Loopback API endpoint for the [app-meeting-guest] dialplan context.
 * Called by Asterisk CURL() when a browser participant of /meet/{token} calls a room.
 * Returns "JOIN:<participant limit>", or "DENY" when the call must be refused.
 */
if (!defined('AIPBX_NO_SESSION')) {
    define('AIPBX_NO_SESSION', true);
}
require_once dirname(__DIR__) . '/src/core/LoopbackAuth.php';
if (!LoopbackAuth::isStrictLoopback()) {
    http_response_code(403);
    echo "DENY\n";
    exit(0);
}

require_once dirname(__DIR__) . '/config.php';
if (!LoopbackAuth::verifyDialplan('meeting_join_check')) {
    http_response_code(403);
    echo "DENY\n";
    exit(0);
}
require_once dirname(__DIR__) . '/src/services/MeetingService.php';

$room = preg_replace('/[^0-9]/', '', (string)($_GET['room'] ?? '')) ?? '';
$token = preg_replace('/[^a-zA-Z0-9_]/', '', (string)($_GET['token'] ?? '')) ?? '';

$limit = MeetingService::joinCheck($token, $room);
echo ($limit > 0 ? "JOIN:{$limit}" : 'DENY') . "\n";
exit(0);
