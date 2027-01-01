<?php
/**
 * AI PBX smoke test — a one-command "does nothing blow up?" check.
 *
 * Usage: php bin/smoke.php [--only=routes|rbac|api|exports|conventions|lint]
 * Exit code: 0 = clean, 1 = at least one failure.
 *
 * SAFETY: this tool ONLY reads/renders. It never triggers a POST, a service
 * write, config generation or an Asterisk reload. (The one exception is noted
 * where it happens: a GET on api/notices.php prunes resolved notices older
 * than 30 days, exactly as opening the bell does.)
 *
 * NOTE: run as root. The bin/ directory belongs to root and MUST be 755:
 * Asterisk runs the feature-code/fax scripts as the asterisk user through
 * the /usr/local/bin links. Until 2026-09-27 it had been set to 750 by hand
 * and the *60/*72 feature codes silently did nothing.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }

// Repo root (/var/www/html points here on the server; the checkout directory in CI).
define('SMOKE_ROOT', dirname(__DIR__));

$only = null;
// --route=<path>: scans a single route. For debugging, and to shorten the
// window in which the live page stays broken during fault-injection checks.
$onlyRoute = null;
$VALID_ONLY = ['routes', 'rbac', 'api', 'exports', 'conventions', 'lint'];
foreach (array_slice($argv ?? [], 1) as $a) {
    if (strpos($a, '--only=') === 0)  { $only = substr($a, 7); }
    if (strpos($a, '--route=') === 0) { $onlyRoute = substr($a, 8); }
}
if ($only !== null && !in_array($only, $VALID_ONLY, true)) {
    fwrite(STDERR, "Invalid --only value '{$only}'. Expected one of: " . implode(', ', $VALID_ONLY) . "\n");
    exit(2);
}

$GLOBALS['FAILS']  = [];
$GLOBALS['COUNTS'] = [];

function fail(string $group, string $what, string $detail): void
{
    $GLOBALS['FAILS'][] = ['group' => $group, 'what' => $what, 'detail' => $detail];
}

function group_done(string $group, int $n): void
{
    $GLOBALS['COUNTS'][$group] = $n;
}

/**
 * Renders a single route in a subprocess and returns the decoded result.
 */
function render_route(string $path, string $lang, string $role): ?array
{
    $out = tempnam(sys_get_temp_dir(), 'smoke');
    $cmd = 'php ' . escapeshellarg(SMOKE_ROOT . '/bin/_smoke_render.php')
         . ' ' . escapeshellarg($path)
         . ' ' . escapeshellarg($lang)
         . ' ' . escapeshellarg($role)
         . ' ' . escapeshellarg($out) . ' 2>/dev/null';
    $o = [];
    exec($cmd, $o, $ret);
    $raw = is_file($out) ? (string) file_get_contents($out) : '';
    @unlink($out);
    $d = json_decode($raw, true);
    return is_array($d) ? $d : null;
}

/**
 * Calls one api/*.php endpoint in a subprocess and returns the decoded result.
 */
function call_api(string $script, string $role, string $query = ''): ?array
{
    $out = tempnam(sys_get_temp_dir(), 'smokeapi');
    $cmd = 'php ' . escapeshellarg(SMOKE_ROOT . '/bin/_smoke_api.php')
         . ' ' . escapeshellarg($script)
         . ' ' . escapeshellarg($role)
         . ' ' . escapeshellarg($out)
         . ' ' . escapeshellarg($query) . ' 2>/dev/null';
    $o = [];
    exec($cmd, $o, $ret);
    $raw = is_file($out) ? (string) file_get_contents($out) : '';
    @unlink($out);
    $d = json_decode($raw, true);
    return is_array($d) ? $d : null;
}

