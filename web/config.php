<?php
// ============================================================================
// System configuration — NO STATIC SETTINGS IN CODE.
// Secrets and infrastructure: /etc/ai-pbx.env (640 root:asterisk)
// Business/branding settings: DB `sys_settings` (getSystemSetting)
// ============================================================================

if (is_file(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}
require_once __DIR__ . '/src/core/ProxyTrust.php';
require_once __DIR__ . '/src/core/PortalHooks.php';

/**
 * Reads /etc/ai-pbx.env (key=value lines, # comments).
 * Apache SetEnv (getenv) values take precedence.
 */
function loadPortalEnv($path = null) {
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = [];
    if ($path === null) {
        if (PHP_SAPI === 'cli' && getenv('DB_NAME') === 'asterisk_test') {
            return $cache;
        }
        $path = '/etc/ai-pbx.env';
    }
    if (is_readable($path)) {
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') continue;
            if (strpos($line, '=') !== false) {
                list($k, $v) = explode('=', $line, 2);
                $cache[trim($k)] = trim($v, " \t\"'");
            }
        }
    }
    return $cache;
}

/** Reads an environment value: getenv → env file → fallback (if any) */
function portalEnv($key, $default = '') {
    $v = getenv($key);
    if ($v === false || $v === '') {
        $env = loadPortalEnv();
        $v = $env[$key] ?? null;
    }
    return ($v === null || $v === '') ? $default : $v;
}

define('DB_HOST', portalEnv('DB_HOST', 'localhost'));
// MariaDB's port is a deployment setting, not a constant: the compose stack
// publishes it on 127.0.0.1:${AIPBX_DB_PORT} and passes it in as DB_PORT.
// Assuming 3306 here left the portal unable to connect on any other port,
// while aipbx-init (which reads DB_PORT) had already migrated the schema fine.
define('DB_PORT', portalEnv('DB_PORT', '3306'));
define('DB_NAME', portalEnv('DB_NAME', 'asterisk'));
define('DB_USER', portalEnv('DB_USER'));          // secret: NO fallback
define('DB_PASS', portalEnv('DB_PASS'));          // secret: NO fallback

define('SITE_NAME', portalEnv('SITE_NAME', 'AI PBX Portal'));
define('FAX_STORAGE_PATH', portalEnv('FAX_STORAGE_PATH', '/var/www/faxes'));
define('MONITOR_STORAGE_PATH', portalEnv('MONITOR_STORAGE_PATH', '/var/spool/asterisk/monitor'));
define('FAX_OUTGOING_SPOOL', portalEnv('FAX_OUTGOING_SPOOL', '/var/spool/asterisk/fax/outgoing'));
define('SOUNDS_CUSTOM_DIR', portalEnv('SOUNDS_CUSTOM_DIR', '/var/lib/asterisk/sounds/custom'));
define('PJSIP_DTLS_CERT', portalEnv('PJSIP_DTLS_CERT', '/etc/asterisk/keys/asterisk.pem'));
define('ASTERISK_PBX_DIR', portalEnv('ASTERISK_PBX_DIR', '/etc/asterisk/pbx'));
// Asterisk's own config files (rtp.conf, udptl.conf, voicemail.conf, asterisk.conf); tests redirect it.
define('ASTERISK_CONF_DIR', portalEnv('ASTERISK_CONF_DIR', '/etc/asterisk'));
define('MOH_BASE_DIR', portalEnv('MOH_BASE_DIR', '/var/lib/asterisk/moh'));
define('ASTERISK_CALL_SPOOL', portalEnv('ASTERISK_CALL_SPOOL', '/var/spool/asterisk/outgoing'));
define('SYNC_QUEUE_LOGS_SCRIPT', portalEnv('SYNC_QUEUE_LOGS_SCRIPT', '/usr/local/bin/sync_queue_logs.php'));
define('GS_BINARY', portalEnv('GS_BINARY', '/usr/bin/gs'));

// Centralized Asterisk AMI credentials (secret: NO fallback)
define('AMI_HOST', portalEnv('AMI_HOST', '127.0.0.1'));
define('AMI_PORT', portalEnv('AMI_PORT', '5038'));
define('AMI_USER', portalEnv('AMI_USER'));
define('AMI_PASS', portalEnv('AMI_PASS'));

// Dynamic System Timezone Configuration
date_default_timezone_set(portalEnv('TIMEZONE', 'UTC'));

// WebRTC TURN server (coturn) — used to issue REST-API style time-limited
// credentials (secret: NO fallback). Clients get TURNS (TLS/TCP through the 443 edge)
// and TURN over UDP 3478: UDP is faster where it is open, and TURNS still works where
// an edge filters it. The clients stop gathering soon after the
// first relay candidate, so an unreachable UDP address does not delay the call.
define('TURN_SECRET', portalEnv('TURN_SECRET'));
define('CHAT_JWT_SECRET', portalEnv('CHAT_JWT_SECRET'));
define('TURN_HOST', portalEnv('TURN_HOST', 'pbx.example.com'));
define('TURNS_PORT', portalEnv('TURNS_PORT', '443'));
define('TURN_UDP_PORT', portalEnv('TURN_UDP_PORT', '3478'));

/**
 * The TURN server for one WebRTC client (web phone, mobile app, widget, meeting): a time-limited
 * TURN REST credential (HMAC-SHA1 with coturn's static-auth-secret), or null without a secret.
 *
 * @return array{urls: list<string>, username: string, credential: string}|null
 */
