<?php

declare(strict_types=1);

require_once __DIR__ . '/PbxMcpOAuth.php';
require_once dirname(__DIR__, 2) . '/web/src/audit_log.php';
require_once dirname(__DIR__, 2) . '/web/src/services/AgentCallControl.php';
require_once dirname(__DIR__, 2) . '/web/src/services/CcAsteriskSnapshot.php';
require_once dirname(__DIR__, 2) . '/web/src/services/ParkingService.php';

/** Live call inspection and AMI call control tools for the PBX MCP server. */
final class PbxMcpCallControl
{
    private const SLUG = 'pbx-mcp';
    private const EXTENSION_PATTERN = '^[0-9]{2,10}$';
    private const TARGET_PATTERN = '^\+?[0-9]{2,20}$';
    private const SAFE_CHANNEL_REGEX = '#^[A-Za-z0-9_./@;-]{1,160}$#D';
    private const ACTIVE_CALL_LIMIT = 100;

    public const DEFAULT_ENABLED_TOOLS = ['call_originate', 'call_transfer', 'call_park', 'call_hangup'];

    public const TOOLS = [
        'call_originate' => [
            'name' => 'call_originate',
            'description' => 'Originate an outbound or internal call from an active SIP extension.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'extension' => ['type' => 'string', 'pattern' => self::EXTENSION_PATTERN],
                    'target' => ['type' => 'string', 'pattern' => self::TARGET_PATTERN],
                ],
                'required' => ['extension', 'target'],
                'additionalProperties' => false,
                'examples' => [
                    ['extension' => '101', 'target' => '102'],
                    ['extension' => '101', 'target' => '+15550100'],
                ],
            ],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => true],
        ],
        'call_transfer' => [
            'name' => 'call_transfer',
            'description' => 'Blind-transfer the active bridged call on a SIP extension to another destination.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'extension' => ['type' => 'string', 'pattern' => self::EXTENSION_PATTERN],
                    'target' => ['type' => 'string', 'pattern' => self::TARGET_PATTERN],
                ],
                'required' => ['extension', 'target'],
                'additionalProperties' => false,
                'examples' => [
                    ['extension' => '101', 'target' => '105'],
                ],
            ],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => true],
        ],
        'call_park' => [
            'name' => 'call_park',
            'description' => 'Park the active two-party call bridged on a SIP extension into the default parking lot.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'extension' => ['type' => 'string', 'pattern' => self::EXTENSION_PATTERN],
                ],
                'required' => ['extension'],
                'additionalProperties' => false,
                'examples' => [
                    ['extension' => '101'],
                ],
            ],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false],
        ],
        'call_hangup' => [
            'name' => 'call_hangup',
            'description' => 'Hang up active calls on a SIP extension.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'extension' => ['type' => 'string', 'pattern' => self::EXTENSION_PATTERN],
                ],
                'required' => ['extension'],
                'additionalProperties' => false,
                'examples' => [
                    ['extension' => '101'],
                ],
            ],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false],
        ],
    ];

    /** Test seam returning core show channels concise lines; null reads live Asterisk. */
    public static ?Closure $channelLinesProvider = null;

    /** Test seam executing an AMI action; null calls sendAMICommand(). */
    public static ?Closure $amiExecutor = null;

    public static function enabled(): bool
    {
        return PluginManager::getSetting(self::SLUG, 'call_control_enabled', '0') === '1';
    }

    public static function allowExternal(): bool
    {
        return PluginManager::getSetting(self::SLUG, 'allow_external_call_control', '0') === '1';
    }

    /** @return list<string>|null */
    public static function savedToolSelection(): ?array
    {
        $entry = PluginManager::kvGet(self::SLUG, 'configuration', 'call_control_tools');
        if ($entry === null) {
            return null;
        }
        return is_array($entry['value']) ? array_values(array_filter($entry['value'], 'is_string')) : [];
    }

    /**
     * @param array<mixed>|null $selection
     * @return array<string, array<string, mixed>>
     */
    public static function enabledTools(?array $selection = null): array
    {
        if (!self::enabled()) {
            return [];
        }
        $enabled = $selection ?? self::savedToolSelection() ?? self::DEFAULT_ENABLED_TOOLS;
        if (!array_is_list($enabled)) {
            return [];
        }
        return array_filter(self::TOOLS, static fn(string $name): bool => in_array($name, $enabled, true), ARRAY_FILTER_USE_KEY);
    }

    public static function maskExternalNumber(string $raw): string
    {
        $digits = preg_replace('/[^0-9]/', '', $raw) ?? '';
        if (strlen($digits) >= 6) {
            return '***' . substr($digits, -4);
        }
        return '***';
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public static function activeCalls(array $args): array
    {
        if (array_diff_key($args, ['extension' => true]) !== []) {
            throw new InvalidArgumentException('Unexpected tool argument');
        }
        $extFilter = null;
        if (array_key_exists('extension', $args)) {
            $extFilter = $args['extension'];
            if (!is_string($extFilter) || !preg_match('/' . self::EXTENSION_PATTERN . '/D', $extFilter)) {
                throw new InvalidArgumentException('A numeric internal extension is required');
            }
        }

        [$activeExtensions, $internalNumbers] = self::internalDirectory();
        $lines = self::channelLines();
        $byChannel = [];
        foreach ($lines as $line) {
            $cols = explode('!', $line);
            if (count($cols) >= 14 && $cols[0] !== '') {
                $byChannel[$cols[0]] = $cols;
            }
        }

        $calls = [];
        foreach ($byChannel as $chanName => $cols) {
            if (!preg_match('#^PJSIP/([0-9]{2,10})-(sip|webrtc|mob-webrtc)-#', $chanName, $match)) {
                continue;
            }
            $ext = $match[1];
            if (!isset($activeExtensions[$ext])) {
                continue;
            }
            if ($extFilter !== null && $ext !== $extFilter) {
                continue;
            }
            $kind = match ($match[2]) {
                'sip' => 'desk',
                'webrtc' => 'web',
                default => 'mobile',
            };
            $state = strtolower(trim($cols[4]));
            $duration = max(0, (int) $cols[11]);
            $unique = trim($cols[13]) !== '' ? trim($cols[13]) : $chanName;
            $peerChannel = findCallerChannelForAgent($ext, $lines, $chanName);
            [$peerType, $peer] = self::classifyPeer($peerChannel, $cols, $byChannel, $activeExtensions, $internalNumbers, $ext);

            $calls[] = [
                'call_id' => substr(hash('sha256', 'mcp-call:' . $unique), 0, 12),
                'extension' => $ext,
                'device' => $kind,
                'state' => $state !== '' ? $state : 'unknown',
                'duration_seconds' => $duration,
                'peer_type' => $peerType,
                'peer' => $peer,
            ];
        }

        $truncated = count($calls) > self::ACTIVE_CALL_LIMIT;
        return [
            'calls' => array_slice($calls, 0, self::ACTIVE_CALL_LIMIT),
            'parked_calls' => self::listParkedCalls($internalNumbers),
            'truncated' => $truncated,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @param array<string, mixed>|null $principal
     * @param list<string> $grantedScopes
     * @return array<string, mixed>
     */
    public static function run(string $name, array $args, ?array $principal, array $grantedScopes, string $callerIdentity = ''): array
    {
        if (!self::enabled()) {
            throw new InvalidArgumentException('PBX call control is disabled');
        }
        $descriptor = self::TOOLS[$name] ?? null;
        if ($descriptor === null) {
            throw new InvalidArgumentException('Unknown call-control tool');
        }
        $properties = $descriptor['inputSchema']['properties'];
        if (array_diff_key($args, $properties) !== []) {
            throw new InvalidArgumentException('Unexpected tool argument');
        }
        self::assertAuthorized($principal, $grantedScopes);
        $extUser = self::activeExtensionUser($args['extension'] ?? null);
        $extension = (string) $extUser['extension'];
        $actorUserId = $principal !== null ? (int) $principal['user_id'] : null;

        return match ($name) {
            'call_originate' => self::originate($extension, $extUser, $args['target'] ?? null, $actorUserId, $callerIdentity),
            'call_transfer' => self::transfer($extension, $extUser, $args['target'] ?? null, $actorUserId, $callerIdentity),
            'call_park' => self::park($extension, $actorUserId, $callerIdentity),
            'call_hangup' => self::hangup($extension, $actorUserId, $callerIdentity),
            default => throw new InvalidArgumentException('Unknown call-control tool'),
        };
    }

    /**
     * @param array<string, mixed>|null $principal
     * @param list<string> $grantedScopes
     */
    private static function assertAuthorized(?array $principal, array $grantedScopes): void
    {
        if ($principal !== null) {
            $userId = (int) ($principal['user_id'] ?? 0);
            if (!in_array(PbxMcpOAuth::CALL_CONTROL, $principal['scopes'] ?? [], true)
                || $userId <= 0 || !PbxMcpOAuth::isActiveAdmin($userId)) {
                throw new InvalidArgumentException('Additional authorization scope required for call control');
            }
            return;
        }
        if (!in_array(PbxMcpOAuth::CALL_CONTROL, $grantedScopes, true)) {
            throw new InvalidArgumentException('API key lacks the mcp:call_control scope');
        }
    }

    /** @return array<string, mixed> */
    private static function activeExtensionUser(mixed $extension): array
    {
        if (!is_string($extension) || !preg_match('/' . self::EXTENSION_PATTERN . '/D', $extension)) {
            throw new InvalidArgumentException('A numeric internal extension is required');
        }
        $row = DBHelper::fetchOne(
            "SELECT id, extension, outbound_group, permission_group_id
             FROM sys_users
             WHERE extension = ? AND is_active = 1 AND COALESCE(extension_type, 'sip') = 'sip'
             LIMIT 1",
            [$extension]
        );
        if (!$row) {
            throw new InvalidArgumentException('Active SIP extension not found');
        }
        return $row;
    }

    /** @return array{0: string, 1: bool} */
    private static function validateTarget(string $extension, mixed $target): array
    {
        if (!is_string($target) || !preg_match('/' . self::TARGET_PATTERN . '/D', $target)) {
            throw new InvalidArgumentException('A valid numeric target destination is required');
        }
        if ($target === $extension) {
            throw new InvalidArgumentException('Cannot target the same extension');
        }
        [, $internalNumbers] = self::internalDirectory();
        $isInternal = preg_match('/' . self::EXTENSION_PATTERN . '/D', $target) === 1
            && isset($internalNumbers[$target]);
        if (!$isInternal && !self::allowExternal()) {
            throw new InvalidArgumentException('External destinations are disabled by PBX MCP call-control policy');
        }
        return [$target, $isInternal];
    }

    /**
     * @param array<string, mixed> $extUser
     * @return array<string, mixed>
     */
    private static function originate(string $extension, array $extUser, mixed $rawTarget, ?int $actorUserId, string $callerIdentity): array
    {
        [$target, $isInternal] = self::validateTarget($extension, $rawTarget);
        [$outboundContext, $permGroup] = agentDialScope($extUser, getDB());
        $cmd = buildOriginateCommand($extension, $target, $outboundContext, $permGroup);
        $res = self::ami($cmd);
        if (!$res || !str_contains($res, 'Response: Success')) {
            throw new InvalidArgumentException('Failed to originate call for extension');
        }
        $displayTarget = $isInternal ? $target : self::maskExternalNumber($target);
        self::audit($extension, "MCP call_originate from {$extension} to {$displayTarget}", $actorUserId, $callerIdentity);
        return [
            'status' => 'originated',
            'extension' => $extension,
            'target' => $displayTarget,
            'target_type' => $isInternal ? 'internal' : 'external',
        ];
    }

    /**
     * @param array<string, mixed> $extUser
     * @return array<string, mixed>
     */
    private static function transfer(string $extension, array $extUser, mixed $rawTarget, ?int $actorUserId, string $callerIdentity): array
    {
        [$target, $isInternal] = self::validateTarget($extension, $rawTarget);
        $lines = self::channelLines();
        $caller = findCallerChannelForAgent($extension, $lines);
        if ($caller === null || !preg_match(self::SAFE_CHANNEL_REGEX, $caller)) {
            throw new InvalidArgumentException('No active bridged call found for extension');
        }
        $ok = redirectAgentCaller(
            $caller,
            $target,
            $extUser,
            getDB(),
            static fn(string $cmd): string|false => self::ami($cmd)
        );
        if (!$ok) {
            throw new InvalidArgumentException('Failed to transfer active call');
        }
        $displayTarget = $isInternal ? $target : self::maskExternalNumber($target);
        self::audit($extension, "MCP call_transfer from {$extension} to {$displayTarget}", $actorUserId, $callerIdentity);
        return [
            'status' => 'transferred',
            'extension' => $extension,
            'target' => $displayTarget,
            'target_type' => $isInternal ? 'internal' : 'external',
        ];
    }

    /** @return array<string, mixed> */
    private static function park(string $extension, ?int $actorUserId, string $callerIdentity): array
    {
        if (empty(ParkingService::getConfig()['is_active'])) {
            throw new InvalidArgumentException('Call parking is disabled on this PBX');
        }
        $lines = self::channelLines();
        $devicePattern = '#^PJSIP/' . preg_quote($extension, '#') . '-(sip|webrtc|mob-webrtc)-#';
        $device = null;
        $caller = null;
        foreach (findAgentChannels($extension, $lines) as $candidate) {
            if (!preg_match($devicePattern, $candidate) || !preg_match(self::SAFE_CHANNEL_REGEX, $candidate)) {
                continue;
            }
            $bridged = findCallerChannelForAgent($extension, $lines, $candidate);
            if ($bridged !== null && preg_match(self::SAFE_CHANNEL_REGEX, $bridged)) {
                $device = $candidate;
                $caller = $bridged;
                break;
            }
        }
        if ($device === null || $caller === null) {
            throw new InvalidArgumentException('No parkable two-party call found for extension');
        }
        $res = self::ami("Action: Park\r\nChannel: {$caller}\r\nAnnounceChannel: {$device}\r\nTimeoutChannel: {$device}\r\nParkinglot: default\r\n\r\n");
        if (!$res || !str_contains($res, 'Response: Success')) {
            throw new InvalidArgumentException('Failed to park active call');
        }
        $slot = null;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $parked = self::ami("Action: ParkedCalls\r\nParkingLot: default\r\n\r\n", 'ParkedCallsComplete');
            $slot = $parked ? parkedSlotForChannel($parked, $caller) : null;
            if ($slot !== null) {
                break;
            }
            if ($attempt < 2 && self::$amiExecutor === null) {
                usleep(75_000);
            }
        }
        self::audit($extension, "MCP call_park on {$extension}", $actorUserId, $callerIdentity);
        return [
            'status' => 'parked',
            'extension' => $extension,
            'parking_slot' => $slot,
        ];
    }

    /** @return array<string, mixed> */
    private static function hangup(string $extension, ?int $actorUserId, string $callerIdentity): array
    {
        $channels = array_values(array_filter(
            findAgentChannels($extension, self::channelLines()),
            static fn(string $ch): bool => preg_match(self::SAFE_CHANNEL_REGEX, $ch) === 1
        ));
        if ($channels === []) {
            return [
                'status' => 'no_active_call',
                'extension' => $extension,
                'hung_up_channels' => 0,
            ];
        }
        $hungUp = 0;
        foreach ($channels as $ch) {
            $res = self::ami("Action: Hangup\r\nChannel: {$ch}\r\n\r\n");
            if ($res && str_contains($res, 'Response: Success')) {
                $hungUp++;
            }
        }
        if ($hungUp === 0) {
            throw new InvalidArgumentException('Failed to hang up active call');
        }
        self::audit($extension, "MCP call_hangup on {$extension}", $actorUserId, $callerIdentity);
        return [
            'status' => 'hung_up',
            'extension' => $extension,
            'hung_up_channels' => $hungUp,
        ];
    }

    /** @return array{0: array<string, true>, 1: array<string, true>} */
    private static function internalDirectory(): array
    {
        $activeExtensions = [];
        $extRows = DBHelper::fetchAll(
            "SELECT extension FROM sys_users
             WHERE is_active = 1 AND COALESCE(extension_type, 'sip') = 'sip'
               AND extension IS NOT NULL AND extension <> ''"
        );
        foreach ($extRows as $row) {
            $ext = preg_replace('/[^0-9]/', '', (string) ($row['extension'] ?? '')) ?? '';
            if ($ext !== '') {
                $activeExtensions[$ext] = true;
            }
        }
        $internalNumbers = $activeExtensions;
        foreach (['pbx_queues', 'pbx_ring_groups', 'pbx_conferences'] as $table) {
            $rows = DBHelper::fetchAll(
                "SELECT internal_number FROM {$table} WHERE is_active = 1 AND internal_number IS NOT NULL AND internal_number <> ''"
            );
            foreach ($rows as $row) {
                $num = preg_replace('/[^0-9]/', '', (string) ($row['internal_number'] ?? '')) ?? '';
                if ($num !== '') {
                    $internalNumbers[$num] = true;
                }
            }
        }
        return [$activeExtensions, $internalNumbers];
    }

    /**
     * @param array<string, list<string>> $byChannel
     * @param array<string, true> $activeExtensions
     * @param array<string, true> $internalNumbers
     * @param list<string> $ownCols
     * @return array{0: string, 1: ?string}
     */
    private static function classifyPeer(
        ?string $peerChannel,
        array $ownCols,
        array $byChannel,
        array $activeExtensions,
        array $internalNumbers,
        string $ownExt
    ): array {
        if ($peerChannel !== null) {
            if (preg_match('#^PJSIP/([0-9]{2,10})-(sip|webrtc|mob-webrtc)-#', $peerChannel, $m)
                && isset($activeExtensions[$m[1]])) {
                return ['internal', $m[1]];
            }
            $peerCols = $byChannel[$peerChannel] ?? [];
            $cid = trim((string) ($peerCols[7] ?? ''));
            $digits = preg_replace('/[^0-9]/', '', $cid) ?? '';
            if ($digits !== '') {
                if (preg_match('/' . self::EXTENSION_PATTERN . '/D', $digits) === 1 && isset($internalNumbers[$digits])) {
                    return ['internal', $digits];
                }
                return ['external', self::maskExternalNumber($digits)];
            }
            $peerExten = preg_replace('/[^0-9]/', '', trim((string) ($peerCols[2] ?? ''))) ?? '';
            if ($peerExten !== '' && $peerExten !== $ownExt) {
                if (isset($internalNumbers[$peerExten])) {
                    return ['internal', $peerExten];
                }
                return ['external', self::maskExternalNumber($peerExten)];
            }
            return ['unknown', null];
        }

        foreach ([trim((string) ($ownCols[2] ?? '')), trim((string) ($ownCols[7] ?? ''))] as $candidate) {
            $digits = preg_replace('/[^0-9]/', '', $candidate) ?? '';
            if ($digits === '' || $digits === $ownExt) {
                continue;
            }
            if (isset($internalNumbers[$digits])) {
                return ['internal', $digits];
            }
            return ['external', self::maskExternalNumber($digits)];
        }
        return ['unknown', null];
    }

    /**
     * @param array<string, true> $internalNumbers
     * @return list<array<string, mixed>>
     */
    private static function listParkedCalls(array $internalNumbers): array
    {
        if (empty(ParkingService::getConfig()['is_active'])) {
            return [];
        }
        $events = self::ami("Action: ParkedCalls\r\nParkingLot: default\r\n\r\n", 'ParkedCallsComplete');
        if (!$events) {
            return [];
        }
        $parked = [];
        foreach (preg_split('/\r?\n\r?\n/', $events) ?: [] as $block) {
            if (!preg_match('/^Event:\s*ParkedCall\r?$/mi', $block)
                || !preg_match('/^ParkingSpace:\s*([0-9]{1,8})\r?$/mi', $block, $slotMatch)) {
                continue;
            }
            $cid = '';
            if (preg_match('/^ParkeeCallerIDNum:\s*([^\r\n]*)\r?$/mi', $block, $cidMatch)) {
                $cid = trim($cidMatch[1]);
            }
            $duration = 0;
            if (preg_match('/^ParkingDuration:\s*([0-9]+)\r?$/mi', $block, $durMatch)) {
                $duration = max(0, (int) $durMatch[1]);
            }
            $digits = preg_replace('/[^0-9]/', '', $cid) ?? '';
            if ($digits === '') {
                $peerType = 'unknown';
                $peer = null;
            } elseif (isset($internalNumbers[$digits])) {
                $peerType = 'internal';
                $peer = $digits;
            } else {
                $peerType = 'external';
                $peer = self::maskExternalNumber($digits);
            }
            $parked[] = [
                'slot' => $slotMatch[1],
                'peer_type' => $peerType,
                'peer' => $peer,
                'duration_seconds' => $duration,
            ];
        }
        return $parked;
    }

    /** @return list<string> */
    private static function channelLines(): array
    {
        $raw = self::$channelLinesProvider !== null
            ? (self::$channelLinesProvider)()
            : CcAsteriskSnapshot::lines('core show channels concise');
        return is_array($raw) ? array_values(array_filter($raw, 'is_string')) : [];
    }

    private static function ami(string $cmd, ?string $completionEvent = null): string|false
    {
        if (self::$amiExecutor !== null) {
            $result = (self::$amiExecutor)($cmd, $completionEvent);
            return is_string($result) ? $result : false;
        }
        return sendAMICommand($cmd, $completionEvent);
    }

    private static function audit(string $extension, string $summary, ?int $userId, string $callerIdentity): void
    {
        $suffix = $callerIdentity !== '' ? ' (' . $callerIdentity . ')' : '';
        writeAuditLog('plugins', 'mcp_call_control', $extension, $summary . $suffix, 'execute', $userId);
    }
}
