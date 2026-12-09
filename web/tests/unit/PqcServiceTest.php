<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/services/PqcService.php';
require_once dirname(__DIR__, 2) . '/src/services/AsteriskSettingsService.php';
require_once dirname(__DIR__, 2) . '/src/services/TransportService.php';
require_once dirname(__DIR__, 2) . '/src/services/BackupService.php';
require_once dirname(__DIR__, 2) . '/src/services/VpnService.php';
require_once dirname(__DIR__, 2) . '/src/services/ReverseProxyService.php';
require_once dirname(__DIR__, 2) . '/src/services/health/HealthChecks.php';
require_once dirname(__DIR__, 2) . '/src/sync/SyncTransports.php';

final class PqcServiceTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = getDB();
    }

    protected function tearDown(): void
    {
        PrivHelper::$fake = null;
        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
    }

    public function testCurveAndProtocolPolicyMappings(): void
    {
        $this->assertSame(PqcService::HYBRID_CURVES, PqcService::proxyCurves('hybrid'));
        $this->assertSame(PqcService::STRICT_TLS13_CURVES, PqcService::proxyCurves('strict_tls13'));
        $this->assertSame(PqcService::CLASSICAL_CURVES, PqcService::proxyCurves('classical'));

        $this->assertSame('TLSv1.2 TLSv1.3', PqcService::proxyProtocols('hybrid'));
        $this->assertSame('TLSv1.3', PqcService::proxyProtocols('strict_tls13'));
        $this->assertSame('-all +TLSv1.2 +TLSv1.3', PqcService::apacheProtocols('hybrid'));
        $this->assertSame('-all +TLSv1.3', PqcService::apacheProtocols('strict_tls13'));
    }

    public function testApplyPoliciesPersistsOnlyAfterHelperSuccess(): void
    {
        $this->db->beginTransaction();
        $calls = [];
        PrivHelper::$fake = function (array $args) use (&$calls): array {
            $calls[] = $args;
            if ($args === ['tls-policy', 'apply-web', 'strict_tls13']) {
                return ['success' => true, 'output' => json_encode(['mode' => 'strict_tls13'])];
            }
            if ($args === ['tls-policy', 'apply-turns', 'tls13_only']) {
                return ['success' => true, 'output' => json_encode(['mode' => 'tls13_only', 'applied' => true])];
            }
            return ['success' => false, 'output' => 'unexpected'];
        };

        $res = PqcService::applyPolicies('strict_tls13', 'tls13_only');
        $this->assertTrue($res['success']);
        $this->assertSame('strict_tls13', PqcService::webMode());
        $this->assertSame('tls13_only', PqcService::turnsMode());
        $this->assertCount(2, $calls);

        // Refusal from helper must not overwrite saved policy
        PrivHelper::$fake = static fn(): array => ['success' => false, 'output' => 'apache2ctl -t failed'];
        $fail = PqcService::applyWebPolicy('classical');
        $this->assertFalse($fail['success']);
        $this->assertSame('strict_tls13', PqcService::webMode());

        // Invalid policy mode rejected before invoking PrivHelper
        $invalid = PqcService::applyWebPolicy('bogus');
        $this->assertFalse($invalid['success']);
    }

    public function testProbeStatusValidatesTargetAllowlistAndParsesOutput(): void
    {
        $blocked = PqcService::probeStatus('169.254.169.254', 443, 'http/1.1');
        $this->assertFalse($blocked['ok']);

        $badAlpn = PqcService::probeStatus('127.0.0.1', 443, 'evil-proto');
        $this->assertFalse($badAlpn['ok']);

        $seen = [];
        PrivHelper::$fake = function (array $args) use (&$seen): array {
            $seen = $args;
            return [
                'success' => true,
                'output' => json_encode([
                    'ok' => true,
                    'host' => '127.0.0.1',
                    'port' => 443,
                    'protocol' => 'TLSv1.3',
                    'cipher' => 'TLS_AES_256_GCM_SHA384',
                    'group' => 'X25519MLKEM768',
                    'pq_negotiated' => true,
                ]),
            ];
        };
        $ok = PqcService::probeStatus('127.0.0.1', 443, 'http/1.1');
        $this->assertSame(['tls-policy', 'probe', '127.0.0.1', '443', 'http/1.1'], $seen);
        $this->assertTrue($ok['ok']);
        $this->assertTrue($ok['pq_negotiated']);
        $this->assertSame('hybrid', $ok['group'] === 'X25519MLKEM768' ? 'hybrid' : 'classical');

        $parsedStatus = PqcService::parseStatusPayload(
            ['openssl_version' => 'OpenSSL 3.5.5', 'pq_kem_supported' => true, 'turns_tls13_supported' => false],
            'hybrid',
            'default'
        );
        $this->assertTrue($parsedStatus['status_available']);
        $this->assertFalse($parsedStatus['turns_tls13_supported']);
    }

    public function testAgeCapabilityAndDualIdentityClassification(): void
    {
        $cap12 = PqcService::parseAgeCapability('v1.2.1', "Usage:\n    age-keygen [-o OUTPUT]\n");
        $this->assertTrue($cap12['installed']);
        $this->assertFalse($cap12['pq_supported']);
        $this->assertSame('X25519', $cap12['scheme']);

        $cap13 = PqcService::parseAgeCapability('v1.3.0', "Flags:\n    -pq    Generate post-quantum key\n");
        $this->assertTrue($cap13['installed']);
        $this->assertTrue($cap13['pq_supported']);
        $this->assertSame('ML-KEM-768 + X25519', $cap13['scheme']);

        $classical = 'AGE-SECRET-KEY-1' . str_repeat('Q', 58);
        $pq = 'AGE-SECRET-KEY-PQ-1' . str_repeat('Q', 120);
        $this->assertTrue(PqcService::isValidAgeIdentity($classical));
        $this->assertTrue(PqcService::isValidAgeIdentity($pq));
        $this->assertFalse(PqcService::isValidAgeIdentity('AGE-SECRET-KEY-1' . str_repeat('Q', 57)));
        $this->assertFalse(PqcService::isValidAgeIdentity('AGE-SECRET-KEY-PQ-1bad!'));
        $this->assertSame('x25519', PqcService::classifyAgeKey($classical));
        $this->assertSame('pq', PqcService::classifyAgeKey($pq));
    }

    public function testBackupServiceKeygenAndStorageAcceptsBothKeyFormats(): void
    {
        $pqSecret = 'AGE-SECRET-KEY-PQ-1' . str_repeat('Q', 120);
        PrivHelper::$fake = function (array $args): array {
            if ($args === ['backup', 'storage-keygen', 'x25519']) {
                return [
                    'success' => true,
                    'output' => json_encode([
                        'recipient' => 'age1classical',
                        'key_type' => 'x25519',
                        'pq_supported' => false,
                        'age_version' => 'v1.2.1',
                        'secret' => 'AGE-SECRET-KEY-1' . str_repeat('Q', 58),
                    ]),
                ];
            }
            if ($args[1] === 'storage-configure') {
                return ['success' => true, 'output' => ''];
            }
            return ['success' => false, 'output' => 'bad call'];
        };

        $keygen = BackupService::storageAction('storage-keygen', ['scheme' => 'x25519']);
        $this->assertTrue($keygen['success']);
        $this->assertSame('x25519', $keygen['key']['key_type']);

        $badScheme = BackupService::storageAction('storage-keygen', ['scheme' => 'rsa']);
        $this->assertFalse($badScheme['success']);

        $validPqSave = BackupService::storageAction('storage-configure', [
            'type' => 'none',
            'mode' => 'archive',
            'encrypted' => '1',
            'identity' => $pqSecret,
        ]);
        $this->assertTrue($validPqSave['success']);
    }

    public function testAsteriskSettingsBumpsTransportsChangedAtWhenTlsMethodChanges(): void
    {
        $this->db->beginTransaction();
        $previousPending = $_SESSION['pending_sync_marked'] ?? null;
        try {
            $before = AsteriskSettingsService::defaults()['pjsip_tls_method'];
            $this->assertSame('tlsv1_2', $before);

            setSystemSetting('transports_changed_at', '100');
            $res = AsteriskSettingsService::saveSettings([
                'csrf_token' => getCSRFToken(),
                'pjsip_tls_method' => 'tlsv1_3',
            ]);
            $this->assertTrue($res['success'], $res['error'] ?? '');
            $afterChangedAt = (int) getSystemSetting('transports_changed_at', '0');
            $this->assertGreaterThan(100, $afterChangedAt);
        } finally {
            if ($previousPending === null) {
                unset($_SESSION['pending_sync_marked']);
            } else {
                $_SESSION['pending_sync_marked'] = $previousPending;
            }
        }
    }

    public function testCustomTransportTlsMethodNormalizationAndSyncOverride(): void
    {
        $this->assertNull(TransportService::normalizeTlsMethod('udp', 'tlsv1_3'));
        $this->assertNull(TransportService::normalizeTlsMethod('tls', ''));
        $this->assertSame('tlsv1_3', TransportService::normalizeTlsMethod('tls', 'tlsv1_3'));

        $inherit = buildCustomTransport(
            ['name' => 't-inherit', 'protocol' => 'tls', 'bind_addr' => '0.0.0.0', 'port' => 5071, 'external_address' => '', 'tls_method' => null],
            '',
            '',
            '/c.pem',
            '/k.pem',
            'tlsv1_2'
        );
        $this->assertStringContainsString("method=tlsv1_2\n", $inherit);

        $override = buildCustomTransport(
            ['name' => 't-pq', 'protocol' => 'tls', 'bind_addr' => '0.0.0.0', 'port' => 5072, 'external_address' => '', 'tls_method' => 'tlsv1_3'],
            '',
            '',
            '/c.pem',
            '/k.pem',
            'tlsv1_2'
        );
        $this->assertStringContainsString("method=tlsv1_3\n", $override);

        $invalid = buildCustomTransport(
            ['name' => 't-bad', 'protocol' => 'tls', 'bind_addr' => '0.0.0.0', 'port' => 5073, 'external_address' => '', 'tls_method' => "tlsv1_3\nevil=1"],
            '',
            '',
            '/c.pem',
            '/k.pem',
            'tlsv1_2'
        );
        $this->assertStringContainsString("method=tlsv1_2\n", $invalid);
        $this->assertStringNotContainsString('evil=1', $invalid);
    }

    public function testReverseProxyConsumesPqcPolicy(): void
    {
        $nginxHybrid = ReverseProxyService::generateProxyConfig('nginx', 'pbx.example.com', '127.0.0.1', 80, 'edge', 443, 'hybrid');
        $this->assertStringContainsString('ssl_protocols TLSv1.2 TLSv1.3;', $nginxHybrid);
        $this->assertStringContainsString('ssl_ecdh_curve ' . PqcService::HYBRID_CURVES . ';', $nginxHybrid);

        $nginxStrict = ReverseProxyService::generateProxyConfig('nginx', 'pbx.example.com', '127.0.0.1', 80, 'edge', 443, 'strict_tls13');
        $this->assertStringContainsString('ssl_protocols TLSv1.3;', $nginxStrict);
        $this->assertStringContainsString('ssl_ecdh_curve ' . PqcService::STRICT_TLS13_CURVES . ';', $nginxStrict);

        $apacheClassical = ReverseProxyService::generateProxyConfig('apache', 'pbx.example.com', '127.0.0.1', 80, 'edge', 443, 'classical');
        $this->assertStringContainsString('SSLProtocol -all +TLSv1.2 +TLSv1.3', $apacheClassical);
        $this->assertStringContainsString('SSLOpenSSLConfCmd Groups ' . PqcService::CLASSICAL_CURVES, $apacheClassical);
    }

    public function testHealthChecksTlsPqcEvaluationStates(): void
    {
        $this->assertArrayHasKey('tls_pqc', HealthChecks::DEFAULTS);

        $ok = HealthChecks::tlsPqcStatus([
            'status_available' => true,
            'web_mode' => 'hybrid',
            'pq_kem_supported' => true,
            'supported_pq_groups' => ['X25519MLKEM768'],
            'web_policy_file_present' => true,
            'web_groups' => PqcService::HYBRID_CURVES,
            'turns_has_ec_curve_name' => false,
        ]);
        $this->assertSame('ok', $ok[0]);

        $failTurn = HealthChecks::tlsPqcStatus(['turns_has_ec_curve_name' => true]);
        $this->assertSame('fail', $failTurn[0]);

        $infoClassical = HealthChecks::tlsPqcStatus(['status_available' => true, 'web_mode' => 'classical', 'turns_has_ec_curve_name' => false]);
        $this->assertSame('info', $infoClassical[0]);

        $warnMissing = HealthChecks::tlsPqcStatus([
            'status_available' => true,
            'web_mode' => 'hybrid',
            'pq_kem_supported' => true,
            'web_policy_file_present' => false,
            'turns_has_ec_curve_name' => false,
        ]);
        $this->assertSame('warn', $warnMissing[0]);
    }

    public function testVpnRotatePeerPskTargetsWireGuardPublicKey(): void
    {
        $pub = str_repeat('A', 43) . '=';
        $calls = [];
        PrivHelper::$fake = function (array $args) use (&$calls, $pub): array {
            $calls[] = $args;
            if ($args === ['vpn', 'status']) {
                return [
                    'success' => true,
                    'output' => json_encode([
                        'caps' => ['wg' => true, 'ovpn' => true],
                        'server' => [
                            'type' => 'wg',
                            'peers' => [['id' => 7, 'name' => 'Laptop', 'ip' => '10.99.0.2', 'public' => $pub, 'has_psk' => true]],
                        ],
                        'tunnels' => [],
                    ]),
                ];
            }
            if ($args === ['vpn', 'peer-rotate-psk', 'aipbxs0', $pub]) {
                return ['success' => true, 'output' => json_encode(['rotated' => true, 'has_psk' => true])];
            }
            return ['success' => false, 'output' => 'unexpected'];
        };

        $res = VpnService::rotatePeerPsk([
            'csrf_token' => getCSRFToken(),
            'peer_id' => 7,
        ]);
        $this->assertTrue($res['success']);
        $this->assertContains(['vpn', 'peer-rotate-psk', 'aipbxs0', $pub], $calls);
    }
}
