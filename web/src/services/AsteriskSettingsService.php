<?php
require_once __DIR__ . '/../asterisk_sync.php';
require_once __DIR__ . '/CodecPriority.php';
require_once __DIR__ . '/NetworkSettingsService.php';
require_once __DIR__ . '/PortRegistry.php';

/**
 * Asterisk (PBX) advanced settings service
 */
class AsteriskSettingsService {
    public static function defaults(): array
    {
        return [
            // Section 1: PJSIP & SIP
            'pjsip_wss_port' => '8089',
            'pjsip_udp_port' => '5060',
            'pjsip_tls_port' => '5061',
            'pjsip_tls_domain' => '',
            'pjsip_tls_method' => 'tlsv1_2',
            'pjsip_tls_verify_server' => 'no',
            'pjsip_external_ip' => '',
            'pjsip_local_net' => '192.168.1.0/24',
            'pjsip_codecs' => 'opus',
            'pjsip_wired_codecs' => 'g722,alaw,ulaw,g729',
            'pjsip_user_agent' => 'Asterisk PBX',
            'pjsip_direct_media' => 'no',
            'pjsip_rtp_symmetric' => 'yes',
            'pjsip_use_ptime' => 'no',
            'codecs_genericplc_on_equal_codecs' => 'false',
            'pjsip_qualify_frequency' => '60',
            'pjsip_internal_dial_timeout' => '30',
            'pjsip_external_dial_timeout' => '60',

            // RTP (media) settings — written to /etc/asterisk/rtp.conf by
            // SyncRtpSettings. rtp_strict: Asterisk SILENTLY drops RTP coming
            // from a source OTHER than the remote address/port it learned; if
            // the far PBX sends media from an unexpected port this produces a
            // "no audio" complaint and leaves no trace in the log. Put in the
            // panel so it can be switched off for diagnosis (2026-09-01). The
            // port range MUST NOT overlap coturn's (13479-14999).
            'rtp_start'  => '10000',
            'rtp_end'    => '12999',
            'rtp_strict' => 'yes',

            // T.38 UDPTL (fax media) settings — written to /etc/asterisk/udptl.conf by SyncUdptlSettings.
            'udptl_start'       => '4100',
            'udptl_end'         => '4999',
            'udptl_checksums'   => 'yes',
            'udptl_fec_entries' => '3',
            'udptl_fec_span'    => '3',

            // Brand & logo settings live on a separate page now (src/brand_settings.php)

            // Softphone ring/ringback tone (empty = the default file in header_phone.js)
            'webrtc_ring_incoming' => '',
            'webrtc_ring_outgoing' => '',

            // Video calls (WebRTC video). OFF by default: video uses many times
            // the bandwidth of audio and should not be enabled before the
            // organisation's network is ready. When off, the softphone never
            // shows the "Video call" button and incoming video offers are
            // answered as audio. Resolution/fps are not hard-coded but managed
            // here (passed to header_phone.js as a getUserMedia constraint).
            'video_calls_enabled'  => '0',
            // One video codec for all endpoints (SyncExtensions::pbxVideoCodecs).
            'video_codec'          => 'vp8',
            'video_max_resolution' => '1280x720',
            'video_max_framerate'  => '24',

            // System default spoken prompt language (used when the inbound
            // route/IVR/queue sets no language of its own). Written to
            // /etc/asterisk/asterisk.conf by syncDefaultLanguage() — CAUTION:
            // unlike every other setting it takes effect only after a FULL
            // Asterisk restart, a "reload" is not enough (see asterisk_sync.php).
            'system_default_language' => 'en',

            // Answering Machine Detection (AMD) global defaults (passed to Asterisk AMD() application)
            'amd_initial_silence'         => '2500',
            'amd_greeting'                => '1500',
            'amd_after_greeting_silence'  => '800',
            'amd_total_analysis_time'     => '5000',
            'amd_min_word_length'         => '100',
            'amd_between_words_silence'   => '50',
            'amd_maximum_number_of_words' => '2',
            'amd_silence_threshold'       => '256',
            'status_prompt_busy'       => '0',
            'status_prompt_noanswer'   => '0',
            'status_prompt_unavail'    => '0',

            // SIP Timers & Max-Forwards (Roadmap 2.5)
            'pjsip_max_forwards' => '70',
            'pjsip_timer_t1' => '500',
            'pjsip_timer_b' => '32000',

            // Jitter Buffer (Roadmap 2.5)
            'jitterbuffer_enabled' => '1',
            'jitterbuffer_max_size' => '200',
            'jitterbuffer_initial_size' => '100',

            // Night Restart Window (Roadmap 2.5)
            'night_restart_enabled' => '0',
            'night_restart_window_start' => '03:00',
            'night_restart_window_end' => '05:00',

            // Failed Registration Threshold & ACL Alarm (Roadmap 2.6)
            'failed_reg_threshold' => '10',
            'failed_reg_acl_enabled' => '0',
            'failed_reg_acl_duration_min' => '60',

            // 10-Minute SIP Debug
            'sip_debug_until' => '0',

            // Call Center SLA target (seconds; 5–300 s, default 20 s)
            'cc_sla_threshold_seconds' => '20',
        ];
    }

