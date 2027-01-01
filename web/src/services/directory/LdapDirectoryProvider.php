<?php

declare(strict_types=1);

require_once __DIR__ . '/DirectoryProviderInterface.php';

/**
 * LDAP / Active Directory synchronization provider (ext-ldap).
 * Supports LDAPS, StartTLS, AD userAccountControl disabled detection,
 * binary objectGUID / entryUUID normalization, and LDAP paged searches.
 */
final class LdapDirectoryProvider implements DirectoryProviderInterface
{
    private const PAGE_SIZE = 500;
    private const MAX_PAGES = 200;

    public static function assertExtensionLoaded(): void
    {
        if (!extension_loaded('ldap') || !function_exists('ldap_connect')) {
            throw new RuntimeException('PHP LDAP extension (php-ldap / ext-ldap) is not installed.');
        }
    }

    /**
     * Converts a 16-byte binary Active Directory objectGUID into standard UUID string,
     * or returns hex if length differs.
     */
    public static function formatObjectGuid(string $raw): string
    {
        if (strlen($raw) === 16) {
            $b = unpack('V1a/v1b/v1c/n1d/H12e', $raw);
            if (is_array($b)) {
                return sprintf(
                    '%08x-%04x-%04x-%04x-%s',
                    $b['a'],
                    $b['b'],
                    $b['c'],
                    $b['d'],
                    strtolower((string)$b['e'])
                );
            }
        }
        // If already printable UUID/ASCII
        if (preg_match('/^[A-Za-z0-9._:-]{4,191}$/', $raw)) {
            return strtolower($raw);
        }
        return bin2hex($raw);
    }

    public static function isAccountEnabled(array $entry): bool
    {
        if (isset($entry['useraccountcontrol'][0])) {
            $uac = (int)$entry['useraccountcontrol'][0];
            // Active Directory ACCOUNTDISABLE bit (0x0002)
            return ($uac & 2) === 0;
        }
        if (isset($entry['nsaccountlock'][0])) {
            return strtolower((string)$entry['nsaccountlock'][0]) !== 'true';
        }
        return true;
    }

    /**
     * Safely builds an escaped LDAP filter for looking up a single attribute value.
     */
    public static function escapeFilterValue(string $value): string
    {
        if (function_exists('ldap_escape')) {
            return ldap_escape($value, '', LDAP_ESCAPE_FILTER);
        }
        return str_replace(
            ['\\', '*', '(', ')', "\x00"],
            ['\\5c', '\\2a', '\\28', '\\29', '\\00'],
            $value
        );
    }

