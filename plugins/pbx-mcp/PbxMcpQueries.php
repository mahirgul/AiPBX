<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/src/asterisk_helper.php';
require_once dirname(__DIR__, 2) . '/web/src/services/RegistrationService.php';
require_once dirname(__DIR__, 2) . '/web/src/services/HealthService.php';
require_once dirname(__DIR__, 2) . '/web/src/services/CcAsteriskSnapshot.php';

final class PbxMcpQueries
{
    private const QUEUE_LIMIT = 100;
    private const MAX_REPORT_HOURS = 24;
    private const EXTENSION_PATTERN = '^[0-9]{2,10}$';
    private const EMPTY_INPUT = ['type' => 'object', 'additionalProperties' => false];
    private const READ_ONLY = ['readOnlyHint' => true, 'openWorldHint' => false];

    public const TOOLS = [
        'pbx_health' => [
            'name' => 'pbx_health',
            'description' => 'Read the latest recorded PBX health check states and times.',
            'inputSchema' => self::EMPTY_INPUT,
            'annotations' => self::READ_ONLY,
        ],
        'extension_status' => [
            'name' => 'extension_status',
            'description' => 'Read the status of one internal extension and its SIP devices.',
            'inputSchema' => self::EMPTY_INPUT + [
                'properties' => ['extension' => ['type' => 'string', 'pattern' => self::EXTENSION_PATTERN]],
                'required' => ['extension'],
            ],
            'annotations' => self::READ_ONLY,
        ],
        'queue_summary' => [
            'name' => 'queue_summary',
            'description' => 'Read waiting-call counts for up to 100 active queues. Missing live counts are null.',
            'inputSchema' => self::EMPTY_INPUT,
            'annotations' => self::READ_ONLY,
        ],
        'call_statistics' => [
            'name' => 'call_statistics',
            'description' => 'Read aggregate call counts and durations for the last 1 to 24 hours.',
            'inputSchema' => self::EMPTY_INPUT + [
                'properties' => ['hours' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_REPORT_HOURS, 'default' => self::MAX_REPORT_HOURS]],
            ],
            'annotations' => self::READ_ONLY,
        ],
    ];

    public static function run(string $name, array $args): array
    {
        $properties = self::TOOLS[$name]['inputSchema']['properties'] ?? [];
        if (array_diff_key($args, $properties) !== []) {
            throw new InvalidArgumentException('Unexpected tool argument');
        }
        return match ($name) {
            'pbx_health' => self::health(),
            'extension_status' => self::extension($args['extension'] ?? null),
            'queue_summary' => self::queues(),
            'call_statistics' => self::calls(array_key_exists('hours', $args) ? $args['hours'] : self::MAX_REPORT_HOURS),
            default => throw new InvalidArgumentException('Unknown tool'),
        };
    }

    private static function health(): array
    {
        $checks = [];
        foreach (HealthService::checks() as $check) {
            $checks[] = [
                'check' => $check['key'],
                'status' => $check['status'],
                'checked_at' => $check['checked_at'],
            ];
        }
        return ['checks' => $checks];
    }

    private static function extension(mixed $number): array
    {
        if (!is_string($number) || !preg_match('/' . self::EXTENSION_PATTERN . '/D', $number)) {
            throw new InvalidArgumentException('A numeric internal extension is required');
        }
        $row = DBHelper::fetchOne(
            "SELECT is_active, dnd_enabled FROM sys_users WHERE extension = ? AND COALESCE(extension_type, 'sip') = 'sip' LIMIT 1",
            [$number]
        );
        if (!$row || empty($row['is_active'])) {
            return ['active' => false];
        }
        $statuses = AsteriskHelper::getPJSIPStatuses();
        $devices = [];
        foreach (RegistrationService::KINDS as $suffix => $kind) {
            $raw = $statuses[$number . '-' . $suffix] ?? ($suffix === 'sip' ? ($statuses[$number] ?? null) : null);
            $devices[$kind] = match ($raw) {
                'Busy', 'On Hold' => 'busy',
                'Ringing', 'Ring+Inuse' => 'ringing',
                default => AsteriskHelper::classifyStatus($raw) ?? 'unknown',
            };
        }
        return ['active' => true, 'dnd' => (bool) $row['dnd_enabled'], 'devices' => $devices];
    }

    private static function queues(): array
    {
        $waiting = [];
        foreach (CcAsteriskSnapshot::lines('queue show') as $line) {
            if (preg_match('/^([a-z0-9_-]+)\s+has\s+(\d+)\s+calls\b/i', trim($line), $match)) {
                $waiting[$match[1]] = (int) $match[2];
            }
        }
        $rows = DBHelper::fetchAll('SELECT id, queue_name FROM pbx_queues WHERE is_active = 1 ORDER BY id LIMIT ' . (self::QUEUE_LIMIT + 1));
        $queues = [];
        foreach (array_slice($rows, 0, self::QUEUE_LIMIT) as $row) {
            $queues[] = ['queue_id' => (int) $row['id'], 'waiting_calls' => $waiting[$row['queue_name']] ?? null];
        }
        return ['queues' => $queues, 'truncated' => count($rows) > self::QUEUE_LIMIT];
    }

    private static function calls(mixed $hours): array
    {
        if (!is_int($hours) || $hours < 1 || $hours > self::MAX_REPORT_HOURS) {
            throw new InvalidArgumentException('hours must be an integer between 1 and 24');
        }
        $now = time();
        $from = date('Y-m-d H:i:s', $now - $hours * 3600);
        $to = date('Y-m-d H:i:s', $now);
        $counts = HealthService::callStats($from, $to);
        $fields = array_fill_keys(['total', 'inbound', 'outbound', 'internal', 'answered', 'missed', 'busy', 'avg_talk', 'total_duration'], true);
        return ['hours' => $hours, 'counts' => array_intersect_key($counts, $fields)];
    }
}
