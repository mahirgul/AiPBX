<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Axiomatic Design layer test for the portal kernel (Phase 3).
 *
 * Verifies the Design Matrix across kernel layers stays strictly Lower Triangular
 * (Decoupled): lower layers NEVER import or reference higher layers, and the
 * require_once graph across kernel files contains zero cycles.
 *
 * Layer hierarchy:
 *   L0 (pure config & primitives): config.php, ProxyTrust.php, PortalHooks.php, PortalSecrets.php
 *   L1 (low-level infra helpers):  PluginState.php, PendingSyncCounter.php, db_helper.php,
 *                                  file_helper.php, priv_helper.php, secret_box.php
 *   L2 (auth & HTTP/API kernel):   auth.php, BaseController.php, ApiResponse.php, ApiRequestContext.php
 */
final class KernelLayersTest extends TestCase
{
    private const WEB_ROOT = __DIR__ . '/../..';

    /** @var list<string> */
    private const L0_FILES = [
        'config.php',
        'src/core/ProxyTrust.php',
        'src/core/OutboundUrlGuard.php',
        'src/core/OutboundHttpClient.php',
        'src/core/PortalHooks.php',
        'src/core/PortalSecrets.php',
        'src/core/SpoolFile.php',
    ];

    /** @var list<string> */
    private const L1_FILES = [
        'src/core/PluginState.php',
        'src/core/PendingSyncCounter.php',
        'src/db_helper.php',
        'src/file_helper.php',
        'src/priv_helper.php',
        'src/secret_box.php',
    ];

    /** @var list<string> */
    private const L2_FILES = [
        'auth.php',
        'src/core/AuthReturnTo.php',
        'src/core/BaseController.php',
        'src/core/ApiResponse.php',
        'src/core/ApiRequestContext.php',
    ];

    /**
     * Collects all non-comment string literals and class/identifier tokens from a PHP file.
     *
     * @return array{strings: list<string>, identifiers: list<string>, requires: list<string>}
     */
    private static function analyzePhpFile(string $relPath): array
    {
        $absPath = self::WEB_ROOT . '/' . $relPath;
        self::assertFileExists($absPath, "Kernel file missing: {$relPath}");
        $code = (string) file_get_contents($absPath);
        $tokens = token_get_all($code);

        $strings = [];
        $identifiers = [];
        $requires = [];

        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];
            if (!is_array($tok)) {
                continue;
            }
            $id = $tok[0];
            $text = $tok[1];

            if ($id === T_COMMENT || $id === T_DOC_COMMENT) {
                continue;
            }
            if ($id === T_CONSTANT_ENCAPSED_STRING) {
                $strings[] = trim($text, "'\"");
            } elseif ($id === T_STRING || $id === T_NAME_QUALIFIED || $id === T_NAME_FULLY_QUALIFIED) {
                $identifiers[] = ltrim($text, '\\');
            }

