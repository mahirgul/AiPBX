<?php
namespace PBX\Destinations;

require_once __DIR__ . '/PBXDestinationInterface.php';
require_once __DIR__ . '/PBXPluginDestinationInterface.php';

/**
 * Universal Plug-and-Play Destination Module Registry
 */
class DestinationRegistry {
    private static $modules = [];
    private static $coreKeys = [];
    private static $initialized = false;

    public static function reset(): void {
        self::$modules = [];
        self::$coreKeys = [];
        self::$initialized = false;
    }

    public static function init() {
        if (self::$initialized) return;
        // Set before loading plugins so re-entrant lookups do not recurse.
        self::$initialized = true;

        // Auto-load all built-in module files in this directory
        $files = glob(__DIR__ . '/*Module.php');
        foreach ($files as $file) {
            require_once $file;
        }
        // Re-instantiate built-in modules after reset() because require_once only runs once.
        if (self::$modules === []) {
            foreach (get_declared_classes() as $cls) {
                if (str_starts_with($cls, __NAMESPACE__ . '\\')
                    && str_ends_with($cls, 'Module')
                    && is_subclass_of($cls, PBXDestinationInterface::class)
                    && !is_subclass_of($cls, PBXPluginDestinationInterface::class)) {
                    self::register(new $cls());
                }
            }
        }
        self::$coreKeys = array_fill_keys(array_keys(self::$modules), true);

        // Load destination modules declared by enabled plugins (`hooks.destination = true`).
        try {
            if (!class_exists('PluginManager', false)) {
                $pmFile = dirname(__DIR__, 2) . '/src/core/PluginManager.php';
                if (is_file($pmFile)) {
                    require_once $pmFile;
                }
            }
            if (class_exists('PluginManager', false)) {
                foreach (\PluginManager::loadPluginDestinations() as $pluginMod) {
                    if (!$pluginMod instanceof PBXPluginDestinationInterface) {
                        continue;
                    }
                    $key = $pluginMod->getKey();
                    if (preg_match('/^[a-z][a-z0-9_]{1,31}$/D', $key) === 1 && !isset(self::$coreKeys[$key])) {
                        self::register($pluginMod);
                    }
                }
            }
            if (class_exists('PortalHooks', false)) {
                \PortalHooks::on('plugins.cache_reset', 'destination_registry', static function (): void {
                    self::reset();
                });
                \PortalHooks::setProvider('destinations.is_registered', static function (string $type): bool {
                    return self::getModule($type) !== null;
                });
            }
        } catch (\Throwable $e) {
            error_log('DestinationRegistry plugin load: ' . $e->getMessage());
        }
    }

    /**
     * Registered destination modules provided by enabled plugins.
     *
     * @return list<PBXPluginDestinationInterface>
     */
    public static function getPluginModules(): array {
        self::init();
        $out = [];
        foreach (self::$modules as $mod) {
            if ($mod instanceof PBXPluginDestinationInterface) {
                $out[] = $mod;
            }
        }
        return $out;
    }

    public static function register(PBXDestinationInterface $module) {
        self::$modules[$module->getKey()] = $module;
    }

    public static function getModules(): array {
        self::init();
        return self::$modules;
    }

    public static function getModule(string $key): ?PBXDestinationInterface {
        self::init();
        return self::$modules[$key] ?? null;
    }

    public static function getModuleList(): array {
        self::init();
        $list = [];
        foreach (self::$modules as $key => $mod) {
            $list[] = [
                'key' => $key,
                'name' => $mod->getName()
            ];
        }
        return $list;
    }

    public static function getOptionsFor(string $key): array {
        $mod = self::getModule($key);
        return $mod ? $mod->getOptions() : [];
    }

    /** Table => prefixes of its destination columns (<prefix>_type, <prefix>_id). */
    public const DEST_COLUMNS = [
        'pbx_dids' => ['dest'], 'pbx_ivr_entries' => ['dest'], 'pbx_ivrs' => ['timeout_dest', 'invalid_dest'],
        'pbx_time_conditions' => ['match_dest', 'nomatch_dest'], 'pbx_announcements' => ['post_dest'],
        'pbx_boss_secretary_groups' => ['fallback_dest'], 'pbx_ring_groups' => ['fallback_dest'],
        'pbx_ivr_data_steps' => ['found_dest', 'not_found_dest', 'timeout_dest', 'busy_dest'], 'pbx_web_widgets' => ['dest'],
        'pbx_ai_apps' => ['dest'],
        'pbx_call_modifiers' => ['dest'],
        'pbx_parking' => ['timeout_dest'],
    ];

