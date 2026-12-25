<?php

declare(strict_types=1);

require_once __DIR__ . '/PbxMcpCallControl.php';
require_once dirname(__DIR__, 2) . '/web/src/asterisk_helper.php';
require_once dirname(__DIR__, 2) . '/web/src/services/RegistrationService.php';
require_once dirname(__DIR__, 2) . '/web/src/services/HealthService.php';
require_once dirname(__DIR__, 2) . '/web/src/services/CcAsteriskSnapshot.php';
require_once dirname(__DIR__, 2) . '/web/src/repositories/QueueReportRepository.php';

final class PbxMcpQueries
{
    private const QUEUE_LIMIT = 100;
    private const MAX_REPORT_HOURS = 24;
    private const EXTENSION_PATTERN = '^[0-9]{2,10}$';
    private const EMPTY_INPUT = ['type' => 'object', 'additionalProperties' => false];
    private const READ_ONLY = ['readOnlyHint' => true, 'openWorldHint' => false];
    private const DEFAULT_TOOLS = ['pbx_health', 'extension_status', 'queue_summary', 'call_statistics'];
    private const HISTORY_INPUT = [
        'type' => 'object', 'additionalProperties' => false, 'properties' => [
            'hours' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 168, 'default' => 24],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20],
            'direction' => ['type' => 'string', 'enum' => ['inbound', 'outbound', 'internal', 'transit']],
            'status' => ['type' => 'string', 'enum' => ['ANSWERED', 'NO ANSWER', 'BUSY', 'ABANDON']],
        ],
        'examples' => [
            ['hours' => 24, 'direction' => 'inbound', 'status' => 'NO ANSWER', 'limit' => 20],
            ['hours' => 1, 'limit' => 10],
        ],
    ];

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
                'examples' => [['extension' => '101']],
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
                'examples' => [['hours' => 1], ['hours' => 24]],
            ],
            'annotations' => self::READ_ONLY,
        ],
        'registration_summary' => [
            'name' => 'registration_summary',
            'description' => 'Read how many active extensions have registered desk, web or mobile devices.',
            'inputSchema' => self::EMPTY_INPUT,
            'annotations' => self::READ_ONLY,
        ],
        'trunk_registration_summary' => [
            'name' => 'trunk_registration_summary',
            'description' => 'Count active trunks by outbound registration state.',
            'inputSchema' => self::EMPTY_INPUT,
            'annotations' => self::READ_ONLY,
        ],
        'queue_performance' => [
            'name' => 'queue_performance',
            'description' => 'Read aggregate performance metrics for one queue for the last 1 to 24 hours.',
            'inputSchema' => self::EMPTY_INPUT + [
                'properties' => [
                    'queue_id' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 2147483647],
                    'hours' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_REPORT_HOURS, 'default' => 1],
                ],
                'required' => ['queue_id'],
                'examples' => [['queue_id' => 1, 'hours' => 1], ['queue_id' => 2, 'hours' => 24]],
            ],
            'annotations' => self::READ_ONLY,
        ],
        'call_history' => [
            'name' => 'call_history',
            'description' => 'Find recent calls by time window, direction and status. Results contain no caller details.',
            'inputSchema' => self::HISTORY_INPUT,
            'annotations' => self::READ_ONLY,
        ],
        'recording_search' => [
            'name' => 'recording_search',
            'description' => 'Find recent call recordings and return links that open in the authenticated AiPBX portal.',
            'inputSchema' => self::HISTORY_INPUT,
            'annotations' => self::READ_ONLY,
        ],
        'active_calls' => [
            'name' => 'active_calls',
            'description' => 'List active PBX extension calls and parked slots with masked external caller numbers.',
            'inputSchema' => self::EMPTY_INPUT + [
                'properties' => ['extension' => ['type' => 'string', 'pattern' => self::EXTENSION_PATTERN]],
                'examples' => [['extension' => '101']],
            ],
            'annotations' => self::READ_ONLY,
        ],
    ];

    public static function savedToolSelection(): ?array
    {
        $entry = PluginManager::kvGet('pbx-mcp', 'configuration', 'tools');
        if ($entry === null) {
            return null;
        }
        return is_array($entry['value']) ? $entry['value'] : [];
    }

    public static function enabledTools(?array $enabled): array
    {
        $enabled ??= self::DEFAULT_TOOLS;
        if (!array_is_list($enabled)) {
            return [];
        }
        return array_filter(self::TOOLS, static fn(string $name): bool => in_array($name, $enabled, true), ARRAY_FILTER_USE_KEY);
    }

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
            'registration_summary' => self::registrations(),
            'trunk_registration_summary' => self::trunkRegistrations(),
            'queue_performance' => self::queuePerformance($args['queue_id'] ?? null, array_key_exists('hours', $args) ? $args['hours'] : 1),
            'call_history', 'recording_search' => self::history($args, $name === 'recording_search'),
            'active_calls' => PbxMcpCallControl::activeCalls($args),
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
        $own = AsteriskHelper::endpointStatuses($statuses, $number);
        // Keys stay the RegistrationService::KINDS values ("desk", "web",
        // "mobile"); the endpoint suffixes are only the lookup mechanism.
        $rawByKind = [
            'desk' => $own['sip'] ?? ($statuses[$number] ?? null),
            'web' => $own['webrtc'],
            'mobile' => $own['mobile'],
        ];
        $devices = [];
        foreach ($rawByKind as $kind => $raw) {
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

    private static function registrations(): array
    {
        $result = AsteriskHelper::execCLI('database show registrar', true);
        if (empty($result['success'])) {
            return ['available' => false];
        }
        $contacts = RegistrationService::parseRegistrar((string) $result['output']);
        $rows = DBHelper::fetchAll("SELECT DISTINCT extension FROM sys_users WHERE is_active = 1 AND COALESCE(extension_type, 'sip') = 'sip' AND extension IS NOT NULL AND extension <> ''");
        $counts = ['desk' => 0, 'web' => 0, 'mobile' => 0];
        $without = 0;
        $now = time();
        foreach ($rows as $row) {
            $extension = (string) $row['extension'];
            $registered = false;
            foreach (RegistrationService::KINDS as $suffix => $kind) {
                $devices = $contacts[$extension . '-' . $suffix] ?? [];
                if ($suffix === 'sip') {
                    $devices = array_merge($devices, $contacts[$extension] ?? []);
                }
                foreach ($devices as $contact) {
                    if ($contact['expires'] > $now) {
                        $counts[$kind]++;
                        $registered = true;
                        break;
                    }
                }
            }
            if (!$registered) {
                $without++;
            }
        }
        return ['available' => true, 'extensions' => count($rows), 'registered_by_device' => $counts, 'without_registration' => $without];
    }

    private static function trunkRegistrations(): array
    {
        $result = AsteriskHelper::execCLI('pjsip show registrations', true);
        if (empty($result['success'])) {
            return ['available' => false];
        }
        $registrations = RegistrationService::parseRegistrations((string) $result['output']);
        $trunks = DBHelper::fetchAll('SELECT trunk_name, registration_enabled FROM pbx_trunks WHERE is_active = 1');
        $counts = array_fill_keys(['registered', 'unregistered', 'rejected', 'stopped', 'retrying', 'unknown', 'unreported', 'without_registration'], 0);
        foreach ($trunks as $trunk) {
            $name = (string) $trunk['trunk_name'];
            $registration = $registrations[$name . '-reg'] ?? $registrations[$name] ?? null;
            $state = $registration === null
                ? (empty($trunk['registration_enabled']) ? 'without_registration' : 'unreported')
                : strtolower(strtok($registration['status'], ' ') ?: 'unknown');
            $counts[array_key_exists($state, $counts) ? $state : 'unknown']++;
        }
        return ['available' => true, 'trunks' => count($trunks), 'states' => $counts];
    }

    private static function queuePerformance(mixed $queueId, mixed $hours): array
    {
        if (!is_int($queueId) || $queueId < 1 || $queueId > 2147483647) {
            throw new InvalidArgumentException('A queue ID is required');
        }
        if (!is_int($hours) || $hours < 1 || $hours > self::MAX_REPORT_HOURS) {
            throw new InvalidArgumentException('hours must be an integer between 1 and 24');
        }
        $queue = DBHelper::fetchColumn('SELECT queue_name FROM pbx_queues WHERE id = ? AND is_active = 1', [$queueId]);
        if (!is_string($queue) || $queue === '') {
            throw new InvalidArgumentException('Active queue not found');
        }
        $now = time();
        $target = 20;
        $calls = QueueReportRepository::calls($now - $hours * 3600, $now, [$queue]);
        return [
            'queue_id' => $queueId, 'hours' => $hours, 'service_level_target_seconds' => $target,
            'metrics' => QueueStats::kpis($calls, $target),
        ];
    }

    private static function history(array $args, bool $recordingsOnly): array
    {
        $input = $args + ['hours' => 24, 'limit' => 20, 'direction' => '', 'status' => ''];
        $hours = $input['hours'];
        $limit = $input['limit'];
        $direction = $input['direction'];
        $status = $input['status'];
        if (!is_int($hours) || $hours < 1 || $hours > 168 || !is_int($limit) || $limit < 1 || $limit > 50
            || (array_key_exists('direction', $args) && !in_array($direction, self::HISTORY_INPUT['properties']['direction']['enum'], true))
            || (array_key_exists('status', $args) && !in_array($status, self::HISTORY_INPUT['properties']['status']['enum'], true))) {
            throw new InvalidArgumentException('Invalid call history filter');
        }
        $now = time();
        $rows = CdrReportRepository::historySummaries(date('Y-m-d H:i:s', $now - $hours * 3600), date('Y-m-d H:i:s', $now), $status, $direction, $recordingsOnly, $limit + 1);
        $records = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            $record = [
                'id' => (int) $row['id'], 'started_at' => $row['start_time'], 'direction' => $row['direction'], 'status' => $row['status'],
                'duration_seconds' => (int) $row['duration'], 'talk_seconds' => (int) $row['billsec'],
            ];
            if ($recordingsOnly) {
                $record['portal_url'] = rtrim(ForgotPasswordService::portalUrl(), '/') . '/api/cc_audio.php?id=' . $record['id'];
            }
            $records[] = $record;
        }
        return ['hours' => $hours, 'records' => $records, 'truncated' => count($rows) > $limit];
    }
}
