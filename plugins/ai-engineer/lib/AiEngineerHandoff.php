<?php
declare(strict_types=1);

/**
 * The relief engineer: who has the phones when Aster is off duty.
 *
 * The relief window is a setting. Inside that window, if the relief engineer
 * is enabled, the relief engineer takes the shift with its own model source.
 * An administrator can also hand the phones over by hand until the next edge
 * of the relief window; after that the schedule is back in charge.
 *
 * State is kept in the plugin key-value store (sys_plugin_kv), not on disk,
 * so the plugin owns no files outside its folder.
 */

require_once __DIR__ . '/AiEngineer.php';
require_once dirname(__DIR__, 3) . '/web/src/audit_log.php';

final class AiEngineerHandoff
{
    private const COLLECTION = 'handoff';
    private const ITEM = 'state';
    private const MAX_HANDOFFS = 10;

    /** @return array{last: string, manual: string|null, manual_until: int, at: int}|null */
    public static function state(): ?array
    {
        try {
            $row = \PluginManager::kvGet(AiEngineer::SLUG, self::COLLECTION, self::ITEM);
        } catch (\Throwable $e) {
            return null;
        }
        $data = is_array($row['value'] ?? null) ? $row['value'] : null;
        if (!is_array($data) || !in_array($data['last'] ?? '', ['greg', 'relief'], true)) {
            return null;
        }
        $manual = in_array($data['manual'] ?? '', ['greg', 'relief'], true) ? (string) $data['manual'] : null;
        return [
            'last' => (string) $data['last'],
            'manual' => $manual,
            'manual_until' => (int) ($data['manual_until'] ?? 0),
            'at' => (int) ($data['at'] ?? 0),
        ];
    }

    /** Who the clock says should be on duty right now. */
    public static function scheduled(): string
    {
        $s = AiEngineer::settings();
        if (!$s['enabled'] || !$s['relief_enabled']) {
            return 'greg';
        }
        return AiEngineer::reliefHoursNow() ? 'relief' : 'greg';
    }

    /** The engineer actually on duty, honouring a manual handoff until it lapses. */
    public static function onDuty(): string
    {
        $state = self::state();
        if ($state !== null && $state['manual'] !== null && $state['manual_until'] > time()) {
            return $state['manual'];
        }
        return self::scheduled();
    }

    /**
     * Called when someone talks to the engineer or opens the page. When the
     * engineer on duty differs from the last recorded one, the handoff is
     * written down once, not on every message.
     *
     * @return array{from: string, to: string, reason: string}|null
     */
    public static function ensure(): ?array
    {
        $s = AiEngineer::settings();
        if (!$s['enabled']) {
            return null;
        }
        if (!$s['relief_enabled']) {
            if (self::state() !== null) {
                self::clear();
            }
            return null;
        }
        $on = self::onDuty();
        $state = self::state();
        if ($state === null) {
            self::save($on, null, 0);
            return null;
        }
        if ($state['last'] === $on) {
            return null;
        }
        return self::record($state['last'], $on, self::reasonFor($on));
    }

    /** Hand the phones to the relief engineer now, until the next edge of the relief window. */
    public static function handOff(?int $until = null): array
    {
        return self::manual('relief', $until);
    }

    /** Take the phones back until the next edge of the relief window. */
    public static function takeBack(?int $until = null): array
    {
        return self::manual('greg', $until);
    }

    private static function manual(string $engineer, ?int $until): array
    {
        if (!AiEngineer::settings()['relief_enabled']) {
            throw new \RuntimeException('The relief engineer is switched off.');
        }
        $until = $until ?? self::nextEdge();
        $state = self::state();
        self::save($state['last'] ?? self::scheduled(), $engineer, $until);
        $change = self::ensure();
        return $change ?? [
            'from' => self::name($engineer),
            'to' => self::name($engineer),
            'reason' => 'manual handoff',
        ];
    }

    /** Forget who was on duty. */
    public static function clear(): void
    {
        try {
            \PluginManager::kvDelete(AiEngineer::SLUG, self::COLLECTION, self::ITEM);
        } catch (\Throwable $e) {
        }
    }

    /** The next relief-hours edge, the moment the schedule takes over again. */
    public static function nextEdge(): int
    {
        $relief = AiEngineer::settings()['relief_hours'];
        if (!preg_match('/^(\d{2}):(\d{2})-(\d{2}):(\d{2})$/', $relief, $m)) {
            return time() + 3600;
        }
        $midnight = (int) strtotime('today 00:00');
        $edges = [];
        foreach ([[$m[1], $m[2]], [$m[3], $m[4]]] as $hm) {
            $ts = $midnight + ((int) $hm[0]) * 3600 + ((int) $hm[1]) * 60;
            while ($ts <= time()) {
                $ts += 86400;
            }
            $edges[] = $ts;
        }
        return min($edges);
    }

    /** @return list<array{from: string, to: string, reason: string, at: int}> */
    public static function history(): array
    {
        try {
            $row = \PluginManager::kvGet(AiEngineer::SLUG, self::COLLECTION, 'history');
        } catch (\Throwable $e) {
            return [];
        }
        return is_array($row['value'] ?? null) ? array_values($row['value']) : [];
    }

    private static function reasonFor(string $engineer): string
    {
        $state = self::state();
        if ($state !== null && $state['manual'] === $engineer && $state['manual_until'] > time()) {
            return 'manual handoff';
        }
        $relief = AiEngineer::settings()['relief_hours'];
        if ($engineer === 'relief') {
            return sprintf('relief hours %s', $relief);
        }
        return 'relief hours ended; back on duty';
    }

    private static function record(string $from, string $to, string $reason): array
    {
        $fromName = self::name($from);
        $toName = self::name($to);
        try {
            $history = self::history();
            $history[] = ['from' => $fromName, 'to' => $toName, 'reason' => $reason, 'at' => time()];
            $history = array_slice($history, -self::MAX_HANDOFFS);
            \PluginManager::kvSet(AiEngineer::SLUG, self::COLLECTION, 'history', $history);
        } catch (\Throwable $e) {
        }
        writeAuditLog('ai-engineer', 'handoff', 0,
            'Handoff ' . $fromName . ' -> ' . $toName . ' (' . $reason . ')',
            'update', $_SESSION['user_id'] ?? null);

        $state = self::state();
        self::save($to, $state['manual'] ?? null, $state['manual_until'] ?? 0);
        return ['from' => $fromName, 'to' => $toName, 'reason' => $reason];
    }

    private static function name(string $engineer): string
    {
        $s = AiEngineer::settings();
        return $engineer === 'relief' ? $s['relief_name'] : $s['name'];
    }

    private static function save(string $last, ?string $manual, int $until): void
    {
        try {
            \PluginManager::kvSet(AiEngineer::SLUG, self::COLLECTION, self::ITEM, [
                'last' => $last,
                'manual' => $manual,
                'manual_until' => max(0, $until),
                'at' => time(),
            ]);
        } catch (\Throwable $e) {
        }
    }
}