function turnIceServer(string $user, int $ttl = 3600, ?string $host = null): ?array
{
    if (!defined('TURN_SECRET') || TURN_SECRET === '') {
        return null;
    }
    $host = $host ?: TURN_HOST;
    $username = (time() + $ttl) . ':' . $user;
    return [
        // TURNS first: app versions before 2026-11 use only the first address and must keep the
        // one that passes every edge. Browsers and newer apps use both.
        'urls' => [
            'turns:' . $host . ':' . TURNS_PORT . '?transport=tcp',
            'turn:' . $host . ':' . TURN_UDP_PORT . '?transport=udp',
        ],
        'username' => $username,
        'credential' => base64_encode(hash_hmac('sha1', $username, TURN_SECRET, true)),
    ];
}

// Hardened Session Configuration for Public Security
// Always set hardened session flags before any code path could start a session.
if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_secure', '1');
    // Lax, not Strict: the browser must send the session cookie when Google
    // sends the user back (Google sign-in, #9). With Strict the callback saw no
    // session (state check failed) and neither did the page after it, so the
    // user landed on the sign-in page again. Lax still withholds the cookie on
    // cross-site POSTs; changes need POST + CSRF token everywhere.
    ini_set('session.cookie_samesite', 'Lax');
    ini_set('session.use_strict_mode', '1');
}

// Bearer-authenticated API requests, public plugin endpoints, non-test CLI daemons,
// and internal loopback helpers marked AIPBX_NO_SESSION never write session files or emit cookies.
$_reqUriPath = (string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$_authHeaderRaw = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? $_SERVER['Authorization'] ?? '');
if ($_authHeaderRaw === '' && PHP_SAPI !== 'cli' && function_exists('getallheaders')) {
    $_hdrs = getallheaders();
    $_authHeaderRaw = (string)($_hdrs['Authorization'] ?? $_hdrs['authorization'] ?? '');
}
$_isCliDaemon = (PHP_SAPI === 'cli' && getenv('DB_NAME') !== 'asterisk_test');
$_isApiV1Path = ($_reqUriPath === '/api/v1' || str_starts_with($_reqUriPath, '/api/v1/'));
$_isStatelessApiV1 = $_isApiV1Path && (
    $_authHeaderRaw !== ''
    || strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) === 'OPTIONS'
    || $_reqUriPath === '/api/v1'
    || $_reqUriPath === '/api/v1/openapi.json'
    || str_starts_with($_reqUriPath, '/api/v1/clientfence/')
    || empty($_COOKIE[session_name()])
);
$_isStatelessRequest = defined('AIPBX_NO_SESSION')
    || $_isCliDaemon
    || $_reqUriPath === '/provision'
    || str_starts_with($_reqUriPath, '/provision/')
    || $_reqUriPath === '/widget-api'
    || str_starts_with($_reqUriPath, '/widget-api/')
    || str_starts_with($_reqUriPath, '/api/mobile/')
    || str_starts_with($_reqUriPath, '/api/plugins/')
    || str_starts_with($_reqUriPath, '/.well-known/oauth-protected-resource/api/plugins/')
    || $_isStatelessApiV1;
if ($_isStatelessRequest) {
    if (!defined('AIPBX_NO_SESSION')) {
        define('AIPBX_NO_SESSION', true);
    }
    if (!isset($_SESSION)) {
        $_SESSION = [];
    }
} elseif (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * A session idle for over an hour no longer counts as signed in. Here and not
 * in auth.php: the REST API (session fallback in ApiRequestContext) runs
 * before auth.php is loaded and died with "undefined function".
 */
function _isSessionActivityFresh() {
    $idle_limit = 3600;
    return !isset($_SESSION['last_activity']) || (time() - $_SESSION['last_activity']) <= $idle_limit;
}

/**
 * Themed fatal-error page (follows the design of the auth.php 403 page). The
 * real technical detail (e.g. the PDOException message) always goes to
 * error_log() — during the DB outage of 2026-08-19,
 * `die('Veritabanı bağlantı hatası!')` silently swallowed the real cause (the
 * env file was unreadable) without logging it anywhere, and diagnosing it took
 * live CLI debugging. The raw exception message is never shown to the user
 * (risk of leaking server paths/credentials). API requests (under `/api/` or
 * with `Accept: application/json`) get JSON so fetch().then(res=>res.json())
 * does not blow up silently.
 */
function renderFatalErrorPage($title, $message, $logDetail = '', $httpCode = 503) {
    if ($logDetail !== '') {
        error_log('[AI PBX Fatal] ' . $logDetail);
    }
    // Command line (cron, smoke test, aipbx-update): no HTML, and a non-zero
    // exit code so the caller sees the failure (exit; returned 0).
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $title . ': ' . $message . "\n");
        exit(1);
    }
    http_response_code($httpCode);

    $isApi = (strpos($_SERVER['REQUEST_URI'] ?? '', '/api/') === 0)
        || (strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false);

    if ($isApi) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => $message]);
        exit;
    }
    ?><!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(getUserLanguage()); ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo htmlspecialchars($title); ?></title>
<link rel="stylesheet" href="/assets/css/variables.css">
<link rel="stylesheet" href="/assets/css/layout.css">
<link rel="stylesheet" href="/assets/css/ui/buttons.css">
<link rel="stylesheet" href="/assets/css/ui/auth.css">
<link rel="stylesheet" href="/assets/css/fontawesome.min.css">
<link rel="stylesheet" href="/assets/css/style.css">
</head>
<body class="auth-body" data-theme="light">
<div class="auth-card" style="text-align:center; max-width:460px;">
    <div style="font-size:44px; color:var(--danger); margin-bottom:16px;">
        <i class="fas fa-plug-circle-xmark"></i>
    </div>
    <h2 style="margin:0 0 12px; color:var(--text-main); font-size:19px;"><?php echo htmlspecialchars($title); ?></h2>
    <p style="color:var(--text-muted); font-size:14px; line-height:1.6; margin:0 0 24px;"><?php echo htmlspecialchars($message); ?></p>
    <button onclick="location.reload()" class="btn btn-primary" style="display:inline-flex; align-items:center; gap:8px; margin:0 auto;">
        <i class="fas fa-rotate-right"></i> <?php echo htmlspecialchars(t('error_page.retry')); ?>
    </button>
    <p style="color:var(--text-muted); font-size:11px; margin-top:20px;"><?php echo htmlspecialchars(t('error_page.time')); ?>: <?php echo function_exists('formatDateTime') ? formatDateTime(null, true) : date('d.m.Y H:i:s'); ?></p>
