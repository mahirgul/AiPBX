<?php

declare(strict_types=1);

require_once __DIR__ . '/../secret_box.php';
require_once __DIR__ . '/../repositories/ExternalDbRepository.php';

/**
 * Service for managing external database connections (Roadmap 2.2).
 * Used by IVR Data Step (Roadmap 2.3) and plugins.
 */
class ExternalDbService
{
    // No SQLite: its "database" is a file path on this server, which would let
    // a connection open any SQLite file the portal can read (Asterisk's own).
    public const SUPPORTED_DRIVERS = [
        'mysql'  => 'MySQL / MariaDB',
        'pgsql'  => 'PostgreSQL',
        'mssql'  => 'Microsoft SQL Server',
    ];

    public static function defaultPort(string $driver): int
    {
        return match (strtolower(trim($driver))) {
            'pgsql' => 5432,
            'mssql' => 1433,
            default => 3306,
        };
    }

    /**
     * Builds the PDO DSN and backend ('dblib' or 'odbc') for Microsoft SQL Server.
     *
     * @param array<string, mixed> $config
     * @return array{backend: 'dblib'|'odbc', dsn: string}
     */
    public static function mssqlDsn(array $config, ?bool $hasDblib = null, ?bool $hasOdbc = null): array
    {
        $available = PDO::getAvailableDrivers();
        $hasDblib ??= in_array('dblib', $available, true) || extension_loaded('pdo_dblib');
        $hasOdbc ??= in_array('odbc', $available, true) || extension_loaded('pdo_odbc');

        $host = trim((string)($config['host'] ?? 'localhost'));
        $port = (isset($config['port']) && $config['port'] !== '') ? (int)$config['port'] : self::defaultPort('mssql');
        $dbName = trim((string)($config['database_name'] ?? ''));
        $ssl = in_array($config['ssl_mode'] ?? 'prefer', ['disable', 'prefer', 'require'], true)
            ? (string)$config['ssl_mode']
            : 'prefer';

        if (
            !preg_match('/^[A-Za-z0-9.:\[\]-]{1,253}$/', $host)
            || !preg_match('/^[A-Za-z0-9_$.-]{1,64}$/', $dbName)
            || $port < 1
            || $port > 65535
        ) {
            throw new InvalidArgumentException('Invalid MSSQL connection parameters.');
        }

        if ($ssl === 'require') {
            if (!$hasOdbc) {
                throw new RuntimeException('MSSQL TLS (ssl_mode=require) requires pdo_odbc (tdsodbc); pdo_dblib cannot enforce certificate encryption.');
            }
            return [
                'backend' => 'odbc',
                'dsn' => "odbc:Driver=FreeTDS;Server={$host};Port={$port};Database={$dbName};TDS_Version=7.4;Encrypt=Yes",
            ];
        }

        if ($hasDblib) {
            return [
                'backend' => 'dblib',
                'dsn' => "dblib:host={$host}:{$port};dbname={$dbName};charset=UTF-8",
            ];
        }
        if ($hasOdbc) {
            return [
                'backend' => 'odbc',
                'dsn' => "odbc:Driver=FreeTDS;Server={$host};Port={$port};Database={$dbName};TDS_Version=7.4",
            ];
        }

        throw new RuntimeException('Microsoft SQL Server PDO driver is not installed. Install php-sybase (pdo_dblib) or tdsodbc (pdo_odbc).');
    }

    /** Longest a lookup may take on the remote server (an IVR caller is waiting). */
    public const STATEMENT_TIMEOUT_MS = 2500;

