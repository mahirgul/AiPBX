#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/src/core/PluginManager.php';

$result = PluginManager::updateInstalledCatalogPluginsCli(true);
echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
exit(empty($result['errors']) ? 0 : 1);
