<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/DocsService.php';

/** Admin → Help: the docs/ Markdown renderer, document list and search. */
final class DocsServiceTest extends TestCase
{
    public function testEscapesHtmlEverywhere(): void
    {
        $html = DocsService::render("# <b>x</b>\n\nText <script>alert(1)</script> `<i>`\n\n| a | <img src=x> |\n|---|---|\n| 1 | 2 |\n\n```\n<?php echo 1; ?>\n```");
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('<code>&lt;i&gt;</code>', $html);
        $this->assertStringContainsString('&lt;?php echo 1; ?&gt;', $html);
    }

    public function testLinksBetweenDocuments(): void
    {
        $html = DocsService::inline('[Troubleshooting](troubleshooting.md#capturing-sip), [web](https://example.com), [x](javascript:alert(1))');
        $this->assertStringContainsString('<a href="/help?doc=troubleshooting#capturing-sip">Troubleshooting</a>', $html);
        $this->assertStringContainsString('href="https://example.com" target="_blank" rel="noopener noreferrer"', $html);
        $this->assertStringNotContainsString('href="javascript', $html);
    }

    public function testBareHtmlLineIsDropped(): void
    {
        $html = DocsService::render("<p align=\"center\"><img src=\"logo.png\" alt=\"AiPBX\" width=\"96\"></p>\n\n# Title");
        $this->assertSame("<h1 id=\"title\">Title</h1>\n", $html);
        $this->assertStringContainsString('&lt;b&gt;', DocsService::render('<b>bold</b> text'));
    }

    public function testWebsiteLinkSettings(): void
    {
        DocsService::$docUrl = '/docs/';
        DocsService::$repoUrl = 'https://github.com/mahirgul/AiPBX/blob/main';
        try {
            $html = DocsService::inline('[map](system-map.md#logs), [sync](../web/src/sync/SyncTrunks.php)');
            $this->assertStringContainsString('<a href="/docs/system-map#logs">map</a>', $html);
            $this->assertStringContainsString('href="https://github.com/mahirgul/AiPBX/blob/main/web/src/sync/SyncTrunks.php"', $html);
        } finally {
            DocsService::$docUrl = '/help?doc=';
            DocsService::$repoUrl = null;
        }
        $this->assertStringContainsString('sync <code>web/src/sync/SyncTrunks.php</code>', DocsService::inline('[sync](../web/src/sync/SyncTrunks.php)'));
    }

    public function testBlocks(): void
    {
        $md = "## Syslog (phone logs)\n\n- one\n  continued\n- two\n  - nested\n\n1. first\n2. second\n\n> quote\n\n| A | B |\n|---|---|\n| `a|b` | **x** |\n\n---\n";
        $html = DocsService::render($md);
        $this->assertStringContainsString('<h2 id="syslog-phone-logs">', $html);
        $this->assertStringContainsString('<li>one continued</li>', $html);
        $this->assertStringContainsString('<li>two<ul><li>nested</li></ul>', $html);
        $this->assertStringContainsString('<ol><li>first</li><li>second</li></ol>', $html);
        $this->assertStringContainsString('<blockquote><p>quote</p>', $html);
        $this->assertStringContainsString('<td><code>a|b</code></td><td><strong>x</strong></td>', $html);
        $this->assertStringContainsString('<hr>', $html);
    }

    public function testDiagramIsInlinedOnlyFromDocsImg(): void
    {
        $html = DocsService::render("![System map](img/system-map.svg)");
        $this->assertStringStartsWith('<figure class="doc-diagram"><img class="doc-diagram-img" src="data:image/svg+xml;base64,', $html);
        $this->assertStringNotContainsString('<svg', $html);
        $this->assertStringContainsString('alt="System map"', $html);
        $this->assertMatchesRegularExpression('/src="data:image\/svg\+xml;base64,([A-Za-z0-9+\/=]+)"/', $html, 'Expected base64 SVG data URI');
        preg_match('/src="data:image\/svg\+xml;base64,([A-Za-z0-9+\/=]+)"/', $html, $m);
        $decoded = base64_decode($m[1] ?? '', true);
        $this->assertIsString($decoded);
        $this->assertStringContainsString('id="diagram-system-map"', $decoded);
        // Only names under docs/img: no path tricks, no other file types.
        foreach (['![x](img/../../web/config.svg)', '![x](/etc/img/a.svg)', '![x](img/logo.png)'] as $md) {
            $rendered = DocsService::render($md);
            $this->assertStringNotContainsString('<svg', $rendered);
            $this->assertStringNotContainsString('data:image/svg+xml', $rendered);
        }
        $this->assertSame("<p><em>Missing</em></p>\n", DocsService::render('![Missing](img/no-such-diagram.svg)'));
    }

    public function testSlugMatchesGithub(): void
    {
        $this->assertSame('ntp-server-time', DocsService::slug('NTP server (time)'));
        $this->assertSame('5-apply-from-the-database-to-asterisk', DocsService::slug('5. Apply: from the database to Asterisk'));
        $this->assertSame('where-is--feature--code', DocsService::slug('Where is …? (feature → code)'));
    }

    public function testRealDocumentsRenderAndListAndSearch(): void
    {
        $docs = DocsService::list();
        $this->assertSame('system-map', $docs[0]['name']);
        $this->assertSame('System Map', $docs[0]['title']);
        foreach ($docs as $d) {
            $src = (string) DocsService::source($d['name']);
            $html = DocsService::render($src);
            $this->assertNotSame('', $html, $d['name']);
            $this->assertStringNotContainsString('<script', $html, $d['name']);
            if (preg_match_all('/\[([^\]]+)\]\(([^)\s]+)\)/', $src, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    if (preg_match('~^(?:\.\./)?(?:docs/)?([A-Za-z0-9_-]+)\.md(#[A-Za-z0-9_-]*)?$~', $m[2], $mm)) {
                        $this->assertNotNull(
                            DocsService::source($mm[1]),
                            "Broken doc link {$m[2]} in {$d['name']}.md"
                        );
                    }
                }
            }
        }
        $this->assertNotNull(DocsService::source('INSTALL'));
        $this->assertNotNull(DocsService::source('ARCHITECTURE'));
        $this->assertNotNull(DocsService::source('CHANGELOG'));
        $this->assertNull(DocsService::source('../web/config'));
        $this->assertNull(DocsService::source('nope'));
        $found = DocsService::search('aipbx-selftest');
        $this->assertContains('system-map', array_column($found, 'name'));
        $this->assertSame('aipbx-selftest — Runs every health check', mb_substr(DocsService::plain('| `aipbx-selftest` | Runs every health check now |'), 0, 40));
        $this->assertSame('Start with aipbx-selftest and the *Health* page', DocsService::plain('**Start with** `aipbx-selftest` and the *Health* page'));
    }

    public function testNonTablePipeAndUnicodeLineSplitDoesNotHang(): void
    {
        // An isolated pipe line without separator row should render as a paragraph without hanging.
        $html = DocsService::render("| not a table |");
        $this->assertStringContainsString('<p>| not a table |</p>', $html);

        // Greek upsilon contains byte 0x85 (\xCF\x85) which standard PCRE \R without /u mistakes for a newline.
        $greek = "| el | Παραμετροποιήθηκε | Ανακάλυψη |\n|---|---|---|\n| 1 | 2 | 3 |";
        $rendered = DocsService::render($greek);
        $this->assertStringContainsString('Παραμετροποιήθηκε', $rendered);
        $this->assertStringContainsString('Ανακάλυψη', $rendered);
        $this->assertStringContainsString('<table class="doc-table">', $rendered);
    }
}
