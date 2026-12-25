<?php

declare(strict_types=1);

require_once __DIR__ . '/PbxMcpOAuth.php';
require_once dirname(__DIR__, 2) . '/web/src/audit_log.php';
require_once dirname(__DIR__, 2) . '/web/src/services/AgentCallControl.php';
require_once dirname(__DIR__, 2) . '/web/src/services/CcAsteriskSnapshot.php';
require_once dirname(__DIR__, 2) . '/web/src/services/DialPermissionService.php';
require_once dirname(__DIR__, 2) . '/web/src/services/ParkingService.php';

/** Live call inspection and AMI call control tools for the PBX MCP server. */
final class PbxMcpCallControl
{
    private const SLUG = 'pbx-mcp';
    private const EXTENSION_PATTERN = '^[0-9]{2,10}$';
    private const TARGET_PATTERN = '^\+?[0-9]{2,20}$';
    private const CALL_ID_PATTERN = '^[a-f0-9]{12}$';
    private const REQUEST_ID_PATTERN = '^[A-Za-z0-9._-]{8,64}$';
    private const SAFE_CHANNEL_REGEX = '#^[A-Za-z0-9_./@;-]{1,160}$#D';
    private const ACTIVE_CALL_LIMIT = 100;
    private const ALLOWED_STATES = ['down', 'rsrvd', 'offhook', 'dialing', 'ring', 'ringing', 'up', 'busy', 'pre-ring', 'unknown'];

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
                    'client_request_id' => ['type' => 'string', 'pattern' => self::REQUEST_ID_PATTERN],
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
            'description' => 'Blind-transfer the active two-party bridged call on a SIP extension to another destination.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'extension' => ['type' => 'string', 'pattern' => self::EXTENSION_PATTERN],
                    'target' => ['type' => 'string', 'pattern' => self::TARGET_PATTERN],
                    'call_id' => ['type' => 'string', 'pattern' => self::CALL_ID_PATTERN],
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
                    'call_id' => ['type' => 'string', 'pattern' => self::CALL_ID_PATTERN],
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
                    'call_id' => ['type' => 'string', 'pattern' => self::CALL_ID_PATTERN],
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
            $cols = self::parseConciseLine($line);
            if ($cols !== null) {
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
            $rawState = strtolower(trim($cols[4]));
            $state = in_array($rawState, self::ALLOWED_STATES, true) ? $rawState : 'unknown';
            $duration = max(0, (int) $cols[11]);
            $unique = trim($cols[13]) !== '' ? trim($cols[13]) : $chanName;
            $peerChannel = findCallerChannelForAgent($ext, $lines, $chanName);
            [$peerType, $peer] = self::classifyPeer($peerChannel, $cols, $byChannel, $activeExtensions, $internalNumbers, $ext);

            $calls[] = [
                'call_id' => self::opaqueCallId($unique),
                'extension' => $ext,
                'device' => $kind,
                'state' => $state,
                'duration_seconds' => $duration,
                'peer_type' => $peerType,
                'peer' => $peer,
            ];
        }

