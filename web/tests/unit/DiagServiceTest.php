<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/services/DiagService.php';

final class DiagServiceTest extends TestCase
{
    public function testDefaultOptionsExcludeHeavyOptionalCaptures(): void
    {
        $defaults = DiagService::defaultOptions();
        $this->assertSame(DiagService::OPT_KEYS, array_keys($defaults));
        $this->assertFalse($defaults['rtp_pcap']);
        $this->assertFalse($defaults['sys_logs']);
        $this->assertTrue($defaults['asterisk_log']);
        $this->assertTrue($defaults['sip_pcap']);
        $this->assertTrue($defaults['errors']);
    }

    public function testDownloadPathRejectsTraversalAndInvalidFilenames(): void
    {
        foreach ([
            '',
            '../etc/passwd',
            'aipbx-diag-20261214-120000.zip/../../secret',
            'not-a-diag.zip',
            'aipbx-diag-20261214-120000.tar.gz',
            'aipbx-diag-20261214-120000.zip;id',
        ] as $bad) {
            try {
                DiagService::downloadPath($bad);
                $this->fail('Should have rejected invalid filename: ' . $bad);
            } catch (\Exception $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testSnapshotRejectsInvalidCsrfToken(): void
    {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
        $res = DiagService::snapshot(['csrf_token' => 'invalid-token', 'snapshot_hours' => 24]);
        $this->assertNotEmpty($res['error'] ?? '');
        $this->assertEmpty($res['success'] ?? '');
    }

    public function testDeleteRejectsInvalidCsrfToken(): void
    {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
        $res = DiagService::delete(['csrf_token' => 'bad', 'name' => 'aipbx-diag-20261214-120000.zip']);
        $this->assertNotEmpty($res['error'] ?? '');
        $this->assertEmpty($res['success'] ?? '');
    }
}
