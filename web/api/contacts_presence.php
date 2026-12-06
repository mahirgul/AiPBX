<?php

declare(strict_types=1);

define('AIPBX_API_PASSIVE_SESSION', ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET');
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../src/repositories/MyPhoneRepository.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$reply = static function (array $body, int $status = 200): void {
    http_response_code($status);
    echo json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
};

$user = getCurrentUser();
$userId = (int) ($user['id'] ?? 0);
if (!$userId || !hasModulePermission('my_phone', 'view')) {
    $reply(['success' => false, 'error' => t('api.err_no_permission')], 403);
    return;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'GET') {
    session_abort();
    $snapshot = MyPhoneRepository::getContactsSnapshot($userId);
    $reply([
        'success' => true,
        'contacts' => $snapshot['contacts'],
        'counts' => $snapshot['counts'],
    ]);
    return;
}

if ($method === 'POST') {
    $csrf = $_POST['csrf_token'] ?? '';
    if (!is_string($csrf) || !verifyCSRFToken($csrf)) {
        $reply(['success' => false, 'error' => t('common.invalid_csrf')], 403);
        return;
    }

    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'toggle_favorite') {
        $targetId = filter_var($_POST['target_user_id'] ?? null, FILTER_VALIDATE_INT);
        if ($targetId === false || $targetId <= 0) {
            $reply(['success' => false, 'error' => t('api.err_param')], 400);
            return;
        }
        $result = MyPhoneRepository::toggleFavorite($userId, $targetId);
        if ($result === null) {
            $reply(['success' => false, 'error' => t('common.not_found')], 404);
            return;
        }
        $reply(['success' => true, 'is_favorite' => $result]);
        return;
    }

    $reply(['success' => false, 'error' => t('api.err_invalid_action')], 400);
    return;
}

$reply(['success' => false, 'error' => t('api.err_invalid_action')], 405);