        $truncated = count($calls) > self::ACTIVE_CALL_LIMIT;
        return [
            'calls' => array_slice($calls, 0, self::ACTIVE_CALL_LIMIT),
            // Avoid leaking PBX-wide parked calls when the caller scoped the query to one extension.
            'parked_calls' => $extFilter !== null ? [] : array_slice(self::listParkedCalls($internalNumbers), 0, self::ACTIVE_CALL_LIMIT),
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
        self::assertExtensionAllowed($extension, $grantedScopes);
        $actorUserId = $principal !== null ? (int) $principal['user_id'] : null;

        $callId = null;
        if (array_key_exists('call_id', $args)) {
            if (!is_string($args['call_id']) || !preg_match('/' . self::CALL_ID_PATTERN . '/D', $args['call_id'])) {
                throw new InvalidArgumentException('Invalid call_id');
            }
            $callId = $args['call_id'];
        }
        $clientRequestId = null;
        if (array_key_exists('client_request_id', $args)) {
            if (!is_string($args['client_request_id']) || !preg_match('/' . self::REQUEST_ID_PATTERN . '/D', $args['client_request_id'])) {
                throw new InvalidArgumentException('Invalid client_request_id');
            }
            $clientRequestId = $args['client_request_id'];
        }

        return match ($name) {
            'call_originate' => self::originate($extension, $extUser, $args['target'] ?? null, $actorUserId, $callerIdentity, $clientRequestId),
            'call_transfer' => self::transfer($extension, $extUser, $args['target'] ?? null, $actorUserId, $callerIdentity, $callId),
            'call_park' => self::park($extension, $actorUserId, $callerIdentity, $callId),
            'call_hangup' => self::hangup($extension, $actorUserId, $callerIdentity, $callId),
            default => throw new InvalidArgumentException('Unknown call-control tool'),
        };
    }

    /**
     * Enforce global `call_control_allowed_extensions` allowlist and optional per-key
     * `mcp-ext:<ext>` scope restrictions so MCP call control cannot target out-of-scope extensions.
     *
     * @param list<string> $grantedScopes
     */
    public static function assertExtensionAllowed(string $extension, array $grantedScopes, string $settingKey = 'call_control_allowed_extensions'): void
    {
        $keyExts = [];
        foreach ($grantedScopes as $sc) {
            if (str_starts_with($sc, 'mcp-ext:')) {
                $e = substr($sc, 8);
                if (preg_match('/' . self::EXTENSION_PATTERN . '/D', $e) === 1) {
                    $keyExts[$e] = true;
                }
            }
        }
        if ($keyExts !== [] && !isset($keyExts[$extension])) {
            throw new InvalidArgumentException('Extension is not within this key\'s allowed extensions');
        }
        $rawList = trim(PluginManager::getSetting(self::SLUG, $settingKey, ''));
        if ($rawList !== '') {
            $allowed = array_filter(
                array_map('trim', preg_split('/[\s,;]+/', $rawList) ?: []),
                static fn(string $v): bool => preg_match('/' . self::EXTENSION_PATTERN . '/D', $v) === 1
            );
            if ($allowed !== [] && !in_array($extension, $allowed, true)) {
                throw new InvalidArgumentException('Extension is not permitted by PBX MCP extension policy');
            }
        }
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
            "SELECT id, extension, outbound_group, permission_group_id, dnd_enabled, call_forward_number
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
        if (self::isForbiddenSystemCode($target)) {
            throw new InvalidArgumentException('Target destination is a reserved PBX code or parking slot');
        }
        [, $internalNumbers] = self::internalDirectory();
        $isInternal = preg_match('/' . self::EXTENSION_PATTERN . '/D', $target) === 1
            && isset($internalNumbers[$target]);
        if (!$isInternal && !self::allowExternal()) {
            throw new InvalidArgumentException('External destinations are disabled by PBX MCP call-control policy');
        }
        return [$target, $isInternal];
    }

    /** Reject parking slots, feature codes, time-condition overrides, and fax extensions. */
    private static function isForbiddenSystemCode(string $target): bool
    {
        try {
            $park = ParkingService::getConfig();
            $parkExt = trim((string) ($park['parkext'] ?? ''));
            if ($parkExt !== '' && $target === $parkExt) {
                return true;
            }
            $slotStart = (int) ($park['slot_start'] ?? 0);
            $slotEnd = (int) ($park['slot_end'] ?? 0);
            if ($slotStart > 0 && $slotEnd >= $slotStart && ctype_digit($target)) {
                $n = (int) $target;
                if ($n >= $slotStart && $n <= $slotEnd) {
                    return true;
                }
            }
        } catch (Throwable) {
        }
        try {
            if (DBHelper::fetchColumn('SELECT 1 FROM pbx_feature_codes WHERE code = ? LIMIT 1', [$target])) {
                return true;
            }
        } catch (Throwable) {
        }
        try {
            if (DBHelper::fetchColumn('SELECT 1 FROM pbx_time_conditions WHERE override_code = ? LIMIT 1', [$target])) {
                return true;
            }
        } catch (Throwable) {
        }
        try {
            if (DBHelper::fetchColumn("SELECT 1 FROM sys_users WHERE extension = ? AND extension_type = 'fax' LIMIT 1", [$target])) {
                return true;
            }
        } catch (Throwable) {
        }
        return false;
    }

