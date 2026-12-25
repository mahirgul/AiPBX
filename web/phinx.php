<?php
/**
 * Phinx (DB migration) configuration.
 * DB credentials are read from /etc/ai-pbx.env — not written/stored here
 * again. A user DELIBERATELY DIFFERENT from the application's runtime user
 * (DB_USER, only SELECT/INSERT/UPDATE/DELETE) is used (MIGRATOR_DB_USER, all
 * DDL privileges including CREATE/ALTER/DROP) — the running application must
 * never be able to change the schema; this split is a deliberate security
 * boundary. This file is closed to direct access from the web server (see
 * /etc/apache2/conf-available/aipbx-routing.conf — /var/www/html/db Require all denied).
 *
 * The PORT is read, not assumed. The compose deployment publishes MariaDB on
 * 127.0.0.1:${AIPBX_DB_PORT} and hands that value to every service as DB_PORT
 * (docker/README.md), so a fixed 3306 here meant `phinx migrate` connected to
 * nothing at all on any host that had to move the port. The same precedence as
 * config.php applies — environment, then env file — because a migration must
 * run against the server the portal is going to use, not a second guess at it.
 * The env file itself follows AIPBX_ENV_FILE when set (aipbx-init.sh writes it
 * to that path), so a deployment that relocates it still migrates.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

/**
 * Strip surrounding horizontal whitespace and at most one matched outer quote pair
 * so secrets that legitimately start or end with a quote character are preserved.
 */
function phinxStripQuotes(string $value): string {
    $value = trim($value, " \t");
    $len = strlen($value);
    if ($len >= 2) {
        $first = $value[0];
        $last = $value[$len - 1];
        if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
            return substr($value, 1, -1);
        }
    }
    return $value;
}

function phinxLoadEnv($path = null) {
    $env = [];
    $isDefaultPath = ($path === null || $path === '/etc/ai-pbx.env');
    if ($path === null) {
        $path = '/etc/ai-pbx.env';
    }
    if (is_readable($path)) {
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') continue;
            if (strpos($line, '=') !== false) {
                list($k, $v) = explode('=', $line, 2);
                $env[trim($k)] = phinxStripQuotes($v);
            }
        }
    }
    // DDL privileges isolation (P1.3): MIGRATOR_DB_USER / MIGRATOR_DB_PASS are restricted
    // to root (/etc/ai-pbx-migrator.env, 0600 root:root). When AIPBX_ENV_FILE relocates
    // the runtime env file (e.g. staging/tests), only load a migrator env file if
    // AIPBX_MIGRATOR_ENV_FILE is explicitly provided, and only merge MIGRATOR_DB_* keys.
    $explicitMigrator = getenv('AIPBX_MIGRATOR_ENV_FILE');
    $migratorPath = ($explicitMigrator !== false && $explicitMigrator !== '')
        ? $explicitMigrator
        : ($isDefaultPath ? '/etc/ai-pbx-migrator.env' : '');
    if ($migratorPath !== '' && is_readable($migratorPath)) {
        foreach (file($migratorPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') continue;
            if (strpos($line, '=') !== false) {
                list($k, $v) = explode('=', $line, 2);
                $key = trim($k);
                if ($key === 'MIGRATOR_DB_USER' || $key === 'MIGRATOR_DB_PASS') {
                    $env[$key] = phinxStripQuotes($v);
                }
            }
        }
    }
    return $env;
}

/**
 * One setting: the environment first, then the env file, then $default.
 * Deployment variables are visible to the process (compose sets them) and are
 * also written into the env file; the environment wins, exactly like
 * portalEnv() in config.php.
 */
function phinxSetting(array $env, string $key, $default = '') {
    $v = getenv($key);
    if ($v === false || $v === '') {
        $v = $env[$key] ?? null;
    }
    return ($v === null || $v === '') ? $default : $v;
}

$env = phinxLoadEnv(getenv('AIPBX_ENV_FILE') ?: null);

$production = [
    'adapter' => 'mysql',
    'host' => phinxSetting($env, 'DB_HOST', 'localhost'),
    'name' => phinxSetting($env, 'DB_NAME', 'asterisk'),
    'user' => phinxSetting($env, 'MIGRATOR_DB_USER'),
    'pass' => phinxSetting($env, 'MIGRATOR_DB_PASS'),
    // The deployment's port (DB_PORT), not MariaDB's default.
    'port' => (int) phinxSetting($env, 'DB_PORT', 3306),
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
];
$sslCa = (string) phinxSetting($env, 'DB_SSL_CA', '');
if ($sslCa !== '') {
    $production['mysql_attr_ssl_ca'] = $sslCa;
    $sslVerify = strtolower((string) phinxSetting($env, 'DB_SSL_VERIFY', '1'));
    $production['mysql_attr_ssl_verify_server_cert'] = !in_array($sslVerify, ['0', 'false', 'off', 'no'], true);
}

// Safety lock for 'testing': refuse any database name not ending in '_test' so a
// shell with DB_NAME=asterisk exported cannot accidentally migrate/rollback prod.
$rawTestDb = getenv('DB_NAME') ?: 'asterisk_test';
$testDbSafe = preg_match('/^[A-Za-z0-9_]+_test$/', $rawTestDb) === 1;

return [
    'paths' => [
        'migrations' => __DIR__ . '/db/migrations',
        'seeds' => __DIR__ . '/db/seeds',
    ],
    'environments' => [
        'default_migration_table' => 'phinx_migrations',
        'default_environment' => 'production',
        'production' => $production,
        // Isolated test database (used by bin/setup-test-db.sh).
        // Deliberately read from the ENVIRONMENT, not from /etc/*.env:
        // test credentials have no place in the production env file.
        'testing' => [
            'adapter' => 'mysql',
            'host' => getenv('DB_HOST') ?: 'localhost',
            'name' => $testDbSafe ? $rawTestDb : '',
            'user' => $testDbSafe ? (getenv('DB_USER') ?: '') : '',
            'pass' => $testDbSafe ? (getenv('DB_PASS') ?: '') : '',
            'port' => (int) (getenv('DB_PORT') ?: 3306),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
        ],
    ],
    'version_order' => 'creation',
];
