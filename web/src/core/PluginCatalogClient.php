<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/helpers.php';

/**
 * Signed Community Plugin Catalog client (fetch, Ed25519 verify, anti-rollback watermark, cache).
 *
 * Extracted from PluginManager so catalog transport and cryptographic verification
 * remain cleanly decoupled from local plugin installation and lifecycle logic.
 */
final class PluginCatalogClient
{
    public const UPDATE_CHANNEL_FILE  = '/var/lib/aipbx-system/update-channel';
    public const UPDATE_STATUS_FILE   = '/var/lib/aipbx-system/update-status.json';
    public const UPDATE_CHECK_FILE    = '/var/lib/aipbx-system/update-check.json';
    public const INSTALLED_BUILD_FILE = '/var/lib/aipbx-system/installed-build.json';

    /** Optional test override for whether the running server is on an installed `next@<sha>` build. */
    public static ?bool $installedNextBuildOverride = null;

    /** Read active system update channel ('stable' or 'next') without coupling to SystemUpdateService. */
    public static function readUpdateChannel(?string $channelFile = null): string
    {
        $path = $channelFile ?? self::UPDATE_CHANNEL_FILE;
        if (!is_file($path) || is_link($path) || !is_readable($path)) {
            return 'stable';
        }
        $val = trim((string) @file_get_contents($path));
        return $val === 'next' ? 'next' : 'stable';
    }

    /**
     * Whether this installation is actively running a nightly `next@<sha>` build (not merely
     * configured for the `next` channel before actually upgrading core).
     */
    public static function isInstalledNextBuild(
        ?string $channelFile = null,
        ?string $statusFile = null,
        ?string $checkFile = null,
        ?string $buildFile = null
    ): bool {
        if (self::$installedNextBuildOverride !== null
            && $channelFile === null && $statusFile === null && $checkFile === null && $buildFile === null) {
            return self::$installedNextBuildOverride;
        }
        if (self::readUpdateChannel($channelFile) !== 'next') {
            return false;
        }
        $statusPath = $statusFile ?? self::UPDATE_STATUS_FILE;
        if (is_file($statusPath) && !is_link($statusPath) && is_readable($statusPath)) {
            $status = json_decode((string) @file_get_contents($statusPath), true);
            if (is_array($status)
                && ($status['state'] ?? '') === 'done'
                && str_starts_with((string) ($status['to'] ?? ''), 'next@')) {
                return true;
            }
        }
        $buildPath = $buildFile ?? ($statusFile !== null ? dirname($statusFile) . '/installed-build.json' : self::INSTALLED_BUILD_FILE);
        if (is_file($buildPath) && !is_link($buildPath) && is_readable($buildPath)) {
            $build = json_decode((string) @file_get_contents($buildPath), true);
            if (is_array($build) && ($build['is_next'] ?? false) === true) {
                $baseVer = is_string($build['base_version'] ?? null) ? trim($build['base_version']) : '';
                $runningVer = defined('AIPBX_VERSION') ? (string) AIPBX_VERSION : '';
                if ($baseVer === '' || $runningVer === '' || $runningVer === 'dev' || $baseVer === $runningVer) {
                    return true;
                }
            }
        }
        $checkPath = $checkFile ?? self::UPDATE_CHECK_FILE;
        if (is_file($checkPath) && !is_link($checkPath) && is_readable($checkPath)) {
            $check = json_decode((string) @file_get_contents($checkPath), true);
            $commit = is_array($check) && is_string($check['current_commit'] ?? null) ? trim($check['current_commit']) : '';
            if (is_array($check)
                && ($check['ok'] ?? false) === true
                && ($check['channel'] ?? '') === 'next'
                && ($check['available'] ?? true) === false
                && $commit !== ''
                && ($check['latest'] ?? '') === 'next@' . $commit) {
                return true;
            }
        }
        return false;
    }

