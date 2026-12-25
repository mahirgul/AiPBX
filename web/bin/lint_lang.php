<?php
/**
 * Checks that every key called with t() in the code exists in lang/en.php and
 * that tr.php has no keys English lacks (texts not translated yet are listed).
 *
 * t() itself does NOT THROW on a missing key (it falls back to
 * $default ?? $key) — a deliberate design (the page never breaks), but the
 * result is a silent missing-translation bug: a raw key such as
 * "sidebar.item_foo" shows on the page until somebody notices. This script
 * turns that silence into a visible error in CI/manual runs. Item 6 (medium
 * priority) of the 2026-08-23 architecture review.
 *
 * Usage: php bin/lint_lang.php            (problems; exit 1 when any)
 *        php bin/lint_lang.php --unused   (keys of en.php the code never names; a report)
 * Exit code: 0 = clean, 1 = problems found.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$tr = require $root . '/lang/tr.php';
$en = require $root . '/lang/en.php';

if (!is_array($tr) || !is_array($en)) {
    fwrite(STDERR, "ERROR: lang/tr.php or lang/en.php does not return an array.\n");
    exit(1);
}

// --unused: keys of en.php the code never names. A key is "used" when it appears quoted anywhere
// (PHP, JS, plugins), and "built" when a quoted prefix of it is joined with a value
// ('group.item_' . $x, "group.{$x}", `group.${x}`). The rest is listed: most are leftovers of
// replaced pages, but a key put together some other way shows up too, so check before deleting.
// A report only: it never fails (exit 0).
if (in_array('--unused', $argv ?? [], true)) {
    $text = '';
    $paths = array_merge(
        array_map(fn($d) => $root . '/' . $d, ['src', 'templates', 'modules', 'api', 'bin', 'assets/js', 'public', 'config.php', 'auth.php', 'index.php']),
        [dirname($root) . '/plugins', dirname($root) . '/conf']
    );
    foreach ($paths as $p) {
        if (is_file($p)) {
            $text .= file_get_contents($p) . "\n";
            continue;
        }
        if (!is_dir($p)) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($p, FilesystemIterator::SKIP_DOTS)) as $f) {
            $path = $f->getPathname();
            if (preg_match('#/(lang|vendor|node_modules)/#', $path) || !preg_match('/\.(php|js|html|json)$/', $path)) {
                continue;
            }
            $text .= file_get_contents($path) . "\n";
        }
    }
    preg_match_all('/[\'"`]([a-z0-9_]+\.[A-Za-z0-9_.\-]+)[\'"`]/', $text, $m);
    $quoted = array_flip($m[1]);
    preg_match_all('/[\'"`]([a-z0-9_]+\.[A-Za-z0-9_.\-]*)[\'"`]\s*[.+]/', $text, $m1);
    preg_match_all('/["`]([a-z0-9_]+\.[A-Za-z0-9_.\-]*)(?:\{\$|\$\{|\$[a-z])/', $text, $m2);
    $prefixes = array_unique(array_merge($m1[1], $m2[1]));
    $unused = [];
    foreach (array_keys($en) as $key) {
        if (isset($quoted[$key])) {
            continue;
        }
        foreach ($prefixes as $prefix) {
            if (str_starts_with($key, $prefix)) {
                continue 2;
            }
        }
        $unused[] = $key;
    }
    sort($unused);
    foreach ($unused as $key) {
        echo $key, "\n";
    }
    fwrite(STDERR, count($unused) . ' of ' . count($en) . " keys in en.php are not named in the code (check before deleting).\n");
    exit(0);
}

$problems = 0;

// 1) tr <-> en anahtar simetrisi
$only_in_tr = array_diff(array_keys($tr), array_keys($en));
$only_in_en = array_diff(array_keys($en), array_keys($tr));

if (!empty($only_in_tr)) {
    echo "Keys only in tr.php (" . count($only_in_tr) . "):\n";
    foreach ($only_in_tr as $k) echo "  - $k\n";
    $problems += count($only_in_tr);
}
// New texts are written in English only and translated later (t() shows the
// English text meanwhile), so keys tr.php lacks are reported, not an error.
if (!empty($only_in_en)) {
    echo "Keys not translated in tr.php yet (" . count($only_in_en) . ", English is shown):\n";
    foreach (array_slice($only_in_en, 0, 20) as $k) echo "  - $k\n";
}

// 2) Does every key called with t('...') / t("...") in the code exist in both files?
// Note: dynamic keys (e.g. t($var)) cannot be caught with a regex — this
// script only scans CONSTANT string literal calls; dynamic use needs a manual
// review (a rare pattern in this code base).
$dirs = ['src', 'templates', 'modules', 'api', 'bin'];
$root_files = ['config.php', 'auth.php', 'index.php', 'templates/layouts/app_header.php', 'templates/layouts/app_footer.php'];
$used_keys = [];
$js_missing = [];
$js_non_prefixed = [];

$scan_paths = [];
foreach ($dirs as $d) {
    $full = $root . '/' . $d;
    if (is_dir($full)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($full, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() === 'php') $scan_paths[] = $file->getPathname();
        }
    }
}
foreach ($root_files as $rf) {
    $full = $root . '/' . $rf;
    if (is_file($full)) $scan_paths[] = $full;
}

$dynamic_prefixes = [];
foreach ($scan_paths as $path) {
    if (realpath($path) === __FILE__) continue;
    $src = file_get_contents($path);
    if ($src === false) continue;
    // Strip PHP comments so docblock examples like t('...') never raise false positives.
    $code = '';
    foreach (token_get_all($src) as $tok) {
        if (is_array($tok) && ($tok[0] === T_COMMENT || $tok[0] === T_DOC_COMMENT)) {
            continue;
        }
        $code .= is_array($tok) ? $tok[1] : $tok;
    }
    // Captured group 2 is the character right after the closing quote — if it
    // is a '.', this is a DYNAMIC key such as t('prefix' . $var) (e.g. the
    // group/module badges in roles.php); "prefix" itself is not a real key and
    // is excluded from the missing-key check (listed separately, for info).
    if (preg_match_all('/\bt\(\s*[\'"]([a-zA-Z0-9_]+\.[a-zA-Z0-9_.]*)[\'"](\s*\.)?/', $code, $m, PREG_SET_ORDER)) {
        foreach ($m as $match) {
            $key = $match[1];
            if (!empty($match[2])) {
                $dynamic_prefixes[$key][] = $path;
                continue;
            }
            $used_keys[$key][] = $path;
        }
    }
}

// 2b) JavaScript __('...') / __("...") literals: window.I18N only exports keys
//     starting with 'js.', so any JS key missing from en.php OR lacking the
//     'js.' prefix renders as a broken raw key in the browser.
$js_paths = array_merge(
    glob($root . '/assets/js/*.js') ?: [],
    array_filter([$root . '/widget.js', $root . '/sw.js'], 'is_file')
);
foreach ($js_paths as $path) {
    if (preg_match('/\.min\.js$/', basename($path)) || basename($path) === 'quill.js') {
        continue;
    }
    $src = file_get_contents($path);
    if ($src === false) continue;
    if (preg_match_all('/(?<![\w$])__\(\s*[\'"]([a-zA-Z0-9_.]+)[\'"](\s*\+)?/', $src, $m, PREG_SET_ORDER)) {
        foreach ($m as $match) {
            $key = $match[1];
            if (!empty($match[2])) {
                $dynamic_prefixes[$key][] = $path;
                continue;
            }
            $used_keys[$key][] = $path;
            if (!str_starts_with($key, 'js.')) {
                $js_non_prefixed[$key][] = $path;
            } elseif (!array_key_exists($key, $en)) {
                $js_missing[$key][] = $path;
            }
        }
    }
}

$missing = [];
foreach ($used_keys as $key => $files) {
    if (!array_key_exists($key, $en)) {
        $missing[$key] = $files;
    }
}

if (!empty($missing)) {
    echo "\nKeys used in the code but missing from the lang files (" . count($missing) . "):\n";
    foreach ($missing as $key => $files) {
        $in_tr = array_key_exists($key, $tr) ? 'tr:var' : 'tr:YOK';
        $in_en = array_key_exists($key, $en) ? 'en:var' : 'en:YOK';
        echo "  - $key ($in_tr, $in_en) — " . $files[0] . (count($files) > 1 ? ' +' . (count($files) - 1) . ' more file(s)' : '') . "\n";
    }
    $problems += count($missing);
}

if (!empty($js_non_prefixed)) {
    echo "\nJS __('...') keys missing required 'js.' prefix (not exported to window.I18N) (" . count($js_non_prefixed) . "):\n";
    foreach ($js_non_prefixed as $key => $files) {
        echo "  - $key — " . $files[0] . (count($files) > 1 ? ' +' . (count($files) - 1) . ' more file(s)' : '') . "\n";
    }
    $problems += count($js_non_prefixed);
}

if (!empty($dynamic_prefixes)) {
    echo "\nDynamic key prefixes (t('prefix' . \$var), not checked — " . count($dynamic_prefixes) . "):\n";
    foreach ($dynamic_prefixes as $prefix => $files) {
        echo "  - {$prefix}* — " . $files[0] . (count($files) > 1 ? ' +' . (count($files) - 1) . ' more file(s)' : '') . "\n";
    }
}

// 3) Every language file (tr and the others): no keys English does not
// have, the same placeholders as English (a translation with one %s fewer
// breaks sprintf) and every language of UI_LANGUAGES has a file. Keys a
// language lacks are only reported: t() shows the English text for them.
function placeholderCount(string $v): int {
    $clean = str_replace('%%', '', $v);
    return preg_match_all('/%(?:\d+\$)?(?:\.\d+)?[bcdeEfFgGhHosuxX]/', $clean);
}
$config_src = (string) file_get_contents($root . '/config.php');
preg_match("/const UI_LANGUAGES = \[(.*?)\];/s", $config_src, $ui);
preg_match_all("/'([a-z]{2}(?:_[A-Z]{2})?)'\s*=>/", $ui[1] ?? '', $ui_codes);
foreach ($ui_codes[1] as $code) {
    if (!is_file("$root/lang/$code.php")) {
        echo "\nUI_LANGUAGES lists '$code' but lang/$code.php does not exist.\n";
        $problems++;
    }
}
$coverage = [];
foreach (glob($root . '/lang/*.php') as $file) {
    $code = basename($file, '.php');
    if ($code === 'en') continue;
    $strings = require $file;
    if (!is_array($strings)) {
        echo "\nlang/$code.php does not return an array.\n";
        $problems++;
        continue;
    }
    $unknown = array_diff(array_keys($strings), array_keys($en));
    if ($code !== 'tr' && !empty($unknown)) {
        echo "\nlang/$code.php has keys English does not have (" . count($unknown) . "):\n";
        foreach (array_slice($unknown, 0, 20) as $k) echo "  - $k\n";
        $problems += count($unknown);
    }
    $bad = [];
    foreach ($strings as $k => $v) {
        if (isset($en[$k]) && is_string($v) && placeholderCount($v) !== placeholderCount((string) $en[$k])) {
            $bad[] = $k;
        }
    }
    if (!empty($bad)) {
        echo "\nlang/$code.php: placeholder count (%s) differs from English (" . count($bad) . "):\n";
        foreach (array_slice($bad, 0, 20) as $k) echo "  - $k\n";
        $problems += count($bad);
    }
    $coverage[$code] = count(array_intersect_key($strings, $en));
}
if (count($coverage) > 1) {
    echo "\nTranslated keys per language (English: " . count($en) . "):\n";
    foreach ($coverage as $code => $n) {
        printf("  %-6s %5d  %5.1f%%\n", $code, $n, 100 * $n / max(1, count($en)));
    }
}

echo "\n" . ($problems === 0
    ? "CLEAN: all " . count($used_keys) . " fixed keys used in the code exist in en.php.\n"
    : "PROBLEMS FOUND: $problems item(s) listed above.\n");

exit($problems === 0 ? 0 : 1);
