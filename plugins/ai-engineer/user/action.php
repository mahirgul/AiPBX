<?php
declare(strict_types=1);

/**
 * POST actions for /apps/ai-engineer. The core checks the CSRF token before
 * this file runs. Returns ['json' => ...] so the page script gets JSON back.
 */

require_once dirname(__DIR__) . '/lib/AiEngineer.php';

return static function (string $slug, array $settings, array $user): array {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return ['json' => ['success' => false, 'error' => 'Method not allowed.']];
    }
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'chat') {
            $res = \AiEngineer::chatSend(
                (string) ($_POST['message'] ?? ''),
                (string) ($_POST['turn_id'] ?? '')
            );
            return ['json' => $res];
        }
        if ($action === 'mark_read') {
            \AiEngineer::markAllRead();
            return ['json' => ['success' => true]];
        }
        if ($action === 'clear_chat') {
            \AiEngineer::clearHistory();
            return ['json' => ['success' => true]];
        }
    } catch (\Throwable $e) {
        return ['json' => ['success' => false, 'error' => mb_substr($e->getMessage(), 0, 300)]];
    }
    return ['json' => ['success' => false, 'error' => 'Unknown action.']];
};