</div>
</body>
</html>
<?php
    exit;
}

/**
 * Also sends PHP fatal errors (the ones not caught by try/catch) to this page
 * — with display_errors=Off the user used to get a blank white page and the
 * error showed up nowhere (log_errors=On, but nothing called error_log).
 */
register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
        if (!headers_sent()) {
            renderFatalErrorPage(
                t('error_page.unexpected_title'),
                t('error_page.unexpected_text'),
                $err['message'] . ' @ ' . $err['file'] . ':' . $err['line']
            );
        }
    }
});

function getDB() {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';
            if ((DB_HOST === 'localhost' || DB_HOST === '127.0.0.1') && DB_PORT === '3306' && file_exists('/var/lib/mysql/mysql.sock')) {
                $dsn = 'mysql:unix_socket=/var/lib/mysql/mysql.sock;dbname=' . DB_NAME . ';charset=utf8mb4';
            }
            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (PDOException $e) {
            renderFatalErrorPage(
                t('error_page.db_title'),
                t('error_page.db_text'),
                'DB connection failed: ' . $e->getMessage()
            );
        }
    }
    return $pdo;
}

// CSRF Protection Functions
function getCSRFToken() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCSRFToken($token): bool {
    if (!is_string($token) || $token === '') {
        return false;
    }
    $expected = $_SESSION['csrf_token'] ?? null;
    return is_string($expected) && $expected !== '' && hash_equals($expected, $token);
}

/**
 * Emits baseline browser security headers. Auth pages get stricter clickjacking
 * protection (X-Frame-Options: DENY, frame-ancestors 'none') and no-store caching.
 */
function emitSecurityHeaders(bool $isAuthPage = false): void {
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    if (isHttpsRequest()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
    if ($isAuthPage) {
        header('X-Frame-Options: DENY');
        header('Cache-Control: no-store, private');
        header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; object-src 'none'");
    }
}

// Fetch System Setting Value with Fallback Default
// AiPBX logo used when no logo image is uploaded in Brand & Appearance / after a reset to defaults.
const BRAND_DEFAULT_LOGO_URL = '/assets/images/aipbx-logo.png';

// Installed AiPBX version: VERSION at the repo root (releases are tagged by
// bin/release.sh; updates by conf/sbin/aipbx-update). "dev" when the file is
// missing (development checkout etc.).
define('AIPBX_VERSION', (function (): string {
    $f = dirname(__DIR__) . '/VERSION';
    $v = is_readable($f) ? trim((string) file_get_contents($f)) : '';
    return preg_match('/^\d+\.\d+\.\d+/', $v) ? $v : 'dev';
})());

/** Administrators can make dark the default, and make everyone use the default (Appearance page). */
function portalThemeLocked(): bool {
    return getSystemSetting('theme_locked', '0') === '1';
}

/** The theme to show: a user's own choice unless the theme is locked, otherwise the default. */
function portalTheme(?string $userTheme = null): string {
    if (!portalThemeLocked() && ($userTheme === 'dark' || $userTheme === 'light')) {
        return $userTheme;
    }
    return getSystemSetting('theme_default', 'light') === 'dark' ? 'dark' : 'light';
}

/**
 * Internal per-request sys_settings cache state.
 * Active by default for web requests (PHP_SAPI !== 'cli') to eliminate dozens
 * of redundant SELECTs per page render, while disabled in CLI daemons/tests
 * unless explicitly toggled via setSystemSettingsCacheEnabled().
 *
 * @return array{enabled: bool, map: array<string, string>|null}
 */
function &_systemSettingsCacheState(): array {
    static $state = null;
    if ($state === null) {
        $state = [
            'enabled' => (PHP_SAPI !== 'cli'),
            'map' => null,
        ];
    }
    return $state;
}

function resetSystemSettingsCache(): void {
    $state = &_systemSettingsCacheState();
    $state['map'] = null;
}

function setSystemSettingsCacheEnabled(bool $enabled): void {
    $state = &_systemSettingsCacheState();
    $state['enabled'] = $enabled;
    $state['map'] = null;
}

function getSystemSetting($key, $default = '') {
    $key = (string) $key;
    try {
        $state = &_systemSettingsCacheState();
        if ($state['enabled']) {
            if ($state['map'] === null) {
                $stmt = getDB()->query('SELECT setting_key, setting_value FROM sys_settings');
                $state['map'] = $stmt ? ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) ?: []) : [];
            }
            if (array_key_exists($key, $state['map'])) {
                $val = $state['map'][$key];
                return ($val !== null && $val !== '') ? $val : $default;
            }
            return $default;
        }
        $db = getDB();
        $stmt = $db->prepare("SELECT setting_value FROM sys_settings WHERE setting_key = ? LIMIT 1");
        $stmt->execute([$key]);
        $val = $stmt->fetchColumn();
        return ($val !== false && $val !== null && $val !== '') ? $val : $default;
    } catch (Exception $e) {
        return $default;
    }
}

