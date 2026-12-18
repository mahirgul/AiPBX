<?php
declare(strict_types=1);

/**
 * Admin actions on /plugins/ai-engineer: hand the phones over, take them back,
 * mark notices read, or add a test notice.
 */

require_once dirname(__DIR__) . '/lib/AiEngineer.php';

return static function (string $slug, array $settings): array {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_POST['ai_action'])) {
        return [];
    }
    $csrf = (string) ($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!verifyCSRFToken($csrf)) {
        return ['error' => 'Invalid security token.'];
    }
    $action = (string) $_POST['ai_action'];
    try {
        if ($action === 'handoff') {
            $change = \AiEngineerHandoff::handOff();
            return ['message' => sprintf('Phones handed from %s to %s (%s).', $change['from'], $change['to'], $change['reason'])];
        }
        if ($action === 'take_back') {
            $change = \AiEngineerHandoff::takeBack();
            return ['message' => sprintf('Phones handed from %s to %s (%s).', $change['from'], $change['to'], $change['reason'])];
        }
        if ($action === 'mark_read') {
            \AiEngineer::markAllRead();
            return ['message' => 'All notices are marked as read.'];
        }
        if ($action === 'test_notice') {
            \AiEngineer::notify('info', 'Test notice', 'This is a test notice from the AI engineer. No health check failed.', 'test');
            return ['message' => 'Test notice added.'];
        }
        if ($action === 'clear_chat') {
            \AiEngineer::clearHistory();
            return ['message' => 'This session conversation is cleared.'];
        }
    } catch (\Throwable $e) {
        return ['error' => $e->getMessage()];
    }
    return [];
};
