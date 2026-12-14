<?php
/**
 * The web phone's transfer / consultation box: phone book entries matching a
 * name, company or number, with their numbers.
 * GET ?q= → {success, contacts: [{name, company, numbers: [{label, number}]}]}
 */
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../src/services/PhonebookService.php';

header('Content-Type: application/json; charset=utf-8');
session_write_close();

$q = trim((string) ($_GET['q'] ?? ''));
$browse = !empty($_GET['list']);
if (!hasModulePermission('phonebook', 'view') || (!$browse && mb_strlen($q) < 1)) {
    echo json_encode(['success' => true, 'contacts' => []]);
    return;
}
[$rows] = PhonebookService::search(mb_substr($q, 0, 64), 8, 0);
$out = [];
foreach ($rows as $r) {
    if (empty($r['numbers'])) {
        continue;
    }
    $out[] = [
        'name' => (string) $r['display_name'],
        'company' => (string) ($r['company'] ?? ''),
        'numbers' => array_map(fn ($n) => [
            'label' => in_array($n['label'], PhonebookService::LABELS, true) ? t('phonebook.label_' . $n['label']) : (string) $n['label'],
            'number' => (string) $n['number'],
        ], $r['numbers']),
    ];
}
echo json_encode(['success' => true, 'contacts' => $out], JSON_UNESCAPED_UNICODE);
