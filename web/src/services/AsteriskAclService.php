<?php
/**
 * Asterisk Failed-Registration Threshold & Manual IP ACL Service (sys_asterisk_acl_blocks).
 *
 * Parses Asterisk security.log failure events, computes automatic safelists
 * (loopback, PJSIP local_net, active trunk IPs, Fail2ban ignoreip), and manages
 * active IP/CIDR blocks persisted in sys_asterisk_acl_blocks.
 *
 * Portal operations mark 'pjsip_acl' for Apply Changes and NEVER call syncPjsipAcl() directly.
 */

require_once dirname(__DIR__) . '/helpers.php';
require_once dirname(__DIR__) . '/pending_sync.php';

class AsteriskAclService
{
    public const SECURITY_LOG_PATH = '/var/log/asterisk/security.log';
    private const MAX_LOG_TAIL_BYTES = 4194304; // 4 MiB tail window

    /**
     * Pure parser extracting failed-registration event counts keyed by source IP
     * for log lines matching InvalidAccountID|ChallengeResponseFailed|InvalidPassword|FailedACL
     * at or after $cutoffEpoch. Optional per-IP minimum cutoff overrides let
     * enforcement ignore stale events predating a manual unblock.
     *
     * @param array<string, int> $perIpMinEpoch
     * @return array<string, int> ip => failure count (sorted descending by count)
     */
    public static function parseFailedRegistrationsByIp(string $logContent, int $cutoffEpoch, array $perIpMinEpoch = []): array
    {
        if (trim($logContent) === '') {
            return [];
        }

        $counts = [];
        $lines = preg_split('/\r?\n/', $logContent) ?: [];
        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }
            if (!preg_match('/SecurityEvent="(InvalidAccountID|ChallengeResponseFailed|InvalidPassword|FailedACL)"/', $line)) {
                continue;
            }
            if (!preg_match('/EventTV="([^"]+)"/', $line, $tvMatch)) {
                continue;
            }
            $ts = strtotime($tvMatch[1]);
            if ($ts === false || $ts < $cutoffEpoch) {
                continue;
            }
            if (!preg_match('/RemoteAddress="IPV[46]\/(?:UDP|TCP|TLS|WS|WSS)\/([^\/"]+)\/[0-9]+"/', $line, $ipMatch)) {
                continue;
            }
            $ip = self::normalizeMappedIpv4(trim($ipMatch[1], " \t[]"));
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            if (isset($perIpMinEpoch[$ip]) && $ts <= $perIpMinEpoch[$ip]) {
                continue;
            }
            $counts[$ip] = ($counts[$ip] ?? 0) + 1;
        }

        arsort($counts, SORT_NUMERIC);
        return $counts;
    }

    /** Normalizes IPv4-mapped IPv6 addresses (::ffff:a.b.c.d) to canonical IPv4. */
    private static function normalizeMappedIpv4(string $addr): string
    {
        $bin = @inet_pton($addr);
        if ($bin === false || strlen($bin) !== 16) {
            return $addr;
        }
        if (substr($bin, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
            $v4 = @inet_ntop(substr($bin, 12, 4));
            if (is_string($v4)) {
                return $v4;
            }
        }
        return $addr;
    }

    /**
     * Validates and normalizes a block IP or CIDR for manual or automatic ACL entries.
     * Rejects invalid syntax, wildcards (0.0.0.0/0, ::/0, ::ffff:0:0/96), and overly broad prefixes (<8 IPv4, <32 IPv6).
     */
    public static function validateBlockIpOrCidr(string $raw): string
    {
        $val = trim($raw);
        if ($val === '') {
            throw new \Exception(t('srv_acl.err_ip_invalid'));
        }

        $parts = explode('/', $val, 2);
        $rawAddr = trim($parts[0], " \t[]");
        $wasMappedV4 = false;
        $rawBin = @inet_pton($rawAddr);
        if ($rawBin !== false && strlen($rawBin) === 16 && substr($rawBin, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
            $wasMappedV4 = true;
        }
        $addr = self::normalizeMappedIpv4($rawAddr);
        $isV6 = str_contains($addr, ':');
        $flag = $isV6 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4;

        if (filter_var($addr, FILTER_VALIDATE_IP, $flag) === false) {
            throw new \Exception(t('srv_acl.err_ip_invalid'));
        }

        if (!isset($parts[1])) {
            return $addr;
        }

        $maskRaw = trim($parts[1]);
        if (!preg_match('/^\d{1,3}$/', $maskRaw)) {
            throw new \Exception(t('srv_acl.err_cidr_invalid'));
        }
        $prefix = (int) $maskRaw;
        if ($wasMappedV4) {
            // Convert ::ffff:a.b.c.d/96..128 to equivalent IPv4 prefix 0..32 (rejecting /96 -> /0 wildcard)
            $prefix -= 96;
            if ($prefix < 8 || $prefix > 32) {
                throw new \Exception(sprintf(t('srv_acl.err_cidr_range'), 8, 32));
            }
            return "{$addr}/{$prefix}";
        }
        $max = $isV6 ? 128 : 32;
        $min = $isV6 ? 32 : 8;
        if ($prefix < $min || $prefix > $max) {
            throw new \Exception(sprintf(t('srv_acl.err_cidr_range'), $min, $max));
        }

        return "{$addr}/{$prefix}";
    }

    /**
     * Returns true when $ip (or CIDR base IP) matches $cidr (single IP, /prefix CIDR, or dotted IPv4 mask).
     */
    public static function ipMatchesCidr(string $ip, string $cidr): bool
    {
        $ipAddr = self::normalizeMappedIpv4(trim(explode('/', trim($ip), 2)[0], " \t[]"));
        $ipBin = @inet_pton($ipAddr);
        if ($ipBin === false) {
            return false;
        }

        $cidr = trim($cidr);
        if ($cidr === '') {
            return false;
        }

        $parts = explode('/', $cidr, 2);
        $rawNet = trim($parts[0], " \t[]");
        $rawNetBin = @inet_pton($rawNet);
        $netWasMappedV4 = $rawNetBin !== false && strlen($rawNetBin) === 16
            && substr($rawNetBin, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff";
        $netAddr = self::normalizeMappedIpv4($rawNet);
        $netBin = @inet_pton($netAddr);
        if ($netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }

        $totalBits = strlen($netBin) * 8;
        $prefix = $totalBits;

        if (isset($parts[1])) {
            $maskStr = trim($parts[1]);
            if (preg_match('/^\d{1,3}$/', $maskStr)) {
                $prefix = (int) $maskStr - ($netWasMappedV4 ? 96 : 0);
            } elseif (strlen($netBin) === 4 && filter_var($maskStr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $prefix = self::dottedNetmaskToPrefix($maskStr);
                if ($prefix === null) {
                    return false;
                }
            } else {
                return false;
            }
        }

        if ($prefix < 0 || $prefix > $totalBits) {
            return false;
        }

        $fullBytes = intdiv($prefix, 8);
        $remBits = $prefix % 8;

        for ($i = 0; $i < $fullBytes; $i++) {
            if ($ipBin[$i] !== $netBin[$i]) {
                return false;
            }
        }
        if ($remBits > 0 && $fullBytes < strlen($ipBin)) {
            $maskByte = (0xFF << (8 - $remBits)) & 0xFF;
            if ((ord($ipBin[$fullBytes]) & $maskByte) !== (ord($netBin[$fullBytes]) & $maskByte)) {
                return false;
            }
        }
        return true;
    }

    private static function dottedNetmaskToPrefix(string $mask): ?int
    {
        $long = ip2long($mask);
        if ($long === false) {
            return null;
        }
        $bin = str_pad(decbin($long & 0xFFFFFFFF), 32, '0', STR_PAD_LEFT);
        if (!preg_match('/^1*0*$/', $bin)) {
            return null;
        }
        return substr_count($bin, '1');
    }

    /**
     * Collects protected safelist entries that must NEVER be blocked:
     * loopback ranges, PJSIP local_net definitions, active trunk IPs, and Fail2ban ignoreip.
     *
     * @return list<string>
     */
    public static function safelistEntries(?PDO $db = null): array
    {
        $entries = ['127.0.0.0/8', '::1/128'];

        try {
            $conn = $db ?? getDB();

            // 1. PJSIP local_net entries from pjsipsettings (localnet_N/netmask_N, including non-contiguous indices)
            $pjsip = $conn->query("SELECT keyword, data FROM pjsipsettings")->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
            foreach ($pjsip as $kw => $val) {
                if (!preg_match('/^localnet_(\d+)$/', (string) $kw, $m)) {
                    continue;
                }
                $net = trim((string) $val);
                if ($net === '' || filter_var($net, FILTER_VALIDATE_IP) === false) {
                    continue;
                }
                $mask = trim((string) ($pjsip["netmask_{$m[1]}"] ?? ''));
                $entries[] = $mask !== '' ? "{$net}/{$mask}" : $net;
            }
            if (!empty($pjsip['local_net'])) {
                foreach (preg_split('/[\s,]+/', (string) $pjsip['local_net']) ?: [] as $ln) {
                    $ln = trim($ln);
                    if ($ln !== '') {
                        $entries[] = $ln;
                    }
                }
            }

            // 2. Active SIP trunk endpoints (both primary ip_address and match_hosts IPs/CIDRs)
            $trunkRows = $conn->query(
                "SELECT ip_address, match_hosts FROM pbx_trunks WHERE is_active = 1"
            )->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($trunkRows as $tr) {
                $primary = trim((string) ($tr['ip_address'] ?? ''));
                if ($primary !== '' && filter_var($primary, FILTER_VALIDATE_IP) !== false) {
                    $entries[] = $primary;
                }
                foreach (preg_split('/[\s,;]+/', (string) ($tr['match_hosts'] ?? '')) ?: [] as $mh) {
                    $mh = trim($mh);
                    $mhAddr = trim(explode('/', $mh, 2)[0], " \t[]");
                    if ($mh !== '' && filter_var($mhAddr, FILTER_VALIDATE_IP) !== false) {
                        $entries[] = $mh;
                    }
                }
            }
        } catch (\Throwable $e) {
            // Keep baseline loopback safelist if DB schema is unavailable
        }

        // 3. Connected local NIC networks when available
        try {
            $networkSvc = __DIR__ . '/NetworkSettingsService.php';
            if (is_file($networkSvc)) {
                require_once $networkSvc;
                if (class_exists('NetworkSettingsService')) {
                    foreach (NetworkSettingsService::addressList() as $nic) {
                        $ip = trim($nic['ip']);
                        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                            $entries[] = $ip;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            // Best-effort local interface inspection
        }

        // 4. Fail2ban ignoreip entries from portal override / jail files (read-only, supports multi-line continuations)
        foreach (['/etc/fail2ban/jail.d/zz-ai-pbx.local', '/etc/fail2ban/jail.local'] as $f2bFile) {
            if (!is_readable($f2bFile)) {
                continue;
            }
            $raw = @file_get_contents($f2bFile);
            if (is_string($raw) && preg_match_all('/^\s*ignoreip\s*=\s*(.+(?:\r?\n[ \t]+\S.*)*)/m', $raw, $matches)) {
                foreach ($matches[1] as $val) {
                    foreach (preg_split('/[\s,]+/', trim($val)) ?: [] as $tok) {
                        $tok = trim($tok);
                        $addr = trim(explode('/', $tok, 2)[0], " \t[]");
                        if ($tok !== '' && filter_var($addr, FILTER_VALIDATE_IP) !== false) {
                            $entries[] = $tok;
                        }
                    }
                }
            }
        }

        return array_values(array_unique($entries));
    }

    /**
     * Returns true if $ipOrCidr matches any entry in $safelist (or contains a loopback IP).
     *
     * @param list<string>|null $safelist
     */
    public static function isSafelisted(string $ipOrCidr, ?array $safelist = null): bool
    {
        $safelist ??= self::safelistEntries();
        $candidate = trim($ipOrCidr);
        if ($candidate === '') {
            return false;
        }

        foreach ($safelist as $safeEntry) {
            if (self::ipMatchesCidr($candidate, $safeEntry)) {
                return true;
            }
            if (str_contains($candidate, '/') && self::ipMatchesCidr($safeEntry, $candidate)) {
                return true;
            }
        }
        return false;
    }

    /** Expires active blocks whose expires_at timestamp is in the past; returns updated row count. */
    public static function expireElapsedBlocks(): int
    {
        $st = getDB()->prepare(
            "UPDATE sys_asterisk_acl_blocks
             SET is_active = 0
             WHERE is_active = 1 AND expires_at IS NOT NULL AND expires_at <= NOW()"
        );
        $st->execute();
        return $st->rowCount();
    }

    /** Returns stored ACL block entries ordered with active entries first. */
    public static function listBlocks(bool $includeInactive = true): array
    {
        self::expireElapsedBlocks();
        $sql = $includeInactive
            ? "SELECT * FROM sys_asterisk_acl_blocks ORDER BY is_active DESC, updated_at DESC, id DESC LIMIT 200"
            : "SELECT * FROM sys_asterisk_acl_blocks WHERE is_active = 1 ORDER BY updated_at DESC, id DESC LIMIT 200";
        return getDB()->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Adds or reactivates a manual IP/CIDR block in sys_asterisk_acl_blocks and marks 'pjsip_acl' pending sync.
     */
    public static function addManualBlock(
        string $ipCidr,
        string $reason = '',
        ?int $durationMin = null,
        ?int $actorId = null
    ): array {
        $normalized = self::validateBlockIpOrCidr($ipCidr);
        if (self::isSafelisted($normalized)) {
            throw new \Exception(sprintf(t('srv_acl.err_safelisted'), $normalized));
        }

        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            $cleanReason = t('srv_acl.default_manual_reason');
        }
        $cleanReason = mb_substr($cleanReason, 0, 120);

        $durationClamped = ($durationMin !== null && $durationMin > 0) ? min(43200, $durationMin) : null;

        $db = getDB();
        if ($durationClamped !== null) {
            $stmt = $db->prepare(
                "INSERT INTO sys_asterisk_acl_blocks (ip_cidr, reason, source, failed_count, is_active, expires_at, created_by)
                 VALUES (?, ?, 'manual', 0, 1, DATE_ADD(NOW(), INTERVAL ? MINUTE), ?)
                 ON DUPLICATE KEY UPDATE
                    reason = VALUES(reason),
                    source = 'manual',
                    is_active = 1,
                    expires_at = VALUES(expires_at),
                    created_by = VALUES(created_by)"
            );
            $stmt->execute([$normalized, $cleanReason, $durationClamped, $actorId]);
        } else {
            $stmt = $db->prepare(
                "INSERT INTO sys_asterisk_acl_blocks (ip_cidr, reason, source, failed_count, is_active, expires_at, created_by)
                 VALUES (?, ?, 'manual', 0, 1, NULL, ?)
                 ON DUPLICATE KEY UPDATE
                    reason = VALUES(reason),
                    source = 'manual',
                    is_active = 1,
                    expires_at = NULL,
                    created_by = VALUES(created_by)"
            );
            $stmt->execute([$normalized, $cleanReason, $actorId]);
        }

        $rowStmt = $db->prepare('SELECT id, expires_at FROM sys_asterisk_acl_blocks WHERE ip_cidr = ?');
        $rowStmt->execute([$normalized]);
        $savedRow = $rowStmt->fetch(PDO::FETCH_ASSOC);
        $id = (int) ($savedRow['id'] ?? ($db->lastInsertId() ?: 0));
        $expiresAt = $savedRow['expires_at'] ?? null;

        markPendingSync('pjsip_acl', 'asterisk_acl', (string) $normalized, "ACL block: {$normalized}", 'create', $actorId);

        return [
            'success' => true,
            'id' => $id,
            'ip_cidr' => $normalized,
            'expires_at' => $expiresAt,
            'message' => sprintf(t('srv_acl.blocked'), $normalized),
        ];
    }

    /** Web UI CSRF wrapper around addManualBlock(). */
    public static function addManualBlockAction(array $post): array
    {
        return PBXHelper::handleAction($post['csrf_token'] ?? '', function () use ($post) {
            $durRaw = trim((string) ($post['duration_min'] ?? ''));
            $duration = $durRaw !== '' ? (int) $durRaw : null;
            $res = self::addManualBlock(
                (string) ($post['ip_cidr'] ?? ''),
                (string) ($post['reason'] ?? ''),
                $duration,
                $_SESSION['user_id'] ?? null
            );
            return (string) ($res['message'] ?? t('common.done'));
        });
    }

    /** Deactivates a block entry by ID and marks 'pjsip_acl' pending sync. */
    public static function unblock(int $id, ?int $actorId = null): array
    {
        if ($id <= 0) {
            throw new \Exception(t('common.not_found'));
        }
        $db = getDB();
        $st = $db->prepare("SELECT id, ip_cidr, is_active FROM sys_asterisk_acl_blocks WHERE id = ?");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new \Exception(t('common.not_found'));
        }

        $upd = $db->prepare("UPDATE sys_asterisk_acl_blocks SET is_active = 0 WHERE id = ?");
        $upd->execute([$id]);

        markPendingSync('pjsip_acl', 'asterisk_acl', (string) $row['ip_cidr'], "ACL unblock: {$row['ip_cidr']}", 'delete', $actorId);

        return [
            'success' => true,
            'id' => $id,
            'ip_cidr' => (string) $row['ip_cidr'],
            'message' => sprintf(t('srv_acl.unblocked'), (string) $row['ip_cidr']),
        ];
    }

    /** Web UI CSRF wrapper around unblock(). */
    public static function unblockAction(int $id, string $csrf_token = ''): array
    {
        return PBXHelper::handleAction($csrf_token, function () use ($id) {
            $res = self::unblock($id, $_SESSION['user_id'] ?? null);
            return (string) ($res['message'] ?? t('common.done'));
        });
    }

    /** Toggles an ACL block entry's active state, re-validating safelist on re-enable, and marks 'pjsip_acl' pending sync. */
    public static function toggleBlock(int $id, ?int $actorId = null): array
    {
        if ($id <= 0) {
            throw new \Exception(t('common.not_found'));
        }
        $db = getDB();
        $st = $db->prepare(
            "SELECT id, ip_cidr, is_active, expires_at,
                    (expires_at IS NOT NULL AND expires_at <= NOW()) AS is_expired
             FROM sys_asterisk_acl_blocks WHERE id = ?"
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new \Exception(t('common.not_found'));
        }

        $ipCidr = (string) $row['ip_cidr'];
        $nextActive = ((int) $row['is_active']) === 1 ? 0 : 1;
        $nextExpiresAt = $row['expires_at'];

        if ($nextActive === 1) {
            $normalized = self::validateBlockIpOrCidr($ipCidr);
            if (self::isSafelisted($normalized)) {
                throw new \Exception(sprintf(t('srv_acl.err_safelisted'), $normalized));
            }
            if ((int) ($row['is_expired'] ?? 0) === 1) {
                $nextExpiresAt = null;
            }
        }

        $upd = $db->prepare("UPDATE sys_asterisk_acl_blocks SET is_active = ?, expires_at = ? WHERE id = ?");
        $upd->execute([$nextActive, $nextExpiresAt, $id]);

        markPendingSync(
            'pjsip_acl',
            'asterisk_acl',
            $ipCidr,
            $nextActive === 1 ? "ACL block: {$ipCidr}" : "ACL unblock: {$ipCidr}",
            $nextActive === 1 ? 'update' : 'delete',
            $actorId
        );

        return [
            'success' => true,
            'id' => $id,
            'ip_cidr' => $ipCidr,
            'is_active' => $nextActive,
            'expires_at' => $nextExpiresAt,
            'message' => sprintf(t($nextActive === 1 ? 'srv_acl.blocked' : 'srv_acl.unblocked'), $ipCidr),
        ];
    }

    /** Web UI CSRF wrapper around toggleBlock(). */
    public static function toggleBlockAction(int $id, string $csrf_token = ''): array
    {
        return PBXHelper::handleAction($csrf_token, function () use ($id) {
            $res = self::toggleBlock($id, $_SESSION['user_id'] ?? null);
            return (string) ($res['message'] ?? t('common.done'));
        });
    }

    /** Permanently deletes an ACL block entry by ID and marks 'pjsip_acl' pending sync if it was active. */
    public static function deleteBlock(int $id, ?int $actorId = null): array
    {
        if ($id <= 0) {
            throw new \Exception(t('common.not_found'));
        }
        $db = getDB();
        $st = $db->prepare("SELECT id, ip_cidr, is_active FROM sys_asterisk_acl_blocks WHERE id = ?");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new \Exception(t('common.not_found'));
        }

        $ipCidr = (string) $row['ip_cidr'];
        $wasActive = ((int) $row['is_active']) === 1;

        $del = $db->prepare("DELETE FROM sys_asterisk_acl_blocks WHERE id = ?");
        $del->execute([$id]);

        if ($wasActive) {
            markPendingSync('pjsip_acl', 'asterisk_acl', $ipCidr, "ACL delete: {$ipCidr}", 'delete', $actorId);
        } elseif (function_exists('writeAuditLog')) {
            writeAuditLog('fail2ban', 'asterisk_acl', $ipCidr, "ACL delete: {$ipCidr}", 'delete', $actorId);
        }

        return [
            'success' => true,
            'id' => $id,
            'ip_cidr' => $ipCidr,
            'message' => sprintf(t('srv_acl.unblocked'), $ipCidr),
        ];
    }

    /** Web UI CSRF wrapper around deleteBlock(). */
    public static function deleteBlockAction(int $id, string $csrf_token = ''): array
    {
        return PBXHelper::handleAction($csrf_token, function () use ($id) {
            $res = self::deleteBlock($id, $_SESSION['user_id'] ?? null);
            return (string) ($res['message'] ?? t('common.done'));
        });
    }

    /** Web UI CSRF wrapper saving PJSIP failed-registration auto-block thresholds. */
    public static function saveThresholdSettingsAction(array $post): array
    {
        return PBXHelper::handleAction($post['csrf_token'] ?? '', function () use ($post) {
            $enabled = (($post['failed_reg_acl_enabled'] ?? '0') === '1') ? '1' : '0';
            $threshold = (string) max(1, min(1000, (int) ($post['failed_reg_threshold'] ?? 10)));
            $duration = (string) max(1, min(43200, (int) ($post['failed_reg_acl_duration_min'] ?? 60)));

            setSystemSetting('failed_reg_acl_enabled', $enabled);
            setSystemSetting('failed_reg_threshold', $threshold);
            setSystemSetting('failed_reg_acl_duration_min', $duration);

            if (function_exists('writeAuditLog')) {
                writeAuditLog(
                    'fail2ban',
                    'pjsip_acl_settings',
                    'global',
                    "Updated PJSIP ACL auto-block (enabled={$enabled}, threshold={$threshold}, duration_min={$duration})",
                    'update',
                    $_SESSION['user_id'] ?? null
                );
            }
            return t('common.saved', 'Saved.');
        });
    }

    /**
     * Evaluates recent Asterisk registration failures against failed_reg_threshold
     * when failed_reg_acl_enabled = '1'. Updates sys_asterisk_acl_blocks only (never
     * executes syncPjsipAcl() directly; CLI callers such as aipbx_health.php check
     * $res['changed'] to invoke syncPjsipAcl()).
     *
     * @param list<string>|null $safelist
     * @return array{enabled: bool, expired: int, blocked: list<string>, changed: bool}
     */
    public static function enforceFailedRegistrationThreshold(
        ?string $logContent = null,
        ?int $nowEpoch = null,
        ?array $safelist = null
    ): array {
        $expired = self::expireElapsedBlocks();
        $enabled = getSystemSetting('failed_reg_acl_enabled', '0') === '1';
        if (!$enabled) {
            return [
                'enabled' => false,
                'expired' => $expired,
                'blocked' => [],
                'changed' => $expired > 0,
            ];
        }

        $now = $nowEpoch ?? time();
        $threshold = max(1, (int) getSystemSetting('failed_reg_threshold', '10'));
        $durationMin = max(1, min(43200, (int) getSystemSetting('failed_reg_acl_duration_min', '60')));

        if ($logContent === null) {
            $logContent = self::readSecurityLogTail();
        }

        $db = getDB();
        $existingStmt = $db->query(
            "SELECT ip_cidr, is_active, source, failed_count, UNIX_TIMESTAMP(updated_at) AS updated_epoch FROM sys_asterisk_acl_blocks"
        );
        $existingByIp = [];
        $perIpMinEpoch = [];
        foreach ($existingStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ipKey = (string) $row['ip_cidr'];
            $existingByIp[$ipKey] = $row;
            // Respect manual unblock/disable timestamps so stale FailedACL entries do not immediately re-ban.
            if ((int) ($row['is_active'] ?? 0) === 0 && !empty($row['updated_epoch'])) {
                $perIpMinEpoch[$ipKey] = (int) $row['updated_epoch'];
            }
        }

        $counts = self::parseFailedRegistrationsByIp($logContent, $now - 900, $perIpMinEpoch);
        if (empty($counts)) {
            return [
                'enabled' => true,
                'expired' => $expired,
                'blocked' => [],
                'changed' => $expired > 0,
            ];
        }

        $safelist ??= self::safelistEntries();

        $expiresEpoch = $now + $durationMin * 60;
        $upsert = $db->prepare(
            "INSERT INTO sys_asterisk_acl_blocks (ip_cidr, reason, source, failed_count, is_active, expires_at, created_by)
             VALUES (?, ?, 'auto_failed_reg', ?, 1, FROM_UNIXTIME(?), NULL)
             ON DUPLICATE KEY UPDATE
                reason = IF(source = 'manual' AND is_active = 1, reason, VALUES(reason)),
                source = IF(source = 'manual' AND is_active = 1, 'manual', 'auto_failed_reg'),
                failed_count = GREATEST(failed_count, VALUES(failed_count)),
                is_active = 1,
                expires_at = IF(source = 'manual' AND is_active = 1 AND expires_at IS NULL, NULL, VALUES(expires_at))"
        );

        $blocked = [];
        $changed = $expired > 0;

        foreach ($counts as $ip => $count) {
            if ($count < $threshold) {
                continue;
            }
            if (self::isSafelisted($ip, $safelist)) {
                continue;
            }
            $prev = $existingByIp[$ip] ?? null;
            $wasActive = $prev && (int) ($prev['is_active'] ?? 0) === 1;
            $reason = "Failed registrations ({$count}/15m >= {$threshold})";
            $upsert->execute([$ip, mb_substr($reason, 0, 120), $count, $expiresEpoch]);
            if (!$wasActive) {
                $changed = true;
            }
            $blocked[] = $ip;
        }

        return [
            'enabled' => true,
            'expired' => $expired,
            'blocked' => $blocked,
            'changed' => $changed,
        ];
    }

    private static function readSecurityLogTail(): string
    {
        if (!is_readable(self::SECURITY_LOG_PATH)) {
            return '';
        }
        $fp = @fopen(self::SECURITY_LOG_PATH, 'rb');
        if (!$fp) {
            return '';
        }
        try {
            $stat = fstat($fp);
            $size = is_array($stat) ? (int) $stat['size'] : 0;
            if ($size > self::MAX_LOG_TAIL_BYTES) {
                fseek($fp, -self::MAX_LOG_TAIL_BYTES, SEEK_END);
                fgets($fp); // align to full line boundary
            }
            return (string) stream_get_contents($fp);
        } finally {
            fclose($fp);
        }
    }
}