    /**
     * Effective AiPBX version for plugin `requires_aipbx` compatibility checks.
     *
     * On the `next` branch, `VERSION` stays at the last published tag (e.g. `1.86.0`) until
     * release day while plugins on `catalog-next` target the upcoming minor (`1.87.0`). When
     * the server is actually running an installed `next@<sha>` build, treat it as satisfying up
     * to the upcoming minor `X.(Y+1).0`.
     */
    public static function effectiveVersion(?string $baseVersion = null, ?bool $runningNext = null): string
    {
        $ver = $baseVersion ?? (defined('AIPBX_VERSION') ? (string) AIPBX_VERSION : 'dev');
        if ($ver === '' || $ver === 'dev') {
            return 'dev';
        }
        $isNext = $runningNext ?? self::isInstalledNextBuild();
        if ($isNext && preg_match('/^(\d+)\.(\d+)\.\d+/', $ver, $m)) {
            return $m[1] . '.' . ((int) $m[2] + 1) . '.0';
        }
        return $ver;
    }

    /** Whether this AiPBX installation satisfies a plugin's `requires_aipbx` constraint. */
    public static function satisfiesRequiresAipbx(string $needs, ?string $baseVersion = null, ?bool $runningNext = null): bool
    {
        $needs = trim($needs);
        if ($needs === '') {
            return true;
        }
        $effective = self::effectiveVersion($baseVersion, $runningNext);
        if ($effective === 'dev') {
            return true;
        }
        return version_compare($effective, $needs, '>=');
    }

    /**
     * Fetch (or read cached) signed community plugin catalog entries.
     *
     * @return array<string, array<string, mixed>> slug => catalog entry; empty when off or unreachable
     */
    public static function fetchCatalog(
        string $catalogBase,
        string $catalogKey,
        string $customDir,
        bool $refresh = false,
        ?\Closure $fetchOverride = null,
        string $cacheFile = '.catalog.json',
        string $watermarkKey = 'plugins_catalog_min_generated',
        string $expectedChannel = 'stable'
    ): array {
        $cache = $customDir . '/' . $cacheFile;
        $cached = is_file($cache) ? (string) @file_get_contents($cache) : '';
        $cachedPayload = self::extractVerifiedCache($cached, $catalogKey);
        if ($refresh || $cachedPayload === null || time() - (int) @filemtime($cache) > 3600) {
            $verified = self::downloadCatalog($catalogBase, $catalogKey, $cache, $fetchOverride, $watermarkKey, $expectedChannel);
            // Only when missing: the page test counts a warning even behind @.
            is_dir(dirname($cache)) || @mkdir(dirname($cache), 0750, true);
            if ($verified !== null) {
                $toStore = $verified['envelope'];
                if ($toStore !== $cached) {
                    $tmp = $cache . '.' . bin2hex(random_bytes(4));
                    if (@file_put_contents($tmp, $toStore) !== false) {
                        if (!@rename($tmp, $cache)) {
                            @unlink($tmp);
                        } // whole or not at all: a half-written list is never read
                    }
                } else {
                    @touch($cache); // same list: keep it fresh for readers that do not force a refresh
                }
                $cachedPayload = $verified['json'];
            } elseif ($cachedPayload !== null && !self::isCatalogExpired($cachedPayload)) {
                @touch($cache); // keep the last non-expired verified list, ask again later
            } else {
                // Never freeze-extend an expired cache or pin an empty cache with a fresh 1h mtime.
                $cachedPayload = null;
            }
        }
        $out = [];
        if ($cachedPayload === null || self::isCatalogExpired($cachedPayload)) {
            return $out;
        }
        foreach ((array) (json_decode($cachedPayload, true)['plugins'] ?? []) as $p) {
            if (is_array($p)
                && preg_match('/^[a-z0-9][a-z0-9-]{1,47}$/D', (string) ($p['slug'] ?? ''))
                && preg_match('/^[a-f0-9]{64}$/D', (string) ($p['sha256'] ?? ''))
                && preg_match('/^\d+\.\d+(\.\d+)?$/D', (string) ($p['version'] ?? ''))) {
                $out[(string) $p['slug']] = $p;
            }
        }
        return $out;
    }

