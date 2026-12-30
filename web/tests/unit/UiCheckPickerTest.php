<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class UiCheckPickerTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION['ui_language'] = 'en';
        require_once dirname(__DIR__, 2) . '/src/ui_helpers.php';
    }

    public function testUiCheckPickerRendersCheckboxCardsCounterAndSentField(): void
    {
        $html = uiCheckPicker([
            'name' => 'visible_roles[]',
            'id' => 'test_roles_picker',
            'sent_field' => 'visible_roles_present',
            'selected' => 'admin,cc_manager',
            'items' => [
                ['value' => 'admin', 'label' => 'Administrator', 'sub' => 'admin'],
                ['value' => 'cc_manager', 'label' => 'Call Center Manager', 'sub' => 'cc_manager'],
                ['value' => 'user', 'label' => 'Standard User', 'sub' => 'user'],
                ['value' => 'read_only_admin', 'label' => 'Read-Only Admin', 'sub' => 'read_only_admin'],
            ],
        ]);

        $this->assertStringContainsString('id="test_roles_picker"', $html);
        $this->assertStringContainsString('data-check-picker', $html);
        $this->assertStringContainsString('<input type="hidden" name="visible_roles_present" value="1">', $html);
        $this->assertStringContainsString('data-check-picker-count>2 / 4<', $html);
        $this->assertStringContainsString('data-check-picker-all', $html);
        $this->assertStringContainsString('data-check-picker-none', $html);
        // Fewer than 7 items: search box omitted by default
        $this->assertStringNotContainsString('data-check-picker-search', $html);
        $this->assertMatchesRegularExpression('/value="admin"[^>]*checked/', $html);
        $this->assertMatchesRegularExpression('/value="cc_manager"[^>]*checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/value="user"[^>]*checked/', $html);
    }

    public function testUiCheckPickerAutoEnablesSearchAtSevenOrMoreItemsAndEscapesLabels(): void
    {
        $items = [];
        for ($i = 1; $i <= 7; $i++) {
            $items[] = [
                'value' => (string) $i,
                'label' => $i === 1 ? 'Alice <script>alert(1)</script>' : 'User ' . $i,
                'sub' => '100' . $i,
            ];
        }
        $html = uiCheckPicker([
            'name' => 'manager_users[]',
            'items' => $items,
            'selected' => ['1', '3'],
        ]);

        $this->assertStringContainsString('data-check-picker-search', $html);
        $this->assertStringContainsString('data-check-picker-count>2 / 7<', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function testPluginSchemaPickerAndFeatureCodeServiceAcceptArrayAndCsv(): void
    {
        $webRoot = dirname(__DIR__, 2);
        $src = (string) file_get_contents($webRoot . '/src/services/FeatureCodeService.php');
        $this->assertStringContainsString('is_array($raw_roles)', $src);

        $pmSrc = (string) file_get_contents($webRoot . '/src/core/PluginManager.php');
        $this->assertStringContainsString('function schemaPickerOptions', $pmSrc);
        $this->assertStringContainsString("in_array(\$type, ['roles', 'users', 'extensions'], true)", $pmSrc);
    }
}
