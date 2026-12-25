<?php

declare(strict_types=1);

/**
 * L0 kernel event & provider hook registry.
 *
 * Keeps lower layers (config.php, auth.php, BaseController) strictly decoupled
 * from higher-level domain services (LoginAlertService, WebhookService,
 * WelcomeService, BuiltinAiAgentService). Entrypoints wire listeners in
 * web/src/bootstrap_hooks.php (L4).
 */
final class PortalHooks
{
    /** @var array<string, array<string, callable>> */
    private static array $listeners = [];

    /** @var array<string, callable> */
    private static array $providers = [];

    /**
     * Registers an idempotent listener for an event name (keyed by $id so
     * repeated bootstrap includes never duplicate listeners).
     */
    public static function on(string $event, string $id, callable $listener): void
    {
        self::$listeners[$event][$id] = $listener;
    }

    /**
     * Emits an event to all registered listeners; exceptions are isolated and logged.
     *
     * @param array<string, mixed> $payload
     */
    public static function emit(string $event, array $payload = []): void
    {
        if (empty(self::$listeners[$event])) {
            return;
        }
        foreach (self::$listeners[$event] as $id => $listener) {
            try {
                $listener($payload);
            } catch (\Throwable $e) {
                error_log("[PortalHooks] Listener {$event}:{$id} failed: " . $e->getMessage());
            }
        }
    }

    /**
     * Registers a named single-value provider (e.g. layout banner renderer).
     */
    public static function setProvider(string $name, callable $provider): void
    {
        self::$providers[$name] = $provider;
    }

    /**
     * Queries a named provider, returning null when none is registered or on failure.
     */
    public static function query(string $name, mixed ...$args): mixed
    {
        if (!isset(self::$providers[$name])) {
            return null;
        }
        try {
            return (self::$providers[$name])(...$args);
        } catch (\Throwable $e) {
            error_log("[PortalHooks] Provider {$name} failed: " . $e->getMessage());
            return null;
        }
    }

    public static function reset(): void
    {
        self::$listeners = [];
        self::$providers = [];
    }
}