    /**
     * Normalizes a single LDAP entry returned by ldap_get_entries() into our directory user shape.
     *
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $config
     * @return array{
     *     external_id: string,
     *     username: string,
     *     email: string,
     *     full_name: string,
     *     enabled: bool,
     *     extension: string,
     *     groups: list<string>
     * }|null
     */
    public static function normalizeEntry(array $entry, array $config): ?array
    {
        $userAttr = strtolower(trim((string)($config['username_attr'] ?? 'sAMAccountName')));
        $emailAttr = strtolower(trim((string)($config['email_attr'] ?? 'mail')));
        $nameAttr = strtolower(trim((string)($config['name_attr'] ?? 'displayName')));
        $extAttr = strtolower(trim((string)($config['extension_attr'] ?? 'ipPhone')));

        $externalId = '';
        if (!empty($entry['objectguid'][0])) {
            $externalId = self::formatObjectGuid((string)$entry['objectguid'][0]);
        } elseif (!empty($entry['entryuuid'][0])) {
            $externalId = strtolower(trim((string)$entry['entryuuid'][0]));
        } elseif (!empty($entry[$userAttr][0])) {
            $externalId = strtolower(trim((string)$entry[$userAttr][0]));
        } elseif (!empty($entry['dn'])) {
            $externalId = hash('sha256', (string)$entry['dn']);
        }
        if ($externalId === '') {
            return null;
        }

        $rawUsername = trim((string)($entry[$userAttr][0] ?? $entry['uid'][0] ?? $entry['samaccountname'][0] ?? ''));
        $rawEmail = trim((string)($entry[$emailAttr][0] ?? $entry['userprincipalname'][0] ?? ''));
        $email = filter_var($rawEmail, FILTER_VALIDATE_EMAIL) !== false ? strtolower($rawEmail) : '';

        if ($rawUsername === '' && $email !== '') {
            $rawUsername = (string)(strstr($email, '@', true) ?: '');
        }
        $username = preg_replace('/[^A-Za-z0-9._-]/', '', strtolower($rawUsername)) ?? '';
        if ($username === '') {
            return null;
        }

        $fullName = trim((string)($entry[$nameAttr][0] ?? $entry['cn'][0] ?? ''));
        if ($fullName === '') {
            $given = trim((string)($entry['givenname'][0] ?? ''));
            $sn = trim((string)($entry['sn'][0] ?? ''));
            $fullName = trim($given . ' ' . $sn);
        }
        if ($fullName === '') {
            $fullName = $username;
        }

        $rawExt = trim((string)($entry[$extAttr][0] ?? ''));
        $extension = preg_match('/^\d{3,6}$/', $rawExt) ? $rawExt : '';

        $groups = [];
        if (isset($entry['memberof']) && is_array($entry['memberof'])) {
            $count = (int)($entry['memberof']['count'] ?? count($entry['memberof']));
            for ($i = 0; $i < $count; $i++) {
                if (!isset($entry['memberof'][$i])) {
                    continue;
                }
                $dn = trim((string)$entry['memberof'][$i]);
                if ($dn !== '') {
                    $groups[] = $dn;
                    if (preg_match('/^CN=([^,]+)/i', $dn, $m)) {
                        $groups[] = trim($m[1]);
                    }
                }
            }
        }

        return [
            'external_id' => mb_substr($externalId, 0, 191),
            'username' => substr($username, 0, 50),
            'email' => substr($email, 0, 120),
            'full_name' => mb_substr($fullName, 0, 100),
            'enabled' => self::isAccountEnabled($entry),
            'extension' => $extension,
            'groups' => array_values(array_unique($groups)),
        ];
    }

