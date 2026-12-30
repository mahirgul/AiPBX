<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/helpers.php';
require_once __DIR__ . '/PluginTokenStore.php';
require_once __DIR__ . '/PluginSocketClient.php';
require_once __DIR__ . '/PluginServiceBridge.php';
require_once __DIR__ . '/PluginKeyValueStore.php';
require_once __DIR__ . '/PluginCatalogClient.php';
require_once __DIR__ . '/PluginChat.php';
require_once __DIR__ . '/PluginSchemaValidator.php';
require_once __DIR__ . '/PluginSettingsVisibility.php';
require_once __DIR__ . '/PluginArchiveInstaller.php';
require_once __DIR__ . '/PluginAiProviderRegistry.php';

/**
 * First-Class Plugin Manager for AiPBX.
 *
 * Manages:
 * - Official Catalog plugins in `<repo>/plugins/<slug>/plugin.json`
 * - Custom uploaded plugins in `/var/lib/aipbx/plugins/<slug>/plugin.json`
 * - Database state in `sys_plugins`, `sys_plugin_settings`, `sys_plugin_kv`
 * - 7 Hook types: `admin_page`, `auth_provider`, `sync_domain`, `events`,
 *   `public_endpoints`, `ai_provider`, `worker`
 */
final class PluginManager
{
    private const MAX_ZIP_BYTES = 25 * 1024 * 1024;
    private const LEGACY_CONFIG_SETTINGS = [
        'clientfence_sip_orders' => [
            'clientfence_extension_start',
            'clientfence_extension_end',
            'clientfence_permission_group',
            'clientfence_outbound_group',
        ],
    ];

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $dbCache = null;

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $manifestCache = null;

    /**
     * Set when this request enabled, disabled, removed or installed a plugin:
     * the sidebar shows plugin pages, and an SPA form submission does not
     * redraw the sidebar, so the layout tells the browser to fetch a new one.
     */
    public static bool $menuChanged = false;

    /** Tests may inject a custom PluginSocketClient (e.g. pointing at temp socket/token dirs). */
    public static ?PluginSocketClient $socketClient = null;

    public static function catalogDir(): string
    {
        return dirname(__DIR__, 3) . '/plugins';
    }

    public static function customDir(): string
    {
        $envDir = portalEnv('AIPBX_CUSTOM_PLUGINS_DIR', '');
        if ($envDir !== '') {
            return rtrim($envDir, '/');
        }
        if (is_dir('/var/lib/aipbx')) {
            return '/var/lib/aipbx/plugins';
        }
        // Only fall back to /tmp in isolated unit-test environments; never use a predictable
        // world-writable /tmp plugin directory in production web requests.
        if (getenv('DB_NAME') === 'asterisk_test') {
            return sys_get_temp_dir() . '/aipbx_plugins';
        }
        return '/var/lib/aipbx/plugins';
    }

    /** @var array<string, ?string> userPageDir() answers of this request */
    private static array $userPageCache = [];

    public static function resetCache(): void
    {
        self::$dbCache = null;
        self::$manifestCache = null;
        self::$userPageCache = [];
        if (class_exists('PluginState', false)) {
            PluginState::resetCache();
        }
        if (class_exists('AiProviderManifest', false)) {
            AiProviderManifest::resetCache();
        }
        if (class_exists('\PBX\Destinations\DestinationRegistry', false)) {
            \PBX\Destinations\DestinationRegistry::reset();
        }
    }

