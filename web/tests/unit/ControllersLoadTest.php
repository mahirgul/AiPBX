<?php

use PHPUnit\Framework\TestCase;

/**
 * Every routed controller class can be loaded. A clash with BaseController
 * (a private method named like a protected one) is a fatal error only when
 * the page is opened, so no other test would see it.
 */
final class ControllersLoadTest extends TestCase
{
    public function testEveryRoutedControllerLoads(): void
    {
        $routes = require __DIR__ . '/../../src/routes.php';
        $classes = [];
        foreach ($routes as $r) {
            if (is_array($r) && !empty($r['controller'])) {
                $classes[$r['controller']] = true;
            }
        }
        $this->assertNotEmpty($classes);
        foreach (array_keys($classes) as $class) {
            $this->assertTrue(class_exists($class), "$class does not load");
        }
    }

    /**
     * Issue #261 regression guard: controllers calling PBXHelper:: must load
     * web/src/helpers.php themselves (it is not in Composer's classmap) instead
     * of relying on another file having required it earlier in the request.
     */
    public function testControllersUsingPbxHelperLoadItInIsolation(): void
    {
        $controllersDir = realpath(__DIR__ . '/../../src/controllers');
        $this->assertNotFalse($controllersDir);

        $autoload = realpath(__DIR__ . '/../../vendor/autoload.php');
        $this->assertNotFalse($autoload);

        $files = glob($controllersDir . '/*.php') ?: [];
        $checked = 0;
        $failures = [];

        foreach ($files as $file) {
            $src = (string) file_get_contents($file);
            if (!str_contains($src, 'PBXHelper::')) {
                continue;
            }
            $checked++;
            $script = sprintf(
                'require %s; require %s; echo class_exists("PBXHelper", false) ? "OK" : "MISSING";',
                var_export($autoload, true),
                var_export($file, true)
            );
            $cmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1';
            $out = [];
            $code = 0;
            exec($cmd, $out, $code);
            $joined = trim(implode("\n", $out));
            if ($code !== 0 || !str_ends_with($joined, 'OK')) {
                $failures[] = basename($file) . ": exit={$code} output={$joined}";
            }
        }

        $this->assertGreaterThan(0, $checked, 'Expected at least one controller using PBXHelper::');
        $this->assertSame([], $failures, "Controllers using PBXHelper:: failed isolated load:\n" . implode("\n", $failures));
    }
}
