<?php

declare(strict_types=1);

require_once __DIR__ . '/DirectoryProviderInterface.php';

/**
 * Microsoft Entra ID (Azure AD) directory sync provider via Microsoft Graph v1.0.
 * Enforces OAuth2 client_credentials and a strict HTTPS allowlist for Microsoft endpoints.
 */
final class EntraDirectoryProvider implements DirectoryProviderInterface
{
    public const TOKEN_HOST = 'login.microsoftonline.com';
    public const GRAPH_HOST = 'graph.microsoft.com';
    private const MAX_PAGES = 500;

    /** @var callable|null */
    private $httpClient;

    public function __construct(?callable $httpClient = null)
    {
        $this->httpClient = $httpClient;
    }

    /**
     * Validates that a URL uses HTTPS on port 443 and targets only explicitly allowlisted Microsoft hosts.
     *
     * @param list<string> $allowedHosts
     */
    public static function assertAllowedUrl(string $url, array $allowedHosts): string
    {
        $url = trim($url);
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new InvalidArgumentException('Invalid directory endpoint URL.');
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower((string)($parts['host'] ?? ''));
        if ($scheme !== 'https' || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('Directory requests must use HTTPS without embedded credentials.');
        }
        if (isset($parts['port']) && (int)$parts['port'] !== 443) {
            throw new InvalidArgumentException('Directory requests must use standard HTTPS port 443.');
        }
        if (!in_array($host, $allowedHosts, true)) {
            throw new InvalidArgumentException("Untrusted directory endpoint host: {$host}");
        }
        return $url;
    }

    public static function validateTenantId(string $tenantId): string
    {
        $tenantId = trim($tenantId);
        if (!preg_match('/^[A-Za-z0-9._-]{1,128}$/', $tenantId) || str_contains($tenantId, '..')) {
            throw new InvalidArgumentException('Invalid Entra tenant ID.');
        }
        if (in_array(strtolower($tenantId), ['common', 'organizations', 'consumers'], true)) {
            throw new InvalidArgumentException('Specify a concrete Entra tenant ID or domain for directory sync.');
        }
        return $tenantId;
    }

