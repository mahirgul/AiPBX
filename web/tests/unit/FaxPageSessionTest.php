<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/tests/Fixtures.php';

/**
 * The fax pages check the session before their POST actions: a signed-out, disabled or demoted
 * account cannot send, delete or resend a fax with the roles its old session still holds.
 */
final class FaxPageSessionTest extends TestCase
{
    private int $uid = 0;
    private int $faxId = 0;

    protected function setUp(): void
    {
        Fixtures::load();
        $db = getDB();
        $db->exec("DELETE FROM fax_received WHERE caller_id = 'zz-fax-session'");
        $db->exec("DELETE FROM sys_users WHERE username = 'zz_fax_gone'");
        $db->exec("INSERT INTO sys_users (username, password_hash, full_name, role, extension, extension_type, is_active)
            VALUES ('zz_fax_gone', 'x', 'Disabled Admin', 'admin', '', 'sip', 0)");
        $this->uid = (int) $db->lastInsertId();
        $db->exec("INSERT INTO fax_received (caller_id, did_extension, pdf_path, tif_path, pages, status, received_at)
            VALUES ('zz-fax-session', '9873', '', '', 1, 'SUCCESS', NOW())");
        $this->faxId = (int) $db->lastInsertId();
    }

    protected function tearDown(): void
    {
        $db = getDB();
        $db->exec("DELETE FROM fax_received WHERE caller_id = 'zz-fax-session'");
        $db->exec("DELETE FROM sys_users WHERE username = 'zz_fax_gone'");
    }

    /** Runs FaxInboxController::index() for a POST in a separate PHP (requireLogin() exits). */
    private function postAsOldSession(array $post): string
    {
        $script = sprintf(
            'require %s; require_once %s; $_SESSION = ["user_id" => %d, "user_role" => "admin", "user_roles" => ["admin"], "csrf_token" => "zz-csrf", "last_activity" => time()];'
            . ' $_SERVER["REQUEST_METHOD"] = "POST"; $_SERVER["PHP_SELF"] = "/fax_inbox.php"; $_POST = %s;'
            . ' FaxInboxController::index(); echo "NOT-STOPPED";',
            var_export(dirname(__DIR__) . '/bootstrap.php', true),
            var_export(dirname(__DIR__, 2) . '/auth.php', true),
            $this->uid,
            var_export($post, true)
        );
        $proc = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $this->assertStringNotContainsString('Fatal', $err, $err);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        return $out;
    }

    public function testDisabledAccountCannotDeleteAFaxWithItsOldSession(): void
    {
        $out = $this->postAsOldSession(['delete_fax' => '1', 'fax_id' => (string) $this->faxId, 'csrf_token' => 'zz-csrf']);
        $this->assertStringNotContainsString('NOT-STOPPED', $out);
        $this->assertSame(1, (int) getDB()->query("SELECT COUNT(*) FROM fax_received WHERE id = {$this->faxId}")->fetchColumn(), 'the fax is still there');
    }

    public function testTheThreeFaxPagesCheckTheSessionFirst(): void
    {
        foreach (['FaxInboxController', 'FaxSendController', 'FaxSentController'] as $class) {
            $src = (string) file_get_contents(dirname(__DIR__, 2) . "/src/controllers/{$class}.php");
            $body = substr($src, (int) strpos($src, 'public static function index(): void'));
            $this->assertMatchesRegularExpression('/^public static function index\(\): void\s*\{\s*(?:\/\/[^\n]*\n\s*)*static::requireLogin\(\);/', $body, $class);
        }
    }
}