    /**
     * Build the 8-argument string for Asterisk's `AMD(...)` dialplan application
     * from the saved global PBX settings.
     */
    public static function amdDialplanArgs(): string
    {
        $defs = self::defaults();
        $initial   = max(250, min(15000, (int)getSystemSetting('amd_initial_silence', $defs['amd_initial_silence'])));
        $greeting  = max(250, min(15000, (int)getSystemSetting('amd_greeting', $defs['amd_greeting'])));
        $after     = max(100, min(10000, (int)getSystemSetting('amd_after_greeting_silence', $defs['amd_after_greeting_silence'])));
        $total     = max(1000, min(30000, (int)getSystemSetting('amd_total_analysis_time', $defs['amd_total_analysis_time'])));
        $minWord   = max(20, min(2000, (int)getSystemSetting('amd_min_word_length', $defs['amd_min_word_length'])));
        $between   = max(10, min(2000, (int)getSystemSetting('amd_between_words_silence', $defs['amd_between_words_silence'])));
        $maxWords  = max(1, min(20, (int)getSystemSetting('amd_maximum_number_of_words', $defs['amd_maximum_number_of_words'])));
        $threshold = max(1, min(32767, (int)getSystemSetting('amd_silence_threshold', $defs['amd_silence_threshold'])));

        return "{$initial},{$greeting},{$after},{$total},{$minWord},{$between},{$maxWords},{$threshold}";
    }

    /**
     * @return array{success:bool, message?:string, error?:string}
     */
    public static function saveSettings(array $post): array
    {
        if (!verifyCSRFToken($post['csrf_token'] ?? '')) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }

        $db = getDB();
        $addresses = array_intersect_key($post, array_flip(NetworkSettingsService::SERVER_KEYS));
        $currentAddresses = NetworkSettingsService::serverSettings();
        $submittedAddresses = $addresses + $currentAddresses;
        $addressChanges = null;
        if ($submittedAddresses != $currentAddresses) {
            try {
                $validated = NetworkSettingsService::validateServer($submittedAddresses);
                $addressChanges = $validated != $currentAddresses ? $validated : null;
            } catch (Exception $e) {
                return ['success' => false, 'error' => $e->getMessage()];
            }
        }
        // Codec names are written straight into the `allow=` line of the pjsip
        // endpoints (SyncExtensions.php) and also define provisioning priority.
        // The raw POST values go through a whitelist while strictly preserving
        // the admin's chosen priority order. Video codecs (vp8/h264) only make
        // sense on the WebRTC side: desk SIP phones do no video.
        $submitted_codecs = isset($post['codecs'])
            ? CodecPriority::normalizeWebrtc($post['codecs'])
            : CodecPriority::DEFAULT_WEBRTC;
        $submitted_wired_codecs = isset($post['wired_codecs'])
            ? CodecPriority::normalizeWired($post['wired_codecs'])
            : CodecPriority::DEFAULT_WIRED;

