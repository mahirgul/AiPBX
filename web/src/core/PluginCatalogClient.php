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
        ?\Closure $fetchOverride = null
    ): array {
        $cache = $customDir . '/.catalog.json';
        $cached = is_file($cache) ? (string) @file_get_contents($cache) : '';
        if ($refresh || $cached === '' || time() - (int) @filemtime($cache) > 3600) {
            $json = self::downloadCatalog($catalogBase, $catalogKey, $cache, $fetchOverride);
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
            if (is_array($p)
                && preg_match('/^[a-z0-9][a-z0-9-]{1,48}$/', (string) ($p['slug'] ?? ''))
                && preg_match('/^[a-f0-9]{64}$/', (string) ($p['sha256'] ?? ''))
                && preg_match('/^\d+\.\d+(\.\d+)?$/', (string) ($p['version'] ?? ''))) {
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
                'slug' => $slug,
                'name' => (string) ($c['name_i18n'][$lang] ?? $c['name'] ?? $slug),
                'description' => (string) ($c['description_i18n'][$lang] ?? $c['description'] ?? ''),
                'version' => (string) ($c['version'] ?? ''),
                'author' => trim((string) ($c['author'] ?? '')),
                'author_url' => preg_match('#^https://#', (string) ($c['author_url'] ?? '')) ? (string) $c['author_url'] : '',
                'type' => 'community',
                'category' => 'integration',
                'icon' => (string) ($c['icon'] ?? 'fas fa-puzzle-piece'),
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

    /**
     * An HTTPS download of at most $max bytes (GitHub's release links redirect once or twice).
     */
    public static function download(string $url, int $max, int $timeout = 30, ?\Closure $fetchOverride = null): ?string
    {
        if ($fetchOverride !== null) {
            return $fetchOverride($url);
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
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_MAXFILESIZE => $max,
            CURLOPT_USERAGENT => 'AiPBX/' . (defined('AIPBX_VERSION') ? AIPBX_VERSION : 'dev'),
        ]);
        $ok = curl_exec($ch) === true;
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return $ok && !$tooBig && $code === 200 ? $body : null;
    }

    private static function downloadCatalog(string $catalogBase, string $catalogKey, string $cache, ?\Closure $fetchOverride): ?string
    {
        $size = 1024 * 1024;
        $signed = self::download($catalogBase . 'catalog.signed.json', 2 * $size, 4, $fetchOverride);
        if ($signed !== null) {
            $envelope = json_decode($signed, true);
            $payload = $envelope['payload'] ?? null;
            $signature = $envelope['signature'] ?? null;
            $json = is_string($payload) ? base64_decode($payload, true) : false;
            return is_string($json) && strlen($json) <= $size && is_string($signature)
                && self::catalogIsGenuine($json, $signature, $catalogKey, $cache) ? $json : null;
        }

        // Compatibility with a catalog published before the signed envelope.
        $json = self::download($catalogBase . 'catalog.json', $size, 8, $fetchOverride);
        $signature = $json === null ? null : self::download($catalogBase . 'catalog.json.sig', 1024, 8, $fetchOverride);
        return $json !== null && $signature !== null && self::catalogIsGenuine($json, $signature, $catalogKey, $cache) ? $json : null;
    }

    /**
     * Is this catalog.json signed by the catalog's key, and not older than the one in use?
     * An unsigned or altered list is refused (and recorded); the last good list stays in use.
     */
    private static function catalogIsGenuine(string $json, string $signature, string $catalogKey, string $cache): bool
    {
        $sig = base64_decode(trim($signature), true);
        $key = base64_decode($catalogKey, true);
        $signed = is_string($sig) && strlen($sig) === SODIUM_CRYPTO_SIGN_BYTES
            && is_string($key) && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            && sodium_crypto_sign_verify_detached($sig, $json, $key);

        $decoded = $signed ? json_decode($json, true) : null;
        $expired = false;
        if ($signed && is_array($decoded) && isset($decoded['expires']) && is_numeric($decoded['expires'])) {
            $expires = (int) $decoded['expires'];
            if ($expires > 0 && $expires < time()) {
                $expired = true;
            }
        }

        // A list signed earlier than the one in use could bring back an old plugin version.
        $ageOf = static fn(string $raw): int => (int) (json_decode($raw, true)['generated'] ?? 0);
        $age = is_array($decoded) ? (int) ($decoded['generated'] ?? 0) : 0;
        $cachedAge = is_file($cache) ? $ageOf((string) @file_get_contents($cache)) : 0;
        $storedWatermark = (int) getSystemSetting('plugins_catalog_min_generated', '0');
        $fresh = $signed && !$expired && $age >= max($cachedAge, $storedWatermark);
        if ($fresh && $age > $storedWatermark) {
            setSystemSetting('plugins_catalog_min_generated', (string) $age);
        }
        if (!$fresh) {
            $reason = !$signed ? 'no valid signature' : ($expired ? 'expired' : 'older than the list in use');
            writeAuditLog('plugins', 'plugin', 'catalog', 'Community plugin catalog refused: ' . $reason, 'error', null);
        }
        return $fresh;
    }
}