    /**
     * Merge installed plugin list with available catalog entries and newer versions.
     *
     * @param list<array<string, mixed>> $plugins
     * @param array<string, array<string, mixed>> $catalog
     * @return list<array<string, mixed>>
     */
    public static function mergeWithCatalog(array $plugins, array $catalog): array
    {
        foreach ($plugins as &$p) {
            $c = $catalog[$p['slug']] ?? null;
            if ($c !== null && $p['source'] === 'custom' && version_compare((string) $c['version'], (string) $p['version'], '>')) {
                $p['catalog_update'] = (string) $c['version'];
                // Not installed from the catalog: the entry may be another plugin with the same slug.
                $p['catalog_update_unverified'] = ($p['origin'] ?? '') !== 'catalog';
                $needs = (string) ($c['requires_aipbx'] ?? '');
                if (!self::satisfiesRequiresAipbx($needs)) {
                    $p['catalog_update_requires_aipbx'] = $needs;
                }
            }
            unset($catalog[$p['slug']]);
        }
        unset($p);
        $lang = function_exists('getUserLanguage') ? getUserLanguage() : 'en';
        foreach ($catalog as $slug => $c) {
            $plugins[] = [
                'slug' => $slug,
                'name' => (string) ($c['name_i18n'][$lang] ?? $c['name'] ?? $slug),
                'description' => (string) ($c['description_i18n'][$lang] ?? $c['description'] ?? ''),
                'version' => (string) ($c['version'] ?? ''),
                'author' => trim((string) ($c['author'] ?? '')),
                'author_url' => preg_match('#^https://#', (string) ($c['author_url'] ?? '')) ? (string) $c['author_url'] : '',
                'type' => 'community',
                'category' => in_array((string) ($c['category'] ?? ''), ['ai', 'integration', 'security', 'telephony'], true)
                    ? (string) $c['category']
                    : 'integration',
                'icon' => (preg_match('/^[a-zA-Z0-9 _-]{1,120}$/D', trim((string) ($c['icon'] ?? ''))) === 1)
                    ? trim((string) ($c['icon'] ?? ''))
                    : 'fas fa-puzzle-piece',
                'icon_style' => '',
                'source' => 'custom',
                'installed' => false,
                'enabled' => false,
                'settings_url' => null,
                'hooks' => [],
                'scopes' => [],
                'from_catalog' => true,
            ];
        }
        return $plugins;
    }

    /** Allowed HTTPS hosts for GitHub community catalog and release asset redirects. */
    private static function isAllowedDownloadHost(string $host): bool
    {
        $h = strtolower(rtrim($host, '.'));
        if ($h === 'github.com' || $h === 'raw.githubusercontent.com' || $h === 'objects.githubusercontent.com' || $h === 'release-assets.githubusercontent.com') {
            return true;
        }
        return preg_match('/^[a-z0-9-]+\.githubusercontent\.com$/D', $h) === 1;
    }