    /**
     * How many places send calls to $type with one of $ids (a queue is stored
     * by name or by id): every destination column of DEST_COLUMNS and the rules
     * of time conditions. $except: table => null to leave it out (a caller that
     * lists those rows itself), or [column, value] to leave out the rows of the
     * thing being deleted (an IVR's own entries). A table of a feature that is
     * not installed counts as none.
     *
     * @param string|list<string> $ids
     * @param array<string, null|array{0: string, 1: int|string}> $except
     */
    public static function usageCount(string $type, $ids, array $except = []): int {
        $ids = array_values(array_unique(array_map('strval', (array) $ids)));
        if ($ids === []) {
            return 0;
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $db = \getDB();
        $n = 0;
        $tables = self::DEST_COLUMNS + ['pbx_time_conditions#rules' => ['rules']];
        foreach ($tables as $key => $prefixes) {
            $table = explode('#', $key)[0];
            if (array_key_exists($table, $except) && $except[$table] === null) {
                continue;
            }
            [$skipSql, $skipArg] = isset($except[$table]) ? [' AND ' . $except[$table][0] . ' != ?', [$except[$table][1]]] : ['', []];
            foreach ($prefixes as $p) {
                try {
                    if ($p === 'rules') {
                        $alt = implode('|', array_map(fn($id) => preg_quote($id), $ids));
                        $st = $db->prepare("SELECT COUNT(*) FROM {$table} WHERE rules_json REGEXP ?{$skipSql}");
                        $st->execute(['"(match|nomatch)_dest_type":"' . preg_quote($type) . '","(match|nomatch)_dest_id":"?(' . $alt . ')"?[,}]', ...$skipArg]);
                    } else {
                        $st = $db->prepare("SELECT COUNT(*) FROM {$table} WHERE {$p}_type = ? AND {$p}_id IN ({$in}){$skipSql}");
                        $st->execute([$type, ...$ids, ...$skipArg]);
                    }
                    $n += (int) $st->fetchColumn();
                } catch (\Throwable $e) {
                }
            }
        }
        // An AI agent's transfer targets live in its settings ({transfer, …} in the instructions), not in a column.
        if (in_array($type, ['extension', 'queue', 'ring_group'], true) && !array_key_exists('pbx_ai_apps', $except)) {
            try {
                foreach ($db->query("SELECT config FROM pbx_ai_apps WHERE app_type = 'builtin_agent'")->fetchAll(\PDO::FETCH_COLUMN) as $json) {
                    foreach ((array) (json_decode((string) $json, true)['transfers'] ?? []) as $t) {
                        if (($t['type'] ?? '') === $type && in_array((string) ($t['target'] ?? ''), $ids, true)) {
                            $n++;
                            break;
                        }
                    }
                }
            } catch (\Throwable $e) {
            }
        }
        // Pre-Queue AI representative assigned to a queue (pbx_queues.pre_queue_ai_app_id).
        if (in_array($type, ['ai_app', 'builtin_ai_agent'], true)
            && !(array_key_exists('pbx_queues', $except) && $except['pbx_queues'] === null)) {
            $numIds = array_values(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0));
            if ($numIds !== []) {
                try {
                    [$skipSql, $skipArg] = isset($except['pbx_queues']) ? [' AND ' . $except['pbx_queues'][0] . ' != ?', [$except['pbx_queues'][1]]] : ['', []];
                    $qIn = implode(',', array_fill(0, count($numIds), '?'));
                    $st = $db->prepare("SELECT COUNT(*) FROM pbx_queues WHERE pre_queue_ai_app_id IN ({$qIn}){$skipSql}");
                    $st->execute([...$numIds, ...$skipArg]);
                    $n += (int) $st->fetchColumn();
                } catch (\Throwable $e) {
                }
            }
        }
        return $n;
    }

    /**
     * Resolve a stored dest_type/dest_id pair to its current human-readable name
     * (e.g. 'queue' + 'queue_cc' -> "CM (queue_cc)"). Returns null if the module is
     * unknown or the id no longer matches anything (e.g. the target was deleted) —
     * callers should treat null as "broken reference" rather than falling back to
     * the raw id silently.
     *
     * Pass the same $cache array (by reference) across repeated calls in a loop to
     * avoid re-querying getOptions() for every row of the same dest_type.
     */
    public static function resolveLabel(?string $destType, $destId, array &$cache = []): ?string {
        if (empty($destType)) return null;
        if ($destType === 'extension' && (string)$destId === '__did__') {
            self::init();
            return ExtensionModule::autoDidOption()['name'];
        }
        $mod = self::getModule($destType);
        if (!$mod) return null;
        if (!isset($cache[$destType])) {
            $cache[$destType] = $mod->getOptions();
        }
        foreach ($cache[$destType] as $opt) {
            if ((string)$opt['id'] === (string)$destId) return $opt['name'];
        }
        // A queue is listed by name, but the dialplan also accepts its numeric
        // id (DialplanDestinationBuilder), which is what the REST API and the
        // services store when given an id: the call reached the queue while
        // the IVR page said "not found".
        if ($destType === 'queue' && ctype_digit((string)$destId)) {
            $stmt = getDB()->prepare('SELECT queue_name FROM pbx_queues WHERE id = ?');
            $stmt->execute([(int)$destId]);
            $name = $stmt->fetchColumn();
            if ($name !== false) {
                foreach ($cache[$destType] as $opt) {
                    if ((string)$opt['id'] === (string)$name) return $opt['name'];
                }
            }
        }
        return null;
    }

    /**
     * Consistent badge color per destination type, shared across all admin screens
     * (inbound routes, IVR, time conditions) so the same target type always reads the
     * same color no matter which page it's shown on.
     */
    public static function badgeClassFor(?string $destType): string {
        static $map = [
            'queue'          => 'badge-success',
            'ivr'            => 'badge-primary',
            'extension'      => 'badge-info',
            'fax'            => 'badge-warning',
            'announcement'   => 'badge-purple',
            'call_modifier'  => 'badge-purple',
            'time_condition' => 'badge-teal',
            'outbound_route' => 'badge-indigo',
            'paging'         => 'badge-warning',
            'voicemail_blast' => 'badge-indigo',
            'hangup'         => 'badge-danger',
        ];
        if (isset($map[$destType])) {
            return $map[$destType];
        }
        if ($destType !== null && $destType !== '') {
            $mod = self::getModule($destType);
            if ($mod instanceof PBXPluginDestinationInterface) {
                $cls = trim($mod->getBadgeClass());
                if (preg_match('/^badge-[a-z0-9-]{2,24}$/D', $cls) === 1) {
                    return $cls;
                }
            }
        }
        return 'badge-info';
    }
}

if (class_exists('PortalHooks', false)) {
    \PortalHooks::setProvider('destinations.is_registered', static function (string $type): bool {
        return DestinationRegistry::getModule($type) !== null;
    });
}