// ---------------------------------------------------------------- ROTALAR
function check_routes(?string $onlyRoute = null): void
{
    $ROUTES = require SMOKE_ROOT . '/src/routes.php';
    if ($onlyRoute !== null) {
        $ROUTES = isset($ROUTES[$onlyRoute]) ? [$onlyRoute => $ROUTES[$onlyRoute]] : [];
    }

    // Routes that only redirect cannot be rendered (header+exit); out of scope.
    $SKIP = ['/', '/index.php', '/logout'];

    // Routes that LEGITIMATELY redirect without their precondition: producing
    // no page is correct, only "no fatal/PHP error" is checked.
    // /force-reset → goes to /login without $_SESSION['pending_reset_user_id'].
    // /login-2fa   → goes to /login without $_SESSION['pending_2fa_user_id'].
    $REDIRECT_OK = [
        '/force-reset',
        '/login-2fa',
        '/auth/google',
        '/auth/google/callback',
        '/auth/microsoft',
        '/auth/microsoft/callback',
        '/auth/oidc',
        '/auth/oidc/callback',
        '/auth/saml',
        '/auth/saml/acs',
        '/auth/saml/metadata',
        '/auth/saml/sls',
    ];

    // Lower bound for a full page. /reset-password without a token prints a
    // legitimate ~1700-byte form; the threshold sits below that but still
    // catches a really empty/half render.
    $MIN_BYTES = 1000;

    $n = 0;

    foreach ($ROUTES as $path => $route) {
        if (in_array($path, $SKIP, true) || !is_array($route)) { continue; }

        foreach (['tr', 'en'] as $lang) {
            $d = render_route($path, $lang, 'admin');
            $n++;

            if ($d === null) {
                fail('routes', "$path [$lang]", 'the subprocess produced no result');
                continue;
            }
            if (($d['status'] ?? '') === 'skip') { $n--; continue; }
            if (($d['status'] ?? '') === 'fatal') {
                fail('routes', "$path [$lang]", $d['error']);
                continue;
            }

            $html = $d['output'] ?? '';

            // PHP warnings come from the subprocess's set_error_handler, not
            // from the output — the app runs with display_errors=Off, so they
            // never show up in the HTML (see the note in _smoke_render.php).
            foreach (($d['php_errors'] ?? []) as $e) {
                fail('routes', "$path [$lang]", 'PHP error: ' . $e);
            }

            // GHOST ID: an element the JS looks up with getElementById that is
            // NOT on the page. Writing .value to null stops the JS on that
            // line; the rest of the button (opening the modal etc.) never runs
            // and nobody without the console open can see why — a SILENT
            // breakage. It really happened on /sounds on 2026-09-01: the MOH
            // upload button wrote to a missing element, the modal never opened
            // and the upload_moh_file backend was completely dead because of
            // it. Checking one language is enough.
            if ($lang === 'tr') {
                if (isset($d['ghost_ids']) && is_array($d['ghost_ids'])) {
                    foreach ($d['ghost_ids'] as $id) {
                        fail('routes', $path, "ghost id: JS looks for element '{$id}' but the page has none");
                    }
                } else {
                    preg_match_all('/\bid=["\']([^"\']+)["\']/', $html, $mv);
                    $existing = array_flip($mv[1]);
                    preg_match_all('/getElementById\(\s*[\'"]([^\'"]+)[\'"]\s*\)/', $html, $ar);
                    foreach (array_unique($ar[1]) as $id) {
                        if (!isset($existing[$id])) {
                            fail('routes', $path, "ghost id: JS looks for element '{$id}' but the page has none");
                        }
                    }
                }
            }

            if (in_array($path, $REDIRECT_OK, true)) {
                continue; // redirect is legitimate — no size/closing-tag check
            }
            // With sign-in only through the identity provider there is no password to reset:
            // this page goes to /login. Every update on such a system failed here.
            if ($path === '/forgot-password' && ($d['bytes'] ?? 0) === 0) {
                continue;
            }
            if (($d['bytes'] ?? 0) < $MIN_BYTES) {
                fail('routes', "$path [$lang]", 'output is suspiciously short: ' . ($d['bytes'] ?? 0) . ' bytes');
            }
            if (empty($d['closed'])) {
                fail('routes', "$path [$lang]", 'output does not end with </html> (partial render?)');
            }
        }
    }
    group_done('routes', $n);
}

if ($only === null || $only === 'routes') { check_routes($onlyRoute); }

// ------------------------------------------------------------------ RBAC
/**
 * Admin-only routes MUST be blocked for a low-privilege role.
 *
 * Every route is rendered TWICE: as admin (MUST render) and as fax_user
 * (MUST NOT). The admin side is a canary: if it cannot render either, the
 * test passes for nothing, and that is reported separately. Without the
 * canary this check could stay green for the wrong reason (noticed on
 * 2026-09-01).
 *
 * SCOPE NOTE: this check guarantees "a low-privilege role cannot see the
 * admin page"; on its own it cannot isolate the privilege-escalation CIRCUIT
 * BREAKER in auth.php, because on the live DB no role has can_access=1 for
 * these modules anyway (verified) — so the page is closed through the normal
 * permission path too. The circuit breaker itself is tested separately with
 * the isolated test database, where permission rows can be controlled (see
 * tests/unit/RbacTest.php).
 */
function check_rbac(): void
{
    $ADMIN_ONLY = [
        '/roles',
        '/system-users',
        '/firewall',
        '/fail2ban',
        '/certificates',
        '/asterisk-settings',
        '/phones',
        '/phone-keys',
        '/phone-regions',
        '/transports',
        '/ui-kit',
        '/web-widgets',
        '/plugins',
        '/api-keys',
        '/webhooks',
        '/google-integration',
        '/ai-agent',
        '/ai-local',
        '/ai-cloud',
        '/ai-voicemail',
        '/ai-call-analysis',
        '/ai-tts',
        '/ai-knowledge',
        '/file-storage',
        '/mail-settings',
        '/system-update',
        '/backup',
        '/high-availability',
        '/health',
        '/call-quality',
        '/scheduled-tasks',
        '/external-dbs',
        '/directory-sync',
        '/ivr-data-steps',
        '/reverse-proxy',
        '/network-settings',
        '/advanced-config',
        '/inbound-normalization',
        '/network-services',
        '/vpn-server',
        '/vpn-client',
        '/phone-logs',
        '/custom-dialplan',
        '/privacy',
        '/mail-templates',
        '/conferences',
        '/paging',
        '/voicemail-blast',
        '/meetings',
        '/ms-teams',
        '/blacklist',
    ];
    // Dynamically include every index route whose controller enforces requireRole('admin')
    // so newly added admin routes never silently slip outside RBAC smoke coverage.
    $ROUTES = require SMOKE_ROOT . '/src/routes.php';
    foreach ($ROUTES as $path => $r) {
        if (!is_array($r) || ($r['action'] ?? '') !== 'index') {
            continue;
        }
        $ctrlFile = SMOKE_ROOT . '/src/controllers/' . ($r['controller'] ?? '') . '.php';
        if (!is_file($ctrlFile)) {
            continue;
        }
        $ctrlSrc = (string) file_get_contents($ctrlFile);
        if (preg_match('/requireRole\s*\(\s*[\'"]admin[\'"]\s*\)/', $ctrlSrc) === 1
            && !in_array($path, $ADMIN_ONLY, true)) {
            $ADMIN_ONLY[] = $path;
        }
    }
    $n = 0;

    // Told apart purely by size. Measured live (2026-09-01): a blocked request
    // prints the standard denial page → 746 bytes; an allowed render is
    // 50–207 KB. Searching the text for "yetki"/"permission" DOES NOT WORK:
    // /roles and /system-users are permission-matrix pages, their content
    // naturally contains those words and raised false alarms.
    // The separating power of the thresholds was verified live: allowed vs.
    // blocked differ ~67×, the gap is very wide.
    //
    // SIDE FINDING (2026-09-01): EVEN with static::requireRole('admin')
    // removed from the controller the page does not open — a second layer
    // prints 403 (defence in depth). Showing in production that this check
    // "can turn red" would need breaking both layers at once; not done.
    $ALLOWED_MIN    = 10000;
    $BLOCKED_MAX  = 5000;

    foreach ($ADMIN_ONLY as $path) {
        // Canary: admin must be able to see this page. Otherwise the real
        // check below would stay green for no reason.
        $asAdmin = render_route($path, 'tr', 'admin');
        $n++;
        $adminBytes = $asAdmin['bytes'] ?? 0;
        if ($adminBytes < $ALLOWED_MIN) {
            fail('rbac', $path, "CANARY: even admin could not render this page ({$adminBytes} bytes)"
                . ' — this check would have passed meaninglessly');
            continue;
        }

        // The real check: the low-privilege role must not see it.
        $asLow = render_route($path, 'tr', 'fax_user');
        $n++;
        $lowBytes = $asLow['bytes'] ?? 0;
        if ($lowBytes > $BLOCKED_MAX) {
            fail('rbac', $path, "the fax_user role COULD RENDER this admin page ({$lowBytes} bytes,"
                . " admin {$adminBytes} bytes) — permission hole!");
        }
    }
    group_done('rbac', $n);
}

