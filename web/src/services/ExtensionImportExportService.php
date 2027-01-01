<?php

declare(strict_types=1);

require_once __DIR__ . '/ExtensionService.php';
require_once __DIR__ . '/ExtensionSipOptions.php';
require_once __DIR__ . '/DialPermissionService.php';
require_once dirname(__DIR__) . '/internal_numbers.php';

/**
 * Bulk CSV export and import for PBX extensions (/extensions).
 *
 * Strictly lower-triangular service: reuses ExtensionService::saveExtension() so every
 * imported/updated extension goes through the exact same validation, PJSIP sync,
 * internal-number collision, and pending-sync rules as manual edits.
 *
 * Secrets (`sip_password`, `voicemail_pin`) are NEVER exported.
 */
final class ExtensionImportExportService
{
    public const MAX_ROWS = 1000;
    public const MAX_BYTES = 1048576; // 1 MB

    public const EXPORT_COLUMNS = [
        'extension',
        'full_name',
        'extension_type',
        'is_active',
        'is_device',
        'outbound_group',
        'permission_group',
        'cid_internal',
        'cid_external',
        'pickup_group',
        'voicemail_enabled',
        'voicemail_email',
        'voicemail_email_notify',
        'voicemail_attach_audio',
        'record_policy',
        'pbx_language',
        'sip_auth_digest',
        'sip_send_pai',
        'transport',
        'codecs',
        'dtmf_mode',
        'media_encryption',
        'max_contacts',
    ];

    public const HEADER_ALIASES = [
        'extension' => 'extension', 'ext' => 'extension', 'dahili' => 'extension', 'dahili_no' => 'extension', 'number' => 'extension', '分机' => 'extension', '分机号' => 'extension',
        'full_name' => 'full_name', 'name' => 'full_name', 'display_name' => 'full_name', 'ad_soyad' => 'full_name', 'isim' => 'full_name', '姓名' => 'full_name', '显示名称' => 'full_name',
        'extension_type' => 'extension_type', 'type' => 'extension_type', 'tip' => 'extension_type', 'tur' => 'extension_type', 'tür' => 'extension_type',
        'sip_password' => 'sip_password', 'password' => 'sip_password', 'secret' => 'sip_password', 'sip_sifre' => 'sip_password', 'sip_şifre' => 'sip_password', 'sifre' => 'sip_password', 'şifre' => 'sip_password',
        'is_active' => 'is_active', 'active' => 'is_active', 'aktif' => 'is_active', 'enabled' => 'is_active',
        'is_device' => 'is_device', 'device_only' => 'is_device', 'cihaz' => 'is_device',
        'outbound_group' => 'outbound_group', 'route_group' => 'outbound_group', 'cikis_grubu' => 'outbound_group', 'çıkış_grubu' => 'outbound_group',
        'permission_group' => 'permission_group', 'permission_group_id' => 'permission_group', 'dial_permission' => 'permission_group', 'arama_izni' => 'permission_group',
        'cid_internal' => 'cid_internal', 'internal_cid' => 'cid_internal',
        'cid_external' => 'cid_external', 'external_cid' => 'cid_external', 'outbound_cid' => 'cid_external',
        'pickup_group' => 'pickup_group', 'call_pickup' => 'pickup_group',
        'voicemail_enabled' => 'voicemail_enabled', 'voicemail' => 'voicemail_enabled', 'vm' => 'voicemail_enabled', 'sesli_mesaj' => 'voicemail_enabled',
        'voicemail_email' => 'voicemail_email', 'vm_email' => 'voicemail_email', 'email' => 'voicemail_email',
        'voicemail_email_notify' => 'voicemail_email_notify',
        'voicemail_attach_audio' => 'voicemail_attach_audio',
        'record_policy' => 'record_policy', 'recording' => 'record_policy', 'kayit' => 'record_policy', 'kayıt' => 'record_policy',
        'pbx_language' => 'pbx_language', 'language' => 'pbx_language', 'dil' => 'pbx_language',
        'sip_auth_digest' => 'sip_auth_digest', 'auth_digest' => 'sip_auth_digest',
        'sip_send_pai' => 'sip_send_pai', 'send_pai' => 'sip_send_pai',
        'transport' => 'transport', 'adv_transport' => 'transport',
        'codecs' => 'codecs', 'allow' => 'codecs', 'adv_allow' => 'codecs',
        'dtmf_mode' => 'dtmf_mode', 'dtmf' => 'dtmf_mode', 'adv_dtmf_mode' => 'dtmf_mode',
        'media_encryption' => 'media_encryption', 'srtp' => 'media_encryption', 'adv_media_encryption' => 'media_encryption',
        'max_contacts' => 'max_contacts',
    ];

