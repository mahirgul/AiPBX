<?php

declare(strict_types=1);

define('AIPBX_API_PASSIVE_SESSION', true);
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../src/repositories/ExtensionRepository.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!userHasRole('admin')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => t('api.err_no_permission')], JSON_THROW_ON_ERROR);
    return;
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_abort();
}

$pjsipStatuses = ExtensionRepository::livePjsipStatuses();
$statuses = [];
foreach (ExtensionRepository::allWithExtension() as $extRow) {
    $ext = (string) ($extRow['extension'] ?? '');
    if ($ext === '') {
        continue;
    }
    $statuses[$ext] = ExtensionRepository::statusMeta(
        ExtensionRepository::resolveStatus($ext, $pjsipStatuses)
    );
}

echo json_encode([
    'success' => true,
    'statuses' => $statuses,
], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
