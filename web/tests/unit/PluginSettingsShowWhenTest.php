<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/core/PluginManager.php';

/**
 * Plugin settings_schema "show_when": which conditions are accepted, which fields
 * are shown for given values, and how the settings page marks them.
 */
final class PluginSettingsShowWhenTest extends TestCase
{
    /** @return list<array<string, mixed>> */
    private static function schema(): array
    {
        return [
            ['key' => 'connector', 'type' => 'select', 'default' => 'glpi', 'options' => ['glpi' => 'GLPI', 'zammad' => 'Zammad', 'custom' => 'Custom']],
            ['key' => 'enabled', 'type' => 'boolean', 'default' => '1'],
            ['key' => 'base_url', 'type' => 'text', 'show_when' => ['connector' => ['glpi', 'zammad']]],
            ['key' => 'app_token', 'type' => 'password', 'secret' => true, 'show_when' => ['connector' => 'glpi']],
            ['key' => 'zammad_group', 'type' => 'text', 'show_when' => ['connector' => ['zammad'], 'enabled' => true]],
            ['key' => 'custom_format', 'type' => 'select', 'default' => 'json', 'options' => ['json' => 'JSON', 'form' => 'Form'], 'show_when' => ['connector' => 'custom']],
            ['key' => 'custom_body', 'type' => 'textarea', 'show_when' => ['custom_format' => 'json']],
        ];
    }

    public function testValidConditionsAreNormalizedToLists(): void
    {
        $c = PluginSettingsVisibility::conditions(self::schema());
        self::assertSame(['connector' => ['glpi', 'zammad']], $c['base_url']);
        self::assertSame(['connector' => ['glpi']], $c['app_token']);
        self::assertSame(['connector' => ['zammad'], 'enabled' => ['1']], $c['zammad_group'], 'true on a checkbox compares as "1"');
        self::assertArrayNotHasKey('connector', $c);
        self::assertSame([], PluginSettingsVisibility::errors(self::schema()));
    }

    public function testVisibilityFollowsTheValuesAndTheDefaults(): void
    {
        $shown = PluginSettingsVisibility::visibleKeys(self::schema(), []);
        self::assertTrue($shown['connector']);
        self::assertTrue($shown['base_url'], 'default connector is glpi');
        self::assertTrue($shown['app_token']);
        self::assertFalse($shown['zammad_group']);
        self::assertFalse($shown['custom_format']);
        self::assertFalse($shown['custom_body'], 'custom_format is json by default, but is hidden itself');

        $shown = PluginSettingsVisibility::visibleKeys(self::schema(), ['connector' => 'zammad', 'enabled' => 'yes']);
        self::assertTrue($shown['zammad_group']);
        self::assertFalse($shown['app_token']);

        $shown = PluginSettingsVisibility::visibleKeys(self::schema(), ['connector' => 'zammad', 'enabled' => '0']);
        self::assertFalse($shown['zammad_group'], 'all keys must match');

        $shown = PluginSettingsVisibility::visibleKeys(self::schema(), ['connector' => 'custom']);
        self::assertTrue($shown['custom_format']);
        self::assertTrue($shown['custom_body']);
    }

    public function testInvalidRulesAreIgnoredSoTheFieldStaysVisible(): void
    {
        $schema = [
            ['key' => 'connector', 'type' => 'select', 'default' => 'a'],
            ['key' => 'secret_key', 'type' => 'text', 'secret' => true],
            ['key' => 'pw', 'type' => 'password'],
            ['key' => 'unknown', 'show_when' => ['nope' => 'x']],
            ['key' => 'self', 'show_when' => ['self' => 'x']],
            ['key' => 'list', 'show_when' => ['connector', 'a']],
            ['key' => 'scalar', 'show_when' => 'connector=a'],
            ['key' => 'empty', 'show_when' => ['connector' => []]],
            ['key' => 'nested', 'show_when' => ['connector' => [['a']]]],
            ['key' => 'object', 'show_when' => ['connector' => ['x' => 'a']]],
            ['key' => 'on_secret', 'show_when' => ['secret_key' => 'abc']],
            ['key' => 'on_password', 'show_when' => ['pw' => 'abc']],
            ['key' => 'long', 'show_when' => ['connector' => str_repeat('a', 201)]],
            ['key' => 'cycle_a', 'show_when' => ['cycle_b' => '1']],
            ['key' => 'cycle_b', 'show_when' => ['cycle_a' => '1']],
            ['key' => 'after_cycle', 'show_when' => ['cycle_a' => '1']],
        ];
        $conditions = PluginSettingsVisibility::conditions($schema);
        foreach (['unknown', 'self', 'list', 'scalar', 'empty', 'nested', 'object', 'on_secret', 'on_password', 'long', 'cycle_a', 'cycle_b'] as $key) {
            self::assertArrayNotHasKey($key, $conditions, $key);
        }
        self::assertSame(12, count(PluginSettingsVisibility::errors($schema)));
        $shown = PluginSettingsVisibility::visibleKeys($schema, ['connector' => 'b']);
        foreach (['unknown', 'self', 'on_secret', 'cycle_a', 'cycle_b'] as $key) {
            self::assertTrue($shown[$key], $key . ' is shown when its rule is ignored');
        }
        // A field depending on a field of an ignored cycle still works: cycle_a is shown with value "".
        self::assertFalse($shown['after_cycle']);
    }