            if (in_array($id, [T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE], true)) {
                $stmtParts = [];
                for ($j = $i + 1; $j < $count; $j++) {
                    $t = $tokens[$j];
                    if ($t === ';') {
                        break;
                    }
                    if (is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING) {
                        $stmtParts[] = trim($t[1], "'\"");
                    }
                }
                if ($stmtParts !== []) {
                    $requires[] = implode('', $stmtParts);
                }
            }
        }

        return [
            'strings' => $strings,
            'identifiers' => $identifiers,
            'requires' => $requires,
        ];
    }

    public function testL0HasZeroUpwardReferences(): void
    {
        $forbiddenPathFragments = [
            'services/',
            'controllers/',
            'repositories/',
            'modules/',
            'helpers.php',
            'auth.php',
            'asterisk_sync.php',
            'ui_helpers.php',
            'PluginManager.php',
        ];
        $forbiddenClasses = [
            'ReverseProxyService',
            'LoginAlertService',
            'WebhookService',
            'WelcomeService',
            'BuiltinAiAgentService',
            'PluginManager',
            'BaseController',
            'DestinationRegistry',
        ];

        foreach (self::L0_FILES as $file) {
            $info = self::analyzePhpFile($file);
            foreach ($info['requires'] as $req) {
                foreach ($forbiddenPathFragments as $frag) {
                    $this->assertStringNotContainsString(
                        $frag,
                        $req,
                        "L0 file {$file} must not require higher-layer file '{$req}'"
                    );
                }
            }
            // Catch variable-indirected requires (e.g. $f = __DIR__ . '/modules/...'; require_once $f)
            // and string-encoded class_exists() lookups against higher layers.
            foreach ($info['strings'] as $str) {
                foreach ($forbiddenPathFragments as $frag) {
                    $this->assertStringNotContainsString(
                        $frag,
                        $str,
                        "L0 file {$file} must not reference higher-layer path '{$str}'"
                    );
                }
                foreach ($forbiddenClasses as $cls) {
                    $this->assertStringNotContainsString(
                        $cls,
                        $str,
                        "L0 file {$file} must not reference higher-layer class string '{$str}'"
                    );
                }
            }
            foreach ($forbiddenClasses as $cls) {
                $this->assertNotContains(
                    $cls,
                    $info['identifiers'],
                    "L0 file {$file} must not reference higher-layer class {$cls}"
                );
            }
        }
    }

    public function testL1HasZeroUpwardReferences(): void
    {
        $forbiddenPathFragments = [
            'services/',
            'controllers/',
            'repositories/',
            'asterisk_sync.php',
            'PluginManager.php',
            'ui_helpers.php',
        ];
        $forbiddenClasses = [
            'PluginManager',
            'BaseController',
            'ReverseProxyService',
            'LoginAlertService',
            'WebhookService',
        ];

        foreach (self::L1_FILES as $file) {
            $info = self::analyzePhpFile($file);
            foreach ($info['requires'] as $req) {
                foreach ($forbiddenPathFragments as $frag) {
                    $this->assertStringNotContainsString(
                        $frag,
                        $req,
                        "L1 file {$file} must not require higher-layer file '{$req}'"
                    );
                }
            }
            foreach ($forbiddenClasses as $cls) {
                $this->assertNotContains(
                    $cls,
                    $info['identifiers'],
                    "L1 file {$file} must not reference higher-layer class {$cls}"
                );
            }
        }
    }

    public function testL2HasZeroServiceOrPluginManagerCoupling(): void
    {
        $forbiddenPathFragments = [
            'services/',
            'controllers/',
            'asterisk_sync.php',
            'PluginManager.php',
        ];
        $forbiddenClasses = [
            'PluginManager',
            'ReverseProxyService',
            'WelcomeService',
            'BuiltinAiAgentService',
            'LoginAlertService',
            'WebhookService',
        ];

        foreach (self::L2_FILES as $file) {
            $info = self::analyzePhpFile($file);
            foreach ($info['requires'] as $req) {
                foreach ($forbiddenPathFragments as $frag) {
                    $this->assertStringNotContainsString(
                        $frag,
                        $req,
                        "L2 file {$file} must not require higher-layer file '{$req}'"
                    );
                }
            }
            foreach ($forbiddenClasses as $cls) {
                $this->assertNotContains(
                    $cls,
                    $info['identifiers'],
                    "L2 file {$file} must not reference higher-layer class {$cls}"
                );
            }
        }
    }

    public function testKernelRequireGraphIsAcyclic(): void
    {
        $kernelFiles = array_merge(
            self::L0_FILES,
            self::L1_FILES,
            self::L2_FILES,
            ['src/internal_dispatch.php']
        );
        $known = array_fill_keys($kernelFiles, true);

        /** @var array<string, list<string>> $edges */
        $edges = [];
        foreach ($kernelFiles as $file) {
            $dir = dirname(self::WEB_ROOT . '/' . $file);
            $edges[$file] = [];
            $info = self::analyzePhpFile($file);
            foreach ($info['requires'] as $req) {
                $clean = ltrim($req, '/');
                $candidates = [
                    realpath($dir . '/' . $clean),
                    realpath($dir . '/..' . '/' . $clean),
                    realpath(self::WEB_ROOT . '/' . $clean),
                ];
                foreach ($candidates as $cand) {
                    if ($cand === false) {
                        continue;
                    }
                    $webReal = (string) realpath(self::WEB_ROOT);
                    if (str_starts_with($cand, $webReal . '/')) {
                        $rel = substr($cand, strlen($webReal) + 1);
                        if (isset($known[$rel])) {
                            $edges[$file][] = $rel;
                            break;
                        }
                    }
                }
            }
        }

        // Standard 3-color DFS cycle detection (0=unvisited, 1=visiting, 2=done)
        $color = [];
        $visit = static function (string $node) use (&$color, &$edges, &$visit): void {
            $color[$node] = 1;
            foreach ($edges[$node] ?? [] as $dep) {
                if (($color[$dep] ?? 0) === 1) {
                    self::fail("Circular require_once dependency detected in kernel: {$node} -> {$dep}");
                }
                if (($color[$dep] ?? 0) === 0) {
                    $visit($dep);
                }
            }
            $color[$node] = 2;
        };

        foreach ($kernelFiles as $node) {
            if (($color[$node] ?? 0) === 0) {
                $visit($node);
            }
        }

        $this->assertNotEmpty($edges);
    }
}
