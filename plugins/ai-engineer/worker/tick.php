<?php
declare(strict_types=1);

/**
 * Worker tick: every few minutes, read the latest health check results and
 * turn warn/fail results into deduplicated engineer notices.
 *
 * The webhook worker calls this every ~2 s. A small clock in the plugin KV
 * store keeps the real work to once every 5 minutes.
 */

require_once dirname(__DIR__) . '/lib/AiEngineer.php';

return static function (string $slug, array $settings): void {
    if (($settings['enabled'] ?? '0') !== '1') {
        return;
    }
    $last = \PluginManager::kvGet($slug, 'watch', 'last_run');
    $lastAt = (int) (($last['value']['at'] ?? 0));
    if (time() - $lastAt < 300) {
        return;
    }
    \PluginManager::kvSet($slug, 'watch', 'last_run', ['at' => time()]);
    \AiEngineer::watch();
};
