<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/helpers.php';
require_once __DIR__ . '/PluginCatalogClient.php';
require_once __DIR__ . '/PluginAiProviderRegistry.php';

/**
 * Plugin Archive Installer (ZIP inspection, staging, PHP lint, atomic swap, DB registration & rollback).
 *
 * Strictly lower-triangular module extracted from PluginManager:
 * zero dependency on PluginManager (receives lifecycle callbacks via closures).
 */
final class PluginArchiveInstaller
{
    /** A plugin zip may unpack to this much. */
    public const MAX_UNPACKED_BYTES = 209715200;
    public const MAX_ZIP_ENTRIES = 20000;

    /**
     * Reject unsafe icon class names or CSS `icon_style` values in uploaded plugin manifests.
     *
     * @param array<string, mixed> $manifest
     */
    public static function hasSafeManifestPresentation(array $manifest): bool
    {
        $icons = [];
        if (array_key_exists('icon', $manifest) && $manifest['icon'] !== null && $manifest['icon'] !== '') {
            $icons[] = $manifest['icon'];
        }
        $hooks = is_array($manifest['hooks'] ?? null) ? $manifest['hooks'] : [];
        foreach (['admin_page', 'user_page'] as $hookKey) {
            if (is_array($hooks[$hookKey] ?? null) && array_key_exists('icon', $hooks[$hookKey])
                && $hooks[$hookKey]['icon'] !== null && $hooks[$hookKey]['icon'] !== '') {
                $icons[] = $hooks[$hookKey]['icon'];
            }
        }
        // Optional keys inside user_page (AiPBX 1.87+): buttons on chat messages and calls, a card on
        // Call Center -> Operator. Each must be an object, and its icon is checked like the others.
        foreach (['chat_message_action', 'call_action', 'operator_summary'] as $subKey) {
            $sub = is_array($hooks['user_page'] ?? null) ? ($hooks['user_page'][$subKey] ?? null) : null;
            if ($sub !== null && !is_array($sub)) {
                return false;
            }
            if (is_array($sub) && array_key_exists('icon', $sub) && $sub['icon'] !== null && $sub['icon'] !== '') {
                $icons[] = $sub['icon'];
            }
        }
        foreach ($icons as $icon) {
            if (!is_string($icon)) {
                return false;
            }
            $icon = trim($icon);
            if ($icon === '' || strlen($icon) > 120 || preg_match('/^[a-zA-Z0-9 _-]+$/', $icon) !== 1) {
                return false;
            }
        }
        if (array_key_exists('icon_style', $manifest) && $manifest['icon_style'] !== null && $manifest['icon_style'] !== '') {
            if (!is_string($manifest['icon_style'])) {
                return false;
            }
            $style = trim($manifest['icon_style']);
            if (strlen($style) > 160) {
                return false;
            }
            foreach (explode(';', $style) as $decl) {
                $decl = trim($decl);
                if ($decl === '') {
                    continue;
                }
                if (preg_match('/^(color|background-color|opacity|font-size)\s*:\s*(?:#[0-9a-fA-F]{3,8}|var\(--[a-zA-Z0-9-]{1,40}\)|rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}(?:\s*,\s*(?:0|1|0?\.\d+))?\s*\)|[a-zA-Z]{2,20}|\d+(?:\.\d+)?(?:px|rem|em|%)?)$/i', $decl) !== 1) {
                    return false;
                }
            }
        }
        if (is_array($hooks['admin_page'] ?? null) && array_key_exists('route', $hooks['admin_page'])
            && $hooks['admin_page']['route'] !== null && $hooks['admin_page']['route'] !== '') {
            if (!is_string($hooks['admin_page']['route'])) {
                return false;
            }
            $route = trim($hooks['admin_page']['route']);
            $slug = trim((string) ($manifest['slug'] ?? ''));
            // Custom plugins may only route to their own /plugins/<slug> page; never allow javascript: or external URLs.
            if (preg_match('#^/[a-z0-9/_-]{1,120}$#D', $route) !== 1 || str_contains($route, '..') || str_starts_with($route, '//')) {
                return false;
            }
            if ($slug !== '' && $route !== '/plugins/' . $slug) {
                return false;
            }
        }
        if (is_array($hooks['admin_page'] ?? null) && array_key_exists('group_setting', $hooks['admin_page'])
            && $hooks['admin_page']['group_setting'] !== null && $hooks['admin_page']['group_setting'] !== '') {
            if (!is_string($hooks['admin_page']['group_setting'])
                || preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', trim($hooks['admin_page']['group_setting'])) !== 1) {
                return false;
            }
        }
        foreach (['admin_page', 'user_page'] as $hookKey) {
            if (is_array($hooks[$hookKey] ?? null) && array_key_exists('after', $hooks[$hookKey])
                && $hooks[$hookKey]['after'] !== null && $hooks[$hookKey]['after'] !== '') {
                if (!is_string($hooks[$hookKey]['after'])
                    || preg_match('/^[a-z0-9_-]{1,40}$/D', trim($hooks[$hookKey]['after'])) !== 1) {
                    return false;
                }
            }
        }
        return true;
    }

