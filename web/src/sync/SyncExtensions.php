<?php
require_once __DIR__ . '/ConfWriter.php';

require_once dirname(__DIR__) . '/services/CodecPriority.php';
require_once dirname(__DIR__) . '/services/ExtensionSipOptions.php';
require_once dirname(__DIR__) . '/services/phones/PhoneModels.php';
/**
 * Single Master File Extension Sync Module (/etc/asterisk/pbx/pjsip_endpoints.conf)
 * Consolidates all active subscriber endpoints into a single master configuration file reading from `sip` key-value table.
 */

require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../sip_helper.php';

/**
 * HOST list the PJSIP identify block accepts in the From header.
 *
 * Why: the identify block looked only at the user part
 * (`<?sip:3001[@:]`), so it matched whatever the HOST part of the From header
 * was. MEASURED with synthetic SIP OPTIONS on 2026-09-05:
 * `From: <sip:3001@198.51.100.1>` (the trunk's address) also matches the
 * `3001-sip` endpoint, while `sip:999999@198.51.100.1` gets "No matching
 * endpoint". So a call from the outside line whose caller number equals a
 * portal extension could match that user's endpoint instead of the trunk
 * endpoint and fail with 401 because auth was requested (bulgu2.md B2-3).
 * NOT an authentication hole — a functional risk.
 *
 * Fix: tie the host part to the PBX's OWN addresses. Real desk phones send
 * `From: "3001" <sip:3001@pbx.example.com>` in the logs, i.e. they use the
 * PBX's address; a call from outside carries its own/remote host.
 *
 * The list can be OVERRIDDEN by the `pjsip_identify_hosts` setting (comma
 * separated). Automatic sources: pjsip_external_ip, the server's local IPv4
 * addresses, the Apache ServerName, the phone regions' SIP servers and localhost. If the list ends up empty
 * the OLD WIDE pattern is used — falling back to the old behaviour beats a
 * wrong narrowing that unregisters the phones.
 *
 * @return string[] raw host values that go into the regex
 */