    /** Neutralize spreadsheet formula triggers before CSV output. */
    public static function csvCell(mixed $value): string
    {
        $s = str_replace(["\r", "\n"], ' ', (string) ($value ?? ''));
        if ($s !== '' && preg_match('/^[=+\-@\t]/', $s) === 1) {
            $s = "'" . $s;
        }
        if (str_contains($s, ';') || str_contains($s, '"') || str_contains($s, ',')) {
            $s = '"' . str_replace('"', '""', $s) . '"';
        }
        return $s;
    }

    /**
     * Export extensions as UTF-8 BOM semicolon-delimited CSV (never includes secrets).
     *
     * @param list<array<string, mixed>> $extensions
     * @param array<string, array<string, string>> $sipOptions
     */
    public static function exportCsv(array $extensions, array $sipOptions = []): string
    {
        $lines = [implode(';', self::EXPORT_COLUMNS)];
        foreach ($extensions as $e) {
            $ext = (string) ($e['extension'] ?? '');
            $sip = is_array($e['sip_options'] ?? null)
                ? $e['sip_options']
                : ($sipOptions[$ext] ?? []);
            $row = [
                $ext,
                (string) ($e['full_name'] ?? ''),
                (string) ($e['extension_type'] ?? 'sip'),
                (int) ($e['is_active'] ?? 1),
                (int) ($e['is_device'] ?? 0),
                (int) ($e['outbound_group'] ?? 1),
                (string) ($e['permission_group_name'] ?? ''),
                (string) ($e['cid_internal'] ?? ''),
                (string) ($e['cid_external'] ?? ''),
                (string) ($e['pickup_group'] ?? ''),
                (int) ($e['voicemail_enabled'] ?? 1),
                (string) ($e['voicemail_email'] ?? ''),
                (int) ($e['voicemail_email_notify'] ?? 1),
                (int) ($e['voicemail_attach_audio'] ?? 1),
                (string) ($e['record_policy'] ?? ''),
                (string) ($e['pbx_language'] ?? ''),
                isset($e['sip_auth_digest']) ? (int) $e['sip_auth_digest'] : 1,
                isset($e['sip_send_pai']) ? (int) $e['sip_send_pai'] : 1,
                (string) ($sip['adv_transport'] ?? ''),
                (string) ($sip['adv_allow'] ?? ''),
                (string) ($sip['adv_dtmf_mode'] ?? ''),
                (string) ($sip['adv_media_encryption'] ?? ''),
                (string) ($sip['max_contacts'] ?? ''),
            ];
            $lines[] = implode(';', array_map([self::class, 'csvCell'], $row));
        }
        return "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
    }

    /** Downloadable sample template with optional sip_password column. */
    public static function templateCsv(): string
    {
        $cols = self::EXPORT_COLUMNS;
        array_splice($cols, 3, 0, ['sip_password']);
        return "\xEF\xBB\xBF" . implode(';', $cols) . "\r\n"
            . "2001;John Smith;sip;;1;0;1;;2001;;;1;john@example.com;1;1;;;1;1;udp;opus,alaw,ulaw;rfc4733;no;3\r\n"
            . "2002;Lobby Phone;sip;;1;1;1;;2002;;;0;;;0;never;;1;1;udp;alaw,ulaw;rfc4733;no;1\r\n";
    }

