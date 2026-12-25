<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/tests/Fixtures.php';
require_once dirname(__DIR__, 2) . '/src/repositories/FaxInboxRepository.php';
require_once dirname(__DIR__, 2) . '/src/services/FaxInboxService.php';
require_once dirname(__DIR__, 2) . '/src/services/FaxSentService.php';
require_once dirname(__DIR__, 2) . '/src/services/FaxSendService.php';
require_once dirname(__DIR__, 2) . '/src/services/FaxCoverService.php';

final class FaxInboxAndSentServiceTest extends TestCase
{
    private int $sipUserId = 0;
    private int $faxUserId = 0;

    protected function setUp(): void
    {
        Fixtures::load();
        $_SESSION['csrf_token'] = 'fax-svc-csrf';
        $_SESSION['user_id'] = 1;
        $db = getDB();
        $db->exec("DELETE FROM fax_received WHERE caller_id = 'zz-fax-test'");
        $db->exec("DELETE FROM fax_sent WHERE destination_number = '9998887766'");
        $db->exec("DELETE FROM sys_did_mappings WHERE did_extension IN ('9871', '9872')");
        $db->exec("DELETE FROM sys_users WHERE username IN ('zz_fax_sip', 'zz_fax_acct')");

        $db->exec("INSERT INTO sys_users (username, password_hash, full_name, role, extension, extension_type, is_active)
            VALUES ('zz_fax_sip', 'x', 'SIP Colliding Ext', 'user', '9871', 'sip', 1)");
        $this->sipUserId = (int) $db->lastInsertId();

        $db->exec("INSERT INTO sys_users (username, password_hash, full_name, role, extension, extension_type, is_active)
            VALUES ('zz_fax_acct', 'x', 'Real Fax Account', 'user', '9872', 'fax', 1)");
        $this->faxUserId = (int) $db->lastInsertId();
    }

    protected function tearDown(): void
    {
        $db = getDB();
        $db->exec("DELETE FROM fax_received WHERE caller_id = 'zz-fax-test'");
        $db->exec("DELETE FROM fax_sent WHERE destination_number = '9998887766'");
        $db->exec("DELETE FROM sys_did_mappings WHERE did_extension IN ('9871', '9872')");
        $db->exec("DELETE FROM sys_users WHERE username IN ('zz_fax_sip', 'zz_fax_acct')");
    }

    public function testAllowedDidsDoesNotGrantSipUserImplicitFaxAccessByExtensionCollision(): void
    {
        $sipDids = FaxInboxRepository::getAllowedDIDs($this->sipUserId, '9871');
        $this->assertNotContains('9871', $sipDids, 'SIP extension must not gain implicit fax DID access without fax extension_type or explicit mapping');

        $faxDids = FaxInboxRepository::getAllowedDIDs($this->faxUserId, '9872');
        $this->assertContains('9872', $faxDids, 'Active fax extension_type user must retain access to its own fax DID');
    }

    public function testFaxInboxDeleteEnforcesCsrfAndOwnership(): void
    {
        $db = getDB();
        $db->exec("INSERT INTO fax_received (caller_id, did_extension, pdf_path, tif_path, pages, status, received_at)
            VALUES ('zz-fax-test', '9872', '', '', 1, 'SUCCESS', NOW())");
        $faxId = (int) $db->lastInsertId();

        $badCsrf = FaxInboxService::deleteFax($faxId, 'wrong-csrf', 'admin', '', 1);
        $this->assertFalse($badCsrf['success']);

        // Unrelated non-admin SIP user cannot delete fax belonging to 9872
        $idor = FaxInboxService::deleteFax($faxId, 'fax-svc-csrf', 'user', '9871', $this->sipUserId);
        $this->assertFalse($idor['success']);
        $this->assertSame(1, (int) $db->query("SELECT COUNT(*) FROM fax_received WHERE id = {$faxId}")->fetchColumn());

        // Owning fax user can delete it
        $ok = FaxInboxService::deleteFax($faxId, 'fax-svc-csrf', 'user', '9872', $this->faxUserId);
        $this->assertTrue($ok['success']);
        $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM fax_received WHERE id = {$faxId}")->fetchColumn());
    }

    public function testFaxSentDeleteEnforcesOwnership(): void
    {
        $db = getDB();
        $stmt = $db->prepare("INSERT INTO fax_sent (user_id, sender_extension, destination_number, pdf_path, tif_path, pages, status, created_at)
            VALUES (?, '9872', '9998887766', '', '', 1, 'SUCCESS', NOW())");
        $stmt->execute([$this->faxUserId]);
        $sentId = (int) $db->lastInsertId();

        $idor = FaxSentService::deleteSentFax($sentId, 'fax-svc-csrf', 'user', $this->sipUserId);
        $this->assertFalse($idor['success']);
        $this->assertSame(1, (int) $db->query("SELECT COUNT(*) FROM fax_sent WHERE id = {$sentId}")->fetchColumn());

        $ok = FaxSentService::deleteSentFax($sentId, 'fax-svc-csrf', 'user', $this->faxUserId);
        $this->assertTrue($ok['success']);
        $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM fax_sent WHERE id = {$sentId}")->fetchColumn());
    }

    public function testFaxSendRejectsPostScriptPolyglotPdf(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'polyglot');
        $this->assertNotFalse($tmp);
        file_put_contents($tmp, "%!PS-Adobe-3.0\n%PDF-1.4\nshowpage\n");
        try {
            $ref = new \ReflectionMethod(FaxSendService::class, 'hasPdfSignature');
            $ref->setAccessible(true);
            $this->assertFalse($ref->invoke(null, $tmp), 'PostScript/%PDF polyglot must be rejected');

            file_put_contents($tmp, "%PDF-1.4\n1 0 obj<<>>endobj\n");
            $this->assertTrue($ref->invoke(null, $tmp), 'Valid PDF header at byte 0 must be accepted');
        } finally {
            @unlink($tmp);
        }
    }

    public function testFaxCoverPrependProducesCombinedTwoPagePdf(): void
    {
        $coverSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/src/services/FaxCoverService.php');
        $this->assertStringContainsString('-sDEVICE=pdfwrite -sOutputFile=', $coverSrc);
        $this->assertStringContainsString("-f ' . escapeshellarg(\$cover) . ' -f ' . escapeshellarg(\$pdf)", $coverSrc);

        $hasGs = is_executable(GS_BINARY) || trim((string) @shell_exec('command -v ' . escapeshellarg(GS_BINARY) . ' 2>/dev/null')) !== '';
        $hasTiff = trim((string) @shell_exec('command -v tiffinfo 2>/dev/null')) !== '';
        if (!$hasGs || !$hasTiff) {
            $this->markTestSkipped('gs and tiffinfo are required for live PDF cover merge execution');
        }

        $pdf = tempnam(sys_get_temp_dir(), 'faxbody');
        $this->assertNotFalse($pdf);
        file_put_contents($pdf, "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Count 1/Kids[3 0 R]>>endobj\n3 0 obj<</Type/Page/MediaBox[0 0 612 792]/Parent 2 0 R>>endobj\nxref\n0 4\n0000000000 65535 f \n0000000009 00000 n \n0000000054 00000 n \n0000000105 00000 n \ntrailer<</Size 4/Root 1 0 R>>\nstartxref\n173\n%%EOF\n");
        try {
            $this->assertSame(1, FaxCoverService::pageCount($pdf));
            FaxCoverService::prepend(
                $pdf,
                ['to' => 'Recipient', 'subject' => 'Audit Cover Test', 'message' => 'Hello'],
                '9872',
                ['company' => 'AiPBX', 'notice' => '', 'logo' => false],
                '05551234567'
            );
            $this->assertSame(2, FaxCoverService::pageCount($pdf), 'Ghostscript -f merge must retain both cover and body PDF pages');
        } finally {
            @unlink($pdf);
        }
    }
}