    private static function isInternalChannel(string $channel): bool
    {
        return preg_match('#^(?:PJSIP/[0-9]{2,10}-(?:sip|webrtc|mob-webrtc)-|Local/[0-9]{2,10}@)#', $channel) === 1;
    }

    /**
     * @param array<string, mixed> $extUser
     * @return array<string, mixed>
     */
    private static function originate(string $extension, array $extUser, mixed $rawTarget, ?int $actorUserId, string $callerIdentity, ?string $clientRequestId = null): array
    {
        if (!empty($extUser['dnd_enabled'])) {
            throw new InvalidArgumentException('Cannot originate call on an extension with Do Not Disturb enabled');
        }
        $fwd = trim((string) ($extUser['call_forward_number'] ?? ''));
        if ($fwd !== '') {
            [, $internalNumbers] = self::internalDirectory();
            if (!isset($internalNumbers[$fwd])) {
                throw new InvalidArgumentException('Cannot originate call on an extension with external call forwarding active');
            }
        }
        [$target, $isInternal] = self::validateTarget($extension, $rawTarget);
        [$outboundContext, $permGroup] = agentDialScope($extUser, getDB());
        if (!$isInternal && !DialPermissionService::isDestinationAllowed($permGroup, $target)) {
            throw new InvalidArgumentException('Target destination is barred by the extension dial permission group');
        }

        if ($clientRequestId !== null) {
            $dedupKey = 'orig:' . hash('sha256', $callerIdentity . '|' . $extension . '|' . $clientRequestId);
            $prev = PluginManager::kvGet(self::SLUG, 'idempotency', $dedupKey);
            if ($prev !== null && is_array($prev['value'] ?? null) && ((int) ($prev['value']['expires'] ?? 0)) > time()) {
                return (array) $prev['value']['response'];
            }
        }

        $cmd = buildOriginateCommand($extension, $target, $outboundContext, $permGroup);
        $res = self::ami($cmd);
        if (!$res || !str_contains($res, 'Response: Success')) {
            throw new InvalidArgumentException('Failed to originate call for extension');
        }
        if (self::$channelLinesProvider === null) {
            CcAsteriskSnapshot::invalidate();
        }
        $displayTarget = $isInternal ? $target : self::maskExternalNumber($target);
        self::audit($extension, "MCP call_originate from {$extension} to {$displayTarget}", $actorUserId, $callerIdentity);
        $response = [
            'status' => 'originated',
            'extension' => $extension,
            'target' => $displayTarget,
            'target_type' => $isInternal ? 'internal' : 'external',
        ];
        if ($clientRequestId !== null) {
            $dedupKey = 'orig:' . hash('sha256', $callerIdentity . '|' . $extension . '|' . $clientRequestId);
            try {
                PluginManager::kvSet(self::SLUG, 'idempotency', $dedupKey, [
                    'expires' => time() + 300,
                    'response' => $response,
                ]);
            } catch (Throwable) {
            }
        }
        return $response;
    }