    /**
     * @return array{success: bool, rows?: array<int, array<string, string>>, present_columns?: list<string>, error?: string}
     */
    public static function parse(string $content): array
    {
        if ($content === '' || strlen($content) > self::MAX_BYTES) {
            return ['success' => false, 'error' => t('srv_import.err_size')];
        }
        if (strncmp($content, "\xEF\xBB\xBF", 3) === 0) {
            $content = substr($content, 3);
        }
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1254');
        }
        $content = str_replace(["\r\n", "\r"], "\n", $content);

        $firstLine = strtok($content, "\n");
        $delimiter = ',';
        $best = -1;
        foreach ([';', ',', "\t"] as $d) {
            $n = substr_count((string) $firstLine, $d);
            if ($n > $best) {
                $best = $n;
                $delimiter = $d;
            }
        }

        $fh = fopen('php://temp', 'r+');
        if ($fh === false) {
            return ['success' => false, 'error' => t('srv_import.err_header')];
        }
        fwrite($fh, $content);
        rewind($fh);

        $header = fgetcsv($fh, 0, $delimiter, '"', '');
        if (!$header) {
            fclose($fh);
            return ['success' => false, 'error' => t('srv_import.err_header')];
        }

        $map = [];
        foreach ($header as $i => $h) {
            $key = mb_strtolower(trim((string) $h));
            $key = (string) preg_replace('/[\s\-]+/u', '_', $key);
            if (isset(self::HEADER_ALIASES[$key])) {
                $map[$i] = self::HEADER_ALIASES[$key];
            }
        }
        if (!in_array('extension', $map, true) || !in_array('full_name', $map, true)) {
            fclose($fh);
            return ['success' => false, 'error' => t('srv_ext_import.err_columns')];
        }

        $present = array_values(array_unique(array_values($map)));
        $rows = [];
        $lineNo = 1;
        while (($cols = fgetcsv($fh, 0, $delimiter, '"', '')) !== false) {
            $lineNo++;
            if ($cols === [null] || implode('', array_map('trim', $cols)) === '') {
                continue;
            }
            $row = [];
            foreach ($map as $i => $field) {
                $val = trim((string) ($cols[$i] ?? ''));
                // Strip leading single-quote neutralization added by Excel/CSV export on phone CIDs (e.g. '+90...)
                if (str_starts_with($val, "'") && strlen($val) > 1 && preg_match('/^[=+\-@\t]/', $val[1]) === 1) {
                    $val = substr($val, 1);
                }
                $row[$field] = $val;
            }
            $rows[$lineNo] = $row;
            if (count($rows) > self::MAX_ROWS) {
                fclose($fh);
                return ['success' => false, 'error' => sprintf(t('srv_import.err_max'), self::MAX_ROWS)];
            }
        }
        fclose($fh);

