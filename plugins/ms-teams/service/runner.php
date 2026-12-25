<?php

declare(strict_types=1);

/**
 * Isolated per-plugin Unix-socket service entrypoint for `ms-teams`.
 * Runs under systemd DynamicUser with outbound HTTPS access only (zero DB or Asterisk access).
 */

/**
 * Validate that a Microsoft Teams webhook URL uses HTTPS and resolves only to public IPs.
 *
 * @param array<int, string> $curlResolve Populated with host:port:ip pinning entry
 */
function msTeamsRunnerValidatePublicUrl(string $webhookUrl, array &$curlResolve = []): bool
{
    $curlResolve = [];
    if ($webhookUrl === '' || !str_starts_with($webhookUrl, 'https://') || !filter_var($webhookUrl, FILTER_VALIDATE_URL)) {
        return false;
    }
    $parts = parse_url($webhookUrl);
    if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https') {
        return false;
    }
    $host = trim((string)($parts['host'] ?? ''), '[]');
    if ($host === '' || isset($parts['user']) || isset($parts['pass'])) {
        return false;
    }
    $lowerHost = strtolower($host);
    if ($lowerHost === 'localhost'
        || str_ends_with($lowerHost, '.localhost')
        || str_ends_with($lowerHost, '.local')
        || str_ends_with($lowerHost, '.internal')
    ) {
        return false;
    }
    $port = isset($parts['port']) ? (int)$parts['port'] : 443;
    if ($port < 1 || $port > 65535) {
        return false;
    }

    $isPublicIp = static function (string $ip): bool {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (defined('FILTER_FLAG_GLOBAL_RANGE')) {
            $flags |= FILTER_FLAG_GLOBAL_RANGE;
        }
        if (strlen($bin) === 16) {
            if (substr($bin, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
                return false;
            }
            if ($bin === str_repeat("\x00", 16) || $bin === (str_repeat("\x00", 15) . "\x01")) {
                return false;
            }
            $b0 = ord($bin[0]);
            $b1 = ord($bin[1]);
            // Reject fc00::/7 (includes fd00:ec2::/32), fe80::/10, ff00::/8
            if (($b0 & 0xFE) === 0xFC || ($b0 === 0xFE && ($b1 & 0xC0) === 0x80) || $b0 === 0xFF) {
                return false;
            }
            return filter_var($ip, FILTER_VALIDATE_IP, $flags) !== false;
        }
        $b = array_values(unpack('C4', $bin) ?: []);
        if (count($b) !== 4) {
            return false;
        }
        if (
            $b[0] === 0
            || $b[0] === 10
            || ($b[0] === 100 && ($b[1] & 0xC0) === 64)
            || $b[0] === 127
            || ($b[0] === 169 && $b[1] === 254)
            || ($b[0] === 172 && $b[1] >= 16 && $b[1] <= 31)
            || ($b[0] === 192 && $b[1] === 168)
            || $b[0] >= 224
        ) {
            return false;
        }
        return filter_var($ip, FILTER_VALIDATE_IP, $flags) !== false;
    };

    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        return $isPublicIp($host);
    }

    if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9\-\.]+\.[a-zA-Z]{2,}$/', $host)) {
        return false;
    }

    $ips = [];
    $records = @dns_get_record($host, DNS_A + DNS_AAAA);
    if (is_array($records)) {
        foreach ($records as $rec) {
            if (!empty($rec['ip']) && is_string($rec['ip'])) {
                $ips[] = $rec['ip'];
            } elseif (!empty($rec['ipv6']) && is_string($rec['ipv6'])) {
                $ips[] = $rec['ipv6'];
            }
        }
    }
    if (empty($ips)) {
        $v4s = @gethostbynamel($host);
        if (is_array($v4s)) {
            $ips = $v4s;
        }
    }
    if (empty($ips)) {
        return false;
    }
    foreach ($ips as $ip) {
        if (!$isPublicIp($ip)) {
            return false;
        }
    }
    $pinned = str_contains($ips[0], ':') ? ('[' . $ips[0] . ']') : $ips[0];
    $curlResolve = ["{$host}:{$port}:{$pinned}"];
    return true;
}

/**
 * @param array<string, mixed> $card
 * @return array{ok: bool, http_code: int, curl_errno: int, error: string}
 */
