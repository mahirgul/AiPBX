<?php
/**
 * Conditional plugin settings: the optional "show_when" of a settings_schema field.
 *
 *   { "key": "glpi_app_token", "show_when": { "connector": ["glpi"] } }
 *   { "key": "redmine_project", "show_when": { "connector": "redmine", "enabled": true } }
 *
 * Each key of show_when names another field of the same schema; its value is the
 * value (or the list of values) that field must have. Several keys must all match.
 * A field is shown only when its conditions match and every field it depends on
 * is shown too, so a chain (A → B → C) hides C when A hides B.
 *
 * Only what is shown changes: a hidden field stays in the form, is posted and
 * saved as it was, so switching back restores its value. A show_when that does
 * not follow these rules is ignored (the field is always shown) rather than
 * hiding a setting the administrator may need; errors() lists why, for the
 * plugin's author and for the catalog check.
 *
 * Security: nothing here is evaluated. Conditions are plain string comparisons,
 * handed to the page as JSON in a data attribute and read with JSON.parse.
 * A field may not depend on a secret field, because whether it is shown would
 * tell the page something about the secret's value.
 */
final class PluginSettingsVisibility
{
    private const MAX_KEYS = 10;
    private const MAX_VALUES = 50;
    private const MAX_VALUE_LENGTH = 200;

    /**
     * The valid conditions of the schema: field key => [controlling key => allowed values].
     *
     * @param array<int|string, mixed> $schema
     * @return array<string, array<string, list<string>>>
     */
    public static function conditions(array $schema): array
    {
        return self::analyse($schema)[0];
    }

    /**
     * Why a show_when is ignored, one line per problem (for authors and the catalog check).
     *
     * @param array<int|string, mixed> $schema
     * @return list<string>
     */
    public static function errors(array $schema): array
    {
        return self::analyse($schema)[1];
    }

    /**
     * Which fields are shown for the given setting values (missing values use the field's default).
     *
     * @param array<int|string, mixed> $schema
     * @param array<string, mixed> $values
     * @return array<string, bool> field key => shown
     */
    public static function visibleKeys(array $schema, array $values): array
    {
        $fields = self::fields($schema);
        $conditions = self::conditions($schema);
        $current = [];
        foreach ($fields as $key => $field) {
            $raw = array_key_exists($key, $values) ? $values[$key] : ($field['default'] ?? '');
            $current[$key] = self::normalizeValue($field, is_scalar($raw) ? $raw : '');
        }
        $shown = [];
        $visit = static function (string $key) use (&$visit, &$shown, $conditions, $current): bool {
            if (isset($shown[$key])) {
                return $shown[$key];
            }
            $shown[$key] = true; // conditions() has no cycles; this only guards the recursion
            foreach ($conditions[$key] ?? [] as $controller => $allowed) {
                if (!$visit($controller) || !in_array($current[$controller] ?? '', $allowed, true)) {
                    return $shown[$key] = false;
                }
            }
            return $shown[$key] = true;
        };
        foreach (array_keys($fields) as $key) {
            $visit($key);
        }
        return $shown;
    }

    /**
     * The value a condition compares: checkboxes as "1"/"0", everything else as its trimmed text.
     *
     * @param array<string, mixed> $field
     */
    public static function normalizeValue(array $field, mixed $value): string
    {
        $type = (string) ($field['type'] ?? 'text');
        if ($type === 'boolean' || $type === 'checkbox') {
            if (is_bool($value)) {
                return $value ? '1' : '0';
            }
            return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true) ? '1' : '0';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        return trim((string) $value);
    }

    /**
     * @param array<int|string, mixed> $schema
     * @return array<string, array<string, mixed>> field key => field (first occurrence wins)
     */
    private static function fields(array $schema): array
    {
        $fields = [];
        foreach ($schema as $field) {
            if (!is_array($field)) {
                continue;
            }
            $key = $field['key'] ?? null;
            if (is_string($key) && $key !== '' && !isset($fields[$key])) {
                $fields[$key] = $field;
            }
        }
        return $fields;
    }

    /**
     * @param array<int|string, mixed> $schema
     * @return array{0: array<string, array<string, list<string>>>, 1: list<string>}
     */
    private static function analyse(array $schema): array
    {
        $fields = self::fields($schema);
        $conditions = [];
        $errors = [];

        foreach ($fields as $key => $field) {
            if (!array_key_exists('show_when', $field)) {
                continue;
            }
            $rule = $field['show_when'];
            if (!is_array($rule) || $rule === [] || array_is_list($rule)) {
                $errors[] = "{$key}: show_when must be an object of field => value(s).";
                continue;
            }
            if (count($rule) > self::MAX_KEYS) {
                $errors[] = "{$key}: show_when may name at most " . self::MAX_KEYS . ' fields.';
                continue;
            }
            $parsed = [];
            foreach ($rule as $controller => $want) {
                $controller = (string) $controller;
                $problem = null;
                if ($controller === $key) {
                    $problem = 'it cannot depend on itself';
                } elseif (!isset($fields[$controller])) {
                    $problem = "\"{$controller}\" is not a field of this schema";
                } elseif (!empty($fields[$controller]['secret']) || ($fields[$controller]['type'] ?? '') === 'password') {
                    $problem = "\"{$controller}\" is secret, its value must not decide what is shown";
                } else {
                    $list = is_array($want) ? $want : [$want];
                    if ($list === [] || !array_is_list($list) || count($list) > self::MAX_VALUES) {
                        $problem = "the values for \"{$controller}\" must be a value or a list of 1-" . self::MAX_VALUES . ' values';
                    } else {
                        $values = [];
                        foreach ($list as $v) {
                            if (!is_string($v) && !is_int($v) && !is_float($v) && !is_bool($v)) {
                                $problem = "the values for \"{$controller}\" must be text, numbers or true/false";
                                break;
                            }
                            $norm = self::normalizeValue($fields[$controller], $v);
                            if (strlen($norm) > self::MAX_VALUE_LENGTH) {
                                $problem = "a value for \"{$controller}\" is longer than " . self::MAX_VALUE_LENGTH . ' characters';
                                break;
                            }
                            $values[$norm] = true;
                        }
                        if ($problem === null) {
                            $parsed[$controller] = array_map('strval', array_keys($values));
                        }
                    }
                }
                if ($problem !== null) {
                    $errors[] = "{$key}: show_when ignored, {$problem}.";
                    $parsed = null;
                    break;
                }
            }
            if ($parsed !== null) {
                $conditions[$key] = $parsed;
            }
        }

        // A field whose conditions lead back to itself could never be shown: drop the whole cycle.
        $state = [];
        $inCycle = [];
        $walk = static function (string $key, array $path) use (&$walk, &$state, &$inCycle, $conditions): void {
            if (($state[$key] ?? 0) === 2) {
                return;
            }
            if (($state[$key] ?? 0) === 1) {
                $start = array_search($key, $path, true);
                foreach (array_slice($path, $start === false ? 0 : (int) $start) as $member) {
                    $inCycle[$member] = true;
                }
                return;
            }
            $state[$key] = 1;
            $path[] = $key;
            foreach (array_keys($conditions[$key] ?? []) as $controller) {
                $walk((string) $controller, $path);
            }
            $state[$key] = 2;
        };
        foreach (array_keys($conditions) as $key) {
            $walk((string) $key, []);
        }
        foreach (array_keys($inCycle) as $key) {
            if (isset($conditions[$key])) {
                unset($conditions[$key]);
                $errors[] = "{$key}: show_when ignored, its conditions form a cycle.";
            }
        }

        return [$conditions, $errors];
    }
}
