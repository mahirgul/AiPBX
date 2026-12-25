<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/DocsService.php';

/**
 * Phase 12D documentation security, Markdown parser, anchor integrity,
 * and drift regression checks.
 */
final class Phase12DocsHardeningTest extends TestCase
{
    public function testDiagramUsesIsolatedDataUriImgWithoutInlineSvg(): void
    {
        $html = DocsService::render('![Architecture](img/system-map.svg)');
        $this->assertStringNotContainsString('<svg', $html);
        $this->assertStringContainsString('<figure class="doc-diagram"><img class="doc-diagram-img" src="data:image/svg+xml;base64,', $html);
        $this->assertStringContainsString('alt="Architecture"', $html);
        $this->assertStringContainsString('loading="lazy"', $html);
    }

    public function testSourceRejectsTrailingNewlineAndTraversal(): void
    {
        $this->assertNull(DocsService::source("README\n"));
        $this->assertNull(DocsService::source("INSTALL\n"));
        $this->assertNull(DocsService::source('../README'));
        $this->assertNull(DocsService::source('img/system-map'));
        $this->assertNotNull(DocsService::source('README'));
        $this->assertNotNull(DocsService::source('INSTALL'));
        $this->assertNotSame('INSTALL', DocsService::titleOf('INSTALL'));
    }

    public function testInlineCodeContainingMarkdownLinkStaysLiteralWhileBacktickedLinkLabelRenders(): void
    {
        $literal = DocsService::inline('Use `[name](+type=endpoint)` in Asterisk PJSIP templates.');
        $this->assertSame('Use <code>[name](+type=endpoint)</code> in Asterisk PJSIP templates.', $literal);
        $this->assertStringNotContainsString('<a ', $literal);

        $linked = DocsService::inline('See [`aipbx-update`](#aipbx-update--system-updating--rollback) for details.');
        $this->assertSame(
            'See <a href="#aipbx-update--system-updating--rollback"><code>aipbx-update</code></a> for details.',
            $linked
        );
    }

    public function testInlineStripsControlSentinelsSafely(): void
    {
        $out = DocsService::inline("hello \x010\x01 and `code` and [link](#a) \x021\x02");
        $this->assertStringContainsString('<code>code</code>', $out);
        $this->assertStringContainsString('<a href="#a">link</a>', $out);
        $this->assertStringNotContainsString("\x01", $out);
        $this->assertStringNotContainsString("\x02", $out);
    }

    public function testLinksHandleDocsRelativePathsMailtoAndDangerousSchemes(): void
    {
        DocsService::$docUrl = '/docs/';
        DocsService::$repoUrl = 'https://github.com/mahirgul/AiPBX/blob/main';
        try {
            $specHtml = DocsService::inline('[SDD](specs/README.md)');
            $this->assertStringContainsString(
                'href="https://github.com/mahirgul/AiPBX/blob/main/docs/specs/README.md"',
                $specHtml
            );

            $rootHtml = DocsService::inline('[Sync](../web/src/sync/SyncTrunks.php)');
            $this->assertStringContainsString(
                'href="https://github.com/mahirgul/AiPBX/blob/main/web/src/sync/SyncTrunks.php"',
                $rootHtml
            );

            $mailHtml = DocsService::inline('[Email](mailto:security@example.com)');
            $this->assertSame('<a href="mailto:security@example.com">Email</a>', $mailHtml);

            $jsHtml = DocsService::inline('[Bad](javascript:alert(1))');
            $this->assertStringNotContainsString('<a', $jsHtml);
            $this->assertStringNotContainsString('href=', $jsHtml);
            $this->assertSame('Bad', DocsService::inline('[Bad](javascript:void)'));
            $this->assertSame('Data', DocsService::inline('[Data](data:text/html,hi)'));
        } finally {
            DocsService::$docUrl = '/help?doc=';
            DocsService::$repoUrl = null;
        }
    }

    public function testSlugPreservesAngleBracketPlaceholdersInsideBackticks(): void
    {
        $this->assertSame(
            'localization-langcodejson',
            DocsService::slug('Localization (`lang/<code>.json`)')
        );
    }

    public function testNoBrokenIntraDocOrCrossDocAnchorsAcrossRepositoryDocs(): void
    {
        $repoRoot = dirname(__DIR__, 3);
        $files = array_merge(
            glob($repoRoot . '/docs/*.md') ?: [],
            [
                $repoRoot . '/INSTALL.md',
                $repoRoot . '/ARCHITECTURE.md',
                $repoRoot . '/CHANGELOG.md',
                $repoRoot . '/CONTRIBUTING.md',
                $repoRoot . '/SECURITY.md',
            ]
        );

        $anchorsByDoc = [];
        foreach ($files as $file) {
            $key = basename($file, '.md');
            $html = DocsService::render((string) file_get_contents($file));
            preg_match_all('/<h[1-6] id="([^"]+)"/', $html, $matches);
            $anchorsByDoc[$key] = array_flip($matches[1]);
        }

        $broken = [];
        foreach ($files as $file) {
            $key = basename($file, '.md');
            $src = (string) file_get_contents($file);
            $inFence = false;
            foreach (preg_split('/\r\n|\r|\n/', $src) ?: [] as $idx => $line) {
                if (preg_match('/^\s*```/', $line)) {
                    $inFence = !$inFence;
                    continue;
                }
                if ($inFence) {
                    continue;
                }
                if (preg_match_all('/(`[^`]+`)|\[((?>`[^`]+`|[^\]`]+)+)\]\(([^)\s]+)\)/', $line, $ms, PREG_SET_ORDER)) {
                    foreach ($ms as $m) {
                        if ($m[1] !== '') {
                            continue;
                        }
                        $url = $m[3];
                        if (str_starts_with($url, '#')) {
                            $anchor = substr($url, 1);
                            if (!isset($anchorsByDoc[$key][$anchor])) {
                                $broken[] = basename($file) . ':' . ($idx + 1) . ' -> ' . $url;
                            }
                        } elseif (preg_match('~^(?:\.\./)?(?:docs/)?([A-Za-z0-9_-]+)\.md#([A-Za-z0-9_-]+)$~', $url, $mm)) {
                            $target = $mm[1];
                            $anchor = $mm[2];
                            if (isset($anchorsByDoc[$target]) && !isset($anchorsByDoc[$target][$anchor])) {
                                $broken[] = basename($file) . ':' . ($idx + 1) . ' -> ' . $url;
                            }
                        }
                    }
                }
            }
        }

        $this->assertSame([], $broken, 'Broken doc anchors found: ' . implode(', ', $broken));
    }

    public function testBundledPluginCountMatchesActualPluginsDirectory(): void
    {
        $repoRoot = dirname(__DIR__, 3);
        $bundledCount = count(glob($repoRoot . '/plugins/*/plugin.json') ?: []);
        $this->assertSame(13, $bundledCount);
        $arch = (string) file_get_contents($repoRoot . '/ARCHITECTURE.md');
        $this->assertStringContainsString('13 official bundled plugins', $arch);
    }
}
