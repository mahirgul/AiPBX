#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Directory User Lifecycle Sync CLI runner (Entra ID & LDAP/AD).
 * Usage: php /opt/aipbx/web/bin/directory_sync.php [--force] [--dry-run] [--source=ID]
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/src/services/DirectorySyncService.php';

$force = false;
$dryRun = false;
$onlySourceId = null;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if ($arg === '--force') {
        $force = true;
    } elseif ($arg === '--dry-run') {
        $dryRun = true;
    } elseif (str_starts_with($arg, '--source=')) {
        $id = (int)substr($arg, strlen('--source='));
        if ($id > 0) {
            $onlySourceId = $id;
        }
    }
}

$db = getDB();
$lockStmt = $db->prepare('SELECT GET_LOCK(?, 0)');
$lockStmt->execute(['aipbx.directory_sync']);
if ((int)$lockStmt->fetchColumn() !== 1) {
    exit(0);
}

$hadError = false;
try {
    $results = DirectorySyncService::runDue($force, $onlySourceId, $dryRun);
    foreach ($results as $r) {
        $name = (string)($r['source_name'] ?? ('#' . ($r['source_id'] ?? 0)));
        if (empty($r['ok'])) {
            $hadError = true;
            fwrite(STDERR, sprintf("[directory_sync] %s ERROR: %s\n", $name, (string)($r['error'] ?? 'failed')));
            continue;
        }
        if (!empty($r['dry_run'])) {
            $c = $r['counts'] ?? [];
            echo sprintf(
                "[directory_sync] %s DRY-RUN: upstream=%d create=%d update=%d deactivate=%d unchanged=%d warnings=%d\n",
                $name,
                (int)($c['upstream'] ?? 0),
                (int)($c['create'] ?? 0),
                (int)($c['update'] ?? 0),
                (int)($c['deactivate'] ?? 0),
                (int)($c['unchanged'] ?? 0),
                (int)($c['warnings'] ?? 0)
            );
        } else {
            $s = $r['summary'] ?? [];
            echo sprintf(
                "[directory_sync] %s status=%s created=%d updated=%d deactivated=%d unchanged=%d warnings=%d\n",
                $name,
                (string)($r['status'] ?? 'ok'),
                (int)($s['created'] ?? 0),
                (int)($s['updated'] ?? 0),
                (int)($s['deactivated'] ?? 0),
                (int)($s['unchanged'] ?? 0),
                (int)($s['warnings'] ?? 0)
            );
        }
    }
} finally {
    try {
        $db->prepare('DO RELEASE_LOCK(?)')->execute(['aipbx.directory_sync']);
    } catch (\Throwable $e) {
    }
}

exit($hadError ? 1 : 0);