        if (!$rows) {
            return ['success' => false, 'error' => t('srv_import.err_empty')];
        }
        return ['success' => true, 'rows' => $rows, 'present_columns' => $present];
    }

    private static function parseBool(string $val, int $default): int
    {
        $v = mb_strtolower(trim($val));
        if ($v === '') {
            return $default;
        }
        if (in_array($v, ['1', 'true', 'yes', 'on', 'active', 'evet'], true)) {
            return 1;
        }
        if (in_array($v, ['0', 'false', 'no', 'off', 'passive', 'inactive', 'hayir', 'hayır'], true)) {
            return 0;
        }
        return $default;
    }

    /**
     * Validate parsed CSV rows without writing anything.
     *
     * @param array<int, array<string, string>> $rows
     * @return array<int, array{row: array<string, mixed>, mode: string, errors: list<string>}>
     */
    public static function validate(array $rows, bool $updateExisting = false): array
    {
        $db = getDB();
        $existingByExt = [];
        foreach ($db->query("SELECT id, extension, role, is_active, extension_type, sip_password, voicemail_pin, outbound_group, permission_group_id FROM sys_users WHERE extension IS NOT NULL AND extension != ''")->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $existingByExt[(string) $u['extension']] = $u;
        }
        $adminExtraIds = [];
        try {
            foreach ($db->query("SELECT DISTINCT user_id FROM sys_user_roles WHERE role_key = 'admin'")->fetchAll(PDO::FETCH_COLUMN) as $aid) {
                $adminExtraIds[(int) $aid] = true;
            }
        } catch (\Throwable $e) {
        }
        $callerIsAdmin = ExtensionService::callerIsAdminOrSystem();
        $canAssignPermGroup = DialPermissionService::canAssignPermissionGroup();
        $canAssignOutboundGroup = DialPermissionService::canAssignOutboundGroup();
        $defaultPermGroupId = DialPermissionService::defaultGroupId();
        $permById = [];
        $permByName = [];
        foreach (DialPermissionService::getGroups() as $pg) {
            $pgId = (int) $pg['id'];
            $permById[$pgId] = $pgId;
            $permByName[mb_strtolower(trim((string) $pg['group_name']))] = $pgId;
        }
        $availableLangs = function_exists('getAvailableLanguages') ? getAvailableLanguages() : [];

        $seenExts = [];
        $result = [];
        foreach ($rows as $lineNo => $raw) {
            $errors = [];
            $ext = trim((string) ($raw['extension'] ?? ''));
            $fullName = trim((string) ($raw['full_name'] ?? ''));
            $extType = mb_strtolower(trim((string) ($raw['extension_type'] ?? 'sip')));
            if ($extType === '') {
                $extType = 'sip';
            }

            $existing = $existingByExt[$ext] ?? null;
            $mode = $existing ? 'update' : 'create';

            if ($ext === '' || preg_match('/^\d{3,6}$/', $ext) !== 1) {
                $errors[] = t('srv_ext.err_number');
            } else {
                if (isset($seenExts[$ext])) {
                    $errors[] = sprintf(t('srv_import.e_ext_dup'), $seenExts[$ext]);
                }
                $seenExts[$ext] = $seenExts[$ext] ?? $lineNo;

                if ($existing !== null) {
                    if (!$updateExisting) {
                        $errors[] = sprintf(t('srv_ext.err_taken'), $ext);
                    } elseif (!$callerIsAdmin && (($existing['role'] ?? '') === 'admin' || isset($adminExtraIds[(int) ($existing['id'] ?? 0)]))) {
                        $errors[] = t('srv_ext.err_admin_target');
                    }
                } elseif (($owner = internalNumberOwner($ext)) !== null) {
                    $errors[] = sprintf(t('srv_import.e_number_used'), $owner);
                }
            }

            if ($fullName === '') {
                $errors[] = t('srv_import.e_name_empty');
            }
            if (!in_array($extType, ['sip', 'fax'], true)) {
                $errors[] = sprintf(t('srv_ext_import.e_type'), $extType);
            }

            $authDigest = array_key_exists('sip_auth_digest', $raw)
                ? self::parseBool($raw['sip_auth_digest'], 1)
                : 1;
            $sipPassword = trim((string) ($raw['sip_password'] ?? ''));
            if ($extType === 'sip' && $authDigest === 1 && $sipPassword !== '' && strlen($sipPassword) < 6) {
                $errors[] = t('srv_ext.err_password');
            }

            $vmEmail = trim((string) ($raw['voicemail_email'] ?? ''));
            if ($vmEmail !== '' && !filter_var($vmEmail, FILTER_VALIDATE_EMAIL)) {
                $errors[] = t('srv_import.e_email');
            }

            $existingPermGroupId = ($existing !== null && isset($existing['permission_group_id']) && (int) $existing['permission_group_id'] > 0)
                ? (int) $existing['permission_group_id']
                : null;
            $permRaw = trim((string) ($raw['permission_group'] ?? ''));
            $permGroupId = $existing !== null
                ? ($existingPermGroupId ?? $defaultPermGroupId)
                : $defaultPermGroupId;
            if ($permRaw !== '') {
                $requestedPermGroupId = null;
                if (ctype_digit($permRaw) && isset($permById[(int) $permRaw])) {
                    $requestedPermGroupId = (int) $permRaw;
                } elseif (isset($permByName[mb_strtolower($permRaw)])) {
                    $requestedPermGroupId = $permByName[mb_strtolower($permRaw)];
                } else {
                    $errors[] = sprintf(t('srv_ext_import.e_perm_group'), $permRaw);
                }
                if ($requestedPermGroupId !== null) {
                    if (!$canAssignPermGroup && $requestedPermGroupId !== $permGroupId) {
                        $errors[] = t('srv_ext_import.e_perm_group_denied');
                    } else {
                        $permGroupId = $requestedPermGroupId;
                    }
                }
            }

            $existingOutboundGroup = ($existing !== null && isset($existing['outbound_group']) && (int) $existing['outbound_group'] >= 1)
                ? min(99, (int) $existing['outbound_group'])
                : 1;
            $outboundRaw = trim((string) ($raw['outbound_group'] ?? ''));
            $outboundGroup = $existing !== null ? $existingOutboundGroup : 1;
            if ($outboundRaw !== '') {
                if (!ctype_digit($outboundRaw) || (int) $outboundRaw < 1 || (int) $outboundRaw > 99) {
                    $errors[] = sprintf(t('srv_ext_import.e_outbound_group'), $outboundRaw);
                } else {
                    $requestedOutbound = (int) $outboundRaw;
                    if (!$canAssignOutboundGroup && $requestedOutbound !== $outboundGroup) {
                        $errors[] = t('srv_ext_import.e_outbound_group_denied');
                    } else {
                        $outboundGroup = $requestedOutbound;
                    }
                }
            }

            $recordPolicy = mb_strtolower(trim((string) ($raw['record_policy'] ?? '')));
            if ($recordPolicy !== '' && !in_array($recordPolicy, ['always', 'never'], true)) {
                $errors[] = sprintf(t('srv_ext_import.e_record_policy'), $recordPolicy);
            }

            $transport = mb_strtolower(trim((string) ($raw['transport'] ?? '')));
            if ($transport !== '' && !in_array($transport, ExtensionSipOptions::TRANSPORTS, true)) {
                $errors[] = sprintf(t('srv_ext_import.e_transport'), $transport);
            }

            $dtmf = mb_strtolower(trim((string) ($raw['dtmf_mode'] ?? '')));
            if ($dtmf !== '' && !in_array($dtmf, ExtensionSipOptions::DTMF, true)) {
                $errors[] = sprintf(t('srv_ext_import.e_dtmf'), $dtmf);
            }

            $srtp = mb_strtolower(trim((string) ($raw['media_encryption'] ?? '')));
            if ($srtp !== '' && !in_array($srtp, ExtensionSipOptions::SRTP, true)) {
                $errors[] = sprintf(t('srv_ext_import.e_srtp'), $srtp);
            }

            $codecsClean = '';
            $codecsRaw = trim((string) ($raw['codecs'] ?? ''));
            if ($codecsRaw !== '') {
                $parts = array_values(array_filter(array_map(static fn(string $c): string => mb_strtolower(trim($c)), explode(',', $codecsRaw))));
                $badCodecs = array_diff($parts, ExtensionSipOptions::CODECS);
                if ($badCodecs !== []) {
                    $errors[] = sprintf(t('srv_ext_import.e_codecs'), implode(', ', $badCodecs));
                } else {
                    $codecsClean = implode(',', array_values(array_unique($parts)));
                }
            }

            $maxContacts = trim((string) ($raw['max_contacts'] ?? ''));
            if ($maxContacts !== '' && (!ctype_digit($maxContacts) || (int) $maxContacts < 1 || (int) $maxContacts > 50)) {
                $errors[] = sprintf(t('srv_ext_import.e_max_contacts'), $maxContacts);
            }

            $pbxLang = trim((string) ($raw['pbx_language'] ?? ''));
            if ($pbxLang !== '' && $availableLangs !== [] && !in_array($pbxLang, $availableLangs, true)) {
                $pbxLang = '';
            }

            $normalized = [
                'user_id' => $existing ? (int) $existing['id'] : 0,
                'extension' => $ext,
                'full_name' => $fullName,
                'extension_type' => $extType,
                'sip_password' => $sipPassword,
                'is_active' => array_key_exists('is_active', $raw) ? self::parseBool($raw['is_active'], 1) : 1,
                'has_is_device' => array_key_exists('is_device', $raw) && trim($raw['is_device']) !== '',
                'is_device' => array_key_exists('is_device', $raw) ? self::parseBool($raw['is_device'], 0) : 0,
                'outbound_group' => $outboundGroup,
                'permission_group_id' => $permGroupId,
                'cid_internal' => trim((string) ($raw['cid_internal'] ?? '')),
                'cid_external' => trim((string) ($raw['cid_external'] ?? '')),
                'pickup_group' => trim((string) ($raw['pickup_group'] ?? '')),
                'voicemail_enabled' => array_key_exists('voicemail_enabled', $raw) ? self::parseBool($raw['voicemail_enabled'], 1) : 1,
                'voicemail_email' => $vmEmail,
                'voicemail_email_notify' => array_key_exists('voicemail_email_notify', $raw) ? self::parseBool($raw['voicemail_email_notify'], 1) : 1,
                'voicemail_attach_audio' => array_key_exists('voicemail_attach_audio', $raw) ? self::parseBool($raw['voicemail_attach_audio'], 1) : 1,
                'has_record_policy' => array_key_exists('record_policy', $raw),
                'record_policy' => $recordPolicy,
                'has_pbx_language' => array_key_exists('pbx_language', $raw),
                'pbx_language' => $pbxLang,
                'sip_auth_digest' => $authDigest,
                'has_sip_send_pai' => array_key_exists('sip_send_pai', $raw) && trim($raw['sip_send_pai']) !== '',
                'sip_send_pai' => array_key_exists('sip_send_pai', $raw) ? self::parseBool($raw['sip_send_pai'], 1) : 1,
                'adv_transport' => $transport,
                'adv_allow' => $codecsClean,
                'adv_dtmf_mode' => $dtmf,
                'adv_media_encryption' => $srtp,
                'max_contacts' => $maxContacts,
            ];

            $result[$lineNo] = ['row' => $normalized, 'mode' => $mode, 'errors' => $errors];
        }
        return $result;
    }

    private static function generateStrongSipPassword(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $out = '';
        $max = strlen($alphabet) - 1;
        for ($i = 0; $i < 16; $i++) {
            $out .= $alphabet[random_int(0, $max)];
        }
        return $out;
    }

    /**
     * Persist validated extension rows via ExtensionService::saveExtension().
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array{created: int, updated: int, failed: array<int, array{extension: string, error: string}>, generated: array<int, array{extension: string, full_name: string, sip_password: string}>}
     */
    public static function import(array $rows, bool $updateExisting, string $csrfToken): array
    {
        $db = getDB();
        $created = 0;
        $updated = 0;
        $failed = [];
        $generated = [];

        foreach ($rows as $lineNo => $row) {
            $ext = (string) ($row['extension'] ?? '');
            $existing = DBHelper::fetchOne(
                'SELECT id, sip_password, voicemail_pin FROM sys_users WHERE extension = ? LIMIT 1',
                [$ext]
            );
            $isUpdate = is_array($existing);
            if ($isUpdate && !$updateExisting) {
                $failed[$lineNo] = ['extension' => $ext, 'error' => sprintf(t('srv_ext.err_taken'), $ext)];
                continue;
            }

            $sipPassword = (string) ($row['sip_password'] ?? '');
            $generatedPw = '';
            if (($row['extension_type'] ?? 'sip') === 'sip' && (int) ($row['sip_auth_digest'] ?? 1) === 1 && $sipPassword === '') {
                if ($isUpdate && !empty($existing['sip_password'])) {
                    $sipPassword = (string) $existing['sip_password'];
                } else {
                    $sipPassword = self::generateStrongSipPassword();
                    $generatedPw = $sipPassword;
                }
            }

            $payload = [
                'csrf_token' => $csrfToken,
                'user_id' => $isUpdate ? (int) $existing['id'] : 0,
                'extension' => $ext,
                'full_name' => (string) ($row['full_name'] ?? ''),
                'extension_type' => (string) ($row['extension_type'] ?? 'sip'),
                'sip_password' => $sipPassword,
                'sip_auth_digest' => (int) ($row['sip_auth_digest'] ?? 1),
                'cid_internal' => (string) ($row['cid_internal'] ?? ''),
                'cid_external' => (string) ($row['cid_external'] ?? ''),
                'pickup_group' => (string) ($row['pickup_group'] ?? ''),
                'voicemail_enabled' => (int) ($row['voicemail_enabled'] ?? 1),
                'voicemail_email' => (string) ($row['voicemail_email'] ?? ''),
                'voicemail_email_notify' => (int) ($row['voicemail_email_notify'] ?? 1),
                'voicemail_attach_audio' => (int) ($row['voicemail_attach_audio'] ?? 1),
                'is_active' => (int) ($row['is_active'] ?? 1),
                'adv_transport' => (string) ($row['adv_transport'] ?? ''),
                'adv_allow' => (string) ($row['adv_allow'] ?? ''),
                'adv_dtmf_mode' => (string) ($row['adv_dtmf_mode'] ?? ''),
                'adv_media_encryption' => (string) ($row['adv_media_encryption'] ?? ''),
                'max_contacts' => (string) ($row['max_contacts'] ?? ''),
            ];
            if (isset($row['outbound_group']) && (int) $row['outbound_group'] >= 1) {
                $payload['outbound_group'] = (int) $row['outbound_group'];
            }
            if (isset($row['permission_group_id']) && (int) $row['permission_group_id'] > 0) {
                $payload['permission_group_id'] = (int) $row['permission_group_id'];
            }
            if ($isUpdate && !empty($existing['voicemail_pin'])) {
                $payload['voicemail_pin'] = (string) $existing['voicemail_pin'];
            }
            if (!empty($row['has_is_device'])) {
                $payload['is_device'] = (int) ($row['is_device'] ?? 0);
            }
            if (!empty($row['has_sip_send_pai'])) {
                $payload['sip_send_pai'] = (int) ($row['sip_send_pai'] ?? 1);
            }
            if (!empty($row['has_record_policy'])) {
                $payload['record_policy'] = (string) ($row['record_policy'] ?? '');
            }
            if (!empty($row['has_pbx_language'])) {
                $payload['pbx_language'] = (string) ($row['pbx_language'] ?? '');
            }

            $res = ExtensionService::saveExtension($payload);
            if (empty($res['success'])) {
                $failed[$lineNo] = ['extension' => $ext, 'error' => (string) ($res['error'] ?? t('common.unknown_error'))];
                continue;
            }
            if ($isUpdate) {
                $updated++;
            } else {
                $created++;
            }
            if ($generatedPw !== '') {
                $generated[$lineNo] = [
                    'extension' => $ext,
                    'full_name' => (string) ($row['full_name'] ?? ''),
                    'sip_password' => $generatedPw,
                ];
            }
        }

        writeAuditLog(
            'extensions',
            'extension',
            'csv_import',
            "CSV extension import: {$created} created, {$updated} updated, " . count($failed) . ' failed',
            'create',
            $_SESSION['user_id'] ?? null
        );

        return ['created' => $created, 'updated' => $updated, 'failed' => $failed, 'generated' => $generated];
    }
}