    /**
     * @param array<string, mixed> $data
     * @return array{ok: bool, id?: int, errors: array<string, string>}
     */
    public static function saveConnection(array $data, ?int $userId = null): array
    {
        $errors = [];
        $name = trim((string)($data['name'] ?? ''));
        if ($name === '' || strlen($name) > 100) {
            $errors['name'] = t('external_dbs.err_name');
        }

        $driver = strtolower(trim((string)($data['driver'] ?? 'mysql')));
        if (!array_key_exists($driver, self::SUPPORTED_DRIVERS)) {
            $errors['driver'] = t('external_dbs.err_driver');
        }

        // Host, database and user name go into the PDO DSN: a ';' there would
        // add DSN parameters of its own.
        $host = trim((string)($data['host'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9.:\[\]-]{1,253}$/', $host)) {
            $errors['host'] = t('external_dbs.err_host');
        } else {
            try {
                self::validateTargetHost($host, false);
            } catch (InvalidArgumentException $e) {
                $errors['host'] = $e->getMessage();
            }
        }

        $port = (isset($data['port']) && $data['port'] !== '') ? (int)$data['port'] : self::defaultPort($driver);
        if ($port <= 0 || $port > 65535) {
            $errors['port'] = t('external_dbs.err_port');
        }

        $dbName = trim((string)($data['database_name'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_$.-]{1,64}$/', $dbName)) {
            $errors['database_name'] = t('external_dbs.err_database');
        }

        $username = trim((string)($data['username'] ?? ''));
        if ($username === '' || strlen($username) > 128) {
            $errors['username'] = t('external_dbs.err_username');
        }

        $timeout = (int)($data['timeout_sec'] ?? 3);
        if ($timeout < 1 || $timeout > 10) {
            $errors['timeout_sec'] = t('external_dbs.err_timeout');
        }

        if (!empty($errors)) {
            return ['ok' => false, 'errors' => $errors];
        }

        $id = !empty($data['id']) ? (int)$data['id'] : null;
        $isActive = isset($data['is_active']) ? (!empty($data['is_active']) ? 1 : 0) : 1;
        // Writing (auto-dialer results, ...) is off unless asked for; the DB user's rights still decide.
        $allowWrite = empty($data['allow_write']) ? 0 : 1;
        $charset = (string) ($data['charset'] ?? 'utf8mb4');
        $charset = in_array($charset, ['utf8mb4', 'utf8', 'latin1', 'latin5'], true) ? $charset : 'utf8mb4';
        $sslMode = (string) ($data['ssl_mode'] ?? 'prefer');
        $sslMode = in_array($sslMode, ['disable', 'prefer', 'require'], true) ? $sslMode : 'prefer';
        $rawPassword = (string)($data['password'] ?? '');

        $db = getDB();

        if ($id !== null) {
            $existing = ExternalDbRepository::findById($id);
            if (!$existing) {
                return ['ok' => false, 'errors' => ['id' => t('external_dbs.err_not_found')]];
            }

            // Keep existing password if not provided
            $passwordEnc = $existing['password_encrypted'];
            if ($rawPassword !== '') {
                $passwordEnc = SecretBox::encrypt($rawPassword);
            }

            $stmt = $db->prepare(
                'UPDATE pbx_external_dbs
                 SET name = ?, driver = ?, host = ?, port = ?, database_name = ?,
                     username = ?, password_encrypted = ?, timeout_sec = ?, charset = ?,
                     ssl_mode = ?, is_active = ?, allow_write = ?, updated_at = NOW()
                 WHERE id = ?'
            );
            $stmt->execute([
                $name, $driver, $host, $port, $dbName,
                $username, $passwordEnc, $timeout, $charset,
                $sslMode, $isActive, $allowWrite, $id
            ]);

            return ['ok' => true, 'id' => $id, 'errors' => []];
        }

        $passwordEnc = $rawPassword !== '' ? SecretBox::encrypt($rawPassword) : null;
        $stmt = $db->prepare(
            'INSERT INTO pbx_external_dbs
             (name, driver, host, port, database_name, username, password_encrypted,
              timeout_sec, charset, ssl_mode, is_active, allow_write, created_at, updated_at, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), ?)'
        );
        $stmt->execute([
            $name, $driver, $host, $port, $dbName,
            $username, $passwordEnc, $timeout, $charset,
            $sslMode, $isActive, $allowWrite, $userId
        ]);
        $newId = (int)$db->lastInsertId();

        return ['ok' => true, 'id' => $newId, 'errors' => []];
    }

    public static function deleteConnection(int $id): bool
    {
        $db = getDB();
        $stmt = $db->prepare('DELETE FROM pbx_external_dbs WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }

    public static function toggleActive(int $id, bool $isActive): bool
    {
        $db = getDB();
        $stmt = $db->prepare('UPDATE pbx_external_dbs SET is_active = ?, updated_at = NOW() WHERE id = ?');
        $stmt->execute([$isActive ? 1 : 0, $id]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Tests a database connection.
     *
     * @param array<string, mixed> $params Connection parameters or row from pbx_external_dbs
     * @return array{ok: bool, message: string, latency_ms: float}
     */
    public static function testConnection(array $params): array
    {
        $start = microtime(true);
        $id = !empty($params['id']) ? (int)$params['id'] : null;
        // A saved connection: only reuse the stored encrypted password when the
        // connection target (driver, host, port, ssl_mode) matches the stored row
        // so an attacker cannot redirect the stored credential to a rogue server.
        if ($id !== null && ($stored = ExternalDbRepository::findById($id))) {
            $submittedDriver = isset($params['driver']) && trim((string) $params['driver']) !== ''
                ? strtolower(trim((string) $params['driver'])) : (string) $stored['driver'];
            $submittedHost = isset($params['host']) && trim((string) $params['host']) !== ''
                ? strtolower(trim((string) $params['host'])) : strtolower((string) $stored['host']);
            $submittedPort = isset($params['port']) && trim((string) $params['port']) !== ''
                ? (int) $params['port'] : (int) $stored['port'];
            $submittedSsl = isset($params['ssl_mode']) && trim((string) $params['ssl_mode']) !== ''
                ? strtolower(trim((string) $params['ssl_mode'])) : strtolower((string) ($stored['ssl_mode'] ?? 'prefer'));

            $targetMatchesStored = ($submittedDriver === strtolower((string) $stored['driver']))
                && ($submittedHost === strtolower((string) $stored['host']))
                && ($submittedPort === (int) $stored['port'])
                && ($submittedSsl === strtolower((string) ($stored['ssl_mode'] ?? 'prefer')));

            foreach ($stored as $k => $v) {
                if ($k === 'password_encrypted' && !$targetMatchesStored) {
                    continue;
                }
                if (!isset($params[$k]) || $params[$k] === '') {
                    $params[$k] = $v;
                }
            }
            if ((string) ($params['password'] ?? '') === '') {
                unset($params['password']);
                if (!$targetMatchesStored) {
                    unset($params['password_encrypted']);
                }
            }
        }

        try {
            $pdo = self::connect($params);
            // Ping query
            $driver = (string)($params['driver'] ?? 'mysql');
            $pingSql = 'SELECT 1';
            $stmt = $pdo->query($pingSql);
            $val = $stmt ? (int)$stmt->fetchColumn() : 0;

            if ($val !== 1) {
                throw new RuntimeException('Ping query did not return expected result');
            }

            $latency = round((microtime(true) - $start) * 1000, 2);
            $msg = "Connection successful ({$latency} ms)";

            if ($id !== null) {
                ExternalDbRepository::updateTestStatus($id, 'ok', $msg);
            }

            return ['ok' => true, 'message' => $msg, 'latency_ms' => $latency];
        } catch (Throwable $e) {
            $latency = round((microtime(true) - $start) * 1000, 2);
            $errMsg = $e->getMessage();

            if ($id !== null) {
                ExternalDbRepository::updateTestStatus($id, 'error', $errMsg);
            }

            return ['ok' => false, 'message' => $errMsg, 'latency_ms' => $latency];
        }
    }

    /**
     * Executes a read-only parameterized query against an external database.
     *
     * @param int $connectionId ID of connection in pbx_external_dbs
     * @param string $sql SELECT query
     * @param array<int|string, mixed> $params Parameter values
     * @return array<int, array<string, mixed>> Result rows
     * @throws InvalidArgumentException When query is not strictly read-only
     */
    public static function executeQuery(int $connectionId, string $sql, array $params = [], int $maxRows = 10000): array
    {
        $connRow = ExternalDbRepository::findById($connectionId);
        if (!$connRow) {
            throw new RuntimeException("External database connection #{$connectionId} not found");
        }
        if (empty($connRow['is_active'])) {
            throw new RuntimeException("External database connection '{$connRow['name']}' is disabled");
        }
        self::assertReadOnlyQuery($sql);

        $cap = max(1, min(50000, $maxRows));
        $pdo = self::connect($connRow);
        $stmt = $pdo->prepare(rtrim(trim($sql), ';'));
        $stmt->execute($params);

        $rows = [];
        while (count($rows) < $cap && ($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $rows[] = $row;
        }
        $stmt->closeCursor();
        return $rows;
    }

    /**
     * Single-pass SQL lexer for read-only / write validation. Strips literals and
     * standard comments and returns null on NUL bytes, executable MySQL comments
     * (/*!), PostgreSQL dollar-quoting ($$ / $tag$), or unterminated tokens.
     */
    public static function sanitizeSqlForValidation(string $sql, bool $backslashEscapes = true): ?string
    {
        if (str_contains($sql, "\0")) {
            return null;
        }
        $len = strlen($sql);
        $out = '';
        $i = 0;

        while ($i < $len) {
            $ch = $sql[$i];
            $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

            // Single-quoted string literal
            if ($ch === "'") {
                $i++;
                $closed = false;
                while ($i < $len) {
                    $c = $sql[$i];
                    if ($backslashEscapes && $c === '\\') {
                        if ($i + 1 >= $len) {
                            return null;
                        }
                        $i += 2;
                        continue;
                    }
                    if ($c === "'") {
                        if ($i + 1 < $len && $sql[$i + 1] === "'") {
                            $i += 2;
                            continue;
                        }
                        $i++;
                        $closed = true;
                        break;
                    }
                    $i++;
                }
                if (!$closed) {
                    return null;
                }
                $out .= "''";
                continue;
            }

            // Double-quoted identifier / MySQL string
            if ($ch === '"') {
                $i++;
                $closed = false;
                while ($i < $len) {
                    $c = $sql[$i];
                    if ($backslashEscapes && $c === '\\') {
                        if ($i + 1 >= $len) {
                            return null;
                        }
                        $i += 2;
                        continue;
                    }
                    if ($c === '"') {
                        if ($i + 1 < $len && $sql[$i + 1] === '"') {
                            $i += 2;
                            continue;
                        }
                        $i++;
                        $closed = true;
                        break;
                    }
                    $i++;
                }
                if (!$closed) {
                    return null;
                }
                $out .= ' ';
                continue;
            }

            // Backtick-quoted identifier
            if ($ch === '`') {
                $i++;
                $closed = false;
                while ($i < $len) {
                    if ($sql[$i] === '`') {
                        if ($i + 1 < $len && $sql[$i + 1] === '`') {
                            $i += 2;
                            continue;
                        }
                        $i++;
                        $closed = true;
                        break;
                    }
                    $i++;
                }
                if (!$closed) {
                    return null;
                }
                $out .= ' ';
                continue;
            }

            // MSSQL bracket-quoted identifier [...]
            if ($ch === '[') {
                $i++;
                $closed = false;
                while ($i < $len) {
                    if ($sql[$i] === ']') {
                        if ($i + 1 < $len && $sql[$i + 1] === ']') {
                            $i += 2;
                            continue;
                        }
                        $i++;
                        $closed = true;
                        break;
                    }
                    $i++;
                }
                if (!$closed) {
                    return null;
                }
                $out .= ' ';
                continue;
            }

            // Block comment (reject MySQL/MariaDB executable comments /*! / /*M! and nested /*)
            if ($ch === '/' && $next === '*') {
                $afterStar = ($i + 2 < $len) ? $sql[$i + 2] : '';
                if ($afterStar === '!' || (strtoupper($afterStar) === 'M' && ($i + 3 < $len) && $sql[$i + 3] === '!')) {
                    return null;
                }
                $end = strpos($sql, '*/', $i + 2);
                if ($end === false) {
                    return null;
                }
                if (str_contains(substr($sql, $i + 2, $end - ($i + 2)), '/*')) {
                    return null;
                }
                $out .= ' ';
                $i = $end + 2;
                continue;
            }

            // Line comment (-- only; reject unquoted # to prevent MySQL-comment vs PostgreSQL-operator divergence)
            if ($ch === '#') {
                return null;
            }
            if ($ch === '-' && $next === '-') {
                $nl = strpos($sql, "\n", $i);
                if ($nl === false) {
                    $out .= ' ';
                    break;
                }
                $out .= ' ';
                $i = $nl + 1;
                continue;
            }

            // PostgreSQL dollar-quoted string delimiters ($$ or $tag$)
            if ($ch === '$' && preg_match('/^\$(?:[A-Za-z_][A-Za-z0-9_]*)?\$/A', substr($sql, $i, 66))) {
                return null;
            }

            $out .= $ch;
            $i++;
        }

        return trim($out);
    }

    public static function assertReadOnlyQuery(string $sql): void
    {
        $forbiddenPattern = '/\b(' .
            'INSERT|UPDATE|DELETE|REPLACE|MERGE|UPSERT|DROP|TRUNCATE|ALTER|CREATE|RENAME|' .
            'GRANT|REVOKE|LOCK|UNLOCK|CALL|DO|SET|SET_CONFIG|USE|SHOW|DESCRIBE|EXPLAIN|HANDLER|' .
            'ANALYZE|OPTIMIZE|REPAIR|FLUSH|RESET|PURGE|KILL|SHUTDOWN|INSTALL|UNINSTALL|PLUGIN|' .
            'PREPARE|EXECUTE|EXEC|DEALLOCATE|BEGIN|COMMIT|ROLLBACK|SAVEPOINT|XA|WAITFOR|' .
            'INTO|OUTFILE|DUMPFILE|LOAD|LOAD_FILE|OPENROWSET|OPENDATASOURCE|OPENQUERY|OPENXML|BULK|COPY|' .
            'PG_READ_FILE|PG_READ_BINARY_FILE|PG_LS_DIR|PG_LS_\w+|PG_STAT_FILE|PG_RELOAD_CONF|PG_TERMINATE_BACKEND|PG_CANCEL_BACKEND|PG_ROTATE_LOGFILE|' .
            'LO_IMPORT|LO_EXPORT|LO_FROM_BYTEA|LO_PUT|LO_GET|LO_CREAT|LO_CREATE|LO_UNLINK|' .
            'DBLINK|DBLINK_\w+|' .
            'XP_CMDSHELL|XP_DIRTREE|XP_SUBDIRS|XP_FILEEXIST|XP_REGREAD|SP_OACREATE|SP_CONFIGURE|SP_EXECUTESQL' .
            ')\b|\bFOR\s+(?:UPDATE|SHARE|NO\s+KEY\s+UPDATE|KEY\s+SHARE)\b|\bLOCK\s+IN\s+SHARE\s+MODE\b/i';

        foreach ([false, true] as $backslashEscapes) {
            $validationSql = self::sanitizeSqlForValidation($sql, $backslashEscapes);
            if ($validationSql === null) {
                throw new InvalidArgumentException('Only read-only SELECT or WITH queries are permitted on external connections');
            }

            if (substr_count(rtrim($validationSql, "; \t\r\n"), ';') > 0) {
                throw new InvalidArgumentException('Multiple SQL statements in a single query are not allowed');
            }

            if (!preg_match('/^(SELECT|WITH)\b/i', $validationSql)) {
                throw new InvalidArgumentException('Only read-only SELECT or WITH queries are permitted on external connections');
            }

            if (preg_match($forbiddenPattern, $validationSql)) {
                throw new InvalidArgumentException('Only read-only SELECT or WITH queries are permitted on external connections');
            }
        }
    }

    /**
     * Blocks cloud metadata, link-local, unspecified, and (unless explicitly opted in)
     * loopback / local-interface targets for external DB connections.
     */
    public static function validateTargetHost(string $host, bool $resolveDns = true): string
    {
        $clean = trim($host, " \t\n\r\0\x0B[]");
        $lower = strtolower(rtrim($clean, '.'));
        if ($lower === '') {
            throw new InvalidArgumentException(t('external_dbs.err_host'));
        }

        // Always reject cloud metadata and unspecified hostnames regardless of env flags.
        if (in_array($lower, ['0.0.0.0', '::', '169.254.169.254', '100.100.100.200', 'metadata.google.internal', 'metadata.goog'], true)) {
            throw new InvalidArgumentException('Metadata and unspecified addresses are blocked for external databases.');
        }

        $envAllowLoopback = function_exists('portalEnv') ? (string) portalEnv('ALLOW_LOOPBACK_EXTERNAL_DB', '') : (string) (getenv('ALLOW_LOOPBACK_EXTERNAL_DB') ?: '');
        $allowLoopback = ($envAllowLoopback === '1')
            || ($envAllowLoopback === '' && defined('DB_NAME') && DB_NAME === 'asterisk_test');

        if (!$allowLoopback && ($lower === 'localhost' || $lower === 'localhost.localdomain' || str_ends_with($lower, '.localhost'))) {
            throw new InvalidArgumentException('Loopback hosts are blocked for external databases.');
        }

        $localIfaces = [];
        if (!$allowLoopback && function_exists('net_get_interfaces')) {
            foreach (@net_get_interfaces() ?: [] as $iface) {
                foreach ($iface['unicast'] ?? [] as $u) {
                    if (!empty($u['address'])) {
                        $localIfaces[strtolower((string) $u['address'])] = true;
                    }
                }
            }
        }

        $checkIp = static function (string $ip) use ($allowLoopback, $localIfaces): void {
            $bin = @inet_pton($ip);
            if ($bin === false) {
                throw new InvalidArgumentException('Invalid external database IP address.');
            }
            if (strlen($bin) === 16) {
                if (substr($bin, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
                    $mapped = @inet_ntop(substr($bin, 12));
                    if (is_string($mapped)) {
                        $ip = $mapped;
                        $bin = @inet_pton($ip);
                    }
                }
            }
            if ($bin === false) {
                throw new InvalidArgumentException('Invalid external database IP address.');
            }
            if (strlen($bin) === 16) {
                $b0 = ord($bin[0]);
                $b1 = ord($bin[1]);
                // Always block unspecified ::, link-local fe80::/10, AWS IPv6 IMDS fd00:ec2::/32
                if ($bin === str_repeat("\x00", 16)
                    || ($b0 === 0xFE && ($b1 & 0xC0) === 0x80)
                    || substr($bin, 0, 4) === "\xfd\x00\x0e\xc2") {
                    throw new InvalidArgumentException('Link-local, metadata, and unspecified addresses are blocked for external databases.');
                }
                if (!$allowLoopback && ($bin === str_repeat("\x00", 15) . "\x01" || isset($localIfaces[strtolower($ip)]))) {
                    throw new InvalidArgumentException('Loopback and local host addresses are blocked for external databases.');
                }
                return;
            }
            $b = array_values(unpack('C4', $bin) ?: []);
            if (count($b) !== 4) {
                throw new InvalidArgumentException('Invalid external database IP address.');
            }
            // Always block 0.0.0.0/8, 169.254.0.0/16 (IMDS/link-local), 100.100.100.200 (Alibaba IMDS)
            if ($b[0] === 0 || ($b[0] === 169 && $b[1] === 254) || $ip === '100.100.100.200') {
                throw new InvalidArgumentException('Link-local, metadata, and unspecified addresses are blocked for external databases.');
            }
            if (!$allowLoopback && ($b[0] === 127 || isset($localIfaces[strtolower($ip)]))) {
                throw new InvalidArgumentException('Loopback and local host addresses are blocked for external databases.');
            }
        };

        if (filter_var($clean, FILTER_VALIDATE_IP) !== false) {
            $checkIp($clean);
            return $clean;
        }
        // 0x7f000001 and the like: no address for gethostbynamel(), 127.0.0.1 for the driver.
        require_once dirname(__DIR__) . '/core/ProxyTrust.php';
        if (ProxyTrust::isNonCanonicalIpv4($lower)) {
            throw new InvalidArgumentException(t('external_dbs.err_host'));
        }

        if (!$resolveDns) {
            return $clean;
        }

        $ips = [];
        $v4 = @gethostbynamel($clean);
        if (is_array($v4)) {
            $ips = array_merge($ips, $v4);
        }
        $v6 = @dns_get_record($clean, DNS_AAAA);
        if (is_array($v6)) {
            foreach ($v6 as $rec) {
                if (!empty($rec['ipv6']) && is_string($rec['ipv6'])) {
                    $ips[] = $rec['ipv6'];
                }
            }
        }
        // A name with no address here is not checked, so it is not connected to either.
        if ($ips === []) {
            throw new InvalidArgumentException(t('external_dbs.err_host'));
        }
        foreach ($ips as $ip) {
            $checkIp($ip);
        }
        return $ips[0];
    }

    /**
     * Builds and returns a connected PDO instance for the given config.
     * Read-only unless $forWrite: only DataSourceService::write() asks for that, and only
     * on a connection where "Allow writing" is on.
     *
     * @param array<string, mixed> $config
     */
    public static function connect(array $config, bool $forWrite = false): PDO
    {
        $driver = strtolower(trim((string)($config['driver'] ?? 'mysql')));
        $host = trim((string)($config['host'] ?? 'localhost'));
        $port = (isset($config['port']) && $config['port'] !== '') ? (int)$config['port'] : self::defaultPort($driver);
        $dbName = trim((string)($config['database_name'] ?? ''));
        $username = trim((string)($config['username'] ?? ''));
        $timeout = max(1, min(10, (int)($config['timeout_sec'] ?? 3)));
        $charset = trim((string)($config['charset'] ?? 'utf8mb4'));

        // Handle password decryption
        $password = '';
        if (isset($config['password'])) {
            $password = (string)$config['password'];
        } elseif (!empty($config['password_encrypted'])) {
            $password = SecretBox::decrypt((string)$config['password_encrypted']);
        }

        if (!array_key_exists($driver, self::SUPPORTED_DRIVERS)
            || !preg_match('/^[A-Za-z0-9.:\[\]-]{1,253}$/', $host)
            || !preg_match('/^[A-Za-z0-9_$.-]{1,64}$/', $dbName)) {
            throw new InvalidArgumentException(t('external_dbs.err_settings'));
        }
        $validatedIp = self::validateTargetHost($host, true);
        // When TLS verification is not required, connect directly to the validated IP to avoid DNS rebinding
        // and prevent MySQL's `localhost` Unix-socket shortcut.
        $connectHost = (($config['ssl_mode'] ?? 'prefer') === 'require' || filter_var($validatedIp, FILTER_VALIDATE_IP) === false)
            ? $host
            : (str_contains($validatedIp, ':') ? "[{$validatedIp}]" : $validatedIp);
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => $timeout,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];
        $ms = self::STATEMENT_TIMEOUT_MS;
        if ($driver === 'mssql') {
            $mssql = self::mssqlDsn(['host' => $connectHost] + $config);
            // pdo_dblib rejects PDO::ATTR_EMULATE_PREPARES => false; FreeTDS pdo_odbc needs emulation for :named params.
            $mssqlOptions = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => $timeout,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ];
            $pdo = new PDO($mssql['dsn'], $username, $password, $mssqlOptions);
            $pdo->exec('SET LOCK_TIMEOUT ' . $ms);
            return $pdo;
        }
        if ($driver === 'pgsql') {
            $ssl = in_array($config['ssl_mode'] ?? 'prefer', ['disable', 'prefer', 'require'], true) ? $config['ssl_mode'] : 'prefer';
            $pdo = new PDO("pgsql:host={$connectHost};port={$port};dbname={$dbName};sslmode={$ssl}", $username, $password, $options);
            // Read-only (unless writing was allowed) and time-boxed, whatever rights the account has.
            if (!$forWrite) {
                $pdo->exec('SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY');
            }
            $pdo->exec("SET statement_timeout = {$ms}");
            return $pdo;
        }
        $charset = in_array($charset, ['utf8mb4', 'utf8', 'latin1', 'latin5'], true) ? $charset : 'utf8mb4';
        $options[\Pdo\Mysql::ATTR_MULTI_STATEMENTS] = false;
        $options[\Pdo\Mysql::ATTR_LOCAL_INFILE] = false;
        if (($config['ssl_mode'] ?? '') === 'require') {
            $options[\Pdo\Mysql::ATTR_SSL_CA] = '/etc/ssl/certs/ca-certificates.crt';
            $options[\Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT] = true;
        }
        $pdo = new PDO("mysql:host={$connectHost};port={$port};dbname={$dbName};charset={$charset}", $username, $password, $options);
        if (!$forWrite) {
            $pdo->exec('SET SESSION TRANSACTION READ ONLY');
        }
        // MariaDB counts in seconds, MySQL in ms; whichever the server knows.
        try {
            $pdo->exec('SET SESSION max_statement_time = ' . ($ms / 1000));
        } catch (\Throwable $e) {
            try {
                $pdo->exec("SET SESSION max_execution_time = {$ms}");
            } catch (\Throwable $e2) {
                // an old server without either: the connect timeout still applies
            }
        }
        return $pdo;
    }
}