if ($only === null || $only === 'rbac') { check_rbac(); }

// ------------------------------------------------------------ API PERMISSIONS
/**
 * An api/*.php endpoint carries its own permission check; a page cannot prove
 * it for you. api/notices.php is the case: the bell is administrator-only, but
 * the JSON behind it answers to anyone signed in unless the endpoint checks the
 * role itself — and a low-privilege user would then read the administrator
 * notices (trunk failures, disk warnings) straight from the URL.
 *
 * Like check_rbac(), every endpoint is called TWICE: as admin, which MUST
 * answer 200 with a JSON object (the canary — without it the low-role half
 * could pass for the wrong reason), and as fax_user, which MUST answer 403.
 * GET only: no endpoint listed here has a side effect on GET (set a body and
 * REQUEST_METHOD=POST would be needed to reach the writing branches).
 *
 * SCOPE: only endpoints that answer a GET with data. A POST-only endpoint
 * (ai_apps, ai_cloud) answers 403 for a signed-in admin too, because the CSRF
 * token is missing, so a GET cannot tell a missing role check from a CSRF
 * refusal — those are left to the unit tests.
 */
function check_api(): void
{
    // [endpoint, query the page itself sends]
    $ADMIN_ONLY = [
        ['api/notices.php', ''],
        ['api/dashboard_live.php', ''],
        ['api/ai_models.php', 'action=status'],
        ['api/sound_packs.php', 'action=status'],
        ['api/system_update.php', 'action=status'],
        ['api/backup.php', 'action=status'],
        ['api/high_availability.php', 'action=status'],
        ['api/conferences.php', 'action=members&room=1001'],
        ['api/extensions_status.php', ''],
        ['api/pending_sync.php', ''],
        ['api/plugin_service.php', 'slug=pbx-mcp&action=status'],
        ['api/ai_tts.php', 'action=voices'],
        ['api/voicemail.php', 'action=list&ext=9999'],
    ];
    $n = 0;

    foreach ($ADMIN_ONLY as [$script, $query]) {
        $label = $script . ($query !== '' ? '?' . $query : '');
        $asAdmin = call_api($script, 'admin', $query);
        $n++;
        if ($asAdmin === null) {
            fail('api', $label, 'the subprocess produced no result');
            continue;
        }
        if (($asAdmin['status'] ?? '') === 'skip') { $n--; continue; }
        if (($asAdmin['status'] ?? '') === 'fatal') {
            fail('api', $label, 'fatal: ' . $asAdmin['error']);
            continue;
        }
        foreach (($asAdmin['php_errors'] ?? []) as $e) {
            fail('api', $label, 'PHP error: ' . $e);
        }
        // Canary: without a real answer as admin, a 403 for the low role says
        // nothing — the endpoint could be broken for everyone.
        if ((int) ($asAdmin['code'] ?? 0) !== 200 || !is_array($asAdmin['json'] ?? null)) {
            fail('api', $label, 'CANARY: admin got HTTP ' . ($asAdmin['code'] ?? '?')
                . (is_array($asAdmin['json'] ?? null) ? ' (JSON ok)' : ' with a body that is not JSON')
                . ' — the low-role check below would mean nothing');
            continue;
        }

        $asLow = call_api($script, 'fax_user', $query);
        $n++;
        if ($asLow === null) {
            fail('api', $label, 'the subprocess produced no result');
            continue;
        }
        if ((int) ($asLow['code'] ?? 0) !== 403) {
            fail('api', $label, 'the fax_user role got HTTP ' . ($asLow['code'] ?? '?')
                . ' instead of 403 — the endpoint has no permission check');
            continue;
        }
        if (($asLow['json']['success'] ?? null) !== false) {
            fail('api', $label, '403 without the JSON error body: '
                . mb_strcut((string) ($asLow['body'] ?? ''), 0, 200, 'UTF-8'));
        }
    }

    // Non-JSON GET endpoint: admin gets 400/404 (missing file), low-privilege fax_user must get 403.
    $spAdmin = call_api('api/sound_play.php', 'admin', 'file=__smoke_nonexistent');
    $n++;
    if ($spAdmin === null || (int) ($spAdmin['code'] ?? 0) === 403) {
        fail('api', 'api/sound_play.php', 'CANARY: admin got HTTP ' . ($spAdmin['code'] ?? '?'));
    } else {
        $spLow = call_api('api/sound_play.php', 'fax_user', 'file=__smoke_nonexistent');
        $n++;
        if ($spLow === null || (int) ($spLow['code'] ?? 0) !== 403) {
            fail('api', 'api/sound_play.php', 'fax_user got HTTP ' . ($spLow['code'] ?? '?') . ' instead of 403');
        }
    }
    group_done('api', $n);
}