    public function testSchemaWithoutShowWhenIsUnchanged(): void
    {
        $schema = [['key' => 'a', 'type' => 'text'], ['key' => 'b', 'type' => 'boolean'], ['bogus'], 'not-a-field'];
        self::assertSame([], PluginSettingsVisibility::conditions($schema));
        self::assertSame(['a' => true, 'b' => true], PluginSettingsVisibility::visibleKeys($schema, []));
    }

    public function testSettingsPageMarksConditionalFieldsAndEscapesThem(): void
    {
        $schema = self::schema();
        $schema[] = ['key' => 'evil', 'type' => 'text', 'show_when' => ['connector' => ['"><script>alert(1)</script>', "a'b"]]];
        $html = $this->renderDetail($schema, ['connector' => 'zammad', 'enabled' => '1']);

        self::assertStringContainsString('data-plugin-settings-form', $html);
        self::assertStringContainsString('plugin-settings-show-when.js', $html);
        self::assertMatchesRegularExpression('/<div class="form-group" data-setting-key="base_url" data-show-when="[^"]+">/', $html);
        self::assertMatchesRegularExpression('/<div class="form-group" data-setting-key="app_token" data-show-when="[^"]+" hidden>/', $html);
        self::assertMatchesRegularExpression('/<div class="form-group" data-setting-key="zammad_group" data-show-when="[^"]+">/', $html);
        // Hidden fields are still in the form, so they are posted and keep their values.
        self::assertStringContainsString('name="app_token"', $html);
        self::assertStringContainsString('name="custom_body"', $html);
        // Untrusted schema text never leaves the attribute.
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringNotContainsString("a'b", $html);
        preg_match('/data-setting-key="evil" data-show-when="([^"]+)"/', $html, $m);
        self::assertNotEmpty($m);
        self::assertSame(['connector' => ['"><script>alert(1)</script>', "a'b"]], json_decode(html_entity_decode($m[1], ENT_QUOTES), true));
    }

    public function testSettingsPageWithoutConditionsLoadsNoScript(): void
    {
        $html = $this->renderDetail([['key' => 'a', 'type' => 'text']], []);
        self::assertStringNotContainsString('plugin-settings-show-when.js', $html);
        self::assertStringNotContainsString('data-show-when', $html);
        self::assertStringNotContainsString('data-plugin-settings-form', $html);
    }

    /**
     * @param list<array<string, mixed>> $schema
     * @param array<string, string> $settings
     */
    private function renderDetail(array $schema, array $settings): string
    {
        $plugin = ['slug' => 'show-when-test', 'name' => 'Show when test', 'version' => '1.0.0', 'description' => 'Test', 'author' => '', 'author_url' => '', 'icon' => 'fas fa-puzzle-piece', 'icon_style' => '', 'type' => 'community', 'source' => 'custom', 'enabled' => true, 'installed' => true, 'settings_schema' => $schema, 'is_isolated' => false];
        $masked_settings = [];
        $custom_view_path = null;
        $csrf_token = 'test-token';
        $service_status = ['isolated' => false];
        ob_start();
        try {
            require dirname(__DIR__, 2) . '/templates/views/plugins/detail.php';
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }
}