function pjsipIdentifyHosts(): array
{
    $elle = trim((string) getSystemSetting('pjsip_identify_hosts', ''));
    if ($elle !== '') {
        return array_values(array_filter(array_map('trim', explode(',', $elle))));
    }

    $hosts = ['localhost', '127.0.0.1'];

    $external = trim((string) getSystemSetting('pjsip_external_ip', ''));
    if ($external !== '') { $hosts[] = $external; }
    $externalMedia = trim((string) getSystemSetting('pjsip_external_media_ip', ''));
    if ($externalMedia !== '') { $hosts[] = $externalMedia; }

    if (function_exists('net_get_interfaces')) {
        foreach ((array) net_get_interfaces() as $iface) {
            foreach ($iface['unicast'] ?? [] as $u) {
                if (!empty($u['address']) && filter_var($u['address'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $hosts[] = $u['address'];
                }
            }
        }
    }

    // Apache ServerName — masaustu telefonlarin From hostu bu (loglarda dogrulandi).
    foreach (glob('/etc/apache2/sites-enabled/*.conf') as $f) {
        $icerik = @file_get_contents($f);
        if ($icerik !== false && preg_match_all('/^\s*ServerName\s+(\S+)/mi', $icerik, $m)) {
            foreach ($m[1] as $sn) { $hosts[] = trim($sn); }
        }
    }

    // The SIP server phones are given (Provisioning → Regions: the general one and each region's),
    // e.g. sip1.example.com.
    $general = trim((string) getSystemSetting('provision_sip_server', ''));
    if ($general !== '') { $hosts[] = strtolower($general); }
    try {
        foreach (getDB()->query("SELECT sip_server FROM pbx_phone_regions WHERE sip_server NOT IN ('', 'none')")->fetchAll(PDO::FETCH_COLUMN) as $h) {
            $hosts[] = strtolower((string) $h);
        }
    } catch (\Throwable $e) {
        // Before the regions migration: no regions yet.
    }

    return array_values(array_unique(array_filter($hosts)));
}

function syncExtension($ext) {
    return syncAllExtensions();
}

/** Audio codecs of a stored codec list (the WebRTC list also holds the chosen video codecs). */
function pbxAudioCodecs(string $list, array $fallback = []): array {
    return CodecPriority::audioOnly($list, $fallback);
}

/**
 * The video codec for the `allow=` lines: none while video calls are off,
 * otherwise exactly ONE for every endpoint. Asterisk does not convert video:
 * when the two legs of a call settle on different video codecs it hangs the
 * whole call up ("Don't know how to send format h264 packets"). With one
 * codec everywhere a device that lacks it only goes without video.
 * VP8: browsers and the apps. H.264: also desk video phones.
 */
function pbxVideoCodecs(): array {
    if (getSystemSetting('video_calls_enabled', '0') !== '1') {
        return [];
    }
    $codec = getSystemSetting('video_codec', '');
    if (!in_array($codec, ['vp8', 'h264'], true)) {
        // Before 1.22 the codecs were ticked with the audio codecs.
        $old = explode(',', getSystemSetting('pjsip_codecs', ''));
        $codec = in_array('vp8', $old, true) || !in_array('h264', $old, true) ? 'vp8' : 'h264';
    }
    return [$codec];
}

/** The built-in WS transport is on (Transports page); SyncTransports writes it only then. */
function wsTransportEnabled(): bool
{
    $v = (string) (getDB()->query("SELECT data FROM pjsipsettings WHERE keyword = 'ws_enabled'")->fetchColumn() ?: '');
    return $v !== '' && $v !== '0' && strtolower($v) !== 'no';
}

function syncAllExtensions() {
    return withSyncLock('extensions', '__syncAllExtensionsBody');
}

/** Disable one endpoint using the applied config, preserving all other extensions. */
function removeLiveSipExtension(string $extension): void
{
    if (!preg_match('/^[0-9]{2,8}$/D', $extension)) {
        throw new InvalidArgumentException('Invalid extension number');
    }
    if (getenv('AIPBX_NO_ASTERISK') === '1') {
        return;
    }
    withSyncLock('extensions', static function () use ($extension): void {
        $filename = 'pjsip_endpoints.conf';
        $applied = @file_get_contents(ASTERISK_PBX_DIR . '/' . $filename);
        if (!is_string($applied)) {
            throw new RuntimeException('Cannot read the active SIP endpoint configuration');
        }
        $conf = withoutSipExtension($applied, $extension);
        // Reload on retries only when Asterisk still holds the endpoint.
        $reload = static function (): void {
            AsteriskHelper::assertReloadsOk([AsteriskHelper::reloadPJSIP()], t('sync.ctx_extensions'));
        };
        $liveCheck = static fn(): array => AsteriskHelper::execCLI('pjsip show endpoints', true);
        $hasLiveEndpoint = static fn(string $output): bool => (bool) preg_match(
            '/^\s*Endpoint:\s+' . $extension . '-(?:sip|webrtc|mob-webrtc)(?:[\/\s])/m',
            $output
        );
        if ($conf !== $applied) {
            writeConfWithRollback($filename, $conf, $reload, t('sync.ctx_extensions'));
            $endpoints = $liveCheck();
        } else {
            $endpoints = $liveCheck();
            if ($endpoints['success'] && $hasLiveEndpoint($endpoints['output'])) {
                $reload();
                $endpoints = $liveCheck();
            }
        }
        if (!$endpoints['success'] || $hasLiveEndpoint($endpoints['output'])) {
            throw new RuntimeException('The extension is still present in Asterisk');
        }
        $channels = AsteriskHelper::execCLI('core show channels concise', true);
        AsteriskHelper::assertReloadsOk([$channels], t('sync.ctx_extensions'));
        preg_match_all('#^PJSIP/' . $extension . '-(?:sip|webrtc|mob-webrtc)-[a-fA-F0-9]{8}(?=!)#m', $channels['output'], $matches);
        foreach ($matches[0] as $channel) {
            $hangup = AsteriskHelper::execCLI('channel request hangup ' . $channel);
            if (!$hangup['success'] && !str_contains($hangup['output'], 'is not a known channel')) {
                throw new RuntimeException('Could not end a call on the disabled endpoint');
            }
        }
    }, true);
}

function withoutSipExtension(string $conf, string $extension): string
{
    $prefix = preg_quote($extension, '/');
    $section = '(?:' . $prefix . '(?:-(?:sip(?:-identify)?|webrtc|mob-webrtc))?|auth' . $prefix . '-(?:sip|webrtc|mob-webrtc))';
    return preg_replace('/^\[' . $section . '\][^\r\n]*\R.*?(?=^\[|^#|^; (?:Extension [0-9]+:|Video Meeting)|\z)/ms', '', $conf) ?? $conf;
}

/**
 * User IDs whose sole provisioned desk phone requires a single SIP AOR contact
 * (e.g. NEC DT820/DT830, whose SIP stack freezes on multi-contact REGISTER 200 OK).
 *
 * @return array<int, true>
 */
function singleSipContactUserIds(PDO $db): array
{
    try {
        $rows = $db->query('SELECT user_id, model FROM pbx_phones WHERE user_id IS NOT NULL')->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return [];
    }
    $byUser = [];
    foreach ($rows as $row) {
        $uid = (int) $row['user_id'];
        if ($uid > 0) {
            $byUser[$uid][] = (string) $row['model'];
        }
    }
    $single = [];
    foreach ($byUser as $uid => $models) {
        if (count($models) === 1 && PhoneModels::requiresSingleSipContact($models[0])) {
            $single[$uid] = true;
        }
    }
    return $single;
}

function __syncAllExtensionsBody() {
    $db = getDB();
    // Fax users (extension_type='fax') never register over SIP (an incoming
    // fax lands directly in [from-trunk-fax], an outgoing fax is sent with a
    // call file) — so NO PJSIP endpoint/AOR/auth is generated for them.
    $users = $db->query("SELECT id, extension, full_name, sip_password, sip_auth_digest, sip_send_pai, cid_internal, cid_external, pickup_group, pbx_language, record_policy, role, outbound_group, permission_group_id, voicemail_enabled FROM sys_users WHERE extension IS NOT NULL AND extension != '' AND is_active = 1 AND extension_type = 'sip' ORDER BY extension ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);

    // Two `sys_users` rows can share one extension — an imported account plus one
    // re-created by hand, say. The loop below writes a full endpoint/auth/identify
    // set for every row, and PJSIP rejects the *whole* file when an object is
    // defined twice ("configuration contains a duplicate object"): the reload
    // fails and the box runs with no endpoints at all, so every phone unregisters,
    // not only the duplicated extension. Keep the first row per extension — the
    // id ASC in the ORDER BY above makes that choice stable between runs — and log
    // the rows left out, because dropping them silently is how the duplicate
    // stays invisible.
    $unique = [];
    $kept_id = [];
    foreach ($users as $row) {
        $key = preg_replace('/[^0-9]/', '', (string)$row['extension']);
        // A non-numeric extension generates no endpoint below, so it cannot
        // collide with another row; pass it through untouched.
        if ($key === '') {
            $unique[] = $row;
            continue;
        }
        if (isset($kept_id[$key])) {
            error_log("syncAllExtensions: extension {$key} appears in more than one user row"
                . " — keeping user id {$kept_id[$key]}, skipping id {$row['id']}");
            continue;
        }
        $kept_id[$key] = $row['id'];
        $unique[] = $row;
    }
    $users = $unique;

    // Video codecs only while video calls are on (Admin -> Asterisk -> Video).
    $video_codecs = pbxVideoCodecs();
    $webrtc_codecs = implode(',', array_merge(pbxAudioCodecs(getSystemSetting('pjsip_codecs', CodecPriority::DEFAULT_WEBRTC), ['opus']), $video_codecs));
    $wired_codecs = implode(',', array_merge(pbxAudioCodecs(getSystemSetting('pjsip_wired_codecs', CodecPriority::DEFAULT_WIRED), ['g722', 'alaw', 'ulaw', 'g729']), $video_codecs));
    $direct_media = getSystemSetting('pjsip_direct_media', 'no') === 'yes' ? 'yes' : 'no';
    $rtp_symmetric = getSystemSetting('pjsip_rtp_symmetric', 'yes') === 'no' ? 'no' : 'yes';
    $use_ptime = getSystemSetting('pjsip_use_ptime', 'no') === 'yes' ? 'yes' : 'no';
    $qualify_frequency = intval(getSystemSetting('pjsip_qualify_frequency', '60'));
    $qualify_frequency_mobile = intval(getSystemSetting('pjsip_qualify_frequency_mobile', '0'));

    $conf = "; ==========================================================\n";
    $conf .= "; Master PJSIP Endpoints Configuration (Auto-generated by AI PBX via sip Key-Value DB)\n";
    $conf .= "; ==========================================================\n\n";

    // 1. Base Templates
    // Standard SIP devices (desk phone, classic softphone): NO DTLS/ICE/AVPF
    $conf .= "[endpoint-sip](!)\n";
    $conf .= "type=endpoint\n";
    $conf .= "context=from-internal-pbx\n";
    $conf .= "disallow=all\n";
    $conf .= "allow={$wired_codecs}\n";
    // No transport= here: a call to the phone goes back over the transport it registered on. With
    // transport-udp a phone on TCP or TLS registered fine and never got a call (measured,
    // PJSIP_ETPNOTSUITABLE). An extension can still name one (ExtensionSipOptions).
    $conf .= "identify_by=auth_username,username\n";
    $conf .= "rtp_symmetric={$rtp_symmetric}\n";
    $conf .= "use_ptime={$use_ptime}\n";
    $conf .= "rewrite_contact=yes\n";
    $conf .= "force_rport=yes\n";
    $conf .= "direct_media=no\n";
    $conf .= "dtmf_mode=rfc4733\n";
    $conf .= "rtp_timeout=60\n";
    // Some desk phones (NEC DT700/DT800) show the Contact user, "asterisk", as the caller
    // unless this header names the caller. Measured on a DT710. Without trust_id_outbound
    // a caller who hides their number stays hidden.
    $conf .= "send_pai=yes\n";
    $conf .= "rtp_timeout_hold=300\n\n";

    // WebRTC (browser/WSS) clients: DTLS-SRTP, ICE, AVPF
    $conf .= "[endpoint-wss](!)\n";
    $conf .= "type=endpoint\n";
    $conf .= "context=from-internal-pbx\n";
    $conf .= "disallow=all\n";
    $conf .= "allow={$webrtc_codecs}\n";
    // Only while the WS transport exists: switched off, every call to a web
    // phone logged "Unable to retrieve PJSIP transport 'transport-ws'". The web
    // phone's own WebSocket connection carries the call either way.
    if (wsTransportEnabled()) {
        $conf .= "transport=transport-ws\n";
    }
    $conf .= "identify_by=auth_username,username\n";
    $conf .= "dtmf_mode=rfc4733\n";
    // With video on, no RTP timeout here: WebRTC bundles audio and video on one
    // port and Asterisk never sees the video stream as active, so it would hang
    // up every video call after rtp_timeout ("lack of video RTP activity"), as
    // well as a video call answered with audio only. Dead calls still end
    // through SIP session timers (the web phone and the apps refresh them).
    $wss_timeout = $video_codecs ? 0 : 30;
    $conf .= "rtp_timeout={$wss_timeout}\n";
    $conf .= "rtp_timeout_hold=" . ($video_codecs ? 0 : 300) . "\n";
    $conf .= "webrtc=yes\n";
    $conf .= "max_audio_streams=10\n";
    $conf .= "max_video_streams=10\n";
    $conf .= "rtcp_mux=yes\n";
    $conf .= "direct_media={$direct_media}\n";
    $conf .= "media_use_received_transport=yes\n";
    $conf .= "ice_support=yes\n";
    $conf .= "use_avpf=yes\n";
    $conf .= "media_encryption=dtls\n";
    $conf .= "dtls_verify=fingerprint\n";
    $conf .= "dtls_setup=actpass\n";
    $conf .= "dtls_cert_file=" . PJSIP_DTLS_CERT . "\n";
    $conf .= "dtls_ca_file=" . PJSIP_DTLS_CERT . "\n";
    $conf .= "rtp_symmetric={$rtp_symmetric}\n";
    $conf .= "use_ptime={$use_ptime}\n";
    $conf .= "rewrite_contact=yes\n";
    $conf .= "force_rport=yes\n\n";

    $conf .= "[auth-userpass](!)\n";
    $conf .= "type=auth\n";
    $conf .= "auth_type=userpass\n\n";

    // Dual-endpoint AOR isolation: every endpoint is bound ONLY to its own AOR.
    // NO cross binding: PJSIP_DIAL_CONTACTS(<ext>-sip) scans ALL AORs of the
    // endpoint; if the -sip endpoint were bound to the -webrtc AOR, the
    // webphone contact would be dialed with the DTLS-less endpoint config and
    // the browser would fail with "Called with SDP without DTLS fingerprint".
    // Parallel ringing comes from the dialplan joining C_SIP & C_WEB.
    // (remove_existing=no → a second device of the same kind does not delete the first)
    $conf .= "[aor-dual](!)\n";
    $conf .= "type=aor\n";
    $conf .= "max_contacts=10\n";
    $conf .= "remove_existing=no\n";
    $conf .= "default_expiration=1800\n";
    $conf .= "maximum_expiration=3600\n";
    $conf .= "minimum_expiration=60\n";
    $conf .= "qualify_frequency={$qualify_frequency}\n\n";

    // Mobile WebRTC AOR template (M6):
    // One mobile device; when a new connection arrives the old dead contact is removed at once
    $conf .= "[aor-mobile](!)\n";
    $conf .= "type=aor\n";
    $conf .= "max_contacts=1\n";
    $conf .= "remove_existing=yes\n";
    $conf .= "default_expiration=1800\n";
    $conf .= "maximum_expiration=3600\n";
    $conf .= "minimum_expiration=60\n";
    $conf .= "qualify_frequency={$qualify_frequency_mobile}\n\n";

    // 2. Active Extension Endpoints (Driven by `sip` Key-Value Data)
    // Identify bloklarinda kabul edilecek From host'lari (tek sefer hesaplanir).
    $identify_hosts = array_values(array_filter(array_map(
        static fn(string $h): string => preg_replace('/[^A-Za-z0-9.:_-]/', '', $h) ?? '',
        pjsipIdentifyHosts()
    )));
    $identify_host_re = implode('|', array_map(static function (string $h): string {
        return str_replace('.', '\\.', $h);
    }, $identify_hosts));

    $active_perm_groups = array_flip(array_map('intval', $db->query('SELECT id FROM pbx_permission_groups WHERE is_active = 1')->fetchAll(PDO::FETCH_COLUMN)));
    $single_sip_contact_users = singleSipContactUserIds($db);
    $has_noauth_endpoint = false;

    foreach ($users as $u) {
        $ext = preg_replace('/[^0-9]/', '', (string)$u['extension']);
        if ($ext === '') continue;
        $name = toCleanAscii($u['full_name']);
        // Prompts on this extension's own phones (voicemail menu, feature codes) in its language.
        $lang_line = in_array((string) ($u['pbx_language'] ?? ''), getAvailableLanguages(), true) ? "language={$u['pbx_language']}\n" : '';
        // The user's recording choice travels on their calls (outbound routes and calls to extensions read it).
        if (in_array($u['record_policy'] ?? '', ['always', 'never'], true)) {
            $lang_line .= "set_var=AIPBX_REC_POLICY={$u['record_policy']}\n";
        }

        // Fetch settings from `sip` table (or fallback to sync)
        $sip_map = SIPHelper::getSettingsMap($ext);
        if (empty($sip_map)) {
            SIPHelper::syncExtensionToSIP($ext, $u['full_name'], $u['sip_password'], $u['sip_auth_digest'] ?? 1);
            $sip_map = SIPHelper::getSettingsMap($ext);
        }

        // No password at all (desk phone without digest auth): the web and mobile
        // accounts still need one, and the old fallback was 'Pass<extension>!',
        // which anyone could guess. A random one is kept on the user instead;
        // the web phone and the mobile app read it from there.
        // (It was reached when the number of such an extension was changed: the
        // new number's `sip` rows had no secret.) The user row also carries the
        // secret in use, or the web phone was handed an empty password.
        if (empty($u['sip_password'])) {
            $u['sip_password'] = !empty($sip_map['secret']) ? (string) $sip_map['secret'] : SIPHelper::generateStrongSIPPassword();
            $db->prepare('UPDATE sys_users SET sip_password = ? WHERE id = ?')->execute([$u['sip_password'], (int) $u['id']]);
        }
        $secret = confValue(!empty($sip_map['secret']) ? $sip_map['secret'] : $u['sip_password']);
        $auth_digest = isset($u['sip_auth_digest']) ? (intval($u['sip_auth_digest']) === 1) : true;
        if (isset($sip_map['auth_digest']) && !isset($u['sip_auth_digest'])) {
            $auth_digest = !in_array(strtolower($sip_map['auth_digest']), ['no', '0', 'false', 'off'], true);
        }
        // The user's outbound route group decides the context. Group 1 (the
        // default) keeps the old name, so no endpoint's context changes on
        // installs without groups. Other groups go to their own context and see
        // only that group's outbound routes.
        //
        // A context set by hand in the sip table wins (an escape hatch for
        // special cases).
        $group = max(1, intval($u['outbound_group'] ?? 1));
        $stored_ctx = trim($sip_map['context'] ?? '');

        // Ingress contexts per device origin (Desktop, Mobile, Web).
        // Custom context entered explicitly in `sip` table wins only if it is
        // not one of the default or generated PBX contexts (V3-01).
        $isDefaultOrGeneratedContext = empty($stored_ctx)
            || $stored_ctx === 'from-internal-pbx'
            || preg_match('/^from-internal-g\d+$/', $stored_ctx)
            || preg_match('/^from-internal-(desktop|mobile|web)(-\d+)?$/', $stored_ctx);

        if ($isDefaultOrGeneratedContext) {
            $sip_context = ($group > 1) ? "from-internal-desktop-{$group}" : 'from-internal-desktop';
            $mob_context = ($group > 1) ? "from-internal-mobile-{$group}" : 'from-internal-mobile';
            $web_context = ($group > 1) ? "from-internal-web-{$group}" : 'from-internal-web';
        } else {
            $sip_context = $stored_ctx;
            $mob_context = $stored_ctx;
            $web_context = $stored_ctx;
        }

        $callerid = !empty($sip_map['callerid']) ? (string) $sip_map['callerid'] : "\"{$name}\" <{$ext}>";
        $callerid = preg_replace('/[\x00-\x1F\x7F;]/', '', $callerid) ?? "\"{$name}\" <{$ext}>";
        // The stored value may hold the name too: a quote inside it ends the name early.
        if (preg_match('/^"(.*)"\s*<([^<>]*)>$/', $callerid, $cidParts)) {
            $callerid = '"' . str_replace(['"', '\\'], '', $cidParts[1]) . '" <' . preg_replace('/[^0-9A-Za-z+*#._-]/', '', $cidParts[2]) . '>';
        }
        $max_contacts = !empty($sip_map['max_contacts']) ? $sip_map['max_contacts'] : '5';

        // The user's internal/external call CID preferences are embedded into
        // the endpoint as channel variables; [from-internal-outbound] applies
        // one of them as CALLERID(num) depending on the route type (see
        // SyncDialplan.php).
        $cid_internal = cleanRoutePrefix((string) ($u['cid_internal'] ?? ''));
        $cid_external = cleanRoutePrefix((string) ($u['cid_external'] ?? ''));
        $role = preg_replace('/[^a-zA-Z0-9_-]/', '', trim((string) ($u['role'] ?? ''))) ?? '';
        // Only an active group has its perm-group-N context (SyncPermissions);
        // a disabled or deleted group means no restriction, not a dead end.
        $perm_group = intval($u['permission_group_id'] ?? 1);
        if (!isset($active_perm_groups[$perm_group])) {
            $perm_group = 1;
        }
        $set_vars = "set_var=CID_INTERNAL={$cid_internal}\nset_var=CID_EXTERNAL={$cid_external}\nset_var=__CID_INTERNAL={$cid_internal}\nset_var=__CID_EXTERNAL={$cid_external}\nset_var=USER_ROLE={$role}\nset_var=PERMISSION_GROUP_ID={$perm_group}\n";

        // For group pickup: extensions in the same pickup_group can pick up
        // each other's ringing call with *20 (see SyncFeatureCodes.php).
        $pickup_group = preg_replace('/[^A-Za-z0-9_-]/', '', trim($u['pickup_group'] ?? '')) ?? '';
        $pickup_lines = '';
        if ($pickup_group !== '') {
            $pickup_lines = "named_call_group={$pickup_group}\nnamed_pickup_group={$pickup_group}\n";
        }

        $conf .= "; Extension {$ext}: {$name} (Dual-Endpoint: standard SIP + WebRTC)\n";
        $conf .= "[{$ext}-sip](endpoint-sip)\n";
        if ($auth_digest) {
            $conf .= "auth=auth{$ext}-sip\n";
        } else {
            // Digest auth disabled (legacy LAN desk phone): restrict source IP to local/private networks.
            $has_noauth_endpoint = true;
            $conf .= "acl=aipbx-noauth-lan-acl\n";
        }
        $conf .= "aors={$ext}-sip,{$ext}\n";
        $conf .= "context={$sip_context}\n";
        $conf .= "callerid={$callerid}\n";
        $conf .= $lang_line;
        // On in the template; the extension's own setting can turn it off.
        if (isset($u['sip_send_pai']) && (int) $u['sip_send_pai'] === 0) {
            $conf .= "send_pai=no\n";
        }
        $conf .= $set_vars;
        $conf .= "set_var=TRANSFER_CONTEXT={$sip_context}\n";
        $conf .= "set_var=AIPBX_CLIENT_TYPE=desktop\n";
        $conf .= $pickup_lines;
        // Voicemail lamp on desk phones (MWI): new messages are signalled to
        // the phone. A mailboxes value set by hand in the `sip` table wins.
        if (!empty($u['voicemail_enabled']) && empty($sip_map['mailboxes'])) {
            $conf .= "mailboxes={$ext}@default\n";
        }

        $conf .= ExtensionSipOptions::endpointLines($sip_map);

        // Pass-through any extra custom PJSIP parameters stored in `sip` table.
        // WebRTC-specific keys (dtls/ice/avpf/direct_media) are NEVER written to
        // the standard SIP endpoint — desk phones are incompatible with them.
        $ignore_keys = [
            'send_pai', 'type', 'account', 'secret', 'context', 'callerid', 'transport',
            'max_contacts', 'remove_existing', 'auth_digest', 'auth', 'aors', 'acl',
            'allow_transfer', 'identify_by', 'set_var',
        ];
        $sip_blocked = [
            'disallow', 'allow', 'rtp_symmetric', 'rewrite_contact', 'force_rport',
            'direct_media', 'ice_support', 'use_avpf', 'media_encryption',
            'media_encryption_optimistic', 'dtls_verify', 'dtls_setup',
            'dtls_cert_file', 'dtls_ca_file', 'dtls_rekey', 'force_avp'
        ];
        foreach ($sip_map as $k => $v) {
            $kClean = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $k) ?? '';
            if ($kClean === '' || in_array($kClean, $ignore_keys, true) || $v === '' || ExtensionSipOptions::isOwnKey($kClean)) continue;
            if (!in_array($kClean, $sip_blocked, true)) {
                $conf .= $kClean . "=" . confValue(toCleanAscii($v)) . "\n";
            }
        }
        $conf .= "\n";

        $conf .= "[{$ext}-webrtc](endpoint-wss)\n";
        $conf .= "auth=auth{$ext}-webrtc\n";
        $conf .= "aors={$ext}-webrtc\n";
        $conf .= "context={$web_context}\n";
        $conf .= "callerid={$callerid}\n";
        $conf .= $lang_line;
        $conf .= $set_vars;
        $conf .= "set_var=TRANSFER_CONTEXT={$web_context}\n";
        $conf .= "set_var=AIPBX_CLIENT_TYPE=web\n";
        $conf .= $pickup_lines . "\n";

        $conf .= "[{$ext}-mob-webrtc](endpoint-wss)\n";
        $conf .= "auth=auth{$ext}-mob-webrtc\n";
        $conf .= "aors={$ext}-mob-webrtc\n";
        $conf .= "context={$mob_context}\n";
        $conf .= "callerid={$callerid}\n";
        $conf .= $lang_line;
        $conf .= $set_vars;
        $conf .= "set_var=TRANSFER_CONTEXT={$mob_context}\n";
        $conf .= "set_var=AIPBX_CLIENT_TYPE=mobile\n";
        $conf .= $pickup_lines . "\n";

        if ($auth_digest) {
            $conf .= "[auth{$ext}-sip](auth-userpass)\n";
            $conf .= "username={$ext}\n";
            $conf .= "password={$secret}\n\n";
        }

        // Standard SIP devices (desk/hardware phones, PhonerLite etc.) send the
        // plain <extension> as username instead of <extension>-sip. The identify
        // block is always added so Asterisk PJSIP can match the extension in
        // the incoming From header (e.g. "3001") to the right endpoint.
        //
        // The host part is limited to the PBX's own addresses (2026-09-05,
        // bulgu2.md B2-3) — see pjsipIdentifyHosts() for the reason and the
        // measurement. With an empty list it falls back to the old wide pattern.
        $conf .= "[{$ext}-sip-identify]\n";
        $conf .= "type=identify\n";
        $conf .= "endpoint={$ext}-sip\n";
        if (!empty($identify_host_re)) {
            $conf .= "match_header=From: /<?sip:{$ext}@({$identify_host_re})/\n\n";
        } else {
            $conf .= "match_header=From: /<?sip:{$ext}[@:]/\n\n";
        }

        $conf .= "[auth{$ext}-webrtc](auth-userpass)\n";
        $conf .= "username={$ext}-webrtc\n";
        $conf .= "password={$secret}\n\n";

        $conf .= "[auth{$ext}-mob-webrtc](auth-userpass)\n";
        $conf .= "username={$ext}-mob-webrtc\n";
        $conf .= "password={$secret}\n\n";

        // The old logic ("use the value if it is above 10, otherwise 10") made
        // 10 a FLOOR that could not be undercut — even when the admin wanted to
        // limit an extension to fewer simultaneous devices (e.g. 2) on purpose,
        // it was always raised to 10 (found in the 2026-08-21 audit). Now any
        // positive configured value is used as is; only a missing/invalid
        // (0 or negative) value falls back to 10.
        $max_c = (intval($max_contacts) > 0) ? intval($max_contacts) : 10;
        // Single-contact SIP desk phones (e.g. NEC DT820/DT830) freeze on a multi-contact
        // REGISTER 200 OK after reboot; cap only their SIP AORs and evict the stale binding
        // immediately while keeping WebRTC/mobile AORs untouched. Any explicit max_contacts=1
        // also needs remove_existing=yes so a rebooting phone is not locked out with 403.
        $sip_max_c = isset($single_sip_contact_users[(int) $u['id']]) ? 1 : $max_c;
        $webrtc_remove = $max_c === 1 ? "remove_existing=yes\n" : '';
        $sip_remove = $sip_max_c === 1 ? "remove_existing=yes\n" : '';
        $conf .= "[{$ext}-webrtc](aor-dual)\nmax_contacts={$max_c}\n{$webrtc_remove}\n";
        $conf .= "[{$ext}-mob-webrtc](aor-mobile)\n\n";
        $qualify = ExtensionSipOptions::qualifyFrequency($sip_map);
        $conf .= "[{$ext}-sip](aor-dual)\nmax_contacts={$sip_max_c}\n{$sip_remove}" . ($qualify !== '' ? "qualify_frequency={$qualify}\n" : '') . "\n";
        $conf .= "[{$ext}](aor-dual)\nmax_contacts={$sip_max_c}\n{$sip_remove}\n";
    }

    if ($has_noauth_endpoint) {
        $conf .= "; LAN/Localnet ACL for extensions with SIP digest auth disabled\n";
        $conf .= "[aipbx-noauth-lan-acl]\n";
        $conf .= "type=acl\n";
        $conf .= "deny=0.0.0.0/0\n";
        $conf .= "deny=::/0\n";
        $permits = [
            '127.0.0.0/8',
            '::1/128',
            '10.0.0.0/8',
            '172.16.0.0/12',
            '192.168.0.0/16',
        ];
        try {
            $pjsipRows = $db->query("SELECT keyword, data FROM pjsipsettings WHERE keyword LIKE 'localnet_%' OR keyword LIKE 'netmask_%'")->fetchAll(PDO::FETCH_KEY_PAIR);
            for ($i = 0; isset($pjsipRows["localnet_{$i}"]); $i++) {
                $net = trim((string) $pjsipRows["localnet_{$i}"]);
                $mask = trim((string) ($pjsipRows["netmask_{$i}"] ?? '255.255.255.0'));
                if ($net !== '' && filter_var($net, FILTER_VALIDATE_IP) !== false
                    && (preg_match('/^\d{1,3}$/', $mask) || filter_var($mask, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false)) {
                    $permits[] = "{$net}/{$mask}";
                }
            }
        } catch (\Throwable $e) {
            // Keep default RFC1918 + loopback permits if pjsipsettings is unavailable.
        }
        foreach (array_values(array_unique($permits)) as $permit) {
            $conf .= "permit={$permit}\n";
        }
        $conf .= "\n";
    }

    // 3. Dedicated WebRTC endpoint for /meet/{token} browser conference participants.
    // Strictly isolated to [app-meeting-guest]: guests reach only the room of a meeting their
    // token is valid for, and can never place outbound or internal extension calls.
    $guest_audio = pbxAudioCodecs(getSystemSetting('pjsip_codecs', CodecPriority::DEFAULT_WEBRTC), ['opus']);
    $guest_video = $video_codecs ?: ['vp8', 'h264'];
    $guest_codecs = implode(',', array_unique(array_merge($guest_audio, $guest_video)));
    $guest_secret = getMeetingGuestSipSecret();

    $conf .= "; Video Meeting Guest WebRTC Endpoint (isolated to app-meeting-guest)\n";
    $conf .= "[meeting-guest](endpoint-wss)\n";
    $conf .= "auth=auth-meeting-guest\n";
    $conf .= "context=app-meeting-guest\n";
    $conf .= "allow_transfer=no\n";
    $conf .= "disallow=all\n";
    $conf .= "allow={$guest_codecs}\n";
    // No RTP timeout: bundled WebRTC video looks inactive to Asterisk, which would hang up every
    // participant after it ("lack of video RTP activity"). A browser that vanishes sends no BYE
    // and would keep its seat for good, so it is found by session timers (the page refreshes them).
    $conf .= "rtp_timeout=0\n";
    $conf .= "rtp_timeout_hold=0\n";
    $conf .= "timers=yes\n";
    $conf .= "timers_min_se=90\n";
    $conf .= "timers_sess_expires=120\n";
    $conf .= "set_var=AIPBX_CLIENT_TYPE=web-guest\n\n";

    $conf .= "[auth-meeting-guest](auth-userpass)\n";
    $conf .= "username=meeting-guest\n";
    $conf .= "password={$guest_secret}\n\n";

    $ok = writeConfWithRollback("pjsip_endpoints.conf", $conf, function() {
        AsteriskHelper::assertReloadsOk([
            AsteriskHelper::reloadPJSIP(),
            AsteriskHelper::reloadDialplan(),
        ], t('sync.ctx_extensions'));
    }, t('sync.ctx_extensions'));

    // Clean up old individual files only after the consolidated config reloads cleanly.
    $old_files = glob(ASTERISK_PBX_DIR . '/pjsip_ext_*.conf');
    if (is_array($old_files)) {
        foreach ($old_files as $f) {
            FileHelper::deleteFile($f);
        }
    }
    FileHelper::deleteFile(ASTERISK_PBX_DIR . '/pjsip_00_template.conf');

    return $ok;
}

