<?php
/**
 * Desk phone provisioning (roadmap item 9): the phone list, waiting phones,
 * CSV import, per-user key layouts, the provisioning settings, and the
 * answer to a phone's configuration request (/provision/…).
 *
 * Security model:
 *  - /provision/<token>/<file>: the random per-phone token is the secret.
 *  - /provision/<file> (MAC-based names, for DHCP option 66 / zero touch):
 *    answered only when the allowed networks setting is filled and the
 *    phone's address is inside it; an unknown MAC lands in "waiting phones".
 *  - With allowed networks set, token URLs are refused outside them too.
 *  - Per-IP rate limit; every request is logged (file and result, never a
 *    password) in pbx_phone_fetch_log.
 */

require_once dirname(__DIR__) . '/helpers.php';
require_once dirname(__DIR__) . '/sip_helper.php';
require_once dirname(__DIR__) . '/asterisk_helper.php';
require_once dirname(__DIR__) . '/audit_log.php';
require_once dirname(__DIR__) . '/secret_box.php';
require_once dirname(__DIR__) . '/pending_sync.php';
require_once dirname(__DIR__) . '/core/ProxyTrust.php';
require_once __DIR__ . '/CodecPriority.php';
require_once __DIR__ . '/phones/PhoneTemplates.php';
require_once __DIR__ . '/phones/PhoneKeyAndTftpHelper.php';
require_once __DIR__ . '/phones/CiscoFirmware.php';
require_once __DIR__ . '/PhoneFirmwareService.php';
require_once __DIR__ . '/PortRegistry.php';

class PhoneProvisionService
{
    public const KEY_TYPES = ['blf', 'speeddial', 'park', 'dnd', 'line'];

    /** Feature codes written to the phone (see SyncFeatureCodes). */
    public const VOICEMAIL_CODE = '*97';
    public const PICKUP_PREFIX = '*21';

    public const CODECS = ['opus', 'g722', 'pcma', 'pcmu', 'g729'];

    /** sys_settings keys and their defaults. */
    public const SETTINGS = [
        'provision_transport' => 'udp',
        'provision_srtp' => '0',
        'provision_codecs' => 'g722,pcma,pcmu',
        'provision_ntp' => 'pool.ntp.org',
        'provision_timezone' => '',
        'provision_language' => 'en',
        // Keep the display lit (PhoneTemplate::alwaysOnDisplay); '0' = the phone's own timer.
        'provision_display_always_on' => '0',
        'provision_phonebook' => '0',
        'provision_allowed_networks' => '',
        'provision_allow_http' => '0',
        // Opt-in hardening (Phone regions → settings): when '1', refuse tokenless /provision/<file>
        // MAC requests. A phone that has used its own URL is refused by MAC name in any case.
        'provision_require_token' => '0',
        'provision_rate_limit' => '60',
        // Addresses written to the phones; empty = the installation's domain.
        // On phone networks without DNS (or without internet) an IP is needed.
        'provision_sip_server' => '',
        'provision_sip_proxy' => '',
        'provision_base_url' => '',
        // Where phones send their log (syslog, UDP 514); IPv4, empty = none.
        'provision_syslog' => '',
        // Also write each phone's files into the TFTP/FTP folder (exportTftp).
        'provision_tftp_export' => '0',
        // Firmware load written to the Cisco CallManager-series phones
        // (loadInformation, without the .loads extension, e.g. SIP42.9-4-2SR3-1S).
        // Empty: the element is left out and the phone keeps the load it runs,
        // which is the only safe default — the load is per model and per build.
        'provision_cisco_load' => '',
        // Per model: one `model=load` line per Cisco 7900 model (e.g.
        // cisco-cm-7962g=SIP42.9-4-2SR3-1S). This is what the automatic switch
        // reads: a model named here is pointed at its SIP load when it is
        // provisioned, and the load's files are checked first (PhoneFirmwareService).
        'provision_cisco_loads' => '',
    ];

    /** Rows kept in the fetch log. */
    private const LOG_KEEP_DAYS = 90;

    // ------------------------------------------------------------ settings

    /**
     * Provisioning codecs in the priority order configured under
     * PBX Settings -> Desk Phone / Classic SIP Codecs (pjsip_wired_codecs).
     *
     * @return list<string>
     */
    public static function orderedCodecs(): array
    {
        return CodecPriority::provisioningOrder();
    }

    public static function settings(): array
    {
        $out = [];
        foreach (self::SETTINGS as $key => $default) {
            $out[$key] = (string) getSystemSetting($key, $default);
        }
        $storedCodecs = trim((string) getSystemSetting('provision_codecs', ''));
        $ordered = $storedCodecs !== ''
            ? CodecPriority::orderProvisioningSelection($storedCodecs)
            : CodecPriority::defaultProvisioningCodecs();
        $out['provision_codecs'] = implode(',', $ordered !== [] ? $ordered : CodecPriority::defaultProvisioningCodecs());
        if ($out['provision_timezone'] === '') {
            $out['provision_timezone'] = date_default_timezone_get();
        }
        return $out;
    }

    /**
     * The addresses desk phones are told and the networks they may come from.
     * They are edited on Network → Network settings (roadmap 13) together with
     * the server's own addresses; the provisioning form keeps the rest.
     */
    public const ADDRESS_KEYS = ['provision_sip_server', 'provision_sip_proxy', 'provision_base_url',
        'provision_syslog', 'provision_ntp', 'provision_allowed_networks', 'provision_allow_http'];

    /** @return array<string, string> the address settings (ADDRESS_KEYS) */
    public static function addressSettings(): array
    {
        $all = self::settings();
        return array_intersect_key($all, array_flip(self::ADDRESS_KEYS));
    }

    /** Checks and stores the address settings, then refreshes the phone files. */
    public static function saveAddressSettings(array $data): void
    {
        $v = self::validateAddresses($data);
        if (array_key_exists('provision_transport', $data)) {
            $tr = trim((string) $data['provision_transport']);
            $v['provision_transport'] = PortRegistry::isValidSipChoice($tr) ? $tr : 'udp';
        }
        $sipServerBefore = (string) getSystemSetting('provision_sip_server', '');
        $stmt = getDB()->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        foreach ($v as $k => $val) {
            $stmt->execute([$k, $val]);
        }
        resetSystemSettingsCache();
        writeAuditLog('phones', 'settings', 0, 'Addresses for desk phones', 'update', $_SESSION['user_id'] ?? null);
        if (strtolower($v['provision_sip_server']) !== strtolower($sipServerBefore)) {
            // Phones send it in From:, and Asterisk knows an extension by the names in its identify list.
            markPendingSync('extensions', 'phone_provision', 0, 'SIP server: ' . $v['provision_sip_server'], 'update', $_SESSION['user_id'] ?? null);
        }
        self::exportTftpQuietly();
    }

