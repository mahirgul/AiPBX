<?php
declare(strict_types=1);

/**
 * Who sees the /apps/ai-engineer page: every signed-in user while the
 * engineers are enabled.
 *
 * @param array<string, mixed> $user
 * @param array<string, mixed> $settings
 */
return static function (array $user, array $settings): bool {
    return ($settings['enabled'] ?? '0') === '1';
};