    public function testConnection(array $config, string $secret): array
    {
        try {
            $token = $this->requestAccessToken($config, $secret);
            $url = 'https://' . self::GRAPH_HOST . '/v1.0/users?$select=id&$top=1';
            $resp = $this->httpGetJson($url, $token, [self::GRAPH_HOST]);
            $count = is_array($resp['value'] ?? null) ? count($resp['value']) : 0;
            return [
                'ok' => true,
                'message' => 'Microsoft Graph connection succeeded.',
                'sample_count' => $count,
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    public function fetchUsers(array $config, string $secret): array
    {
        $token = $this->requestAccessToken($config, $secret);
        $extAttr = trim((string)($config['extension_attribute'] ?? 'businessPhones'));
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $extAttr)) {
            $extAttr = 'businessPhones';
        }
        $select = array_values(array_unique([
            'id', 'userPrincipalName', 'mail', 'displayName', 'accountEnabled',
            'businessPhones', 'mobilePhone', 'officeLocation', $extAttr,
        ]));
        $nextUrl = 'https://' . self::GRAPH_HOST . '/v1.0/users?$select=' . rawurlencode(implode(',', $select)) . '&$top=100';

        $rawUsers = [];
        $pages = 0;
        while ($nextUrl !== '' && $pages < self::MAX_PAGES) {
            $pages++;
            $data = $this->httpGetJson($nextUrl, $token, [self::GRAPH_HOST]);
            foreach (($data['value'] ?? []) as $u) {
                if (is_array($u)) {
                    $rawUsers[] = $u;
                }
            }
            $nextUrl = trim((string)($data['@odata.nextLink'] ?? ''));
        }

        // Optional group->role mapping lookup via transitive group members
        $userGroups = [];
        $groupMap = is_array($config['group_role_map'] ?? null) ? $config['group_role_map'] : [];
        foreach (array_keys($groupMap) as $groupId) {
            $gid = trim((string)$groupId);
            if ($gid === '' || !preg_match('/^[A-Za-z0-9._-]{1,128}$/', $gid) || str_contains($gid, '..')) {
                continue;
            }
            $memberUrl = 'https://' . self::GRAPH_HOST . '/v1.0/groups/' . rawurlencode($gid)
                . '/transitiveMembers/microsoft.graph.user?$select=id&$top=999';
            $gPages = 0;
            while ($memberUrl !== '' && $gPages < self::MAX_PAGES) {
                $gPages++;
                $mData = $this->httpGetJson($memberUrl, $token, [self::GRAPH_HOST]);
                foreach (($mData['value'] ?? []) as $m) {
                    $uid = (string)($m['id'] ?? '');
                    if ($uid !== '') {
                        $userGroups[$uid][] = $gid;
                    }
                }
                $memberUrl = trim((string)($mData['@odata.nextLink'] ?? ''));
            }
        }

        $out = [];
        foreach ($rawUsers as $u) {
            $id = trim((string)($u['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $upn = trim((string)($u['userPrincipalName'] ?? ''));
            $mail = trim((string)($u['mail'] ?? ''));
            $email = filter_var($mail, FILTER_VALIDATE_EMAIL) !== false
                ? strtolower($mail)
                : (filter_var($upn, FILTER_VALIDATE_EMAIL) !== false ? strtolower($upn) : '');

            $localPart = strstr($upn !== '' ? $upn : $email, '@', true);
            $rawUsername = ($localPart !== false && $localPart !== '') ? $localPart : ($upn !== '' ? $upn : $id);
            $username = preg_replace('/[^A-Za-z0-9._-]/', '', strtolower($rawUsername)) ?? '';
            if ($username === '') {
                $username = 'entra_' . substr(hash('sha256', $id), 0, 12);
            }
            $fullName = trim((string)($u['displayName'] ?? ''));
            if ($fullName === '') {
                $fullName = $username;
            }

            $groups = [];
            if (!empty($userGroups[$id])) {
                $groups = array_values(array_unique($userGroups[$id]));
            } elseif (is_array($u['groups'] ?? null)) {
                $groups = array_values(array_map('strval', $u['groups']));
            }

            $out[] = [
                'external_id' => $id,
                'username' => substr($username, 0, 50),
                'email' => substr($email, 0, 120),
                'full_name' => mb_substr($fullName, 0, 100),
                'enabled' => !array_key_exists('accountEnabled', $u) || (bool)$u['accountEnabled'],
                'extension' => self::extractExtension($u[$extAttr] ?? null),
                'groups' => $groups,
            ];
        }

        return $out;
    }

    public static function extractExtension(mixed $raw): string
    {
        $candidates = is_array($raw) ? $raw : [$raw];
        foreach ($candidates as $val) {
            if (!is_scalar($val)) {
                continue;
            }
            $trimmed = trim((string)$val);
            if (preg_match('/^\d{3,6}$/', $trimmed)) {
                return $trimmed;
            }
        }
        return '';
    }

    private function requestAccessToken(array $config, string $secret): string
    {
        $tenantId = self::validateTenantId((string)($config['tenant_id'] ?? ''));
        $clientId = trim((string)($config['client_id'] ?? ''));
        if ($clientId === '' || $secret === '') {
            throw new InvalidArgumentException('Entra tenant_id, client_id, and client_secret are required.');
        }

        $tokenUrl = self::assertAllowedUrl(
            'https://' . self::TOKEN_HOST . '/' . rawurlencode($tenantId) . '/oauth2/v2.0/token',
            [self::TOKEN_HOST]
        );

        $body = http_build_query([
            'client_id' => $clientId,
            'client_secret' => $secret,
            'scope' => 'https://graph.microsoft.com/.default',
            'grant_type' => 'client_credentials',
        ]);

        $resp = $this->httpRequest('POST', $tokenUrl, [
            'Content-Type: application/x-www-form-urlencoded',
            'Accept: application/json',
        ], $body);

        if ($resp['code'] < 200 || $resp['code'] >= 300) {
            throw new RuntimeException('Entra OAuth2 token request failed (HTTP ' . $resp['code'] . ').');
        }
        $json = json_decode($resp['body'], true);
        $accessToken = is_array($json) ? (string)($json['access_token'] ?? '') : '';
        if ($accessToken === '') {
            throw new RuntimeException('Entra OAuth2 response did not contain an access_token.');
        }
        return $accessToken;
    }

    /**
     * @param list<string> $allowedHosts
     * @return array<string, mixed>
     */
    private function httpGetJson(string $url, string $token, array $allowedHosts): array
    {
        $safeUrl = self::assertAllowedUrl($url, $allowedHosts);
        $resp = $this->httpRequest('GET', $safeUrl, [
            'Authorization: Bearer ' . $token,
            'Accept: application/json',
        ], null);

        if ($resp['code'] < 200 || $resp['code'] >= 300) {
            throw new RuntimeException('Microsoft Graph request failed (HTTP ' . $resp['code'] . ').');
        }
        $json = json_decode($resp['body'], true);
        if (!is_array($json)) {
            throw new RuntimeException('Invalid JSON returned by Microsoft Graph.');
        }
        return $json;
    }

    /**
     * @param list<string> $headers
     * @return array{code: int, body: string}
     */
    private function httpRequest(string $method, string $url, array $headers, ?string $body): array
    {
        if ($this->httpClient !== null) {
            $res = ($this->httpClient)($method, $url, $headers, $body);
            return [
                'code' => (int)($res['code'] ?? 0),
                'body' => (string)($res['body'] ?? ''),
            ];
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize HTTP client.');
        }
        $raw = '';
        $maxBytes = 5 * 1024 * 1024;
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_PROXY => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => 'AiPBX-DirectorySync/1.0',
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$raw, $maxBytes): int {
                if (strlen($raw) + strlen($chunk) > $maxBytes) {
                    return 0;
                }
                $raw .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $ok = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        if ($ok === false) {
            throw new RuntimeException('HTTPS request failed: ' . ($err !== '' ? $err : 'unknown error'));
        }
        return ['code' => $code, 'body' => $raw];
    }
}
