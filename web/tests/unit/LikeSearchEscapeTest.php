<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/tests/Fixtures.php';

/** % and _ typed in the audit log and fax inbox searches are searched as typed, not as wildcards. */
final class LikeSearchEscapeTest extends TestCase
{
    protected function setUp(): void
    {
        Fixtures::load();
        $db = getDB();
        $db->exec("DELETE FROM sys_login_logs WHERE ip_address = '198.51.100.77'");
        $db->exec("DELETE FROM fax_received WHERE caller_id IN ('zzxlike', 'zz_like')");
        $st = $db->prepare("INSERT INTO sys_login_logs (ip_address, username, status, user_agent) VALUES ('198.51.100.77', ?, 'FAILED', 'test')");
        $st->execute(['zzxlikeA']);
        $st->execute(['zz_likeB']);
        $db->exec("INSERT INTO fax_received (caller_id, did_extension, pdf_path, tif_path, pages, status, received_at)
            VALUES ('zzxlike', '9874', '', '', 1, 'SUCCESS', NOW()), ('zz_like', '9874', '', '', 1, 'SUCCESS', NOW())");
    }

    protected function tearDown(): void
    {
        $db = getDB();
        $db->exec("DELETE FROM sys_login_logs WHERE ip_address = '198.51.100.77'");
        $db->exec("DELETE FROM fax_received WHERE caller_id IN ('zzxlike', 'zz_like')");
    }

    public function testLoginAttemptsSearchTreatsUnderscoreAndPercentAsText(): void
    {
        $names = static fn (array $rows): array => array_values(array_intersect(array_column($rows, 'username'), ['zzxlikeA', 'zz_likeB']));
        $this->assertSame(['zz_likeB'], $names(AuditLogRepository::searchLoginAttempts(0, 0, '', 'zz_like')));
        $this->assertSame([], $names(AuditLogRepository::searchLoginAttempts(0, 0, '', 'zz%B')));
        $this->assertSame([], array_column(AuditLogRepository::search(0, 0, '', '', '', 'zz%_%no-such'), 'id'));
    }

    public function testFaxInboxSearchTreatsUnderscoreAsText(): void
    {
        $res = FaxInboxRepository::search('admin', '', 'zz_like', '', '', 50, 0, 1);
        $rows = $res['rows'] ?? $res['faxes'] ?? $res;
        $callers = array_values(array_intersect(array_column($rows, 'caller_id'), ['zzxlike', 'zz_like']));
        $this->assertSame(['zz_like'], $callers);
    }
}
