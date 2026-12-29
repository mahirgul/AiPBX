<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/AgiScriptService.php';

/** The FastAGI service serves Asterisk only: the connecting socket's owner decides. */
final class AgiPeerTest extends TestCase
{
    private const TCP = <<<'TXT'
  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode
   0: 0100007F:11DD 00000000:0000 0A 00000000:00000000 00:00000000 00000000     0        0 1 1 0 100 0 0 10 0
   1: 0100007F:11DD 0100007F:D431 01 00000000:00000000 00:00000000 00000000     0        0 2 1 0 20 4 30 10 -1
   2: 0100007F:D431 0100007F:11DD 01 00000000:00000000 00:00000000 00000000   117        0 3 1 0 20 4 30 10 -1
   3: 0100007F:D432 0100007F:11DD 01 00000000:00000000 00:00000000 00000000    33        0 4 1 0 20 4 30 10 -1
TXT;

    public function testTheClientEndOfTheConnectionGivesTheUid(): void
    {
        if (pack('L', 1) !== "\x01\x00\x00\x00") {
            $this->markTestSkipped('fixture written for a little-endian host');
        }
        $this->assertSame(117, AgiScriptService::peerUid('127.0.0.1:54321', '127.0.0.1:4573', [self::TCP]));
        $this->assertSame(33, AgiScriptService::peerUid('127.0.0.1:54322', '127.0.0.1:4573', [self::TCP]));
        $this->assertNull(AgiScriptService::peerUid('127.0.0.1:54323', '127.0.0.1:4573', [self::TCP]), 'unknown connection');
        $this->assertNull(AgiScriptService::peerUid('garbage', '127.0.0.1:4573', [self::TCP]));
        $this->assertNull(AgiScriptService::peerUid('127.0.0.1:99999', '127.0.0.1:4573', [self::TCP]));
    }

    public function testARealLoopbackConnectionIsOwnedByThisProcessUser(): void
    {
        if (!is_readable('/proc/net/tcp') || !function_exists('posix_getuid')) {
            $this->markTestSkipped('needs Linux /proc');
        }
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($server, $errstr);
        $client = stream_socket_client('tcp://' . stream_socket_get_name($server, false), $errno, $errstr, 2);
        $this->assertNotFalse($client, $errstr);
        $conn = stream_socket_accept($server, 2);
        $this->assertNotFalse($conn);
        try {
            $peer = (string) stream_socket_get_name($conn, true);
            $local = (string) stream_socket_get_name($conn, false);
            $this->assertSame(posix_getuid(), AgiScriptService::peerUid($peer, $local));
            $pw = posix_getpwnam(AgiScriptService::PEER_USER);
            $this->assertSame(is_array($pw) && $pw['uid'] === posix_getuid(), AgiScriptService::peerIsAsterisk($peer, $local), 'only the asterisk account is served');
        } finally {
            fclose($conn);
            fclose($client);
            fclose($server);
        }
    }

    public function testTheServerChecksThePeerBeforeForking(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../../bin/agi_server.php');
        $check = strpos($src, 'AgiScriptService::peerIsAsterisk(');
        $fork = strpos($src, 'pcntl_fork()');
        $this->assertNotFalse($check);
        $this->assertNotFalse($fork);
        $this->assertLessThan($fork, $check);
    }

    public function testPortalTestAuthVerifiesFreshSignedGreetingAndStripsInternalHeaders(): void
    {
        $secret = 'test-secret-key-0123456789abcdef';
        $now = 1800000000;
        $hmac = AgiScriptService::signTestAuth('lookup_crm', $now, $secret);
        $env = "agi_network: yes\n"
            . "agi_network_script: lookup_crm\n"
            . "agi_context: aipbx-test\n"
            . "agi_version: aipbx-test\n"
            . "agi_aipbx_test_ts: {$now}\n"
            . "agi_aipbx_test_hmac: {$hmac}\n\n";

        $this->assertTrue(AgiScriptService::verifyTestAuth($env, $now + 5, $secret));
        $this->assertFalse(AgiScriptService::verifyTestAuth($env, $now + 120, $secret), 'expired timestamp rejected');
        $this->assertFalse(AgiScriptService::verifyTestAuth(str_replace('lookup_crm', 'other_script', $env), $now, $secret), 'script swap rejected');
        $this->assertFalse(AgiScriptService::verifyTestAuth(str_replace('aipbx-test', 'from-internal', $env), $now, $secret), 'non-test context rejected');

        $stripped = AgiScriptService::stripTestAuthHeaders($env);
        $this->assertStringNotContainsString('agi_aipbx_test_ts', $stripped);
        $this->assertStringNotContainsString('agi_aipbx_test_hmac', $stripped);
        $this->assertStringContainsString('agi_network_script: lookup_crm', $stripped);
    }
}
