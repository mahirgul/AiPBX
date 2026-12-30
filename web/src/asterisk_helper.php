<?php
/**
 * Asterisk CLI & Reload Execution Helper
 */

class AsteriskHelper {
    /**
     * Safely execute an Asterisk CLI command via asterisk -rx.
     *
     * IMPORTANT (found in the 2026-08-24 review, verified live):
     * `asterisk -rx` ALWAYS exits with code 0 EVEN WHEN THE COMMAND ITSELF
     * FAILS — even `asterisk -rx "a command that does not exist"` exits 0. So
     * $ret was never a real success/failure indicator (the old code wrote
     * `'success' => ($ret === 0)`, which was the same as saying "always true";
     * the syncXxx() functions never knew whether the reload REALLY worked).
     * $ret is no longer checked — a HEURISTIC looks for known error patterns
     * in the output text. It is not EXACT (the Asterisk CLI output format is
     * not an official/stable API) but definitely better than assuming "always
     * success" — and the FULL output is returned to the caller in every case,
     * so the admin can see the raw text if needed.
     */
    /**
     * Libraries a system update replaced while Asterisk kept the old ones
     * mapped (it needs a restart to use the new ones). Root only: it reads
     * /proc/<pid>/maps of the asterisk process.
     *
     * @return list<string> file names, empty when none (or unknown)
     */
    public static function replacedLibraries(): array
    {
        $pid = (int) trim((string) @shell_exec('pidof -s asterisk 2>/dev/null'));
        $maps = $pid > 0 ? (string) @file_get_contents("/proc/{$pid}/maps") : '';
        if (!preg_match_all('#\s(/\S+\.so[.\d]*) \(deleted\)$#m', $maps, $d)) {
            return [];
        }
        return array_values(array_unique(array_map('basename', $d[1])));
    }

    /**
     * The replaced libraries that matter: crypto/TLS, the C library, SRTP and
     * the HTTP/XML parsers Asterisk uses for network input. Updates of
     * everything else (libsystemd, libudev …) change nothing for calls, so
     * they are no reason to restart a running PBX.
     *
     * @param list<string>|null $libs replacedLibraries(), for tests
     * @return list<string>
     */
    public static function replacedSecurityLibraries(?array $libs = null): array
    {
        $libs ??= self::replacedLibraries();
        return array_values(array_filter($libs, fn(string $l): bool =>
            (bool) preg_match('/^lib(ssl|crypto|gnutls|nettle|hogweed|srtp2?|c|curl|xml2|nghttp2|ssh|jansson|pcre2?-[0-9a-z]+|sqlite3|z)\.so/', $l)));
    }

    /** Calls in progress, or null when Asterisk did not answer clearly. */
    public static function activeCallCount(): ?int
    {
        $res = self::execCLI('core show channels count');
        return preg_match('/^(\d+) active calls?$/m', (string) ($res['output'] ?? ''), $m) ? (int) $m[1] : null;
    }

    public static function execCLI($command, bool $tableOutput = false) {
        $command = (string) $command;
        if ($command === '' || preg_match('/[\x00-\x1F\x7F]/', $command)) {
            return ['success' => false, 'output' => 'Invalid Asterisk CLI command'];
        }

        // TEST LOCK: automated tests must NEVER send commands to the live
        // Asterisk. Generators such as syncAllTrunks() trigger reloads from
        // inside writeConfWithRollback(); without this lock the unit tests
        // would reload the production Asterisk. tests/bootstrap.php sets this
        // variable; it is never defined in production, so the normal flow
        // does not change at all.
        if (getenv('AIPBX_NO_ASTERISK') === '1') {
            return ['success' => true, 'output' => '[test-modu] atlandi: ' . $command];
        }

        $cmd = 'timeout -k 2 15 asterisk -rx ' . escapeshellarg($command);
        exec($cmd . ' 2>&1', $out, $ret);
        $output = implode("\n", $out);
        return [
            'success' => $ret === 0 && !self::looksLikeCliFailure($output, $tableOutput),
            'output' => $output
        ];
    }

    /**
     * Shared heuristic that looks for known error patterns in `asterisk -rx`
     * output — split into its own method so the other places that process
     * `asterisk -rx` output share the same check as execCLI().
     */
    public static function looksLikeCliFailure($output, bool $tableOutput = false) {
        // Read-only tables can contain words such as "failed" in trunk names
        // and SIP User-Agent values. Match CLI diagnostics there, not fields.
        if ($tableOutput) {
            return (bool) preg_match("/^\s*(?:No such command|Usage:|Unable to|Error:|Failed to (?:connect|execute)|Invalid command|You don't have permissions to run)/im", (string) $output);
        }
        return (bool) preg_match("/no such command|not found|not a known channel|unable to|error|failed|invalid|usage:|don't have permissions to run/i", (string) $output);
    }