function setSystemSetting(string $key, string $value): void {
    try {
        $db = getDB();
        $stmt = $db->prepare("INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $stmt->execute([$key, $value]);
        $state = &_systemSettingsCacheState();
        if ($state['enabled'] && $state['map'] !== null) {
            $state['map'][$key] = $value;
        }
        if (($key === 'date_format' || $key === 'time_format') && function_exists('resetDateTimeFormatCache')) {
            resetDateTimeFormatCache();
        }
    } catch (\Throwable $e) {
        error_log("setSystemSetting failed for {$key}: " . $e->getMessage());
    }
}

require_once __DIR__ . '/src/datetime_format.php';

/**
 * Injects the custom main colours (--primary/--secondary) set on the Brand &
 * Appearance page (src/brand_settings.php). A bare `:root` selector is used —
 * it has the SAME specificity (0,1,0) as both `:root,[data-theme="dark"]` and
 * `[data-theme="light"]` in variables.css but loads LATER, so by source order
 * this override wins in both themes (no extra [data-theme] condition needed).
 * Every page that prints the HTML shell (header.php, login.php,
 * force_reset.php, reset_password.php) must call it AFTER the variables.css link.
 */
function renderBrandColorOverrideCSS() {
    $primary = getSystemSetting('brand_color_primary', '');
    $secondary = getSystemSetting('brand_color_secondary', '');
    if ($primary === '' && $secondary === '') return;
    echo '<style>:root{';
    if ($primary !== '') echo '--primary:' . htmlspecialchars($primary) . ';';
    if ($secondary !== '') echo '--secondary:' . htmlspecialchars($secondary) . ';';
    echo '}</style>' . "\n";
}

// Prompt language code -> its name in that language (same in every UI
// language). A code not listed here (a new package) is shown as the raw code.
const LANGUAGE_LABELS = [
    'en' => 'English (en)',
    'en_US' => 'English - US (en_US)',
    'en_AU' => 'English - Australia (en_AU)',
    'en_GB' => 'English - UK (en_GB)',
    'en_NZ' => 'English - New Zealand (en_NZ)',
    'tr' => 'Türkçe (tr)',
    'es' => 'Español (es)',
    'fr' => 'Français (fr)',
    'de' => 'Deutsch (de)',
    'it' => 'Italiano (it)',
    'ja' => '日本語 (ja)',
    'ru' => 'Русский (ru)',
    'sv' => 'Svenska (sv)',
    'pt' => 'Português (pt)',
    'pt_BR' => 'Português - Brasil (pt_BR)',
    'zh' => '简体中文 (zh)',
];

/**
 * Scans the Asterisk sound language folders really installed on the server
 * (/var/lib/asterisk/sounds/<code>). 'custom' (custom Turkish prompts) and
 * 'phonetic' (phonetic alphabet, not a real language) are excluded.
 * This list feeds the language dropdowns (PBX Settings / Inbound Route / IVR /
 * Queue) — a newly installed language pack becomes selectable automatically,
 * without touching the code.
 */
function getAvailableLanguages() {
    // Asterisk plays prompts from /usr/share/asterisk/sounds/<lang> (Debian's
    // English set lives only there); AiPBX's own and downloaded packs are in
    // /var/lib/asterisk/sounds/<lang> and linked into it. Only language-code
    // names count (en, tr, en_GB) — not custom/recordings/en_US_f_Allison.
    $langs = [];
    foreach (['/usr/share/asterisk/sounds', dirname(SOUNDS_CUSTOM_DIR)] as $base) {
        foreach (glob($base . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $code = basename($dir);
            // a link left for a language whose files were never installed does not count
            if (preg_match('/^[a-z]{2}(_[A-Z]{2})?$/', $code) && glob($dir . '/*')) {
                $langs[$code] = true;
            }
        }
    }
    $langs = array_keys($langs);
    sort($langs);
    return $langs;
}

/**
 * Looks up the account a sign-in name refers to. The name may be a username,
 * an extension, or a non-empty e-mail address; username and extension matches
 * take priority over e-mail. A device-only extension (is_device) is no account:
 * it cannot sign in.
 */
function findLoginUser(string $login, string $columns): array|false
{
    if ($login === '') {
        return false;
    }
    $stmt = getDB()->prepare("SELECT {$columns} FROM sys_users WHERE (username = ? OR extension = ? OR (email IS NOT NULL AND email != '' AND LOWER(email) = LOWER(?))) AND is_device = 0 ORDER BY (username = ?) DESC, (extension = ?) DESC, id ASC LIMIT 1");
    $stmt->execute([$login, $login, $login, $login, $login]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

/**
 * Checks a sign-in password. The exact input is tried first, then the
 * trimmed form: self-service password changes store the password as typed,
 * while admin resets used to trim it, and logins used to trim always — so a
 * password with leading/trailing spaces could never sign in.
 */
function verifyLoginPassword(string $input, string $hash): bool
{
    if (password_verify($input, $hash)) {
        return true;
    }
    $trimmed = trim($input);
    return $trimmed !== $input && password_verify($trimmed, $hash);
}

// Rate Limiting & Brute Force Tracker
/**
 * Resolves the client IP address. When reverse proxy support is enabled and the
 * immediate connection (REMOTE_ADDR) is in the trusted proxies list, X-Forwarded-For
 * or X-Real-IP headers are inspected via the L0 ProxyTrust primitive.
 */
function getClientIP(): string {
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
    $enabled = getSystemSetting('proxy_enabled', '0') === '1';
    $trusted = (string)getSystemSetting('proxy_trusted_proxies', ProxyTrust::DEFAULT_TRUSTED_PROXIES);
    return ProxyTrust::resolveClientIp($remote, $_SERVER, $enabled, $trusted);
}

/**
 * Checks if the incoming request is over HTTPS (directly or via a trusted reverse proxy).
 */
function isHttpsRequest(): bool {
    $enabled = getSystemSetting('proxy_enabled', '0') === '1';
    $trusted = (string)getSystemSetting('proxy_trusted_proxies', ProxyTrust::DEFAULT_TRUSTED_PROXIES);
    return ProxyTrust::isHttps($_SERVER, $enabled, $trusted);
}

function normalizeLoginThrottleKey($username): string {
    return mb_substr(trim((string) $username), 0, 100, 'UTF-8');
}

/**
 * Keys of the sign-in flows without a username (QR, passkey, SSO recovery, Google on the app):
 * only the per-IP limit applies to them. Counting them as a username let anyone lock every
 * user's QR or passkey sign-in, from a few addresses, by typing the key as a username.
 */
const LOGIN_FLOW_THROTTLE_KEYS = ['qr_login', 'passkey_login', 'sso_recovery', 'google_mobile', 'google_nonce'];

/**
 * What the per-account limit counts for a typed login: the text itself plus the username,
 * extension and e-mail of the account it resolves to (findLoginUser()), so that trying the
 * three aliases adds up on one counter instead of three.
 *
 * @return list<string>
 */
function loginThrottleAliases(string $normUser): array
{
    $aliases = [$normUser];
    try {
        $u = findLoginUser($normUser, 'username, extension, email');
        if (is_array($u)) {
            foreach (['username', 'extension', 'email'] as $col) {
                $alias = normalizeLoginThrottleKey($u[$col] ?? '');
                if ($alias !== '') {
                    $aliases[] = $alias;
                }
            }
        }
    } catch (\Throwable $e) {
        // No users table yet (installer): the typed text alone.
    }
    return array_values(array_unique($aliases));
}

function checkBruteForceLockout($ip, $username) {
    $db = getDB();
    $normUser = normalizeLoginThrottleKey($username);

    // Per-IP lockout: catches classic brute force from one source; the
    // threshold can stay low because it only affects that IP.
    $stmt = $db->prepare("SELECT COUNT(*) FROM sys_login_logs WHERE ip_address = ? AND status = 'FAILED' AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
    $stmt->execute([$ip]);
    if ($stmt->fetchColumn() >= 5) return true;

    // Per-username lockout: exists to catch a distributed attack from many
    // IPs, but since it is COMPLETELY independent of the IP, a low threshold
    // (like 5) would let anyone lock a known username PERMANENTLY at will with
    // 5 wrong attempts in a row, without any authentication (the same risk
    // applies to a shared IP behind a campus NAT) — so a much higher threshold
    // is used (found in the 2026-08-21 audit).
    if ($normUser === '' || in_array(mb_strtolower($normUser, 'UTF-8'), LOGIN_FLOW_THROTTLE_KEYS, true)) {
        return false;
    }
    $aliases = loginThrottleAliases($normUser);
    $in = implode(',', array_fill(0, count($aliases), '?'));
    $stmt = $db->prepare("SELECT COUNT(*) FROM sys_login_logs WHERE username IN ({$in}) AND status = 'FAILED' AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
    $stmt->execute($aliases);
    if ($stmt->fetchColumn() < 20) {
        return false;
    }
    // Failures from elsewhere do not lock the account out of a place it signed in from in the
    // last 30 days (that address keeps its own limit of 5 above): an attacker can no longer keep
    // a known user, an administrator included, out of the PBX indefinitely.
    $stmt = $db->prepare("SELECT 1 FROM sys_login_logs WHERE ip_address = ? AND status = 'SUCCESS' AND username IN ({$in}) AND created_at > DATE_SUB(NOW(), INTERVAL 30 DAY) LIMIT 1");
    $stmt->execute(array_merge([$ip], $aliases));
    return $stmt->fetchColumn() === false;
}

function logLoginAttempt($ip, $username, $status) {
    $db = getDB();
    $normUser = normalizeLoginThrottleKey($username);
    if ($status === 'SUCCESS') {
        PortalHooks::emit('auth.before_login_success', [
            'ip' => (string) $ip,
            'username' => $normUser,
        ]);
    }
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $stmt = $db->prepare("INSERT INTO sys_login_logs (ip_address, username, status, user_agent) VALUES (?, ?, ?, ?)");
    $stmt->execute([$ip, $normUser, $status, $ua]);
    
    // Log failures to Fail2ban logfile
    if ($status === 'FAILED') {
        // $username comes from $_POST and is only trim()med — if it contains
        // \r\n, fake extra lines could be injected into the log file
        // (misleading fail2ban/analysis tools), so it is cleaned before being
        // written to the log line.
        $safe_username = preg_replace('/[\r\n]+/', ' ', $normUser);
        // The timestamp is written with its timezone offset: the portal
        // TIMEZONE and the server's system timezone may differ, and fail2ban
        // would take an offset-less time for system time and ignore the lines
        // as being "in the future". Only this file is writable by www-data;
        // its parent stays root-owned (/etc/fail2ban watches this file).
        $log_line = sprintf("%s - [%s] FAILED_LOGIN user=%s\n", $ip, date(DATE_ATOM), $safe_username);
        @file_put_contents('/var/log/aipbx/web_login_failures.log', $log_line, FILE_APPEND);
        PortalHooks::emit('auth.login_failed', [
            'ip' => (string) $ip,
            'username' => (string) $safe_username,
            'user_agent' => (string) $ua,
        ]);
    }
}

// Unified Notification Helper Functions for Session-based Flash Alerts
function notify($message, $type = 'info') {
    if (PHP_SAPI !== 'cli' && !defined('AIPBX_NO_SESSION') && session_status() === PHP_SESSION_NONE) {
        @session_start();
    }
    if (!isset($_SESSION['sys_notifications']) || !is_array($_SESSION['sys_notifications'])) {
        $_SESSION['sys_notifications'] = [];
    }
    $_SESSION['sys_notifications'][] = [
        'message' => $message,
        'type' => $type,
        'timestamp' => time()
    ];
}

function getFlashNotifications() {
    if (PHP_SAPI !== 'cli' && !defined('AIPBX_NO_SESSION') && session_status() === PHP_SESSION_NONE) {
        @session_start();
    }
    $list = $_SESSION['sys_notifications'] ?? [];
    unset($_SESSION['sys_notifications']);
    return $list;
}

/**
 * Convert Turkish and UTF-8 characters to clean 7-bit ASCII representation
 * for Asterisk configuration files and CLI commands.
 */
/**
 * Cache-friendly asset (CSS/JS) URL: ?v=<mtime> changes only when the file
 * does. Templates used to use ?v=time() — the version changed on every
 * request, so the browser could NEVER cache the CSS/JS files and downloaded
 * them again on every page.
 */
function asset(string $path): string {
    static $cache = [];
    if (!isset($cache[$path])) {
        $file = __DIR__ . '/' . ltrim($path, '/');
        $cache[$path] = $path . (is_file($file) ? '?v=' . filemtime($file) : '');
    }
    return $cache[$path];
}

/** Queue recording formats (MixMonitor file extension); written into the dialplan. */
const QUEUE_RECORD_FORMATS = ['wav', 'wav49', 'gsm', 'ulaw', 'alaw', 'sln', 'g722'];

/**
 * A PHP value as a JavaScript string literal for an inline handler
 * (onclick="f(<?php echo jsArg($v); ?>)"). htmlspecialchars() alone is not
 * enough there: the browser turns &#039; back into ' before the script runs,
 * so a quote in the value ended the string (a caller number or a title could
 * run script; a translation with an apostrophe broke the dialog).
 */
function jsArg($value): string {
    $val = (is_array($value) || is_object($value)) ? $value : (string) $value;
    $json = json_encode($val, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    return htmlspecialchars($json === false ? '""' : $json, ENT_QUOTES, 'UTF-8');
}

/**
 * A PHP value as JavaScript inside a <script> block. Not jsArg(): nothing decodes HTML
 * entities there, so the code read &quot;text&quot; and the whole block failed to run.
 */
function jsValue($value): string {
    $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    return $json === false ? '""' : $json;
}

function toCleanAscii($str) {
    if ($str === null || $str === '') return '';

    static $map = [
        'ç' => 'c', 'Ç' => 'C', 'ğ' => 'g', 'Ğ' => 'G', 'ı' => 'i', 'İ' => 'I',
        'ö' => 'o', 'Ö' => 'O', 'ş' => 's', 'Ş' => 'S', 'ü' => 'u', 'Ü' => 'U',
        'ä' => 'a', 'Ä' => 'A', 'á' => 'a', 'Á' => 'A', 'à' => 'a', 'À' => 'A',
        'â' => 'a', 'Â' => 'A', 'ã' => 'a', 'Ã' => 'A', 'å' => 'a', 'Å' => 'A',
        'ą' => 'a', 'Ą' => 'A', 'ć' => 'c', 'Ć' => 'C', 'č' => 'c', 'Č' => 'C',
        'é' => 'e', 'É' => 'E', 'è' => 'e', 'È' => 'E', 'ê' => 'e', 'Ê' => 'E',
        'ë' => 'e', 'Ë' => 'E', 'ę' => 'e', 'Ę' => 'E', 'ě' => 'e', 'Ě' => 'E',
        'í' => 'i', 'Í' => 'I', 'ì' => 'i', 'Ì' => 'I', 'î' => 'i', 'Î' => 'I',
        'ï' => 'i', 'Ï' => 'I', 'ł' => 'l', 'Ł' => 'L', 'ñ' => 'n', 'Ñ' => 'N',
        'ń' => 'n', 'Ń' => 'N', 'ó' => 'o', 'Ó' => 'O', 'ò' => 'o', 'Ò' => 'O',
        'ô' => 'o', 'Ô' => 'O', 'õ' => 'o', 'Õ' => 'O', 'ő' => 'o', 'Ő' => 'O',
        'ř' => 'r', 'Ř' => 'R', 'ś' => 's', 'Ś' => 'S', 'š' => 's', 'Š' => 'S',
        'ß' => 'ss', 'ú' => 'u', 'Ú' => 'U', 'ù' => 'u', 'Ù' => 'U', 'û' => 'u',
        'Û' => 'U', 'ů' => 'u', 'Ů' => 'U', 'ű' => 'u', 'Ű' => 'U', 'ý' => 'y',
        'Ý' => 'Y', 'ÿ' => 'y', 'Ÿ' => 'Y', 'ź' => 'z', 'Ź' => 'Z', 'ż' => 'z',
        'Ż' => 'Z', 'ž' => 'z', 'Ž' => 'Z',
    ];

    $str = strtr((string)$str, $map);
    $str = preg_replace('/[^\x20-\x7E]/', '', $str);

    return trim($str);
}

/** The one password rule for every path (self-service, admin, API, import, fax users). */
function passwordTooShort(string $password): bool {
    return mb_strlen($password) < 8;
}

/**
 * A value for an Asterisk .conf file: one line, and `;` escaped, or Asterisk
 * reads the rest as a comment (password `Sip;Pass` became `Sip`). Letters are
 * left alone: a password must reach Asterisk as the phone sends it.
 */
function confValue($str): string {
    $clean = (string) preg_replace('/[\x00-\x1F\x7F]/', '', trim((string) $str));
    return str_replace(';', '\\;', $clean);
}

/**
 * Free text (a name, a title, a fax header) written into the dialplan. Only
 * letters, digits, space and . _ + - stay: `${...}` in a name ran as dialplan
 * (SHELL()), and `;` `,` `)` cut the line. Not for config values: those keep
 * toCleanAscii().
 */
function dialplanText($str): string {
    return trim((string) preg_replace('/[^A-Za-z0-9 ._+-]/', '', toCleanAscii($str)));
}

/**
 * Whitelist a routing destination type (inbound route / IVR / time condition
 * destination type) against the fixed set buildDestinationLines() understands.
 * Anything else is interpolated raw into generated Asterisk dialplan
 * NoOp/comment lines by the sync layer, so an unvalidated value here is a
 * config-injection vector.
 */
function sanitizeDestType($type) {
    $valid = ['queue', 'ivr', 'ivr_data', 'time_condition', 'extension', 'fax', 'announcement', 'hangup', 'ring_group', 'conference', 'paging', 'voicemail', 'voicemail_blast', 'outbound_route', 'ai_app', 'builtin_ai_agent', 'call_modifier'];
    $type = trim((string)$type);
    if (in_array($type, $valid, true)) {
        return $type;
    }
    if (preg_match('/^[a-z][a-z0-9_]{1,31}$/D', $type) === 1) {
        try {
            if (!class_exists('\PBX\Destinations\DestinationRegistry', false)) {
                $regFile = __DIR__ . '/modules/destinations/DestinationRegistry.php';
                if (is_file($regFile)) {
                    require_once $regFile;
                }
            }
            if (class_exists('\PBX\Destinations\DestinationRegistry', false)
                && \PBX\Destinations\DestinationRegistry::getModule($type) !== null) {
                return $type;
            }
        } catch (\Throwable $e) {
            // Fail closed to hangup if registry cannot initialize.
        }
    }
    return 'hangup';
}

/**
 * Multi-language (i18n) system of the web interface. This is a layer
 * COMPLETELY SEPARATE from Asterisk's SPOKEN prompt language
 * (pbx_dids/pbx_ivrs/pbx_queues.language, getAvailableLanguages()) — one
 * controls the audio in a phone call, this one the texts in the web panel.
 */
const UI_LANGUAGES = [
    'en' => 'English', 'tr' => 'Türkçe', 'az' => 'Azərbaycan dili', 'bg' => 'Български', 'cs' => 'Čeština',
    'da' => 'Dansk', 'de' => 'Deutsch', 'el' => 'Ελληνικά', 'es' => 'Español', 'fi' => 'Suomi', 'fr' => 'Français',
    'hr' => 'Hrvatski', 'hu' => 'Magyar', 'it' => 'Italiano', 'nb' => 'Norsk bokmål', 'nl' => 'Nederlands',
    'pl' => 'Polski', 'pt' => 'Português', 'ro' => 'Română', 'ru' => 'Русский', 'sr' => 'Srpski', 'sv' => 'Svenska',
    'uk' => 'Українська', 'zh' => '简体中文',
];

/** Phone or tablet browser (sign-in page layout, app download button). */
function isMobileUserAgent(): bool {
    return (bool) preg_match('/(android|iphone|ipad|ipod|mobile|phone|silk|blackberry|opera mini|windows phone)/i', $_SERVER['HTTP_USER_AGENT'] ?? '');
}

// The Android app on Google Play (login page, My Phone, mobile sign-in links).
const ANDROID_PLAY_URL = 'https://play.google.com/store/apps/details?id=com.mhrgl.AiPBX';
// Language of a visitor with no preference yet (login page, new users).
const DEFAULT_UI_LANGUAGE = 'en';

function getUserLanguage() {
    // Session-less requests (the mobile API) set the language of the request.
    if (isset($GLOBALS['AIPBX_REQUEST_LANGUAGE'], UI_LANGUAGES[$GLOBALS['AIPBX_REQUEST_LANGUAGE']])) {
        return $GLOBALS['AIPBX_REQUEST_LANGUAGE'];
    }
    if (isset($_SESSION['ui_language']) && isset(UI_LANGUAGES[$_SESSION['ui_language']])) {
        return $_SESSION['ui_language'];
    }
    if (isset($_COOKIE['aipbx_lang']) && isset(UI_LANGUAGES[$_COOKIE['aipbx_lang']])) {
        return $_COOKIE['aipbx_lang'];
    }
    static $sysDefault = null;
    if ($sysDefault === null) {
        $sysDefault = DEFAULT_UI_LANGUAGE;
        if (function_exists('getSystemSetting')) {
            try {
                $raw = strtolower(trim((string) getSystemSetting('system_default_language', '')));
                if ($raw !== '') {
                    $code = substr($raw, 0, 2);
                    if (isset(UI_LANGUAGES[$raw])) {
                        $sysDefault = $raw;
                    } elseif (isset(UI_LANGUAGES[$code])) {
                        $sysDefault = $code;
                    }
                }
            } catch (\Throwable $e) {
                // DB may not be ready in early CLI/test bootstrap; keep DEFAULT_UI_LANGUAGE.
            }
        }
    }
    return $sysDefault;
}

/**
 * Register a plugin's `lang/` directory containing per-language JSON maps
 * (`lang/<code>.json`, flat `string => string` objects). Never executes PHP
 * from plugin directories and never overrides core portal translations.
 */
function registerPluginLangDir(string $slug, string $dir): void {
    if (!preg_match('/^[a-z0-9][a-z0-9-]{1,48}$/', $slug)) {
        return;
    }
    if (!is_dir($dir) || is_link($dir)) {
        return;
    }
    $GLOBALS['AIPBX_PLUGIN_LANG_DIRS'][$slug] = rtrim($dir, '/');
}

/**
 * Load one plugin's translations for `$lang` from `<dir>/<lang>.json` (cached).
 *
 * @return array<string, string>
 */
function pluginLangStrings(string $slug, string $lang): array {
    static $cache = [];
    if (!preg_match('/^[a-z0-9][a-z0-9-]{1,48}$/', $slug) || !isset(UI_LANGUAGES[$lang])) {
        return [];
    }
    $dir = $GLOBALS['AIPBX_PLUGIN_LANG_DIRS'][$slug] ?? null;
    if (!is_string($dir) || $dir === '') {
        return [];
    }
    $cacheKey = $slug . "\0" . $dir . "\0" . $lang;
    if (array_key_exists($cacheKey, $cache)) {
        return $cache[$cacheKey];
    }
    $file = $dir . '/' . $lang . '.json';
    if (!is_file($file) || is_link($file) || (int) @filesize($file) > 262144) {
        return $cache[$cacheKey] = [];
    }
    $raw = @file_get_contents($file);
    if (!is_string($raw) || $raw === '') {
        return $cache[$cacheKey] = [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return $cache[$cacheKey] = [];
    }
    $clean = [];
    foreach ($decoded as $k => $v) {
        if (is_string($k) && $k !== '' && is_string($v)) {
            $clean[$k] = $v;
        }
    }
    return $cache[$cacheKey] = $clean;
}

/**
 * Translate a plugin-owned key from `<plugin>/lang/<lang>.json` with fallback
 * to `<plugin>/lang/en.json` and then `$default ?? $key`.
 */
function pt(string $slug, string $key, ?string $default = null): string {
    $lang = getUserLanguage();
    $active = pluginLangStrings($slug, $lang);
    if (isset($active[$key]) && $active[$key] !== '') {
        return $active[$key];
    }
    if ($lang !== 'en') {
        $en = pluginLangStrings($slug, 'en');
        if (isset($en[$key]) && $en[$key] !== '') {
            return $en[$key];
        }
    }
    return $default ?? $key;
}

/**
 * Returns the translation key in the active language. When no translation is
 * found (a missing key or a page never translated) the key itself (or the
 * given $default) is shown instead of silently showing nothing — missing
 * translations stay visible.
 */
function t($key, $default = null) {
    $lang = getUserLanguage();
    // A language that is not (yet) fully translated shows English for the
    // missing keys instead of the raw key. Core portal strings always take
    // precedence over registered plugin translations.
    $core = langStrings($lang);
    if (isset($core[$key])) {
        return $core[$key];
    }
    $pluginDirs = $GLOBALS['AIPBX_PLUGIN_LANG_DIRS'] ?? [];
    if (is_string($key) && is_array($pluginDirs) && $pluginDirs !== [] && ($dot = strpos($key, '.')) !== false) {
        $prefix = substr($key, 0, $dot);
        $matchedSlug = isset($pluginDirs[$prefix]) ? $prefix : null;
        if ($matchedSlug === null) {
            $hyphenated = str_replace('_', '-', $prefix);
            if (isset($pluginDirs[$hyphenated])) {
                $matchedSlug = $hyphenated;
            }
        }
        if ($matchedSlug !== null) {
            $pActive = pluginLangStrings($matchedSlug, $lang);
            $subKey = substr($key, $dot + 1);
            if (isset($pActive[$key]) && $pActive[$key] !== '') {
                return $pActive[$key];
            }
            if (isset($pActive[$subKey]) && $pActive[$subKey] !== '') {
                return $pActive[$subKey];
            }
            $coreEn = langStrings('en');
            if (isset($coreEn[$key])) {
                return $coreEn[$key];
            }
            if ($lang !== 'en') {
                $pEn = pluginLangStrings($matchedSlug, 'en');
                if (isset($pEn[$key]) && $pEn[$key] !== '') {
                    return $pEn[$key];
                }
                if (isset($pEn[$subKey]) && $pEn[$subKey] !== '') {
                    return $pEn[$subKey];
                }
            }
            return $default ?? $key;
        }
    }
    return langStrings('en')[$key] ?? ($default ?? $key);
}

/** The translations of one interface language (lang/<code>.php), loaded once. */
function langStrings(string $lang): array {
    static $cache = [];
    if (!isset($cache[$lang])) {
        $file = __DIR__ . '/lang/' . $lang . '.php';
        $cache[$lang] = is_file($file) ? require $file : [];
    }
    return $cache[$lang];
}


/**
 * Built-in roles (seed.sql, is_system = 1) are shown in the interface
 * language: their name/description come from roles.system.<key>[_desc].
 * Roles an admin creates keep the name typed for them.
 */
const SYSTEM_ROLE_KEYS = ['admin', 'read_only_admin', 'cc_agent', 'fax_user', 'cc_manager', 'user'];

function localizeRole(array $row): array {
    $key = $row['role_key'] ?? ($row['role'] ?? null);
    if ($key === null || !in_array($key, SYSTEM_ROLE_KEYS, true)) {
        return $row;
    }
    if (array_key_exists('role_name', $row)) {
        $row['role_name'] = t('roles.system.' . $key, (string) $row['role_name']);
    }
    if (array_key_exists('description', $row)) {
        $row['description'] = t('roles.system.' . $key . '_desc', (string) $row['description']);
    }
    return $row;
}

function localizeRoles(array $rows): array {
    return array_map('localizeRole', $rows);
}

/**
 * Translations for the page scripts: every "js.*" key of the active language
 * as window.I18N, and window.__(key, ...args) filling %s placeholders in order.
 * Printed in the <head> of every layout (app and auth pages), before any
 * page script runs.
 */
function jsI18nScript(): string {
    static $lang = [];
    $code = getUserLanguage();
    if (!isset($lang[$code])) {
        // English underneath, so keys a language lacks still show readable text.
        $all = array_merge(langStrings('en'), langStrings($code));
        $lang[$code] = array_filter($all, fn($k) => str_starts_with($k, 'js.'), ARRAY_FILTER_USE_KEY);
    }
    return '<script>window.I18N = ' . json_encode((object) $lang[$code], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . ';'
        . 'window.__ = function (k) { var s = (window.I18N && window.I18N[k]) || k, a = arguments, i = 1;'
        . ' return String(s).replace(/%(?:(\\d+)\\$)?s/g, function (m, n) { var j = n ? +n : i++; return j < a.length ? a[j] : ""; }); };</script>';
}

// Audit log (writeAuditLog) — needed by services called from API endpoints too.
require_once __DIR__ . '/src/audit_log.php';