    /** @return array<string, string> the address settings of $data, checked */
    private static function validateAddresses(array $data): array
    {
        $ntp = trim((string) ($data['provision_ntp'] ?? ''));
        if ($ntp === '' || str_contains($ntp, '..') || !preg_match('/^[A-Za-z0-9.-]{1,255}$/D', $ntp)) {
            throw new \Exception(t('phones.err_ntp'));
        }
        $networks = self::parseNetworks((string) ($data['provision_allowed_networks'] ?? ''), $bad);
        if ($bad !== []) {
            throw new \Exception(sprintf(t('phones.err_networks'), implode(', ', $bad)));
        }
        $allowHttp = array_key_exists('provision_allow_http', $data)
            ? PBXHelper::boolFlag($data, 'provision_allow_http')
            : (int) getSystemSetting('provision_allow_http', '0');
        if ($allowHttp && $networks === []) {
            throw new \Exception(t('phones.err_http_networks'));
        }
        $host = function (string $key, string $err) use ($data): string {
            $v = trim((string) ($data[$key] ?? ''));
            if ($v !== '' && (str_contains($v, '..') || !preg_match('/^[A-Za-z0-9]([A-Za-z0-9.-]{0,253}[A-Za-z0-9])?$/D', $v))) {
                throw new \Exception(t($err));
            }
            return $v;
        };
        $sipServer = $host('provision_sip_server', 'phones.err_sip_server');
        $sipProxy = $host('provision_sip_proxy', 'phones.err_sip_proxy');
        $syslog = trim((string) ($data['provision_syslog'] ?? ''));
        if ($syslog !== '' && filter_var($syslog, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new \Exception(t('phones.err_syslog'));
        }
        $baseUrl = rtrim(trim((string) ($data['provision_base_url'] ?? '')), '/');
        if ($baseUrl !== '' && (str_contains($baseUrl, '..') || !preg_match('~^(https?://)?[A-Za-z0-9]([A-Za-z0-9.-]{0,253}[A-Za-z0-9])?(:[0-9]{1,5})?$~iD', $baseUrl))) {
            throw new \Exception(t('phones.err_base_url'));
        }
        return [
            'provision_sip_server' => $sipServer,
            'provision_sip_proxy' => $sipProxy,
            'provision_base_url' => $baseUrl,
            'provision_syslog' => $syslog,
            'provision_ntp' => $ntp,
            'provision_allowed_networks' => implode("\n", $networks),
            'provision_allow_http' => (string) $allowHttp,
        ];
    }

    public static function saveSettings(array $data): array
    {
        // The address fields moved to Network settings: a form without them keeps the stored values.
        $data += self::addressSettings();
        // Same for the Cisco load: a page that does not send it (an older form, or
        // another caller) must not wipe a value somebody set on purpose.
        $data += [
            'provision_cisco_load' => (string) getSystemSetting('provision_cisco_load', ''),
            'provision_require_token' => (string) getSystemSetting('provision_require_token', '0'),
            PhoneFirmwareService::SETTING => (string) getSystemSetting(PhoneFirmwareService::SETTING, ''),
        ];
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function () use ($data) {
            $rawTransport = trim((string) ($data['provision_transport'] ?? ''));
            $transport = PortRegistry::isValidSipChoice($rawTransport) ? $rawTransport : 'udp';
            $srtp = (string) max(0, min(2, (int) ($data['provision_srtp'] ?? 0)));
            // Ordered by PBX Settings -> Desk Phone / Classic SIP codec priority.
            $codecs = CodecPriority::orderProvisioningSelection((array) ($data['provision_codecs'] ?? []));
            if (empty($codecs)) {
                throw new \Exception(t('phones.err_codecs'));
            }
            $addr = self::validateAddresses($data);
            $tz = (string) ($data['provision_timezone'] ?? '');
            if (!in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
                throw new \Exception(t('phones.err_timezone'));
            }
            $lang = (string) ($data['provision_language'] ?? 'en');
            if (!isset(UI_LANGUAGES[$lang])) {
                $lang = 'en';
            }
            $rate = max(5, min(1000, (int) ($data['provision_rate_limit'] ?? 60)));
            // A firmware load name: a file name, never a path or a URL.
            $ciscoLoad = trim((string) ($data['provision_cisco_load'] ?? ''));
            if ($ciscoLoad !== '' && !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,39}$/D', $ciscoLoad)) {
                throw new \Exception(t('phones.err_cisco_load'));
            }
            $ciscoLoads = PhoneFirmwareService::parseLoads((string) ($data[PhoneFirmwareService::SETTING] ?? ''), $badLoads);
            if ($badLoads !== []) {
                throw new \Exception(sprintf(t('phones.err_cisco_loads'), implode(', ', array_slice($badLoads, 0, 3))));
            }
            $values = [
                'provision_cisco_load' => $ciscoLoad,
                PhoneFirmwareService::SETTING => implode("\n", array_map(
                    static fn (string $model, string $load): string => $model . '=' . $load,
                    array_keys($ciscoLoads),
                    array_values($ciscoLoads)
                )),
                'provision_transport' => $transport,
                'provision_srtp' => $srtp,
                'provision_codecs' => implode(',', $codecs),
                'provision_timezone' => $tz,
                'provision_language' => $lang,
                'provision_display_always_on' => (string) PBXHelper::boolFlag($data, 'provision_display_always_on'),
                'provision_phonebook' => (string) PBXHelper::boolFlag($data, 'provision_phonebook'),
                'provision_rate_limit' => (string) $rate,
                'provision_require_token' => (string) PBXHelper::boolFlag($data, 'provision_require_token'),
                'provision_tftp_export' => !empty($data['provision_tftp_export']) ? '1' : '0',
            ] + $addr;
            $stmt = getDB()->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
            foreach ($values as $k => $v) {
                $stmt->execute([$k, $v]);
            }
            resetSystemSettingsCache();
            writeAuditLog('phones', 'settings', 0, 'Provisioning settings', 'update', $_SESSION['user_id'] ?? null);
            PhoneFirmwareService::armAllQuietly();
            self::exportTftpQuietly();
            return t('phones.settings_saved');
        });
    }

    /**
     * Allowed networks from a text (one CIDR or address per line, or comma
     * separated). Invalid entries are returned in $bad.
     *
     * @return string[]
     */
    public static function parseNetworks(string $text, ?array &$bad = null): array
    {
        $bad = [];
        $out = [];
        foreach (preg_split('/[\s,]+/', trim($text)) ?: [] as $entry) {
            if ($entry === '') {
                continue;
            }
            if (self::validCidr($entry)) {
                $out[] = $entry;
            } else {
                $bad[] = $entry;
            }
        }
        return array_values(array_unique($out));
    }

    private static function validCidr(string $cidr): bool
    {
        [$ip, $bits] = array_pad(explode('/', $cidr, 2), 2, null);
        $packed = @inet_pton((string) $ip);
        if ($packed === false) {
            return false;
        }
        if ($bits === null) {
            return true;
        }
        return ctype_digit($bits) && (int) $bits <= strlen($packed) * 8;
    }

    /** Is $ip inside one of $networks (IPv4 and IPv6 CIDRs or single addresses)? */
    public static function ipInNetworks(string $ip, array $networks): bool
    {
        if (@inet_pton($ip) === false) {
            return false;
        }
        foreach ($networks as $cidr) {
            if (ProxyTrust::ipInCidr($ip, (string) $cidr)) {
                return true;
            }
        }
        return false;
    }

    // -------------------------------------------------------------- phones

    public static function listPhones(): array
    {
        $db = getDB();
        $phones = $db->query(
            "SELECT p.*, u.full_name, u.extension, u.is_active AS primary_is_active
             FROM pbx_phones p LEFT JOIN sys_users u ON u.id = p.user_id
             ORDER BY u.extension IS NULL, u.extension, p.mac"
        )->fetchAll(PDO::FETCH_ASSOC);
        if ($phones === []) {
            return [];
        }
        $extraByPhone = [];
        $idsByPhone = [];
        $inactiveByPhone = [];
        $inactiveTag = function_exists('t') ? (string) t('common.inactive') : 'Inactive';
        $rows = $db->query(
            "SELECT pa.phone_id, pa.slot, pa.user_id, u.extension, u.full_name, u.is_active
             FROM pbx_phone_accounts pa
             JOIN sys_users u ON u.id = pa.user_id
             WHERE u.extension_type = 'sip' AND u.extension IS NOT NULL AND u.extension != ''
             ORDER BY pa.phone_id, pa.slot"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $pid = (int) $r['phone_id'];
            $uid = (int) $r['user_id'];
            $idsByPhone[$pid][] = $uid;
            if ((int) $r['is_active'] === 1) {
                $extraByPhone[$pid][] = [
                    'slot' => (int) $r['slot'],
                    'user_id' => $uid,
                    'extension' => (string) $r['extension'],
                    'full_name' => (string) $r['full_name'],
                ];
            } else {
                $inactiveByPhone[$pid][(string) $uid] = (string) $r['extension'] . ' — ' . (string) $r['full_name'] . ' (' . $inactiveTag . ')';
            }
        }
        foreach ($phones as &$p) {
            $pid = (int) $p['id'];
            $p['extra_user_ids'] = $idsByPhone[$pid] ?? [];
            $p['extra_accounts'] = $extraByPhone[$pid] ?? [];
            $inactive = $inactiveByPhone[$pid] ?? [];
            if (!empty($p['user_id']) && isset($p['primary_is_active']) && (int) $p['primary_is_active'] !== 1 && $p['extension'] !== null) {
                $inactive[(string) (int) $p['user_id']] = (string) $p['extension'] . ' — ' . (string) $p['full_name'] . ' (' . $inactiveTag . ')';
            }
            $p['inactive_users'] = $inactive;
        }
        unset($p);
        return $phones;
    }

    public static function getPhone(int $id): ?array
    {
        $stmt = getDB()->prepare('SELECT * FROM pbx_phones WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function listWaiting(): array
    {
        return getDB()->query('SELECT * FROM pbx_phones_waiting ORDER BY last_seen_at DESC')->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Users a phone can be assigned to: active SIP extensions. */
    public static function assignableUsers(): array
    {
        return getDB()->query(
            "SELECT id, full_name, extension FROM sys_users
             WHERE is_active = 1 AND extension_type = 'sip' AND extension IS NOT NULL AND extension != ''
             ORDER BY extension + 0, extension"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Offer the portal's HTTPS URL as an alternative to a configured phone or region address.
     */
    public static function httpsProvisioningUrl(array $phone): ?string
    {
        $portal = portalBaseUrl();
        if (strcasecmp(rtrim($portal, '/'), self::baseUrl($phone)) === 0) {
            return null;
        }
        return rtrim($portal, '/') . '/provision/' . $phone['token'] . '/';
    }

    public static function provisioningUrl(array $phone): string
    {
        return self::baseUrl($phone) . '/provision/' . $phone['token'] . '/';
    }

    public static function savePhone(array $data): array
    {
        return PBXHelper::handleAction($data['csrf_token'] ?? '', function () use ($data) {
            $model = (string) ($data['model'] ?? '');
            // The phone's own settings are checked before anything is saved.
            $own = array_key_exists('extra_settings', $data)
                ? PhoneModelSettingsService::checkPhoneText((string) $data['extra_settings'], $model)
                : null;
            $primaryUserId = (int) ($data['user_id'] ?? 0);
            $hasExtraField = !empty($data['has_extra_accounts']) || array_key_exists('extra_user_ids', $data);
            $extraUserIds = [];
            if ($hasExtraField) {
                $rawExtra = is_array($data['extra_user_ids'] ?? null) ? $data['extra_user_ids'] : [];
                foreach ($rawExtra as $rawUid) {
                    $uid = (int) $rawUid;
                    if ($uid > 0) {
                        $extraUserIds[] = $uid;
                    }
                }
                $extraUserIds = array_values(array_unique($extraUserIds));
                if ($primaryUserId <= 0 && $extraUserIds !== []) {
                    $primaryUserId = (int) array_shift($extraUserIds);
                }
                $extraUserIds = array_values(array_filter($extraUserIds, static fn(int $uid): bool => $uid !== $primaryUserId));
                self::validateExtraAccounts($model, $primaryUserId > 0 ? $primaryUserId : null, $extraUserIds);
            }
            $id = self::upsertPhone(
                (int) ($data['id'] ?? 0),
                (string) ($data['mac'] ?? ''),
                $model,
                $primaryUserId,
                (string) ($data['notes'] ?? ''),
                isset($data['region_id']) ? (int) $data['region_id'] : null
            );
            if ($own !== null) {
                getDB()->prepare('UPDATE pbx_phones SET extra_settings = ? WHERE id = ?')->execute([$own === '' ? null : $own, $id]);
            }
            if ($hasExtraField) {
                self::writePhoneAccounts($id, $primaryUserId > 0 ? $primaryUserId : null, $extraUserIds);
            }
            self::exportTftpQuietly();
            return sprintf(t('phones.saved'), PhoneModels::formatMac((string) self::getPhone($id)['mac']));
        });
    }

    /**
     * Creates or updates a phone (by id, or by MAC when $id is 0 and the MAC
     * is known) and returns its id. A new phone gets its token and web admin
     * password here; a MAC that was waiting leaves the waiting list. Without a region, a new phone
     * goes in the default one and an existing phone stays where it is.
     */
    public static function upsertPhone(int $id, string $rawMac, string $model, int $userId, string $notes = '', ?int $regionId = null, bool $createOnly = false): int
    {
        require_once __DIR__ . '/PhoneRegionService.php';
        if ($regionId !== null && !PhoneRegionService::exists($regionId)) {
            throw new \Exception(t('phones.region_err_missing'));
        }
        $mac = PhoneModels::normalizeMac($rawMac);
        if ($mac === '') {
            throw new \Exception(t('phones.err_mac'));
        }
        if (PhoneModels::get($model) === null) {
            throw new \Exception(t('phones.err_model'));
        }
        $userId = $userId > 0 ? $userId : null;
        if ($userId !== null && !self::isAssignableUser($userId)) {
            throw new \Exception(t('phones.err_user'));
        }
        $notes = mb_substr(trim($notes), 0, 255);

        $db = getDB();
        $byMac = $db->prepare('SELECT id FROM pbx_phones WHERE mac = ?');
        $byMac->execute([$mac]);
        $existing = (int) ($byMac->fetchColumn() ?: 0);
        if ($createOnly && $existing > 0) {
            throw new \Exception(t('phones.err_mac_taken'));
        }
        if ($id > 0 && $existing > 0 && $existing !== $id) {
            throw new \Exception(t('phones.err_mac_taken'));
        }
        $id = $id ?: $existing;
        $before = null;

        if ($id > 0) {
            $before = self::getPhone($id);
            if ($before === null) {
                throw new \Exception(t('phones.err_not_found'));
            }
            $db->prepare('UPDATE pbx_phones SET mac = ?, model = ?, user_id = ?, notes = ?, region_id = COALESCE(?, region_id) WHERE id = ?')
                ->execute([$mac, $model, $userId, $notes, $regionId, $id]);
            $action = 'update';
        } else {
            $db->prepare('INSERT INTO pbx_phones (mac, model, user_id, token, admin_password, notes, region_id) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$mac, $model, $userId, self::newToken(), SecretBox::encrypt(self::newPassword()), $notes, $regionId ?? (PhoneRegionService::defaultId() ?: null)]);
            $id = (int) $db->lastInsertId();
            $action = 'create';
        }
        $db->prepare('DELETE FROM pbx_phones_waiting WHERE mac = ?')->execute([$mac]);
        self::trimPhoneAccountsToModel($id, $model, $userId);
        writeAuditLog('phones', 'phone', $id, PhoneModels::formatMac($mac), $action, $_SESSION['user_id'] ?? null);
        // Models whose SIP AOR needs single-contact enforcement (e.g. NEC DT820/DT830)
        // affect pjsip_endpoints.conf whenever they are assigned, reassigned, or switched.
        $affectsSipAor = PhoneModels::requiresSingleSipContact($model)
            || ($before !== null && PhoneModels::requiresSingleSipContact((string) $before['model']));
        if ($affectsSipAor && ($userId !== null || ($before !== null && !empty($before['user_id'])))) {
            markPendingSync('extensions', 'phone_provision', $id, PhoneModels::formatMac($mac), $action, $_SESSION['user_id'] ?? null);
        }
        // The SIP firmware switch travels with provisioning: a Cisco 7900 that
        // is added through any path (the automatic pool, the Approve button, the
        // form, the CSV import) is pointed at its model's SIP load here, and the
        // outcome is recorded even when the firmware itself is missing.
        PhoneFirmwareService::armQuietly($id);
        return $id;
    }

    private static function isAssignableUser(int $userId): bool
    {
        $stmt = getDB()->prepare("SELECT 1 FROM sys_users WHERE id = ? AND extension_type = 'sip' AND extension IS NOT NULL AND extension != ''");
        $stmt->execute([$userId]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Validates secondary account user IDs (slots 2..N) against the model's SIP account capacity.
     *
     * @param list<int> $extraUserIds
     */
    public static function validateExtraAccounts(string $model, ?int $primaryUserId, array $extraUserIds): void
    {
        if ($extraUserIds === []) {
            return;
        }
        if (PhoneModels::get($model) === null) {
            throw new \Exception(t('phones.err_model'));
        }
        $maxAccounts = PhoneModels::accountCount($model);
        if ($primaryUserId === null || count($extraUserIds) + 1 > $maxAccounts) {
            $label = PhoneModels::get($model)['label'] ?? $model;
            throw new \Exception(sprintf(t('phones.err_too_many_accounts'), $label, $maxAccounts));
        }
        foreach ($extraUserIds as $uid) {
            if ($uid <= 0 || !self::isAssignableUser($uid)) {
                throw new \Exception(t('phones.err_user'));
            }
        }
    }

    /**
     * Atomically replaces secondary accounts (slots 2..N) for a phone in `pbx_phone_accounts`.
     *
     * @param list<int> $extraUserIds
     */
    public static function writePhoneAccounts(int $phoneId, ?int $primaryUserId, array $extraUserIds): void
    {
        $db = getDB();
        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            $db->prepare('DELETE FROM pbx_phone_accounts WHERE phone_id = ?')->execute([$phoneId]);
            if ($primaryUserId !== null && $extraUserIds !== []) {
                $ins = $db->prepare('INSERT INTO pbx_phone_accounts (phone_id, slot, user_id) VALUES (?, ?, ?)');
                $slot = 2;
                $seen = [$primaryUserId => true];
                foreach ($extraUserIds as $uid) {
                    $uid = (int) $uid;
                    if ($uid <= 0 || isset($seen[$uid])) {
                        continue;
                    }
                    $seen[$uid] = true;
                    $ins->execute([$phoneId, $slot++, $uid]);
                }
            }
            if ($ownTx) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx) {
                try {
                    $db->rollBack();
                } catch (\Throwable $ignored) {
                }
            }
            throw $e;
        }
    }

    /**
     * Ensures stored secondary accounts never duplicate the primary user or exceed the model's capacity.
     */
    private static function trimPhoneAccountsToModel(int $phoneId, string $model, ?int $primaryUserId): void
    {
        if ($phoneId <= 0) {
            return;
        }
        $db = getDB();
        $maxExtra = $primaryUserId === null ? 0 : max(0, PhoneModels::accountCount($model) - 1);
        if ($maxExtra === 0) {
            $db->prepare('DELETE FROM pbx_phone_accounts WHERE phone_id = ?')->execute([$phoneId]);
            return;
        }
        $st = $db->prepare('SELECT user_id FROM pbx_phone_accounts WHERE phone_id = ? ORDER BY slot, id');
        $st->execute([$phoneId]);
        $current = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if ($current === []) {
            return;
        }
        $filtered = [];
        foreach ($current as $uid) {
            if ($uid > 0 && $uid !== $primaryUserId && !in_array($uid, $filtered, true)) {
                $filtered[] = $uid;
                if (count($filtered) >= $maxExtra) {
                    break;
                }
            }
        }
        if ($filtered !== $current) {
            self::writePhoneAccounts($phoneId, $primaryUserId, $filtered);
        }
    }

    /**
     * Ordered user IDs assigned to secondary account slots (2..N) on a phone.
     *
     * @return list<int>
     */
    public static function getPhoneAccountUserIds(int $phoneId): array
    {
        if ($phoneId <= 0) {
            return [];
        }
        $st = getDB()->prepare('SELECT user_id FROM pbx_phone_accounts WHERE phone_id = ? ORDER BY slot, id');
        $st->execute([$phoneId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Active secondary SIP accounts (slots 2..N) explicitly assigned to a phone/DECT base.
     *
     * @return list<array{id: int, extension: string, full_name: string, sip_password: string, slot: int}>
     */
    public static function getPhoneAccounts(int $phoneId): array
    {
        if ($phoneId <= 0) {
             return [];
        }
        $st = getDB()->prepare(
            "SELECT u.id, u.extension, u.full_name, u.sip_password, pa.slot
             FROM pbx_phone_accounts pa
             JOIN sys_users u ON u.id = pa.user_id
             WHERE pa.phone_id = ? AND u.is_active = 1 AND COALESCE(u.extension_type, 'sip') = 'sip'
               AND u.extension IS NOT NULL AND u.extension != ''
             ORDER BY pa.slot, pa.id"
        );
        $st->execute([$phoneId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function deletePhone(int $id, string $csrf): array
    {
        return PBXHelper::handleAction($csrf, function () use ($id) {
            $phone = self::getPhone($id);
            if ($phone === null) {
                throw new \Exception(t('phones.err_not_found'));
            }
            getDB()->prepare('DELETE FROM pbx_phones WHERE id = ?')->execute([$id]);
            writeAuditLog('phones', 'phone', $id, PhoneModels::formatMac($phone['mac']), 'delete', $_SESSION['user_id'] ?? null);
            if (PhoneModels::requiresSingleSipContact((string) $phone['model']) && !empty($phone['user_id'])) {
                markPendingSync('extensions', 'phone_provision', $id, PhoneModels::formatMac($phone['mac']), 'delete', $_SESSION['user_id'] ?? null);
            }
            self::exportTftpQuietly();
            return t('phones.deleted');
        });
    }

    /** A new URL for the phone (the old one stops working at once). */
    public static function regenerateToken(int $id, string $csrf): array
    {
        return PBXHelper::handleAction($csrf, function () use ($id) {
            $phone = self::getPhone($id);
            if ($phone === null) {
                throw new \Exception(t('phones.err_not_found'));
            }
            // A new URL: until the phone uses it, its MAC file name works again.
            getDB()->prepare('UPDATE pbx_phones SET token = ?, token_used_at = NULL WHERE id = ?')->execute([self::newToken(), $id]);
            writeAuditLog('phones', 'phone', $id, PhoneModels::formatMac($phone['mac']), 'new_url', $_SESSION['user_id'] ?? null);
            return t('phones.url_regenerated');
        });
    }

    public static function assignWaiting(int $waitingId, string $model, int $userId, string $csrf): array
    {
        return PBXHelper::handleAction($csrf, function () use ($waitingId, $model, $userId) {
            $stmt = getDB()->prepare('SELECT mac FROM pbx_phones_waiting WHERE id = ?');
            $stmt->execute([$waitingId]);
            $mac = $stmt->fetchColumn();
            if ($mac === false) {
                throw new \Exception(t('phones.err_not_found'));
            }
            self::upsertPhone(0, (string) $mac, $model, $userId);
            self::exportTftpQuietly();
            return sprintf(t('phones.saved'), PhoneModels::formatMac((string) $mac));
        });
    }

    public static function deleteWaiting(int $waitingId, string $csrf): array
    {
        return PBXHelper::handleAction($csrf, function () use ($waitingId) {
            $db = getDB();
            $mac = $db->prepare('SELECT mac FROM pbx_phones_waiting WHERE id = ?');
            $mac->execute([$waitingId]);
            $label = ($m = $mac->fetchColumn()) ? PhoneModels::formatMac((string) $m) : "#{$waitingId}";
            $db->prepare('DELETE FROM pbx_phones_waiting WHERE id = ?')->execute([$waitingId]);
            writeAuditLog('phones', 'phone_waiting', $waitingId, $label, 'delete', $_SESSION['user_id'] ?? null);
            return t('phones.waiting_removed');
        });
    }

    /**
     * CSV import: one phone per line as "mac,model,extension" (a header line
     * is skipped; ; and tab work as separators too). Model is the catalog
     * key (yealink-t46u) or the name on the page (Yealink T46U). A known MAC
     * is updated.
     *
     * @return array{added: int, updated: int, errors: string[]}
     */
    public static function importCsv(string $csv): array
    {
        $added = 0;
        $updated = 0;
        $errors = [];
        $lines = preg_split('/\r\n|\r|\n/', $csv) ?: [];
        foreach ($lines as $i => $line) {
            $lineNo = $i + 1;
            if (trim($line) === '') {
                continue;
            }
            $cols = array_map('trim', str_getcsv($line, self::csvSeparator($line), '"', ''));
            if ($i === 0 && PhoneModels::normalizeMac($cols[0]) === '' && stripos($line, 'mac') !== false) {
                continue; // header
            }
            [$rawMac, $rawModel] = array_pad($cols, 2, '');
            $extCols = array_slice($cols, 2);
            try {
                $mac = PhoneModels::normalizeMac((string) $rawMac);
                if ($mac === '') {
                    throw new \Exception(t('phones.err_mac'));
                }
                $model = self::modelFromText((string) $rawModel);
                if ($model === '') {
                    throw new \Exception(t('phones.err_model'));
                }
                $resolvedIds = self::resolveCsvExtensionUserIds($extCols);
                $userId = $resolvedIds[0] ?? 0;
                $extraIds = array_slice($resolvedIds, 1);
                self::validateExtraAccounts($model, $userId > 0 ? $userId : null, $extraIds);
                $known = getDB()->prepare('SELECT 1 FROM pbx_phones WHERE mac = ?');
                $known->execute([$mac]);
                $isUpdate = (bool) $known->fetchColumn();
                $phoneId = self::upsertPhone(0, $mac, $model, $userId);
                self::writePhoneAccounts($phoneId, $userId > 0 ? $userId : null, $extraIds);
                $isUpdate ? $updated++ : $added++;
            } catch (\Exception $e) {
                $errors[] = sprintf(t('phones.import_line_error'), $lineNo, $e->getMessage());
            }
        }
        return ['added' => $added, 'updated' => $updated, 'errors' => $errors];
    }

    /** Controller wrapper of importCsv(): one notice for the page. */
    public static function importCsvAction(string $csv, string $csrf): array
    {
        if (!verifyCSRFToken($csrf)) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }
        if (trim($csv) === '') {
            return ['success' => false, 'error' => t('phones.err_csv_empty')];
        }
        $r = self::importCsv($csv);
        if ($r['added'] + $r['updated'] > 0) {
            self::exportTftpQuietly();   // TFTP/FTP phones get their files now, not at the next cron run
        }
        $msg = sprintf(t('phones.import_done'), $r['added'], $r['updated']);
        if ($r['errors'] !== []) {
            return ['success' => false, 'error' => $msg . ' ' . implode(' ', array_slice($r['errors'], 0, 10))];
        }
        return ['success' => true, 'message' => $msg];
    }

    /**
     * Resolves one or more extensions from CSV columns 3..N (supports single extension,
     * `+`/`|`/` ` separated lists like `1001+1002+1003`, numeric ranges like `1001-1020`,
     * or additional CSV columns) into unique `sys_users.id` values in order.
     *
     * @param list<string> $extCols
     * @return list<int>
     */
    private static function resolveCsvExtensionUserIds(array $extCols): array
    {
        $db = getDB();
        $userIds = [];
        $exactStmt = null;
        $rangeStmt = null;
        foreach ($extCols as $col) {
            $col = trim((string) $col);
            if ($col === '') {
                continue;
            }
            foreach (preg_split('/[\s+|]+/', $col) ?: [] as $token) {
                $token = trim($token);
                if ($token === '') {
                    continue;
                }
                if (preg_match('/^(\d{1,10})-(\d{1,10})$/D', $token, $m) === 1
                    && (int) $m[1] <= (int) $m[2]
                    && ((int) $m[2] - (int) $m[1]) <= 500
                ) {
                    $rangeStmt ??= $db->prepare(
                        "SELECT id FROM sys_users
                         WHERE extension_type = 'sip' AND is_active = 1
                           AND extension REGEXP '^[0-9]+$'
                           AND CAST(extension AS UNSIGNED) BETWEEN ? AND ?
                         ORDER BY CAST(extension AS UNSIGNED), id"
                    );
                    $rangeStmt->execute([(int) $m[1], (int) $m[2]]);
                    $found = array_map('intval', $rangeStmt->fetchAll(PDO::FETCH_COLUMN));
                    if ($found === []) {
                        throw new \Exception(sprintf(t('phones.err_extension'), $token));
                    }
                    foreach ($found as $uid) {
                        if (!in_array($uid, $userIds, true)) {
                            $userIds[] = $uid;
                        }
                    }
                    continue;
                }
                $exactStmt ??= $db->prepare("SELECT id FROM sys_users WHERE extension = ? AND extension_type = 'sip'");
                $exactStmt->execute([$token]);
                $uid = (int) ($exactStmt->fetchColumn() ?: 0);
                if ($uid === 0) {
                    throw new \Exception(sprintf(t('phones.err_extension'), $token));
                }
                if (!in_array($uid, $userIds, true)) {
                    $userIds[] = $uid;
                }
            }
        }
        return $userIds;
    }

    private static function csvSeparator(string $line): string
    {
        foreach ([',', ';', "\t"] as $sep) {
            if (str_contains($line, $sep)) {
                return $sep;
            }
        }
        return ',';
    }

    /** Catalog key from "yealink-t46u", "Yealink T46U" or "T46U" ('' when unknown or ambiguous). */
    public static function modelFromText(string $text): string
    {
        $norm = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $text));
        $norm = (string) preg_replace('/^(cp\d{4}[a-z]{0,3}3pcc)k9$/', '$1', $norm);
        if ($norm === '') {
            return '';
        }
        $hits = [];
        foreach (PhoneModels::MODELS as $key => $m) {
            $keyNorm = str_replace('-', '', $key);
            $labelNorm = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $m['label']));
            $vendorPrefix = $m['vendor'] . '-';
            $shortKey = str_starts_with($key, $vendorPrefix)
                ? substr($key, strlen($vendorPrefix))
                : substr($key, (int) strpos($key, '-') + 1);
            $short = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $shortKey));
            if ($norm === $keyNorm || $norm === $labelNorm || $norm === $short) {
                $hits[] = $key;
            } elseif ($m['vendor'] === 'cisco-mpp' && $norm === 'cp' . $short . '3pcc') {
                // Cisco's part number as on the box: CP-8841-3PCC(-K9).
                $hits[] = $key;
            }
        }
        if (count($hits) > 1) {
            // A bare Cisco number (8861) is the same hardware under two firmwares: it keeps meaning
            // the CallManager entry it always did; "MPP"/"3PCC" in the text picks Multiplatform.
            $mpp = (bool) preg_match('/mpp|3pcc/', $norm);
            $hits = array_values(array_filter($hits, static fn(string $k): bool
                => (PhoneModels::vendorOf($k) === 'cisco-mpp') === $mpp));
        }
        return count($hits) === 1 ? $hits[0] : '';
    }

    /** Re-provision (and optionally reboot) through a SIP NOTIFY to the phone's endpoint. */
    public static function resync(int $id, bool $reboot, string $csrf): array
    {
        return PBXHelper::handleAction($csrf, function () use ($id, $reboot) {
            $cmd = self::notifyCommand($id, $reboot);
            $res = AsteriskHelper::execCLI($cmd);
            if (empty($res['success'])) {
                throw new \Exception(trim((string) $res['output']));
            }
            $phone = self::getPhone($id);
            writeAuditLog('phones', 'phone', $id, PhoneModels::formatMac((string) ($phone['mac'] ?? '')), $reboot ? 'reboot' : 'resync', $_SESSION['user_id'] ?? null);
            return $reboot ? t('phones.reboot_sent') : t('phones.resync_sent');
        });
    }

    /** The Asterisk CLI command of resync() (split out for the tests). */
    public static function notifyCommand(int $id, bool $reboot): string
    {
        $phone = self::getPhone($id);
        if ($phone === null) {
            throw new \Exception(t('phones.err_not_found'));
        }
        $user = $phone['user_id'] ? self::userRow((int) $phone['user_id']) : null;
        if ($user === null) {
            throw new \Exception(t('phones.err_unassigned'));
        }
        $tpl = PhoneTemplates::forModel($phone['model']);
        if ($tpl === null) {
            throw new \Exception(t('phones.err_model'));
        }
        $option = $reboot ? $tpl->notifyReboot() : $tpl->notifyResync();
        if ($option === '') {
            throw new \Exception(t('phones.err_reboot_unsupported'));
        }
        $ext = preg_replace('/[^0-9]/', '', (string) $user['extension']);
        return "pjsip send notify {$option} endpoint {$ext}-sip";
    }

    // ---------------------------------------------------------- key layout

    public static function getKeys(int $userId): array
    {
        return PhoneKeyAndTftpHelper::getKeys($userId);
    }

    /** The model of the user's (first) phone, '' when they have none. */
    public static function userPhoneModel(int $userId): string
    {
        $stmt = getDB()->prepare('SELECT model FROM pbx_phones WHERE user_id = ? ORDER BY id LIMIT 1');
        $stmt->execute([$userId]);
        return (string) ($stmt->fetchColumn() ?: '');
    }

    /**
     * Replaces a user's key layout. $keys: list of [page, position, type,
     * target, label]; rows with an empty type are dropped.
     */
    public static function saveKeys(int $userId, array $keys, string $csrf): array
    {
        return PhoneKeyAndTftpHelper::saveKeys($userId, $keys, $csrf, [self::class, 'userRow']);
    }

    /** Copies $fromUser's layout to every user in $toUsers (their own layout is replaced). */
    public static function copyKeys(int $fromUser, array $toUsers, string $csrf): array
    {
        return PhoneKeyAndTftpHelper::copyKeys($fromUser, $toUsers, $csrf, [self::class, 'userRow']);
    }

    /** @return list<array{page: int, position: int, type: string, target: string, label: string}> */
    public static function validateKeys(array $keys): array
    {
        return PhoneKeyAndTftpHelper::validateKeys($keys);
    }

    // ------------------------------------------------------ TFTP / FTP folder

    /**
     * Writes the configuration files of every assigned phone into the TFTP/FTP
     * folder (Network services), for phones that fetch their files over TFTP
     * or FTP (NEC).
     *
     * @return array{written: int, removed: int, files: int}
     */
    public static function exportTftp(?string $dir = null): array
    {
        return PhoneKeyAndTftpHelper::exportTftp($dir, [self::class, 'userRow']);
    }

    /**
     * Every form a password can take in a phone file, longest first, so the
     * preview hides each.
     *
     * @param list<string> $passwords
     * @return list<string>
     */
    public static function secretForms(array $passwords): array
    {
        return PhoneKeyAndTftpHelper::secretForms($passwords);
    }

    /** exportTftp() after a change on the page; a failure must not fail the change. */
    public static function exportTftpQuietly(): void
    {
        try {
            self::exportTftp();
        } catch (\Throwable $e) {
            error_log('phones: TFTP folder not updated: ' . $e->getMessage());
        }
    }

    // ------------------------------------------------------ phone requests

    /**
     * Answers one configuration request.
     *
     * @param string|null $token null for a MAC-based request (/provision/<file>)
     * @return array{status: int, body: string, type: string, result: string}
     */
    public static function handleRequest(?string $token, string $file, string $ip, string $userAgent, bool $https = true): array
    {
        $settings = self::settings();
        $networks = self::parseNetworks($settings['provision_allowed_networks']);
        $ua = mb_substr((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $userAgent), 0, 255);
        $rawFile = $file;
        $file = mb_substr((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $file), 0, 120);
        $db = getDB();
        $lockName = 'aipbx_prov_rl_' . substr(hash('sha256', $ip), 0, 32);
        $locked = false;
        try {
            $lockStmt = $db->prepare('SELECT GET_LOCK(?, 2)');
            $lockStmt->execute([$lockName]);
            $locked = ((int) $lockStmt->fetchColumn()) === 1;
        } catch (\Throwable $e) {
            $locked = false;
        }

        try {
            // Rate limit first (serialized per IP): refused requests are logged too and must not flood the log.
            if (self::recentRequests($ip) >= (int) $settings['provision_rate_limit']) {
                return self::answer(429, 'rate_limited');
            }
            if ($networks === [] || !self::ipInNetworks($ip, $networks)
                || (!$https && $settings['provision_allow_http'] !== '1')) {
                self::log(null, '', $file, 'denied', $ip, $ua);
                return self::answer(403, 'denied');
            }
            if ($rawFile !== $file || str_contains($file, '..') || !preg_match('/^[A-Za-z0-9._-]{1,120}$/D', $file)) {
                self::log(null, '', $file, 'not_found', $ip, $ua);
                return self::answer(404, 'not_found');
            }

            // Vendor files without secrets (Cisco MPP language files): the same for every phone.
            if ($token === null) {
                foreach (PhoneTemplates::all() as $t) {
                    $shared = $t->publicFile($file);
                    if ($shared !== null) {
                        $body = @file_get_contents($shared['path']);
                        if (!is_string($body)) {
                            break;
                        }
                        self::log(null, '', $file, 'shared', $ip, $ua);
                        return ['status' => 200, 'body' => $body, 'type' => $shared['type'], 'result' => 'shared'];
                    }
                }
            }

            if ($token !== null) {
                $phone = preg_match('/^[0-9a-f]{40}$/D', $token) ? self::phoneBy('token', $token) : null;
                if ($phone === null || !hash_equals((string) $phone['token'], $token)) {
                    self::log(null, '', $file, 'bad_token', $ip, $ua);
                    return self::answer(404, 'bad_token');
                }
                $tpl = PhoneTemplates::forModel($phone['model']);
                $mac = $tpl ? $tpl->macFromFile($file) : '';
                if ($mac === '') {
                    self::log((int) $phone['id'], '', $file, 'not_found', $ip, $ua);
                    return self::answer(404, 'not_found');
                }
                if ($mac !== $phone['mac']) {
                    self::log((int) $phone['id'], $mac, $file, 'mac_mismatch', $ip, $ua);
                    return self::answer(404, 'mac_mismatch');
                }
                // From now on this phone is served only through its own URL (see below). Not when a
                // browser opens the URL (an administrator trying it): the phone may still use its MAC name.
                if (empty($phone['token_used_at']) && !preg_match('~^Mozilla/5\.0 \((?:Windows|Macintosh|X11|Linux|iPhone|iPad)~', $ua)) {
                    getDB()->prepare('UPDATE pbx_phones SET token_used_at = NOW() WHERE id = ? AND token_used_at IS NULL')->execute([(int) $phone['id']]);
                }
                return self::serve($phone, $tpl, $file, $ip, $ua);
            }

            if (($settings['provision_require_token'] ?? '0') === '1') {
                self::log(null, '', $file, 'denied', $ip, $ua);
                return self::answer(403, 'denied');
            }

            // MAC-based file name: any vendor whose pattern matches.
            $mac = '';
            foreach (PhoneTemplates::all() as $t) {
                $mac = $mac ?: $t->macFromFile($file);
            }
            if ($mac === '') {
                // A phone fresh from the box asking for its vendor's default file (Cisco MPP).
                foreach (PhoneTemplates::all() as $t) {
                    $boot = $t->bootstrapFor($file, $ua, self::baseUrl());
                    if ($boot !== null) {
                        self::log(null, '', $file, 'bootstrap', $ip, $ua);
                        return ['status' => 200, 'body' => $boot, 'type' => $t->contentType(), 'result' => 'bootstrap'];
                    }
                }
                self::log(null, '', $file, 'not_found', $ip, $ua);
                return self::answer(404, 'not_found');
            }
            $phone = self::phoneBy('mac', $mac);
            if ($phone === null) {
                self::recordWaiting($mac, PhoneModels::guessVendor($mac, $ua, $file), $ip, $ua);
                self::log(null, $mac, $file, 'unknown', $ip, $ua);
                return self::answer(404, 'unknown');
            }
            // A phone that uses its own URL is not served by MAC name: the MAC is no secret.
            if (!empty($phone['token_used_at'])) {
                self::log((int) $phone['id'], $mac, $file, 'token_only', $ip, $ua);
                return self::answer(403, 'denied');
            }
            $tpl = PhoneTemplates::forModel($phone['model']);
            if ($tpl === null || $tpl->macFromFile($file) !== $mac) {
                self::log((int) $phone['id'], $mac, $file, 'not_found', $ip, $ua);
                return self::answer(404, 'not_found');
            }
            return self::serve($phone, $tpl, $file, $ip, $ua);
        } finally {
            if ($locked) {
                try {
                    $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
                } catch (\Throwable $e) {
                }
            }
        }
    }

    private static function serve(array $phone, PhoneTemplate $tpl, string $file, string $ip, string $ua): array
    {
        $user = $phone['user_id'] ? self::userRow((int) $phone['user_id']) : null;
        if ($user === null || (int) $user['is_active'] !== 1) {
            self::log((int) $phone['id'], $phone['mac'], $file, 'unassigned', $ip, $ua);
            return self::answer(404, 'unassigned');
        }
        // What the phone says now (its firmware, after an upgrade) beats what it said last time:
        // the Cisco MPP dictionary has to match the firmware of this very request.
        if ($ua !== '') {
            $phone['last_user_agent'] = $ua;
        }
        $body = $tpl->renderFile($file, self::withConfigVersion($phone, $tpl, self::buildContext($phone, $user), true));
        getDB()->prepare('UPDATE pbx_phones SET last_fetch_at = NOW(), last_ip = ?, last_user_agent = ? WHERE id = ?')
            ->execute([$ip, $ua, $phone['id']]);
        self::log((int) $phone['id'], $phone['mac'], $file, 'served', $ip, $ua);
        // A phone that fetches its file after the switch was armed has rebooted
        // and taken the new configuration; the row says so from here on.
        PhoneFirmwareService::noteFetched((int) $phone['id']);
        return ['status' => 200, 'body' => $body, 'type' => $tpl->contentType(), 'result' => 'served'];
    }

    private static function answer(int $status, string $result): array
    {
        return ['status' => $status, 'body' => '', 'type' => 'text/plain; charset=utf-8', 'result' => $result];
    }

    /** Everything a template needs for one phone. */
    public static function buildContext(array $phone, array $user): array
    {
        require_once __DIR__ . '/PhoneRegionService.php';
        $region = PhoneRegionService::forPhone($phone);
        $s = PhoneRegionService::apply(self::settings(), $region);
        $ext = (string) preg_replace('/[^0-9]/', '', (string) $user['extension']);
        $sipMap = SIPHelper::getSettingsMap($ext);
        $secret = !empty($sipMap['secret']) ? (string) $sipMap['secret'] : (string) $user['sip_password'];
        $resolvedTransport = PortRegistry::resolveSipChoice((string) $s['provision_transport']);
        $transport = $resolvedTransport['protocol'];
        try {
            $offset = intdiv((new \DateTimeZone($s['provision_timezone']))->getOffset(new \DateTimeImmutable('now')), 60);
        } catch (\Exception $e) {
            $offset = 0;
        }
        $assignedAccounts = isset($phone['id']) ? self::getPhoneAccounts((int) $phone['id']) : [];
        [$keys, $accounts] = self::lineAccounts(self::getKeys((int) $user['id']), (string) $phone['model'], $ext, $assignedAccounts);
        $tpl = PhoneTemplates::forModel((string) $phone['model']);
        $vendor = [];
        $book = null;
        if ($tpl !== null) {
            $vendor = $s['provision_display_always_on'] === '1' ? $tpl->alwaysOnDisplay() : [];
            $book = self::ldapPhonebook($phone, $s);
            $vendor += $book !== null ? $tpl->ldapPhonebook($book) : [];
        }
        $extra = PhoneModelSettingsService::forPhone($phone, $vendor);
        return [
            'mac' => $phone['mac'],
            'model' => $phone['model'],
            'extension' => $ext,
            'display_name' => toCleanAscii((string) $user['full_name']) ?: $ext,
            'sip_password' => $secret,
            'server' => (string) ($region['sip_server'] ?? '') ?: self::sipServer(),
            // Outbound proxy ('' = none): same port as the SIP server.
            'proxy' => $s['provision_sip_proxy'],
            // Explicit region port override wins; else the chosen built-in or custom transport's port.
            'port' => (int) ($region['sip_port'] ?? 0) ?: $resolvedTransport['port'],
            'transport' => $transport,
            'srtp' => (int) $s['provision_srtp'],
            'codecs' => CodecPriority::orderProvisioningSelection($s['provision_codecs']) ?: CodecPriority::defaultProvisioningCodecs(),
            'ntp' => $s['provision_ntp'],
            'syslog' => $s['provision_syslog'],
            'utc_offset' => $offset,
            'timezone' => (string) $s['provision_timezone'],
            'language' => $s['provision_language'],
            'voicemail' => self::VOICEMAIL_CODE,
            'pickup_prefix' => self::PICKUP_PREFIX,
            // Where this phone fetches its files (Cisco MPP points its language files there) and
            // what it last said it was (its firmware version, for the matching dictionary).
            'provision_base' => self::baseUrl($phone),
            'user_agent' => (string) ($phone['last_user_agent'] ?? ''),
            // Cisco CallManager-series phones only (CiscoCallManagerTemplate):
            // the model's own load first, else the single fallback field.
            'cisco_load' => PhoneFirmwareService::loadForPhoneFile($phone),
            'admin_password' => SecretBox::decrypt((string) $phone['admin_password']),
            // Each key carries 'account': 1 is the user's own line, 2… are the device-only
            // extensions of its line keys, listed in 'accounts' (index => extension, name, password).
            'keys' => $keys,
            'accounts' => $accounts,
            // Display always on and the LDAP phonebook, then the model's settings, then the phone's own: the later wins.
            'extra_settings' => $extra['settings'],
            'extra_attributes' => $extra['attributes'],
            'ldap_password' => $book !== null ? $book['password'] : '',
        ];
    }

    /**
     * The AiPBX LDAP phonebook as this phone reaches it, when "Phonebook on the phone" is on and
     * the phonebook is served over LDAP (Phonebook page); else null. The host is the one the phone
     * fetches its files from (its region's address first); the words are in the phone's language.
     *
     * @param array<string, mixed> $s the settings with the phone's region applied
     * @return array{host: string, base: string, bind_dn: string, password: string, name: string, work: string, mobile: string, other: string}|null
     */
    public static function ldapPhonebook(array $phone, array $s): ?array
    {
        if (($s['provision_phonebook'] ?? '0') !== '1') {
            return null;
        }
        require_once __DIR__ . '/PhonebookService.php';
        $ldap = PhonebookService::ldapSettings();
        $host = (string) parse_url(self::baseUrl($phone), PHP_URL_HOST);
        if (!$ldap['enabled'] || $ldap['password'] === '' || $host === '') {
            return null;
        }
        $lang = (string) ($s['provision_language'] ?? 'en');
        $words = preg_match('/^[a-z]{2,3}$/D', $lang) && is_file(__DIR__ . '/../../lang/' . $lang . '.php') ? langStrings($lang) : [];
        $en = langStrings('en');
        $word = static fn(string $key): string => (string) ($words[$key] ?? $en[$key] ?? '');
        return [
            'host' => trim($host, '[]'),
            'base' => PhonebookService::BASE_DN,
            'bind_dn' => PhonebookService::BIND_DN,
            'password' => $ldap['password'],
            'name' => $word('phonebook.title'),
            'work' => $word('phonebook.label_work'),
            'mobile' => $word('phonebook.label_mobile'),
            'other' => $word('phonebook.label_other'),
        ];
    }

    /**
     * Builds secondary SIP accounts (2..max) from:
     *  1. Explicit accounts assigned to the phone/DECT base by an administrator ($assignedAccounts), and
     *  2. Any remaining "line" keys whose target is a device-only extension.
     *
     * @param list<array<string, mixed>> $keys
     * @param list<array<string, mixed>> $assignedAccounts
     * @return array{0: list<array<string, mixed>>, 1: array<int, array{extension: string, display_name: string, sip_password: string}>}
     */
    public static function lineAccounts(array $keys, string $model, string $ownExt, array $assignedAccounts = []): array
    {
        $max = PhoneModels::accountCount($model);
        $accounts = [];
        $index = [];
        foreach ($assignedAccounts as $assigned) {
            if (count($accounts) + 2 > $max) {
                break;
            }
            $target = (string) preg_replace('/[^0-9]/', '', (string) ($assigned['extension'] ?? ''));
            if ($target === '' || $target === $ownExt || isset($index[$target])) {
                continue;
            }
            $sipMap = SIPHelper::getSettingsMap($target);
            $slot = count($accounts) + 2;
            $index[$target] = $slot;
            $accounts[$slot] = [
                'extension' => $target,
                'display_name' => toCleanAscii((string) ($assigned['full_name'] ?? '')) ?: $target,
                'sip_password' => !empty($sipMap['secret']) ? (string) $sipMap['secret'] : (string) ($assigned['sip_password'] ?? ''),
            ];
        }
        foreach ($keys as $i => $k) {
            $keys[$i]['account'] = 1;
            $target = (string) ($k['target'] ?? '');
            if (($k['type'] ?? '') !== 'line' || $target === '' || $target === $ownExt) {
                continue;
            }
            if (!isset($index[$target])) {
                $dev = count($accounts) + 2 <= $max ? self::deviceExtension($target) : null;
                if ($dev === null) {
                    continue;
                }
                $sipMap = SIPHelper::getSettingsMap($target);
                $index[$target] = count($accounts) + 2;
                $accounts[$index[$target]] = [
                    'extension' => $target,
                    'display_name' => toCleanAscii((string) $dev['full_name']) ?: $target,
                    'sip_password' => !empty($sipMap['secret']) ? (string) $sipMap['secret'] : (string) $dev['sip_password'],
                ];
            }
            $keys[$i]['account'] = $index[$target];
        }
        return [$keys, $accounts];
    }

    /** The active device-only SIP extension with this number, or null. */
    public static function deviceExtension(string $ext): ?array
    {
        $st = getDB()->prepare("SELECT id, extension, full_name, sip_password FROM sys_users WHERE extension = ? AND is_device = 1 AND is_active = 1 AND COALESCE(extension_type, 'sip') = 'sip' LIMIT 1");
        $st->execute([$ext]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * The SIP server written to phones: the address set in the provisioning
     * settings (an IP for phone networks without DNS), else the installation's
     * domain from the same settings as ForgotPasswordService::portalUrl()
     * (never the Host header of the request), without the web port.
     */
    public static function sipServer(): string
    {
        $set = trim((string) getSystemSetting('provision_sip_server', ''));
        if ($set !== '') {
            return $set;
        }
        $host = (string) parse_url(portalBaseUrl(), PHP_URL_HOST);
        return trim($host, '[]') ?: 'localhost';
    }

    /**
     * Where phones fetch their files (http(s)://host[:port], no slash at the
     * end): the provisioning settings' address, else the portal's address.
     * A phone's region can name its own address. A legacy HTTP address is used
     * only when the administrator enables it.
     *
     * @param array<string, mixed>|null $phone
     */
    public static function baseUrl(?array $phone = null): string
    {
        $set = trim((string) getSystemSetting('provision_base_url', ''));
        if ($phone !== null) {
            require_once __DIR__ . '/PhoneRegionService.php';
            $set = trim((string) (PhoneRegionService::forPhone($phone)['base_url'] ?? '')) ?: $set;
        }
        if ($set === '') {
            $set = portalBaseUrl();
        }
        if (getSystemSetting('provision_allow_http', '0') !== '1') {
            return 'https://' . preg_replace('~^https?://~i', '', $set);
        }
        return preg_match('~^https?://~i', $set) ? $set : 'https://' . $set;
    }

    /**
     * Adds 'config_version' to $ctx: a number that goes up by one whenever the
     * phone's files change, and stays the same otherwise.
     *
     * Why: NEC phones apply their local override file only when its
     * <VERSION Version="n"/> is higher than the last one they applied, and
     * silently keep the old settings when the number is unchanged. The number
     * must not go up without a change either, or each fetch would look new.
     *
     * The files are hashed with the version left at 0, so the number itself
     * never counts as a change. $commit: store the new version (serving or
     * exporting the files); false only computes it (the page's preview).
     */
    public static function withConfigVersion(array $phone, PhoneTemplate $tpl, array $ctx, bool $commit): array
    {
        $ctx['config_version'] = 0;
        $files = '';
        foreach ($tpl->exportFiles((string) $phone['mac'], (string) $phone['model']) as $name) {
            $files .= $name . "\0" . $tpl->renderFile($name, $ctx) . "\0";
        }
        $hash = hash('sha256', $files);
        $version = (int) ($phone['config_version'] ?? 2);
        if (($phone['config_hash'] ?? null) !== $hash) {
            $version++;
            if ($commit && isset($phone['id'])) {
                // Only the request that sees the old hash raises the number (a phone
                // fetches its files one after the other, the export runs in parallel).
                $stmt = getDB()->prepare('UPDATE pbx_phones SET config_version = ?, config_hash = ? WHERE id = ? AND config_version = ?');
                $stmt->execute([$version, $hash, $phone['id'], $version - 1]);
                if ($stmt->rowCount() === 0) {
                    $row = getDB()->prepare('SELECT config_version FROM pbx_phones WHERE id = ?');
                    $row->execute([$phone['id']]);
                    $version = (int) ($row->fetchColumn() ?: $version);
                }
            }
        }
        $ctx['config_version'] = $version;
        return $ctx;
    }

    /**
     * The files this phone gets, as the phone would receive them now (the
     * page's "show file" button). Passwords are replaced by dots unless
     * $reveal. null when the phone has no active user (it gets no file).
     * @return list<array{name: string, content: string}>|null
     */
    public static function previewFiles(array $phone, bool $reveal = false): ?array
    {
        $tpl = PhoneTemplates::forModel((string) $phone['model']);
        $user = $phone['user_id'] ? self::userRow((int) $phone['user_id']) : null;
        if ($tpl === null || $user === null || (int) $user['is_active'] !== 1) {
            return null;
        }
        // The number the phone gets at its next fetch; showing it changes nothing.
        $ctx = self::withConfigVersion($phone, $tpl, self::buildContext($phone, $user), false);
        $passwords = [(string) $ctx['sip_password'], (string) $ctx['admin_password']];
        if (!empty($ctx['ldap_password'])) {
            $passwords[] = (string) $ctx['ldap_password'];
        }
        foreach ((array) ($ctx['extra_settings'] ?? []) as $k => $v) {
            if (is_string($v) && $v !== '' && in_array(strtolower((string) $k), ['ldap_password', 'ldap.password'], true)) {
                $passwords[] = $v;
            }
        }
        foreach ((array) ($ctx['accounts'] ?? []) as $acct) {
            if (is_array($acct) && isset($acct['sip_password']) && (string) $acct['sip_password'] !== '') {
                $passwords[] = (string) $acct['sip_password'];
            }
        }
        $secrets = $reveal ? [] : self::secretForms($passwords);
        $out = [];
        foreach ($tpl->exportFiles((string) $phone['mac'], (string) $phone['model']) as $name) {
            $content = $tpl->renderFile($name, $ctx);
            foreach ($secrets as $s) {
                $content = str_replace((string) $s, '••••••••', $content);
            }
            $out[] = ['name' => $name, 'content' => $content];
        }
        return $out;
    }

    /** The web admin password of a phone (shown on the page on request). */
    public static function adminPassword(array $phone): string
    {
        return SecretBox::decrypt((string) $phone['admin_password']);
    }

    private static function phoneBy(string $column, string $value): ?array
    {
        $stmt = getDB()->prepare('SELECT * FROM pbx_phones WHERE ' . ($column === 'token' ? 'token' : 'mac') . ' = ?');
        $stmt->execute([$value]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function userRow(int $id): ?array
    {
        $stmt = getDB()->prepare("SELECT id, full_name, extension, sip_password, is_active FROM sys_users WHERE id = ? AND extension_type = 'sip' AND extension IS NOT NULL AND extension != ''");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function recordWaiting(string $mac, string $vendor, string $ip, string $ua): void
    {
        // Made-up MACs must not fill the table: cap both global (500) and per-IP (20) new rows.
        $db = getDB();
        $known = $db->prepare('SELECT 1 FROM pbx_phones_waiting WHERE mac = ?');
        $known->execute([$mac]);
        if (!$known->fetchColumn()) {
            if ((int) $db->query('SELECT COUNT(*) FROM pbx_phones_waiting')->fetchColumn() >= 500) {
                return;
            }
            $perIp = $db->prepare('SELECT COUNT(*) FROM pbx_phones_waiting WHERE ip = ?');
            $perIp->execute([mb_substr($ip, 0, 45)]);
            if ((int) $perIp->fetchColumn() >= 20) {
                return;
            }
        }
        $db->prepare(
            'INSERT INTO pbx_phones_waiting (mac, vendor, ip, user_agent) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE vendor = VALUES(vendor), ip = VALUES(ip), user_agent = VALUES(user_agent),
                 request_count = request_count + 1, last_seen_at = NOW()'
        )->execute([$mac, $vendor, mb_substr($ip, 0, 45), $ua]);
    }

    private static function recentRequests(string $ip): int
    {
        $stmt = getDB()->prepare('SELECT COUNT(*) FROM pbx_phone_fetch_log WHERE ip = ? AND created_at >= (NOW() - INTERVAL 60 SECOND)');
        $stmt->execute([$ip]);
        return (int) $stmt->fetchColumn();
    }

    /** One fetch log row; old rows are trimmed now and then. Never stores a password. */
    private static function log(?int $phoneId, string $mac, string $file, string $result, string $ip, string $ua): void
    {
        $db = getDB();
        $db->prepare('INSERT INTO pbx_phone_fetch_log (phone_id, mac, file, result, ip, user_agent) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$phoneId, $mac, $file, $result, mb_substr($ip, 0, 45), $ua]);
        if (random_int(1, 200) === 1) {
            $db->exec('DELETE FROM pbx_phone_fetch_log WHERE created_at < (NOW() - INTERVAL ' . self::LOG_KEEP_DAYS . ' DAY)');
        }
    }

    public static function recentLog(int $limit = 50): array
    {
        $stmt = getDB()->prepare('SELECT * FROM pbx_phone_fetch_log ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)));
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function newToken(): string
    {
        return bin2hex(random_bytes(20));
    }

    /** Phone web admin password: 16 characters without look-alikes. */
    private static function newPassword(): string
    {
        // Upper case, lower case and a digit, always: some phones (Cisco MPP) refuse an admin
        // password with fewer than three kinds of characters.
        $sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnpqrstuvwxyz', '23456789'];
        $all = implode('', $sets);
        $chars = [];
        foreach ($sets as $set) {
            $chars[] = $set[random_int(0, strlen($set) - 1)];
        }
        while (count($chars) < 16) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }
        return implode('', $chars);
    }
}