if ($only === null || $only === 'api') { check_api(); }

// ---------------------------------------------------------------- EXPORTS
/**
 * Every page with the PDF/Excel buttons (templates/export_buttons.php) must
 * answer ?export=pdf|xlsx with a real file: the view and the controller are
 * checked against each other, then each export is downloaded.
 */
function check_exports(): void
{
    $views = [];
    foreach (glob(SMOKE_ROOT . '/templates/views/*/index.php') as $f) {
        if (str_contains((string) file_get_contents($f), 'export_buttons.php')) {
            $views[] = basename(dirname($f)) . '/index';
        }
    }
    $ROUTES = require SMOKE_ROOT . '/src/routes.php';
    $n = 0;
    foreach ($views as $view) {
        $route = null;
        foreach ($ROUTES as $path => $r) {
            if (!is_array($r)) continue;
            $src = (string) @file_get_contents(SMOKE_ROOT . '/src/controllers/' . $r['controller'] . '.php');
            if (str_contains($src, "renderPage('{$view}'")) {
                $route = $path;
                if (!str_contains($src, 'ReportExport::send(')) {
                    fail('export', $view, 'the page shows export buttons but ' . $r['controller'] . ' does not handle ?export=');
                    continue 2;
                }
                break;
            }
        }
        if ($route === null) {
            fail('export', $view, 'no route renders this view');
            continue;
        }
        foreach (['pdf' => '%PDF-', 'xlsx' => "PK\x03\x04"] as $format => $magic) {
            $out = tempnam(sys_get_temp_dir(), 'smoke');
            $bin = tempnam(sys_get_temp_dir(), 'smoke');
            $cmd = 'SMOKE_QUERY=' . escapeshellarg('export=' . $format . '&date_range=month') . ' php '
                . escapeshellarg(SMOKE_ROOT . '/bin/_smoke_render.php') . ' ' . escapeshellarg($route) . ' tr admin '
                . escapeshellarg($out) . ' > ' . escapeshellarg($bin) . ' 2>/dev/null';
            exec($cmd);
            $body = (string) file_get_contents($bin);
            $d = json_decode((string) file_get_contents($out), true) ?: [];
            @unlink($out);
            @unlink($bin);
            $n++;
            if (($d['status'] ?? '') === 'fatal') {
                fail('export', "{$route} {$format}", $d['error'] ?? 'fatal');
            } elseif (!str_starts_with($body, $magic)) {
                fail('export', "{$route} {$format}", 'not a ' . $format . ' file (' . strlen($body) . ' bytes)');
            }
            foreach (($d['php_errors'] ?? []) as $e) {
                fail('export', "{$route} {$format}", $e);
            }
        }
    }
    group_done('export', $n);
}
if ($only === null || $only === 'exports') { check_exports(); }

// ----------------------------------------------------------- CONVENTIONS
/**
 * Returns the file WITHOUT comments (string literals are kept).
 *
 * Why: a plain grep took an innocent sentence inside a comment for a rule
 * violation — the "syncAllTimeConditions() already does all of..." note in
 * TimeConditionService raised a false alarm (2026-09-01). Convention rules
 * must check the CODE, not the comments.
 */
function php_code_without_comments(string $file): string
{
    $out = '';
    foreach (token_get_all(file_get_contents($file)) as $tok) {
        if (is_array($tok)) {
            if ($tok[0] === T_COMMENT || $tok[0] === T_DOC_COMMENT) { continue; }
            $out .= $tok[1];
        } else {
            $out .= $tok;
        }
    }
    return $out;
}

/**
 * Grep-based architecture rule checks. Every rule matches a bug that REALLY
 * happened in this project — none of them is theoretical.
 * All rules run on the comment-free source.
 */
