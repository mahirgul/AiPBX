<?php
declare(strict_types=1);

/**
 * Validate the plugin settings before they are saved.
 * Throws RuntimeException with an honest message on a bad value.
 *
 * @param array<string, mixed> $settings
 */
return static function (array $settings): void {
    foreach (['name' => 'On-duty engineer name', 'relief_name' => 'Relief engineer name'] as $key => $label) {
        $value = trim((string) ($settings[$key] ?? ''));
        if ($value === '' || !preg_match('/^[\p{L}\p{N} .\'_-]{1,30}$/u', $value)) {
            throw new \RuntimeException($label . ' must be 1 to 30 letters, numbers, spaces, dots, dashes or underscores.');
        }
    }
    foreach (['model_source' => 'On-duty model source', 'relief_model_source' => 'Relief model source'] as $key => $label) {
        $value = trim((string) ($settings[$key] ?? 'system'));
        if (!preg_match('/^(system|cloud:[a-z_]{2,20})$/', $value)) {
            throw new \RuntimeException($label . ' must be "system" or a Cloud AI account id such as "cloud:openai".');
        }
    }
    foreach (['relief_hours' => 'Relief hours', 'quiet_hours' => 'Quiet hours'] as $key => $label) {
        $value = trim((string) ($settings[$key] ?? ''));
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/', $value)) {
            throw new \RuntimeException($label . ' must be HH:MM-HH:MM (the window may cross midnight).');
        }
    }
};