    public function testConnection(array $config, string $secret): array
    {
        try {
            self::assertExtensionLoaded();
            $ds = $this->connectAndBind($config, $secret);
            try {
                $baseDn = trim((string)($config['base_dn'] ?? ''));
                $filter = trim((string)($config['user_filter'] ?? '(objectClass=person)'));
                if ($baseDn === '' || $filter === '') {
                    throw new InvalidArgumentException('Base DN and user filter are required.');
                }
                $sr = @ldap_search($ds, $baseDn, $filter, ['dn'], 0, 1, 10);
                if ($sr === false) {
                    throw new RuntimeException('LDAP search failed: ' . ldap_error($ds));
                }
                $count = (int)@ldap_count_entries($ds, $sr);
                return [
                    'ok' => true,
                    'message' => 'LDAP connection and bind succeeded.',
                    'sample_count' => $count,
                ];
            } finally {
                @ldap_unbind($ds);
            }
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    public function fetchUsers(array $config, string $secret): array
    {
        self::assertExtensionLoaded();
        $ds = $this->connectAndBind($config, $secret);
        try {
            $baseDn = trim((string)($config['base_dn'] ?? ''));
            $filter = trim((string)($config['user_filter'] ?? '(&(objectCategory=person)(objectClass=user))'));
            if ($baseDn === '' || $filter === '') {
                throw new InvalidArgumentException('Base DN and user filter are required.');
            }

            $userAttr = strtolower(trim((string)($config['username_attr'] ?? 'sAMAccountName')));
            $emailAttr = strtolower(trim((string)($config['email_attr'] ?? 'mail')));
            $nameAttr = strtolower(trim((string)($config['name_attr'] ?? 'displayName')));
            $extAttr = strtolower(trim((string)($config['extension_attr'] ?? 'ipPhone')));
            $attrs = array_values(array_unique([
                'objectGUID', 'entryUUID', 'uid', 'sAMAccountName', 'userPrincipalName',
                'mail', 'displayName', 'cn', 'givenName', 'sn',
                'userAccountControl', 'nsAccountLock', 'memberOf',
                $userAttr, $emailAttr, $nameAttr, $extAttr,
            ]));

            $users = [];
            $cookie = '';
            $pages = 0;

            do {
                $pages++;
                $controls = [
                    [
                        'oid' => LDAP_CONTROL_PAGEDRESULTS,
                        'iscritical' => false,
                        'value' => ['size' => self::PAGE_SIZE, 'cookie' => $cookie],
                    ],
                ];
                $sr = @ldap_search($ds, $baseDn, $filter, $attrs, 0, 0, 20, LDAP_DEREF_NEVER, $controls);
                if ($sr === false) {
                    throw new RuntimeException('LDAP directory search failed: ' . ldap_error($ds));
                }
                $entries = @ldap_get_entries($ds, $sr);
                if (is_array($entries)) {
                    $count = (int)($entries['count'] ?? 0);
                    for ($i = 0; $i < $count; $i++) {
                        if (!isset($entries[$i]) || !is_array($entries[$i])) {
                            continue;
                        }
                        $normalized = self::normalizeEntry($entries[$i], $config);
                        if ($normalized !== null) {
                            $users[] = $normalized;
                        }
                    }
                }
                $errcode = 0;
                $matcheddn = '';
                $errmsg = '';
                $referrals = [];
                $respControls = [];
                @ldap_parse_result($ds, $sr, $errcode, $matcheddn, $errmsg, $referrals, $respControls);
                $cookie = (string)($respControls[LDAP_CONTROL_PAGEDRESULTS]['value']['cookie'] ?? '');
            } while ($cookie !== '' && $pages < self::MAX_PAGES);

            return $users;
        } finally {
            @ldap_unbind($ds);
        }
    }

    /** @return \LDAP\Connection */
    private function connectAndBind(array $config, string $secret)
    {
        $scheme = strtolower(trim((string)($config['scheme'] ?? 'ldaps')));
        if (!in_array($scheme, ['ldaps', 'ldap'], true)) {
            throw new InvalidArgumentException('LDAP scheme must be ldaps or ldap.');
        }
        $host = trim((string)($config['host'] ?? ''));
        $isValidHost = str_starts_with($host, '[') && str_ends_with($host, ']')
            ? filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            : preg_match('/^[A-Za-z0-9.-]{1,253}$/', $host) === 1;
        if (!$isValidHost) {
            throw new InvalidArgumentException('Invalid LDAP host.');
        }
        $port = (int)($config['port'] ?? ($scheme === 'ldaps' ? 636 : 389));
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('Invalid LDAP port.');
        }

        self::assertSafeLdapHost($host);

        $verifyTls = !array_key_exists('verify_tls', $config) || !empty($config['verify_tls']);
        $useStartTls = $scheme === 'ldap' && (!array_key_exists('use_starttls', $config) || !empty($config['use_starttls']));

        $uri = "{$scheme}://{$host}:{$port}";
        $ds = @ldap_connect($uri);
        if ($ds === false) {
            throw new RuntimeException("Could not initialize LDAP connection to {$uri}.");
        }
        @ldap_set_option($ds, LDAP_OPT_PROTOCOL_VERSION, 3);
        @ldap_set_option($ds, LDAP_OPT_REFERRALS, 0);
        @ldap_set_option($ds, LDAP_OPT_NETWORK_TIMEOUT, 10);
        @ldap_set_option($ds, LDAP_OPT_TIMELIMIT, 20);
        // Set TLS verification policy per-connection handle (never globally on null) so one
        // directory source with verify_tls=false cannot weaken TLS across the PHP worker.
        @ldap_set_option($ds, LDAP_OPT_X_TLS_REQUIRE_CERT, $verifyTls ? LDAP_OPT_X_TLS_HARD : LDAP_OPT_X_TLS_ALLOW);
        if (defined('LDAP_OPT_X_TLS_NEWCTX')) {
            @ldap_set_option($ds, LDAP_OPT_X_TLS_NEWCTX, 0);
        }

        if ($useStartTls && !@ldap_start_tls($ds)) {
            $err = ldap_error($ds);
            @ldap_unbind($ds);
            throw new RuntimeException('LDAP StartTLS negotiation failed: ' . $err);
        }

        $bindDn = trim((string)($config['bind_dn'] ?? ''));
        if ($bindDn !== '') {
            if (!@ldap_bind($ds, $bindDn, $secret)) {
                $err = ldap_error($ds);
                @ldap_unbind($ds);
                throw new RuntimeException('LDAP bind failed: ' . $err);
            }
        } elseif (!@ldap_bind($ds)) {
            $err = ldap_error($ds);
            @ldap_unbind($ds);
            throw new RuntimeException('Anonymous LDAP bind failed: ' . $err);
        }

        return $ds;
    }

    /**
     * Rejects loopback, unspecified, link-local, and cloud metadata endpoints so
     * LDAP directory sync cannot be abused for local/IMDS SSRF.
     */
    public static function assertSafeLdapHost(string $host): void
    {
        $clean = trim($host, " \t\n\r\0\x0B[]");
        $lower = strtolower(rtrim($clean, '.'));
        if ($lower === ''
            || $lower === 'localhost'
            || $lower === 'localhost.localdomain'
            || str_ends_with($lower, '.localhost')
            || in_array($lower, ['0.0.0.0', '::', '169.254.169.254', '100.100.100.200', 'metadata.google.internal', 'metadata.goog'], true)) {
            throw new InvalidArgumentException('Loopback, unspecified, and cloud metadata hosts are blocked for LDAP directory sync.');
        }

        $checkIp = static function (string $ip): void {
            $bin = @inet_pton($ip);
            if ($bin === false) {
                throw new InvalidArgumentException('Invalid LDAP IP address.');
            }
            if (strlen($bin) === 16 && substr($bin, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
                $mapped = @inet_ntop(substr($bin, 12));
                if (is_string($mapped)) {
                    $ip = $mapped;
                    $bin = @inet_pton($ip);
                }
            }
            if ($bin === false) {
                throw new InvalidArgumentException('Invalid LDAP IP address.');
            }
            if (strlen($bin) === 16) {
                $b0 = ord($bin[0]);
                $b1 = ord($bin[1]);
                if ($bin === str_repeat("\x00", 16)
                    || $bin === str_repeat("\x00", 15) . "\x01"
                    || ($b0 === 0xFE && ($b1 & 0xC0) === 0x80)
                    || substr($bin, 0, 4) === "\xfd\x00\x0e\xc2") {
                    throw new InvalidArgumentException('Loopback, link-local, metadata, and unspecified addresses are blocked for LDAP directory sync.');
                }
                return;
            }
            $b = array_values(unpack('C4', $bin) ?: []);
            if (count($b) !== 4 || $b[0] === 0 || $b[0] === 127 || ($b[0] === 169 && $b[1] === 254) || $ip === '100.100.100.200') {
                throw new InvalidArgumentException('Loopback, link-local, metadata, and unspecified addresses are blocked for LDAP directory sync.');
            }
        };

        if (filter_var($clean, FILTER_VALIDATE_IP) !== false) {
            $checkIp($clean);
            return;
        }
        // 0x7f000001 and the like: no address for gethostbynamel(), 127.0.0.1 for libldap.
        require_once dirname(__DIR__, 2) . '/core/ProxyTrust.php';
        if (ProxyTrust::isNonCanonicalIpv4($lower)) {
            throw new InvalidArgumentException('Loopback, unspecified, and cloud metadata hosts are blocked for LDAP directory sync.');
        }

        $ips = [];
        $v4 = @gethostbynamel($clean);
        if (is_array($v4)) {
            $ips = array_merge($ips, $v4);
        }
        $v6 = @dns_get_record($clean, DNS_AAAA);
        if (is_array($v6)) {
            foreach ($v6 as $rec) {
                if (!empty($rec['ipv6']) && is_string($rec['ipv6'])) {
                    $ips[] = $rec['ipv6'];
                }
            }
        }
        // A name with no address here is not checked, so it is not connected to either.
        if ($ips === []) {
            throw new InvalidArgumentException('The LDAP host name does not resolve.');
        }
        foreach ($ips as $ip) {
            $checkIp($ip);
        }
    }
}