function check_conventions(): void
{
    $n = 0;
    $rel = function (string $p): string { return str_replace(SMOKE_ROOT . '/', '', $p); };

    // 00) Functions PHP 8.5 calls deprecated: their warning broke the page test of an update (1.72.1,
    //     curl_close in the plugin catalog). curl_close and curl_share_close have done nothing since 8.0.
    $n++;
    $code = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(SMOKE_ROOT, FilesystemIterator::SKIP_DOTS));
    foreach ($code as $f) {
        $p = (string) $f;
        if (!str_ends_with($p, '.php') || str_contains($p, '/vendor/') || str_contains($p, '/tests/') || str_ends_with($p, 'bin/smoke.php')) {
            continue;
        }
        $src = (string) file_get_contents($p);
        if (preg_match('/\b(curl_close|curl_share_close)\s*\(/', $src, $m) === 1) {
            fail('conventions', $rel($p), "{$m[1]}() is deprecated in PHP 8.5 and does nothing: remove it");
        }
        // @ does not hide a warning from this test: mkdir() on a folder that exists warned on the
        // Plugins page of every update with the catalog on (1.72.6). Ask is_dir() first.
        $prev = '';
        foreach (explode("\n", $src) as $i => $line) {
            if (str_contains($line, '@mkdir(') && !str_contains($line, 'is_dir') && !str_contains($line, 'if (!@mkdir') && !str_contains($prev, 'is_dir')) {
                fail('conventions', $rel($p) . ':' . ($i + 1), '@mkdir() without is_dir(): it warns when the folder exists');
            }
            if (trim($line) !== '') {
                $prev = $line;
            }
        }
    }

    // 0) One way to draw a window and a table (templates/views/ui_kit). These forms came from another
    //    CSS framework and have no styles here, so they looked broken or differed from every other page.
    $n++;
    foreach (glob(SMOKE_ROOT . '/templates/{views/*/,layouts/,}*.php', GLOB_BRACE) ?: [] as $f) {
        if (preg_match('/class="(table(?: [^"]*)?|modal fade[^"]*|modal-backdrop|modal-dialog[^"]*|modal-content|modal-close|btn-close|close)"/', (string) file_get_contents($f), $m) === 1) {
            fail('conventions', $rel($f), "old markup class=\"{$m[1]}\": use the shared one, see /ui-kit");
        }
    }

    // 0b) One page title and one help, written in src/ui_helpers.php. Pages that wrote their own came out
    //     with always-open help, no help button and buttons of different sizes (2026-11-05).
    $n++;
    $noTitle = ['force_reset', 'forgot_password', 'help', 'login', 'mobile_login', 'reset_password'];
    foreach (glob(SMOKE_ROOT . '/templates/views/*/*.php') ?: [] as $f) {
        $src = (string) file_get_contents($f);
        if (preg_match('/class="[^"]*(module-help-box|btn-help)\b/', $src, $m)) {
            fail('conventions', $rel($f), "own {$m[1]}: use uiHelpBoxOpen() / uiHelpButton()");
        }
        if (basename($f) === 'index.php' && !in_array(basename(dirname($f)), $noTitle, true)
            && !str_contains($src, 'uiPageHeader')) {
            fail('conventions', $rel($f), 'no page title: use uiPageHeader()');
        }
        preg_match_all("/uiHelpBoxOpen\\('(\\w+)'/", $src, $boxes);
        foreach ($boxes[1] as $id) {
            if (substr_count($src, "'{$id}'") < 2) {
                fail('conventions', $rel($f), "help box {$id} has no button");
            }
        }
    }

    // 0c) No fixed inline styles in views, shared templates or layouts: that is how every page came to differ.
    //     Allowed: display, which scripts toggle, CSS custom-property declarations (--foo: val), and values PHP computes.
    $n++;
    foreach (glob(SMOKE_ROOT . '/templates/{views/*/,layouts/,}*.php', GLOB_BRACE) ?: [] as $f) {
        if (in_array(basename($f), ['lobby.php', 'try.php'], true) || basename(dirname($f)) === 'ui_kit') {
            continue;
        }
        $html = (string) preg_replace(['/<script\b.*?<\/script>/si', '/<style\b.*?<\/style>/si', '/<\?(php|=).*?\?>/s'], ['', '', '@php@'], (string) file_get_contents($f));
        if (preg_match_all('/<[a-zA-Z][^<>]*?\sstyle="([^"@]*)"/', $html, $m)) {
            foreach ($m[1] as $style) {
                $isCustomPropDecl = preg_match('/^\s*--[\w-]+\s*:/', $style) === 1;
                if (!preg_match('/^\s*(display:\s*[\w-]+;?\s*)?$/', $style) && !str_contains($style, 'url(') && !$isCustomPropDecl) {
                    fail('conventions', $rel($f), "inline style \"{$style}\": use a class, see assets/css/ui/utilities.css");
                }
            }
        }
    }

    // 0h) Tables come from uiTableOpen()/uiTableClose(): 101 hand-written ones had drifted in frame,
    //     font size and borders (2026-11-06).
    $n++;
    foreach (glob(SMOKE_ROOT . '/templates/{views/*/,layouts/,}*.php', GLOB_BRACE) ?: [] as $f) {
        if (basename(dirname($f)) !== 'ui_kit' && preg_match('/<table\b/i', (string) file_get_contents($f))) {
            fail('conventions', $rel($f), 'hand-written <table>: use uiTableOpen() / uiTableClose()');
        }
    }

    // 0i) HTML built in JavaScript follows the same UI Kit as the views: the old table and modal
    //     markup is not allowed in assets/js either. assistant.js built a "table table-sm" with its
    //     own frame until 2026-12-04, invisible to rule 0h, which reads only templates/views.
    //     Proven with a passing and a failing fixture: a temporary assets/js file containing
    //     class="table table-sm" fails this rule, the tree without it passes.
    $n++;
    foreach (glob(SMOKE_ROOT . '/assets/js/*.js') ?: [] as $f) {
        if (preg_match('/\.min\.js$/', basename($f))) { continue; }
        $src = (string) file_get_contents($f);
        if (preg_match('/class=["\']table(?:[ "\'])/', $src)) {
            fail('conventions', $rel($f), 'JS builds old table markup: use the data-table/table-responsive classes of uiTableOpen(), see /ui-kit');
        }
        if (preg_match('/class=["\'](?:modal fade|modal-dialog|modal-content|modal-backdrop|btn-close)["\']/', $src, $m)) {
            fail('conventions', $rel($f), "JS builds old markup {$m[0]}: use the shared modal, see /ui-kit");
        }
        // First-party JavaScript keeps presentation in stylesheets. Runtime
        // changes to individual properties remain available for live UI state.
        if (basename($f) !== 'quill.js'
            && preg_match('/<[^<>\r\n]+\bstyle\s*=\s*["\x27]|\.style\.cssText\s*=/', $src, $m)) {
            fail('conventions', $rel($f), 'inline JS markup styles: use existing UI classes or the owning stylesheet');
        }
    }

    // 0j) Links opening a new tab (target="_blank") must include rel="noopener" or rel="noreferrer"
    //     to prevent reverse-tabnabbing / opener window access (templates + first-party JS).
    $n++;
    $blankTargets = [];
    $tplIt = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(SMOKE_ROOT . '/templates', FilesystemIterator::SKIP_DOTS));
    foreach ($tplIt as $tf) {
        if ($tf->getExtension() === 'php') {
            $blankTargets[] = $tf->getPathname();
        }
    }
    foreach (glob(SMOKE_ROOT . '/assets/js/*.js') ?: [] as $jf) {
        $jb = basename($jf);
        if (!preg_match('/\.min\.js$/', $jb) && $jb !== 'quill.js') {
            $blankTargets[] = $jf;
        }
    }
    if (is_file(SMOKE_ROOT . '/widget.js')) {
        $blankTargets[] = SMOKE_ROOT . '/widget.js';
    }
    foreach ($blankTargets as $f) {
        $raw = (string) file_get_contents($f);
        $scan = str_ends_with($f, '.php') ? (string) preg_replace('/<\?(php|=).*?\?>/s', ' ', $raw) : $raw;
        if (preg_match_all('/<a\b[^>]*\btarget\s*=\s*["\']_blank["\'][^>]*>/i', $scan, $m)) {
            foreach ($m[0] as $tag) {
                if (!preg_match('/\brel\s*=\s*["\'][^"\']*\b(?:noopener|noreferrer)\b[^"\']*["\']/i', $tag)) {
                    fail('conventions', $rel($f), 'target="_blank" link without rel="noopener" or rel="noreferrer"');
                }
            }
        }
    }

    // 0k) Do not duplicate HTML escaping helpers in page scripts (ui_helper.js provides global escapeHtml()).
    $n++;
    foreach (glob(SMOKE_ROOT . '/assets/js/*.js') ?: [] as $f) {
        $base = basename($f);
        if (in_array($base, ['ui_helper.js', 'quill.js'], true) || preg_match('/\.min\.js$/', $base)) {
            continue;
        }
        $src = (string) file_get_contents($f);
        if (preg_match('/\b(?:function\s+(?:escapeHtml|esc)\s*\(|(?:const|let|var)\s+(?:escapeHtml|esc)\s*=)/', $src, $m)) {
            fail('conventions', $rel($f), 'duplicates HTML escape helper "' . trim($m[0]) . '": use global escapeHtml() from ui_helper.js');
        }
    }

    // 0l) Modal footers use uiModalFooter() so button order, spacing and edit permissions stay consistent.
    $n++;
    foreach (glob(SMOKE_ROOT . '/templates/{views/*/,}*.php', GLOB_BRACE) ?: [] as $f) {
        if (basename(dirname($f)) === 'ui_kit') {
            continue;
        }
        if (preg_match('/<div\s+class="modal-footer\b/', (string) file_get_contents($f))) {
            fail('conventions', $rel($f), 'hand-written modal-footer: use uiModalFooter()');
        }
    }

    // 0d) Every <div> a view opens it closes. My Phone closed one too many, which closed the page's
    //     .app-container early and pushed its window and the footer out of it (2026-11-06).
    $n++;
    $divs = static function (string $file): array {
        $html = (string) preg_replace(['/<script\b.*?<\/script>/si', '/<\?(php|=).*?\?>/s'], ['', ''], (string) file_get_contents($file));
        return [preg_match_all('/<div\b/i', $html), preg_match_all('/<\/div\s*>/i', $html)];
    };
    foreach (glob(SMOKE_ROOT . '/templates/views/*/*.php') ?: [] as $f) {
        [$open, $close] = $divs($f);
        if ($open !== $close) {
            fail('conventions', $rel($f), "opens {$open} <div> but closes {$close}");
        }
    }
    // The layout opens the page's frame in app_header.php and closes it in app_footer.php: together even.
    [$ho, $hc] = $divs(SMOKE_ROOT . '/templates/layouts/app_header.php');
    [$fo, $fc] = $divs(SMOKE_ROOT . '/templates/layouts/app_footer.php');
    if ($ho + $fo !== $hc + $fc) {
        fail('conventions', 'templates/layouts/app_header.php + app_footer.php', 'open ' . ($ho + $fo) . ' <div> but close ' . ($hc + $fc));
    }

    // 0e) Every u-* class a template uses exists in a stylesheet: u-grid-3 was used and never defined,
    //     so three columns fell under each other (2026-11-06).
    $n++;
    $css = '';
    foreach (glob(SMOKE_ROOT . '/assets/css/{,*/}*.css', GLOB_BRACE) ?: [] as $c) {
        $css .= (string) file_get_contents($c);
    }
    preg_match_all('/\.(u-[\w-]+)/', $css, $m);
    $defined = array_flip($m[1]);
    foreach (glob(SMOKE_ROOT . '/templates/{views/*/,layouts/,}*.php', GLOB_BRACE) ?: [] as $f) {
        preg_match_all('/class="([^"]*)"/', (string) file_get_contents($f), $m);
        foreach ($m[1] as $classes) {
            foreach (preg_split('/\s+/', $classes) ?: [] as $c) {
                if (preg_match('/^u-[\w-]+$/', $c) && !isset($defined[$c])) {
                    fail('conventions', $rel($f), "class {$c} is in no stylesheet");
                }
            }
        }
    }

    // 0f) Status badges stand by the title, left of uiPageHeaderActions(); after it they landed among
    //     the buttons on four pages (2026-11-06).
    $n++;
    foreach (glob(SMOKE_ROOT . '/templates/views/*/*.php') ?: [] as $f) {
        preg_match_all('/uiPageHeaderActions\(\).*?uiPageHeaderClose\(\)/s', (string) file_get_contents($f), $m);
        foreach ($m[0] as $actions) {
            if (preg_match('/class="badge\b/', $actions)) {
                fail('conventions', $rel($f), 'badge among the header actions: put it before uiPageHeaderActions()');
            }
        }
    }

    // 0g) Every /assets/ file the PHP names exists. Pages written as plain HTML strings (403, blocked,
    //     database down) still asked for components.css after it was split up (2026-11-06).
    $n++;
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(SMOKE_ROOT, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $p = (string) $file;
        if (!str_ends_with($p, '.php') || str_contains($p, '/vendor/') || str_contains($p, '/tests/')) {
            continue;
        }
        preg_match_all('#["\'(](/assets/[\w./-]+\.(?:css|js|png|svg|jpg|ico|woff2?))#', (string) file_get_contents($p), $m);
        foreach (array_unique($m[1]) as $asset) {
            if (!is_file(SMOKE_ROOT . $asset)) {
                fail('conventions', $rel($p), "{$asset} does not exist");
            }
        }
    }

    // 1) The service layer must not call sync directly — that bypasses the
    //    deferred reload ("Apply") system. Incident: PBXHelper::toggleStatus()
    //    had been skipped in the rollout and kept reloading instantly (2026-08-24).