        // SIP listening ports are owned by System -> Transports (TransportService).
        // Only validate and persist them here when explicitly submitted by a caller,
        // so saving PBX Settings never overwrites ports managed on /transports.
        $explicitPorts = [];
        $portProtos = ['pjsip_udp_port' => 'udp', 'pjsip_tls_port' => 'tls', 'pjsip_wss_port' => 'wss'];
        foreach ($portProtos as $portKey => $proto) {
            if (array_key_exists($portKey, $post)) {
                $val = filter_var(trim((string) $post[$portKey]), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
                if ($val === false) {
                    return ['success' => false, 'error' => 'Invalid PJSIP port (1-65535).'];
                }
                if ($proto === 'udp' || $proto === 'tls') {
                    $others = [];
                    foreach (PortRegistry::builtinTransports() as $b) {
                        if ($b['key'] !== $proto && $b['enabled']) {
                            $others[] = ['name' => $b['name'], 'protocol' => $b['protocol'], 'port' => $b['port']];
                        }
                    }
                    foreach (PortRegistry::customTransports() as $c) {
                        $others[] = ['name' => (string) $c['name'], 'protocol' => (string) $c['protocol'], 'port' => (int) $c['port']];
                    }
                    $prob = PortRegistry::transportPortProblem((int) $val, $proto, $others, PortRegistry::mediaRanges());
                    if ($prob !== '') {
                        return ['success' => false, 'error' => $prob];
                    }
                } elseif (in_array((int) $val, [21, 22, 25, 53, 67, 69, 80, 123, 389, 443, 514, 636, 3306, 3478, 5038, 5349, 8443, 15349, 41641], true)) {
                    return ['success' => false, 'error' => 'Invalid PJSIP port: reserved by another system service.'];
                }
                $explicitPorts[$portKey] = (string) $val;
            }
        }

        $tls_domain_val = trim(preg_replace('/[\r\n]+/', '', (string)($post['pjsip_tls_domain'] ?? '')));
        if ($tls_domain_val !== '' && !preg_match('/^[a-zA-Z0-9.\-_]+$/', $tls_domain_val)) {
            return ['success' => false, 'error' => t('asterisk_settings.err_tls_domain', 'Invalid TLS domain name.')];
        }

        $raw_tls_method = trim((string) ($post['pjsip_tls_method'] ?? ''));
        if ($raw_tls_method === 'tlsv1_2,tlsv1_3') {
            $raw_tls_method = 'default';
        }
        $allowed_tls_methods = ['tlsv1_2', 'default', 'tlsv1_3'];
        $tls_method_val = in_array($raw_tls_method, $allowed_tls_methods, true)
            ? $raw_tls_method
            : 'tlsv1_2';

        $new_settings = $explicitPorts + [
            'pjsip_tls_domain' => $tls_domain_val,
            'pjsip_tls_method' => $tls_method_val,
            'pjsip_tls_verify_server' => (!empty($post['pjsip_tls_verify_server']) && in_array($post['pjsip_tls_verify_server'], ['yes', '1', 'no', '0'], true))
                ? (($post['pjsip_tls_verify_server'] === 'yes' || $post['pjsip_tls_verify_server'] === '1') ? 'yes' : 'no')
                : 'no',
            'pjsip_codecs' => $submitted_codecs,
            'pjsip_wired_codecs' => $submitted_wired_codecs,
            // SIP User-Agent/Server header (pjsip.conf [global] user_agent) —
            // made configurable so the admin decides which version/product
            // information we reveal (2026-08-31, user request). CR/LF is
            // stripped: it goes into a raw SIP header, accepting line breaks
            // would allow header injection.
            'pjsip_user_agent' => preg_replace('/[\r\n]+/', ' ', trim($post['pjsip_user_agent'] ?? 'Asterisk PBX')),
            'pjsip_direct_media' => (($post['pjsip_direct_media'] ?? 'no') === 'yes') ? 'yes' : 'no',
            'pjsip_rtp_symmetric' => (($post['pjsip_rtp_symmetric'] ?? 'yes') === 'no') ? 'no' : 'yes',
            'pjsip_use_ptime' => (($post['pjsip_use_ptime'] ?? 'no') === 'yes') ? 'yes' : 'no',
            'codecs_genericplc_on_equal_codecs' => (($post['codecs_genericplc_on_equal_codecs'] ?? 'false') === 'true') ? 'true' : 'false',
            'pjsip_qualify_frequency' => max(0, intval($post['pjsip_qualify_frequency'] ?? 60)),
            'pjsip_internal_dial_timeout' => max(5, min(120, intval($post['pjsip_internal_dial_timeout'] ?? 30))),
            'pjsip_external_dial_timeout' => max(5, min(180, intval($post['pjsip_external_dial_timeout'] ?? 60))),

            // Video calls. The resolution is NOT free text: it goes straight
            // into the getUserMedia constraint, so it stays within the whitelist.
            'video_calls_enabled' => !empty($post['video_calls_enabled']) ? '1' : '0',
            'video_codec' => in_array($post['video_codec'] ?? '', ['vp8', 'h264'], true) ? $post['video_codec'] : 'vp8',
            'video_max_resolution' => in_array($post['video_max_resolution'] ?? '', ['640x360', '960x540', '1280x720', '1920x1080'], true)
                ? $post['video_max_resolution'] : '1280x720',
            'video_max_framerate' => in_array(intval($post['video_max_framerate'] ?? 24), [15, 24, 30], true)
                ? strval(intval($post['video_max_framerate'] ?? 24)) : '24',

            'system_default_language' => in_array($post['system_default_language'] ?? '', getAvailableLanguages(), true)
                ? $post['system_default_language'] : 'en',

            'amd_initial_silence'         => (string)max(250, min(15000, intval($post['amd_initial_silence'] ?? 2500))),
            'amd_greeting'                => (string)max(250, min(15000, intval($post['amd_greeting'] ?? 1500))),
            'amd_after_greeting_silence'  => (string)max(100, min(10000, intval($post['amd_after_greeting_silence'] ?? 800))),
            'amd_total_analysis_time'     => (string)max(1000, min(30000, intval($post['amd_total_analysis_time'] ?? 5000))),
            'amd_min_word_length'         => (string)max(20, min(2000, intval($post['amd_min_word_length'] ?? 100))),
            'amd_between_words_silence'   => (string)max(10, min(2000, intval($post['amd_between_words_silence'] ?? 50))),
            'amd_maximum_number_of_words' => (string)max(1, min(20, intval($post['amd_maximum_number_of_words'] ?? 2))),
            'amd_silence_threshold'       => (string)max(1, min(32767, intval($post['amd_silence_threshold'] ?? 256))),

            // SIP Timers & Max-Forwards
            'pjsip_max_forwards' => (string)max(1, min(255, intval($post['pjsip_max_forwards'] ?? 70))),
            'pjsip_timer_t1' => (string)max(50, min(10000, intval($post['pjsip_timer_t1'] ?? 500))),
            'pjsip_timer_b' => (string)max(500, min(64000, intval($post['pjsip_timer_b'] ?? 32000))),

            // Jitter Buffer
            'jitterbuffer_enabled' => (($post['jitterbuffer_enabled'] ?? '1') === '0') ? '0' : '1',
            'jitterbuffer_max_size' => (string)max(50, min(2000, intval($post['jitterbuffer_max_size'] ?? 200))),
            'jitterbuffer_initial_size' => (string)max(20, min(1000, intval($post['jitterbuffer_initial_size'] ?? 100))),

            // Night Restart Window
            'night_restart_enabled' => (($post['night_restart_enabled'] ?? '0') === '1') ? '1' : '0',
            'night_restart_window_start' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', trim((string)($post['night_restart_window_start'] ?? ''))) ? trim((string)$post['night_restart_window_start']) : '03:00',
            'night_restart_window_end' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', trim((string)($post['night_restart_window_end'] ?? ''))) ? trim((string)$post['night_restart_window_end']) : '05:00',
        ];
        // PJSIP ACL threshold settings now live under Security -> Fail2ban (?tab=pjsip_acl);
        // only persist them here when explicitly submitted to avoid resetting them on save.
        if (array_key_exists('failed_reg_acl_enabled', $post)) {
            $new_settings['failed_reg_threshold'] = (string)max(1, min(1000, intval($post['failed_reg_threshold'] ?? 10)));
            $new_settings['failed_reg_acl_enabled'] = (($post['failed_reg_acl_enabled'] ?? '0') === '1') ? '1' : '0';
            $new_settings['failed_reg_acl_duration_min'] = (string)max(1, min(43200, intval($post['failed_reg_acl_duration_min'] ?? 60)));
        }
        // Ring & status tone settings now live under /sounds (?tab=ring);
        // only persist them here when explicitly submitted to avoid resetting them on save.
        if (array_key_exists('cc_sla_threshold_seconds', $post)) {
            require_once __DIR__ . '/QueueStats.php';
            $new_settings['cc_sla_threshold_seconds'] = (string) QueueStats::clampSlaThreshold((int) $post['cc_sla_threshold_seconds']);
        }
        if (array_key_exists('webrtc_ring_incoming', $post) || array_key_exists('webrtc_ring_outgoing', $post)) {
            $new_settings['webrtc_ring_incoming'] = preg_replace('/[^a-zA-Z0-9_-]/', '', trim((string)($post['webrtc_ring_incoming'] ?? '')));
            $new_settings['webrtc_ring_outgoing'] = preg_replace('/[^a-zA-Z0-9_-]/', '', trim((string)($post['webrtc_ring_outgoing'] ?? '')));
        }
        if (array_key_exists('status_prompt_busy', $post) || array_key_exists('status_prompt_noanswer', $post) || array_key_exists('status_prompt_unavail', $post)) {
            $new_settings['status_prompt_busy']     = (($post['status_prompt_busy'] ?? '0') === '1') ? '1' : '0';
            $new_settings['status_prompt_noanswer'] = (($post['status_prompt_noanswer'] ?? '0') === '1') ? '1' : '0';
            $new_settings['status_prompt_unavail']  = (($post['status_prompt_unavail'] ?? '0') === '1') ? '1' : '0';
        }
        require_once __DIR__ . '/VoicemailPolicy.php';
        $new_settings += VoicemailPolicy::fromPost($post);

        // --- RTP (media) settings --------------------------------------------
        $rtp_start = max(1024, min(65534, intval($post['rtp_start'] ?? 10000)));
        $rtp_end   = max(1025, min(65535, intval($post['rtp_end'] ?? 12999)));
        if ($rtp_end <= $rtp_start) {
            return ['success' => false, 'error' => t('srv_asterisk.err_rtp_order')];
        }
        // Asterisk allocates port pairs from the range for every call; a range
        // that is too narrow silently limits concurrent calls.
        if (($rtp_end - $rtp_start) < 100) {
            return ['success' => false, 'error' => t('srv_asterisk.err_rtp_min')];
        }
        // Overlap with coturn: both run on the same server and two of them
        // cannot bind the same port — on overlap the TURN relay or RTP breaks
        // silently. (This overlap really happened on 2026-08-20; that is why
        // the range was split.)
        [$coturn_start, $coturn_end] = PortRegistry::turnRange();
        if ($rtp_start <= $coturn_end && $rtp_end >= $coturn_start) {
            return ['success' => false, 'error' =>
                sprintf(t('srv_asterisk.err_rtp_overlap'), $rtp_start, $rtp_end, $coturn_start, $coturn_end)];
        }
        $udpTransports = self::effectiveUdpSipTransports($explicitPorts);
        $rtpSipError = self::sipPortOverlapError($rtp_start, $rtp_end, $udpTransports);
        if ($rtpSipError !== null) {
            return ['success' => false, 'error' => $rtpSipError];
        }
        $new_settings['rtp_start']  = (string) $rtp_start;
        $new_settings['rtp_end']    = (string) $rtp_end;
        $new_settings['rtp_strict'] = (($post['rtp_strict'] ?? 'yes') === 'no') ? 'no' : 'yes';

        // --- T.38 UDPTL (fax media) settings ----------------------------------
        $udptl_start = max(1024, min(65534, intval($post['udptl_start'] ?? 4100)));
        $udptl_end   = max(1025, min(65535, intval($post['udptl_end'] ?? 4999)));
        $udptl_error = self::udptlRangeError($udptl_start, $udptl_end, $rtp_start, $rtp_end, $coturn_start, $coturn_end, $udpTransports);
        if ($udptl_error !== null) {
            return ['success' => false, 'error' => $udptl_error];
        }
        $new_settings['udptl_start']       = (string) $udptl_start;
        $new_settings['udptl_end']         = (string) $udptl_end;
        $new_settings['udptl_checksums']   = (($post['udptl_checksums'] ?? 'yes') === 'no') ? 'no' : 'yes';
        $new_settings['udptl_fec_entries'] = (string) max(0, min(9, intval($post['udptl_fec_entries'] ?? 3)));
        $new_settings['udptl_fec_span']    = (string) max(0, min(9, intval($post['udptl_fec_span'] ?? 3)));

        // If the port range CHANGED, a reload is not enough and a full restart
        // is needed — compared with the previous value so the user can be told.
        $rtp_range_changed = (getSystemSetting('rtp_start', '10000') !== $new_settings['rtp_start'])
                          || (getSystemSetting('rtp_end', '12999') !== $new_settings['rtp_end']);
        $tls_method_changed = (getSystemSetting('pjsip_tls_method', 'tlsv1_2') !== $new_settings['pjsip_tls_method']);
        $wired_codecs_changed = (getSystemSetting('pjsip_wired_codecs', CodecPriority::DEFAULT_WIRED) !== $new_settings['pjsip_wired_codecs']);

        $ownsTransaction = !$db->inTransaction();
        $wasPending = $_SESSION['pending_sync_marked'] ?? null;
        if ($ownsTransaction) {
            $db->beginTransaction();
        }
        try {
            self::persistSettings($db, $new_settings, $addressChanges, $tls_method_changed);
            if ($ownsTransaction) {
                $db->commit();
            }
        } catch (Throwable $e) {
            if ($ownsTransaction) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                if ($wasPending === null) {
                    unset($_SESSION['pending_sync_marked']);
                } else {
                    $_SESSION['pending_sync_marked'] = $wasPending;
                }
            }
            throw $e;
        }

