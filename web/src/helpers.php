<?php
/**
 * Loads the domain services (src/services/) and holds the two helpers they
 * share: handleAction() (CSRF check + exception safety) and toggleStatus().
 */

require_once __DIR__ . '/db_helper.php';
require_once __DIR__ . '/file_helper.php';
require_once __DIR__ . '/asterisk_helper.php';
require_once __DIR__ . '/pending_sync.php';

class PBXHelper {
    /**
     * Normalises a boolean/checkbox field from either an HTML form POST
     * (checkbox omitted = $default, or submitted as "1"/"on") or a JSON/DB
     * payload (where the key is present with 0, "0", false, "false", "off", or null).
     */
    public static function boolFlag(array $data, string $key, int $default = 0): int {
        if (!array_key_exists($key, $data)) {
            return $default;
        }
        $val = $data[$key];
        if ($val === false || $val === 0 || $val === '0' || $val === '' || $val === null || $val === 'false' || $val === 'off' || $val === 'no') {
            return 0;
        }
        return 1;
    }

    /**
     * Unified Form Action Handler with CSRF Check & Exception Safety
     */
    public static function handleAction($csrf_token, callable $action) {
        if (!verifyCSRFToken($csrf_token)) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? 'cli');
        try {
            $msg = $action();
            return ['success' => true, 'message' => is_string($msg) ? $msg : t('common.done')];
        } catch (\PDOException $e) {
            error_log('[AI PBX DB] ' . $uri . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
            return ['success' => false, 'error' => sprintf(t('common.db_error'), t('common.error'))];
        } catch (\Throwable $e) {
            error_log('[AI PBX Error] ' . $uri . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
            return ['success' => false, 'error' => sprintf(t('common.error_colon'), $e->getMessage())];
        }
    }

    /**
     * Unified Toggle Active/Passive Status
     */
    public static function toggleStatus($table, $id, $csrf_token) {
        return self::handleAction($csrf_token, function() use ($table, $id) {
            // domain: the PENDING_SYNC_DOMAIN_MAP key (until 2026-08-24 this
            // function called syncXxx() DIRECTLY/AT ONCE — in the rollout that
            // moved 11 service files to the deferred reload system
            // (2026-08-24) it was missed because this general-purpose helper
            // lives in src/helpers.php; it was found during the user's
            // audit-log extension request and moved to the same system.
            // label_col: the column read for entity_label.
            $allowed_tables = [
                'sys_users' => ['domain' => 'extensions', 'label_col' => 'full_name', 'entity_type' => 'extension'],
                'pbx_trunks' => ['domain' => 'trunks', 'label_col' => 'title', 'entity_type' => 'trunk'],
                'pbx_dids' => ['domain' => 'inbound_dialplan', 'label_col' => 'title', 'entity_type' => 'did_route'],
                'pbx_outbound_routes' => ['domain' => 'outbound_dialplan', 'label_col' => 'route_name', 'entity_type' => 'outbound_route'],
                'pbx_time_conditions' => ['domain' => 'time_conditions', 'label_col' => 'title', 'entity_type' => 'time_condition', 'has_internal_number' => true],
                'pbx_ivrs' => ['domain' => 'ivrs', 'label_col' => 'title', 'entity_type' => 'ivr', 'has_internal_number' => true],
                'pbx_announcements' => ['domain' => 'inbound_dialplan', 'label_col' => 'title', 'entity_type' => 'announcement', 'has_internal_number' => true],
                'pbx_time_groups' => ['domain' => 'time_conditions', 'label_col' => 'title', 'entity_type' => 'time_group'],
                'sys_did_mappings' => ['domain' => 'inbound_dialplan', 'label_col' => 'department_name', 'entity_type' => 'did_mapping'],
                'pbx_call_modifiers' => ['domain' => 'inbound_dialplan', 'label_col' => 'title', 'entity_type' => 'call_modifier'],
                'pbx_paging_groups' => ['domain' => 'paging', 'label_col' => 'name', 'entity_type' => 'paging_group', 'has_internal_number' => true],
                'pbx_voicemail_blast_groups' => ['domain' => 'voicemail', 'label_col' => 'name', 'entity_type' => 'voicemail_blast_group', 'has_internal_number' => true],
            ];
            if (!isset($allowed_tables[$table])) {
                throw new \Exception("Invalid table name!");
            }
            $id = intval($id);
            $meta = $allowed_tables[$table];
            $row = DBHelper::fetchOne("SELECT is_active, {$meta['label_col']} AS label" . ($table === 'sys_users' ? ', extension' : '') . " FROM {$table} WHERE id = ?", [$id]);
            if (!$row || $row['is_active'] === null) {
                throw new \Exception(t('common.not_found'));
            }
            $current = $row['is_active'];
            $new_status = ($current == 1) ? 0 : 1;

            // sys_users: non-admin interactive sessions must NEVER toggle an admin
            // account's active state (doing so from /extensions would lock an admin
            // out of the web portal and invalidate their active session).
            if ($table === 'sys_users') {
                $target_role = (string) DBHelper::fetchColumn("SELECT role FROM sys_users WHERE id = ?", [$id]);
                $hasAdminExtra = (int) DBHelper::fetchColumn("SELECT COUNT(*) FROM sys_user_roles WHERE user_id = ? AND role_key = 'admin'", [$id]) > 0;
                $isAdminTarget = ($target_role === 'admin' || $hasAdminExtra);
                $callerRoles = function_exists('userRoles') ? userRoles() : [];
                if ($isAdminTarget && $callerRoles !== [] && (!function_exists('userHasRole') || !userHasRole('admin'))) {
                    throw new \Exception(t('srv_ext.err_admin_target'));
                }
                if ($new_status === 0 && $isAdminTarget) {
                    $other_admins = function_exists('countOtherActiveAdmins')
                        ? countOtherActiveAdmins($id)
                        : (int) DBHelper::fetchColumn("SELECT COUNT(*) FROM sys_users WHERE role = 'admin' AND is_active = 1 AND id != ?", [$id]);
                    if ($other_admins < 1) {
                        throw new \Exception(t('srv_user.err_last_admin_disable'));
                    }
                }
            }

            DBHelper::update($table, ['is_active' => $new_status], 'id', $id);
            if ($table === 'sys_users' && $new_status === 0) {
                if (function_exists('bumpUserTokenEpoch')) {
                    bumpUserTokenEpoch($id);
                } else {
                    getDB()->prepare('UPDATE sys_users SET token_epoch = token_epoch + 1 WHERE id = ?')->execute([$id]);
                }
            }

            $status_text = ($new_status == 1) ? t('common.active') : t('common.passive');
            // sys_users special case: the active/passive state of a user
            // without an extension (e.g. plain office staff) does not affect
            // the PJSIP config at all — do not dirty the "extensions" domain
            // for nothing.
            if ($table === 'pbx_call_modifiers') {
                markCallModifierPendingSync($id, ($row['label'] ?: $id) . " ({$status_text})", 'update', $_SESSION['user_id'] ?? null);
                return sprintf(t('common.status_set_apply'), $status_text);
            }
            if ($table !== 'sys_users' || !empty($row['extension'])) {
                markPendingSync($meta['domain'], $meta['entity_type'], $id, ($row['label'] ?: $id) . " ({$status_text})", 'update', $_SESSION['user_id'] ?? null);
                // The number of a target that was switched off must leave the dialplan too
                // (SyncInternalNumbers writes only is_active=1 rows).
                if (!empty($meta['has_internal_number'])) {
                    $num = DBHelper::fetchColumn("SELECT internal_number FROM {$table} WHERE id = ?", [$id]);
                    if (!empty($num)) {
                        markPendingSync('internal_numbers', $meta['entity_type'], $id,
                            ($row['label'] ?: $id) . " ({$status_text}, ext {$num})",
                            'update', $_SESSION['user_id'] ?? null);
                    }
                }
                if ($table === 'pbx_trunks') {
                    $uid = $_SESSION['user_id'] ?? null;
                    $lbl = ($row['label'] ?: $id) . " ({$status_text})";
                    markPendingSync('outbound_dialplan', $meta['entity_type'], $id, $lbl, 'update', $uid);
                    markPendingSync('inbound_dialplan', $meta['entity_type'], $id, $lbl, 'update', $uid);
                }
                if ($table === 'pbx_time_conditions') {
                    $uid = $_SESSION['user_id'] ?? null;
                    $lbl = ($row['label'] ?: $id) . " ({$status_text})";
                    markPendingSync('general_dialplan', $meta['entity_type'], $id, $lbl, 'update', $uid);
                    markPendingSync('featurecodes', $meta['entity_type'], $id, $lbl, 'update', $uid);
                }
                if ($table === 'pbx_announcements') {
                    $uid = $_SESSION['user_id'] ?? null;
                    $lbl = ($row['label'] ?: $id) . " ({$status_text})";
                    foreach (['ivrs', 'time_conditions', 'ring_groups', 'widgets', 'parking', 'ai_apps', 'general_dialplan', 'voicemail'] as $ancDomain) {
                        markPendingSync($ancDomain, $meta['entity_type'], $id, $lbl, 'update', $uid);
                    }
                }
                if ($table === 'pbx_outbound_routes') {
                    markPendingSync('ivrs', $meta['entity_type'], $id, ($row['label'] ?: $id) . " ({$status_text})", 'update', $_SESSION['user_id'] ?? null);
                }
                if ($table === 'sys_did_mappings') {
                    markPendingSync('general_dialplan', $meta['entity_type'], $id, ($row['label'] ?: $id) . " ({$status_text})", 'update', $_SESSION['user_id'] ?? null);
                }
                if ($table === 'sys_users' && !empty($row['extension'])) {
                    $uid = $_SESSION['user_id'] ?? null;
                    $lbl = ($row['label'] ?: $id) . " ({$status_text}, ext {$row['extension']})";
                    markPendingSync('general_dialplan', 'extension', $id, $lbl, 'update', $uid);
                    markPendingSync('voicemail', 'extension', $id, $lbl, 'update', $uid);
                    markPendingSync('ivrs', 'extension', $id, $lbl, 'update', $uid);
                    try {
                        if (is_file(__DIR__ . '/services/PhoneProvisionService.php')) {
                            require_once __DIR__ . '/services/PhoneProvisionService.php';
                            PhoneProvisionService::exportTftpQuietly();
                        }
                    } catch (\Throwable $e) {
                    }
                }
                return sprintf(t('common.status_set_apply'), $status_text);
            }
            require_once __DIR__ . '/audit_log.php';
            $lbl = ($row['label'] ?: (string) $id) . " ({$status_text})";
            writeAuditLog('users', 'user', $id, $lbl, 'update', $_SESSION['user_id'] ?? null);
            return sprintf(t('common.status_set'), $status_text);
        });
    }
}

/**
 * Quick conference dial prefix (e.g. '#9' or '*9').
 * Reads from pbx_feature_codes (feature_key='conference_join'), falling back to '#9'.
 */
function getConferencePrefix(): string {
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    try {
        $code = DBHelper::fetchColumn("SELECT code FROM pbx_feature_codes WHERE feature_key = 'conference_join' AND is_active = 1 LIMIT 1");
        if (!empty($code)) {
            $cleaned = (string) preg_replace('/[^0-9*#]/', '', rtrim(ltrim((string) $code, '_'), '.X'));
            if ($cleaned !== '') {
                $cached = $cleaned;
                return $cached;
            }
        }
    } catch (\Throwable $e) {}
    $cached = '#9';
    return $cached;
}

/**
 * The prefix of an outbound route: digits, and a + only at the very start (+1 for a carrier that
 * wants E.164).
 */
function cleanRoutePrefix(string $prefix): string {
    $digits = (string)preg_replace('/[^0-9]/', '', $prefix);
    return str_starts_with(trim($prefix), '+') ? '+' . $digits : $digits;
}

/**
 * A Geolocation URI that is safe in generated dialplan, without its angle brackets; null if invalid.
 * Letters a URI needs, and none that mean something to Asterisk: no line breaks, ( ) $ { } [ ]. geo: URIs need the comma and the semicolon;
 * the writer of the dialplan has to escape the semicolon, which starts a comment there.
 */
function cleanGeolocationUri(string $uri): ?string {
    $uri = trim($uri);
    if (str_starts_with($uri, '<') && str_ends_with($uri, '>')) {
        $uri = substr($uri, 1, -1);
    }
    return preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*:[A-Za-z0-9\-._~:\/?#@!&*+=%,;]{1,480}$/D', $uri) === 1 ? $uri : null;
}

/**
 * Deterministic SIP secret for the isolated [meeting-guest] WebRTC endpoint.
 * Used by browser participants joining a conference via /meet/{token}.
 */
function getMeetingGuestSipSecret(): string {
    $seed = '';
    if (defined('TURN_SECRET') && (string) TURN_SECRET !== '') {
        $seed = (string) TURN_SECRET;
    } elseif (defined('DB_PASS') && (string) DB_PASS !== '') {
        $seed = (string) DB_PASS;
    }
    if ($seed === '') {
        throw new \RuntimeException('TURN_SECRET or DB_PASS must be configured to derive meeting-guest SIP secret.');
    }
    return substr(hash_hmac('sha256', 'aipbx-webrtc-meeting-guest-v1', $seed), 0, 32);
}

/**
 * Canonical HTTPS base URL of this portal (https://<domain>[:port]), independent of
 * the incoming HTTP Host header so reset links, OAuth callbacks, and phone provisioning
 * URLs cannot be poisoned by spoofed Host headers.
 *
 * Lives in L1 helpers so domain services never have to couple to ForgotPasswordService
 * or ReverseProxyService.
 */
function portalBaseUrl(): string {
    $domain = trim((string) portalEnv('PORTAL_DOMAIN', ''));
    if ($domain === '') {
        $domain = trim((string) getSystemSetting('pjsip_external_domain', ''));
    }
    if ($domain === '' || !preg_match('/^[A-Za-z0-9.-]+(:\d+)?$/D', $domain)) {
        $domain = (string) preg_replace('/[^A-Za-z0-9.:-]/', '', (string) ($_SERVER['SERVER_ADDR'] ?? 'localhost'));
    }
    if (!str_contains($domain, ':')) {
        $pairs = [];
        try {
            $stmt = getDB()->prepare("SELECT setting_key, setting_value FROM sys_settings WHERE setting_key IN ('proxy_enabled', 'proxy_external_port', 'portal_https_port')");
            $stmt->execute();
            $fetched = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
            if (is_array($fetched)) {
                $pairs = $fetched;
            }
        } catch (\Throwable $e) {
            $pairs = [];
        }
        $proxyEnabled = ($pairs['proxy_enabled'] ?? '0') === '1';
        if ($proxyEnabled) {
            $port = max(1, min(65535, (int) ($pairs['proxy_external_port'] ?? 443)));
        } else {
            $rawPort = (int) ($pairs['portal_https_port'] ?? 443);
            $reserved = [21, 22, 25, 53, 69, 80, 389, 636, 3306, 3478, 5038, 5060, 5061, 5349, 8088, 8089, 8443, 15349];
            $port = ($rawPort >= 1 && $rawPort <= 65535 && !in_array($rawPort, $reserved, true)) ? $rawPort : 443;
        }
        if ($port !== 443) {
            $domain .= ':' . $port;
        }
    }
    return 'https://' . $domain;
}

/**
 * Call modifiers are inlined via buildDestinationLines() into every routing
 * domain, so creating, editing, toggling, or deleting one must dirty them all.
 */
function markCallModifierPendingSync(int $modifierId, string $label, string $action, $userId = null): void {
    $domains = [
        'inbound_dialplan',
        'ivrs',
        'time_conditions',
        'ring_groups',
        'general_dialplan',
        'internal_numbers',
        'widgets',
        'parking',
        'ai_apps',
    ];
    foreach ($domains as $domain) {
        markPendingSync($domain, 'call_modifier', $modifierId, $label, $action, $userId);
    }
}

/**
 * Supported phone modes:
 * - web: web softphone (WebRTC calls in the browser)
 * - mobil: mobile softphone / mobile WebRTC with push notifications
 * - sip: desk / hardware IP SIP phone
 * - video: video call capability (VP8/H.264)
 */
const SUPPORTED_PHONE_MODES = ['web', 'mobil', 'sip', 'video'];

/**
 * Turns the raw mode text or legacy values into an array.
 * Backward compatibility:
 * - 'both' or empty/null -> ['web', 'mobil', 'sip', 'video']
 * - 'webrtc_only' -> ['web', 'mobil', 'video']
 * - 'sip_only' -> ['sip']
 * - 'web,mobil,sip,video' -> ['web', 'mobil', 'sip', 'video']
 *
 * @param string|null $raw
 * @return array<string>
 */
function parsePhoneModes(?string $raw): array {
    if ($raw === null || trim($raw) === '' || $raw === 'both') {
        return SUPPORTED_PHONE_MODES;
    }
    $trimmed = trim($raw);
    if ($trimmed === 'webrtc_only') {
        return ['web', 'mobil', 'video'];
    }
    if ($trimmed === 'sip_only') {
        return ['sip'];
    }
    $tokens = array_filter(array_map('trim', explode(',', $trimmed)));
    $filtered = [];
    foreach (SUPPORTED_PHONE_MODES as $m) {
        if (in_array($m, $tokens, true)) {
            $filtered[] = $m;
        }
    }
    return !empty($filtered) ? $filtered : SUPPORTED_PHONE_MODES;
}

/**
 * Turns the mode array into the comma-separated text stored in the database.
 *
 * @param array $modes
 * @return string
 */
function formatPhoneModes(array $modes): string {
    $filtered = [];
    foreach (SUPPORTED_PHONE_MODES as $m) {
        if (in_array($m, $modes, true)) {
            $filtered[] = $m;
        }
    }
    if (empty($filtered)) {
        return 'web';
    }
    return implode(',', $filtered);
}

/**
 * Decimal and thousands separators of the active language: [".", ","] for en/zh, [",", "."] for the rest.
 * @return array{0: string, 1: string}
 */
function numberSeparators(): array {
    return in_array(getUserLanguage(), ['en', 'zh'], true) ? ['.', ','] : [',', '.'];
}

/** A number with the separators of the active language (12345.6 => "12,345.60" en, "12.345,60" tr). */
function formatNumber(float|int|string|null $value, int $decimals = 0): string {
    [$dec, $thou] = numberSeparators();
    return number_format((float) $value, max(0, $decimals), $dec, $thou);
}

/**
 * Percent text where the language decides the sign position (common.pct_fmt:
 * "%s%%" => 50%, Turkish/Azerbaijani "%%%s" => %50) and the decimal separator.
 * One decimal, trailing zero trimmed (12.0 => 12, 12.34 => 12.3). Portal, PDF and CSV share it.
 */
function formatPct(float|int|string|null $value, int $decimals = 1): string {
    [$dec] = numberSeparators();
    $num = number_format((float) $value, max(0, $decimals), $dec, '');
    if ($decimals > 0 && str_contains($num, $dec)) {
        $num = rtrim(rtrim($num, '0'), $dec);
    }
    return sprintf(t('common.pct_fmt', '%s%%'), $num);
}

/**
 * Seconds as "1h 20min 5s" / "20min 5s" / "5s" with unit words from the language files.
 * Leading zero units are dropped; exactly one hour gives "1h 0min 0s".
 */
function formatDuration(int $seconds): string {
    $seconds = max(0, $seconds);
    $h = intdiv($seconds, 3600);
    $m = intdiv($seconds % 3600, 60);
    $s = $seconds % 60;
    $hu = t('common.hour_short', 'h');
    $mu = t('common.min_short', 'min');
    $su = t('common.sec_short', 's');
    if ($h > 0) {
        return "{$h}{$hu} {$m}{$mu} {$s}{$su}";
    }
    return $m > 0 ? "{$m}{$mu} {$s}{$su}" : "{$s}{$su}";
}