    /**
     * Checks one or more execCLI() results (arrays with $success/$output) and
     * throws an Exception joining ALL error outputs if any of them failed.
     * The syncXxx() functions use it after every reload call — the existing
     * try/catch in applyPendingSync() catches this Exception and marks that
     * domain "failed" (the row stays in the pending list and the admin sees
     * the raw Asterisk output on the /pending-sync page).
     */
    public static function assertReloadsOk(array $results, $context) {
        $failures = [];
        foreach ($results as $r) {
            if (empty($r['success'])) {
                $failures[] = trim($r['output'] ?? '') ?: t('sync.err_empty_reply');
            }
        }
        if (!empty($failures)) {
            throw new \Exception(sprintf(t('sync.err_asterisk'), $context, implode(' | ', $failures)));
        }
    }

    /**
     * Reload PJSIP module
     */
    public static function reloadPJSIP() {
        if (class_exists('PortalHooks')) {
            PortalHooks::emit('asterisk.pjsip_pre_reload');
        }
        return self::execCLI('pjsip reload');
    }

    /**
     * Reload Dialplan
     */
    public static function reloadDialplan() {
        return self::execCLI('dialplan reload');
    }

    /**
     * Reload Queues
     */
    public static function reloadQueue($queue = 'all') {
        if ($queue === 'all') {
            return self::execCLI('queue reload all');
        }
        $cleanQueue = (string) preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $queue);
        if ($cleanQueue === '') {
            return ['success' => false, 'output' => 'Invalid queue name'];
        }
        return self::execCLI("queue reload {$cleanQueue}");
    }

    /**
     * Reload Music on Hold
     */
    public static function reloadMOH() {
        return self::execCLI('moh reload');
    }

    /**
     * Reload RTP configuration (/etc/asterisk/rtp.conf)
     *
     * CAUTION — scope limit: this reload activates behaviour settings such as
     * `strictrtp`, but changing the `rtpstart`/`rtpend` port RANGE needs a
     * FULL Asterisk RESTART (the port pool is allocated once when the module
     * loads). The interface tells the user about this separately.
     */
    public static function reloadRTP() {
        return self::execCLI('module reload res_rtp_asterisk.so');
    }

    /**
     * Reload UDPTL configuration (/etc/asterisk/udptl.conf)
     */
    public static function reloadUDPTL() {
        return self::execCLI('module reload udptl');
    }

    /**
     * Reload Voicemail configuration (/etc/asterisk/voicemail.conf)
     */
    public static function reloadVoicemail() {
        return self::execCLI('voicemail reload');
    }

    /**
     * Reload Call Parking configuration (/etc/asterisk/res_parking.conf)
     */
    public static function reloadParking() {
        // An install from before parking still has "noload = res_parking.so" until its next
        // update (and restart), and "module reload" of a module that is not loaded "succeeds".
        $loaded = self::execCLI('module show like res_parking.so', true);
        if (!preg_match('/^res_parking\.so\b.*\s\d+\s+Running\b/m', (string) ($loaded['output'] ?? ''))) {
            return self::execCLI('module load res_parking.so');
        }
        return self::execCLI('module reload res_parking.so');
    }

    /**
     * Resolve the trunk to dial through when a specific outbound route isn't in play
     * (fax sending, the outbound dialplan's zero-routes-configured bootstrap fallback).
     * Reads the first active row from `pbx_trunks`. Returns null if no trunk is configured
     * at all — callers must handle that case explicitly (no trunk means no trunk; never
     * invent a name that doesn't exist in this installation).
     */
    public static function getPrimaryTrunkName() {
        try {
            $db = getDB();
            $row = $db->query("SELECT trunk_name FROM pbx_trunks WHERE is_active = 1 ORDER BY sort_order ASC, id ASC LIMIT 1")->fetch();
            return !empty($row['trunk_name']) ? $row['trunk_name'] : null;
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Get live PJSIP endpoint statuses (e.g. 3001-sip => Not in use, main_trunk => Not in use).
     * 2026-08-19 fix: `pjsip show endpoints` prints every line as `<name>/<CID>`
     * (e.g. `3001-sip/3001`) and the status can be SEVERAL words such as "Not in
     * use". The old regex caught only the first word ("Not") and included the
     * `/<CID>` suffix in the key — so bare-number lookups like
     * `$statuses["3001"]` NEVER matched (with dual endpoints the real keys are
     * `3001-sip`/`3001-webrtc`). The regex below drops the `/<CID>` suffix and
     * captures the full status text ("Not in use").
     */
    public static function getPJSIPStatuses() {
        $res = self::execCLI("pjsip show endpoints");
        $output = $res['output'] ?? '';
        $statuses = [];

        $lines = explode("\n", $output);
        foreach ($lines as $line) {
            if (preg_match('/^\s*Endpoint:\s+([^\s\/]+)(?:\/\S+)?\s+(.+?)\s+\d+\s+of\s+\S+\s*$/i', $line, $matches)) {
                $ep = trim($matches[1]);
                $st = trim($matches[2]);
                $statuses[$ep] = $st;
            }
        }
        return $statuses;
    }

    /**
     * Classifies a raw getPJSIPStatuses() value into one of: 'busy' (in use), 'idle' (not in
     * use / registered), 'down' (unavailable/unreachable), 'unknown' (endpoint exists but state
     * unrecognized), or null (no status at all — endpoint not found/never registered).
     */
    public static function classifyStatus($raw) {
        if (empty($raw)) return null;
        $r = strtolower($raw);
        if (strpos($r, 'not in use') !== false) return 'idle';
        if (strpos($r, 'in use') !== false || in_array($r, ['ring+inuse', 'on hold', 'busy'], true)) return 'busy';
        if (strpos($r, 'unavailable') !== false || strpos($r, 'unreachable') !== false) return 'down';
        return 'unknown';
    }

    /**
     * One user's SIP / WebRTC / mobile endpoint statuses from a
     * getPJSIPStatuses() snapshot.
     *
     * The endpoint-key convention ("3001-sip", "3001-webrtc",
     * "3001-mob-webrtc") lives here, not in each caller: My Phone, the browser
     * phone and the mobile directory used to build the same keys by hand.
     * Labels and priority stay in the callers — the browser phone shows DND
     * before busy, the mobile directory also counts chat presence, My Phone
     * only shows the idle pill.
     *
     * @param array<string, string> $statuses result of getPJSIPStatuses()
     * @return array{sip: ?string, webrtc: ?string, mobile: ?string, available: bool}
     */
    public static function endpointStatuses(array $statuses, string $ext): array
    {
        $ext = trim($ext);
        $at = static fn(string $suffix): ?string => $ext !== '' ? ($statuses[$ext . $suffix] ?? null) : null;
        return [
            'sip' => $at('-sip'),
            'webrtc' => $at('-webrtc'),
            'mobile' => $at('-mob-webrtc'),
            // getPJSIPStatuses() returns [] both when Asterisk has no endpoints and
            // when the CLI call failed; callers show "unknown" for that case.
            'available' => $statuses !== [],
        ];
    }

    /**
     * The state My Phone shows as "online": the endpoint is registered but idle
     * ("Not in use"). "In use" is online for the directory and browser phone,
     * but My Phone deliberately shows only the idle state in that pill.
     */
    public static function isEndpointIdle(?string $raw): bool
    {
        return $raw !== null && stripos($raw, 'not in use') !== false;
    }

    /**
     * Resolve a user's unified presence state across their SIP, WebRTC, and mobile endpoints.
     *
     * @param array<string, string> $statuses result of getPJSIPStatuses()
     * @param bool $pushReachable true when the extension has an active push-enabled mobile app
     * @return 'dnd'|'busy'|'ringing'|'available'|'standby'|'unknown'|'offline'
     */
    public static function resolveUserPresence(array $statuses, string $ext, bool $dndEnabled, bool $pushReachable = false): string
    {
        $own = self::endpointStatuses($statuses, $ext);
        $raw = [$own['sip'] ?? '', $own['webrtc'] ?? '', $own['mobile'] ?? ''];
        $classified = array_map([self::class, 'classifyStatus'], $raw);
        return match (true) {
            $dndEnabled => 'dnd',
            in_array('busy', $classified, true), in_array('Busy', $raw, true) => 'busy',
            in_array('Ringing', $raw, true) => 'ringing',
            in_array('idle', $classified, true) => 'available',
            !$own['available'] => 'unknown',
            $pushReachable => 'standby',
            default => 'offline',
        };
    }
}

/**
 * Global Alias Function for Backwards Compatibility
 */
if (!function_exists('getAsteriskPJSIPStatuses')) {
    function getAsteriskPJSIPStatuses() {
        return AsteriskHelper::getPJSIPStatuses();
    }
}