        try {
            $lang_changed = syncDefaultLanguage($new_settings['system_default_language']);
        } catch (RuntimeException $e) {
            return ['success' => false, 'error' => t('srv_asterisk.saved') . ' ' . $e->getMessage()];
        }

        if ($wired_codecs_changed) {
            require_once __DIR__ . '/PhoneProvisionService.php';
            PhoneProvisionService::exportTftpQuietly();
        }

        $message = t('srv_asterisk.saved');
        if ($lang_changed) {
            $message .= ' ' . t('srv_asterisk.lang_restart');
        }
        if ($rtp_range_changed) {
            $message .= ' ' . t('srv_asterisk.rtp_restart');
        }

        return ['success' => true, 'message' => $message];
    }

    private static function persistSettings(PDO $db, array $new_settings, ?array $addressChanges, bool $tlsMethodChanged = false): void
    {
        $stmt = $db->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        foreach ($new_settings as $k => $v) {
            $stmt->execute([$k, $v]);
        }
        if ($tlsMethodChanged) {
            $stmt->execute(['transports_changed_at', (string) time()]);
        }

        // Mirror TLS options (and any explicitly submitted legacy port keys) into pjsipsettings.
        // Port ownership lives on System -> Transports so regular PBX Settings saves never overwrite ports.
        $pj_stmt = $db->prepare('INSERT INTO pjsipsettings (keyword, data, seq, type) VALUES (?, ?, 1, 0) ON DUPLICATE KEY UPDATE data = VALUES(data)');
        if (isset($new_settings['pjsip_udp_port'])) {
            $pj_stmt->execute(['bindport', $new_settings['pjsip_udp_port']]);
        }
        if (isset($new_settings['pjsip_wss_port'])) {
            $pj_stmt->execute(['wss_bindport', $new_settings['pjsip_wss_port']]);
        }
        if (isset($new_settings['pjsip_tls_port'])) {
            $pj_stmt->execute(['tls_bindport', $new_settings['pjsip_tls_port']]);
        }
        $pj_stmt->execute(['tls_domain', $new_settings['pjsip_tls_domain']]);
        $pj_stmt->execute(['tls_method', $new_settings['pjsip_tls_method']]);
        $pj_stmt->execute(['tls_verify_server', $new_settings['pjsip_tls_verify_server']]);
        if ($addressChanges !== null) {
            NetworkSettingsService::storeServerSettings($addressChanges);
        }

        // This single save affects SEVERAL domains AT ONCE (port/IP/network
        // changes the transports, codec/timeout changes the extensions +
        // dialplan, etc.) — each is marked in its own domain, Asterisk is NOT
        // touched RIGHT AWAY; it waits until the admin presses Apply on the
        // /pending-sync page (2026-08-24, deferred reload system —
        // syncDefaultLanguage() is kept OUTSIDE it because it needs a FULL
        // RESTART rather than a "reload": a separate confirmation/action
        // category, tied to the Restart button on the Dashboard).
        $uid = $_SESSION['user_id'] ?? null;
        $label = "General Asterisk settings (PJSIP/codecs/timeouts)";
        markPendingSync('transports', 'system_setting', 'general', $label, 'update', $uid);
        markPendingSync('extensions', 'system_setting', 'general', $label, 'update', $uid);
        markPendingSync('trunks', 'system_setting', 'general', $label, 'update', $uid);
        markPendingSync('widgets', 'system_setting', 'general', $label, 'update', $uid);
        markPendingSync('inbound_dialplan', 'system_setting', 'general', $label, 'update', $uid);
        markPendingSync('outbound_dialplan', 'system_setting', 'general', $label, 'update', $uid);
        markPendingSync('general_dialplan', 'system_setting', 'general', $label, 'update', $uid);
        markPendingSync('ivrs', 'system_setting', 'general', $label, 'update', $uid);
        markPendingSync('queues', 'system_setting', 'general', $label, 'update', $uid);
        markPendingSync('rtp', 'system_setting', 'general', $label, 'update', $uid);
        markPendingSync('udptl', 'system_setting', 'general', $label, 'update', $uid);
        markPendingSync('voicemail', 'system_setting', 'general', $label, 'update', $uid);
    }

    public static function enableSipDebug(int $duration = 600): array
    {
        $until = time() + max(60, min(3600, $duration));
        setSystemSetting('sip_debug_until', (string)$until);
        require_once dirname(__DIR__) . '/asterisk_helper.php';
        AsteriskHelper::execCLI('pjsip set logger on');
        if (function_exists('writeAuditLog')) {
            writeAuditLog('asterisk_settings', 'sip_debug', 'on', "Enabled PJSIP logger until {$until}", 'update', $_SESSION['user_id'] ?? null);
        }
        return ['success' => true, 'until' => $until, 'message' => t('asterisk_settings.sip_debug_enabled')];
    }

    public static function disableSipDebug(): array
    {
        setSystemSetting('sip_debug_until', '0');
        require_once dirname(__DIR__) . '/asterisk_helper.php';
        AsteriskHelper::execCLI('pjsip set logger off');
        if (function_exists('writeAuditLog')) {
            writeAuditLog('asterisk_settings', 'sip_debug', 'off', 'Disabled PJSIP logger', 'update', $_SESSION['user_id'] ?? null);
        }
        return ['success' => true, 'message' => t('asterisk_settings.sip_debug_disabled')];
    }

    public static function rotateLogs(): array
    {
        require_once dirname(__DIR__) . '/asterisk_helper.php';
        $res = AsteriskHelper::execCLI('logger rotate');
        if (function_exists('writeAuditLog')) {
            writeAuditLog('asterisk_settings', 'logger', 'rotate', 'Triggered Asterisk logger rotate', 'update', $_SESSION['user_id'] ?? null);
        }
        return ['success' => $res['success'], 'message' => t('asterisk_settings.logs_rotated')];
    }

    /**
     * Active built-in and custom UDP SIP transports, honoring an explicit `pjsip_udp_port`
     * override when submitted in the same save payload.
     *
     * @param array<string, string> $explicitPorts
     * @return list<array{name: string, port: int}>
     */
    private static function effectiveUdpSipTransports(array $explicitPorts): array
    {
        $out = [];
        $hasBuiltinUdp = false;
        foreach (PortRegistry::sipTransportPorts('udp') as $t) {
            $port = $t['port'];
            if (!$t['custom'] && $t['name'] === 'transport-udp') {
                $hasBuiltinUdp = true;
                if (isset($explicitPorts['pjsip_udp_port'])) {
                    $port = (int) $explicitPorts['pjsip_udp_port'];
                }
            }
            $out[] = ['name' => $t['name'], 'port' => $port];
        }
        if (!$hasBuiltinUdp && isset($explicitPorts['pjsip_udp_port'])) {
            $out[] = ['name' => 'transport-udp', 'port' => (int) $explicitPorts['pjsip_udp_port']];
        }
        return $out;
    }

    /**
     * Returns an error message when a UDP media range covers an active UDP SIP transport port.
     *
     * @param list<array{name: string, port: int}>|null $udpTransports
     */
    public static function sipPortOverlapError(int $rangeStart, int $rangeEnd, ?array $udpTransports = null): ?string
    {
        $transports = $udpTransports ?? PortRegistry::sipTransportPorts('udp');
        foreach ($transports as $t) {
            $port = (int) $t['port'];
            if ($port >= $rangeStart && $port <= $rangeEnd) {
                return sprintf(t('transports.err_port_used'), $port, (string) $t['name']);
            }
        }
        return null;
    }

    /**
     * Validates that the T.38 UDPTL range is ordered and does not overlap RTP,
     * coturn TURN ports, or active UDP SIP transport ports.
     *
     * @param list<array{name: string, port: int}>|null $udpTransports
     */
    public static function udptlRangeError(
        int $udptlStart,
        int $udptlEnd,
        int $rtpStart,
        int $rtpEnd,
        int $coturnStart = 13479,
        int $coturnEnd = 14999,
        ?array $udpTransports = null
    ): ?string {
        if ($udptlEnd <= $udptlStart) {
            return t('srv_asterisk.err_udptl_order');
        }
        if ($udptlStart <= $rtpEnd && $udptlEnd >= $rtpStart) {
            return sprintf(t('srv_asterisk.err_udptl_rtp_overlap'), $udptlStart, $udptlEnd, $rtpStart, $rtpEnd);
        }
        if ($udptlStart <= $coturnEnd && $udptlEnd >= $coturnStart) {
            return sprintf(t('srv_asterisk.err_udptl_turn_overlap'), $udptlStart, $udptlEnd, $coturnStart, $coturnEnd);
        }
        $sipError = self::sipPortOverlapError($udptlStart, $udptlEnd, $udpTransports);
        if ($sipError !== null) {
            return $sipError;
        }
        return null;
    }

    public static function checkSipDebugExpiry(): void
    {
        $until = (int)getSystemSetting('sip_debug_until', '0');
        if ($until > 0 && time() >= $until) {
            setSystemSetting('sip_debug_until', '0');
            require_once dirname(__DIR__) . '/asterisk_helper.php';
            AsteriskHelper::execCLI('pjsip set logger off');
        }
    }
}
