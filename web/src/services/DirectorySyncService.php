<?php

declare(strict_types=1);

require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../secret_box.php';
require_once __DIR__ . '/../internal_numbers.php';
require_once __DIR__ . '/../sip_helper.php';
require_once __DIR__ . '/../audit_log.php';
require_once __DIR__ . '/directory/DirectoryProviderInterface.php';
require_once __DIR__ . '/directory/EntraDirectoryProvider.php';
require_once __DIR__ . '/directory/LdapDirectoryProvider.php';

/**
 * Enterprise Directory User Lifecycle Sync (Microsoft Entra ID & LDAP/Active Directory).
 * Provisions, updates, and soft-deactivates portal users while enforcing strict safety
 * invariants (device account protection, unmanaged local user isolation, last-active-admin
 * circuit breaker, deferred Asterisk sync via markPendingSync()).
 */
final class DirectorySyncService
{
    public const PROVIDERS = [
        'entra' => 'Microsoft Entra ID (Graph)',
        'ldap'  => 'LDAP / Active Directory',
    ];

    /** @return list<array<string, mixed>> */
    public static function allSources(): array
    {
        $rows = DBHelper::fetchAll(
            'SELECT s.*,
                    (SELECT COUNT(*) FROM sys_directory_links l WHERE l.source_id = s.id) AS linked_count
             FROM sys_directory_sources s
             ORDER BY s.name ASC, s.id ASC'
        );
        foreach ($rows as &$r) {
            $r = self::formatSourceRow($r);
        }
        return $rows;
    }

    /** @return array<string, mixed>|null */
    public static function findSource(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $row = DBHelper::fetchOne('SELECT * FROM sys_directory_sources WHERE id = ?', [$id]);
        return $row ? self::formatSourceRow($row) : null;
    }

    /** @return array<string, mixed> */
    private static function formatSourceRow(array $row): array
    {
        $cfg = json_decode((string)($row['config_json'] ?? '{}'), true);
        $row['config'] = is_array($cfg) ? $cfg : [];
        $enc = (string)($row['secret_encrypted'] ?? '');
        $plain = $enc !== '' ? SecretBox::decrypt($enc) : '';
        $row['has_secret'] = $enc !== '';
        $row['secret_masked'] = SecretBox::mask($plain);
        unset($row['secret_encrypted']);
        return $row;
    }

    /** @return list<string> */
    public static function validRoleKeys(): array
    {
        try {
            $keys = array_map('strval', DBHelper::fetchAll('SELECT role_key FROM sys_roles') ? array_column(DBHelper::fetchAll('SELECT role_key FROM sys_roles'), 'role_key') : []);
            return $keys !== [] ? $keys : ['user', 'admin', 'cc_agent', 'cc_manager', 'fax_user', 'read_only_admin'];
        } catch (\Throwable $e) {
            return ['user', 'admin', 'cc_agent', 'cc_manager', 'fax_user', 'read_only_admin'];
        }
    }

