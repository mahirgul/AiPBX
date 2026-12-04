<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ProviderAuditTest extends TestCase
{
    public function testSignedProviderTokenChecksClaimsAndSigningKeyScope(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $this->assertNotFalse($key);
        $details = openssl_pkey_get_details($key);
        $b64 = static fn(string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $issuer = 'https://provider.test';
        $url = $issuer . '/keys';
        $provider = 'test-provider-token';
        $cacheKey = hash('sha256', $url);
        $jwk = ['kty' => 'RSA', 'kid' => 'test-key', 'n' => $b64($details['rsa']['n']), 'e' => $b64($details['rsa']['e'])];
        $sign = static function (array $claims) use ($key, $b64): string {
            $input = $b64('{"alg":"RS256","kid":"test-key"}') . '.' . $b64(json_encode($claims, JSON_THROW_ON_ERROR));
            openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256);
            return $input . '.' . $b64($signature);
        };

        PluginManager::kvSet($provider, 'signing_keys', $cacheKey, ['keys' => [$jwk], 'checked' => time(), 'expires' => time() + 60]);
        try {
            $claims = ['iss' => $issuer, 'sub' => 'subject', 'aud' => 'client', 'exp' => time() + 60, 'nonce' => 'one-time'];
            $token = $sign($claims);
            $this->assertSame($claims, OidcAuthService::verifyProviderToken($token, 'client', $url, $issuer, $provider, 'one-time'));
            $this->assertNull(OidcAuthService::verifyProviderToken($token, 'another-client', $url, $issuer, $provider, 'one-time'));
            $this->assertNull(OidcAuthService::verifyProviderToken($token, 'client', $url, $issuer, $provider, 'wrong'));
            $this->assertNull(OidcAuthService::verifyProviderToken($token, 'client', $url, $issuer, $provider, 'one-time', static fn(array $key): bool => false));
            $expired = $sign(['exp' => time() - 1] + $claims);
            $this->assertNull(OidcAuthService::verifyProviderToken($expired, 'client', $url, $issuer, $provider, 'one-time'));
        } finally {
            getDB()->prepare('DELETE FROM sys_plugin_kv WHERE plugin_slug = ?')->execute([$provider]);
        }
    }

    public function testVoicemailMessageKeySurvivesFileRenamingAndDistinguishesSameSecond(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'vm-audit-');
        try {
            file_put_contents($path, "[message]\norigtime=100\nmsg_id=100-01\n");
            $a = VoicemailAiService::messageKey($path, 100);
            file_put_contents($path, "[message]\norigtime=100\nmsg_id=100-02\n");
            $b = VoicemailAiService::messageKey($path, 100);
            $this->assertNotSame($a, $b);
            file_put_contents($path, "[message]\norigtime=100\nmsg_id=100-01\n");
            $this->assertSame($a, VoicemailAiService::messageKey($path, 100));
            $this->assertSame('legacy:100', VoicemailAiService::messageKey('', 100));
        } finally {
            unlink($path);
        }
    }
    public function testAdditivePluginMigrationsResumeAndRejectForeignTables(): void
    {
        require_once dirname(__DIR__, 2) . '/src/core/PluginSchemaMigrations.php';
        $db = getDB();
        $db->exec('CREATE TEMPORARY TABLE plg_audit_probe (id INT PRIMARY KEY) ENGINE=InnoDB');
        $slug = 'schema-audit-test';
        $dir = sys_get_temp_dir() . '/schema-audit-' . bin2hex(random_bytes(6));
        mkdir($dir . '/migrations', 0700, true);
        $manifest = $dir . '/migrations/versions.json';
        $save = static function (string $table) use ($manifest): void {
            file_put_contents($manifest, json_encode([['version' => 1, 'steps' => [
                ['table' => $table, 'operation' => 'add_column', 'name' => 'note', 'type' => 'string'],
                ['table' => $table, 'operation' => 'add_index', 'name' => 'idx_note', 'columns' => ['note']],
            ]]], JSON_THROW_ON_ERROR));
        };
        try {
            $db->exec("INSERT INTO plg_audit_probe (id) VALUES (10)");
            $save('plg_audit_probe');
            $migrations = PluginSchemaMigrations::load($dir, ['plg_audit_probe']);
            $db->exec($migrations[1]['sql'][0]); // Simulate exit after the first DDL statement.
            PluginSchemaMigrations::apply($db, $slug, $migrations);
            PluginSchemaMigrations::apply($db, $slug, $migrations);
            $this->assertSame(10, (int) $db->query('SELECT id FROM plg_audit_probe')->fetchColumn());
            $this->assertSame([], PluginSchemaMigrations::pending($db, $slug, $migrations));
            $save('sys_users');
            $this->expectException(RuntimeException::class);
            PluginSchemaMigrations::load($dir, ['plg_audit_probe']);
        } finally {
            $db->prepare('DELETE FROM sys_plugin_schema_versions WHERE plugin_slug = ?')->execute([$slug]);
            $db->exec('DROP TEMPORARY TABLE plg_audit_probe');
            unlink($manifest);
            rmdir($dir . '/migrations');
            rmdir($dir);
        }
    }
}
