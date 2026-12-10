<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ExternalDbServiceTest extends TestCase
{
    private ?int $connectionId = null;

    protected function setUp(): void
    {
        parent::setUp();
        getDB()->exec('DELETE FROM pbx_external_dbs');
    }

    protected function tearDown(): void
    {
        if ($this->connectionId !== null) {
            ExternalDbService::deleteConnection($this->connectionId);
        }
        parent::tearDown();
    }

    public function testValidationFailsOnInvalidDriverOrEmptyName(): void
    {
        $res = ExternalDbService::saveConnection([
            'name' => '',
            'driver' => 'oracle_unsupported',
            'host' => '',
            'database_name' => '',
        ]);

        $this->assertFalse($res['ok']);
        $this->assertArrayHasKey('name', $res['errors']);
        $this->assertArrayHasKey('driver', $res['errors']);
        $this->assertArrayHasKey('database_name', $res['errors']);
    }

    public function testSaveAndRetrieveConnectionWithEncryptedPassword(): void
    {
        $save = ExternalDbService::saveConnection([
            'name' => 'CRM Database',
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => 3306,
            'database_name' => 'crm_db',
            'username' => 'crm_reader',
            'password' => 'SuperSecret123',
            'timeout_sec' => 3,
            'is_active' => 1,
        ], 1);

        $this->assertTrue($save['ok']);
        $this->connectionId = (int)$save['id'];
        $this->assertGreaterThan(0, $this->connectionId);

        $row = ExternalDbRepository::findById($this->connectionId);
        $this->assertNotNull($row);
        $this->assertSame('CRM Database', $row['name']);
        $this->assertNotSame('SuperSecret123', $row['password_encrypted']);
        $this->assertStringStartsWith('sb1:', (string)$row['password_encrypted']);

        // Decryption test
        $decrypted = SecretBox::decrypt((string)$row['password_encrypted']);
        $this->assertSame('SuperSecret123', $decrypted);

        // Edit without changing password
        $edit = ExternalDbService::saveConnection([
            'id' => $this->connectionId,
            'name' => 'CRM Database v2',
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => 3306,
            'database_name' => 'crm_db',
            'username' => 'crm_reader',
            'password' => '', // Blank should keep existing
        ]);
        $this->assertTrue($edit['ok']);

        $row2 = ExternalDbRepository::findById($this->connectionId);
        $this->assertSame('CRM Database v2', $row2['name']);
        $this->assertSame('SuperSecret123', SecretBox::decrypt((string)$row2['password_encrypted']));
    }

    public function testExecuteQueryGuardRejectsMutationsAndMultiStatements(): void
    {
        $save = ExternalDbService::saveConnection([
            'name' => 'Test MySQL',
            'driver' => 'mysql',
            'host' => getenv('DB_HOST') ?: '127.0.0.1',
            'port' => (int)(getenv('DB_PORT') ?: 3306),
            'database_name' => getenv('DB_NAME') ?: 'asterisk_test',
            'username' => getenv('DB_USER') ?: 'root',
            'password' => getenv('DB_PASS') ?: '',
            'is_active' => 1,
        ]);
        $this->assertTrue($save['ok']);
        $this->connectionId = (int)$save['id'];

        // Mutation queries must throw InvalidArgumentException
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only read-only SELECT or WITH queries are permitted');
        ExternalDbService::executeQuery($this->connectionId, 'DELETE FROM pbx_external_dbs WHERE 1=1');
    }

    public function testExecuteQueryGuardRejectsMultiStatements(): void
    {
        $save = ExternalDbService::saveConnection([
            'name' => 'Test MySQL 2',
            'driver' => 'mysql',
            'host' => getenv('DB_HOST') ?: '127.0.0.1',
            'port' => (int)(getenv('DB_PORT') ?: 3306),
            'database_name' => getenv('DB_NAME') ?: 'asterisk_test',
            'username' => getenv('DB_USER') ?: 'root',
            'password' => getenv('DB_PASS') ?: '',
            'is_active' => 1,
        ]);
        $this->assertTrue($save['ok']);
        $this->connectionId = (int)$save['id'];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Multiple SQL statements in a single query are not allowed');
        ExternalDbService::executeQuery($this->connectionId, 'SELECT 1; DROP TABLE pbx_external_dbs;');
    }

    public function testTestConnectionWithMysql(): void
    {
        $res = ExternalDbService::testConnection([
            'driver' => 'mysql',
            'host' => getenv('DB_HOST') ?: '127.0.0.1',
            'port' => (int)(getenv('DB_PORT') ?: 3306),
            'database_name' => getenv('DB_NAME') ?: 'asterisk_test',
            'username' => getenv('DB_USER') ?: 'root',
            'password' => getenv('DB_PASS') ?: '',
        ]);

        $this->assertTrue($res['ok'], 'Connection failed: ' . $res['message']);
        $this->assertStringContainsString('Connection successful', $res['message']);
        $this->assertGreaterThanOrEqual(0, $res['latency_ms']);
    }

    public function testExecuteSelectQuerySuccessfully(): void
    {
        $save = ExternalDbService::saveConnection([
            'name' => 'Test MySQL Query',
            'driver' => 'mysql',
            'host' => getenv('DB_HOST') ?: '127.0.0.1',
            'port' => (int)(getenv('DB_PORT') ?: 3306),
            'database_name' => getenv('DB_NAME') ?: 'asterisk_test',
            'username' => getenv('DB_USER') ?: 'root',
            'password' => getenv('DB_PASS') ?: '',
            'is_active' => 1,
        ]);
        $this->assertTrue($save['ok']);
        $this->connectionId = (int)$save['id'];

        $rows = ExternalDbService::executeQuery($this->connectionId, "SELECT 123 AS test_col, '#vip' AS tag_col");
        $this->assertCount(1, $rows);
        $this->assertSame(123, (int)$rows[0]['test_col']);
        $this->assertSame('#vip', (string)$rows[0]['tag_col']);
    }

    public function testMssqlDriverIsSupportedAndDefaultsPort1433(): void
    {
        $this->assertArrayHasKey('mssql', ExternalDbService::SUPPORTED_DRIVERS);
        $this->assertSame(1433, ExternalDbService::defaultPort('mssql'));

        $save = ExternalDbService::saveConnection([
            'name' => 'ERP MSSQL',
            'driver' => 'mssql',
            'host' => 'sql.example.com',
            'database_name' => 'erp_db',
            'username' => 'erp_ro',
            'password' => 'Secret123',
            'ssl_mode' => 'require',
            'is_active' => 1,
        ], 1);

        $this->assertTrue($save['ok']);
        $this->connectionId = (int)$save['id'];
        $row = ExternalDbRepository::findById($this->connectionId);
        $this->assertNotNull($row);
        $this->assertSame('mssql', $row['driver']);
        $this->assertSame(1433, (int)$row['port']);
        $this->assertSame('require', $row['ssl_mode']);
    }

    public function testMssqlDsnSelectionAndMissingDriverError(): void
    {
        $cfg = [
            'host' => 'sql.example.com',
            'port' => 1433,
            'database_name' => 'crm_db',
            'ssl_mode' => 'prefer',
        ];

        $dblib = ExternalDbService::mssqlDsn($cfg, true, true);
        $this->assertSame('dblib', $dblib['backend']);
        $this->assertSame('dblib:host=sql.example.com:1433;dbname=crm_db;charset=UTF-8', $dblib['dsn']);

        $odbcPrefer = ExternalDbService::mssqlDsn($cfg, false, true);
        $this->assertSame('odbc', $odbcPrefer['backend']);
        $this->assertSame('odbc:Driver=FreeTDS;Server=sql.example.com;Port=1433;Database=crm_db;TDS_Version=7.4', $odbcPrefer['dsn']);

        $odbcRequire = ExternalDbService::mssqlDsn(['ssl_mode' => 'require'] + $cfg, false, true);
        $this->assertSame('odbc', $odbcRequire['backend']);
        $this->assertSame('odbc:Driver=FreeTDS;Server=sql.example.com;Port=1433;Database=crm_db;TDS_Version=7.4;Encrypt=Yes', $odbcRequire['dsn']);

        // ssl_mode=require must still choose encrypted ODBC even when pdo_dblib is also present
        $requireWithBoth = ExternalDbService::mssqlDsn(['ssl_mode' => 'require'] + $cfg, true, true);
        $this->assertSame('odbc', $requireWithBoth['backend']);
        $this->assertStringContainsString(';Encrypt=Yes', $requireWithBoth['dsn']);

        // ssl_mode=require must refuse silent cleartext downgrade to pdo_dblib when pdo_odbc is unavailable
        try {
            ExternalDbService::mssqlDsn(['ssl_mode' => 'require'] + $cfg, true, false);
            $this->fail('Expected RuntimeException when ssl_mode=require without pdo_odbc');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('pdo_odbc', $e->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('php-sybase');
        $this->expectExceptionMessage('tdsodbc');
        ExternalDbService::mssqlDsn($cfg, false, false);
    }

    public function testAssertReadOnlyQueryBlocksMssqlSideEffectsAndCommentTricks(): void
    {
        // Valid queries must continue to pass
        ExternalDbService::assertReadOnlyQuery("SELECT id, 'INTO' AS note, 'EXEC' AS op FROM customers WHERE executed_at >= '2026-01-01'");
        ExternalDbService::assertReadOnlyQuery('WITH c AS (SELECT id FROM customers) SELECT id FROM c');

        $blocked = [
            'SELECT * INTO #tmp FROM sys_users',
            'SELECT id INTO dbo.shadow FROM customers',
            'WITH c AS (SELECT * INTO t2 FROM t1) SELECT * FROM c',
            'EXEC sp_who',
            "EXECUTE('DROP TABLE users')",
            "SELECT * FROM OPENROWSET('SQLNCLI', 'Server=evil;', 'SELECT 1')",
            "SELECT * FROM OPENDATASOURCE('SQLNCLI', 'Data Source=evil')",
            "SELECT * FROM OPENROWSET(BULK '/etc/passwd', SINGLE_CLOB) AS x",
            "SELECT /* ' */ * INTO evil FROM users /* ' */",
            "SELECT * FROM customers /*!50000 INTO OUTFILE '/tmp/pwn' */",
            "SELECT \$\$ ; DROP TABLE sys_users; \$\$",
            "SELECT \$tag\$ ; DROP TABLE sys_users; \$tag\$",
            "SELECT 'a\\' ; DROP TABLE sys_users -- '",
            "SELECT * FROM customers FOR UPDATE",
            "SELECT * FROM pg_read_file('/etc/passwd')",
        ];

        foreach ($blocked as $sql) {
            try {
                ExternalDbService::assertReadOnlyQuery($sql);
                $this->fail('Expected InvalidArgumentException for: ' . $sql);
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }
}
