<?php

declare(strict_types=1);

require_once __DIR__ . '/../helpers.php';

/**
 * Troubleshooting → SIP traffic. The signaling daemon (signaling/aipbx_signaling/pcap.py)
 * writes every SIP message Asterisk reports over HEP into pcap files of at most
 * 10 MB in DIR; this reads them for the pages: the files, the calls of a file,
 * the messages of one call (the ladder) and the newest messages (live).
 *
 * A packet is a raw IPv4/IPv6 + UDP packet (LINKTYPE_RAW) around the SIP message.
 */
final class SipCaptureService
{
    public const DIR = '/var/lib/aipbx/sip-capture';
    private const NAME = '/^sip-(\d{8}-\d{6})(?:_(\d{8}-\d{6}))?(?:-\d{1,6})?\.pcap$/D';
    /** At most this many messages are read for one page. */
    public const MAX_MESSAGES = 20000;

    // ---------------------------------------------------------------- settings

    /** @return array{capture: bool, files: bool, days: int, max_mb: int, retention: int} */
    public static function settings(): array
    {
        return [
            'capture' => getSystemSetting('signaling_capture', '0') === '1',
            'files' => getSystemSetting('sip_capture_files', '0') === '1',
            'days' => max(1, min(10, (int) getSystemSetting('sip_capture_days', '10'))),
            'max_mb' => max(100, min(51200, (int) getSystemSetting('sip_capture_max_mb', '2048'))),
            'retention' => max(1, min(3650, (int) getSystemSetting('signaling_retention_days', '30'))),
        ];
    }

    public static function saveSettings(array $post): array
    {
        return PBXHelper::handleAction($post['csrf_token'] ?? '', function () use ($post) {
            $capture = ($post['capture'] ?? '0') === '1';
            $files = ($post['files'] ?? '0') === '1';
            $new = [
                'signaling_capture' => $capture ? '1' : '0',
                'sip_capture_files' => $files ? '1' : '0',
                'sip_capture_days' => (string) max(1, min(10, (int) ($post['days'] ?? 10))),
                'sip_capture_max_mb' => (string) max(100, min(51200, (int) ($post['max_mb'] ?? 2048))),
                'signaling_retention_days' => (string) max(1, min(3650, (int) ($post['retention'] ?? 30))),
            ];
            $captureChanged = getSystemSetting('signaling_capture', '0') !== $new['signaling_capture'];
            foreach ($new as $k => $v) {
                setSystemSetting($k, $v);
            }
            if ($captureChanged) {
                require_once __DIR__ . '/../sync/SyncSignaling.php';
                syncSignalingCapture();
            }
            writeAuditLog('system', 'sip_capture', 'settings', 'SIP capture: ' . ($capture ? 'on' : 'off') . ', files: '
                . ($files ? "on, {$new['sip_capture_days']} days, {$new['sip_capture_max_mb']} MB" : 'off')
                . ", events kept {$new['signaling_retention_days']} days", 'update', $_SESSION['user_id'] ?? null);
            return t('siptrace.settings_saved');
        });
    }

    /** @return array{rows: int, last: ?string, files: int, bytes: int} */
    public static function status(): array
    {
        $rows = 0;
        $last = null;
        try {
            $r = getDB()->query('SELECT COUNT(*) AS n, MAX(ts) AS last FROM pbx_signaling_events WHERE ts >= NOW() - INTERVAL 1 DAY')->fetch(PDO::FETCH_ASSOC);
            $rows = (int) ($r['n'] ?? 0);
            $last = $r['last'] ?? null;
        } catch (\Throwable $e) {
        }
        $files = self::files();
        return ['rows' => $rows, 'last' => $last, 'files' => count($files), 'bytes' => array_sum(array_column($files, 'size'))];
    }

    // ------------------------------------------------------------------- files