$n++;
    foreach (glob(SMOKE_ROOT . '/src/services/*.php') as $f) {
        $src = php_code_without_comments($f);
        if (preg_match('/(?<![\w:>$])(syncAll[A-Za-z]+|sync[A-Za-z]+Dialplan|syncEverything)\s*\(/', $src, $m)) {
            fail('conventions', $rel($f),
                "calls {$m[1]}() directly — use markPendingSync()");
        }
    }

    // 2) Code that writes outside the repo must use FileHelper: atomic write +
    //    the ownership trap. Incident: Fail2banService SILENTLY failed to write
    //    with a plain file_put_contents while the user saw "success" (2026-08-31).
    $n++;
    foreach (array_merge(glob(SMOKE_ROOT . '/src/services/*.php'),
                         glob(SMOKE_ROOT . '/src/sync/*.php')) as $f) {
        $src = php_code_without_comments($f);
        if (preg_match('/file_put_contents\s*\(\s*[^,)]*(\/etc\/|OVERRIDE_FILE|ASTERISK_PBX_DIR)/', $src)) {
            fail('conventions', $rel($f),
                'writes outside the repo with a plain file_put_contents — use FileHelper::writeFile()');
        }
    }

    // 3) Generated file headers must not carry the old corporate brand.
    //    Incident: the de-branding had skipped the generators; the live files
    //    were fixed by hand but would revert on the first sync (2026-09-01).
    $n++;
    foreach (array_merge(glob(SMOKE_ROOT . '/src/sync/*.php'),
                         glob(SMOKE_ROOT . '/src/services/*.php')) as $f) {
        $src = php_code_without_comments($f);
        if (preg_match('/(KB[UÜ] Portal|Karab[uü]k)/u', $src, $m)) {
            fail('conventions', $rel($f), "old brand reference in generated output: '{$m[1]}'");
        }
    }

    // 4) Every controller must call an access check.
    //    EXCEPTION: the authentication flow itself needs NO session — the
    //    login, logout and password reset pages are anonymous by nature, so
    //    looking for an access check there would be wrong.
    $ANONYMOUS_CONTROLLERS = [
        'LoginController.php',
        'TwoFactorLoginController.php',
        'LogoutController.php',
        'ForceResetController.php',
        'ResetPasswordController.php',
        'ForgotPasswordController.php',
        'MobileLoginController.php',
        'GoogleAuthController.php',
        'MicrosoftAuthController.php',
        'OidcAuthController.php',
        'SamlAuthController.php',
        // Desk phones fetch their configuration without a session; the token,
        // allowed networks and rate limit guard it (PhoneProvisionService).
        'ProvisionController.php',
        // Websites call the widget API without a session; the allowed
        // websites, one-time tokens and limits guard it (WebWidgetService).
        'WidgetApiController.php',
        // REST API v1 authenticates stateless Bearer tokens (apbx_...), IP
        // allowlists, rate limits and scopes via ApiRequestContext::authenticate().
        'ApiV1Controller.php',
        // Video meeting lobby (/meet/{token}) allows external anonymous guests
        // to join video conferences without registration.
        'MeetingLobbyController.php',
    ];
    $n++;
    foreach (glob(SMOKE_ROOT . '/src/controllers/*.php') as $f) {
        if (in_array(basename($f), $ANONYMOUS_CONTROLLERS, true)) { continue; }
        $src = php_code_without_comments($f);
        if (!preg_match('/(requireRole|requireLogin|requireApiLogin)\s*\(/', $src)) {
            fail('conventions', $rel($f), 'calls no permission check');
        }
    }

    // 5) Every action file under api/cc_actions must carry the dispatcher
    //    guard, otherwise it can be called directly.
    $n++;
    foreach (glob(SMOKE_ROOT . '/api/cc_actions/*.php') as $f) {
        if (strpos(file_get_contents($f), 'CC_DISPATCH_ACTIVE') === false) {
            fail('conventions', $rel($f), 'no CC_DISPATCH_ACTIVE guard — can be called directly');
        }
    }

    // 6) The INTERNAL_NUMBER_SOURCES manifest must match the schema.
    //    If a row is added to the manifest and the migration is forgotten,
    //    internalNumberEntries() fails in production with "Unknown column" —
    //    five pages stop opening at once.
    $n++;
    require_once SMOKE_ROOT . '/src/internal_numbers.php';
    $sdb = getDB();
    foreach (INTERNAL_NUMBER_SOURCES as $key => $src) {
        try {
            $columns = $sdb->query("DESCRIBE `{$src['table']}`")->fetchAll(PDO::FETCH_COLUMN);
        } catch (\Throwable $e) {
            fail('conventions', "internal_numbers: {$src['table']}", 'cannot read table: ' . $e->getMessage());
            continue;
        }
        foreach (['internal_number' => 'internal_number', 'label_col' => $src['label_col'], 'dest_col' => $src['dest_col']] as $label => $column) {
            if (!in_array($column, $columns, true)) {
                fail('conventions', "internal_numbers[{$key}]",
                     "{$src['table']}.{$column} missing ({$label}) — manifest does not match the schema");
            }
        }
    }

    // 7) Files under api/ must not write dirname(__DIR__, 2) . '/sync/...'.
    //    There is NO /var/www/html/sync/ directory (the real path is src/sync/);
    //    that broken require_once throws a catchable Error and the catch blocks
    //    swallow it silently. Exactly this happened in api/mobile/features.php
    //    and the mobile DND/forwarding setting never reached the dialplan for
    //    months (2026-09-05).
    $n++;
    foreach (glob(SMOKE_ROOT . '/api/*/*.php') as $f) {
        $src = php_code_without_comments($f);
        if (strpos($src, "dirname(__DIR__, 2) . '/sync/") !== false
            || strpos($src, 'dirname(__DIR__, 2) . "/sync/') !== false) {
            fail('conventions', $rel($f),
                 "wrong sync path: there is no /var/www/html/sync/, use /src/sync/");
        }
    }

    group_done('conventions', $n);
}

