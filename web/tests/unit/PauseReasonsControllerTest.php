<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/tests/Fixtures.php';
require_once dirname(__DIR__, 2) . '/tests/ResetsSuperglobals.php';
require_once dirname(__DIR__, 2) . '/src/controllers/PauseReasonsController.php';

/**
 * Captures renderPage() arguments without invoking layout templates or exit().
 */
final class PauseReasonsControllerSpy extends PauseReasonsController
{
    /** @var array<string, mixed> */
    public static array $lastViewData = [];
    /** @var array<string, mixed> */
    public static array $lastPage = [];

    protected static function requireRole($allowedRoles): void
    {
        // Verified separately by RBAC tests.
    }

    protected static function renderPage(string $view, array $data = [], array $page = []): void
    {
        self::$lastViewData = $data;
        self::$lastPage = $page;
    }
}

final class PauseReasonsControllerTest extends TestCase
{
    use ResetsSuperglobals;

    private const TEST_CODE = 'zz_ctrl_261';

    protected function setUp(): void
    {
        parent::setUp();
        Fixtures::load();
        $this->cleanupTestRows();
        $_SESSION['csrf_token'] = 'ctrl-261-csrf';
        $_SESSION['user_id'] = 1;
        $_SESSION['user_role'] = 'admin';
        PauseReasonsControllerSpy::$lastViewData = [];
        PauseReasonsControllerSpy::$lastPage = [];
    }

    protected function tearDown(): void
    {
        $this->cleanupTestRows();
        parent::tearDown();
    }

    private function cleanupTestRows(): void
    {
        getDB()->prepare('DELETE FROM cc_pause_reasons WHERE code = ?')->execute([self::TEST_CODE]);
    }

    public function testSaveToggleAndDeletePostActionsSucceedWithValidCsrf(): void
    {
        $db = getDB();

        // 1. Create reason via POST save_reason
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'csrf_token' => 'ctrl-261-csrf',
            'save_reason' => '1',
            'id' => '0',
            'code' => self::TEST_CODE,
            'name' => 'Controller Test Break',
            'icon' => '☕',
            'max_minutes' => '15',
            'sort_order' => '99',
            'is_active' => '1',
            'warn_on_exceed' => '1',
            'auto_unpause' => '0',
        ];
        PauseReasonsControllerSpy::index();

        $this->assertSame('', PauseReasonsControllerSpy::$lastPage['error'] ?? '');
        $this->assertNotSame('', PauseReasonsControllerSpy::$lastPage['message'] ?? '');

        $stmt = $db->prepare('SELECT * FROM cc_pause_reasons WHERE code = ?');
        $stmt->execute([self::TEST_CODE]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame('Controller Test Break', $row['name']);
        $this->assertSame(1, (int) $row['is_active']);
        $id = (int) $row['id'];

        // 2. Toggle active status via POST toggle_status (1 -> 0)
        $_POST = [
            'csrf_token' => 'ctrl-261-csrf',
            'toggle_status' => '1',
            'reason_id' => (string) $id,
        ];
        PauseReasonsControllerSpy::index();

        $this->assertSame('', PauseReasonsControllerSpy::$lastPage['error'] ?? '');
        $stmt->execute([self::TEST_CODE]);
        $toggled = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($toggled);
        $this->assertSame(0, (int) $toggled['is_active']);

        // 3. Delete reason via POST delete_reason
        $_POST = [
            'csrf_token' => 'ctrl-261-csrf',
            'delete_reason' => '1',
            'reason_id' => (string) $id,
        ];
        PauseReasonsControllerSpy::index();

        $this->assertSame('', PauseReasonsControllerSpy::$lastPage['error'] ?? '');
        $stmt->execute([self::TEST_CODE]);
        $this->assertFalse($stmt->fetch(PDO::FETCH_ASSOC));
    }

    public function testInvalidCsrfTokenLeavesDatabaseUnchanged(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'csrf_token' => 'wrong-token',
            'save_reason' => '1',
            'id' => '0',
            'code' => self::TEST_CODE,
            'name' => 'Should Not Save',
            'icon' => '☕',
            'is_active' => '1',
        ];
        PauseReasonsControllerSpy::index();

        $this->assertNotSame('', PauseReasonsControllerSpy::$lastPage['error'] ?? '');
        $stmt = getDB()->prepare('SELECT COUNT(*) FROM cc_pause_reasons WHERE code = ?');
        $stmt->execute([self::TEST_CODE]);
        $this->assertSame(0, (int) $stmt->fetchColumn());
    }
}
