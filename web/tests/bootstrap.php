<?php
/**
 * PHPUnit bootstrap — points the application at an ISOLATED test environment.
 *
 * portalEnv() looks at getenv() first (config.php), so the putenv() calls
 * below redirect the whole application to the test database and a temporary
 * config directory — without a single line of change in production code.
 *
 * THREE SAFETY LOCKS:
 *  1. Tests do not start at all unless DB_NAME is 'asterisk_test'.
 *  2. ASTERISK_PBX_DIR points to a temp directory → nothing is written to
 *     the live /etc/asterisk.
 *  3. AIPBX_NO_ASTERISK=1 → AsteriskHelper::execCLI() sends no command to
 *     the live Asterisk (reloads included).
 */

$envFile = __DIR__ . '/.env.test';
if (!is_readable($envFile)) {
    fwrite(STDERR, "ERROR: tests/.env.test is missing.\nRun first: bash bin/setup-test-db.sh\n");
    exit(1);
}
foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    $line = trim($line);
    if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) { continue; }
    putenv($line);
}

// LOCK 1 — never run tests against the production database.
if (getenv('DB_NAME') !== 'asterisk_test') {
    fwrite(STDERR, "SAFETY: tests may run only on 'asterisk_test', "
        . "DB_NAME is now '" . getenv('DB_NAME') . "'. Aborted.\n");
    exit(1);
}

// One test run at a time: all runs share the asterisk_test database, and two
// runs at once (e.g. the suite plus a second suite) reset each other's rows —
// that showed up as random 401s in ApiV1HandlersCoverageTest. The lock is
// released when this PHP process exits. Child PHP processes that a test starts
// (API coverage tests re-require this bootstrap) inherit the env flag and skip
// the lock, otherwise they would wait for their own parent forever.
if (getenv('AIPBX_TEST_DB_LOCK_HELD') !== '1') {
    $GLOBALS['__aipbx_test_db_lock'] = fopen(sys_get_temp_dir() . '/aipbx-asterisk_test.lock', 'c');
    if ($GLOBALS['__aipbx_test_db_lock'] && !flock($GLOBALS['__aipbx_test_db_lock'], LOCK_EX | LOCK_NB)) {
        fwrite(STDERR, "Another test run is using asterisk_test — waiting for it to finish...\n");
        flock($GLOBALS['__aipbx_test_db_lock'], LOCK_EX);
    }
    putenv('AIPBX_TEST_DB_LOCK_HELD=1');
}

// LOCK 2 — generated Asterisk configs go to a temp directory.
$tmpConf = sys_get_temp_dir() . '/aipbx-test-conf';
if (!is_dir($tmpConf)) { mkdir($tmpConf, 0755, true); }
putenv('ASTERISK_PBX_DIR=' . $tmpConf);
// Asterisk's own files (rtp.conf, udptl.conf, …) too — they used to be written to the live /etc/asterisk.
if (!is_dir($tmpConf . '/etc')) { mkdir($tmpConf . '/etc', 0755, true); }
putenv('ASTERISK_CONF_DIR=' . $tmpConf . '/etc');
putenv('AIPBX_API_RATE_LIMIT_DIR=' . $tmpConf . '/rate-limit');

// Sounds, Cloud TTS audio and the settings key stay in the temp dir too.
foreach (['sounds', 'tts'] as $d) {
    if (!is_dir("{$tmpConf}/{$d}")) { mkdir("{$tmpConf}/{$d}", 0755, true); }
}
putenv('SOUNDS_CUSTOM_DIR=' . $tmpConf . '/sounds');

// Spools and storage too: a test that sent a fax wrote .call files into the
// host's real Asterisk spool, and Asterisk tried to place those calls.
foreach ([
    'FAX_OUTGOING_SPOOL'   => 'fax-outgoing',
    'ASTERISK_CALL_SPOOL'  => 'call-spool',
    'FAX_STORAGE_PATH'     => 'faxes',
    'MONITOR_STORAGE_PATH' => 'monitor',
    'MOH_BASE_DIR'         => 'moh',
] as $envName => $sub) {
    if (!is_dir("{$tmpConf}/{$sub}")) { mkdir("{$tmpConf}/{$sub}", 0755, true); }
    putenv("{$envName}={$tmpConf}/{$sub}");
}
if (getenv('AIPBX_CUSTOM_PLUGINS_DIR') === false || getenv('AIPBX_CUSTOM_PLUGINS_DIR') === '') {
    if (!is_dir("{$tmpConf}/plugins")) { mkdir("{$tmpConf}/plugins", 0755, true); }
    putenv('AIPBX_CUSTOM_PLUGINS_DIR=' . $tmpConf . '/plugins');
}
putenv('AI_TTS_DIR=' . $tmpConf . '/tts');
putenv('AIPBX_SETTINGS_KEY=test-settings-key');
putenv('TURN_SECRET=test-turn-secret');   // signs the mobile/chat tokens

// LOCK 3 — no CLI command may reach the live Asterisk.
putenv('AIPBX_NO_ASTERISK=1');

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../config.php';
require_once __DIR__ . '/../src/bootstrap_hooks.php';
require_once __DIR__ . '/ResetsSuperglobals.php';