if ($only === null || $only === 'conventions') { check_conventions(); }

// ------------------------------------------------------------------ LINT
/**
 * Syntax and language-file integrity checks.
 */
function check_lint(): void
{
    $n = 0;

    // 1) PHP syntax — every file except vendor.
    //    One process per file is needed (php -l takes a single file); 196
    //    files take 8.2 s serially, 4.0 s with xargs -P8 (measured 2026-09-01).
    $n++;
    $listFile = tempnam(sys_get_temp_dir(), 'smokelint');
    $files = [];
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(SMOKE_ROOT, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $f) {
        $p = $f->getPathname();
        if (strpos($p, '/vendor/') !== false || strpos($p, '/.phpstan-cache/') !== false || strpos($p, '/.phpunit.cache/') !== false) { continue; }
        if (substr($p, -4) !== '.php') { continue; }
        $files[] = $p;
    }
    file_put_contents($listFile, implode("\n", $files) . "\n");

    // `php -l` returns 255 on a parse error and xargs, on seeing 255, stops
    // WITHOUT SCANNING THE REMAINING FILES ("exited with status 255; aborting")
    // — one broken file would mask every other error (seen in a hook test on
    // 2026-09-01). sh -c ... || true resets each call's exit code.
    $o = [];
    exec('xargs -P8 -n1 sh -c \'php -l "$0" 2>&1 || true\' < '
        . escapeshellarg($listFile) . ' 2>&1', $o);
    @unlink($listFile);
    foreach ($o as $line) {
        if ($line === '' || strpos($line, 'No syntax errors') === 0) { continue; }
        fail('lint', 'php -l', trim($line));
    }

    // 2) Language key symmetry — reuses the existing script.
    $n++;
    $o2 = [];
    exec('php ' . escapeshellarg(SMOKE_ROOT . '/bin/lint_lang.php') . ' 2>&1', $o2, $ret2);
    if ($ret2 !== 0) {
        fail('lint', 'lint_lang.php', trim(implode(' | ', array_slice($o2, -6))));
    }

    // 3) JS syntax (vendor/min excluded).
    //
    //    `node --check` is a real parser. This used to be only a brace count,
    //    which MISSES most syntax errors (broken JS can have balanced
    //    braces). Because of that, an edit to header_phone.js on 2026-09-15
    //    was committed without going through a parser — node was not
    //    installed.
    //
    //    Without node there is no check here. The old fallback counted { and }
    //    in the raw text and raised false alarms (a '{' inside a string or a
    //    regular expression is not a brace): on 2026-11-28 a server
    //    reported "unbalanced braces" for four files that node accepts, after
    //    a successful update. Every release is checked with node in CI.
    $n++;
    exec('command -v node 2>/dev/null', $nodeOut, $nodeRet);
    $hasNode = ($nodeRet === 0 && !empty($nodeOut));
    if (!$hasNode) {
        echo "  (node is not installed: JavaScript syntax is not checked on this server)\n";
    }
    $jsCheckFiles = $hasNode
        ? array_merge(glob(SMOKE_ROOT . '/assets/js/*.js') ?: [], array_filter([SMOKE_ROOT . '/widget.js', SMOKE_ROOT . '/sw.js'], 'is_file'))
        : [];
    foreach ($jsCheckFiles as $f) {
        if (preg_match('/\.min\.js$/', basename($f))) { continue; }
        $o3 = [];
        exec('node --check ' . escapeshellarg($f) . ' 2>&1', $o3, $ret3);
        if ($ret3 !== 0) {
            fail('lint', basename($f), 'node --check: ' . trim(implode(' | ', array_slice($o3, 0, 3))));
        }
    }

    group_done('lint', $n);
}

if ($only === null || $only === 'lint') { check_lint(); }

// ---------------------------------------------------------------- RAPOR
echo "\n";
foreach ($GLOBALS['COUNTS'] as $g => $n) { printf("  %-14s %d checks\n", $g, $n); }

/** @var list<array{group: string, what: string, detail: string}> $smokeFails */
$smokeFails = $GLOBALS['FAILS'];
if (empty($smokeFails)) {
    echo "\nCLEAN — all checks passed.\n";
    exit(0);
}

echo "\n" . count($smokeFails) . " ERRORS:\n";
foreach ($smokeFails as $f) {
    printf("  [%s] %s\n      %s\n", $f['group'], $f['what'], $f['detail']);
}
exit(1);