    /**
     * Parses `group=role` lines, JSON object, or associative array into `group => role`.
     *
     * @return array<string, string>
     */
    public static function parseGroupRoleMap(mixed $raw): array
    {
        if (is_array($raw)) {
            $out = [];
            foreach ($raw as $g => $r) {
                $gk = trim((string)$g);
                $rk = trim((string)$r);
                if ($gk !== '' && $rk !== '') {
                    $out[$gk] = $rk;
                }
            }
            return $out;
        }
        $str = trim((string)$raw);
        if ($str === '') {
            return [];
        }
        if (str_starts_with($str, '{')) {
            $decoded = json_decode($str, true);
            if (is_array($decoded)) {
                return self::parseGroupRoleMap($decoded);
            }
        }
        $out = [];
        foreach (preg_split('/\r?\n/', $str) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$g, $r] = explode('=', $line, 2);
            $gk = trim($g);
            $rk = trim($r);
            if ($gk !== '' && $rk !== '') {
                $out[$gk] = $rk;
            }
        }
        return $out;
    }

    public static function formatGroupRoleMap(array $map): string
    {
        $lines = [];
        foreach ($map as $g => $r) {
            $lines[] = $g . '=' . $r;
        }
        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $data
     * @return array{ok: bool, id?: int, errors: array<string, string>}
     */
    public static function saveSource(array $data, ?int $actorUserId = null): array
    {
        $errors = [];
        $id = !empty($data['id']) ? (int)$data['id'] : null;
        $existing = null;
        if ($id !== null) {
            $existing = DBHelper::fetchOne('SELECT * FROM sys_directory_sources WHERE id = ?', [$id]);
            if (!$existing) {
                return ['ok' => false, 'errors' => ['id' => t('directory_sync.err_not_found')]];
            }
        }

        $name = trim((string)($data['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            $errors['name'] = t('directory_sync.err_name');
        }

        $provider = strtolower(trim((string)($data['provider'] ?? 'entra')));
        if (!array_key_exists($provider, self::PROVIDERS)) {
            $errors['provider'] = t('directory_sync.err_provider');
        }

        $validRoles = self::validRoleKeys();
        $defaultRole = trim((string)($data['default_role'] ?? 'user'));
        if (!in_array($defaultRole, $validRoles, true)) {
            $errors['default_role'] = t('directory_sync.err_default_role');
        }

        $interval = (int)($data['interval_minutes'] ?? 60);
        if ($interval < 5 || $interval > 10080) {
            $errors['interval_minutes'] = t('directory_sync.err_interval');
        }

        $groupRoleMap = [];
        foreach (self::parseGroupRoleMap($data['group_role_map'] ?? '') as $group => $role) {
            if (!in_array($role, $validRoles, true)) {
                $errors['group_role_map'] = sprintf(t('directory_sync.err_mapped_role'), $role);
                break;
            }
            $groupRoleMap[$group] = $role;
        }

        $rawSecret = (string)($data['secret'] ?? '');
        $existingEnc = is_array($existing) ? (string)($existing['secret_encrypted'] ?? '') : '';
        $config = [];

        if ($provider === 'entra') {
            $tenantId = trim((string)($data['tenant_id'] ?? ''));
            $clientId = trim((string)($data['client_id'] ?? ''));
            $extAttr = trim((string)($data['extension_attribute'] ?? 'businessPhones'));
            try {
                EntraDirectoryProvider::validateTenantId($tenantId);
            } catch (\InvalidArgumentException) {
                $errors['tenant_id'] = t('directory_sync.err_entra_tenant');
            }
            if ($clientId === '' || !preg_match('/^[A-Za-z0-9._-]{3,128}$/', $clientId)) {
                $errors['client_id'] = t('directory_sync.err_entra_client_id');
            }
            if ($rawSecret === '' && $existingEnc === '') {
                $errors['secret'] = t('directory_sync.err_secret_required');
            }
            if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $extAttr)) {
                $extAttr = 'businessPhones';
            }
            $config = [
                'tenant_id' => $tenantId,
                'client_id' => $clientId,
                'extension_attribute' => $extAttr,
                'group_role_map' => $groupRoleMap,
            ];
        } else {
            $scheme = strtolower(trim((string)($data['ldap_scheme'] ?? $data['scheme'] ?? 'ldaps')));
            if (!in_array($scheme, ['ldaps', 'ldap'], true)) {
                $scheme = 'ldaps';
            }
            $host = trim((string)($data['ldap_host'] ?? $data['host'] ?? ''));
            $validLdapHost = str_starts_with($host, '[') && str_ends_with($host, ']')
                ? filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
                : preg_match('/^[A-Za-z0-9.-]{1,253}$/', $host) === 1;
            if (!$validLdapHost) {
                $errors['host'] = t('directory_sync.err_ldap_host');
            }
            $port = (int)($data['ldap_port'] ?? $data['port'] ?? ($scheme === 'ldaps' ? 636 : 389));
            if ($port < 1 || $port > 65535) {
                $errors['port'] = t('directory_sync.err_ldap_port');
            }
            $baseDn = trim((string)($data['base_dn'] ?? ''));
            if ($baseDn === '' || strlen($baseDn) > 512) {
                $errors['base_dn'] = t('directory_sync.err_ldap_base_dn');
            }
            $bindDn = trim((string)($data['bind_dn'] ?? ''));
            $userFilter = trim((string)($data['user_filter'] ?? '(&(objectCategory=person)(objectClass=user))'));
            if ($userFilter === '' || strlen($userFilter) > 512) {
                $userFilter = '(&(objectCategory=person)(objectClass=user))';
            }
            $config = [
                'scheme' => $scheme,
                'host' => $host,
                'port' => $port,
                'use_starttls' => $scheme === 'ldap' && !empty($data['use_starttls']),
                'verify_tls' => !array_key_exists('verify_tls', $data) || !empty($data['verify_tls']),
                'bind_dn' => $bindDn,
                'base_dn' => $baseDn,
                'user_filter' => $userFilter,
                'username_attr' => self::cleanAttr((string)($data['username_attr'] ?? 'sAMAccountName'), 'sAMAccountName'),
                'email_attr' => self::cleanAttr((string)($data['email_attr'] ?? 'mail'), 'mail'),
                'name_attr' => self::cleanAttr((string)($data['name_attr'] ?? 'displayName'), 'displayName'),
                'extension_attr' => self::cleanAttr((string)($data['extension_attr'] ?? 'ipPhone'), 'ipPhone'),
                'group_role_map' => $groupRoleMap,
            ];
        }

        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors];
        }

        $secretEnc = $existingEnc;
        if ($rawSecret !== '') {
            $secretEnc = SecretBox::encrypt($rawSecret);
        }

        $syncExt = !empty($data['sync_extensions']) ? 1 : 0;
        $deactivateMissing = !array_key_exists('deactivate_missing', $data) || !empty($data['deactivate_missing']) ? 1 : 0;
        $isActive = !array_key_exists('is_active', $data) || !empty($data['is_active']) ? 1 : 0;
        $configJson = (string)json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $db = getDB();
        if ($id !== null) {
            $stmt = $db->prepare(
                'UPDATE sys_directory_sources
                 SET name = ?, provider = ?, config_json = ?, secret_encrypted = ?,
                     default_role = ?, sync_extensions = ?, deactivate_missing = ?,
                     interval_minutes = ?, is_active = ?, updated_at = NOW()
                 WHERE id = ?'
            );
            $stmt->execute([
                $name, $provider, $configJson, $secretEnc !== '' ? $secretEnc : null,
                $defaultRole, $syncExt, $deactivateMissing, $interval, $isActive, $id,
            ]);
            writeAuditLog('directory_sync', 'directory_source', $id, $name, 'update', $actorUserId);
            return ['ok' => true, 'id' => $id, 'errors' => []];
        }

        $stmt = $db->prepare(
            'INSERT INTO sys_directory_sources
             (name, provider, config_json, secret_encrypted, default_role, sync_extensions,
              deactivate_missing, interval_minutes, is_active, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())'
        );
        $stmt->execute([
            $name, $provider, $configJson, $secretEnc !== '' ? $secretEnc : null,
            $defaultRole, $syncExt, $deactivateMissing, $interval, $isActive,
        ]);
        $newId = (int)$db->lastInsertId();
        writeAuditLog('directory_sync', 'directory_source', $newId, $name, 'create', $actorUserId);
        return ['ok' => true, 'id' => $newId, 'errors' => []];
    }

    private static function cleanAttr(string $raw, string $default): string
    {
        $val = trim($raw);
        return preg_match('/^[A-Za-z0-9._-]{1,64}$/', $val) ? $val : $default;
    }

    public static function deleteSource(int $id, ?int $actorUserId = null): bool
    {
        $row = self::findSource($id);
        if (!$row) {
            return false;
        }
        $stmt = getDB()->prepare('DELETE FROM sys_directory_sources WHERE id = ?');
        $stmt->execute([$id]);
        if ($stmt->rowCount() > 0) {
            writeAuditLog('directory_sync', 'directory_source', $id, (string)$row['name'], 'delete', $actorUserId);
            return true;
        }
        return false;
    }

    public static function toggleSource(int $id, bool $isActive, ?int $actorUserId = null): bool
    {
        $row = self::findSource($id);
        if (!$row) {
            return false;
        }
        $stmt = getDB()->prepare('UPDATE sys_directory_sources SET is_active = ?, updated_at = NOW() WHERE id = ?');
        $stmt->execute([$isActive ? 1 : 0, $id]);
        if ($stmt->rowCount() > 0) {
            writeAuditLog('directory_sync', 'directory_source', $id, (string)$row['name'] . ' (' . ($isActive ? 'on' : 'off') . ')', 'update', $actorUserId);
            return true;
        }
        return false;
    }

    /**
     * Tests connectivity for an existing or draft directory source without saving.
     *
     * @param array<string, mixed> $data
     * @return array{ok: bool, message: string, sample_count?: int}
     */
    public static function testSource(array $data): array
    {
        $id = !empty($data['id']) ? (int)$data['id'] : 0;
        $storedRow = $id > 0 ? DBHelper::fetchOne('SELECT * FROM sys_directory_sources WHERE id = ?', [$id]) : null;
        $storedCfg = is_array($storedRow) ? (json_decode((string)($storedRow['config_json'] ?? '{}'), true) ?: []) : [];

        $providerName = strtolower(trim((string)($data['provider'] ?? ($storedRow['provider'] ?? 'entra'))));
        if (!array_key_exists($providerName, self::PROVIDERS)) {
            return ['ok' => false, 'message' => t('directory_sync.err_provider')];
        }

        $secret = (string)($data['secret'] ?? '');

        if ($providerName === 'entra') {
            $config = [
                'tenant_id' => trim((string)($data['tenant_id'] ?? $storedCfg['tenant_id'] ?? '')),
                'client_id' => trim((string)($data['client_id'] ?? $storedCfg['client_id'] ?? '')),
                'extension_attribute' => trim((string)($data['extension_attribute'] ?? $storedCfg['extension_attribute'] ?? 'businessPhones')),
            ];
            $targetMatchesStored = is_array($storedRow)
                && strtolower((string) ($storedRow['provider'] ?? '')) === 'entra'
                && strtolower($config['tenant_id']) === strtolower((string) ($storedCfg['tenant_id'] ?? ''))
                && strtolower($config['client_id']) === strtolower((string) ($storedCfg['client_id'] ?? ''));
            if ($secret === '' && $targetMatchesStored && !empty($storedRow['secret_encrypted'])) {
                $secret = SecretBox::decrypt((string)$storedRow['secret_encrypted']);
            }
            $provider = new EntraDirectoryProvider();
        } else {
            $scheme = strtolower(trim((string)($data['ldap_scheme'] ?? $data['scheme'] ?? $storedCfg['scheme'] ?? 'ldaps')));
            $config = [
                'scheme' => $scheme,
                'host' => trim((string)($data['ldap_host'] ?? $data['host'] ?? $storedCfg['host'] ?? '')),
                'port' => (int)($data['ldap_port'] ?? $data['port'] ?? $storedCfg['port'] ?? ($scheme === 'ldaps' ? 636 : 389)),
                'use_starttls' => array_key_exists('ldap_host', $data) || array_key_exists('host', $data)
                    ? !empty($data['use_starttls'])
                    : !empty($storedCfg['use_starttls']),
                'verify_tls' => array_key_exists('ldap_host', $data) || array_key_exists('host', $data)
                    ? (!array_key_exists('verify_tls', $data) || !empty($data['verify_tls']))
                    : (!array_key_exists('verify_tls', $storedCfg) || !empty($storedCfg['verify_tls'])),
                'bind_dn' => trim((string)($data['bind_dn'] ?? $storedCfg['bind_dn'] ?? '')),
                'base_dn' => trim((string)($data['base_dn'] ?? $storedCfg['base_dn'] ?? '')),
                'user_filter' => trim((string)($data['user_filter'] ?? $storedCfg['user_filter'] ?? '(objectClass=person)')),
            ];
            $storedScheme = strtolower((string) ($storedCfg['scheme'] ?? 'ldaps'));
            $storedVerifyTls = !array_key_exists('verify_tls', $storedCfg) || !empty($storedCfg['verify_tls']);
            $targetMatchesStored = is_array($storedRow)
                && strtolower((string) ($storedRow['provider'] ?? '')) === 'ldap'
                && $scheme === $storedScheme
                && strtolower($config['host']) === strtolower((string) ($storedCfg['host'] ?? ''))
                && $config['port'] === (int) ($storedCfg['port'] ?? ($storedScheme === 'ldaps' ? 636 : 389))
                && (bool) $config['use_starttls'] === !empty($storedCfg['use_starttls'])
                && (bool) $config['verify_tls'] === $storedVerifyTls
                && $config['bind_dn'] === trim((string) ($storedCfg['bind_dn'] ?? ''));
            if ($secret === '' && $targetMatchesStored && !empty($storedRow['secret_encrypted'])) {
                $secret = SecretBox::decrypt((string)$storedRow['secret_encrypted']);
            }
            $provider = new LdapDirectoryProvider();
        }

        return $provider->testConnection($config, $secret);
    }

    /**
     * Pure synchronization planner: maps upstream users against local sys_users and
     * source links while enforcing every safety invariant.
     *
     * @param list<array<string, mixed>> $existingUsers
     * @param list<array<string, mixed>> $links
     * @param list<array<string, mixed>> $upstreamUsers
     * @param array<string, mixed> $options
     * @return array{
     *     create: list<array<string, mixed>>,
     *     update: list<array<string, mixed>>,
     *     deactivate: list<array<string, mixed>>,
     *     unchanged: list<array<string, mixed>>,
     *     skipped: list<array<string, mixed>>,
     *     warnings: list<array<string, mixed>>,
     *     counts: array<string, int>
     * }
     */
    public static function planSync(array $existingUsers, array $links, array $upstreamUsers, array $options = []): array
    {
        $defaultRole = (string)($options['default_role'] ?? 'user');
        $syncExtensions = !empty($options['sync_extensions']);
        $deactivateMissing = !array_key_exists('deactivate_missing', $options) || !empty($options['deactivate_missing']);
        $groupRoleMap = is_array($options['group_role_map'] ?? null) ? $options['group_role_map'] : [];
        $validRoles = is_array($options['valid_roles'] ?? null) ? array_map('strval', $options['valid_roles']) : null;
        // Users another directory source already manages: this source never adopts them. Two
        // directories (two AD domains, for example) can each have an "mrossi" who are different people.
        $otherSourceUserIds = [];
        foreach ((array)($options['other_source_user_ids'] ?? []) as $otherId) {
            $otherSourceUserIds[(int)$otherId] = true;
        }

        if ($validRoles !== null && !in_array($defaultRole, $validRoles, true)) {
            $defaultRole = 'user';
        }

        $usersById = [];
        $usersByUsername = [];
        $usersByEmail = [];
        $takenUsernames = [];
        $extensionOwners = [];
        $activeAdminIds = [];

        foreach ($existingUsers as $u) {
            $uid = (int)$u['id'];
            $usersById[$uid] = $u;
            $unameKey = strtolower((string)($u['username'] ?? ''));
            if ($unameKey !== '') {
                $usersByUsername[$unameKey] = $u;
                $takenUsernames[$unameKey] = true;
            }
            $emailKey = strtolower(trim((string)($u['email'] ?? '')));
            if ($emailKey !== '') {
                $usersByEmail[$emailKey][] = $u;
            }
            $ext = trim((string)($u['extension'] ?? ''));
            if ($ext !== '') {
                $extensionOwners[$ext] = $uid;
            }
            if (($u['role'] ?? '') === 'admin' && !empty($u['is_active']) && empty($u['is_device'])) {
                $activeAdminIds[$uid] = true;
            }
        }

        $linksByExtId = [];
        $linkedUserExtIds = [];
        foreach ($links as $l) {
            $extId = (string)($l['external_id'] ?? '');
            if ($extId !== '') {
                $linksByExtId[$extId] = $l;
                $linkedUserExtIds[(int)$l['user_id']] = $extId;
            }
        }

        // Case-insensitive group map lookup
        $normalizedGroupMap = [];
        foreach ($groupRoleMap as $g => $r) {
            $normalizedGroupMap[strtolower(trim((string)$g))] = (string)$r;
        }

        $resolveRole = static function (array $groups) use ($normalizedGroupMap, $defaultRole, $validRoles): string {
            foreach ($groups as $g) {
                $k = strtolower(trim((string)$g));
                if (isset($normalizedGroupMap[$k])) {
                    $candidate = $normalizedGroupMap[$k];
                    if ($validRoles === null || in_array($candidate, $validRoles, true)) {
                        return $candidate;
                    }
                }
            }
            return $defaultRole;
        };

        $create = [];
        $update = [];
        $deactivate = [];
        $unchanged = [];
        $skipped = [];
        $warnings = [];
        $seenExtIds = [];

        foreach ($upstreamUsers as $raw) {
            $extId = mb_substr(trim((string)($raw['external_id'] ?? '')), 0, 191);
            if ($extId === '' || isset($seenExtIds[$extId])) {
                $skipped[] = ['external_id' => $extId, 'reason' => $extId === '' ? 'missing_external_id' : 'duplicate_external_id'];
                continue;
            }
            $seenExtIds[$extId] = true;

            $username = preg_replace('/[^A-Za-z0-9._-]/', '', strtolower(trim((string)($raw['username'] ?? '')))) ?? '';
            $email = strtolower(trim((string)($raw['email'] ?? '')));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $email = '';
            }
            if ($username === '' && $email !== '') {
                $local = strstr($email, '@', true) ?: '';
                $username = preg_replace('/[^A-Za-z0-9._-]/', '', strtolower($local)) ?? '';
            }
            if ($username === '') {
                $skipped[] = ['external_id' => $extId, 'reason' => 'missing_username'];
                continue;
            }
            $username = substr($username, 0, 50);

            $fullName = trim((string)($raw['full_name'] ?? ''));
            if ($fullName === '') {
                $fullName = $username;
            }
            $fullName = mb_substr($fullName, 0, 100);
            $enabled = !array_key_exists('enabled', $raw) || !empty($raw['enabled']);
            $groups = is_array($raw['groups'] ?? null) ? array_values(array_map('strval', $raw['groups'])) : [];
            $targetRole = $resolveRole($groups);

            $upstreamExt = trim((string)($raw['extension'] ?? ''));
            if ($upstreamExt !== '' && !preg_match('/^\d{3,6}$/', $upstreamExt)) {
                $warnings[] = ['external_id' => $extId, 'username' => $username, 'code' => 'invalid_extension', 'detail' => $upstreamExt];
                $upstreamExt = '';
            }

            $link = $linksByExtId[$extId] ?? null;
            $matchedUser = null;

            if ($link !== null) {
                $matchedUser = $usersById[(int)$link['user_id']] ?? null;
            } else {
                // Attempt unambiguous match by email first, then username (excluding already linked users).
                if ($email !== '' && isset($usersByEmail[$email])) {
                    if (count($usersByEmail[$email]) > 1) {
                        $warnings[] = ['external_id' => $extId, 'username' => $username, 'code' => 'ambiguous_email', 'detail' => $email];
                        $skipped[] = ['external_id' => $extId, 'username' => $username, 'reason' => 'ambiguous_email'];
                        continue;
                    }
                    $candidate = $usersByEmail[$email][0];
                    if (isset($linkedUserExtIds[(int)$candidate['id']])) {
                        $skipped[] = ['external_id' => $extId, 'username' => $username, 'reason' => 'already_linked_other'];
                        continue;
                    }
                    if (isset($otherSourceUserIds[(int)$candidate['id']])) {
                        // The same address in another directory: most likely the same person with a
                        // second account. Neither directory may take the other's user over.
                        $skipped[] = ['external_id' => $extId, 'username' => $username, 'reason' => 'linked_other_source'];
                        $warnings[] = ['external_id' => $extId, 'username' => $username, 'code' => 'linked_other_source', 'detail' => $email];
                        continue;
                    }
                    $matchedUser = $candidate;
                } elseif (isset($usersByUsername[$username])) {
                    $candidate = $usersByUsername[$username];
                    if (isset($linkedUserExtIds[(int)$candidate['id']])) {
                        $skipped[] = ['external_id' => $extId, 'username' => $username, 'reason' => 'username_linked_other'];
                        continue;
                    }
                    // A user of another directory who only shares the name is someone else: this
                    // one gets a new account under a free name (mrossi_1) below.
                    if (!isset($otherSourceUserIds[(int)$candidate['id']])) {
                        $matchedUser = $candidate;
                    }
                }
            }

            // Invariant 1: Never touch device-only SIP accounts (sys_users.is_device = 1).
            if ($matchedUser !== null && !empty($matchedUser['is_device'])) {
                $skipped[] = [
                    'external_id' => $extId,
                    'user_id' => (int)$matchedUser['id'],
                    'username' => (string)$matchedUser['username'],
                    'reason' => 'device_account',
                ];
                $warnings[] = [
                    'external_id' => $extId,
                    'user_id' => (int)$matchedUser['id'],
                    'username' => (string)$matchedUser['username'],
                    'code' => 'device_account',
                ];
                continue;
            }

            // Invariant 1b: Never silently auto-link an unlinked local administrator account
            // by email or username match (prevents upstream takeover of local admin accounts).
            if ($link === null && $matchedUser !== null && (($matchedUser['role'] ?? '') === 'admin')) {
                $skipped[] = [
                    'external_id' => $extId,
                    'user_id' => (int)$matchedUser['id'],
                    'username' => (string)$matchedUser['username'],
                    'reason' => 'unlinked_admin_protected',
                ];
                $warnings[] = [
                    'external_id' => $extId,
                    'user_id' => (int)$matchedUser['id'],
                    'username' => (string)$matchedUser['username'],
                    'code' => 'unlinked_admin_protected',
                ];
                continue;
            }

            if ($matchedUser === null) {
                if (!$enabled) {
                    $skipped[] = ['external_id' => $extId, 'username' => $username, 'reason' => 'disabled_upstream'];
                    continue;
                }

                // Allocate unique username if taken by another local user
                $finalUsername = $username;
                $suffix = 0;
                while (isset($takenUsernames[$finalUsername])) {
                    $suffix++;
                    $finalUsername = substr($username, 0, 44) . '_' . $suffix;
                }
                $takenUsernames[$finalUsername] = true;

                $plannedExt = '';
                if ($syncExtensions && $upstreamExt !== '') {
                    if (isset($extensionOwners[$upstreamExt])) {
                        $warnings[] = ['external_id' => $extId, 'username' => $finalUsername, 'code' => 'extension_conflict', 'detail' => $upstreamExt];
                    } else {
                        $plannedExt = $upstreamExt;
                        $extensionOwners[$plannedExt] = -1;
                    }
                }

                $hash = self::computeSyncHash($finalUsername, $email, $fullName, $targetRole, true, $plannedExt);
                $create[] = [
                    'external_id' => $extId,
                    'username' => $finalUsername,
                    'email' => $email,
                    'full_name' => $fullName,
                    'role' => $targetRole,
                    'is_active' => 1,
                    'extension' => $plannedExt !== '' ? $plannedExt : null,
                    'synced_hash' => $hash,
                ];
                if ($targetRole === 'admin') {
                    // Newly provisioned active admin counts once created
                    $activeAdminIds['new:' . $extId] = true;
                }
                continue;
            }

            $userId = (int)$matchedUser['id'];
            $curActive = (int)($matchedUser['is_active'] ?? 0);
            $curRole = (string)($matchedUser['role'] ?? 'user');
            $curName = (string)($matchedUser['full_name'] ?? '');
            $curEmail = strtolower(trim((string)($matchedUser['email'] ?? '')));
            $curExt = trim((string)($matchedUser['extension'] ?? ''));

            $nextActive = $enabled ? 1 : 0;
            $nextRole = $targetRole;

            // Invariant 3: Last-active-admin circuit breaker (protect against both deactivation and role demotion).
            $isCurrentlyActiveAdmin = isset($activeAdminIds[$userId]);
            if ($isCurrentlyActiveAdmin && ($nextActive === 0 || $nextRole !== 'admin')) {
                if (count($activeAdminIds) <= 1) {
                    $warnings[] = [
                        'external_id' => $extId,
                        'user_id' => $userId,
                        'username' => (string)$matchedUser['username'],
                        'code' => 'last_admin_protected',
                    ];
                    $nextActive = 1;
                    $nextRole = 'admin';
                } else {
                    unset($activeAdminIds[$userId]);
                }
            } elseif (!$isCurrentlyActiveAdmin && $nextRole === 'admin' && $nextActive === 1) {
                $activeAdminIds[$userId] = true;
            }

            $nextExt = $curExt;
            if ($syncExtensions && $upstreamExt !== '' && $upstreamExt !== $curExt) {
                if (isset($extensionOwners[$upstreamExt]) && $extensionOwners[$upstreamExt] !== $userId) {
                    $warnings[] = [
                        'external_id' => $extId,
                        'user_id' => $userId,
                        'username' => (string)$matchedUser['username'],
                        'code' => 'extension_conflict',
                        'detail' => $upstreamExt,
                    ];
                } else {
                    if ($curExt !== '') {
                        unset($extensionOwners[$curExt]);
                    }
                    $nextExt = $upstreamExt;
                    $extensionOwners[$nextExt] = $userId;
                }
            }

            $hash = self::computeSyncHash(
                (string)$matchedUser['username'],
                $email !== '' ? $email : $curEmail,
                $fullName,
                $nextRole,
                $nextActive === 1,
                $nextExt
            );

            $needsUserUpdate = ($curName !== $fullName)
                || ($email !== '' && $curEmail !== $email)
                || ($curRole !== $nextRole)
                || ($curActive !== $nextActive)
                || ($syncExtensions && $nextExt !== $curExt);
            $needsLinkInsert = ($link === null);
            $needsLinkUpdate = ($link !== null)
                && (((string)($link['synced_hash'] ?? '') !== $hash) || ((int)($link['upstream_enabled'] ?? 1) !== ($enabled ? 1 : 0)));

            if (!$needsUserUpdate && !$needsLinkInsert && !$needsLinkUpdate) {
                $unchanged[] = [
                    'external_id' => $extId,
                    'link_id' => (int) $link['id'],
                    'user_id' => $userId,
                    'username' => (string)$matchedUser['username'],
                    'upstream_enabled' => $enabled ? 1 : 0,
                    'synced_hash' => $hash,
                ];
                continue;
            }

            $update[] = [
                'external_id' => $extId,
                'link_id' => $link !== null ? (int)$link['id'] : null,
                'user_id' => $userId,
                'username' => (string)$matchedUser['username'],
                'full_name' => $fullName,
                'email' => $email !== '' ? $email : $curEmail,
                'role' => $nextRole,
                'is_active' => $nextActive,
                'was_active' => $curActive === 1,
                'invalidate_sessions' => $curActive === 1 && $nextActive === 0,
                'extension' => $nextExt !== '' ? $nextExt : null,
                'old_extension' => $curExt !== '' ? $curExt : null,
                'extension_changed' => $syncExtensions && ($nextExt !== $curExt),
                'upstream_enabled' => $enabled ? 1 : 0,
                'synced_hash' => $hash,
            ];
        }

        // Invariant 2: Only linked users in sys_directory_links for this source can be deactivated when missing upstream.
        if ($deactivateMissing) {
            foreach ($links as $link) {
                $extId = (string)($link['external_id'] ?? '');
                if ($extId === '' || isset($seenExtIds[$extId])) {
                    continue;
                }
                $userId = (int)$link['user_id'];
                $user = $usersById[$userId] ?? null;
                if ($user === null || !empty($user['is_device'])) {
                    continue;
                }
                if (empty($user['is_active'])) {
                    $unchanged[] = [
                        'external_id' => $extId,
                        'link_id' => (int)$link['id'],
                        'user_id' => $userId,
                        'username' => (string)$user['username'],
                        'upstream_enabled' => 0,
                        'synced_hash' => (string)($link['synced_hash'] ?? ''),
                    ];
                    continue;
                }
                if (isset($activeAdminIds[$userId])) {
                    if (count($activeAdminIds) <= 1) {
                        $warnings[] = [
                            'external_id' => $extId,
                            'user_id' => $userId,
                            'username' => (string)$user['username'],
                            'code' => 'last_admin_protected',
                        ];
                        continue;
                    }
                    unset($activeAdminIds[$userId]);
                }

                $deactivate[] = [
                    'external_id' => $extId,
                    'link_id' => (int)$link['id'],
                    'user_id' => $userId,
                    'username' => (string)$user['username'],
                    'extension' => trim((string)($user['extension'] ?? '')) ?: null,
                ];
            }
        }

        return [
            'create' => $create,
            'update' => $update,
            'deactivate' => $deactivate,
            'unchanged' => $unchanged,
            'skipped' => $skipped,
            'warnings' => $warnings,
            'counts' => [
                'upstream' => count($upstreamUsers),
                'create' => count($create),
                'update' => count($update),
                'deactivate' => count($deactivate),
                'unchanged' => count($unchanged),
                'skipped' => count($skipped),
                'warnings' => count($warnings),
            ],
        ];
    }

    private static function computeSyncHash(string $username, string $email, string $fullName, string $role, bool $enabled, string $extension): string
    {
        return hash('sha256', (string)json_encode([
            'username' => $username,
            'email' => $email,
            'full_name' => $fullName,
            'role' => $role,
            'enabled' => $enabled,
            'extension' => $extension,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Executes directory sync (or dry-run preview) for one source.
     *
     * @return array<string, mixed>
     */
    public static function runSync(int $sourceId, bool $dryRun = false, ?DirectoryProviderInterface $providerOverride = null, ?int $actorUserId = null): array
    {
        $rawSource = DBHelper::fetchOne('SELECT * FROM sys_directory_sources WHERE id = ?', [$sourceId]);
        if (!$rawSource) {
            throw new RuntimeException(t('directory_sync.err_not_found'));
        }

        $config = json_decode((string)($rawSource['config_json'] ?? '{}'), true);
        if (!is_array($config)) {
            $config = [];
        }
        $secret = !empty($rawSource['secret_encrypted']) ? SecretBox::decrypt((string)$rawSource['secret_encrypted']) : '';

        $provider = $providerOverride ?? match ((string)$rawSource['provider']) {
            'entra' => new EntraDirectoryProvider(),
            'ldap' => new LdapDirectoryProvider(),
            default => throw new RuntimeException('Unsupported directory provider.'),
        };

        $db = getDB();
        $syncLock = null;
        if (!$dryRun) {
            $syncLock = 'aipbx_dirsync_' . substr(hash('sha256', (string) DB_NAME . ':' . $sourceId), 0, 24);
            $lkStmt = $db->prepare('SELECT GET_LOCK(?, 5)');
            $lkStmt->execute([$syncLock]);
            if ((int) $lkStmt->fetchColumn() !== 1) {
                return ['ok' => false, 'dry_run' => false, 'error' => 'Directory sync is already running for this source.'];
            }
        }

        try {
        try {
            $upstreamUsers = $provider->fetchUsers($config, $secret);
        } catch (\Throwable $e) {
            if (!$dryRun) {
                $db->prepare('UPDATE sys_directory_sources SET last_sync_at = NOW(), last_sync_status = ?, last_sync_summary = ? WHERE id = ?')
                    ->execute(['error', (string)json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE), $sourceId]);
            }
            return ['ok' => false, 'dry_run' => $dryRun, 'error' => $e->getMessage()];
        }

        $existingUsers = $db->query('SELECT id, username, email, full_name, role, extension, is_active, is_device FROM sys_users ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
        $linkStmt = $db->prepare('SELECT * FROM sys_directory_links WHERE source_id = ?');
        $linkStmt->execute([$sourceId]);
        $links = $linkStmt->fetchAll(PDO::FETCH_ASSOC);
        $otherStmt = $db->prepare('SELECT DISTINCT user_id FROM sys_directory_links WHERE source_id <> ?');
        $otherStmt->execute([$sourceId]);
        $otherSourceUserIds = array_map('intval', $otherStmt->fetchAll(PDO::FETCH_COLUMN));

        $plan = self::planSync($existingUsers, $links, $upstreamUsers, [
            'default_role' => (string)$rawSource['default_role'],
            'sync_extensions' => !empty($rawSource['sync_extensions']),
            'deactivate_missing' => !empty($rawSource['deactivate_missing']),
            'group_role_map' => is_array($config['group_role_map'] ?? null) ? $config['group_role_map'] : [],
            'valid_roles' => self::validRoleKeys(),
            'other_source_user_ids' => $otherSourceUserIds,
        ]);

        if ($dryRun) {
            return [
                'ok' => true,
                'dry_run' => true,
                'plan' => $plan,
                'counts' => $plan['counts'],
            ];
        }

        $applied = ['created' => 0, 'updated' => 0, 'deactivated' => 0, 'unchanged' => 0, 'warnings' => $plan['warnings']];
        $dirtyExtensions = false;

        $insertUserStmt = $db->prepare(
            'INSERT INTO sys_users (username, password_hash, sip_password, full_name, email, role, extension, cid_internal, is_active, is_device, must_reset_password, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, NOW())'
        );
        $insertLinkStmt = $db->prepare(
            'INSERT INTO sys_directory_links (source_id, external_id, user_id, upstream_enabled, last_seen_at, synced_hash)
             VALUES (?, ?, ?, ?, NOW(), ?)
             ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), upstream_enabled = VALUES(upstream_enabled), last_seen_at = NOW(), synced_hash = VALUES(synced_hash)'
        );
        $touchLinkStmt = $db->prepare('UPDATE sys_directory_links SET upstream_enabled = ?, last_seen_at = NOW(), synced_hash = ? WHERE id = ?');

        foreach ($plan['create'] as $item) {
            $ext = $item['extension'];
            if ($ext !== null && $ext !== '') {
                try {
                    internalNumberValidate((string)$ext, 'user', 0);
                } catch (\Throwable $e) {
                    $applied['warnings'][] = ['external_id' => $item['external_id'], 'username' => $item['username'], 'code' => 'extension_conflict', 'detail' => $e->getMessage()];
                    $ext = null;
                }
            } else {
                $ext = null;
            }
            $sipPass = SIPHelper::generateStrongSIPPassword();
            $passHash = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);

            $insertUserStmt->execute([
                $item['username'],
                $passHash,
                $sipPass,
                $item['full_name'],
                $item['email'],
                $item['role'],
                $ext,
                $ext ?? '',
                1,
            ]);
            $newUserId = (int)$db->lastInsertId();
            $finalHash = self::computeSyncHash($item['username'], $item['email'], $item['full_name'], $item['role'], true, (string)($ext ?? ''));
            $insertLinkStmt->execute([$sourceId, $item['external_id'], $newUserId, 1, $finalHash]);

            if ($ext !== null) {
                SIPHelper::syncExtensionToSIP($ext, $item['full_name'], $sipPass);
                markPendingSync('extensions', 'extension', $ext, "Extension: {$ext} ({$item['full_name']})", 'create', $actorUserId);
                markPendingSync('general_dialplan', 'extension', $ext, "Extension dialplan: {$ext}", 'update', $actorUserId);
                $dirtyExtensions = true;
            }
            writeAuditLog('directory_sync', 'user_account', $newUserId, "Directory provision: {$item['username']} ({$item['role']})", 'create', $actorUserId);
            $applied['created']++;
        }

        foreach ($plan['update'] as $item) {
            $userId = (int)$item['user_id'];
            $cur = DBHelper::fetchOne('SELECT id, is_device, is_active, role, extension, sip_password FROM sys_users WHERE id = ?', [$userId]);
            if (!$cur || !empty($cur['is_device'])) {
                continue;
            }
            $nextActive = (int)$item['is_active'];
            $nextRole = (string)$item['role'];
            $curIsAdmin = ($cur['role'] === 'admin')
                || (DBHelper::fetchColumn("SELECT 1 FROM sys_user_roles WHERE user_id = ? AND role_key = 'admin' LIMIT 1", [$userId]) !== false);
            if ($curIsAdmin && !empty($cur['is_active']) && ($nextActive === 0 || $nextRole !== 'admin')) {
                $others = function_exists('countOtherActiveAdmins')
                    ? countOtherActiveAdmins($userId)
                    : (int) DBHelper::fetchColumn(
                        "SELECT COUNT(DISTINCT u.id) FROM sys_users u
                         LEFT JOIN sys_user_roles r ON r.user_id = u.id
                         WHERE u.is_active = 1 AND COALESCE(u.is_device, 0) = 0 AND u.id != ?
                           AND (u.role = 'admin' OR r.role_key = 'admin')",
                        [$userId]
                    );
                if ($others < 1) {
                    $applied['warnings'][] = ['external_id' => $item['external_id'], 'user_id' => $userId, 'code' => 'last_admin_protected'];
                    $nextActive = 1;
                    $nextRole = 'admin';
                }
            }

            $nextExt = $cur['extension'] !== '' ? $cur['extension'] : null;
            if (!empty($item['extension_changed']) && $item['extension'] !== null) {
                try {
                    internalNumberValidate((string)$item['extension'], 'user', $userId);
                    $nextExt = (string)$item['extension'];
                } catch (\Throwable $e) {
                    $applied['warnings'][] = ['external_id' => $item['external_id'], 'user_id' => $userId, 'code' => 'extension_conflict', 'detail' => $e->getMessage()];
                }
            }

            $wasActive = (int)$cur['is_active'] === 1;
            $deactivateNow = $wasActive && $nextActive === 0;
            $roleChanged = ((string) $cur['role'] !== $nextRole);
            $bumpEpoch = $deactivateNow || $roleChanged;
            $upd = $db->prepare(
                'UPDATE sys_users
                 SET full_name = ?, email = ?, role = ?, extension = ?, is_active = ?' . ($bumpEpoch ? ', token_epoch = token_epoch + 1' : '') . '
                 WHERE id = ? AND is_device = 0'
            );
            $upd->execute([$item['full_name'], $item['email'], $nextRole, $nextExt, $nextActive, $userId]);
            if ($roleChanged) {
                try {
                    $db->prepare('DELETE FROM sys_user_roles WHERE user_id = ?')->execute([$userId]);
                    $db->prepare('INSERT IGNORE INTO sys_user_roles (user_id, role_key) VALUES (?, ?)')->execute([$userId, $nextRole]);
                } catch (\Throwable $ignore) {
                }
            }

            $oldExt = trim((string)($cur['extension'] ?? ''));
            if ($oldExt !== '' && $oldExt !== (string)$nextExt) {
                SIPHelper::deleteSettings($oldExt);
                markPendingSync('extensions', 'extension', $oldExt, "Extension: {$oldExt} (directory moved)", 'delete', $actorUserId);
                markPendingSync('general_dialplan', 'extension', $oldExt, "Extension dialplan: {$oldExt}", 'update', $actorUserId);
                $dirtyExtensions = true;
            }
            if ($nextExt !== null && $nextExt !== '' && ($nextExt !== $oldExt || $wasActive !== ($nextActive === 1))) {
                $sipPass = trim((string)($cur['sip_password'] ?? ''));
                if ($sipPass === '') {
                    $sipPass = SIPHelper::generateStrongSIPPassword();
                    $db->prepare('UPDATE sys_users SET sip_password = ? WHERE id = ?')->execute([$sipPass, $userId]);
                }
                SIPHelper::syncExtensionToSIP($nextExt, $item['full_name'], $sipPass);
                markPendingSync('extensions', 'extension', $nextExt, "Extension: {$nextExt} ({$item['full_name']})", 'update', $actorUserId);
                markPendingSync('general_dialplan', 'extension', $nextExt, "Extension dialplan: {$nextExt}", 'update', $actorUserId);
                $dirtyExtensions = true;
            }

            $finalHash = self::computeSyncHash($item['username'], $item['email'], $item['full_name'], $nextRole, $nextActive === 1, (string)($nextExt ?? ''));
            if (!empty($item['link_id'])) {
                $touchLinkStmt->execute([(int)$item['upstream_enabled'], $finalHash, (int)$item['link_id']]);
            } else {
                $insertLinkStmt->execute([$sourceId, $item['external_id'], $userId, (int)$item['upstream_enabled'], $finalHash]);
            }

            writeAuditLog('directory_sync', 'user_account', $userId, "Directory update: {$item['username']} ({$nextRole}, active={$nextActive})", $deactivateNow ? 'deactivate' : 'update', $actorUserId);
            if ($deactivateNow) {
                $applied['deactivated']++;
            } else {
                $applied['updated']++;
            }
        }

        foreach ($plan['deactivate'] as $item) {
            $userId = (int)$item['user_id'];
            $cur = DBHelper::fetchOne('SELECT id, is_device, is_active, role, extension FROM sys_users WHERE id = ?', [$userId]);
            if (!$cur || !empty($cur['is_device']) || empty($cur['is_active'])) {
                continue;
            }
            $curIsAdmin = ($cur['role'] === 'admin')
                || (DBHelper::fetchColumn("SELECT 1 FROM sys_user_roles WHERE user_id = ? AND role_key = 'admin' LIMIT 1", [$userId]) !== false);
            if ($curIsAdmin) {
                $others = function_exists('countOtherActiveAdmins')
                    ? countOtherActiveAdmins($userId)
                    : (int) DBHelper::fetchColumn(
                        "SELECT COUNT(DISTINCT u.id) FROM sys_users u
                         LEFT JOIN sys_user_roles r ON r.user_id = u.id
                         WHERE u.is_active = 1 AND COALESCE(u.is_device, 0) = 0 AND u.id != ?
                           AND (u.role = 'admin' OR r.role_key = 'admin')",
                        [$userId]
                    );
                if ($others < 1) {
                    $applied['warnings'][] = ['external_id' => $item['external_id'], 'user_id' => $userId, 'code' => 'last_admin_protected'];
                    continue;
                }
            }
            $db->prepare('UPDATE sys_users SET is_active = 0, token_epoch = token_epoch + 1 WHERE id = ? AND is_device = 0')->execute([$userId]);
            $db->prepare('UPDATE sys_directory_links SET upstream_enabled = 0 WHERE id = ?')->execute([(int)$item['link_id']]);

            $ext = trim((string)($cur['extension'] ?? ''));
            if ($ext !== '') {
                markPendingSync('extensions', 'extension', $ext, "Extension: {$ext} (directory deactivated)", 'update', $actorUserId);
                markPendingSync('general_dialplan', 'extension', $ext, "Extension dialplan: {$ext}", 'update', $actorUserId);
                $dirtyExtensions = true;
            }
            writeAuditLog('directory_sync', 'user_account', $userId, "Directory soft-deactivate: {$item['username']}", 'deactivate', $actorUserId);
            $applied['deactivated']++;
        }

        foreach ($plan['unchanged'] as $item) {
            if (!empty($item['link_id'])) {
                $touchLinkStmt->execute([(int)$item['upstream_enabled'], (string)$item['synced_hash'], (int)$item['link_id']]);
            }
            $applied['unchanged']++;
        }

        $status = $applied['warnings'] !== [] ? 'partial' : 'ok';
        $summary = [
            'upstream' => $plan['counts']['upstream'],
            'created' => $applied['created'],
            'updated' => $applied['updated'],
            'deactivated' => $applied['deactivated'],
            'unchanged' => $applied['unchanged'],
            'skipped' => $plan['counts']['skipped'],
            'warnings' => count($applied['warnings']),
            'dirty_extensions' => $dirtyExtensions,
        ];

        $db->prepare('UPDATE sys_directory_sources SET last_sync_at = NOW(), last_sync_status = ?, last_sync_summary = ? WHERE id = ?')
            ->execute([$status, (string)json_encode($summary, JSON_UNESCAPED_UNICODE), $sourceId]);
        if ($dirtyExtensions) {
            try {
                if (is_file(__DIR__ . '/PhoneProvisionService.php')) {
                    require_once __DIR__ . '/PhoneProvisionService.php';
                    PhoneProvisionService::exportTftpQuietly();
                }
            } catch (\Throwable $e) {
            }
        }
        writeAuditLog('directory_sync', 'directory_source', $sourceId, (string)$rawSource['name'], 'sync', $actorUserId);

        return [
            'ok' => true,
            'dry_run' => false,
            'status' => $status,
            'summary' => $summary,
            'warnings' => $applied['warnings'],
        ];
        } finally {
            if ($syncLock !== null) {
                try {
                    $db->prepare('DO RELEASE_LOCK(?)')->execute([$syncLock]);
                } catch (\Throwable $ignore) {
                }
            }
        }
    }

    /**
     * Runs due active sources (used by cron CLI runner).
     *
     * @return list<array<string, mixed>>
     */
    public static function runDue(bool $force = false, ?int $onlySourceId = null, bool $dryRun = false): array
    {
        $db = getDB();
        if ($onlySourceId !== null && $onlySourceId > 0) {
            $rows = DBHelper::fetchAll('SELECT * FROM sys_directory_sources WHERE id = ?', [$onlySourceId]);
        } else {
            $rows = DBHelper::fetchAll('SELECT * FROM sys_directory_sources WHERE is_active = 1 ORDER BY id ASC');
        }

        $results = [];
        $now = time();
        foreach ($rows as $row) {
            if (!$force && $onlySourceId === null && !empty($row['last_sync_at'])) {
                $last = strtotime((string)$row['last_sync_at']);
                $interval = max(5, (int)($row['interval_minutes'] ?? 60)) * 60;
                if ($last !== false && ($now - $last) < $interval) {
                    continue;
                }
            }
            $res = self::runSync((int)$row['id'], $dryRun);
            $res['source_id'] = (int)$row['id'];
            $res['source_name'] = (string)$row['name'];
            $results[] = $res;
        }
        return $results;
    }
}
