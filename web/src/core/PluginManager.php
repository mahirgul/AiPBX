<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/helpers.php';
require_once dirname(__DIR__) . '/secret_box.php';
require_once dirname(__DIR__) . '/services/ApiTokenService.php';
require_once __DIR__ . '/PluginSocketClient.php';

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
    /** A plugin zip may unpack to this much. */
    private const MAX_UNPACKED_BYTES = 209715200;
    private const MAX_ZIP_ENTRIES = 20000;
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
        return is_dir('/var/lib/aipbx') ? '/var/lib/aipbx/plugins' : sys_get_temp_dir() . '/aipbx_plugins';
    }

    /** @var array<string, ?string> userPageDir() answers of this request */
    private static array $userPageCache = [];

    public static function resetCache(): void
    {
        self::$dbCache = null;
        self::$manifestCache = null;
        self::$userPageCache = [];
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
            if (!is_dir($baseDir)) {
                continue;
            }
            foreach (glob($baseDir . '/*/plugin.json') ?: [] as $manifestFile) {
                $raw = @file_get_contents($manifestFile);
                if (!is_string($raw) || $raw === '') {
                    continue;
                }
                $manifest = json_decode($raw, true);
                if (!is_array($manifest)) {
                    continue;
                }
                $slug = (string)($manifest['slug'] ?? basename(dirname($manifestFile)));
                if (!preg_match('/^[a-z0-9][a-z0-9-]{1,48}$/', $slug)) {
                    continue;
                }
                $manifest['slug'] = $slug;
                $manifest['source'] = $sourceType;
                $manifest['dir'] = dirname($manifestFile);
                self::$manifestCache[$slug] = $manifest;
            }
        }

        return self::$manifestCache;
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

            $name = (string)($m['name_i18n'][$lang] ?? $m['name'] ?? $dbRow['name'] ?? $slug);
            $desc = (string)($m['description_i18n'][$lang] ?? $m['description'] ?? '');
            $category = (string)($m['category'] ?? 'integration');
            $icon = (string)($m['icon'] ?? 'fas fa-puzzle-piece');
            $iconStyle = (string)($m['icon_style'] ?? '');

            $hooks = is_array($m['hooks'] ?? null) ? $m['hooks'] : [];
            $service = self::normalizeServiceConfig($m['service'] ?? null);
            $adminPageHook = is_array($hooks['admin_page'] ?? null) ? $hooks['admin_page'] : null;
            $settingsUrl = null;
            if ($adminPageHook) {
                $settingsUrl = !empty($adminPageHook['route'])
                    ? (string)$adminPageHook['route']
                    : '/plugins/' . $slug;
            } elseif (!empty($m['settings_schema']) || $service !== null) {
                $settingsUrl = '/plugins/' . $slug;
            }

            // "Official" comes from where the plugin is installed, never from
            // its own manifest: an uploaded .zip could claim "type": "official"
            // and get the badge. A bundled plugin may still mark itself community.
            $source = (string)($m['source'] ?? $dbRow['source'] ?? 'official');
            $rawType = (string)($m['type'] ?? ($source === 'official' ? 'official' : 'community'));
            $type = ($source === 'official' && $rawType === 'official') ? 'official' : 'community';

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

    /**
     * Install and enable a plugin from the catalog or custom directory.
     *
     * @return array<string, mixed>
     */
    public static function enable(string $slug, string $csrfToken): array
    {
        return PBXHelper::handleAction($csrfToken, function () use ($slug) {
            $manifests = self::discoverManifests();
            $m = $manifests[$slug] ?? null;
            if (!$m) {
                throw new \Exception(sprintf(t('plugins.err_not_found', 'Plugin "%s" not found in catalog.'), $slug));
            }
            if (array_key_exists('service', $m)) {
                self::validateServiceManifest($m, (string)($m['dir'] ?? ''));
            }

            $db = getDB();
            $stmt = $db->prepare(
                "INSERT INTO sys_plugins (slug, name, version, source, enabled, worker_enabled, config_version, installed_at, updated_at)
                 VALUES (?, ?, ?, ?, 1, ?, 1, NOW(), NOW())
                 ON DUPLICATE KEY UPDATE name = VALUES(name), version = VALUES(version), enabled = 1,
                 worker_enabled = VALUES(worker_enabled), updated_at = NOW()"
            );
            $hasWorker = !empty($m['hooks']['worker']) ? 1 : 0;
            $stmt->execute([
                $slug,
                (string)($m['name'] ?? $slug),
                (string)($m['version'] ?? '1.0.0'),
                (string)($m['source'] ?? 'official'),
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

            // Issue scoped loopback API token if the plugin uses a background worker or scopes
            if ($hasWorker || !empty($m['scopes'])) {
                $scopes = is_array($m['scopes'] ?? null) ? $m['scopes'] : [];
                $rawToken = ApiTokenService::issuePluginToken($slug, (string)($m['name'] ?? $slug), $scopes);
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

            // If plugin defines an Asterisk sync_domain hook, mark it pending
            if (!empty($m['hooks']['sync_domain'])) {
                try {
                    require_once dirname(__DIR__) . '/asterisk_sync.php';
                    $dom = (string)$m['hooks']['sync_domain'];
                    $targetDom = defined('PENDING_SYNC_DOMAIN_MAP') && isset(PENDING_SYNC_DOMAIN_MAP[$dom]) ? $dom : 'general_dialplan';
                    markPendingSync($targetDom, 'plugin', $slug, "Plugin enabled: {$m['name']}", 'update', $_SESSION['user_id'] ?? null);
                } catch (\Throwable $e) {
                }
            }

            writeAuditLog('plugins', 'plugin', $slug, "Plugin enabled: {$m['name']} (v{$m['version']})", 'update', $_SESSION['user_id'] ?? null);
            return sprintf(t('plugins.msg_enabled', 'Plugin "%s" has been installed and enabled.'), (string)($m['name'] ?? $slug));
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
            $p = self::getPlugin($slug);
            if (!$p) {
                throw new \Exception(t('common.not_found', 'Plugin not found.'));
            }

            getDB()->prepare('UPDATE sys_plugins SET enabled = 0, worker_enabled = 0, updated_at = NOW() WHERE slug = ?')
                ->execute([$slug]);
            getDB()->prepare("DELETE FROM sys_plugin_settings WHERE plugin_slug = ? AND setting_key = '_worker_api_token'")
                ->execute([$slug]);
            ApiTokenService::revokePluginWorkerTokens($slug);
            self::cleanupPluginAsteriskConf($slug);
            if (!empty($p['is_isolated'])) {
                self::runServiceLifecycleCommand($slug, 'disable');
            }
            self::resetCache();

            if (!empty($p['hooks']['sync_domain'])) {
                try {
                    require_once dirname(__DIR__) . '/asterisk_sync.php';
                    $dom = (string)$p['hooks']['sync_domain'];
                    $targetDom = defined('PENDING_SYNC_DOMAIN_MAP') && isset(PENDING_SYNC_DOMAIN_MAP[$dom]) ? $dom : 'general_dialplan';
                    markPendingSync($targetDom, 'plugin', $slug, "Plugin disabled: {$p['name']}", 'update', $_SESSION['user_id'] ?? null);
                } catch (\Throwable $e) {
                }
            }

            writeAuditLog('plugins', 'plugin', $slug, "Plugin disabled: {$p['name']}", 'update', $_SESSION['user_id'] ?? null);
            return sprintf(t('plugins.msg_disabled', 'Plugin "%s" has been disabled.'), $p['name']);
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
            ApiTokenService::revokePluginTokens($slug);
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
            writeAuditLog('plugins', 'plugin', $slug, "Plugin uninstalled: {$p['name']}", 'delete', $_SESSION['user_id'] ?? null);
            return sprintf(t('plugins.msg_uninstalled', 'Plugin "%s" has been uninstalled.'), $p['name']);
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
        if (!class_exists('ZipArchive')) {
            throw new \Exception('PHP ZipArchive extension is required to extract plugin packages.');
        }

        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new \Exception(t('plugins.err_invalid_zip', 'Could not open the uploaded .zip archive.'));
        }
        // Before walking the entries: millions of tiny ones in a small zip would keep this busy.
        if ($zip->numFiles > self::MAX_ZIP_ENTRIES) {
            $zip->close();
            throw new \Exception(t('plugins.err_zip_unpacked'));
        }

        // Security inspection: block path traversal (Zip-Slip), absolute paths, and locate plugin.json
        $manifestContent = null;
        $prefixDir = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $entryName = (string)($stat['name'] ?? '');
            if ($entryName === '' || str_contains($entryName, '..') || str_starts_with($entryName, '/') || str_starts_with($entryName, '\\')) {
                $zip->close();
                throw new \Exception(t('plugins.err_unsafe_zip', 'Unsafe path detected inside plugin archive.'));
            }
            if ($entryName === 'plugin.json') {
                $manifestContent = $zip->getFromIndex($i);
                $prefixDir = '';
            } elseif (preg_match('#^([a-zA-Z0-9_-]+/)plugin\.json$#', $entryName, $m) && $manifestContent === null) {
                $manifestContent = $zip->getFromIndex($i);
                $prefixDir = $m[1];
            }
        }

        if (!is_string($manifestContent) || $manifestContent === '') {
            $zip->close();
            throw new \Exception(t('plugins.err_missing_manifest', 'Archive does not contain a valid plugin.json manifest.'));
        }

        $manifest = json_decode($manifestContent, true);
        if (!is_array($manifest)) {
            $zip->close();
            throw new \Exception(t('plugins.err_invalid_manifest', 'plugin.json is not valid JSON.'));
        }

        $slug = trim((string)($manifest['slug'] ?? ''));
        $name = trim((string)($manifest['name'] ?? ''));
        $version = trim((string)($manifest['version'] ?? '1.0.0'));
        if (!preg_match('/^[a-z0-9][a-z0-9-]{1,48}$/', $slug) || $name === '' || ($expectSlug !== '' && $slug !== $expectSlug)
            || ($expectVersion !== '' && $version !== $expectVersion)) {
            $zip->close();
            throw new \Exception(t('plugins.err_manifest_fields', 'plugin.json must define a valid "slug" (lowercase alphanumeric + hyphens) and "name".'));
        }

        // "requires_aipbx": "1.71.0" — a plugin that needs a newer AiPBX says so instead of failing later.
        $needs = (string) ($manifest['requires_aipbx'] ?? '');
        if ($needs !== '' && AIPBX_VERSION !== 'dev' && version_compare(AIPBX_VERSION, $needs, '<')) {
            $zip->close();
            throw new \Exception(sprintf(t('plugins.err_requires_aipbx'), $name, $needs));
        }

        // Prevent overwriting official catalog plugins via custom upload
        if (is_dir(self::catalogDir() . '/' . $slug)) {
            $zip->close();
            throw new \Exception(sprintf(t('plugins.err_reserved_slug', 'Slug "%s" is reserved by an official catalog plugin.'), $slug));
        }

        if (array_key_exists('service', $manifest)) {
            try {
                self::validateServiceStructure($manifest);
            } catch (\Throwable $e) {
                $zip->close();
                throw $e;
            }
        }

        // The upload limit counts the compressed size: a small zip can unpack to fill the disk.
        $unpacked = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $unpacked += (int) ($zip->statIndex($i)['size'] ?? 0);
        }
        if ($unpacked > self::MAX_UNPACKED_BYTES) { // the number of entries was checked on opening
            $zip->close();
            throw new \Exception(t('plugins.err_zip_unpacked'));
        }

        // Extract to a staging directory and syntax-check all PHP files before moving into place.
        // The staging directory sits inside the plugins directory: Apache runs with
        // PrivateTmp, and rename() cannot move a directory from that /tmp to another
        // mount (EXDEV), so every upload failed with "Failed to move extracted plugin".
        // glob('*') in discoverManifests() skips the dot directory.
        $targetBase = self::customDir();
        if (!is_dir($targetBase)) {
            @mkdir($targetBase, 0750, true);
        }
        $stageDir = $targetBase . '/.stage-' . bin2hex(random_bytes(8));
        is_dir($stageDir) || @mkdir($stageDir, 0700, true);

        $targetDir = $targetBase . '/' . $slug;
        $lock = null;
        $oldDir = '';
        $swapped = false;
        $db = null;
        $ownTransaction = false;
        $savepoint = null;
        try {
            $written = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entryName = (string)$zip->getNameIndex($i);
                if ($prefixDir === '') {
                    $relPath = $entryName;
                } elseif (str_starts_with($entryName, $prefixDir)) {
                    $relPath = substr($entryName, strlen($prefixDir));
                } else {
                    continue; // beside the plugin's folder: not part of the plugin
                }
                if ($relPath === '' || str_ends_with($relPath, '/')) {
                    continue;
                }
                $destFile = $stageDir . '/' . $relPath;
                $destParent = dirname($destFile);
                if (!is_dir($destParent)) {
                    @mkdir($destParent, 0750, true);
                }
                $stream = $zip->getStream($entryName);
                if ($stream === false) {
                    throw new \RuntimeException("Could not read plugin archive entry {$entryName}.");
                }
                // The sizes in a zip are only what the zip says they are.
                $left = self::MAX_UNPACKED_BYTES - $written;
                $data = stream_get_contents($stream, $left + 1);
                fclose($stream);
                $written += strlen((string) $data);
                if ($written > self::MAX_UNPACKED_BYTES) {
                    throw new \Exception(t('plugins.err_zip_unpacked'));
                }
                if ($data === false || file_put_contents($destFile, $data) !== strlen($data)) {
                    throw new \RuntimeException("Could not stage plugin file {$relPath}.");
                }

                if (str_ends_with(strtolower($destFile), '.php')) {
                    $lintOut = [];
                    $lintCode = 0;
                    exec('php -l ' . escapeshellarg($destFile) . ' 2>&1', $lintOut, $lintCode);
                    if ($lintCode !== 0) {
                        throw new \Exception("PHP syntax error in {$relPath}: " . implode(' ', $lintOut));
                    }
                }
            }
            $zip->close();

            if (array_key_exists('service', $manifest)) {
                self::validateServiceManifest($manifest, $stageDir);
            }

            $lock = fopen($targetBase . '/.install-' . $slug . '.lock', 'c');
            if ($lock === false || !flock($lock, LOCK_EX)) {
                throw new \RuntimeException('Could not lock the plugin for installation.');
            }

            if (is_dir($targetDir)) {
                $backup = $targetBase . '/.old-' . bin2hex(random_bytes(8));
                if (!@rename($targetDir, $backup)) {
                    throw new \RuntimeException('Could not move the previous plugin package aside.');
                }
                $oldDir = $backup;
            }
            if (!@rename($stageDir, $targetDir)) {
                throw new \RuntimeException('Could not move the new plugin package into place.');
            }
            $swapped = true;
            self::resetCache();

            // The privilege broker reads the installed path. Run additive DDL before
            // starting the portal transaction, since MariaDB DDL can commit implicitly.
            self::applyPluginSchema($slug, $targetDir);
            $db = getDB();
            if ($db->inTransaction()) {
                $db->exec('SAVEPOINT aipbx_plugin_install');
                $savepoint = 'aipbx_plugin_install';
            } else {
                $db->beginTransaction();
                $ownTransaction = true;
            }
            $hasWorker = !empty($manifest['hooks']['worker']) ? 1 : 0;
            $db->prepare(
                "INSERT INTO sys_plugins (slug, name, version, source, enabled, worker_enabled, config_version, installed_at, updated_at)
                 VALUES (?, ?, ?, 'custom', 1, ?, 1, NOW(), NOW())
                 ON DUPLICATE KEY UPDATE name = VALUES(name), version = VALUES(version), source = 'custom',
                 worker_enabled = IF(enabled = 1, VALUES(worker_enabled), 0), updated_at = NOW()"
            )->execute([$slug, $name, $version, $hasWorker]);
            $enabled = (int) DBHelper::fetchColumn('SELECT enabled FROM sys_plugins WHERE slug = ?', [$slug]) === 1;

            $settingsSchema = $manifest['settings_schema'] ?? [];
            foreach (is_array($settingsSchema) ? $settingsSchema : [] as $field) {
                $k = (string) ($field['key'] ?? '');
                if ($k === '' || !isset($field['default'])) {
                    continue;
                }
                $existing = DBHelper::fetchColumn(
                    'SELECT setting_value FROM sys_plugin_settings WHERE plugin_slug = ? AND setting_key = ?',
                    [$slug, $k]
                );
                if ($existing === false) {
                    self::setSetting($slug, $k, (string) $field['default'], !empty($field['secret']));
                }
            }

            if ($enabled && ($hasWorker || !empty($manifest['scopes']))) {
                $scopes = is_array($manifest['scopes'] ?? null) ? $manifest['scopes'] : [];
                $rawToken = ApiTokenService::issuePluginToken($slug, $name, $scopes);
                self::setSetting($slug, '_worker_api_token', $rawToken, true);
            }
            if ($ownTransaction) {
                $db->commit();
            } else {
                $db->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
        } catch (\Throwable $e) {
            try {
                if ($ownTransaction && $db !== null && $db->inTransaction()) {
                    $db->rollBack();
                } elseif ($savepoint !== null && $db !== null && $db->inTransaction()) {
                    $db->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                    $db->exec('RELEASE SAVEPOINT ' . $savepoint);
                }
            } finally {
                if ($swapped && !@rename($targetDir, $stageDir)) {
                    throw new \RuntimeException('Could not move the failed plugin package aside. The previous package was preserved.', 0, $e);
                }
                if ($oldDir !== '' && !@rename($oldDir, $targetDir)) {
                    throw new \RuntimeException('Could not restore the previous plugin package from ' . basename($oldDir) . '.', 0, $e);
                }
            }
            throw $e;
        } finally {
            self::removeDirectoryRecursive($stageDir);
            self::resetCache();
            if (is_resource($lock)) {
                fclose($lock);
            }
        }
        if ($oldDir !== '') {
            self::removeDirectoryRecursive($oldDir);
        }

        if (array_key_exists('service', $manifest)) {
            self::runServiceLifecycleCommand($slug, $enabled ? 'enable' : 'sync');
        }

        if ($enabled && !empty($manifest['hooks']['sync_domain'])) {
            try {
                require_once dirname(__DIR__) . '/asterisk_sync.php';
                $dom = (string)$manifest['hooks']['sync_domain'];
                $targetDom = defined('PENDING_SYNC_DOMAIN_MAP') && isset(PENDING_SYNC_DOMAIN_MAP[$dom]) ? $dom : 'general_dialplan';
                markPendingSync($targetDom, 'plugin', $slug, "Custom plugin {$how}: {$name}", 'update', $_SESSION['user_id'] ?? null);
            } catch (\Throwable $e) {
            }
        }

        self::resetCache();
        writeAuditLog('plugins', 'plugin', $slug, "Custom plugin {$how}: {$name} (v{$version})", 'create', $_SESSION['user_id'] ?? null);
        return sprintf(t('plugins.msg_uploaded', 'Custom plugin uploaded: %s'), $name);
    }

    // --- Community catalog (github.com/mahirgul/aipbx-plugins) ---
    // That repository's CI publishes every community plugin as a .zip, with catalog.json listing
    // them (slug, name, version, sha256, size), on its release "catalog". An administrator opts in
    // on /plugins; installing downloads the .zip, checks its SHA-256 and installs it as an upload.
    // catalog.json carries a detached Ed25519 signature (catalog.json.sig) made by that CI: a list
    // without a valid one is not used, so the SHA-256 values come from the key's holder and not
    // merely from whoever could replace a file on the release.

    public const CATALOG_BASE = 'https://github.com/mahirgul/aipbx-plugins/releases/download/catalog/';

    /** Ed25519 public key of the catalog (base64); tests replace it. */
    public static string $catalogKey = 'zHUKaO/y9dxwJhPqfYOXA+S0Apw4Fu4oUPN5Jpyd6Bc=';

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
        $cache = self::customDir() . '/.catalog.json';
        $cached = is_file($cache) ? (string) @file_get_contents($cache) : '';
        if ($refresh || $cached === '' || time() - (int) @filemtime($cache) > 3600) {
            // The Plugins page waits for this, so a slow or unreachable GitHub may cost it a few seconds.
            $json = self::downloadCatalog($cache);
            // Only when missing: the page test counts a warning even behind @.
            is_dir(dirname($cache)) || @mkdir(dirname($cache), 0750, true);
            if ($json !== null && is_array(json_decode($json, true))) {
                if ($json !== $cached) {
                    $tmp = $cache . '.' . bin2hex(random_bytes(4));
                    if (@file_put_contents($tmp, $json) !== false) {
                        if (!@rename($tmp, $cache)) {
                            @unlink($tmp);
                        } // whole or not at all: a half-written list is never read
                    }
                } else {
                    @touch($cache); // same list: keep it fresh for readers that do not force a refresh
                }
            } elseif ($cached !== '') {
                @touch($cache); // keep the last good list, ask again later
            } else {
                @file_put_contents($cache, '{"plugins":[]}'); // nothing yet: ask again on the next visit
            }
        }
        $out = [];
        $rawCache = is_file($cache) ? (string) @file_get_contents($cache) : '';
        foreach ((array) (json_decode($rawCache, true)['plugins'] ?? []) as $p) {
            if (is_array($p) && preg_match('/^[a-z0-9][a-z0-9-]{1,48}$/', (string) ($p['slug'] ?? '')) && preg_match('/^[a-f0-9]{64}$/', (string) ($p['sha256'] ?? ''))
                && preg_match('/^\d+\.\d+(\.\d+)?$/', (string) ($p['version'] ?? ''))) {
                $out[(string) $p['slug']] = $p;
            }
        }
        return $out;
    }

    private static function downloadCatalog(string $cache): ?string
    {
        $size = 1024 * 1024;
        $signed = self::download(self::CATALOG_BASE . 'catalog.signed.json', 2 * $size, 4);
        if ($signed !== null) {
            $envelope = json_decode($signed, true);
            $payload = $envelope['payload'] ?? null;
            $signature = $envelope['signature'] ?? null;
            $json = is_string($payload) ? base64_decode($payload, true) : false;
            return is_string($json) && strlen($json) <= $size && is_string($signature)
                && self::catalogIsGenuine($json, $signature, $cache) ? $json : null;
        }

        // Compatibility with a catalog published before the signed envelope.
        $json = self::download(self::CATALOG_BASE . 'catalog.json', $size, 8);
        $signature = $json === null ? null : self::download(self::CATALOG_BASE . 'catalog.json.sig', 1024, 8);
        return $json !== null && $signature !== null && self::catalogIsGenuine($json, $signature, $cache) ? $json : null;
    }

    /**
     * Is this catalog.json signed by the catalog's key, and not older than the one in use?
     * An unsigned or altered list is refused (and recorded); the last good list stays in use.
     */
    private static function catalogIsGenuine(string $json, string $signature, string $cache): bool
    {
        $sig = base64_decode(trim($signature), true);
        $key = base64_decode(self::$catalogKey, true);
        $signed = is_string($sig) && strlen($sig) === SODIUM_CRYPTO_SIGN_BYTES
            && is_string($key) && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            && sodium_crypto_sign_verify_detached($sig, $json, $key);
        // A list signed earlier than the one in use could bring back an old plugin version.
        $age = static fn(string $raw): int => (int) (json_decode($raw, true)['generated'] ?? 0);
        $fresh = $signed && $age($json) >= (is_file($cache) ? $age((string) @file_get_contents($cache)) : 0);
        if (!$fresh) {
            writeAuditLog('plugins', 'plugin', 'catalog', 'Community plugin catalog refused: ' . ($signed ? 'older than the list in use' : 'no valid signature'), 'error', null);
        }
        return $fresh;
    }

    /** Turns the community catalog on or off for /plugins. */
    public static function setCommunityCatalog(bool $on, string $csrfToken): array
    {
        return PBXHelper::handleAction($csrfToken, static function () use ($on): string {
            setSystemSetting('plugins_community_catalog', $on ? '1' : '0');
            @unlink(self::customDir() . '/.catalog.json');
            writeAuditLog('plugins', 'plugin', 'catalog', 'Community plugin catalog ' . ($on ? 'on' : 'off'), 'update', $_SESSION['user_id'] ?? null);
            return $on ? t('plugins.catalog_on') : t('plugins.catalog_off');
        });
    }

    /** Installs or updates a community plugin from the catalog. */
    public static function installFromCatalog(string $slug, string $csrfToken): array
    {
        return PBXHelper::handleAction($csrfToken, static function () use ($slug): string {
            $entry = self::communityCatalog()[$slug] ?? null;
            if ($entry === null) {
                throw new \Exception(t('plugins.err_catalog_missing'));
            }
            return self::installCatalogEntry($slug, $entry);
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
        $data = self::download(self::CATALOG_BASE . rawurlencode($asset), self::MAX_ZIP_BYTES);
        if ($data === null || !hash_equals((string) $entry['sha256'], hash('sha256', $data))) {
            throw new \Exception(t('plugins.err_catalog_download'));
        }
        is_dir(self::customDir()) || @mkdir(self::customDir(), 0750, true);
        $zipPath = self::customDir() . '/.download-' . bin2hex(random_bytes(8)) . '.zip';
        file_put_contents($zipPath, $data);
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
                if ($entry === null) {
                    continue;
                }
                $currentVersion = (string) ($p['version'] ?? '0.0.0');
                $targetVersion = (string) ($entry['version'] ?? '0.0.0');
                if (!version_compare($targetVersion, $currentVersion, '>')) {
                    continue;
                }
                $needs = (string) ($entry['requires_aipbx'] ?? '');
                if ($needs !== '' && AIPBX_VERSION !== 'dev' && version_compare(AIPBX_VERSION, $needs, '<')) {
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
        $catalog = self::communityCatalog($refresh);
        foreach ($plugins as &$p) {
            $c = $catalog[$p['slug']] ?? null;
            if ($c !== null && $p['source'] === 'custom' && version_compare((string) $c['version'], (string) $p['version'], '>')) {
                $p['catalog_update'] = (string) $c['version'];
                $needs = (string) ($c['requires_aipbx'] ?? '');
                if ($needs !== '' && AIPBX_VERSION !== 'dev' && version_compare(AIPBX_VERSION, $needs, '<')) {
                    $p['catalog_update_requires_aipbx'] = $needs;
                }
            }
            unset($catalog[$p['slug']]);
        }
        unset($p);
        $lang = function_exists('getUserLanguage') ? getUserLanguage() : 'en';
        foreach ($catalog as $slug => $c) {
            $plugins[] = [
                'slug' => $slug, 'name' => (string) ($c['name_i18n'][$lang] ?? $c['name'] ?? $slug),
                'description' => (string) ($c['description_i18n'][$lang] ?? $c['description'] ?? ''),
                'version' => (string) ($c['version'] ?? ''), 'author' => trim((string) ($c['author'] ?? '')),
                'author_url' => preg_match('#^https://#', (string) ($c['author_url'] ?? '')) ? (string) $c['author_url'] : '',
                'type' => 'community', 'category' => 'integration', 'icon' => (string) ($c['icon'] ?? 'fas fa-puzzle-piece'),
                'icon_style' => '', 'source' => 'custom', 'installed' => false, 'enabled' => false, 'settings_url' => null,
                'hooks' => [], 'scopes' => [], 'from_catalog' => true,
            ];
        }
        return $plugins;
    }

    /** Tests only: answers in place of the network, fn(string $url): ?string. */
    public static ?\Closure $fetch = null;

    /** An HTTPS download of at most $max bytes (GitHub's release links redirect once or twice). */
    private static function download(string $url, int $max, int $timeout = 30): ?string
    {
        if (self::$fetch !== null) {
            return (self::$fetch)($url);
        }
        $ch = curl_init($url);
        // The limit holds while the body arrives too: CURLOPT_MAXFILESIZE alone trusts Content-Length.
        $body = '';
        $tooBig = false;
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($ch, string $chunk) use (&$body, &$tooBig, $max): int {
            if (strlen($body) + strlen($chunk) > $max) {
                $tooBig = true;
                return 0; // stops the transfer
            }
            $body .= $chunk;
            return strlen($chunk);
        });
        curl_setopt_array($ch, [CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_MAXFILESIZE => $max, CURLOPT_USERAGENT => 'AiPBX/' . (defined('AIPBX_VERSION') ? AIPBX_VERSION : 'dev')]);
        $ok = curl_exec($ch) === true;
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return $ok && !$tooBig && $code === 200 ? $body : null;
    }

    /**
     * Save settings for a plugin from its settings form or REST API.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function savePluginSettings(string $slug, array $input, string $csrfToken): array
    {
        return PBXHelper::handleAction($csrfToken, function () use ($slug, $input) {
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
                    $val = (string)PBXHelper::boolFlag($input, $key, 0);
                    $changes[$key] = [$val, false];
                    continue;
                }

                if (!array_key_exists($key, $input)) {
                    continue;
                }
                $rawVal = trim((string)$input[$key]);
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

            if (!empty($p['hooks']['sync_domain'])) {
                try {
                    markPendingSync('general_dialplan', 'plugin', $slug, "Plugin settings updated: {$p['name']}", 'update', $_SESSION['user_id'] ?? null);
                } catch (\Throwable $e) {
                }
            }

            writeAuditLog('plugins', 'plugin_settings', $slug, "Plugin settings saved: {$p['name']}", 'update', $_SESSION['user_id'] ?? null);
            return sprintf(t('plugins.msg_settings_saved', 'Settings for "%s" saved.'), $p['name']);
        });
    }

    public static function getSetting(string $slug, string $key, string $default = ''): string
    {
        try {
            $row = DBHelper::fetchOne(
                'SELECT setting_value, is_secret FROM sys_plugin_settings WHERE plugin_slug = ? AND setting_key = ?',
                [$slug, $key]
            );
            if (!$row || $row['setting_value'] === null || $row['setting_value'] === '') {
                return $default;
            }
            if (!empty($row['is_secret'])) {
                $dec = SecretBox::decrypt((string)$row['setting_value']);
                return $dec !== '' ? $dec : $default;
            }
            return (string)$row['setting_value'];
        } catch (\Throwable $e) {
            return $default;
        }
    }

    public static function setSetting(string $slug, string $key, string $value, bool $isSecret = false): void
    {
        $stored = ($isSecret && $value !== '') ? SecretBox::encrypt($value) : $value;
        $stmt = getDB()->prepare(
            "INSERT INTO sys_plugin_settings (plugin_slug, setting_key, setting_value, is_secret, updated_at)
             VALUES (?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), is_secret = VALUES(is_secret), updated_at = NOW()"
        );
        $stmt->execute([$slug, $key, $stored, $isSecret ? 1 : 0]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function getAllSettings(string $slug, bool $maskSecrets = false): array
    {
        $p = self::getPlugin($slug);
        $out = [];
        if ($p && !empty($p['settings_schema'])) {
            foreach ($p['settings_schema'] as $f) {
                $k = (string)($f['key'] ?? '');
                if ($k !== '') {
                    $out[$k] = $f['default'] ?? '';
                }
            }
        }
        try {
            $rows = DBHelper::fetchAll(
                'SELECT setting_key, setting_value, is_secret FROM sys_plugin_settings WHERE plugin_slug = ?',
                [$slug]
            );
            foreach ($rows as $r) {
                $k = (string)$r['setting_key'];
                if (str_starts_with($k, '_')) {
                    continue;
                }
                if (!empty($r['is_secret'])) {
                    $dec = SecretBox::decrypt((string)$r['setting_value']);
                    $out[$k] = $maskSecrets ? ($dec !== '' ? SecretBox::mask($dec) : '') : $dec;
                } else {
                    $out[$k] = (string)$r['setting_value'];
                }
            }
        } catch (\Throwable $e) {
        }
        return $out;
    }

    // ------------------------------------------------------------------ KV Store

    /**
     * @return array<string, mixed>|null
     */
    public static function kvGet(string $slug, string $collection, string $itemKey): ?array
    {
        $row = DBHelper::fetchOne(
            'SELECT payload_json, updated_at FROM sys_plugin_kv WHERE plugin_slug = ? AND collection = ? AND item_key = ?',
            [$slug, $collection, $itemKey]
        );
        if (!$row) {
            return null;
        }
        return [
            'key'        => $itemKey,
            'value'      => json_decode((string)$row['payload_json'], true),
            'updated_at' => $row['updated_at'],
        ];
    }

    /**
     * @param mixed $value
     */
    public static function kvSet(string $slug, string $collection, string $itemKey, mixed $value): void
    {
        $col = mb_substr($collection, 0, 64);
        $key = mb_substr($itemKey, 0, 128);
        $json = (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $db = getDB();
        $stmt = $db->prepare(
            "INSERT INTO sys_plugin_kv (plugin_slug, collection, item_key, payload_json, updated_at)
             VALUES (?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE payload_json = VALUES(payload_json), updated_at = NOW()"
        );
        $stmt->execute([$slug, $col, $key, $json]);

        // Cap collection size at 500 items per (plugin_slug, collection)
        $cutoffStmt = $db->prepare(
            "SELECT updated_at FROM sys_plugin_kv
             WHERE plugin_slug = ? AND collection = ?
             ORDER BY updated_at DESC
             LIMIT 1 OFFSET 500"
        );
        $cutoffStmt->execute([$slug, $col]);
        $cutoff = $cutoffStmt->fetchColumn();
        if ($cutoff !== false && $cutoff !== null) {
            $pruneStmt = $db->prepare(
                "DELETE FROM sys_plugin_kv
                 WHERE plugin_slug = ? AND collection = ? AND updated_at <= ?
                 ORDER BY updated_at ASC
                 LIMIT 100"
            );
            $pruneStmt->execute([$slug, $col, (string)$cutoff]);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function kvList(string $slug, string $collection, int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $rows = DBHelper::fetchAll(
            "SELECT item_key, payload_json, updated_at FROM sys_plugin_kv WHERE plugin_slug = ? AND collection = ? ORDER BY updated_at DESC LIMIT {$limit}",
            [$slug, $collection]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'key'        => $r['item_key'],
                'value'      => json_decode((string)$r['payload_json'], true),
                'updated_at' => $r['updated_at'],
            ];
        }
        return $out;
    }

    public static function kvDelete(string $slug, string $collection, string $itemKey): bool
    {
        $stmt = getDB()->prepare('DELETE FROM sys_plugin_kv WHERE plugin_slug = ? AND collection = ? AND item_key = ?');
        $stmt->execute([$slug, $collection, $itemKey]);
        return $stmt->rowCount() > 0;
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
        require_once dirname(__DIR__) . '/asterisk_sync.php';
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
                ApiTokenService::revokePluginWorkerTokens($slug);
                self::cleanupPluginAsteriskConf($slug);
                $m = self::discoverManifests()[$slug] ?? null;
                if ($m && array_key_exists('service', $m)) {
                    try {
                        self::runServiceLifecycleCommand($slug, 'disable');
                    } catch (\Throwable $ignore) {
                    }
                }
                self::resetCache();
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
            $subPath = $m['hooks']['oauth_resource_metadata'] ?? '';
            if (!is_string($subPath) || $subPath === '') {
                http_response_code(404);
                return;
            }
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

    /** Sidebar items of the plugins' user pages this user may open, filtered by menu group ('apps' or 'call_center'). */
    public static function userSidebarItems(array $user, string $group = 'apps'): array
    {
        $lang = function_exists('getUserLanguage') ? getUserLanguage() : 'en';
        $items = [];
        foreach (self::allPlugins() as $p) {
            $hook = $p['hooks']['user_page'] ?? null;
            if (!$p['enabled'] || !is_array($hook) || self::userPageDir($p['slug'], $user) === null) {
                continue;
            }
            $itemGroup = (string) ($hook['group'] ?? (($p['hooks']['admin_page']['group'] ?? '') === 'call_center' ? 'call_center' : 'apps'));
            if ($itemGroup !== $group) {
                continue;
            }
            $items[] = [
                'href'  => '/apps/' . $p['slug'],
                'icon'  => (string) ($hook['icon'] ?? $p['icon']),
                'label' => ['plugin.user.' . $p['slug'], (string) ($hook['label_i18n'][$lang] ?? $hook['label'] ?? $p['name'])],
                'show'  => true,
                'pages' => ['app_' . $p['slug'] . '.php'],
                'uri'   => '/apps/' . $p['slug'],
            ];
        }
        return $items;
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
            $pluginGroup = is_array($adminHook) && !empty($adminHook['group'])
                ? (string)$adminHook['group']
                : ($p['category'] === 'ai' ? 'ai' : 'integrations');
            if ($pluginGroup !== $targetGroup) {
                continue;
            }
            if ($p['settings_url'] === $genericRoute) {
                $items[] = [
                    'href'       => $genericRoute,
                    'icon'       => $p['icon'],
                    'icon_style' => $p['icon_style'] !== '' ? $p['icon_style'] : null,
                    'label'      => ['plugin.' . $p['slug'], $p['name']],
                    'show'       => true,
                    'pages'      => ['plugin_' . $p['slug'] . '.php'],
                    'uri'        => '/plugins/' . $p['slug'],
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
    private static function getSchemaDB(): \PDO
    {
        $migUser = function_exists('portalEnv') ? (string)portalEnv('MIGRATOR_DB_USER', '') : '';
        $migPass = function_exists('portalEnv') ? (string)portalEnv('MIGRATOR_DB_PASS', '') : '';
        if ($migUser === '' || $migPass === '') {
            $migFile = getenv('AIPBX_MIGRATOR_ENV_FILE') ?: '/etc/ai-pbx-migrator.env';
            if (is_readable($migFile)) {
                $lines = @file($migFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
                foreach ($lines as $line) {
                    $line = trim($line);
                    if ($line === '' || $line[0] === '#') {
                        continue;
                    }
                    if (str_contains($line, '=')) {
                        [$k, $v] = explode('=', $line, 2);
                        $k = trim($k);
                        $v = trim($v, " \t\"'");
                        if ($k === 'MIGRATOR_DB_USER') {
                            $migUser = $v;
                        } elseif ($k === 'MIGRATOR_DB_PASS') {
                            $migPass = $v;
                        }
                    }
                }
            }
        }
        if ($migUser !== '' && $migPass !== '') {
            try {
                // Same server and port as the portal: a plugin schema applied
                // through the migrator user must reach the deployment's MariaDB,
                // which is not necessarily on 3306 (DB_PORT).
                $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';
                return new \PDO($dsn, $migUser, $migPass, [
                    \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                    \PDO::ATTR_EMULATE_PREPARES   => false,
                ]);
            } catch (\Throwable $e) {
                // Fall back to getDB() if migrator connection fails
            }
        }
        return getDB();
    }

    /**
     * Validate and apply `schema.sql` (or `migrations/install.sql`) for a plugin.
     * Security rule: Plugins may ONLY create tables prefixed with `plg_` (`^plg_[a-z0-9_]{2,58}$`).
     *
     * @return list<string> Names of `plg_*` tables created/verified
     */
    public static function applyPluginSchema(string $slug, string $pluginDir): array
    {
        $schemaFile = '';
        foreach ([$pluginDir . '/schema.sql', $pluginDir . '/migrations/install.sql'] as $candidate) {
            if (is_file($candidate)) {
                $schemaFile = $candidate;
                break;
            }
        }
        if ($schemaFile === '') {
            return [];
        }

        $rawSql = (string)@file_get_contents($schemaFile);
        if (trim($rawSql) === '') {
            return [];
        }

        $statements = self::parseAndValidatePluginSchemaSql($rawSql);
        $tables = array_column($statements, 'table');
        require_once __DIR__ . '/PluginSchemaMigrations.php';
        $versions = PluginSchemaMigrations::load($pluginDir, $tables);
        if ($versions !== []) {
            $manifest = json_decode((string) file_get_contents($pluginDir . '/plugin.json'), true);
            $declared = $manifest['tables'] ?? [];
            if (array_diff($tables, $declared) !== []) {
                throw new RuntimeException('Migrated plugin tables must be declared in the manifest.');
            }
            foreach (self::discoverManifests() as $otherSlug => $other) {
                if ($otherSlug === $slug) {
                    continue;
                }
                $otherTables = (array) ($other['tables'] ?? []);
                foreach (['/schema.sql', '/migrations/install.sql'] as $candidate) {
                    $file = $other['dir'] . $candidate;
                    if (is_file($file)) {
                        try {
                            $otherTables = array_merge($otherTables, array_column(self::parseAndValidatePluginSchemaSql((string) file_get_contents($file)), 'table'));
                        } catch (Throwable $e) {
                            // Invalid schemas could not have created tables through this path.
                        }
                        break;
                    }
                }
                if (array_intersect($tables, $otherTables) !== []) {
                    throw new RuntimeException('Plugin migrations cannot modify a table declared by another plugin.');
                }
            }
        }

        $tablesExist = self::tablesExist($tables);
        if ($tablesExist && PluginSchemaMigrations::pending(getDB(), $slug, $versions) === []) {
            return $tables;
        }
        if (self::delegatePrivilegedSchema('apply', $slug)) {
            return $tables;
        }

        $db = self::getSchemaDB();
        if ($db->inTransaction()) {
            throw new \RuntimeException('Plugin schema changes require a connection outside the current transaction.');
        }
        if (!$tablesExist) {
            foreach ($statements as $item) {
                $db->exec($item['sql']);
            }
        }
        PluginSchemaMigrations::apply($db, $slug, $versions);
        return $tables;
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
    }

    /**
     * Parse raw SQL from a plugin's `schema.sql` and enforce the `plg_` table sandbox.
     * Only `CREATE TABLE [IF NOT EXISTS] plg_<name> (...)` statements are permitted.
     *
     * @return list<array{table: string, sql: string}>
     */
    public static function parseAndValidatePluginSchemaSql(string $rawSql): array
    {
        // Strip SQL comments (-- ... and /* ... */)
        $clean = (string)preg_replace('~/\*.*?\*/~s', '', $rawSql);
        $lines = preg_split('/\R/', $clean) ?: [];
        $filteredLines = [];
        foreach ($lines as $line) {
            $trimmed = ltrim($line);
            if (str_starts_with($trimmed, '--') || str_starts_with($trimmed, '#')) {
                continue;
            }
            $filteredLines[] = $line;
        }
        $clean = implode("\n", $filteredLines);

        $parts = array_filter(array_map('trim', explode(';', $clean)), fn($s) => $s !== '');
        $validated = [];

        foreach ($parts as $stmt) {
            if (!preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(plg_[a-z0-9_]{2,58})`?\s*\(.+\)\s*(?:ENGINE\s*=\s*[A-Za-z0-9_]+)?(?:\s+DEFAULT\s+CHARSET\s*=\s*[A-Za-z0-9_]+)?(?:\s+COLLATE\s*=\s*[A-Za-z0-9_]+)?$/is', $stmt, $m)) {
                throw new \Exception('Plugin schema security violation: only CREATE TABLE [IF NOT EXISTS] plg_<name> (...) statements are allowed in schema.sql.');
            }
            $tableName = strtolower($m[1]);
            // Block any subquery/reference to core tables or destructive DDL keywords inside the statement
            if (preg_match('/\b(DROP|TRUNCATE|ALTER|GRANT|REVOKE|INTO\s+OUTFILE|LOAD_FILE|sys_users|sys_settings|sys_api_tokens|sys_plugins)\b/i', $stmt)) {
                throw new \Exception("Plugin schema security violation in table {$tableName}: forbidden SQL keyword or core table reference.");
            }
            $validated[] = [
                'table' => $tableName,
                'sql'   => $stmt,
            ];
        }

        return $validated;
    }

    /**
     * Drop `plg_*` tables owned by a plugin when it is uninstalled.
     *
     * @param array<string, mixed> $manifest
     */
    public static function dropPluginTables(string $slug, array $manifest): void
    {
        $tables = [];
        if (!empty($manifest['tables']) && is_array($manifest['tables'])) {
            foreach ($manifest['tables'] as $t) {
                $tName = strtolower(trim((string)$t));
                if (preg_match('/^plg_[a-z0-9_]{2,58}$/', $tName)) {
                    $tables[$tName] = true;
                }
            }
        }
        $pluginDir = (string)($manifest['dir'] ?? '');
        if ($pluginDir !== '') {
            foreach ([$pluginDir . '/schema.sql', $pluginDir . '/migrations/install.sql'] as $candidate) {
                if (is_file($candidate)) {
                    try {
                        foreach (self::parseAndValidatePluginSchemaSql((string)@file_get_contents($candidate)) as $st) {
                            $tables[$st['table']] = true;
                        }
                    } catch (\Throwable $e) {
                    }
                }
            }
        }

        if (empty($tables)) {
            return;
        }

        if (self::delegatePrivilegedSchema('drop', $slug)) {
            return;
        }

        $db = self::getSchemaDB();
        foreach (array_keys($tables) as $tableName) {
            if (preg_match('/^plg_[a-z0-9_]{2,58}$/', $tableName)) {
                try {
                    $db->exec("DROP TABLE IF EXISTS `{$tableName}`");
                } catch (\Throwable $e) {
                }
            }
        }
        $db->prepare('DELETE FROM sys_plugin_schema_versions WHERE plugin_slug = ?')->execute([$slug]);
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
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                self::removeDirectoryRecursive($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    /** @param list<string> $tables */
    private static function tablesExist(array $tables): bool
    {
        if ($tables === []) {
            return true;
        }
        try {
            $st = getDB()->prepare('SELECT COUNT(DISTINCT TABLE_NAME) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('
                . implode(',', array_fill(0, count($tables), '?')) . ')');
            $st->execute($tables);
            return (int) $st->fetchColumn() === count(array_unique($tables));
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Delegate plugin schema DDL operations to the root privilege broker when running
     * in an unprivileged context without direct migrator credentials.
     *
     * @return bool True if delegated and successfully executed, false if local execution should proceed.
     * @throws \Exception If delegation was required but failed.
     */
    private static function delegatePrivilegedSchema(string $action, string $slug): bool
    {
        $migFile = getenv('AIPBX_MIGRATOR_ENV_FILE') ?: '/etc/ai-pbx-migrator.env';
        $isRoot = function_exists('posix_geteuid') ? (posix_geteuid() === 0) : false;
        $isTest = (getenv('DB_NAME') === 'asterisk_test');
        if (!is_readable($migFile) && !$isRoot && !$isTest) {
            if (!preg_match('/^[a-z0-9_-]{2,64}$/', $slug)) {
                throw new \InvalidArgumentException('Invalid plugin slug');
            }
            require_once __DIR__ . '/../priv_helper.php';
            $res = \PrivHelper::run(['plugin-schema', $action, $slug]);
            if (!$res['success']) {
                throw new \Exception("Failed to {$action} plugin schema via privilege broker: " . $res['output']);
            }
            return true;
        }
        return false;
    }

    // ------------------------------------------------------------------ Isolated Service Plugins

    /**
     * @return array{runtime: string, entry: string, network: string, memory_max: string, cpu_quota: string, public_http: bool, hooks: list<string>}|null
     */
    public static function normalizeServiceConfig(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $hooksOut = [];
        foreach (is_array($raw['hooks'] ?? null) ? $raw['hooks'] : [] as $h) {
            if (is_string($h) && $h !== '') {
                $hooksOut[] = $h;
            }
        }
        return [
            'runtime'     => (string)($raw['runtime'] ?? ''),
            'entry'       => (string)($raw['entry'] ?? ''),
            'network'     => (string)($raw['network'] ?? 'none'),
            'memory_max'  => (string)($raw['memory_max'] ?? '256M'),
            'cpu_quota'   => (string)($raw['cpu_quota'] ?? '50%'),
            'public_http' => !empty($raw['public_http']),
            'hooks'       => $hooksOut,
        ];
    }

    public static function eventToHookName(string $eventName): string
    {
        $parts = preg_split('/[._-]+/', $eventName) ?: [];
        $out = '';
        foreach ($parts as $part) {
            if ($part !== '') {
                $out .= ucfirst(strtolower($part));
            }
        }
        return $out !== '' ? ('on' . $out) : $eventName;
    }

    /**
     * Validate structural manifest rules for `"service"` (without requiring extracted files yet).
     *
     * @param array<string, mixed> $manifest
     */
    public static function validateServiceStructure(array $manifest): void
    {
        $service = $manifest['service'] ?? null;
        if (!is_array($service)) {
            throw new \InvalidArgumentException('plugin.json "service" must be a JSON object.');
        }

        $allowed = ['runtime', 'entry', 'network', 'memory_max', 'cpu_quota', 'public_http', 'hooks'];
        $forbiddenExact = [
            'listen', 'port', 'ports', 'tls', 'ssl', 'https', 'bind',
            'bind_address', 'listen_addr', 'listen_port', 'host', 'address', 'addr', 'cert', 'key',
        ];
        foreach ($service as $k => $_val) {
            $kl = strtolower((string)$k);
            if (in_array($kl, $forbiddenExact, true)
                || str_contains($kl, 'listen')
                || str_contains($kl, 'port')
                || str_contains($kl, 'tls')
                || str_contains($kl, 'ssl')
            ) {
                throw new \InvalidArgumentException("service.{$k} is forbidden: isolated plugins listen only on their dedicated Unix socket.");
            }
            if (!in_array((string)$k, $allowed, true)) {
                throw new \InvalidArgumentException("Unknown service key: {$k}");
            }
        }

        $runtime = $service['runtime'] ?? '';
        if (!in_array($runtime, ['php', 'python', 'binary'], true)) {
            throw new \InvalidArgumentException('service.runtime must be one of: php, python, binary.');
        }

        $entry = $service['entry'] ?? '';
        if (!is_string($entry)
            || $entry === ''
            || str_starts_with($entry, '/')
            || str_starts_with($entry, '\\')
            || str_ends_with($entry, '/')
            || str_contains($entry, "\0")
            || str_contains($entry, '\\')
            || in_array('..', explode('/', $entry), true)
            || preg_match('/^[A-Za-z0-9._\/-]{1,200}$/', $entry) !== 1
        ) {
            throw new \InvalidArgumentException('service.entry must be a safe relative path inside the plugin directory.');
        }

        $network = $service['network'] ?? 'none';
        if (!in_array($network, ['none', 'loopback', 'outbound', 'outbound_public'], true)) {
            throw new \InvalidArgumentException('service.network must be none, loopback, outbound, or outbound_public.');
        }

        if (array_key_exists('memory_max', $service)) {
            $mem = $service['memory_max'];
            if (!is_string($mem) || preg_match('/^[0-9]{1,5}[KMG]$/', $mem) !== 1 || (int)substr($mem, 0, -1) <= 0) {
                throw new \InvalidArgumentException('service.memory_max must match ^[0-9]{1,5}[KMG]$ (e.g. 256M).');
            }
        }

        if (array_key_exists('cpu_quota', $service)) {
            $cpu = $service['cpu_quota'];
            if (!is_string($cpu) || preg_match('/^[0-9]{1,3}%$/', $cpu) !== 1 || (int)substr($cpu, 0, -1) <= 0) {
                throw new \InvalidArgumentException('service.cpu_quota must match ^[0-9]{1,3}%$ (e.g. 50%).');
            }
        }

        if (array_key_exists('public_http', $service) && !is_bool($service['public_http'])) {
            throw new \InvalidArgumentException('service.public_http must be a boolean.');
        }

        if (array_key_exists('hooks', $service)) {
            if (!is_array($service['hooks'])) {
                throw new \InvalidArgumentException('service.hooks must be a list of hook names.');
            }
            foreach ($service['hooks'] as $h) {
                if (!is_string($h) || preg_match('/^[A-Za-z0-9_.:*-]{1,64}$/', $h) !== 1) {
                    throw new \InvalidArgumentException('service.hooks entries must be valid hook names.');
                }
            }
        }
    }

    /**
     * Validate `"service"` manifest and verify `entry` exists strictly inside `$pluginDir`.
     *
     * @param array<string, mixed> $manifest
     */
    public static function validateServiceManifest(array $manifest, string $pluginDir): void
    {
        self::validateServiceStructure($manifest);
        if ($pluginDir === '' || !is_dir($pluginDir)) {
            throw new \InvalidArgumentException('Plugin directory is missing.');
        }
        $baseReal = realpath($pluginDir);
        if ($baseReal === false) {
            throw new \InvalidArgumentException('Plugin directory could not be resolved.');
        }
        $entry = (string)$manifest['service']['entry'];
        $entryPath = $baseReal . DIRECTORY_SEPARATOR . $entry;
        if (is_link($entryPath)) {
            throw new \InvalidArgumentException('service.entry must not be a symlink.');
        }
        $entryReal = realpath($entryPath);
        if ($entryReal === false || $entryReal === $baseReal || !str_starts_with($entryReal, $baseReal . DIRECTORY_SEPARATOR) || !is_file($entryReal)) {
            throw new \InvalidArgumentException("service.entry file not found inside plugin directory: {$entry}");
        }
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
        $res = self::socketClient()->callHook($slug, $hookName, $payload, $timeoutMs);
        if (!$res['ok']) {
            $detail = $res['error'] !== '' ? $res['error'] : ('HTTP ' . $res['status']);
            throw new \RuntimeException("Isolated plugin service '{$slug}' hook '{$hookName}' failed: {$detail}");
        }
        return $res['json'] ?? [];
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
        $svc = $p['service'];
        $unitState = [
            'slug'               => $slug,
            'unit'               => "aipbx-plugin-{$slug}.service",
            'unit_installed'     => false,
            'enabled'            => false,
            'active_state'       => 'inactive',
            'sub_state'          => 'dead',
            'main_pid'           => 0,
            'memory_current'     => null,
            'socket_path'        => PluginSocketClient::DEFAULT_SOCKET_DIR . "/{$slug}/plugin.sock",
            'socket_exists'      => false,
            'apache_conf_exists' => false,
        ];

        $res = self::runPluginUnitPriv(['status', $slug]);
        if ($res['success'] && $res['output'] !== '') {
            $decoded = json_decode($res['output'], true);
            if (is_array($decoded)) {
                $unitState = array_merge($unitState, $decoded);
            }
        } else {
            $unitState['socket_exists'] = self::socketClient()->socketExists($slug);
        }

        $healthOk = false;
        if (!empty($unitState['socket_exists'])) {
            $health = self::socketClient()->health($slug, 1000);
            $healthOk = $health['ok'];
        }

        return [
            'isolated'           => true,
            'plugin_enabled'     => !empty($p['enabled']),
            'runtime'            => $svc['runtime'],
            'entry'              => $svc['entry'],
            'network'            => $svc['network'],
            'memory_max'         => $svc['memory_max'],
            'cpu_quota'          => $svc['cpu_quota'],
            'public_http'        => !empty($svc['public_http']),
            'hooks'              => $svc['hooks'],
            'unit'               => (string)$unitState['unit'],
            'unit_installed'     => !empty($unitState['unit_installed']),
            'unit_enabled'       => !empty($unitState['enabled']),
            'active_state'       => (string)$unitState['active_state'],
            'sub_state'          => (string)$unitState['sub_state'],
            'main_pid'           => (int)$unitState['main_pid'],
            'memory_current'     => $unitState['memory_current'],
            'socket_path'        => (string)$unitState['socket_path'],
            'socket_exists'      => !empty($unitState['socket_exists']),
            'health_ok'          => $healthOk,
            'apache_conf_exists' => !empty($unitState['apache_conf_exists']),
            'status_error'       => $res['success'] ? '' : $res['output'],
        ];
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
        $bounded = max(10, min(500, $lines));
        $res = self::runPluginUnitPriv(['logs', $slug, (string)$bounded]);
        return [
            'success' => $res['success'],
            'logs'    => $res['success'] ? $res['output'] : '',
            'error'   => $res['success'] ? '' : $res['output'],
        ];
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
            self::runServiceLifecycleCommand($slug, 'restart');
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
        try {
            $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
            $qs = (string)($_SERVER['QUERY_STRING'] ?? '');
            $targetPath = '/' . ltrim($subPath, '/');
            if ($qs !== '') {
                $targetPath .= '?' . $qs;
            }
            $rawBody = @file_get_contents('php://input');
            $forwardHeaders = [];
            if (!empty($_SERVER['CONTENT_TYPE'])) {
                $forwardHeaders['Content-Type'] = (string)$_SERVER['CONTENT_TYPE'];
            }
            if (!empty($_SERVER['HTTP_ACCEPT'])) {
                $forwardHeaders['Accept'] = (string)$_SERVER['HTTP_ACCEPT'];
            }
            $res = self::socketClient()->request(
                $slug,
                $method,
                $targetPath,
                null,
                5000,
                is_string($rawBody) && $rawBody !== '' ? $rawBody : null,
                $forwardHeaders
            );
            if ($res['status'] === 0) {
                throw new \RuntimeException($res['error'] !== '' ? $res['error'] : 'Plugin service unavailable');
            }
            http_response_code($res['status']);
            if (!empty($res['headers']['content-type'])) {
                header('Content-Type: ' . $res['headers']['content-type']);
            }
            echo $res['body'];
            if ($res['status'] < 500) {
                self::recordPluginSuccess($slug);
            }
        } catch (\Throwable $e) {
            self::recordPluginError($slug, 'public_endpoint', $e);
            http_response_code(502);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'Isolated plugin service error']);
        }
    }

    private static function runServiceLifecycleCommand(string $slug, string $op): void
    {
        $res = self::runPluginUnitPriv([$op, $slug]);
        if (!$res['success']) {
            throw new \RuntimeException("Plugin isolation operation '{$op}' failed for {$slug}: " . $res['output']);
        }
    }

    /**
     * @param list<string> $args
     * @return array{success: bool, output: string}
     */
    private static function runPluginUnitPriv(array $args): array
    {
        if (isset($args[1]) && preg_match('/^[a-z0-9][a-z0-9-]{0,47}$/', (string)$args[1]) !== 1) {
            throw new \InvalidArgumentException('Invalid plugin slug');
        }
        require_once __DIR__ . '/../priv_helper.php';
        if (\PrivHelper::$fake !== null) {
            return \PrivHelper::run(array_merge(['plugin-unit'], $args));
        }
        if (getenv('DB_NAME') === 'asterisk_test') {
            return ['success' => true, 'output' => ''];
        }
        return \PrivHelper::run(array_merge(['plugin-unit'], $args));
    }
}
