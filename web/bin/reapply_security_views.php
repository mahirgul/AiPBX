#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Canonical post-restore / post-HA security-view re-applier.
 *
 * Re-creates all AiPBX privilege-boundary views (`v_chat_users`,
 * `v_chat_settings`, `v_export_*`) using migrator credentials so uploaded
 * backup dumps or cross-host HA syncs cannot downgrade `SQL SECURITY INVOKER`,
 * tamper view projections, or leave stale DEFINER accounts (ERROR 1449).
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

$cliArgs = is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [];
$envName = in_array('--testing', $cliArgs, true) ? 'testing' : 'production';

$config = require dirname(__DIR__) . '/phinx.php';
require_once dirname(__DIR__) . '/src/db/SecurityViews.php';

$dbCfg = $config['environments'][$envName] ?? null;
if (!is_array($dbCfg) || empty($dbCfg['name']) || empty($dbCfg['user']) || ($dbCfg['pass'] ?? '') === '') {
    fwrite(STDERR, "ERROR: Database migrator credentials are not available for environment '{$envName}'\n");
    exit(1);
}

$host = (string) ($dbCfg['host'] ?? 'localhost');
$port = (int) ($dbCfg['port'] ?? 3306);
$name = (string) $dbCfg['name'];
$dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $name);

$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];
if (!empty($dbCfg['mysql_attr_ssl_ca'])) {
    $options[PDO::MYSQL_ATTR_SSL_CA] = (string) $dbCfg['mysql_attr_ssl_ca'];
    if (array_key_exists('mysql_attr_ssl_verify_server_cert', $dbCfg)) {
        $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = (bool) $dbCfg['mysql_attr_ssl_verify_server_cert'];
    }
}

try {
    $pdo = new PDO($dsn, (string) $dbCfg['user'], (string) $dbCfg['pass'], $options);
    $applied = SecurityViews::reapply($pdo);
    echo 'OK: reapplied ' . count($applied) . " security view(s)\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}
