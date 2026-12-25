<?php

declare(strict_types=1);

/**
 * Loopback endpoint for [sub-queue-survey]: Asterisk stores the score (1-5) a caller gave after
 * a queue agent hung up. Answers "OK" or "NO".
 */
if (!defined('AIPBX_NO_SESSION')) {
    define('AIPBX_NO_SESSION', true);
}
require_once dirname(__DIR__) . '/src/core/LoopbackAuth.php';
if (!LoopbackAuth::isStrictLoopback()) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'NO';
    exit(0);
}

require_once dirname(__DIR__) . '/config.php';
if (!LoopbackAuth::verifyDialplan('queue_survey')) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'NO';
    exit(0);
}

header('Content-Type: text/plain; charset=utf-8');
$queue = (string) preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($_GET['q'] ?? ''));
$score = (int) ($_GET['s'] ?? 0);
if ($queue === '' || $score < 1 || $score > 5) {
    echo 'NO';
    exit(0);
}
try {
    $agent = substr((string) preg_replace('/[^0-9]/', '', (string) ($_GET['a'] ?? '')), 0, 20);
    $caller = substr((string) preg_replace('/[^0-9]/', '', (string) ($_GET['c'] ?? '')), 0, 32);
    $uniqueid = substr((string) preg_replace('/[^0-9.]/', '', (string) ($_GET['u'] ?? '')), 0, 64);

    // The caller is kept so a privacy request (or the retention job) can clear it with the call data.
    $db = getDB();
    $db->prepare('INSERT IGNORE INTO queue_survey_results (queue_name, agent, caller, score, uniqueid) VALUES (?, ?, ?, ?, ?)')->execute([
        $queue,
        $agent,
        $caller,
        $score,
        $uniqueid,
    ]);

    echo 'OK';
} catch (\Throwable $e) {
    error_log('[queue_survey] ' . $e->getMessage());
    echo 'NO';
}