    /**
     * The capture files, newest first. "open" is the one still being written.
     *
     * @return list<array{name: string, start: int, end: int, size: int, open: bool}>
     */
    public static function files(string $dir = self::DIR): array
    {
        $out = [];
        $realDir = realpath($dir);
        if ($realDir === false) {
            return [];
        }
        foreach (glob($dir . '/sip-*.pcap') ?: [] as $path) {
            $base = basename($path);
            if (!preg_match(self::NAME, $base, $m) || is_link($path) || !is_file($path)) {
                continue;
            }
            $realPath = realpath($path);
            if ($realPath === false || !str_starts_with($realPath, $realDir . DIRECTORY_SEPARATOR)) {
                continue;
            }
            // The name is in the server's local time, which may not be the portal's time zone:
            // the first packet gives the real start, the name only the length of the file.
            $open = empty($m[2]);
            $start = self::firstPacketTime($path) ?? self::stampToTime($m[1]);
            $out[] = ['name' => $base, 'start' => $start,
                'end' => $open ? (int) @filemtime($path) : $start + self::stampToTime($m[2]) - self::stampToTime($m[1]),
                'size' => (int) @filesize($path), 'open' => $open];
        }
        usort($out, fn($a, $b) => strcmp($b['name'], $a['name'])); // the names sort by time
        return $out;
    }

    private static function firstPacketTime(string $path): ?int
    {
        $fh = @fopen($path, 'rb');
        if (!$fh) {
            return null;
        }
        $head = (string) fread($fh, 28);
        fclose($fh);
        return strlen($head) === 28 && unpack('V', $head)[1] === 0xA1B2C3D4 ? unpack('V', $head, 24)[1] : null;
    }

    private static function stampToTime(string $stamp): int
    {
        $dt = \DateTime::createFromFormat('Ymd-His', $stamp);
        return $dt ? $dt->getTimestamp() : 0;
    }

    /** A file of DIR by its name; throws for anything else. */
    public static function path(string $name, string $dir = self::DIR): string
    {
        $candidate = $dir . '/' . $name;
        if (!preg_match(self::NAME, $name) || is_link($candidate) || !is_file($candidate)) {
            throw new \Exception(t('siptrace.err_no_file'));
        }
        $realDir = realpath($dir);
        $realFile = realpath($candidate);
        if ($realDir === false || $realFile === false || !str_starts_with($realFile, $realDir . DIRECTORY_SEPARATOR)) {
            throw new \Exception(t('siptrace.err_no_file'));
        }
        return $candidate;
    }

    // ----------------------------------------------------------------- reading

    /**
     * Messages of a pcap file from byte $offset on.
     *
     * @return array{messages: list<array<string, mixed>>, offset: int}
     */
    public static function read(string $path, int $offset = 24, int $limit = self::MAX_MESSAGES): array
    {
        $fh = @fopen($path, 'rb');
        if (!$fh) {
            return ['messages' => [], 'offset' => $offset];
        }
        $head = fread($fh, 24);
        if (strlen((string) $head) < 24 || unpack('V', $head)[1] !== 0xA1B2C3D4) {
            fclose($fh);
            return ['messages' => [], 'offset' => $offset];
        }
        $offset = max(24, $offset);
        fseek($fh, $offset);
        $messages = [];
        while (count($messages) < $limit) {
            $rec = fread($fh, 16);
            if (strlen((string) $rec) < 16) {
                break;
            }
            ['s' => $sec, 'u' => $usec, 'l' => $len] = unpack('Vs/Vu/Vl', $rec);
            if ($len <= 0 || $len > 70000) {
                break;
            }
            $pkt = fread($fh, $len);
            if (strlen((string) $pkt) < $len) {
                break; // being written right now: read it next time
            }
            $offset += 16 + $len;
            $msg = self::packet($pkt);
            if ($msg !== null) {
                $msg['ts'] = $sec + $usec / 1e6;
                $msg['pos'] = $offset;
                $messages[] = $msg;
            }
        }
        fclose($fh);
        return ['messages' => $messages, 'offset' => $offset];
    }