    /**
     * @param array<string, mixed> $extUser
     * @return array<string, mixed>
     */
    private static function transfer(string $extension, array $extUser, mixed $rawTarget, ?int $actorUserId, string $callerIdentity, ?string $callId = null): array
    {
        [$target, $isInternal] = self::validateTarget($extension, $rawTarget);
        [, $permGroup] = agentDialScope($extUser, getDB());
        if (!$isInternal && !DialPermissionService::isDestinationAllowed($permGroup, $target)) {
            throw new InvalidArgumentException('Target destination is barred by the extension dial permission group');
        }
        if (self::$channelLinesProvider === null) {
            CcAsteriskSnapshot::invalidate();
        }
        $lines = self::channelLines();
        [$device, $caller] = self::findTwoPartyBridge($extension, $lines, $callId);
        if ($device === null || $caller === null || !preg_match(self::SAFE_CHANNEL_REGEX, $caller)) {
            throw new InvalidArgumentException('No active two-party bridged call found for extension');
        }
        // Prevent external trunk-to-PSTN call-through toll fraud via blind transfer.
        if (!$isInternal && !self::isInternalChannel($caller)) {
            throw new InvalidArgumentException('Cannot transfer an external trunk caller to an external destination');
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
        if (self::$channelLinesProvider === null) {
            CcAsteriskSnapshot::invalidate();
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
    private static function park(string $extension, ?int $actorUserId, string $callerIdentity, ?string $callId = null): array
    {
        if (empty(ParkingService::getConfig()['is_active'])) {
            throw new InvalidArgumentException('Call parking is disabled on this PBX');
        }
        if (self::$channelLinesProvider === null) {
            CcAsteriskSnapshot::invalidate();
        }
        $lines = self::channelLines();
        [$device, $caller] = self::findTwoPartyBridge($extension, $lines, $callId);
        if ($device === null || $caller === null) {
            throw new InvalidArgumentException('No parkable two-party call found for extension');
        }
        $res = self::ami("Action: Park\r\nChannel: {$caller}\r\nAnnounceChannel: {$device}\r\nTimeoutChannel: {$device}\r\nParkinglot: default\r\n\r\n");
        if (!$res || !str_contains($res, 'Response: Success')) {
            throw new InvalidArgumentException('Failed to park active call');
        }
        if (self::$channelLinesProvider === null) {
            CcAsteriskSnapshot::invalidate();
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
    private static function hangup(string $extension, ?int $actorUserId, string $callerIdentity, ?string $callId = null): array
    {
        if (self::$channelLinesProvider === null) {
            CcAsteriskSnapshot::invalidate();
        }
        $lines = self::channelLines();
        $channels = array_values(array_filter(
            findAgentChannels($extension, $lines),
            static fn(string $ch): bool => preg_match(self::SAFE_CHANNEL_REGEX, $ch) === 1
        ));
        if ($callId !== null) {
            $byChannel = [];
            foreach ($lines as $line) {
                $cols = self::parseConciseLine($line);
                if ($cols !== null) {
                    $byChannel[$cols[0]] = $cols;
                }
            }
            $channels = array_values(array_filter($channels, static function (string $ch) use ($byChannel, $callId): bool {
                $cols = $byChannel[$ch] ?? null;
                $unique = ($cols !== null && trim($cols[13]) !== '') ? trim($cols[13]) : $ch;
                return hash_equals($callId, self::opaqueCallId($unique));
            }));
        }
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
        if (self::$channelLinesProvider === null) {
            CcAsteriskSnapshot::invalidate();
        }
        self::audit($extension, "MCP call_hangup on {$extension}", $actorUserId, $callerIdentity);
        return [
            'status' => 'hung_up',
            'extension' => $extension,
            'hung_up_channels' => $hungUp,
        ];
    }

    /**
     * Find a strict two-party bridged `(deviceChannel, callerChannel)` pair for `$extension`.
     * Enforces `$agentChannel !== null` in `findCallerChannelForAgent` so multi-party / conference
     * bridges are rejected cleanly, and optionally narrows to a specific `call_id`.
     *
     * @param list<string> $lines
     * @return array{0: ?string, 1: ?string}
     */
    private static function findTwoPartyBridge(string $extension, array $lines, ?string $callId): array
    {
        $byChannel = [];
        foreach ($lines as $line) {
            $cols = self::parseConciseLine($line);
            if ($cols !== null) {
                $byChannel[$cols[0]] = $cols;
            }
        }
        $devicePattern = '#^PJSIP/' . preg_quote($extension, '#') . '-(sip|webrtc|mob-webrtc)-#';
        foreach (findAgentChannels($extension, $lines) as $candidate) {
            if (!preg_match($devicePattern, $candidate) || !preg_match(self::SAFE_CHANNEL_REGEX, $candidate)) {
                continue;
            }
            if ($callId !== null) {
                $cols = $byChannel[$candidate] ?? null;
                $unique = ($cols !== null && trim($cols[13]) !== '') ? trim($cols[13]) : $candidate;
                if (!hash_equals($callId, self::opaqueCallId($unique))) {
                    continue;
                }
            }
            $bridged = findCallerChannelForAgent($extension, $lines, $candidate);
            if ($bridged !== null && preg_match(self::SAFE_CHANNEL_REGEX, $bridged)) {
                return [$candidate, $bridged];
            }
        }
        return [null, null];
    }

    /**
     * Parse an Asterisk `core show channels concise` `!`-delimited line safely even if
     * an attacker puts `!` inside SIP CallerID (col 7), by anchoring the trailing 3 fixed
     * fields (duration, bridge_id, uniqueid) from the right.
     *
     * @return list<string>|null
     */
    private static function parseConciseLine(string $line): ?array
    {
        $cols = explode('!', $line);
        $n = count($cols);
        if ($n < 14 || $cols[0] === '') {
            return null;
        }
        if ($n === 14) {
            return $cols;
        }
        // Reassemble overflow inside CallerID/account fields while preserving fixed indices 0..6 and 11..13.
        $head = array_slice($cols, 0, 7);
        $tail = array_slice($cols, $n - 6); // cols 8..13
        $cid = implode('!', array_slice($cols, 7, $n - 13));
        return array_merge($head, [$cid], $tail);
    }

    private static function opaqueCallId(string $unique): string
    {
        $secret = '';
        if (function_exists('portalEnv')) {
            $secret = (string) (portalEnv('APP_KEY', '') ?: portalEnv('JWT_SECRET', '') ?: portalEnv('CHAT_JWT_SECRET', ''));
        }
        if ($secret === '' && defined('DB_PASS')) {
            $secret = (string) constant('DB_PASS');
        }
        return substr(hash_hmac('sha256', 'mcp-call:' . $unique, $secret !== '' ? $secret : __FILE__), 0, 12);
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
            $isTrunkChannel = str_starts_with($peerChannel, 'PJSIP/') && !self::isInternalChannel($peerChannel);
            $peerCols = $byChannel[$peerChannel] ?? [];
            $cid = trim((string) ($peerCols[7] ?? ''));
            $digits = preg_replace('/[^0-9]/', '', $cid) ?? '';
            if ($digits !== '') {
                // Never trust spoofable CallerID digits on an external SIP trunk channel as "internal".
                if (!$isTrunkChannel && preg_match('/' . self::EXTENSION_PATTERN . '/D', $digits) === 1 && isset($internalNumbers[$digits])) {
                    return ['internal', $digits];
                }
                return ['external', self::maskExternalNumber($digits)];
            }
            $peerExten = preg_replace('/[^0-9]/', '', trim((string) ($peerCols[2] ?? ''))) ?? '';
            if ($peerExten !== '' && $peerExten !== $ownExt) {
                if (!$isTrunkChannel && isset($internalNumbers[$peerExten])) {
                    return ['internal', $peerExten];
                }
                return ['external', self::maskExternalNumber($peerExten)];
            }
            return $isTrunkChannel ? ['external', '***'] : ['unknown', null];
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