    /**
     * Load all rows from `sys_plugins` keyed by slug.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function installedMap(): array
    {
        if (self::$dbCache !== null) {
            return self::$dbCache;
        }
        self::$dbCache = [];
        try {
            $rows = getDB()->query('SELECT * FROM sys_plugins ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                self::$dbCache[(string)$r['slug']] = $r;
            }
        } catch (\Throwable $e) {
            // Table may not exist yet before migration runs
        }
        return self::$dbCache;
    }

    /**
     * Discover all valid `plugin.json` manifests across both the official
     * GitHub catalog (`<repo>/plugins/`) and custom uploads (`/var/lib/aipbx/plugins/`).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function discoverManifests(): array
    {
        if (self::$manifestCache !== null) {
            return self::$manifestCache;
        }
        self::$manifestCache = [];

        $sources = [
            'official' => self::catalogDir(),
            'custom'   => self::customDir(),
        ];

        foreach ($sources as $sourceType => $baseDir) {
            if (!is_dir($baseDir) || is_link($baseDir)) {
                continue;
            }
            foreach (glob($baseDir . '/*/plugin.json') ?: [] as $manifestFile) {
                $pluginDir = dirname($manifestFile);
                if (is_link($pluginDir) || is_link($manifestFile)) {
                    continue;
                }
                $raw = @file_get_contents($manifestFile);
                if (!is_string($raw) || $raw === '') {
                    continue;
                }
                $manifest = json_decode($raw, true);
                if (!is_array($manifest)) {
                    continue;
                }
                $dirSlug = basename($pluginDir);
                $slug = (string)($manifest['slug'] ?? $dirSlug);
                if ($slug !== $dirSlug || !preg_match('/^[a-z0-9][a-z0-9-]{1,47}$/D', $slug)) {
                    continue;
                }
                // Never allow a custom plugin directory to shadow an official bundled plugin.
                if ($sourceType === 'custom' && isset(self::$manifestCache[$slug])) {
                    continue;
                }
                $manifest['slug'] = $slug;
                $manifest['source'] = $sourceType;
                $manifest['dir'] = $pluginDir;
                if (function_exists('registerPluginLangDir') && is_dir($pluginDir . '/lang')) {
                    registerPluginLangDir($slug, $pluginDir . '/lang');
                }
                self::$manifestCache[$slug] = $manifest;
            }
        }

        return self::$manifestCache;
    }

    /**
     * Changes when a plugin's code on disk changes (installed, updated from the catalog or a .zip,
     * removed): slug, version, directory and the time of its plugin.json. A long-running PHP
     * process keeps the classes a plugin loaded with require_once, and PHP cannot load them again,
     * so bin/webhook_worker.php restarts itself when this changes.
     *
     * @param array<string, array<string, mixed>>|null $manifests discoverManifests() when null
     */
    public static function codeSignature(?array $manifests = null): string
    {
        $manifests ??= self::discoverManifests();
        ksort($manifests);
        clearstatcache();
        $parts = [];
        foreach ($manifests as $slug => $m) {
            $dir = (string) ($m['dir'] ?? '');
            $mtime = $dir !== '' ? @filemtime($dir . '/plugin.json') : false;
            $parts[] = $slug . '|' . (string) ($m['version'] ?? '') . '|' . $dir . '|' . ($mtime === false ? '' : (string) $mtime);
        }
        return hash('sha256', implode("\n", $parts));
    }

    /**
     * Resolve a localized plugin metadata string:
     * `<plugin>/lang/<lang>.json` -> legacy `plugin.json` `*_i18n[<lang>]`
     * -> `<plugin>/lang/en.json` -> `$fallback`.
     *
     * @param array<string, mixed>|null $legacyI18n
     */
    public static function localizeText(
        string $slug,
        string $langKey,
        ?array $legacyI18n,
        string $fallback,
        ?string $lang = null
    ): string {
        $lang = $lang ?? (function_exists('getUserLanguage') ? getUserLanguage() : 'en');
        if (function_exists('pluginLangStrings')) {
            $active = pluginLangStrings($slug, $lang);
            if (isset($active[$langKey]) && $active[$langKey] !== '') {
                return $active[$langKey];
            }
        }
        if (is_array($legacyI18n) && isset($legacyI18n[$lang]) && is_string($legacyI18n[$lang]) && $legacyI18n[$lang] !== '') {
            return $legacyI18n[$lang];
        }
        if ($lang !== 'en' && function_exists('pluginLangStrings')) {
            $en = pluginLangStrings($slug, 'en');
            if (isset($en[$langKey]) && $en[$langKey] !== '') {
                return $en[$langKey];
            }
        }
        return $fallback;
    }

    /** Validate icon class list (allow only `[a-zA-Z0-9 _-]`); returns safe fallback if invalid. */
    public static function sanitizeIcon(string $icon, string $fallback = 'fas fa-puzzle-piece'): string
    {
        $icon = trim($icon);
        return ($icon !== '' && strlen($icon) <= 120 && preg_match('/^[a-zA-Z0-9 _-]+$/', $icon) === 1)
            ? $icon
            : $fallback;
    }

    /**
     * Validate optional inline CSS `icon_style` (allow only safe visual declarations so untrusted
     * plugin manifests cannot inject HTML attributes, `url(...)`, or layout-redressing CSS).
     */
    public static function sanitizeIconStyle(string $style): string
    {
        $style = trim($style);
        if ($style === '' || strlen($style) > 160) {
            return '';
        }
        $safe = [];
        foreach (explode(';', $style) as $decl) {
            $decl = trim($decl);
            if ($decl === '') {
                continue;
            }
            if (preg_match('/^(color|background-color|opacity|font-size)\s*:\s*(?:#[0-9a-fA-F]{3,8}|var\(--[a-zA-Z0-9-]{1,40}\)|rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}(?:\s*,\s*(?:0|1|0?\.\d+))?\s*\)|[a-zA-Z]{2,20}|\d+(?:\.\d+)?(?:px|rem|em|%)?)$/i', $decl) !== 1) {
                return '';
            }
            $safe[] = $decl;
        }
        return $safe === [] ? '' : implode('; ', $safe) . ';';
    }

    /**
     * Return unified list of all plugins (official catalog + custom uploaded)
     * merged with their installation/enabled status in `sys_plugins`.
     *
     * @return list<array<string, mixed>>
     */
    public static function allPlugins(): array
    {
        $manifests = self::discoverManifests();
        $installed = self::installedMap();
        $lang = function_exists('getUserLanguage') ? getUserLanguage() : 'en';

        $allSlugs = array_values(array_unique(array_merge(array_keys($manifests), array_keys($installed))));
        $out = [];

        foreach ($allSlugs as $slug) {
            $m = $manifests[$slug] ?? [];
            $dbRow = $installed[$slug] ?? null;

            $name = self::localizeText($slug, 'name', is_array($m['name_i18n'] ?? null) ? $m['name_i18n'] : null, (string)($m['name'] ?? $dbRow['name'] ?? $slug), $lang);
            $desc = self::localizeText($slug, 'description', is_array($m['description_i18n'] ?? null) ? $m['description_i18n'] : null, (string)($m['description'] ?? ''), $lang);
            $category = (string)($m['category'] ?? 'integration');
            $icon = self::sanitizeIcon((string)($m['icon'] ?? 'fas fa-puzzle-piece'));
            $iconStyle = self::sanitizeIconStyle((string)($m['icon_style'] ?? ''));

            // "Official" comes from where the plugin is installed, never from
            // its own manifest: an uploaded .zip could claim "type": "official"
            // and get the badge. A bundled plugin may still mark itself community.
            $source = (string)($m['source'] ?? $dbRow['source'] ?? 'official');
            $rawType = (string)($m['type'] ?? ($source === 'official' ? 'official' : 'community'));
            $type = ($source === 'official' && $rawType === 'official') ? 'official' : 'community';

            $hooks = is_array($m['hooks'] ?? null) ? $m['hooks'] : [];
            $service = self::normalizeServiceConfig($m['service'] ?? null);
            $adminPageHook = is_array($hooks['admin_page'] ?? null) ? $hooks['admin_page'] : null;
            $settingsUrl = null;
            if ($adminPageHook) {
                $rawRoute = is_string($adminPageHook['route'] ?? null) ? trim($adminPageHook['route']) : '';
                if ($rawRoute !== '' && preg_match('#^/[a-z0-9/_-]{1,120}$#D', $rawRoute) === 1
                    && !str_contains($rawRoute, '..') && !str_starts_with($rawRoute, '//')
                    && ($source === 'official' || $rawRoute === '/plugins/' . $slug)) {
                    $settingsUrl = $rawRoute;
                } else {
                    $settingsUrl = '/plugins/' . $slug;
                }
            } elseif (!empty($m['settings_schema']) || $service !== null) {
                $settingsUrl = '/plugins/' . $slug;
            } elseif (is_array($hooks['ai_provider'] ?? null)) {
                $settingsUrl = '/ai-cloud';
            }

            $rawAuthorUrl = trim((string)($m['author_url'] ?? ''));
            $authorUrl = (preg_match('#^https?://#i', $rawAuthorUrl) === 1) ? $rawAuthorUrl : '';

            $out[] = [
                'slug'            => $slug,
                'name'            => $name,
                'description'     => $desc,
                'version'         => (string)($m['version'] ?? $dbRow['version'] ?? '1.0.0'),
                'author'          => trim((string)($m['author'] ?? ($source === 'official' ? 'AiPBX Official Team' : ''))),
                'author_url'      => $authorUrl,
                'type'            => $type,
                'category'        => $category,
                'icon'            => $icon,
                'icon_style'      => $iconStyle,
                'source'          => (string)($m['source'] ?? $dbRow['source'] ?? 'official'),
                // 'catalog', 'upload' or '' (installed before this was recorded): see runInstalledCatalogUpdates().
                'origin'          => (string)($dbRow['origin'] ?? ''),
                'installed'       => $dbRow !== null,
                'enabled'         => $dbRow !== null && !empty($dbRow['enabled']),
                // A manifest that declares a worker is the source of truth: rows installed
                // before that hook existed (or updated without re-enabling) carry a stale 0.
                'worker_enabled'  => $dbRow !== null && !empty($dbRow['enabled'])
                    && (!empty($dbRow['worker_enabled']) || !empty($hooks['worker'])),
                'has_worker'      => !empty($hooks['worker']),
                'settings_url'    => $settingsUrl,
                'scopes'          => is_array($m['scopes'] ?? null) ? $m['scopes'] : [],
                'hooks'           => $hooks,
                'service'         => $service,
                'is_isolated'     => $service !== null,
                'settings_schema' => is_array($m['settings_schema'] ?? null) ? $m['settings_schema'] : [],
                'installed_at'    => $dbRow['installed_at'] ?? null,
                'updated_at'      => $dbRow['updated_at'] ?? null,
            ];
        }

        return $out;
    }

    public static function getPlugin(string $slug): ?array
    {
        foreach (self::allPlugins() as $p) {
            if ($p['slug'] === $slug) {
                return $p;
            }
        }
        return null;
    }

    /**
     * Fast check if a plugin is currently installed and enabled.
     */
    public static function isEnabled(string $slug): bool
    {
        $installed = self::installedMap();
        return isset($installed[$slug]) && !empty($installed[$slug]['enabled']);
    }

    /** Valid sidebar menu groups that a plugin admin page may target. */
    public const ADMIN_SIDEBAR_GROUPS = ['dashboard', 'pbx', 'call_center', 'ai', 'integrations', 'security'];

    private static function withPluginLock(string $slug, callable $fn, bool $removeLockOnSuccess = false): mixed
    {
        $customDir = self::customDir();
        $lockPath = PluginArchiveInstaller::lockPath($customDir, $slug);
        $lock = PluginArchiveInstaller::acquirePluginLock($customDir, $slug);
        $succeeded = false;
        try {
            $result = $fn();
            $succeeded = true;
            return $result;
        } finally {
            PluginArchiveInstaller::releasePluginLock($lock, $lockPath, $removeLockOnSuccess && $succeeded);
        }
    }

    /**
     * Install and enable a plugin from the catalog or custom directory.
     *
     * @return array<string, mixed>
     */
    public static function enable(string $slug, string $csrfToken): array
    {
        return PBXHelper::handleAction($csrfToken, function () use ($slug) {
            return self::withPluginLock($slug, function () use ($slug): string {
                self::resetCache();
                $manifests = self::discoverManifests();
                $m = $manifests[$slug] ?? null;
                if (!$m) {
                    throw new \Exception(sprintf(t('plugins.err_not_found', 'Plugin "%s" not found in catalog.'), $slug));
                }
                if (array_key_exists('service', $m)) {
                    self::validateServiceManifest($m, (string)($m['dir'] ?? ''));
                }
                $aiProviderErrors = PluginAiProviderRegistry::validateManifestHook($m, (string)($m['source'] ?? 'official') === 'official');
                if ($aiProviderErrors !== []) {
                    throw new \Exception('Invalid ai_provider hook: ' . $aiProviderErrors[0]);
                }

                $db = getDB();
                $stmt = $db->prepare(
                    "INSERT INTO sys_plugins (slug, name, version, source, enabled, worker_enabled, config_version, installed_at, updated_at)
                     VALUES (?, ?, ?, ?, 1, ?, 1, NOW(), NOW())
                     ON DUPLICATE KEY UPDATE name = VALUES(name), version = VALUES(version), enabled = 1,
                     worker_enabled = VALUES(worker_enabled), updated_at = NOW()"
                );
                $hasWorker = !empty($m['hooks']['worker']) ? 1 : 0;
                $source = (string)($m['source'] ?? 'official');
                $stmt->execute([
                    $slug,
                    (string)($m['name'] ?? $slug),
                    (string)($m['version'] ?? '1.0.0'),
                    $source,
                    $hasWorker,
                ]);

                // Seed default settings from settings_schema if not already set
                if (!empty($m['settings_schema']) && is_array($m['settings_schema'])) {
                    foreach ($m['settings_schema'] as $field) {
                        $k = (string)($field['key'] ?? '');
                        if ($k === '' || !isset($field['default'])) {
                            continue;
                        }
                        $existing = DBHelper::fetchColumn(
                            'SELECT setting_value FROM sys_plugin_settings WHERE plugin_slug = ? AND setting_key = ?',
                            [$slug, $k]
                        );
                        if ($existing === false) {
                            self::setSetting($slug, $k, (string)$field['default'], !empty($field['secret']));
                        }
                    }
                }

                // Issue scoped loopback API token only when the plugin declares a worker or custom API scopes
                // (bundled official plugins without a worker don't use _worker_api_token).
                if ($hasWorker || ($source !== 'official' && !empty($m['scopes']))) {
                    $scopes = is_array($m['scopes'] ?? null) ? $m['scopes'] : [];
                    $rawToken = PluginTokenStore::issuePluginToken($slug, (string)($m['name'] ?? $slug), $scopes, $source === 'official');
                    self::setSetting($slug, '_worker_api_token', $rawToken, true);
                }

                self::resetCache();

                // Apply plugin database schema (schema.sql -> plg_* tables only)
                if (!empty($m['dir'])) {
                    self::applyPluginSchema($slug, (string)$m['dir']);
                }

                if (array_key_exists('service', $m)) {
                    try {
                        self::runServiceLifecycleCommand($slug, 'enable');
                    } catch (\Throwable $e) {
                        $db->prepare('UPDATE sys_plugins SET enabled = 0, worker_enabled = 0, updated_at = NOW() WHERE slug = ?')
                            ->execute([$slug]);
                        self::resetCache();
                        throw $e;
                    }
                }

                if (class_exists('PortalHooks')) {
                    PortalHooks::emit('plugin.enabled', ['slug' => $slug, 'source' => $source]);
                }

                self::syncAiProvidersRegistry();

                // If plugin defines an Asterisk sync_domain hook, mark it pending
                self::markPluginSyncDomain(is_array($m['hooks'] ?? null) ? $m['hooks'] : [], $slug, "Plugin enabled: {$m['name']}");

                writeAuditLog('plugins', 'plugin', $slug, "Plugin enabled: {$m['name']} (v{$m['version']})", 'update', $_SESSION['user_id'] ?? null);
                return sprintf(t('plugins.msg_enabled', 'Plugin "%s" has been installed and enabled.'), (string)($m['name'] ?? $slug));
            });
        });
    }

    /**
     * Disable an active plugin without deleting its saved settings.
     *
     * @return array<string, mixed>
     */
    public static function disable(string $slug, string $csrfToken): array
    {
        return PBXHelper::handleAction($csrfToken, function () use ($slug) {
            return self::withPluginLock($slug, function () use ($slug): string {
                self::resetCache();
                $p = self::getPlugin($slug);
                if (!$p) {
                    throw new \Exception(t('common.not_found', 'Plugin not found.'));
                }

                getDB()->prepare('UPDATE sys_plugins SET enabled = 0, worker_enabled = 0, updated_at = NOW() WHERE slug = ?')
                    ->execute([$slug]);
                getDB()->prepare("DELETE FROM sys_plugin_settings WHERE plugin_slug = ? AND setting_key = '_worker_api_token'")
                    ->execute([$slug]);
                PluginTokenStore::revokePluginWorkerTokens($slug);
                self::cleanupPluginAsteriskConf($slug);
                if (!empty($p['is_isolated'])) {
                    self::runServiceLifecycleCommand($slug, 'disable');
                }
                self::resetCache();
                self::syncAiProvidersRegistry();

                self::markPluginSyncDomain(is_array($p['hooks'] ?? null) ? $p['hooks'] : [], $slug, "Plugin disabled: {$p['name']}");

                writeAuditLog('plugins', 'plugin', $slug, "Plugin disabled: {$p['name']}", 'update', $_SESSION['user_id'] ?? null);
                return sprintf(t('plugins.msg_disabled', 'Plugin "%s" has been disabled.'), $p['name']);
            });
        });
    }

    /**
     * Uninstall a plugin: removes DB registration, settings, KV store, declared
     * `plg_*` tables, and (if custom uploaded) its directory on disk. Official
     * catalog plugins stay available in the catalog for future re-installation.
     *
     * @return array<string, mixed>
     */
    public static function uninstall(string $slug, string $csrfToken): array
    {
        return PBXHelper::handleAction($csrfToken, function () use ($slug) {
            return self::withPluginLock($slug, function () use ($slug): string {
                self::resetCache();
                $p = self::getPlugin($slug);
                if (!$p) {
                    throw new \Exception(t('common.not_found', 'Plugin not found.'));
                }

                $manifests = self::discoverManifests();
                $m = $manifests[$slug] ?? [];

                $db = getDB();
                $db->prepare('DELETE FROM sys_plugins WHERE slug = ?')->execute([$slug]);
                $db->prepare('DELETE FROM sys_plugin_settings WHERE plugin_slug = ?')->execute([$slug]);
                self::clearLegacyConfigSettings($m['hooks']['configures'] ?? null);
                $db->prepare('DELETE FROM sys_plugin_kv WHERE plugin_slug = ?')->execute([$slug]);
                $db->prepare('DELETE FROM sys_webhook_queue WHERE plugin_slug = ?')->execute([$slug]);
                PluginTokenStore::revokePluginTokens($slug);
                self::cleanupPluginAsteriskConf($slug);
                self::dropPluginTables($slug, $m);
                if (!empty($p['is_isolated']) || array_key_exists('service', $m)) {
                    self::runServiceLifecycleCommand($slug, 'remove');
                }

                if ($p['source'] === 'custom') {
                    $customPath = self::customDir() . '/' . $slug;
                    if (is_dir($customPath)) {
                        self::removeDirectoryRecursive($customPath);
                    }
                }

                self::resetCache();
                self::syncAiProvidersRegistry();
                $hooks = is_array($p['hooks'] ?? null) ? $p['hooks'] : (is_array($m['hooks'] ?? null) ? $m['hooks'] : []);
                self::markPluginSyncDomain($hooks, $slug, "Plugin uninstalled: {$p['name']}", 'delete');
                writeAuditLog('plugins', 'plugin', $slug, "Plugin uninstalled: {$p['name']}", 'delete', $_SESSION['user_id'] ?? null);
                return sprintf(t('plugins.msg_uninstalled', 'Plugin "%s" has been uninstalled.'), $p['name']);
            }, true);
        });
    }

    /**
     * Upload and install a custom `.zip` plugin package.
     *
     * @param array<string, mixed> $fileEntry `$_FILES['plugin_zip']`
     * @return array<string, mixed>
     */
    public static function installFromZip(array $fileEntry, string $csrfToken): array
    {
        return PBXHelper::handleAction($csrfToken, function () use ($fileEntry) {
            if (($fileEntry['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($fileEntry['tmp_name'])) {
                throw new \Exception(t('plugins.err_upload_failed', 'Please select a valid .zip plugin archive.'));
            }
            if (($fileEntry['size'] ?? 0) > self::MAX_ZIP_BYTES) {
                throw new \Exception(t('plugins.err_zip_too_large', 'Plugin archive must not exceed 25 MB.'));
            }
            return self::installArchive((string) $fileEntry['tmp_name'], 'uploaded');
        });
    }

    /**
     * Checks a plugin .zip (paths, manifest, sizes, PHP syntax), puts it in the custom plugins
     * folder and enables it: the one way in for an upload and for the community catalog.
     * $how ("uploaded", "installed from the catalog") goes into the audit log.
     */
    private static function installArchive(string $zipPath, string $how, string $expectSlug = '', string $expectVersion = ''): string
    {
        $msg = PluginArchiveInstaller::installArchive(
            $zipPath,
            $how,
            self::catalogDir(),
            self::customDir(),
            static function (array $manifest): void { self::validateServiceStructure($manifest); },
            static function (array $manifest, string $dir): void { self::validateServiceManifest($manifest, $dir); },
            static fn(string $slug, string $dir): array => self::applyPluginSchema($slug, $dir),
            static function (string $slug, string $k, string $v, bool $secret): void { self::setSetting($slug, $k, $v, $secret); },
            static function (): void { self::resetCache(); },
            static function (string $slug, string $op): void { self::runServiceLifecycleCommand($slug, $op); },
            static function (string $slug, string $name, array $scopes): string {
                return PluginTokenStore::issuePluginToken($slug, $name, $scopes, false);
            },
            static function (string $syncDomain, string $slug, string $label): void {
                require_once dirname(__DIR__) . '/pending_sync.php';
                $targetDom = defined('PENDING_SYNC_DOMAIN_MAP') && isset(PENDING_SYNC_DOMAIN_MAP[$syncDomain])
                    ? $syncDomain
                    : 'general_dialplan';
                markPendingSync($targetDom, 'plugin', $slug, $label, 'update', $_SESSION['user_id'] ?? null);
            },
            $expectSlug,
            $expectVersion
        );
        self::syncAiProvidersRegistry();
        return $msg;
    }

    // --- Community catalog (github.com/mahirgul/aipbx-plugins) ---
    // That repository's CI publishes every community plugin as a .zip, with catalog.json listing
    // them (slug, name, version, sha256, size), on its release "catalog". An administrator opts in
    // on /plugins; installing downloads the .zip, checks its SHA-256 and installs it as an upload.
    // catalog.json carries a detached Ed25519 signature (catalog.json.sig) made by that CI: a list
    // without a valid one is not used, so the SHA-256 values come from the key's holder and not
    // merely from whoever could replace a file on the release.

    public const CATALOG_BASE = 'https://github.com/mahirgul/aipbx-plugins/releases/download/catalog/';
    public const CATALOG_NEXT_BASE = 'https://github.com/mahirgul/aipbx-plugins/releases/download/catalog-next/';

    /** Ed25519 public key of the catalog (base64); tests replace it. */
    public static string $catalogKey = 'zHUKaO/y9dxwJhPqfYOXA+S0Apw4Fu4oUPN5Jpyd6Bc=';

    /** Optional test override for active catalog channel ('stable' | 'next'). */
    public static ?string $catalogChannelOverride = null;

    public static function catalogChannel(): string
    {
        if (self::$catalogChannelOverride === 'next' || self::$catalogChannelOverride === 'stable') {
            return self::$catalogChannelOverride;
        }
        return PluginCatalogClient::readUpdateChannel();
    }

    public static function catalogBase(): string
    {
        return self::catalogChannel() === 'next' ? self::CATALOG_NEXT_BASE : self::CATALOG_BASE;
    }

    public static function communityCatalogOn(): bool
    {
        return getSystemSetting('plugins_community_catalog', '0') === '1';
    }

    /**
     * @param bool $refresh Fetch a fresh signed list even when the cached one is recent.
     * @return array<string, array<string, mixed>> slug => catalog entry; empty when off or unreachable
     */
    public static function communityCatalog(bool $refresh = false): array
    {
        if (!self::communityCatalogOn()) {
            return [];
        }
        $channel = self::catalogChannel();
        $isNext = $channel === 'next';
        return PluginCatalogClient::fetchCatalog(
            $isNext ? self::CATALOG_NEXT_BASE : self::CATALOG_BASE,
            self::$catalogKey,
            self::customDir(),
            $refresh,
            self::$fetch,
            $isNext ? '.catalog-next.json' : '.catalog.json',
            $isNext ? 'plugins_catalog_next_min_generated' : 'plugins_catalog_min_generated',
            $channel
        );
    }

    /** Turns the community catalog on or off for /plugins. */
    public static function setCommunityCatalog(bool $on, string $csrfToken): array
    {
        return PBXHelper::handleAction($csrfToken, static function () use ($on): string {
            setSystemSetting('plugins_community_catalog', $on ? '1' : '0');
            @unlink(self::customDir() . '/.catalog.json');
            @unlink(self::customDir() . '/.catalog-next.json');
            writeAuditLog('plugins', 'plugin', 'catalog', 'Community plugin catalog ' . ($on ? 'on' : 'off'), 'update', $_SESSION['user_id'] ?? null);
            return $on ? t('plugins.catalog_on') : t('plugins.catalog_off');
        });
    }

    /** Installs or updates a community plugin from the catalog. */
    public static function installFromCatalog(string $slug, string $csrfToken): array
    {
        return PBXHelper::handleAction($csrfToken, static function () use ($slug): string {
            $customDir = self::customDir();
            is_dir($customDir) || @mkdir($customDir, 0750, true);
            $lock = @fopen($customDir . '/.catalog-update.lock', 'c');
            if (is_resource($lock)) {
                @flock($lock, LOCK_EX);
            }
            try {
                $entry = self::communityCatalog()[$slug] ?? null;
                if ($entry === null) {
                    throw new \Exception(t('plugins.err_catalog_missing'));
                }
                $existing = self::getPlugin($slug);
                if ($existing !== null && !empty($existing['installed']) && ($existing['source'] ?? '') === 'custom'
                    && version_compare((string) $entry['version'], (string) ($existing['version'] ?? '0.0.0'), '<')) {
                    throw new \Exception('Refusing to downgrade an installed plugin from the catalog.');
                }
                return self::installCatalogEntry($slug, $entry);
            } finally {
                if (is_resource($lock)) {
                    @flock($lock, LOCK_UN);
                    @fclose($lock);
                }
            }
        });
    }

    /**
     * Download, SHA-256 verify, and install a single community catalog entry.
     *
     * @param array<string, mixed> $entry
     */
    private static function installCatalogEntry(string $slug, array $entry): string
    {
        $expectedAsset = $slug . '-' . $entry['sha256'] . '.zip';
        $asset = ($entry['asset'] ?? null) === $expectedAsset ? $expectedAsset : $slug . '.zip';
        $data = self::download(self::catalogBase() . rawurlencode($asset), self::MAX_ZIP_BYTES);
        if ($data === null || !hash_equals((string) $entry['sha256'], hash('sha256', $data))) {
            throw new \Exception(t('plugins.err_catalog_download'));
        }
        is_dir(self::customDir()) || @mkdir(self::customDir(), 0750, true);
        $zipPath = self::customDir() . '/.download-' . bin2hex(random_bytes(8)) . '.zip';
        if (@file_put_contents($zipPath, $data) !== strlen($data)) {
            @unlink($zipPath);
            throw new \RuntimeException('Failed to write downloaded plugin archive.');
        }
        try {
            return self::installArchive($zipPath, 'installed from the catalog', $slug, (string) $entry['version']);
        } finally {
            @unlink($zipPath);
        }
    }

    /**
     * Batch-update all installed community catalog plugins from the web UI (admin only).
     *
     * @return array{success: bool, message?: string, error?: string, result?: array<string, mixed>}
     */
    public static function updateAllFromCatalog(string $csrfToken): array
    {
        if (!verifyCSRFToken($csrfToken)) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }
        if (PHP_SAPI !== 'cli' && function_exists('set_time_limit')) {
            @set_time_limit(300);
        }

        $actorId = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
        $res = self::runInstalledCatalogUpdates(true, $actorId, 'Batch update');
        if (!$res['enabled']) {
            return [
                'success' => false,
                'error'   => t('plugins.err_catalog_disabled', 'Enable the community plugin catalog first to update plugins from it.'),
                'result'  => $res,
            ];
        }

        $updated = $res['updated'];
        $skipped = $res['skipped'];
        $errors = $res['errors'];
        $updatedLabels = array_map(
            static fn(array $u): string => $u['slug'] . ' (' . $u['from'] . ' -> ' . $u['to'] . ')',
            $updated
        );
        $skippedLabels = array_map(
            static fn(array $s): string => $s['slug'] . ' (AiPBX >= ' . ($s['requires_aipbx'] ?? '') . ')',
            $skipped
        );
        $errorLabels = array_map(
            static fn(array $e): string => $e['slug'] . ': ' . $e['error'],
            $errors
        );

        $message = '';
        if ($updated !== [] && $skipped !== []) {
            $message = sprintf(
                t('plugins.msg_update_all_partial_skipped', 'Updated %d plugin(s): %s. Skipped %d requiring a newer AiPBX version: %s'),
                count($updated),
                implode(', ', $updatedLabels),
                count($skipped),
                implode(', ', $skippedLabels)
            );
        } elseif ($updated !== []) {
            $message = sprintf(
                t('plugins.msg_update_all_done', 'Updated %d plugin(s): %s'),
                count($updated),
                implode(', ', $updatedLabels)
            );
        } elseif ($skipped !== []) {
            $message = sprintf(
                t('plugins.msg_update_all_only_skipped', 'No plugins updated. Skipped %d plugin(s) requiring a newer AiPBX version: %s'),
                count($skipped),
                implode(', ', $skippedLabels)
            );
        } elseif ($errors === []) {
            $message = t('plugins.msg_update_all_none', 'All installed community plugins are already up to date.');
        }

        $error = $errors !== []
            ? sprintf(
                t('plugins.err_update_all_failed', 'Failed to update %d plugin(s): %s'),
                count($errors),
                implode('; ', $errorLabels)
            )
            : '';

        return [
            'success' => $errors === [],
            'message' => $message,
            'error'   => $error,
            'result'  => $res,
        ];
    }

    /**
     * CLI-only batch updater for installed community catalog plugins (used by scheduled updates).
     *
     * @return array{
     *     enabled: bool,
     *     checked: int,
     *     updated: list<array{slug: string, from: string, to: string}>,
     *     skipped: list<array{slug: string, from: string, to: string, reason: string, requires_aipbx?: string}>,
     *     errors: list<array{slug: string, error: string}>
     * }
     */
    public static function updateInstalledCatalogPluginsCli(bool $refresh = true): array
    {
        if (PHP_SAPI !== 'cli' && getenv('DB_NAME') !== 'asterisk_test') {
            throw new \RuntimeException('CLI only');
        }
        return self::runInstalledCatalogUpdates($refresh, null, 'Scheduled update');
    }

    /**
     * Shared locked runner that upgrades all installed custom plugins present in the signed catalog.
     *
     * @return array{
     *     enabled: bool,
     *     checked: int,
     *     updated: list<array{slug: string, from: string, to: string}>,
     *     skipped: list<array{slug: string, from: string, to: string, reason: string, requires_aipbx?: string}>,
     *     errors: list<array{slug: string, error: string}>
     * }
     */
    private static function runInstalledCatalogUpdates(bool $refresh, ?int $actorUserId, string $auditPrefix): array
    {
        if (!self::communityCatalogOn()) {
            return ['enabled' => false, 'checked' => 0, 'updated' => [], 'skipped' => [], 'errors' => []];
        }
        $customDir = self::customDir();
        is_dir($customDir) || @mkdir($customDir, 0750, true);
        $lock = @fopen($customDir . '/.catalog-update.lock', 'c');
        if (is_resource($lock)) {
            @flock($lock, LOCK_EX);
        }

        try {
            self::resetCache();
            $catalog = self::communityCatalog($refresh);
            $checked = 0;
            $updated = [];
            $skipped = [];
            $errors = [];

            foreach (self::allPlugins() as $p) {
                if (($p['source'] ?? '') !== 'custom' || empty($p['installed'])) {
                    continue;
                }
                $checked++;
                $slug = (string) ($p['slug'] ?? '');
                $entry = $catalog[$slug] ?? null;
                // Only a plugin that came from the catalog follows it by itself: an uploaded one
                // with the same slug may be a different, private plugin. The administrator can still
                // update it on the plugins page, after a warning.
                if ($entry === null || ($p['origin'] ?? '') !== 'catalog') {
                    continue;
                }
                $currentVersion = (string) ($p['version'] ?? '0.0.0');
                $targetVersion = (string) ($entry['version'] ?? '0.0.0');
                if (!version_compare($targetVersion, $currentVersion, '>')) {
                    continue;
                }
                $needs = (string) ($entry['requires_aipbx'] ?? '');
                if (!PluginCatalogClient::satisfiesRequiresAipbx($needs)) {
                    $skipped[] = [
                        'slug'           => $slug,
                        'from'           => $currentVersion,
                        'to'             => $targetVersion,
                        'reason'         => 'requires_aipbx',
                        'requires_aipbx' => $needs,
                    ];
                    continue;
                }
                try {
                    self::installCatalogEntry($slug, $entry);
                    $updated[] = ['slug' => $slug, 'from' => $currentVersion, 'to' => $targetVersion];
                    writeAuditLog(
                        'plugins',
                        'plugin',
                        $slug,
                        "{$auditPrefix} upgraded plugin {$slug} from {$currentVersion} to {$targetVersion}",
                        'update',
                        $actorUserId
                    );
                } catch (\Throwable $e) {
                    $errors[] = ['slug' => $slug, 'error' => $e->getMessage()];
                }
            }

            return [
                'enabled' => true,
                'checked' => $checked,
                'updated' => $updated,
                'skipped' => $skipped,
                'errors'  => $errors,
            ];
        } finally {
            if (is_resource($lock)) {
                @flock($lock, LOCK_UN);
                @fclose($lock);
            }
        }
    }

    /** The plugins list with the community catalog: rows to install, and newer versions of installed ones. */
    public static function withCatalog(array $plugins, bool $refresh = false): array
    {
        return PluginCatalogClient::mergeWithCatalog($plugins, self::communityCatalog($refresh));
    }

    /** Tests only: answers in place of the network, fn(string $url): ?string. */
    public static ?\Closure $fetch = null;

    /** An HTTPS download of at most $max bytes (GitHub's release links redirect once or twice). */
    private static function download(string $url, int $max, int $timeout = 30): ?string
    {
        return PluginCatalogClient::download($url, $max, $timeout, self::$fetch);
    }

    /**
     * Loads selectable items for built-in multi-picker `settings_schema` field types
     * (`roles`, `users`, `extensions`) with optional `exclude` filtering.
     *
     * @param array<string, mixed> $field
     * @return list<array{value: string, label: string, sub?: string}>
     */
    public static function schemaPickerOptions(array $field): array
    {
        $type = (string) ($field['type'] ?? '');
        $exclude = array_values(array_filter(
            array_map(static fn($v): string => trim((string) $v), is_array($field['exclude'] ?? null) ? $field['exclude'] : []),
            static fn(string $v): bool => $v !== ''
        ));
        $db = getDB();
        $items = [];

        if ($type === 'roles') {
            $rows = $db->query('SELECT role_key, role_name FROM sys_roles ORDER BY is_system DESC, role_name ASC')->fetchAll(PDO::FETCH_ASSOC) ?: [];
            if (function_exists('localizeRoles')) {
                $rows = localizeRoles($rows);
            }
            foreach ($rows as $r) {
                $val = (string) ($r['role_key'] ?? '');
                if ($val === '' || in_array($val, $exclude, true)) {
                    continue;
                }
                $label = trim((string) ($r['role_name'] ?? ''));
                $items[] = [
                    'value' => $val,
                    'label' => $label !== '' ? $label : $val,
                    'sub' => $val,
                ];
            }
        } elseif ($type === 'users') {
            $rows = $db->query('SELECT id, full_name, username, extension FROM sys_users WHERE is_active = 1 ORDER BY full_name ASC, username ASC')->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($rows as $u) {
                $val = (string) ((int) ($u['id'] ?? 0));
                $uname = (string) ($u['username'] ?? '');
                if ($val === '0' || in_array($val, $exclude, true) || ($uname !== '' && in_array($uname, $exclude, true))) {
                    continue;
                }
                $full = trim((string) ($u['full_name'] ?? ''));
                $ext = trim((string) ($u['extension'] ?? ''));
                $items[] = [
                    'value' => $val,
                    'label' => $full !== '' ? $full : $uname,
                    'sub' => $ext !== '' ? $ext : $uname,
                ];
            }
        } elseif ($type === 'extensions') {
            $rows = $db->query("SELECT extension, full_name, username FROM sys_users WHERE is_active = 1 AND extension IS NOT NULL AND extension != '' ORDER BY extension ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($rows as $u) {
                $ext = trim((string) ($u['extension'] ?? ''));
                if ($ext === '' || in_array($ext, $exclude, true)) {
                    continue;
                }
                $full = trim((string) ($u['full_name'] ?? ''));
                $uname = trim((string) ($u['username'] ?? ''));
                $items[] = [
                    'value' => $ext,
                    'label' => $ext . ' — ' . ($full !== '' ? $full : $uname),
                    'sub' => $uname,
                ];
            }
        }

        return $items;
    }

    /**
     * Save settings for a plugin from its settings form or REST API.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function savePluginSettings(string $slug, array $input, string $csrfToken, bool $partial = false): array
    {
        return PBXHelper::handleAction($csrfToken, function () use ($slug, $input, $partial) {
            $p = self::getPlugin($slug);
            if (!$p) {
                throw new \Exception(t('common.not_found', 'Plugin not found.'));
            }

            $schema = $p['settings_schema'] ?? [];
            $changes = [];
            foreach ($schema as $field) {
                $key = (string)($field['key'] ?? '');
                if ($key === '') {
                    continue;
                }
                $type = (string)($field['type'] ?? 'text');
                $isSecret = !empty($field['secret']);

                if ($type === 'boolean' || $type === 'checkbox') {
                    if ($partial && !array_key_exists($key, $input)) {
                        continue;
                    }
                    $val = (string)PBXHelper::boolFlag($input, $key, 0);
                    $changes[$key] = [$val, false];
                    continue;
                }

                if (in_array($type, ['roles', 'users', 'extensions'], true)) {
                    $presentKey = $key . '_present';
                    if (!array_key_exists($key, $input) && !array_key_exists($presentKey, $input)) {
                        continue;
                    }
                    $rawList = $input[$key] ?? [];
                    if (is_array($rawList)) {
                        $picked = array_values(array_unique(array_filter(
                            array_map(static fn($v): string => trim((string) $v), $rawList),
                            static fn(string $v): bool => $v !== ''
                        )));
                    } else {
                        $picked = array_values(array_unique(array_filter(
                            array_map('trim', explode(',', (string) $rawList)),
                            static fn(string $v): bool => $v !== ''
                        )));
                    }
                    $allowed = array_column(self::schemaPickerOptions($field), 'value');
                    foreach ($picked as $v) {
                        if (!in_array($v, $allowed, true)) {
                            throw new \InvalidArgumentException("Invalid option for setting {$key}.");
                        }
                    }
                    $changes[$key] = [implode(',', $picked), false];
                    continue;
                }

                if (!array_key_exists($key, $input)) {
                    continue;
                }
                if (is_array($input[$key])) {
                    throw new \InvalidArgumentException("Invalid value for setting {$key}.");
                }
                $rawVal = trim((string)$input[$key]);
                if (strlen($rawVal) > 65536) {
                    throw new \InvalidArgumentException("Setting {$key} exceeds maximum allowed length.");
                }
                if ($type === 'select' && is_array($field['options'] ?? null) && $field['options'] !== []) {
                    $allowedOpts = [];
                    foreach ($field['options'] as $optKey => $optVal) {
                        if (is_array($optVal) && array_key_exists('value', $optVal)) {
                            $allowedOpts[] = (string)$optVal['value'];
                        } elseif (is_string($optKey)) {
                            $allowedOpts[] = $optKey;
                        } else {
                            $allowedOpts[] = (string)$optVal;
                        }
                    }
                    if ($rawVal !== '' && !in_array($rawVal, $allowedOpts, true)) {
                        throw new \InvalidArgumentException("Invalid option for setting {$key}.");
                    }
                } elseif ($type === 'number' && $rawVal !== '') {
                    if (!is_numeric($rawVal)) {
                        throw new \InvalidArgumentException("Setting {$key} must be numeric.");
                    }
                    if (isset($field['min']) && is_numeric($field['min']) && (float)$rawVal < (float)$field['min']) {
                        throw new \InvalidArgumentException("Setting {$key} is below the minimum value.");
                    }
                    if (isset($field['max']) && is_numeric($field['max']) && (float)$rawVal > (float)$field['max']) {
                        throw new \InvalidArgumentException("Setting {$key} exceeds the maximum value.");
                    }
                }
                if ($isSecret && $rawVal === '') {
                    // Empty password/secret field on form submit preserves existing secret unless clear_secret is requested
                    if (!empty($input['clear_' . $key])) {
                        $changes[$key] = ['', true];
                    }
                    continue;
                }
                $changes[$key] = [$rawVal, $isSecret];
            }

            $db = getDB();
            $db->beginTransaction();
            try {
                if (!empty($p['hooks']['settings_validate'])) {
                    $lock = $db->prepare('SELECT slug FROM sys_plugins WHERE slug = ? FOR UPDATE');
                    $lock->execute([$slug]);
                    $manifest = self::discoverManifests()[$slug];
                    $validatorFile = $manifest['dir'] . '/admin/validate-settings.php';
                    if (!is_file($validatorFile)) {
                        throw new \RuntimeException('Plugin settings validator is missing.');
                    }
                    $validator = require $validatorFile;
                    if (!is_callable($validator)) {
                        throw new RuntimeException('Invalid plugin settings validator.');
                    }
                    $validator(array_replace(self::getAllSettings($slug), array_map(static fn(array $change): string => $change[0], $changes)));
                }
                foreach ($changes as $key => [$value, $secret]) {
                    self::setSetting($slug, $key, $value, $secret);
                }
                self::clearLegacyConfigSettings($p['hooks']['configures'] ?? null);
                $db->prepare('UPDATE sys_plugins SET config_version = config_version + 1, updated_at = NOW() WHERE slug = ?')
                    ->execute([$slug]);
                $db->commit();
            } catch (Throwable $e) {
                $db->rollBack();
                throw $e;
            }

            self::markPluginSyncDomain(is_array($p['hooks'] ?? null) ? $p['hooks'] : [], $slug, "Plugin settings updated: {$p['name']}");

            writeAuditLog('plugins', 'plugin_settings', $slug, "Plugin settings saved: {$p['name']}", 'update', $_SESSION['user_id'] ?? null);
            return sprintf(t('plugins.msg_settings_saved', 'Settings for "%s" saved.'), $p['name']);
        });
    }

    /**
     * Marks a plugin's declared `hooks.sync_domain` pending in Asterisk sync,
     * falling back to `general_dialplan` when the manifest declares a custom domain name.
     *
     * @param array<string, mixed> $hooks
     */
    private static function markPluginSyncDomain(array $hooks, string $slug, string $label, string $action = 'update'): void
    {
        try {
            require_once dirname(__DIR__) . '/pending_sync.php';
            if (!empty($hooks['sync_domain'])) {
                $dom = (string) $hooks['sync_domain'];
                $targetDom = defined('PENDING_SYNC_DOMAIN_MAP') && isset(PENDING_SYNC_DOMAIN_MAP[$dom])
                    ? $dom
                    : 'general_dialplan';
                markPendingSync($targetDom, 'plugin', $slug, $label, $action, $_SESSION['user_id'] ?? null);
            }
            if (!empty($hooks['destination'])) {
                markPendingSync('internal_numbers', 'plugin', $slug, $label, $action, $_SESSION['user_id'] ?? null);
            }
        } catch (\Throwable $e) {
        }
    }

    /**
     * Load destination modules from enabled plugins declaring `hooks.destination = true`
     * and providing `destination/Destination.php`. Fault-isolated per plugin.
     *
     * @return list<\PBX\Destinations\PBXPluginDestinationInterface>
     */
    public static function loadPluginDestinations(): array
    {
        $manifests = self::discoverManifests();
        $out = [];
        foreach (self::allPlugins() as $p) {
            if (empty($p['enabled']) || empty($p['hooks']['destination'])) {
                continue;
            }
            $slug = (string) $p['slug'];
            $m = $manifests[$slug] ?? null;
            if (!$m || empty($m['dir'])) {
                continue;
            }
            $destFile = $m['dir'] . '/destination/Destination.php';
            if (!is_file($destFile)) {
                continue;
            }
            try {
                $mod = require $destFile;
                if ($mod instanceof \PBX\Destinations\PBXPluginDestinationInterface) {
                    $key = $mod->getKey();
                    if (preg_match('/^[a-z][a-z0-9_]{1,31}$/D', $key) === 1) {
                        $out[] = $mod;
                    }
                }
            } catch (\Throwable $e) {
                error_log("plugin {$slug} destination/Destination.php: " . $e->getMessage());
            }
        }
        return $out;
    }

    public static function getSetting(string $slug, string $key, string $default = ''): string
    {
        return PluginKeyValueStore::getSetting($slug, $key, $default);
    }

    public static function setSetting(string $slug, string $key, string $value, bool $isSecret = false): void
    {
        PluginKeyValueStore::setSetting($slug, $key, $value, $isSecret);
    }

    /**
     * @return array<string, mixed>
     */
    public static function getAllSettings(string $slug, bool $maskSecrets = false): array
    {
        $p = self::getPlugin($slug);
        $schema = ($p && is_array($p['settings_schema'] ?? null)) ? $p['settings_schema'] : [];
        return PluginKeyValueStore::getAllSettings($slug, $schema, $maskSecrets);
    }

    // ------------------------------------------------------------------ KV Store

    /**
     * @return array<string, mixed>|null
     */
    public static function kvGet(string $slug, string $collection, string $itemKey): ?array
    {
        return PluginKeyValueStore::kvGet($slug, $collection, $itemKey);
    }

    /**
     * @param mixed $value
     */
    public static function kvSet(string $slug, string $collection, string $itemKey, mixed $value): void
    {
        PluginKeyValueStore::kvSet($slug, $collection, $itemKey, $value);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function kvList(string $slug, string $collection, int $limit = 100): array
    {
        return PluginKeyValueStore::kvList($slug, $collection, $limit);
    }

    public static function kvDelete(string $slug, string $collection, string $itemKey): bool
    {
        return PluginKeyValueStore::kvDelete($slug, $collection, $itemKey);
    }

    // ------------------------------------------------------------------ Hooks

    /** @return array{enabled: bool, settings: array}|null */
    public static function configurationProvider(string $key): ?array
    {
        $installed = self::installedMap();
        foreach (self::discoverManifests() as $slug => $manifest) {
            if (isset($installed[$slug]) && ($manifest['hooks']['configures'] ?? null) === $key) {
                $enabled = !empty($installed[$slug]['enabled']);
                return ['enabled' => $enabled, 'settings' => $enabled ? self::getAllSettings($slug) : []];
            }
        }
        return null;
    }

    private static function clearLegacyConfigSettings(mixed $capability): void
    {
        if (!is_string($capability) || !isset(self::LEGACY_CONFIG_SETTINGS[$capability])) {
            return;
        }
        $keys = self::LEGACY_CONFIG_SETTINGS[$capability];
        $placeholders = implode(', ', array_fill(0, count($keys), '?'));
        getDB()->prepare("DELETE FROM sys_settings WHERE setting_key IN ({$placeholders})")->execute($keys);
        resetSystemSettingsCache();
    }

    /**
     * Return all enabled plugins that subscribe to `$eventName` in `hooks.events`
     * or `service.hooks`.
     *
     * @return list<string>
     */
    public static function pluginsSubscribedToEvent(string $eventName): array
    {
        $slugs = [];
        $camelName = self::eventToHookName($eventName);
        foreach (self::allPlugins() as $p) {
            if (!$p['enabled']) {
                continue;
            }
            $evList = $p['hooks']['events'] ?? [];
            if (is_array($evList) && (in_array('*', $evList, true) || in_array($eventName, $evList, true))) {
                $slugs[] = (string)$p['slug'];
                continue;
            }
            $svcHooks = $p['service']['hooks'] ?? [];
            if (is_array($svcHooks) && (
                in_array('*', $svcHooks, true)
                || in_array($eventName, $svcHooks, true)
                || in_array($camelName, $svcHooks, true)
            )) {
                $slugs[] = (string)$p['slug'];
            }
        }
        return $slugs;
    }

    /**
     * Deliver a queued event to an isolated service plugin over its Unix socket
     * or to a legacy plugin's `events/handler.php` if present.
     *
     * @param array<string, mixed> $envelope
     */
    public static function deliverEventToPlugin(string $slug, string $eventName, array $envelope): void
    {
        if (!self::isEnabled($slug)) {
            return;
        }
        $manifests = self::discoverManifests();
        $m = $manifests[$slug] ?? null;
        if (!$m || empty($m['dir'])) {
            return;
        }
        $handlerFile = $m['dir'] . '/events/handler.php';
        $svc = self::normalizeServiceConfig($m['service'] ?? null);
        $camel = self::eventToHookName($eventName);
        $routeEventToSocket = $svc !== null && (
            in_array('*', $svc['hooks'], true)
            || in_array($eventName, $svc['hooks'], true)
            || in_array($camel, $svc['hooks'], true)
            || !is_file($handlerFile)
        );
        if ($routeEventToSocket) {
            $hookName = in_array($camel, $svc['hooks'], true) ? $camel : $eventName;
            try {
                $pluginSettings = self::getAllSettings($slug, false);
                $res = self::socketClient()->callHook($slug, $hookName, [
                    'event'    => $eventName,
                    'envelope' => $envelope,
                    'settings' => $pluginSettings,
                ], 12000);
                if (!$res['ok']) {
                    throw new \RuntimeException($res['error'] !== '' ? $res['error'] : ('HTTP ' . $res['status']));
                }
                self::recordPluginSuccess($slug);
            } catch (\Throwable $e) {
                self::recordPluginError($slug, 'event:' . $eventName, $e);
            }
            return;
        }
        if (is_file($handlerFile)) {
            try {
                $pluginSettings = self::getAllSettings($slug, false);
                $fn = require $handlerFile;
                if (is_callable($fn)) {
                    $fn($eventName, $envelope, $pluginSettings);
                }
                self::recordPluginSuccess($slug);
            } catch (\Throwable $e) {
                self::recordPluginError($slug, 'event:' . $eventName, $e);
            }
        }
    }

    /**
     * Run `sync/Sync.php` for all enabled plugins that register a custom `sync_domain`.
     * Fault-isolated per plugin so a broken third-party plugin never aborts core PBX sync.
     */
    public static function syncAllEnabledPlugins(): void
    {
        $manifests = self::discoverManifests();
        foreach (self::allPlugins() as $p) {
            if (!$p['enabled']) {
                continue;
            }
            $slug = (string)$p['slug'];
            $m = $manifests[$slug] ?? null;
            if (!$m || empty($m['dir'])) {
                continue;
            }
            $syncFile = $m['dir'] . '/sync/Sync.php';
            if (is_file($syncFile)) {
                try {
                    $settings = self::getAllSettings($slug, false);
                    $fn = require $syncFile;
                    if (is_callable($fn)) {
                        $fn($slug, $settings);
                    }
                    self::recordPluginSuccess($slug);
                } catch (\Throwable $e) {
                    self::recordPluginError($slug, 'sync', $e);
                }
            }
        }
    }

    private static function recordPluginSuccess(string $slug): void
    {
        try {
            getDB()->prepare("DELETE FROM sys_plugin_settings WHERE plugin_slug = ? AND setting_key = '_error_streak'")
                ->execute([$slug]);
        } catch (\Throwable $e) {
        }
    }

    /**
     * Circuit Breaker (Safe Mode): logs plugin runtime errors and automatically
     * disables a plugin if it throws 5 consecutive unhandled exceptions.
     */
    private static function recordPluginError(string $slug, string $context, \Throwable $e): void
    {
        try {
            $streak = (int)self::getSetting($slug, '_error_streak', '0') + 1;
            self::setSetting($slug, '_error_streak', (string)$streak, false);
            $msg = mb_substr("[{$context}] " . $e->getMessage(), 0, 220);
            writeAuditLog('plugins', 'plugin_error', $slug, "Plugin error ({$streak}/5): {$msg}", 'error', null);

            if ($streak >= 5) {
                getDB()->prepare('UPDATE sys_plugins SET enabled = 0, worker_enabled = 0, updated_at = NOW() WHERE slug = ?')
                    ->execute([$slug]);
                getDB()->prepare("DELETE FROM sys_plugin_settings WHERE plugin_slug = ? AND setting_key = '_worker_api_token'")
                    ->execute([$slug]);
                PluginTokenStore::revokePluginWorkerTokens($slug);
                self::cleanupPluginAsteriskConf($slug);
                $m = self::discoverManifests()[$slug] ?? null;
                if ($m && array_key_exists('service', $m)) {
                    try {
                        self::runServiceLifecycleCommand($slug, 'disable');
                    } catch (\Throwable $ignore) {
                    }
                }
                self::resetCache();
                self::syncAiProvidersRegistry();
                writeAuditLog('plugins', 'plugin_safe_mode', $slug, "Plugin auto-disabled (Safe Mode) after 5 consecutive errors: {$msg}", 'update', null);
            }
        } catch (\Throwable $ignore) {
        }
    }

    /**
     * Serve `/api/plugins/<slug>/<subPath>` for an enabled plugin that provides `public/handler.php`.
     */
    public static function servePublicEndpoint(string $slug, string $subPath = '', bool $oauthMetadata = false): void
    {
        header('Cache-Control: no-store');
        if (!self::isEnabled($slug)) {
            http_response_code(404);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'Plugin not found or disabled']);
            return;
        }
        $manifests = self::discoverManifests();
        $m = $manifests[$slug] ?? null;
        if ($oauthMetadata) {
            $metaSubPath = $m['hooks']['oauth_resource_metadata'] ?? '';
            if (!is_string($metaSubPath) || $metaSubPath === '') {
                http_response_code(404);
                return;
            }
            $subPath = '__oauth_metadata__';
        } elseif ($subPath === '__oauth_metadata__'
            || (is_string($m['hooks']['oauth_resource_metadata'] ?? null)
                && $m['hooks']['oauth_resource_metadata'] !== ''
                && $subPath === $m['hooks']['oauth_resource_metadata'])) {
            // Serve RFC 9728 metadata strictly via /.well-known/oauth-protected-resource/...
            http_response_code(404);
            return;
        }
        $handlerFile = ($m && !empty($m['dir'])) ? $m['dir'] . '/public/handler.php' : '';
        $svc = ($m !== null) ? self::normalizeServiceConfig($m['service'] ?? null) : null;
        if ($svc !== null && !empty($svc['public_http'])) {
            self::proxyServiceHttp($slug, $subPath);
            return;
        }
        if ($svc !== null && ($handlerFile === '' || !is_file($handlerFile) || empty($m['hooks']['public_endpoints']))) {
            http_response_code(404);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'Public HTTP endpoint is disabled for this plugin']);
            return;
        }
        if ($handlerFile === '' || !is_file($handlerFile)) {
            http_response_code(404);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'Public endpoint handler not defined']);
            return;
        }
        try {
            $settings = self::getAllSettings($slug, false);
            $fn = require $handlerFile;
            if (is_callable($fn)) {
                $fn($subPath, $settings);
            }
            self::recordPluginSuccess($slug);
        } catch (\Throwable $e) {
            self::recordPluginError($slug, 'public_endpoint', $e);
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'Plugin endpoint error']);
        }
    }

    /**
     * The `user_page` hook: a page at /apps/<slug> for signed-in users, not only administrators
     * (AiPBX 1.71+). The plugin decides who sees it: `user/visible.php` returns
     * fn(array $user, array $settings): bool (no file: everyone). Returns the plugin's directory,
     * or null when the plugin is off, has no such page or does not show it to this user.
     */
    public static function userPageDir(string $slug, array $user): ?string
    {
        // The page and the sidebar both ask during one request: the plugin's visible.php runs once.
        $key = $slug . "\0" . (string) ($user['id'] ?? '');
        if (!array_key_exists($key, self::$userPageCache)) {
            self::$userPageCache[$key] = self::userPageDirUncached($slug, $user);
        }
        return self::$userPageCache[$key];
    }

    private static function userPageDirUncached(string $slug, array $user): ?string
    {
        $p = self::getPlugin($slug);
        $dir = (string) (self::discoverManifests()[$slug]['dir'] ?? '');
        if (!$p || !$p['enabled'] || !is_array($p['hooks']['user_page'] ?? null) || $dir === '' || !is_file($dir . '/user/page.php')) {
            return null;
        }
        if (is_file($dir . '/user/visible.php')) {
            try {
                $fn = require $dir . '/user/visible.php';
                if (!is_callable($fn) || !$fn($user, self::getAllSettings($slug, false))) {
                    return null;
                }
            } catch (\Throwable $e) {
                error_log("plugin {$slug} user/visible.php: " . $e->getMessage());
                return null;
            }
        }
        return $dir;
    }

    /** A reference a plugin hands back for "open this item" (/apps/<slug>?focus=<ref>). */
    public const FOCUS_REF_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/D';

    /**
     * Summary cards plugins show on Call Center → Operator (AiPBX 1.87+), declared inside the user
     * page hook: `"user_page": {"operator_summary": {"label": "Open tickets", "icon": "fas fa-ticket-alt"}}`
     * plus `user/summary.php`, which returns fn(string $slug, array $settings, array $user): array
     * ['count' => int, 'items' => [['title' => …, 'subtitle' => …, 'badge' => …, 'focus' => ref]]].
     *
     * The page fetches /apps/<slug>?summary=1 (signed in, same checks as the user page) and draws the
     * card with core JavaScript and textContent; every link is /apps/<slug> or /apps/<slug>?focus=<ref>,
     * built here, never an address from the plugin. Label: `user_page.operator_summary` in the
     * plugin's lang files, then `label_i18n`, then `label`.
     *
     * @return list<array{slug: string, label: string, icon: string, href: string, url: string}>
     */
    public static function operatorSummaryCards(array $user): array
    {
        $lang = function_exists('getUserLanguage') ? getUserLanguage() : 'en';
        $cards = [];
        foreach (self::allPlugins() as $p) {
            $slug = (string) ($p['slug'] ?? '');
            $page = $p['hooks']['user_page'] ?? null;
            $hook = is_array($page) ? ($page['operator_summary'] ?? null) : null;
            if (!$p['enabled'] || !is_array($hook) || preg_match('/^[a-z0-9][a-z0-9-]{1,48}$/D', $slug) !== 1) {
                continue;
            }
            $dir = self::userPageDir($slug, $user);
            if ($dir === null || !is_file($dir . '/user/summary.php')) {
                continue;
            }
            $label = self::localizeText(
                $slug,
                'user_page.operator_summary',
                is_array($hook['label_i18n'] ?? null) ? $hook['label_i18n'] : null,
                is_string($hook['label'] ?? null) ? $hook['label'] : (string) $p['name'],
                $lang
            );
            $label = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $label));
            $cards[] = [
                'slug'  => $slug,
                'label' => mb_substr($label !== '' ? $label : (string) $p['name'], 0, 60),
                'icon'  => self::sanitizeIcon(is_string($hook['icon'] ?? null) ? $hook['icon'] : '', 'fas fa-list-ul'),
                'href'  => '/apps/' . $slug,
                'url'   => '/apps/' . $slug . '?summary=1',
            ];
        }
        return $cards;
    }

    /**
     * The summary of one plugin for this user, cleaned for the page: at most 10 items, short plain
     * strings, links built from the plugin's slug and a checked reference. Null when the plugin has
     * no summary for this user.
     *
     * @return array{count: int, items: list<array{title: string, subtitle: string, badge: string, href: string}>}|null
     */
    public static function operatorSummary(string $slug, array $user): ?array
    {
        $p = self::getPlugin($slug);
        $page = is_array($p) ? ($p['hooks']['user_page'] ?? null) : null;
        if (!is_array($page) || !is_array($page['operator_summary'] ?? null)) {
            return null;
        }
        $dir = self::userPageDir($slug, $user);
        if ($dir === null || !is_file($dir . '/user/summary.php')) {
            return null;
        }
        $fn = require $dir . '/user/summary.php';
        $raw = is_callable($fn) ? $fn($slug, self::getAllSettings($slug, false), $user) : null;
        if (!is_array($raw)) {
            return null;
        }
        $text = static function (mixed $v, int $max): string {
            $v = is_scalar($v) ? (string) $v : '';
            return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v)), 0, $max);
        };
        $items = [];
        $rawItems = array_values(array_filter(is_array($raw['items'] ?? null) ? $raw['items'] : [], 'is_array'));
        foreach (array_slice($rawItems, 0, 10) as $it) {
            $ref = is_scalar($it['focus'] ?? null) ? (string) $it['focus'] : '';
            $items[] = [
                'title'    => $text($it['title'] ?? '', 120),
                'subtitle' => $text($it['subtitle'] ?? '', 120),
                'badge'    => $text($it['badge'] ?? '', 40),
                'href'     => '/apps/' . $slug . (preg_match(self::FOCUS_REF_PATTERN, $ref) === 1 ? '?focus=' . rawurlencode($ref) : ''),
            ];
        }
        $count = is_numeric($raw['count'] ?? null) ? max(0, min(1000000, (int) $raw['count'])) : count($items);
        return ['count' => max($count, count($items)), 'items' => $items];
    }

    /** Sidebar items of the plugins' user pages this user may open, filtered by menu group ('apps', 'dashboard', or 'call_center'). */
    public static function userSidebarItems(array $user, string $group = 'apps'): array
    {
        $lang = function_exists('getUserLanguage') ? getUserLanguage() : 'en';
        $items = [];
        foreach (self::allPlugins() as $p) {
            $hook = $p['hooks']['user_page'] ?? null;
            if (!$p['enabled'] || !is_array($hook) || self::userPageDir($p['slug'], $user) === null) {
                continue;
            }
            $adminGroup = (string) ($p['hooks']['admin_page']['group'] ?? '');
            $fallbackGroup = in_array($adminGroup, ['call_center', 'dashboard'], true) ? $adminGroup : 'apps';
            $itemGroup = (string) ($hook['group'] ?? $fallbackGroup);
            if ($itemGroup !== $group) {
                continue;
            }
            $userPageLabel = self::localizeText(
                $p['slug'],
                'user_page.label',
                is_array($hook['label_i18n'] ?? null) ? $hook['label_i18n'] : null,
                (string) ($hook['label'] ?? $p['name']),
                $lang
            );
            $rawAfter = is_string($hook['after'] ?? null) ? trim($hook['after']) : '';
            $after = preg_match('/^[a-z0-9_-]{1,40}$/D', $rawAfter) === 1 ? $rawAfter : '';
            $items[] = [
                'href'      => '/apps/' . $p['slug'],
                'icon'      => self::sanitizeIcon((string) ($hook['icon'] ?? $p['icon'])),
                'label'     => ['plugin.user.' . $p['slug'], $userPageLabel],
                'show'      => true,
                'pages'     => ['app_' . $p['slug'] . '.php'],
                'uri'       => '/apps/' . $p['slug'],
                'after'     => $after,
                'is_plugin' => true,
            ];
        }
        return $items;
    }

    /**
     * Actions plugins add to each chat message (AiPBX 1.87+), declared inside the user page hook:
     * `"user_page": {"label": "Support", "chat_message_action": {"label": "Open ticket", "icon": "fas fa-ticket-alt"}}`.
     *
     * Kept inside `user_page` so older cores and validators ignore it. An action always opens the
     * plugin's own user page (/apps/<slug>) with the message in the query string; the page's
     * JavaScript (plugin_actions.js) builds that address, so no plugin code runs on the chat page and
     * no address comes from the manifest. Shown on the chat page and in the operator panel's mini
     * chat. Label: `user_page.chat_action` in the plugin's lang files, then `label_i18n`, then `label`.
     *
     * @return list<array{slug: string, label: string, icon: string, href: string}>
     */
    public static function chatMessageActions(array $user): array
    {
        return self::userPageActions($user, 'chat_message_action', 'user_page.chat_action', 'fas fa-share-square');
    }

    /**
     * Actions plugins add to calls on Call Center → Operator (AiPBX 1.87+), declared inside the user page
     * hook: `"user_page": {"label": "Support", "call_action": {"label": "Open ticket", "icon": "fas fa-ticket-alt"}}`.
     *
     * A button on the call in progress (the web phone's call) and on each recent call opens the
     * plugin's own user page (/apps/<slug>) with the call in the query string (number, name,
     * direction, queue, started_at, duration, call_id, source=call, reference=call-<id>); the page's
     * JavaScript (plugin_actions.js) builds that address, so no plugin code runs on the operator page
     * and no address comes from the manifest. Label: `user_page.call_action` in the plugin's lang
     * files, then `label_i18n`, then `label`.
     *
     * @return list<array{slug: string, label: string, icon: string, href: string}>
     */
    public static function callActions(array $user): array
    {
        return self::userPageActions($user, 'call_action', 'user_page.call_action', 'fas fa-share-square');
    }

    /**
     * The actions one kind of `user_page` sub-hook declares, for enabled plugins whose user page this
     * user may open (user/visible.php): a cut, control-character free label, a sanitized icon and
     * the plugin page as the only address.
     *
     * @return list<array{slug: string, label: string, icon: string, href: string}>
     */
    private static function userPageActions(array $user, string $hookKey, string $langKey, string $fallbackIcon): array
    {
        $lang = function_exists('getUserLanguage') ? getUserLanguage() : 'en';
        $actions = [];
        foreach (self::allPlugins() as $p) {
            $slug = (string) ($p['slug'] ?? '');
            $page = $p['hooks']['user_page'] ?? null;
            $hook = is_array($page) ? ($page[$hookKey] ?? null) : null;
            if (!$p['enabled'] || !is_array($hook) || preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/D', $slug) !== 1
                || self::userPageDir($slug, $user) === null) {
                continue;
            }
            $label = self::localizeText(
                $slug,
                $langKey,
                is_array($hook['label_i18n'] ?? null) ? $hook['label_i18n'] : null,
                is_string($hook['label'] ?? null) ? $hook['label'] : (string) $p['name'],
                $lang
            );
            $label = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $label));
            $actions[] = [
                'slug'  => $slug,
                'label' => mb_substr($label !== '' ? $label : (string) $p['name'], 0, 40),
                'icon'  => self::sanitizeIcon(is_string($hook['icon'] ?? null) ? $hook['icon'] : '', $fallbackIcon),
                'href'  => '/apps/' . $slug,
            ];
        }
        return $actions;
    }

    /**
     * Resolve the effective admin-page sidebar group for a plugin.
     *
     * Supports an optional manifest-declared `hooks.admin_page.group_setting` key whose saved
     * plugin setting overrides `hooks.admin_page.group` when it matches `ADMIN_SIDEBAR_GROUPS`.
     *
     * @param array<string, mixed> $plugin
     */
    public static function resolveAdminSidebarGroup(array $plugin): string
    {
        $adminHook = is_array($plugin['hooks']['admin_page'] ?? null) ? $plugin['hooks']['admin_page'] : [];
        $manifestGroup = is_string($adminHook['group'] ?? null) ? trim($adminHook['group']) : '';
        $fallbackGroup = in_array($manifestGroup, self::ADMIN_SIDEBAR_GROUPS, true)
            ? $manifestGroup
            : ((string) ($plugin['category'] ?? '') === 'ai' ? 'ai' : 'integrations');

        $groupSettingKey = is_string($adminHook['group_setting'] ?? null) ? trim($adminHook['group_setting']) : '';
        if ($groupSettingKey !== '' && preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $groupSettingKey) === 1) {
            $slug = (string) ($plugin['slug'] ?? '');
            if ($slug !== '') {
                $override = trim(self::getSetting($slug, $groupSettingKey, ''));
                if ($override !== '' && in_array($override, self::ADMIN_SIDEBAR_GROUPS, true)) {
                    return $override;
                }
            }
        }
        return $fallbackGroup;
    }

    /**
     * Return dynamic sidebar items for enabled custom/catalog plugins that do
     * not already have a dedicated built-in route in `sidebar_menu.php`.
     *
     * @return list<array<string, mixed>>
     */
    public static function dynamicSidebarItems(bool $isAdmin, string $targetGroup = 'integrations'): array
    {
        if (!$isAdmin) {
            return [];
        }
        $lang = function_exists('getUserLanguage') ? getUserLanguage() : 'en';
        $items = [];
        foreach (self::allPlugins() as $p) {
            if (!$p['enabled']) {
                continue;
            }
            $adminHook = $p['hooks']['admin_page'] ?? null;
            // Built-in routes (/google-integration, /ms-teams, /web-widgets, /ai-*) are already placed in their respective groups
            $genericRoute = '/plugins/' . $p['slug'];
            if (is_array($adminHook) && !empty($adminHook['route']) && $adminHook['route'] !== $genericRoute) {
                continue;
            }
            $pluginGroup = self::resolveAdminSidebarGroup($p);
            if ($pluginGroup !== $targetGroup) {
                continue;
            }
            if ($p['settings_url'] === $genericRoute) {
                $menuFallback = (is_array($adminHook) && is_string($adminHook['label'] ?? null) && trim($adminHook['label']) !== '')
                    ? trim($adminHook['label'])
                    : (string) $p['name'];
                $menuLabel = self::localizeText(
                    $p['slug'],
                    'admin_page.label',
                    (is_array($adminHook) && is_array($adminHook['label_i18n'] ?? null)) ? $adminHook['label_i18n'] : null,
                    $menuFallback,
                    $lang
                );
                $safeStyle = self::sanitizeIconStyle((string) $p['icon_style']);
                $rawAfter = (is_array($adminHook) && is_string($adminHook['after'] ?? null)) ? trim($adminHook['after']) : '';
                $after = preg_match('/^[a-z0-9_-]{1,40}$/D', $rawAfter) === 1 ? $rawAfter : '';
                $items[] = [
                    'href'       => $genericRoute,
                    'icon'       => self::sanitizeIcon((string) $p['icon']),
                    'icon_style' => $safeStyle !== '' ? $safeStyle : null,
                    'label'      => ['plugin.' . $p['slug'], $menuLabel],
                    'title'      => ['plugin.title.' . $p['slug'], (string) $p['name']],
                    'show'       => true,
                    'pages'      => ['plugin_' . $p['slug'] . '.php'],
                    'uri'        => '/plugins/' . $p['slug'],
                    'after'      => $after,
                    'is_plugin'  => true,
                ];
            }
        }
        return $items;
    }

    /**
     * Return a PDO connection capable of running validated `plg_*` DDL statements.
     * Uses `MIGRATOR_DB_USER` / `MIGRATOR_DB_PASS` from `/etc/ai-pbx-migrator.env` (or
     * `/etc/ai-pbx.env`) when configured (since runtime `aipbx_portal` is restricted
     * to DML: SELECT/INSERT/UPDATE/DELETE), falling back to `getDB()` in test environments.
     */
    /**
     * Validate and apply `schema.sql` (or `migrations/install.sql`) for a plugin.
     * Security rule: Plugins may ONLY create tables prefixed with `plg_` (`^plg_[a-z0-9_]{2,58}$`).
     *
     * @return list<string> Names of `plg_*` tables created/verified
     */
    public static function applyPluginSchema(string $slug, string $pluginDir): array
    {
        return PluginSchemaValidator::applyPluginSchema($slug, $pluginDir, self::discoverManifests());
    }

    /**
     * Apply `schema.sql` (`plg_*` tables) for all currently enabled plugins.
     * Invoked during `install.sh --upgrade` (`aipbx-update`) so background workers
     * have all required plugin tables before any admin page is visited.
     */
    public static function syncAllEnabledPluginSchemas(): void
    {
        $manifests = self::discoverManifests();
        foreach (self::allPlugins() as $p) {
            if (!$p['enabled']) {
                continue;
            }
            $slug = (string)$p['slug'];
            $m = $manifests[$slug] ?? null;
            if (!$m || empty($m['dir'])) {
                continue;
            }
            try {
                self::applyPluginSchema($slug, (string)$m['dir']);
            } catch (\Throwable $e) {
                self::recordPluginError($slug, 'schema_sync', $e);
                if (defined('STDERR')) {
                    @fwrite(STDERR, "[WARN] Plugin schema sync failed for '{$slug}': " . $e->getMessage() . "\n");
                }
            }
        }
        self::syncAiProvidersRegistry();
    }

    /**
     * Collect all enabled declarative `hooks.ai_provider` plugin definitions and write the shared
     * JSON registry consumed by AiProviderManifest (PHP) and ai/aipbx_ai/providers.py (Python).
     */
    public static function syncAiProvidersRegistry(): void
    {
        $reserved = PluginAiProviderRegistry::reservedProviderIds();
        $providers = [];
        $all = self::allPlugins();
        usort($all, static fn(array $a, array $b): int => strcmp((string) ($a['slug'] ?? ''), (string) ($b['slug'] ?? '')));
        foreach ($all as $p) {
            if (empty($p['enabled'])) {
                continue;
            }
            $raw = $p['hooks']['ai_provider'] ?? null;
            if (!is_array($raw)) {
                continue;
            }
            $norm = PluginAiProviderRegistry::normalizeProvider($raw, $reserved);
            if ($norm === null) {
                continue;
            }
            $id = (string) $norm['id'];
            if (isset($providers[$id])) {
                continue;
            }
            $providers[$id] = $norm;
        }
        PluginAiProviderRegistry::writeRegistry($providers);
        if (class_exists('AiProviderManifest', false)) {
            AiProviderManifest::resetCache();
        }
        if (class_exists('\PBX\Destinations\DestinationRegistry', false)) {
            \PBX\Destinations\DestinationRegistry::reset();
        }
    }

    /**
     * Parse raw SQL from a plugin's `schema.sql` and enforce the `plg_` table sandbox.
     *
     * @return list<array{table: string, sql: string}>
     */
    public static function parseAndValidatePluginSchemaSql(string $rawSql): array
    {
        return PluginSchemaValidator::parseAndValidate($rawSql);
    }

    /**
     * Drop `plg_*` tables owned by a plugin when it is uninstalled.
     *
     * @param array<string, mixed> $manifest
     */
    public static function dropPluginTables(string $slug, array $manifest): void
    {
        self::$dbCache = null;
        $manifests = self::discoverManifests();
        $otherInstalled = [];
        foreach (self::allPlugins() as $otherPlugin) {
            $otherSlug = (string) ($otherPlugin['slug'] ?? '');
            if ($otherSlug === '' || $otherSlug === $slug || empty($otherPlugin['installed'])) {
                continue;
            }
            if (isset($manifests[$otherSlug])) {
                $otherInstalled[] = $manifests[$otherSlug];
            }
        }
        PluginSchemaValidator::dropPluginTables($slug, $manifest, $otherInstalled);
    }

    /**
     * Execute `worker/tick.php` for all enabled plugins that declare `hooks.worker`.
     * Called periodically by `web/bin/webhook_worker.php`.
     */
    public static function tickAllEnabledWorkers(): void
    {
        $manifests = self::discoverManifests();
        foreach (self::allPlugins() as $p) {
            if (!$p['enabled'] || empty($p['worker_enabled'])) {
                continue;
            }
            $slug = (string)$p['slug'];
            $m = $manifests[$slug] ?? null;
            if (!$m || empty($m['dir'])) {
                continue;
            }
            $tickFile = $m['dir'] . '/worker/tick.php';
            $svc = self::normalizeServiceConfig($m['service'] ?? null);
            $routeWorkerToSocket = $svc !== null && (
                in_array('worker', $svc['hooks'], true)
                || in_array('*', $svc['hooks'], true)
                || !is_file($tickFile)
            );
            if ($routeWorkerToSocket) {
                if (!empty($m['hooks']['worker']) || in_array('worker', $svc['hooks'], true)) {
                    try {
                        $settings = self::getAllSettings($slug, false);
                        $res = self::socketClient()->callHook($slug, 'worker', [
                            'slug'     => $slug,
                            'settings' => $settings,
                        ], 15000);
                        if (!$res['ok']) {
                            throw new \RuntimeException($res['error'] !== '' ? $res['error'] : ('HTTP ' . $res['status']));
                        }
                        self::recordPluginSuccess($slug);
                    } catch (\Throwable $e) {
                        self::recordPluginError($slug, 'worker', $e);
                    }
                }
                continue;
            }
            if (is_file($tickFile)) {
                try {
                    $settings = self::getAllSettings($slug, false);
                    $fn = require $tickFile;
                    if (is_callable($fn)) {
                        $fn($slug, $settings);
                    }
                    self::recordPluginSuccess($slug);
                } catch (\Throwable $e) {
                    self::recordPluginError($slug, 'worker', $e);
                }
            }
        }
    }

    private static function cleanupPluginAsteriskConf(string $slug): void
    {
        $safe = preg_replace('/[^a-z0-9_-]/', '', $slug);
        if ($safe === '' || !defined('ASTERISK_PBX_DIR')) {
            return;
        }
        // Reload what was removed: without it a disabled plugin's dialplan and
        // endpoints stayed live in Asterisk until the next Apply.
        $reloads = [
            "pjsip_plugin_{$safe}.conf"      => 'pjsip reload',
            "extensions_plugin_{$safe}.conf" => 'dialplan reload',
            "hep_plugin_{$safe}.conf"        => 'module reload res_hep.so',
        ];
        foreach ($reloads as $f => $reload) {
            $path = ASTERISK_PBX_DIR . '/' . $f;
            if (is_file($path) && @unlink($path)) {
                require_once dirname(__DIR__) . '/asterisk_helper.php';
                AsteriskHelper::execCLI($reload);
            }
        }
    }

    private static function removeDirectoryRecursive(string $dir): void
    {
        PluginArchiveInstaller::removeDirectoryRecursive($dir);
    }

    // ------------------------------------------------------------------ Isolated Service Plugins

    /**
     * @return array{runtime: string, entry: string, network: string, memory_max: string, cpu_quota: string, public_http: bool, hooks: list<string>}|null
     */
    public static function normalizeServiceConfig(mixed $raw): ?array
    {
        return PluginServiceBridge::normalizeServiceConfig($raw);
    }

    public static function eventToHookName(string $eventName): string
    {
        return PluginServiceBridge::eventToHookName($eventName);
    }

    /**
     * Validate structural manifest rules for `"service"` (without requiring extracted files yet).
     *
     * @param array<string, mixed> $manifest
     */
    public static function validateServiceStructure(array $manifest): void
    {
        PluginServiceBridge::validateServiceStructure($manifest);
    }

    /**
     * Validate `"service"` manifest and verify `entry` exists strictly inside `$pluginDir`.
     *
     * @param array<string, mixed> $manifest
     */
    public static function validateServiceManifest(array $manifest, string $pluginDir): void
    {
        PluginServiceBridge::validateServiceManifest($manifest, $pluginDir);
    }

    /**
     * Dispatch a named hook (e.g. `onCallEnded`) to an enabled isolated service plugin via its Unix socket.
     *
     * @param array<string, mixed> $payload
     * @return array{ok: bool, status: int, body: string, json: array<string, mixed>|null, headers: array<string, string>, error: string}
     */
    public static function dispatchHook(string $slug, string $hookName, array $payload = [], int $timeoutMs = 3000): array
    {
        if (!self::isEnabled($slug)) {
            throw new \RuntimeException("Plugin '{$slug}' is not enabled.");
        }
        $m = self::discoverManifests()[$slug] ?? null;
        if (!$m || self::normalizeServiceConfig($m['service'] ?? null) === null) {
            throw new \RuntimeException("Plugin '{$slug}' is not an isolated service plugin.");
        }
        $res = self::socketClient()->callHook($slug, $hookName, $payload, $timeoutMs);
        if ($res['ok']) {
            self::recordPluginSuccess($slug);
        } else {
            self::recordPluginError($slug, 'hook:' . $hookName, new \RuntimeException($res['error'] !== '' ? $res['error'] : ('HTTP ' . $res['status'])));
        }
        return $res;
    }

    /**
     * Returns true when an isolated service plugin must execute its external hooks
     * inside its systemd + Unix-socket sandbox rather than in-process PHP.
     */
    public static function isServiceEnforced(string $slug): bool
    {
        $m = self::discoverManifests()[$slug] ?? null;
        if (!$m || self::normalizeServiceConfig($m['service'] ?? null) === null) {
            return false;
        }
        if (self::$socketClient !== null) {
            return self::$socketClient->socketExists($slug);
        }
        if (getenv('DB_NAME') === 'asterisk_test') {
            return false;
        }
        return self::isEnabled($slug) && is_dir(PluginSocketClient::DEFAULT_SOCKET_DIR);
    }

    /**
     * Call an isolated sidecar hook without incrementing Safe Mode error counters
     * when remote APIs return expected application errors or unreachable upstream states.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function callServiceHook(string $slug, string $hookName, array $payload = [], int $timeoutMs = 15000): array
    {
        return PluginServiceBridge::callServiceHook(self::socketClient(), $slug, $hookName, $payload, $timeoutMs);
    }

    /**
     * Return systemd unit + Unix socket + policy status for `/plugins/<slug>` UI and API.
     *
     * @return array<string, mixed>
     */
    public static function serviceStatus(string $slug): array
    {
        $p = self::getPlugin($slug);
        if (!$p || empty($p['service'])) {
            return ['isolated' => false];
        }
        return PluginServiceBridge::serviceStatus(self::socketClient(), $slug, $p);
    }

    /**
     * @return array{success: bool, logs: string, error: string}
     */
    public static function serviceLogs(string $slug, int $lines = 100): array
    {
        $p = self::getPlugin($slug);
        if (!$p || empty($p['service'])) {
            return ['success' => false, 'logs' => '', 'error' => 'Not an isolated service plugin.'];
        }
        return PluginServiceBridge::serviceLogs($slug, $lines);
    }

    /**
     * @return array<string, mixed>
     */
    public static function restartService(string $slug, string $csrfToken): array
    {
        return PBXHelper::handleAction($csrfToken, static function () use ($slug): string {
            $p = self::getPlugin($slug);
            if (!$p || empty($p['service'])) {
                throw new \Exception(t('plugins.err_not_isolated', 'Plugin does not run an isolated systemd service.'));
            }
            if (empty($p['installed']) || empty($p['enabled'])) {
                throw new \Exception(t('plugins.err_service_disabled', 'Enable the plugin before restarting its service.'));
            }
            PluginServiceBridge::runServiceLifecycleCommand($slug, 'restart');
            writeAuditLog('plugins', 'plugin_service', $slug, "Isolated plugin service restarted: {$p['name']}", 'update', $_SESSION['user_id'] ?? null);
            return sprintf(t('plugins.msg_service_restarted', 'Service for "%s" restarted.'), (string)$p['name']);
        });
    }

    private static function socketClient(): PluginSocketClient
    {
        return self::$socketClient ?? new PluginSocketClient();
    }

    private static function proxyServiceHttp(string $slug, string $subPath): void
    {
        PluginServiceBridge::proxyServiceHttp(
            self::socketClient(),
            $slug,
            $subPath,
            static function () use ($slug): void {
                self::recordPluginSuccess($slug);
            },
            static function (\Throwable $e) use ($slug): void {
                // Do not let unauthenticated external proxy timeouts trip the permanent Safe-Mode kill switch.
                error_log("Plugin public proxy error ({$slug}): " . $e->getMessage());
            }
        );
    }

    private static function runServiceLifecycleCommand(string $slug, string $op): void
    {
        PluginServiceBridge::runServiceLifecycleCommand($slug, $op);
    }
}