    /**
     * Read the newest `$limit` packets from the tail of a pcap file without
     * parsing earlier packets, returning the messages and current end offset.
     *
     * @return array{messages: list<array<string, mixed>>, offset: int}
     */
    public static function readTail(string $path, int $limit = 500): array
    {
        $limit = max(1, min(self::MAX_MESSAGES, $limit));
        $fh = @fopen($path, 'rb');
        if (!$fh) {
            return ['messages' => [], 'offset' => 0];
        }
        $head = fread($fh, 24);
        if (strlen((string) $head) < 24 || unpack('V', $head)[1] !== 0xA1B2C3D4) {
            fclose($fh);
            return ['messages' => [], 'offset' => 0];
        }
        $size = (int) (@filesize($path) ?: 0);
        $pos = 24;
        $ring = [];
        $ringIdx = 0;
        while ($pos + 16 <= $size) {
            $rec = fread($fh, 16);
            if (strlen((string) $rec) < 16) {
                break;
            }
            ['l' => $len] = unpack('Vs/Vu/Vl', $rec);
            if ($len <= 0 || $len > 70000 || $pos + 16 + $len > $size) {
                break;
            }
            $ring[$ringIdx % $limit] = $pos;
            $ringIdx++;
            $pos += 16 + $len;
            if (fseek($fh, $pos) !== 0) {
                break;
            }
        }
        fclose($fh);
        if ($ringIdx === 0) {
            return ['messages' => [], 'offset' => $pos];
        }
        $startOffset = $ringIdx <= $limit ? $ring[0] : $ring[$ringIdx % $limit];
        return self::read($path, $startOffset, $limit + 50);
    }

    /** A raw IP + UDP packet -> source, destination and the parsed SIP message. */
    public static function packet(string $pkt): ?array
    {
        $pktLen = strlen($pkt);
        if ($pktLen < 28) {
            return null;
        }
        $v = ord($pkt[0]) >> 4;
        if ($v === 4) {
            $ihl = (ord($pkt[0]) & 0x0F) * 4;
            if ($ihl < 20 || $pktLen < $ihl + 8) {
                return null;
            }
            $src = inet_ntop(substr($pkt, 12, 4));
            $dst = inet_ntop(substr($pkt, 16, 4));
            $udp = substr($pkt, $ihl);
        } elseif ($v === 6) {
            if ($pktLen < 48) {
                return null;
            }
            $src = self::ip6(substr($pkt, 8, 16));
            $dst = self::ip6(substr($pkt, 24, 16));
            $udp = substr($pkt, 40);
        } else {
            return null;
        }
        if ($src === false || $dst === false || strlen($udp) < 8) {
            return null;
        }
        ['sp' => $sp, 'dp' => $dp] = unpack('nsp/ndp', $udp);
        $sip = self::sip(substr($udp, 8));
        if ($sip === null) {
            return null;
        }
        return $sip + ['src' => self::formatEndpoint((string) $src, $sp), 'dst' => self::formatEndpoint((string) $dst, $dp)];
    }

    private static function formatEndpoint(string $ip, int $port): string
    {
        return (str_contains($ip, ':') && !str_starts_with($ip, '['))
            ? '[' . $ip . ']:' . $port
            : $ip . ':' . $port;
    }