    public static function lockPath(string $customDir, string $slug): string
    {
        $safeSlug = (string) preg_replace('/[^a-z0-9-]/', '', $slug);
        return rtrim($customDir, '/') . '/.install-' . $safeSlug . '.lock';
    }

    /**
     * Acquire an exclusive installation/lifecycle lock for `$slug`.
     *
     * Recovers cleanly from a stale non-writable lock file (e.g. left owned by root after
     * a CLI install) when `$customDir` itself is writable by the current user, and surfaces
     * distinct actionable errors for open/permission failures vs active lock contention.
     *
     * @return resource
     */
    public static function acquirePluginLock(string $customDir, string $slug)
    {
        if (!is_dir($customDir)) {
            @mkdir($customDir, 0750, true);
        }
        $lockPath = self::lockPath($customDir, $slug);
        if (is_link($lockPath)) {
            if (!is_writable($customDir) || !@unlink($lockPath)) {
                throw new \RuntimeException(
                    "Refusing to use symlink plugin lock file ({$lockPath}). Remove it and retry."
                );
            }
        }

        $lock = @fopen($lockPath, 'c');
        if ($lock === false && file_exists($lockPath) && !is_link($lockPath) && !is_writable($lockPath) && is_writable($customDir)) {
            // Unix directory write permission lets www-data replace a stale root-owned lock file.
            if (@unlink($lockPath)) {
                $lock = @fopen($lockPath, 'c');
            }
        }
        if ($lock === false) {
            throw new \RuntimeException(
                "Could not open plugin lock file ({$lockPath}): permission denied. Ensure {$customDir} is writable by the web server user or remove the stale lock file."
            );
        }

        // Prevent root-run CLI installs from creating a root:root 0644 lock file that blocks portal uploads.
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            @chmod($lockPath, 0664);
            @chown($lockPath, 'www-data');
            @chgrp($lockPath, 'www-data');
        }