function msTeamsRunnerSendCard(string $webhookUrl, array $card): array
{
    $curlResolve = [];
    if (!msTeamsRunnerValidatePublicUrl($webhookUrl, $curlResolve)) {
        return ['ok' => false, 'http_code' => 0, 'curl_errno' => 0, 'error' => 'invalid_webhook_url'];
    }

    $jsonPayload = (string)json_encode($card, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $ch = curl_init($webhookUrl);
    if ($ch === false) {
        return ['ok' => false, 'http_code' => 0, 'curl_errno' => 1, 'error' => 'curl_init_failed'];
    }
    $responseBody = '';
    $receivedBytes = 0;
    $maxStoreBytes = 65536;
    $maxTotalBytes = 262144;
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
    curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonPayload);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
    curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
    curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTPS);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    curl_setopt($ch, CURLOPT_PROXY, '');
    if (!empty($curlResolve)) {
        curl_setopt($ch, CURLOPT_RESOLVE, $curlResolve);
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Content-Length: ' . strlen($jsonPayload),
    ]);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
    curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($handle, string $chunk) use (&$responseBody, &$receivedBytes, $maxStoreBytes, $maxTotalBytes): int {
        $len = strlen($chunk);
        $receivedBytes += $len;
        if ($receivedBytes > $maxTotalBytes) {
            return 0;
        }
        $rem = $maxStoreBytes - strlen($responseBody);
        if ($rem > 0) {
            $responseBody .= substr($chunk, 0, $rem);
        }
        return $len;
    });

    curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErrno = curl_errno($ch);

    if ($curlErrno !== 0) {
        return ['ok' => false, 'http_code' => $httpCode, 'curl_errno' => $curlErrno, 'error' => 'curl_error'];
    }
    if ($httpCode >= 200 && $httpCode < 300) {
        return ['ok' => true, 'http_code' => $httpCode, 'curl_errno' => 0, 'error' => ''];
    }
    return ['ok' => false, 'http_code' => $httpCode, 'curl_errno' => 0, 'error' => 'http_status'];
}

/**
 * @param array<string, mixed> $payload
 * @return array<string, mixed>
 */
function msTeamsRunnerHandleEvent(string $eventName, array $payload): array
{
    $flags = [
        'call.missed'       => 'teams_notify_missed_calls',
        'fax.received'      => 'teams_notify_fax',
        'voicemail.created' => 'teams_notify_voicemail',
    ];
    if (!isset($flags[$eventName])) {
        return ['ok' => true, 'skipped' => true];
    }

    $cfg = is_array($payload['settings'] ?? null) ? $payload['settings'] : [];
    if ((string)($cfg['teams_webhook_enabled'] ?? '0') !== '1'
        || (string)($cfg[$flags[$eventName]] ?? '1') !== '1'
    ) {
        return ['ok' => true, 'skipped' => true];
    }

    $envelope = is_array($payload['envelope'] ?? null) ? $payload['envelope'] : [];
    $data = is_array($envelope['data'] ?? null) ? $envelope['data'] : [];
    $facts = [];
    $maskNumbers = (string)($cfg['teams_mask_numbers'] ?? '0') === '1';
    foreach (['src', 'dst', 'caller', 'caller_id', 'extension', 'did_number', 'pages', 'duration'] as $key) {
        if (isset($data[$key]) && is_scalar($data[$key])) {
            $value = (string)$data[$key];
            if ($maskNumbers && !in_array($key, ['pages', 'duration'], true)) {
                $value = (string)preg_replace('/\d(?=(?:\D*\d){2})/', '*', $value);
            }
            $facts[] = ['name' => $key, 'value' => htmlspecialchars(mb_substr($value, 0, 200), ENT_QUOTES, 'UTF-8')];
        }
    }

    $result = msTeamsRunnerSendCard((string)($cfg['teams_webhook_url'] ?? ''), [
        '@type'      => 'MessageCard',
        '@context'   => 'https://schema.org/extensions',
        'summary'    => $eventName,
        'title'      => $eventName,
        'themeColor' => '6264A7',
        'sections'   => [['facts' => $facts]],
    ]);
    if (!$result['ok']) {
        throw new \RuntimeException('Teams event delivery failed (' . $result['error'] . ')');
    }
    return ['ok' => true, 'delivered' => true, 'http_code' => $result['http_code']];
}

return [
    'hooks' => [
        'onCallMissed' => static fn(array $payload): array => msTeamsRunnerHandleEvent('call.missed', $payload),
        'onFaxReceived' => static fn(array $payload): array => msTeamsRunnerHandleEvent('fax.received', $payload),
        'onVoicemailCreated' => static fn(array $payload): array => msTeamsRunnerHandleEvent('voicemail.created', $payload),
        'sendCard' => static function (array $payload): array {
            $url = (string)($payload['webhook_url'] ?? '');
            $card = is_array($payload['card'] ?? null) ? $payload['card'] : [];
            return msTeamsRunnerSendCard($url, $card);
        },
    ],
];