    private static function hostOf(string $addr): string
    {
        $addr = trim($addr);
        if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $addr, $m)) {
            return $m[1];
        }
        return substr_count($addr, ':') === 1 ? explode(':', $addr)[0] : $addr;
    }

    private static function ip6(string $raw): string
    {
        $ip = (string) inet_ntop($raw);
        return str_starts_with($ip, '::ffff:') && str_contains($ip, '.') ? substr($ip, 7) : $ip;
    }

    /** Defense-in-depth redaction for SIP credentials and SDP SRTP/ICE keys. */
    public static function redactSipText(string $text): string
    {
        $text = (string) preg_replace_callback(
            '/^((?:Authorization|Proxy-Authorization)\s*:)([^\r\n]*)/mi',
            static function (array $m): string {
                $val = $m[2];
                $masked = (string) preg_replace('/(\b(?:response|opaque|cnonce)\s*=\s*")[^"]*(")/i', '$1[REDACTED]$2', $val);
                if ($masked === $val) {
                    return $m[1] . ' [REDACTED]';
                }
                return $m[1] . $masked;
            },
            $text
        );
        $text = (string) preg_replace('/^((?:X-API-Key|Cookie|Set-Cookie)\s*:\s*)([^\r\n]+)/mi', '$1[REDACTED]', $text);
        $text = (string) preg_replace('/^(a=crypto:[^\r\n]*?\binline:)([^\s|\r\n;]+)/mi', '$1[REDACTED]', $text);
        $text = (string) preg_replace('/^(a=ice-pwd:)([^\r\n]+)/mi', '$1[REDACTED]', $text);
        return $text;
    }

    /** The parts of a SIP message the pages need, and the message itself. */
    public static function sip(string $text): ?array
    {
        $head = preg_split('/\r\n\r\n|\n\n/', $text, 2)[0] ?? $text;
        $first = strtok($head, "\r\n");
        if ($first === false) {
            return null;
        }
        if (preg_match('#^SIP/2\.0\s+(\d{3})\s*(.*)$#', $first, $m)) {
            $label = $m[1] . ' ' . trim($m[2]);
            $method = '';
            $status = (int) $m[1];
        } elseif (preg_match('#^([A-Z]+)\s+(\S+)\s+SIP/2\.0$#', $first, $m)) {
            $label = $m[1];
            $method = $m[1];
            $status = 0;
        } else {
            return null;
        }
        $header = static function (array $names) use ($head): string {
            foreach ($names as $n) {
                if (preg_match('/^' . $n . '\s*:\s*(.+?)\s*$/mi', $head, $m)) {
                    return $m[1];
                }
            }
            return '';
        };
        $cseq = $header(['CSeq']);
        return [
            'label' => $label,
            'method' => $method !== '' ? $method : (preg_match('/\d+\s+([A-Z]+)/', $cseq, $c) ? $c[1] : ''),
            'request' => $method !== '',
            'status' => $status,
            'call_id' => $header(['Call-ID', 'i']),
            'from' => self::party($header(['From', 'f'])),
            'to' => self::party($header(['To', 't'])),
            'cseq' => $cseq,
            'ua' => $header(['User-Agent', 'Server']),
            'text' => self::redactSipText($text),
        ];
    }

    /** "\"Kemal\" <sip:1001@pbx>;tag=x" -> "1001". */
    public static function party(string $value): string
    {
        return preg_match('/<?(?:sips?|tel):([^@;>]+)/i', $value, $m) ? $m[1] : '';
    }

    /**
     * The dialogs of a file: grouped by Call-ID, with the first request's method,
     * the last final answer, the time and the numbers. Optional text filter (number,
     * address, method or status) and optional exact method filter (e.g. 'INVITE' for
     * voice/video calls only; '' returns all SIP dialogs).
     *
     * @return list<array<string, mixed>>
     */
    public static function calls(array $messages, string $filter = '', string $method = ''): array
    {
        $calls = [];
        foreach ($messages as $m) {
            $id = $m['call_id'] !== '' ? $m['call_id'] : '(no Call-ID)';
            $c = $calls[$id] ?? ['call_id' => $id, 'start' => $m['ts'], 'end' => $m['ts'], 'method' => '', 'from' => '', 'to' => '',
                'status' => 0, 'count' => 0, 'hosts' => [], 'ua' => '', '_has_invite' => false];
            $c['end'] = $m['ts'];
            $c['count']++;
            if ($m['request'] && strtoupper((string) $m['method']) === 'INVITE') {
                $c['_has_invite'] = true;
            }
            if ($m['request'] && $c['method'] === '') {
                $c['method'] = $m['method'];
                $c['from'] = $m['from'];
                $c['to'] = $m['to'];
            }
            if (!$m['request'] && $m['status'] >= 200 && $m['method'] === ($c['method'] ?: $m['method'])) {
                $c['status'] = $m['status'];
            }
            if ($c['ua'] === '' && $m['ua'] !== '') {
                $c['ua'] = $m['ua'];
            }
            $c['hosts'][self::hostOf((string) $m['src'])] = true;
            $c['hosts'][self::hostOf((string) $m['dst'])] = true;
            $calls[$id] = $c;
        }
        $filter = trim($filter);
        $wantMethod = strtoupper(trim($method));
        $out = [];
        foreach (array_reverse($calls) as $c) {
            $hasInvite = !empty($c['_has_invite']);
            unset($c['_has_invite']);
            if ($wantMethod !== '' && strtoupper((string) $c['method']) !== $wantMethod && !($wantMethod === 'INVITE' && $hasInvite)) {
                continue;
            }
            $c['hosts'] = array_keys($c['hosts']);
            if ($filter !== '' && stripos(implode(' ', [$c['call_id'], $c['method'], $c['from'], $c['to'], (string) $c['status'], implode(' ', $c['hosts'])]), $filter) === false) {
                continue;
            }
            $out[] = $c;
        }
        return $out;
    }

    /** The messages of one dialog, in order. */
    public static function dialog(array $messages, string $callId): array
    {
        return array_values(array_filter($messages, fn($m) => $m['call_id'] === $callId));
    }
}