        if (!flock($lock, LOCK_EX)) {
            @fclose($lock);
            throw new \RuntimeException(
                "Could not acquire installation lock for plugin \"{$slug}\" (another installation or uninstall is currently in progress)."
            );
        }
        return $lock;
    }

    /**
     * Release an installation/lifecycle lock and optionally unlink the lock file.
     *
     * @param mixed $lock
     */
    public static function releasePluginLock(mixed $lock, string $lockPath, bool $removeFile = false): void
    {
        if ($removeFile && !is_link($lockPath) && file_exists($lockPath)) {
            @unlink($lockPath);
        }
        if (is_resource($lock)) {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    /**
     * Checks a plugin .zip (paths, manifest, sizes, PHP syntax), puts it in the custom plugins
     * folder and enables it: the one way in for an upload and for the community catalog.
     * $how ("uploaded", "installed from the catalog") goes into the audit log.
     *
     * @param callable(array<string, mixed>): void $validateServiceStructure
     * @param callable(array<string, mixed>, string): void $validateServiceManifest
     * @param callable(string, string): array<int, string> $applySchema
     * @param callable(string, string, string, bool): void $setSetting
     * @param callable(): void $resetCache
     * @param callable(string, string): void $runServiceLifecycle
     * @param callable(string, string, array<int, mixed>): string $issuePluginToken
     * @param callable(string, string, string): void $markPendingSync
     */
    public static function installArchive(
        string $zipPath,
        string $how,
        string $catalogDir,
        string $customDir,
        callable $validateServiceStructure,
        callable $validateServiceManifest,
        callable $applySchema,
        callable $setSetting,
        callable $resetCache,
        callable $runServiceLifecycle,
        callable $issuePluginToken,
        callable $markPendingSync,
        string $expectSlug = '',
        string $expectVersion = ''
    ): string {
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

        // Security inspection: block path traversal (Zip-Slip), duplicate entry names (manifest smuggling),
        // symlinks, absolute paths, and locate plugin.json unambiguously.
        $manifestContent = null;
        $prefixDir = '';
        $seenEntries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $entryName = (string) ($stat['name'] ?? '');
            if ($entryName === '' || str_contains($entryName, "\0") || str_contains($entryName, '..')
                || str_starts_with($entryName, '/') || str_contains($entryName, '\\')) {
                $zip->close();
                throw new \Exception(t('plugins.err_unsafe_zip', 'Unsafe path detected inside plugin archive.'));
            }
            // Reject ZIP symlink entries (external_attributes Unix S_IFLNK = 0120000).
            $opsys = 0;
            $extAttr = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $extAttr) && $opsys === \ZipArchive::OPSYS_UNIX) {
                $mode = ($extAttr >> 16) & 0170000;
                if ($mode === 0120000) {
                    $zip->close();
                    throw new \Exception(t('plugins.err_unsafe_zip', 'Unsafe path detected inside plugin archive.'));
                }
            }
            $normKey = rtrim($entryName, '/');
            if (isset($seenEntries[$normKey])) {
                $zip->close();
                throw new \Exception(t('plugins.err_unsafe_zip', 'Duplicate entry detected inside plugin archive.'));
            }
            $seenEntries[$normKey] = true;

            if ($entryName === 'plugin.json') {
                if ($manifestContent !== null) {
                    $zip->close();
                    throw new \Exception(t('plugins.err_unsafe_zip', 'Multiple plugin.json manifests detected inside archive.'));
                }
                $manifestContent = $zip->getFromIndex($i);
                $prefixDir = '';
            } elseif (preg_match('#^([a-zA-Z0-9_-]+/)plugin\.json$#D', $entryName, $m)) {
                if ($manifestContent !== null) {
                    $zip->close();
                    throw new \Exception(t('plugins.err_unsafe_zip', 'Multiple plugin.json manifests detected inside archive.'));
                }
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

        $slug = trim((string) ($manifest['slug'] ?? ''));
        $name = trim((string) ($manifest['name'] ?? ''));
        $version = trim((string) ($manifest['version'] ?? '1.0.0'));
        if (!preg_match('/^[a-z0-9][a-z0-9-]{1,47}$/D', $slug) || $name === '' || ($expectSlug !== '' && $slug !== $expectSlug)
            || ($expectVersion !== '' && $version !== $expectVersion)) {
            $zip->close();
            throw new \Exception(t('plugins.err_manifest_fields', 'plugin.json must define a valid "slug" (lowercase alphanumeric + hyphens) and "name".'));
        }

        if (!self::hasSafeManifestPresentation($manifest)) {
            $zip->close();
            throw new \Exception(t('plugins.err_manifest_fields', 'plugin.json must define a valid "slug" (lowercase alphanumeric + hyphens) and "name".'));
        }

        $aiProviderErrors = PluginAiProviderRegistry::validateManifestHook($manifest, false);
        if ($aiProviderErrors !== []) {
            $zip->close();
            throw new \Exception('Invalid ai_provider hook: ' . $aiProviderErrors[0]);
        }

        // "requires_aipbx": "1.71.0" — a plugin that needs a newer AiPBX says so instead of failing later.
        $needs = (string) ($manifest['requires_aipbx'] ?? '');
        if (!PluginCatalogClient::satisfiesRequiresAipbx($needs)) {
            $zip->close();
            throw new \Exception(sprintf(t('plugins.err_requires_aipbx'), $name, $needs));
        }

        // Prevent overwriting official catalog plugins via custom upload
        if (is_dir($catalogDir . '/' . $slug)) {
            $zip->close();
            throw new \Exception(sprintf(t('plugins.err_reserved_slug', 'Slug "%s" is reserved by an official catalog plugin.'), $slug));
        }

        if (array_key_exists('service', $manifest)) {
            try {
                $validateServiceStructure($manifest);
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
        if ($unpacked > self::MAX_UNPACKED_BYTES) {
            $zip->close();
            throw new \Exception(t('plugins.err_zip_unpacked'));
        }

        // Extract to a staging directory inside the plugins directory (same mount as target to avoid EXDEV).
        if (!is_dir($customDir)) {
            @mkdir($customDir, 0750, true);
        }
        $stageDir = $customDir . '/.stage-' . bin2hex(random_bytes(8));
        is_dir($stageDir) || @mkdir($stageDir, 0700, true);

        $targetDir = $customDir . '/' . $slug;
        $lock = null;
        $oldDir = '';
        $oldHadService = false;
        $swapped = false;
        $db = null;
        $ownTransaction = false;
        $savepoint = null;
        $zipOpen = true;
        $enabled = false;
        try {
            $written = 0;
            $seenRelPaths = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entryName = (string) $zip->getNameIndex($i);
                if ($prefixDir === '') {
                    $relPath = $entryName;
                } elseif (str_starts_with($entryName, $prefixDir)) {
                    $relPath = substr($entryName, strlen($prefixDir));
                } else {
                    continue;
                }
                if ($relPath === '' || str_ends_with($relPath, '/')) {
                    continue;
                }
                if (isset($seenRelPaths[$relPath])) {
                    throw new \Exception(t('plugins.err_unsafe_zip', 'Duplicate entry detected inside plugin archive.'));
                }
                $seenRelPaths[$relPath] = true;

                $destFile = $stageDir . '/' . $relPath;
                $destParent = dirname($destFile);
                if (!is_dir($destParent)) {
                    @mkdir($destParent, 0750, true);
                }
                $stream = $zip->getStreamIndex($i);
                if ($stream === false) {
                    throw new \RuntimeException("Could not read plugin archive entry {$entryName}.");
                }
                $outFp = @fopen($destFile, 'wb');
                if ($outFp === false) {
                    fclose($stream);
                    throw new \RuntimeException("Could not stage plugin file {$relPath}.");
                }
                try {
                    while (!feof($stream)) {
                        $chunk = fread($stream, 65536);
                        if ($chunk === false) {
                            throw new \RuntimeException("Could not read plugin archive entry {$entryName}.");
                        }
                        if ($chunk === '') {
                            continue;
                        }
                        $written += strlen($chunk);
                        if ($written > self::MAX_UNPACKED_BYTES) {
                            throw new \Exception(t('plugins.err_zip_unpacked'));
                        }
                        if (fwrite($outFp, $chunk) !== strlen($chunk)) {
                            throw new \RuntimeException("Could not stage plugin file {$relPath}.");
                        }
                    }
                } finally {
                    fclose($stream);
                    fclose($outFp);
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
            $zipOpen = false;

            // Verify the extracted manifest bytes match the validated manifest byte-for-byte.
            $extractedManifest = @file_get_contents($stageDir . '/plugin.json');
            if (!is_string($extractedManifest) || !hash_equals($manifestContent, $extractedManifest)) {
                throw new \Exception(t('plugins.err_unsafe_zip', 'Manifest integrity mismatch after extraction.'));
            }

            if (array_key_exists('service', $manifest)) {
                $validateServiceManifest($manifest, $stageDir);
            }

            $lock = self::acquirePluginLock($customDir, $slug);

            if (is_dir($targetDir)) {
                $prevManifestRaw = @file_get_contents($targetDir . '/plugin.json');
                $prevManifest = is_string($prevManifestRaw) ? json_decode($prevManifestRaw, true) : null;
                $oldHadService = is_array($prevManifest) && array_key_exists('service', $prevManifest);
                $backup = $customDir . '/.old-' . bin2hex(random_bytes(8));
                if (!@rename($targetDir, $backup)) {
                    throw new \RuntimeException('Could not move the previous plugin package aside.');
                }
                $oldDir = $backup;
            }
            if (!@rename($stageDir, $targetDir)) {
                throw new \RuntimeException('Could not move the new plugin package into place.');
            }
            $swapped = true;
            $resetCache();

            // Run additive DDL before starting the portal transaction (MariaDB DDL commits implicitly).
            $applySchema($slug, $targetDir);
            $db = getDB();
            if ($db->inTransaction()) {
                $db->exec('SAVEPOINT aipbx_plugin_install');
                $savepoint = 'aipbx_plugin_install';
            } else {
                $db->beginTransaction();
                $ownTransaction = true;
            }
            $hasWorker = !empty($manifest['hooks']['worker']) ? 1 : 0;
            // The catalog passes the slug it expects; an upload does not. See runInstalledCatalogUpdates().
            $origin = $expectSlug !== '' ? 'catalog' : 'upload';
            $db->prepare(
                "INSERT INTO sys_plugins (slug, name, version, source, origin, enabled, worker_enabled, config_version, installed_at, updated_at)
                 VALUES (?, ?, ?, 'custom', ?, 1, ?, 1, NOW(), NOW())
                 ON DUPLICATE KEY UPDATE name = VALUES(name), version = VALUES(version), source = 'custom', origin = VALUES(origin),
                 worker_enabled = IF(enabled = 1, VALUES(worker_enabled), 0), updated_at = NOW()"
            )->execute([$slug, $name, $version, $origin, $hasWorker]);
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
                    $setSetting($slug, $k, (string) $field['default'], !empty($field['secret']));
                }
            }

            if ($enabled && ($hasWorker || !empty($manifest['scopes']))) {
                $scopes = is_array($manifest['scopes'] ?? null) ? $manifest['scopes'] : [];
                $rawToken = $issuePluginToken($slug, $name, $scopes);
                $setSetting($slug, '_worker_api_token', $rawToken, true);
            } else {
                // Revoke any stale worker token when an upgrade drops worker/scopes or remains disabled.
                $db->prepare("DELETE FROM sys_plugin_settings WHERE plugin_slug = ? AND setting_key = '_worker_api_token'")
                    ->execute([$slug]);
                $db->prepare("DELETE FROM sys_api_tokens WHERE plugin_slug = ? AND name LIKE 'Plugin Worker:%'")
                    ->execute([$slug]);
            }

            // Keep .install-<slug>.lock held while syncing/enabling or removing the isolated service
            // so concurrent lifecycle operations cannot race and failures roll back cleanly.
            if (array_key_exists('service', $manifest)) {
                $runServiceLifecycle($slug, $enabled ? 'enable' : 'sync');
            } elseif ($oldHadService) {
                $runServiceLifecycle($slug, 'remove');
            }

            if ($ownTransaction) {
                $db->commit();
            } else {
                $db->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
        } catch (\Throwable $e) {
            if ($zipOpen) {
                @$zip->close();
            }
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
            if ($oldDir !== '' && is_dir($oldDir)) {
                self::removeDirectoryRecursive($oldDir);
            }
            $resetCache();
            self::releasePluginLock($lock, self::lockPath($customDir, $slug));
        }

        if ($enabled && !empty($manifest['hooks']['sync_domain'])) {
            try {
                $markPendingSync((string) $manifest['hooks']['sync_domain'], $slug, "Custom plugin {$how}: {$name}");
            } catch (\Throwable $e) {
            }
        }

        $resetCache();
        writeAuditLog('plugins', 'plugin', $slug, "Custom plugin {$how}: {$name} (v{$version})", 'create', $_SESSION['user_id'] ?? null);
        return sprintf(t('plugins.msg_uploaded', 'Custom plugin uploaded: %s'), $name);
    }

    public static function removeDirectoryRecursive(string $dir): void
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
}
