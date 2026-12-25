<?php
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../services/DocsService.php';

/**
 * Admin → Help: offline documentation browser (docs/*.md + inline SVG diagrams),
 * quick-start capability guides, and server CLI reference. Admins only: the
 * system map and CLI reference name server files, services, and commands.
 */
class HelpController extends BaseController
{
    public const WIKI_URL = 'https://github.com/mahirgul/AiPBX/wiki';

    /**
     * Curated quick-start guides reflecting current capabilities.
     *
     * @return list<array{
     *     icon: string,
     *     doc: string,
     *     title_key: string,
     *     desc_key: string,
     *     links: list<array{href: string, label_key: string}>
     * }>
     */
    private static function quickGuides(): array
    {
        return [
            [
                'icon' => 'fa-diagram-project',
                'doc' => 'system-map',
                'title_key' => 'help.guide_architecture_title',
                'desc_key' => 'help.guide_architecture_desc',
                'links' => [
                    ['href' => '/help?doc=README', 'label_key' => 'help.link_docs_index'],
                ],
            ],
            [
                'icon' => 'fa-server',
                'doc' => 'high-availability',
                'title_key' => 'help.guide_ha_title',
                'desc_key' => 'help.guide_ha_desc',
                'links' => [
                    ['href' => '/high-availability', 'label_key' => 'help.link_open_module'],
                ],
            ],
            [
                'icon' => 'fa-puzzle-piece',
                'doc' => 'plugin-isolation',
                'title_key' => 'help.guide_plugins_title',
                'desc_key' => 'help.guide_plugins_desc',
                'links' => [
                    ['href' => '/help?doc=plugin-development', 'label_key' => 'help.link_plugin_dev'],
                    ['href' => '/plugins', 'label_key' => 'help.link_open_module'],
                ],
            ],
            [
                'icon' => 'fa-palette',
                'doc' => 'theme-and-slot-architecture',
                'title_key' => 'help.guide_appearance_title',
                'desc_key' => 'help.guide_appearance_desc',
                'links' => [
                    ['href' => '/my-phone?tab=appearance', 'label_key' => 'help.link_my_appearance'],
                    ['href' => '/help?doc=portal', 'label_key' => 'help.link_portal_basics'],
                ],
            ],
            [
                'icon' => 'fa-wave-square',
                'doc' => 'webrtc-nat',
                'title_key' => 'help.guide_media_title',
                'desc_key' => 'help.guide_media_desc',
                'links' => [
                    ['href' => '/help?doc=extensions', 'label_key' => 'help.link_codecs_ext'],
                ],
            ],
            [
                'icon' => 'fa-shield-halved',
                'doc' => 'security',
                'title_key' => 'help.guide_security_title',
                'desc_key' => 'help.guide_security_desc',
                'links' => [
                    ['href' => '/help?doc=threat-model', 'label_key' => 'help.link_threat_model'],
                    ['href' => '/health', 'label_key' => 'help.link_system_health'],
                ],
            ],
        ];
    }

    /**
     * Server CLI utilities installed under /usr/local/sbin/.
     *
     * @return list<array{command: string, desc_key: string, doc: string}>
     */
    private static function cliTools(): array
    {
        return [
            ['command' => 'aipbx-selftest', 'desc_key' => 'help.cli_selftest', 'doc' => 'health'],
            ['command' => 'aipbx-update', 'desc_key' => 'help.cli_update', 'doc' => 'backup-and-rollback'],
            ['command' => 'aipbx-ha', 'desc_key' => 'help.cli_ha', 'doc' => 'high-availability'],
            ['command' => 'aipbx-codec-opus', 'desc_key' => 'help.cli_codec_opus', 'doc' => 'extensions'],
            ['command' => 'aipbx-plugin-unit', 'desc_key' => 'help.cli_plugin_unit', 'doc' => 'plugin-isolation'],
            ['command' => 'aipbx-netcfg', 'desc_key' => 'help.cli_netcfg', 'doc' => 'network-settings'],
            ['command' => 'aipbx-backup', 'desc_key' => 'help.cli_backup', 'doc' => 'backup-and-rollback'],
            ['command' => 'aipbx-restore', 'desc_key' => 'help.cli_restore', 'doc' => 'backup-and-rollback'],
            ['command' => 'aipbx-cert', 'desc_key' => 'help.cli_cert', 'doc' => 'certificates'],
            ['command' => 'aipbx-diag', 'desc_key' => 'help.cli_diag', 'doc' => 'troubleshooting'],
            ['command' => 'aipbx-vpn', 'desc_key' => 'help.cli_vpn', 'doc' => 'vpn'],
            ['command' => 'aipbx-tls-policy', 'desc_key' => 'help.cli_tls_policy', 'doc' => 'post-quantum-cryptography'],
            ['command' => 'aipbx-codec-g729', 'desc_key' => 'help.cli_codec_g729', 'doc' => 'extensions'],
        ];
    }

    public static function index(): void
    {
        static::requireRole('admin');

        $rawDocs = DocsService::list();
        $docs = [];
        $diagramDocs = [];
        foreach ($rawDocs as $d) {
            $docSource = DocsService::source($d['name']) ?? '';
            $diagramCount = preg_match_all('~^\s*!\[[^\]]*\]\((?:\.\./)?(?:docs/)?img/[a-z0-9-]+\.svg\)\s*$~m', $docSource);
            $hasDiagram = $diagramCount > 0;
            $entry = [
                'name' => $d['name'],
                'title' => $d['title'],
                'plugin' => !empty($d['plugin']),
                'has_diagram' => $hasDiagram,
                'diagram_count' => $diagramCount,
            ];
            $docs[] = $entry;
            if ($hasDiagram) {
                $diagramDocs[] = $entry;
            }
        }

        $rawQuery = $_GET['q'] ?? '';
        $query = is_string($rawQuery) ? mb_substr(trim($rawQuery), 0, 100) : '';
        $rawDoc = $_GET['doc'] ?? '';
        $requestedDoc = is_string($rawDoc) ? $rawDoc : '';
        $name = $requestedDoc;
        if ($name === '' && $query === '') {
            $name = 'system-map';
        }
        $source = $name !== '' ? DocsService::source($name) : null;

        $allowedTabs = ['docs', 'guides', 'cli'];
        $rawTab = $_GET['tab'] ?? 'docs';
        $requestedTab = is_string($rawTab) ? $rawTab : 'docs';
        if ($requestedDoc !== '' || $query !== '') {
            $activeTab = 'docs';
        } else {
            $activeTab = in_array($requestedTab, $allowedTabs, true) ? $requestedTab : 'docs';
        }

        static::renderPage('help/index', [
            'docs' => $docs,
            'diagramDocs' => $diagramDocs,
            'quickGuides' => self::quickGuides(),
            'cliTools' => self::cliTools(),
            'wikiUrl' => self::WIKI_URL,
            'activeTab' => $activeTab,
            'current' => $source !== null ? $name : '',
            'html' => $source !== null ? DocsService::render($source) : '',
            'query' => $query,
            'results' => $query !== '' ? DocsService::search($query) : [],
            'notFound' => $name !== '' && $source === null,
        ], ['title' => t('help.title')]);
    }
}