    /**
     * An HTTPS download of at most $max bytes with explicit host allowlist on redirects,
     * public-IP verification, and strict TLS checks (GitHub's release links redirect once or twice).
     */
    public static function download(string $url, int $max, int $timeout = 30, ?\Closure $fetchOverride = null): ?string
    {
        if ($fetchOverride !== null) {
            return $fetchOverride($url);
        }
        $currentUrl = $url;
        for ($hop = 0; $hop <= 5; $hop++) {
            $parts = parse_url($currentUrl);
            if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
                return null;
            }
            $host = strtolower((string) ($parts['host'] ?? ''));
            $port = isset($parts['port']) ? (int) $parts['port'] : 443;
            if ($host === '' || $port !== 443 || !self::isAllowedDownloadHost($host) || isset($parts['user']) || isset($parts['pass'])) {
                return null;
            }
            $ips = self::resolvePublicIps($host);
            if ($ips === []) {
                return null;
            }
            $ip = $ips[0];
            $pinIp = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;

            $ch = curl_init($currentUrl);
            if ($ch === false) {
                return null;
            }
            $body = '';
            $tooBig = false;
            $location = '';
            curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($ch, string $chunk) use (&$body, &$tooBig, $max): int {
                if (strlen($body) + strlen($chunk) > $max) {
                    $tooBig = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            });
            curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($ch, string $line) use (&$location): int {
                if (stripos($line, 'Location:') === 0) {
                    $location = trim(substr($line, 9));
                }
                return strlen($line);
            });
            curl_setopt_array($ch, [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
                CURLOPT_RESOLVE => ["{$host}:443:{$pinIp}"],
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_MAXFILESIZE => $max,
                CURLOPT_USERAGENT => 'AiPBX/' . (defined('AIPBX_VERSION') ? AIPBX_VERSION : 'dev'),
            ]);
            $ok = curl_exec($ch) === true;
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if (!$ok || $tooBig) {
                return null;
            }
            if ($code === 200) {
                return $body;
            }
            if (in_array($code, [301, 302, 303, 307, 308], true) && $location !== '') {
                if (str_contains($location, "\r") || str_contains($location, "\n") || str_contains($location, "\0")) {
                    return null;
                }
                if (str_starts_with($location, '/')) {
                    $currentUrl = 'https://' . $host . $location;
                } else {
                    $currentUrl = $location;
                }
                continue;
            }
            return null;
        }
        return null;
    }

    /** @return list<string> */
    private static function resolvePublicIps(string $host): array
    {
        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $r) {
                $cand = (string) ($r['ip'] ?? $r['ipv6'] ?? '');
                if ($cand !== '' && filter_var($cand, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
                    $ips[] = $cand;
                }
            }
        }
        if ($ips === []) {
            $fallback = @gethostbynamel($host);
            if (is_array($fallback)) {
                foreach ($fallback as $cand) {
                    if (filter_var($cand, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
                        $ips[] = $cand;
                    }
                }
            }
        }
        return array_values(array_unique($ips));
    }

    /** @return array{json: string, envelope: string}|null */
    private static function downloadCatalog(
        string $catalogBase,
        string $catalogKey,
        string $cache,
        ?\Closure $fetchOverride,
        string $watermarkKey = 'plugins_catalog_min_generated',
        string $expectedChannel = 'stable'
    ): ?array {
        $size = 1024 * 1024;
        $signed = self::download($catalogBase . 'catalog.signed.json', 2 * $size, 4, $fetchOverride);
        if ($signed !== null) {
            $envelope = json_decode($signed, true);
            $payload = $envelope['payload'] ?? null;
            $signature = $envelope['signature'] ?? null;
            $json = is_string($payload) ? base64_decode($payload, true) : false;
            return is_string($json) && strlen($json) <= $size && is_string($signature)
                && self::catalogIsGenuine($json, $signature, $catalogKey, $cache, $watermarkKey, $expectedChannel)
                ? ['json' => $json, 'envelope' => $signed]
                : null;
        }

        // Compatibility with a catalog published before the signed envelope.
        $json = self::download($catalogBase . 'catalog.json', $size, 8, $fetchOverride);
        $signature = $json === null ? null : self::download($catalogBase . 'catalog.json.sig', 1024, 8, $fetchOverride);
        if ($json !== null && $signature !== null && self::catalogIsGenuine($json, $signature, $catalogKey, $cache, $watermarkKey, $expectedChannel)) {
            $wrapped = json_encode(['payload' => base64_encode($json), 'signature' => trim($signature)], JSON_UNESCAPED_SLASHES) ?: $json;
            return ['json' => $json, 'envelope' => $wrapped];
        }
        return null;
    }

    private static function isCatalogExpired(string $json): bool
    {
        $decoded = json_decode($json, true);
        if (is_array($decoded) && isset($decoded['expires']) && is_numeric($decoded['expires'])) {
            $expires = (int) $decoded['expires'];
            return $expires > 0 && $expires < time();
        }
        return false;
    }

    /** Verify signed envelope stored in `.catalog.json` (and reject tampered or unsigned cache files). */
    private static function extractVerifiedCache(string $raw, string $catalogKey): ?string
    {
        if ($raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        if (is_string($decoded['payload'] ?? null) && is_string($decoded['signature'] ?? null)) {
            $json = base64_decode($decoded['payload'], true);
            $sig = base64_decode(trim($decoded['signature']), true);
            $key = base64_decode($catalogKey, true);
            if (is_string($json) && is_string($sig) && strlen($sig) === SODIUM_CRYPTO_SIGN_BYTES
                && is_string($key) && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                && sodium_crypto_sign_verify_detached($sig, $json, $key)) {
                return $json;
            }
            return null;
        }
        return null;
    }

    /**
     * Is this catalog.json signed by the catalog's key, bounded by "expires", meant for this channel
     * (the next channel needs the "next" tag) and not older than the one in use? An unsigned or altered list is refused (and recorded);
     * the last good list stays in use.
     */
    private static function catalogIsGenuine(
        string $json,
        string $signature,
        string $catalogKey,
        string $cache,
        string $watermarkKey = 'plugins_catalog_min_generated',
        string $expectedChannel = 'stable'
    ): bool {
        $sig = base64_decode(trim($signature), true);
        $key = base64_decode($catalogKey, true);
        $signed = is_string($sig) && strlen($sig) === SODIUM_CRYPTO_SIGN_BYTES
            && is_string($key) && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            && sodium_crypto_sign_verify_detached($sig, $json, $key);

        $decoded = $signed ? json_decode($json, true) : null;
        $expired = $signed && self::isCatalogExpired($json);
        $payloadChannel = is_array($decoded) && isset($decoded['channel']) ? (string) $decoded['channel'] : '';
        // Lists signed before "channel" existed carry no tag: they may only ever be stable lists, so
        // the next channel takes nothing but a list tagged "next".
        $channelMismatch = $signed && ($expectedChannel === 'next'
            ? $payloadChannel !== 'next'
            : ($payloadChannel !== '' && $payloadChannel !== $expectedChannel));
        // Every list the builder signs carries "expires"; one without it predates that and is too old
        // to trust, even on an installation that has no watermark yet.
        $noExpiry = $signed && !(is_array($decoded) && is_numeric($decoded['expires'] ?? null) && (int) $decoded['expires'] > 0);

        // A list signed earlier than the one in use could bring back an old plugin version.
        $age = is_array($decoded) ? (int) ($decoded['generated'] ?? 0) : 0;
        $cachedJson = is_file($cache) ? self::extractVerifiedCache((string) @file_get_contents($cache), $catalogKey) : null;
        $cachedAge = $cachedJson !== null ? (int) (json_decode($cachedJson, true)['generated'] ?? 0) : 0;
        $storedWatermark = (int) getSystemSetting($watermarkKey, '0');
        $fresh = $signed && !$expired && !$noExpiry && !$channelMismatch && $age >= max($cachedAge, $storedWatermark);
        if ($fresh && $age > $storedWatermark) {
            setSystemSetting($watermarkKey, (string) $age);
        }
        if (!$fresh) {
            $reason = !$signed
                ? 'no valid signature'
                : ($expired ? 'expired' : ($noExpiry ? 'no expiry' : ($channelMismatch ? 'channel mismatch' : 'older than the list in use')));
            writeAuditLog('plugins', 'plugin', 'catalog', 'Community plugin catalog refused: ' . $reason, 'error', null);
        }
        return $fresh;
    }
}
