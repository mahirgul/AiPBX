<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/FaxStorage.php';
require_once dirname(__DIR__) . '/RecordingStorage.php';
require_once dirname(__DIR__) . '/BucketFiles.php';
require_once __DIR__ . '/PrivacyRecordingRemoval.php';

/**
 * Data Retention Auto-Purge & Subject Access Request (SAR) / Right-to-Erasure
 * helper for PrivacyService across dual CDR and media tables.
 */
final class PrivacyDataSubjectHelper
{
    private static function logDbException(string $context, \Throwable $e): void
    {
        $sqlState = ($e instanceof \PDOException) ? (string) ($e->errorInfo[0] ?? $e->getCode()) : '';
        if ($sqlState === '42S02') {
            return;
        }
        error_log('[PrivacyDataSubjectHelper] ' . $context . ': ' . $e->getMessage());
    }

    /**
     * Execute retention purge now (either from portal button or nightly cron).
     *
     * @param array<string, mixed> $cfg
     * @param callable(array<string, string>): void $upsertSettings
     * @return array{counts: array<string, int>, summary: string, recordings_deferred: bool}
     */
    public static function runRetentionPurge(array $cfg, callable $upsertSettings): array
    {
        $db = getDB();
        $counts = [
            'recordings' => 0,
            'voicemail'  => 0,
            'fax'        => 0,
            'fax_pending' => 0,
            'chat'       => 0,
            'cdr'        => 0,
        ];

        $recordingsDeferred = false;
        $counts['recordings_pending'] = 0;
        // 1. Call recordings older than ret_recordings_days
        $recDays = (int) $cfg['ret_recordings_days'];
        if ($recDays > 0) {
            if (PrivacyRecordingRemoval::acquire($db)) {
                try {
                    $removal = PrivacyRecordingRemoval::expire($db, $recDays);
                    $counts['recordings'] = $removal['deleted'];
                    $counts['recordings_pending'] = $removal['pending'];
                } catch (Throwable $e) {
                    $recordingsDeferred = true;
                    error_log('Privacy retention could not finish scheduling recording removals');
                } finally {
                    PrivacyRecordingRemoval::release($db);
                }
            } else {
                $recordingsDeferred = true;
            }
            // A transcript is the recording written down: it goes with the recording.
            try {
                $db->prepare("DELETE FROM cdr_ai WHERE cdr_id IN (SELECT id FROM asteriskcdr WHERE calldate < DATE_SUB(NOW(), INTERVAL ? DAY))")->execute([$recDays]);
            } catch (\Throwable $e) {
                self::logDbException('retention.cdr_ai_rec', $e);
            }
        }

        // 2. Voicemail archive & AI transcripts older than ret_voicemail_days
        $vmDays = (int)$cfg['ret_voicemail_days'];
        if ($vmDays > 0) {
            foreach (['voicemail_archive', 'pbx_voicemail_archive'] as $vmTable) {
                try {
                    if ($vmTable === 'voicemail_archive') {
                        $stKeys = $db->prepare("SELECT id, object_key FROM voicemail_archive WHERE origtime < UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))");
                        $stKeys->execute([$vmDays]);
                        $delVmStmt = $db->prepare("DELETE FROM voicemail_archive WHERE id = ?");
                        foreach ($stKeys->fetchAll(PDO::FETCH_ASSOC) as $vmRow) {
                            $objKey = (string) ($vmRow['object_key'] ?? '');
                            if ($objKey !== '' && !BucketFiles::delete($objKey)) {
                                error_log('[PrivacyDataSubjectHelper] retention.voicemail_bucket: delete failed for ' . $objKey);
                                continue;
                            }
                            $delVmStmt->execute([(int) $vmRow['id']]);
                            $counts['voicemail'] += $delVmStmt->rowCount();
                        }
                        continue;
                    }
                    $stmt = $db->prepare("DELETE FROM {$vmTable} WHERE origtime < UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))");
                    $stmt->execute([$vmDays]);
                    $counts['voicemail'] += $stmt->rowCount();
                } catch (\Throwable $e) {
                    self::logDbException('retention.' . $vmTable, $e);
                }
            }
            // The messages still in the spool (never listened to, or no bucket archive).
            require_once dirname(__DIR__) . '/VoicemailService.php';
            $cutoff = time() - $vmDays * 86400;
            $counts['voicemail'] += VoicemailService::purgeSpool(fn(string $box, int $t) => $t > 0 && $t < $cutoff);
            foreach (['voicemail_ai', 'pbx_voicemail_ai', 'ai_requests'] as $aiTable) {
                try {
                    $stmt = $db->prepare("DELETE FROM {$aiTable} WHERE created_at < DATE_SUB(NOW(), INTERVAL ? DAY)");
                    $stmt->execute([$vmDays]);
                } catch (\Throwable $e) {
                    self::logDbException('retention.' . $aiTable, $e);
                }
            }
        }

        // 3. Fax archive retention uses the same storage checks as the portal and fax cron.
        $faxDays = (int) $cfg['ret_fax_days'];
        if ($faxDays > 0) {
            $faxes = FaxStorage::prune($db, $faxDays, true);
            $counts['fax'] = $faxes['deleted'];
            $counts['fax_pending'] = $faxes['pending'];
        }

        // 4. Chat messages older than ret_chat_days (also clean up unreferenced attachment files and refresh conversation summaries)
        $chatDays = (int)$cfg['ret_chat_days'];
        if ($chatDays > 0) {
            try {
                $attStmt = $db->prepare(
                    "SELECT DISTINCT conversation_id, attachment_url FROM chat_messages
                     WHERE created_at < DATE_SUB(NOW(), INTERVAL ? DAY)"
                );
                $attStmt->execute([$chatDays]);
                $affectedConvIds = [];
                $candidateAttachments = [];
                foreach ($attStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $affectedConvIds[(int) $row['conversation_id']] = true;
                    $attUrl = trim((string) ($row['attachment_url'] ?? ''));
                    if ($attUrl !== '') {
                        $candidateAttachments[$attUrl] = true;
                    }
                }

                $stmt = $db->prepare("DELETE FROM chat_messages WHERE created_at < DATE_SUB(NOW(), INTERVAL ? DAY)");
                $stmt->execute([$chatDays]);
                $counts['chat'] += $stmt->rowCount();

                // Delete local or remote chat attachment files that are no longer referenced by any remaining message.
                $chatFilesDir = '/var/lib/aipbx/chat_files';
                $refStmt = $db->prepare('SELECT COUNT(*) FROM chat_messages WHERE attachment_url = ?');
                foreach (array_keys($candidateAttachments) as $attUrl) {
                    $refStmt->execute([$attUrl]);
                    if ((int) $refStmt->fetchColumn() > 0) {
                        continue;
                    }
                    if (str_starts_with($attUrl, 's3:') || str_starts_with($attUrl, 'sftp:')) {
                        $key = preg_replace('/^(?:s3|sftp):/', '', $attUrl);
                        if (is_string($key) && $key !== '') {
                            BucketFiles::delete($key);
                        }
                        continue;
                    }
                    $base = basename((string) parse_url($attUrl, PHP_URL_PATH));
                    if ($base !== '' && preg_match('/^[A-Za-z0-9._-]+$/D', $base) === 1 && is_dir($chatFilesDir)) {
                        $realBase = realpath($chatFilesDir);
                        $candidate = $chatFilesDir . '/' . $base;
                        if ($realBase !== false && is_file($candidate) && !is_link($candidate)
                            && str_starts_with((string) realpath($candidate), $realBase . '/')) {
                            @unlink($candidate);
                        }
                        $thumb = $chatFilesDir . '/thumb_' . $base;
                        if ($realBase !== false && is_file($thumb) && !is_link($thumb)
                            && str_starts_with((string) realpath($thumb), $realBase . '/')) {
                            @unlink($thumb);
                        }
                    }
                }

                // Refresh cached last_message_text / last_message_at on affected conversations so purged text doesn't linger.
                if ($affectedConvIds !== []) {
                    $latestStmt = $db->prepare(
                        'SELECT message, created_at FROM chat_messages WHERE conversation_id = ? ORDER BY id DESC LIMIT 1'
                    );
                    $updConv = $db->prepare(
                        'UPDATE chat_conversations SET last_message_text = ?, last_message_at = ? WHERE id = ?'
                    );
                    foreach (array_keys($affectedConvIds) as $cid) {
                        $latestStmt->execute([$cid]);
                        $latest = $latestStmt->fetch(PDO::FETCH_ASSOC);
                        $updConv->execute([
                            $latest ? mb_substr((string) ($latest['message'] ?? ''), 0, 255) : null,
                            $latest ? $latest['created_at'] : null,
                            $cid,
                        ]);
                    }
                }
            } catch (\Throwable $e) {
                self::logDbException('retention.chat_messages', $e);
            }
        }

        // 5. CDR records older than ret_cdr_days across both asteriskcdr and cdrs/callcenter_notes
        $cdrDays = (int)$cfg['ret_cdr_days'];
        if ($cdrDays > 0) {
            try {
                $stmt = $db->prepare("UPDATE queue_survey_results SET caller = '' WHERE caller <> '' AND created_at < DATE_SUB(NOW(), INTERVAL ? DAY)");
                $stmt->execute([$cdrDays]);
            } catch (\Throwable $e) {
                self::logDbException('retention.queue_survey_results', $e);
            }
            try {
                $stmtAi = $db->prepare("DELETE FROM cdr_ai WHERE cdr_id IN (SELECT id FROM asteriskcdr WHERE calldate < DATE_SUB(NOW(), INTERVAL ? DAY))");
                $stmtAi->execute([$cdrDays]);
            } catch (\Throwable $e) {
                self::logDbException('retention.cdr_ai', $e);
            }
            try {
                $notes = $cfg['ret_cdr_action'] === 'delete'
                    ? "DELETE FROM callcenter_notes WHERE call_id IN (SELECT call_id FROM cdrs WHERE start_time < DATE_SUB(NOW(), INTERVAL ? DAY))"
                    : "UPDATE callcenter_notes SET customer_name = 'REDACTED', phone = 'REDACTED', notes = '[REDACTED]'
                       WHERE call_id IN (SELECT call_id FROM cdrs WHERE start_time < DATE_SUB(NOW(), INTERVAL ? DAY))";
                $db->prepare($notes)->execute([$cdrDays]);
            } catch (Throwable $e) {
                self::logDbException('retention.callcenter_notes', $e);
            }
            try {
                $delete = $cfg['ret_cdr_action'] === 'delete';
                if ($delete) {
                    // Recording retention is independent of CDR retention. Keep only the
                    // anonymized CDR and its storage reference until the worker removes it.
                    $unconfirmed = $recDays > 0 ? "AND LOCATE(?, userfield) <> 1 AND userfield NOT LIKE 's3:recordings/%' AND userfield NOT LIKE 'sftp:recordings/%'" : '';
                    $stmt = $db->prepare("DELETE FROM asteriskcdr WHERE calldate < DATE_SUB(NOW(), INTERVAL ? DAY)
                        AND NOT EXISTS (SELECT 1 FROM privacy_recording_removals WHERE path_hash = SHA2(asteriskcdr.userfield, 256))
                        {$unconfirmed}");
                    $stmt->execute($recDays > 0 ? [$cdrDays, PrivacyRecordingRemoval::monitorPrefix()] : [$cdrDays]);
                    $counts['cdr'] += $stmt->rowCount();
                }
                $stmt = $db->prepare(
                    "UPDATE asteriskcdr
                     SET src = 'REDACTED', dst = 'REDACTED', clid = 'REDACTED',
                         lastdata = 'REDACTED', channel = 'REDACTED', dstchannel = 'REDACTED',
                         accountcode = '', peeraccount = ''
                     WHERE calldate < DATE_SUB(NOW(), INTERVAL ? DAY)
                       AND (src != 'REDACTED' OR dst != 'REDACTED' OR clid != 'REDACTED'
                            OR lastdata != 'REDACTED' OR channel != 'REDACTED' OR dstchannel != 'REDACTED')"
                );
                $stmt->execute([$cdrDays]);
                $counts['cdr'] += $stmt->rowCount();
            } catch (\Throwable $e) {
                self::logDbException('retention.asteriskcdr', $e);
            }
            // Scrub expired PII in queue logs, appointments, and callbacks along with CDR retention.
            try {
                $db->prepare(
                    "UPDATE cc_queue_logs SET data2 = 'REDACTED'
                     WHERE event = 'ENTERQUEUE' AND data2 <> '' AND data2 <> 'REDACTED'
                       AND created_at < DATE_SUB(NOW(), INTERVAL ? DAY)"
                )->execute([$cdrDays]);
            } catch (\Throwable $e) {
                self::logDbException('retention.cc_queue_logs', $e);
            }
            try {
                $db->prepare(
                    "UPDATE asteriskqueue SET data2 = 'REDACTED', data = 'REDACTED'
                     WHERE event = 'ENTERQUEUE' AND (data2 <> 'REDACTED' OR data <> 'REDACTED')
                       AND created_at < DATE_SUB(NOW(), INTERVAL ? DAY)"
                )->execute([$cdrDays]);
            } catch (\Throwable $e) {
                self::logDbException('retention.asteriskqueue', $e);
            }
            try {
                $db->prepare(
                    "UPDATE pbx_appointments SET customer_name = 'REDACTED', customer_phone = 'REDACTED', notes = '[REDACTED]'
                     WHERE ends_at < DATE_SUB(NOW(), INTERVAL ? DAY)
                       AND (customer_phone <> 'REDACTED' OR customer_name <> 'REDACTED')"
                )->execute([$cdrDays]);
            } catch (\Throwable $e) {
                self::logDbException('retention.pbx_appointments', $e);
            }
            try {
                $db->prepare('DELETE FROM cc_callbacks WHERE requested_at < DATE_SUB(NOW(), INTERVAL ? DAY)')->execute([$cdrDays]);
            } catch (\Throwable $e) {
                self::logDbException('retention.cc_callbacks', $e);
            }
        }

        // 6. Expired AI memories (per-row expires_at retention)
        try {
            $db->prepare('DELETE FROM ai_memories WHERE expires_at IS NOT NULL AND expires_at <= NOW()')->execute();
        } catch (\Throwable $e) {
            self::logDbException('retention.ai_memories', $e);
        }

        $now = date('Y-m-d H:i:s');
        $summary = sprintf(
            'recordings=%d, recordings_pending=%d, voicemail=%d, fax=%d, fax_pending=%d, chat=%d, cdr=%d',
            $counts['recordings'],
            $counts['recordings_pending'],
            $counts['voicemail'],
            $counts['fax'],
            $counts['fax_pending'],
            $counts['chat'],
            $counts['cdr']
        );
        $upsertSettings([
            'privacy_last_purge_at'      => $now,
            'privacy_last_purge_summary' => $summary,
        ]);

        if (function_exists('writeAuditLog')) {
            writeAuditLog('privacy', 'retention_purge', 'purge', "Retention purge: {$summary}; recording scan deferred=" . (int) $recordingsDeferred, 'delete', $_SESSION['user_id'] ?? null);
        }

        return ['counts' => $counts, 'summary' => $summary, 'recordings_deferred' => $recordingsDeferred];
    }

    /**
     * Subject Access Request (SAR) lookup by phone number / extension across both
     * CDR layers (asteriskcdr + cdrs), voicemail_archive/voicemail_ai, fax_received/fax_sent,
     * ai_requests, and pbx_signaling_events.
     *
     * @return array<string, mixed>|null
     */
    /**
     * How a number is matched. A full number (10+ digits) by its last ten digits
     * anywhere, so 0532…, +90532… and 90532… are one person. A shorter one only
     * exactly: as a substring, `212` or an extension matched other people's
     * calls, and the erasure then deleted their faxes and voicemails.
     *
     * @return array{0: string, 1: string, 2: string, 3: list<string>} plain LIKE, caller-ID LIKE, SIP URI LIKE, recording file globs
     */
    private static function subjectPatterns(string $digits): array
    {
        if (strlen($digits) >= 10) {
            $tail = substr($digits, -10);
            return ['%' . $tail . '%', '%' . $tail . '%', '%' . $tail . '%', ['*' . $tail . '*']];
        }
        // Recording names end in _<uniqueid> since 1.82; keep the old exact form too.
        return [$digits, '%<' . $digits . '>%', '%:' . $digits . '@%',
            ['*_' . $digits . '_*', '*_to_' . $digits, '*_to_' . $digits . '_*']];
    }

    public static function lookupSubject(string $rawNumber): ?array
    {
        $clean = preg_replace('/[^0-9+]/', '', trim($rawNumber)) ?? '';
        $digitsOnly = preg_replace('/[^0-9]/', '', $clean) ?? '';
        if (strlen($digitsOnly) < 3) {
            return null;
        }

        $db = getDB();
        [$like, $cidLike, $uriLike, $globs] = self::subjectPatterns($digitsOnly);

        $cdrs = [];
        $recordingFiles = [];
        try {
            $stmt = $db->prepare(
                "SELECT calldate, clid, src, dst, dcontext, disposition, duration, billsec, uniqueid, userfield
                 FROM asteriskcdr
                 WHERE src = ? OR dst = ? OR src LIKE ? OR dst LIKE ? OR clid LIKE ?
                 ORDER BY calldate DESC LIMIT 200"
            );
            $stmt->execute([$clean, $clean, $like, $like, $cidLike]);
            $cdrs = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($cdrs as $c) {
                $uf = trim((string)($c['userfield'] ?? ''));
                if ($uf !== '' && PrivacyRecordingRemoval::isRecordingPath($uf) && (RecordingStorage::isRemote($uf) || is_file($uf))) {
                    $recordingFiles[$uf] = $uf;
                }
            }
        } catch (\Throwable $e) {
            self::logDbException('lookup.asteriskcdr', $e);
        }

        // Also query the call center `cdrs` table when present
        try {
            $stmt = $db->prepare(
                "SELECT start_time AS calldate, caller_num AS clid, caller_num AS src,
                        COALESCE(agent_extension, queue_name, '') AS dst,
                        COALESCE(queue_name, 'cdrs') AS dcontext, status AS disposition,
                        duration, billsec, call_id AS uniqueid, recording_path AS userfield
                 FROM cdrs
                 WHERE caller_num = ? OR agent_extension = ? OR caller_num LIKE ?
                 ORDER BY start_time DESC LIMIT 200"
            );
            $stmt->execute([$clean, $digitsOnly, $like]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $cRow) {
                $uf = trim((string)($cRow['userfield'] ?? ''));
                if ($uf !== '' && PrivacyRecordingRemoval::isRecordingPath($uf) && (RecordingStorage::isRemote($uf) || is_file($uf))) {
                    $recordingFiles[$uf] = $uf;
                }
                if (count($cdrs) < 200) {
                    $cdrs[] = $cRow;
                }
            }
        } catch (\Throwable $e) {
            self::logDbException('lookup.cdrs', $e);
        }

        // Also scan monitor filename matches
        $globbed = [];
        foreach ($globs as $g) {
            $globbed = array_merge($globbed, glob(PrivacyRecordingRemoval::monitorPrefix() . $g . '.{wav,WAV,mp3,ogg,gsm,ulaw,alaw,sln,g722}', GLOB_BRACE) ?: []);
        }
        foreach ($globbed as $gf) {
            if (is_file($gf)) {
                $recordingFiles[$gf] = $gf;
            }
        }

        $voicemails = [];
        try {
            $stmt = $db->prepare(
                "SELECT va.id, va.mailbox AS mailboxuser, va.callerid, va.origtime, va.duration,
                        COALESCE(vai.transcript, '') AS transcript
                 FROM voicemail_archive va
                 LEFT JOIN voicemail_ai vai ON vai.mailbox = va.mailbox AND vai.message_key = COALESCE(va.message_key, CONCAT('legacy:', va.origtime))
                 WHERE va.mailbox = ? OR va.callerid LIKE ?
                 ORDER BY va.origtime DESC LIMIT 100"
            );
            $stmt->execute([$digitsOnly, $cidLike]);
            $voicemails = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            self::logDbException('lookup.voicemail_archive', $e);
        }
        if (empty($voicemails)) {
            try {
                $stmt = $db->prepare(
                    "SELECT id, mailboxuser, callerid, origtime, duration, transcript
                     FROM pbx_voicemail_archive
                     WHERE mailboxuser = ? OR callerid LIKE ?
                     ORDER BY origtime DESC LIMIT 100"
                );
                $stmt->execute([$digitsOnly, $cidLike]);
                $voicemails = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (\Throwable $e) {
                self::logDbException('lookup.pbx_voicemail_archive', $e);
            }
        }

        $faxes = [];
        try {
            $stmt = $db->prepare(
                "SELECT id, 'inbound' AS direction, caller_id, did_extension AS destination,
                        status, pages, received_at AS created_at, tif_path AS file_path, pdf_path
                 FROM fax_received
                 WHERE caller_id LIKE ? OR did_extension LIKE ?
                 ORDER BY received_at DESC LIMIT 100"
            );
            $stmt->execute([$like, $like]);
            $faxes = array_merge($faxes, $stmt->fetchAll(PDO::FETCH_ASSOC));
        } catch (\Throwable $e) {
            self::logDbException('lookup.fax_received', $e);
        }
        try {
            $stmt = $db->prepare(
                "SELECT id, 'outbound' AS direction, sender_extension AS caller_id, destination_number AS destination,
                        status, pages, created_at, tif_path AS file_path, pdf_path
                 FROM fax_sent
                 WHERE sender_extension LIKE ? OR destination_number LIKE ?
                 ORDER BY created_at DESC LIMIT 100"
            );
            $stmt->execute([$like, $like]);
            $faxes = array_merge($faxes, $stmt->fetchAll(PDO::FETCH_ASSOC));
        } catch (\Throwable $e) {
            self::logDbException('lookup.fax_sent', $e);
        }
        if (empty($faxes)) {
            try {
                $stmt = $db->prepare(
                    "SELECT id, direction, caller_id, destination, status, pages, created_at, file_path, pdf_path
                     FROM pbx_fax_log
                     WHERE caller_id LIKE ? OR destination LIKE ?
                     ORDER BY created_at DESC LIMIT 100"
                );
                $stmt->execute([$like, $like]);
                $faxes = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (\Throwable $e) {
                self::logDbException('lookup.pbx_fax_log', $e);
            }
        }

        $signalingCount = 0;
        try {
            $stmt = $db->prepare(
                "SELECT COUNT(*) FROM pbx_signaling_events WHERE from_uri LIKE ? OR to_uri LIKE ? OR first_line LIKE ?"
            );
            $stmt->execute([$uriLike, $uriLike, $uriLike]);
            $signalingCount = (int)$stmt->fetchColumn();
        } catch (\Throwable $e) {
            self::logDbException('lookup.pbx_signaling_events', $e);
        }

        $queueLogCount = 0;
        foreach ([
            ['cc_queue_logs', 'SELECT COUNT(*) FROM cc_queue_logs WHERE data2 = ? OR data2 LIKE ?'],
            ['asteriskqueue', 'SELECT COUNT(*) FROM asteriskqueue WHERE data2 = ? OR data2 LIKE ? OR data LIKE ?'],
        ] as [$tbl, $sql]) {
            try {
                $st = $db->prepare($sql);
                $st->execute($tbl === 'asteriskqueue' ? [$clean, $like, $like] : [$clean, $like]);
                $queueLogCount += (int) $st->fetchColumn();
            } catch (\Throwable $e) {
                self::logDbException('lookup.' . $tbl, $e);
            }
        }

        $appointments = [];
        try {
            $st = $db->prepare(
                'SELECT id, title, customer_name, customer_phone, assigned_extension, starts_at, ends_at, status
                 FROM pbx_appointments
                 WHERE customer_phone = ? OR customer_phone LIKE ? OR assigned_extension = ?
                 ORDER BY starts_at DESC LIMIT 100'
            );
            $st->execute([$clean, $like, $digitsOnly]);
            $appointments = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            self::logDbException('lookup.pbx_appointments', $e);
        }

        $callbacks = [];
        try {
            $st = $db->prepare(
                'SELECT id, queue_id, phone, dial_number, requested_at
                 FROM cc_callbacks
                 WHERE phone = ? OR phone LIKE ? OR dial_number = ? OR dial_number LIKE ?
                 ORDER BY requested_at DESC LIMIT 100'
            );
            $st->execute([$clean, $like, $clean, $like]);
            $callbacks = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            self::logDbException('lookup.cc_callbacks', $e);
        }

        return [
            'query'             => $clean,
            'digits'            => $digitsOnly,
            'cdr_count'         => count($cdrs),
            'cdrs'              => array_slice($cdrs, 0, 25),
            'all_cdrs'          => $cdrs,
            'recording_count'   => count($recordingFiles),
            'recording_files'   => array_values($recordingFiles),
            'voicemail_count'   => count($voicemails),
            'voicemails'        => $voicemails,
            'fax_count'         => count($faxes),
            'faxes'             => $faxes,
            'signaling_count'   => $signalingCount,
            'queue_log_count'   => $queueLogCount,
            'appointment_count' => count($appointments),
            'appointments'      => $appointments,
            'callback_count'    => count($callbacks),
            'callbacks'         => $callbacks,
        ];
    }

    /**
     * Right to Erasure (KVKK Art. 7 & 11 / GDPR Art. 17 / CCPA / LGPD):
     * Deletes call recordings, voicemail transcripts, fax files/logs, signaling rows,
     * and anonymizes CDR rows across both asteriskcdr and cdrs for the given phone number.
     *
     * @return array<string, mixed>
     */
    public static function eraseSubject(string $rawNumber): array
    {
        $db = getDB();
        if (!PrivacyRecordingRemoval::acquire($db)) {
            return ['success' => false, 'error' => t('privacy.err_recording_scan_busy')];
        }
        try {
            $info = self::lookupSubject($rawNumber);
            if ($info === null) {
                return ['success' => false, 'error' => t('privacy.err_subject_short')];
            }
            $clean = $info['query'];
            $digits = $info['digits'];
            [$like, $cidLike, $uriLike] = self::subjectPatterns($digits);
            $paths = $info['recording_files'];
            $stmt = $db->prepare("SELECT userfield FROM asteriskcdr
                WHERE (src = ? OR dst = ? OR src LIKE ? OR dst LIKE ? OR clid LIKE ?) AND userfield <> ''");
            $stmt->execute([$clean, $clean, $like, $like, $cidLike]);
            $paths = array_merge($paths, $stmt->fetchAll(PDO::FETCH_COLUMN));
            $stmt = $db->prepare("SELECT recording_path FROM cdrs
                WHERE (caller_num = ? OR agent_extension = ? OR caller_num LIKE ?) AND recording_path <> ''");
            $stmt->execute([$clean, $digits, $like]);
            $paths = array_merge($paths, $stmt->fetchAll(PDO::FETCH_COLUMN));
            $removal = PrivacyRecordingRemoval::erase($db, $digits, $paths);
        } catch (Throwable $e) {
            error_log('Subject erasure could not finish scheduling recording removals');
            return ['success' => false, 'error' => t('privacy.err_recording_scan_failed')];
        } finally {
            PrivacyRecordingRemoval::release($db);
        }
        $deletedRecs = $removal['deleted'];
        $pendingRecs = $removal['pending'];

        try {
            $stmtNotes = $db->prepare(
                "UPDATE callcenter_notes
                 SET customer_name = 'REDACTED', phone = 'REDACTED', notes = '[REDACTED]'
                 WHERE phone LIKE ? OR call_id IN (SELECT call_id FROM cdrs WHERE caller_num = ? OR caller_num LIKE ?)"
            );
            $stmtNotes->execute([$like, $clean, $like]);
        } catch (Throwable $e) {
            self::logDbException('erase.callcenter_notes', $e);
        }

        $anonCdrs = 0;
        try {
            $stmt = $db->prepare("UPDATE queue_survey_results SET caller = '' WHERE caller = ? OR caller LIKE ?");
            $stmt->execute([$clean, $like]);
        } catch (\Throwable $e) {
            self::logDbException('erase.queue_survey_results', $e);
        }
        try {
            $stmtAi = $db->prepare(
                "DELETE FROM cdr_ai WHERE cdr_id IN (
                    SELECT id FROM asteriskcdr WHERE src = ? OR dst = ? OR src LIKE ? OR dst LIKE ? OR clid LIKE ?
                )"
            );
            $stmtAi->execute([$clean, $clean, $like, $like, $cidLike]);
        } catch (\Throwable $e) {
            self::logDbException('erase.cdr_ai', $e);
        }
        try {
            $stmt = $db->prepare(
                "UPDATE asteriskcdr
                 SET src = IF(src = ? OR src LIKE ?, 'REDACTED', src),
                     dst = IF(dst = ? OR dst LIKE ?, 'REDACTED', dst),
                     clid = 'REDACTED',
                     lastdata = 'REDACTED',
                     channel = 'REDACTED',
                     dstchannel = 'REDACTED',
                     accountcode = '',
                     peeraccount = ''
                 WHERE src = ? OR dst = ? OR src LIKE ? OR dst LIKE ? OR clid LIKE ?"
            );
            $stmt->execute([$clean, $like, $clean, $like, $clean, $clean, $like, $like, $cidLike]);
            $anonCdrs += $stmt->rowCount();
        } catch (\Throwable $e) {
            self::logDbException('erase.asteriskcdr', $e);
        }
        try {
            $db->prepare(
                "UPDATE cc_queue_logs SET data2 = 'REDACTED' WHERE data2 = ? OR data2 LIKE ?"
            )->execute([$clean, $like]);
        } catch (\Throwable $e) {
            self::logDbException('erase.cc_queue_logs', $e);
        }
        try {
            $db->prepare(
                "UPDATE asteriskqueue SET data2 = 'REDACTED', data = 'REDACTED' WHERE data2 = ? OR data2 LIKE ? OR data LIKE ?"
            )->execute([$clean, $like, $like]);
        } catch (\Throwable $e) {
            self::logDbException('erase.asteriskqueue', $e);
        }
        try {
            $db->prepare(
                "UPDATE pbx_appointments SET customer_name = 'REDACTED', customer_phone = 'REDACTED', notes = '[REDACTED]'
                 WHERE customer_phone = ? OR customer_phone LIKE ?"
            )->execute([$clean, $like]);
        } catch (\Throwable $e) {
            self::logDbException('erase.pbx_appointments', $e);
        }
        try {
            $db->prepare(
                'DELETE FROM cc_callbacks WHERE phone = ? OR phone LIKE ? OR dial_number = ? OR dial_number LIKE ?'
            )->execute([$clean, $like, $clean, $like]);
        } catch (\Throwable $e) {
            self::logDbException('erase.cc_callbacks', $e);
        }

        $delVm = 0;
        try {
            $stmt = $db->prepare(
                "DELETE vai FROM voicemail_ai vai
                 INNER JOIN voicemail_archive va
                    ON vai.mailbox = va.mailbox
                   AND vai.message_key = COALESCE(va.message_key, CONCAT('legacy:', va.origtime))
                 WHERE va.mailbox = ? OR va.callerid LIKE ?"
            );
            $stmt->execute([$digits, $cidLike]);
        } catch (\Throwable $e) {
            self::logDbException('erase.voicemail_ai_join', $e);
        }
        try {
            $stmt = $db->prepare("DELETE FROM voicemail_ai WHERE mailbox = ?");
            $stmt->execute([$digits]);
        } catch (\Throwable $e) {
            self::logDbException('erase.voicemail_ai', $e);
        }
        try {
            $stmtArchive = $db->prepare("SELECT id, object_key FROM voicemail_archive WHERE mailbox = ? OR callerid LIKE ?");
            $stmtArchive->execute([$digits, $cidLike]);
            $delArchive = $db->prepare("DELETE FROM voicemail_archive WHERE id = ?");
            foreach ($stmtArchive->fetchAll(PDO::FETCH_ASSOC) as $vmRow) {
                $objKey = (string) ($vmRow['object_key'] ?? '');
                if ($objKey !== '' && !BucketFiles::delete($objKey)) {
                    error_log('[PrivacyDataSubjectHelper] erase.voicemail_bucket: delete failed for ' . $objKey);
                    continue;
                }
                $delArchive->execute([(int) $vmRow['id']]);
                $delVm += $delArchive->rowCount();
            }
        } catch (\Throwable $e) {
            self::logDbException('erase.voicemail_archive', $e);
        }
        try {
            $stmt = $db->prepare("DELETE FROM pbx_voicemail_archive WHERE mailboxuser = ? OR callerid LIKE ?");
            $stmt->execute([$digits, $cidLike]);
            $delVm += $stmt->rowCount();
        } catch (\Throwable $e) {
            self::logDbException('erase.pbx_voicemail_archive', $e);
        }
        // The same messages in the spool: the person's own mailbox and what they left.
        require_once dirname(__DIR__) . '/VoicemailService.php';
        $cidRe = '/^' . str_replace('%', '.*', preg_quote($cidLike, '/')) . '$/';
        $delVm += VoicemailService::purgeSpool(fn(string $box, int $t, string $cid) => $box === $digits || preg_match($cidRe, $cid) === 1);
        try {
            $stmt = $db->prepare("DELETE FROM ai_requests WHERE caller = ? OR caller LIKE ?");
            $stmt->execute([$clean, $like]);
        } catch (\Throwable $e) {
            self::logDbException('erase.ai_requests', $e);
        }
        try {
            $stmt = $db->prepare("DELETE FROM ai_memories WHERE scope = 'caller' AND (entity_key = ? OR entity_key LIKE ?)");
            $stmt->execute([$clean, $like]);
        } catch (\Throwable $e) {
            self::logDbException('erase.ai_memories', $e);
        }

        $faxes = FaxStorage::eraseSubject($db, $like);
        $delFax = $faxes['deleted'];
        $pendingFaxes = $faxes['pending'];

        $delSig = 0;
        try {
            $stmt = $db->prepare("DELETE FROM pbx_signaling_events WHERE from_uri LIKE ? OR to_uri LIKE ? OR first_line LIKE ? LIMIT 5000");
            for ($batch = 0; $batch < 200; $batch++) {
                $stmt->execute([$uriLike, $uriLike, $uriLike]);
                $rows = $stmt->rowCount();
                $delSig += $rows;
                if ($rows < 5000) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            self::logDbException('erase.pbx_signaling_events', $e);
        }

        $digitsLen = strlen($digits);
        if ($digitsLen <= 5) {
            $maskedTarget = str_repeat('*', $digitsLen);
        } elseif ($digitsLen === 6) {
            $maskedTarget = substr($digits, 0, 1) . '****' . substr($digits, -1);
        } else {
            $maskedTarget = substr($digits, 0, 3) . str_repeat('*', $digitsLen - 5) . substr($digits, -2);
        }
        if (function_exists('writeAuditLog')) {
            writeAuditLog(
                'privacy',
                'subject_erasure',
                $maskedTarget,
                "Subject erasure {$maskedTarget}: cdr_anonymized={$anonCdrs}, recordings_deleted={$deletedRecs}, recordings_pending={$pendingRecs}, voicemail_deleted={$delVm}, fax_deleted={$delFax}, fax_pending={$pendingFaxes}, signaling_deleted={$delSig}",
                'delete',
                $_SESSION['user_id'] ?? null
            );
        }

        $pending = [];
        if ($pendingRecs > 0) {
            $pending[] = sprintf(t('privacy.msg_erased_pending'), $pendingRecs);
        }
        if ($pendingFaxes > 0) {
            $pending[] = sprintf(t('privacy.msg_fax_erased_pending'), $pendingFaxes);
        }
        if ($pending !== []) {
            return ['success' => false, 'error' => implode(' ', $pending),
                'recordings_deleted' => $deletedRecs, 'recordings_pending' => $pendingRecs, 'fax_pending' => $pendingFaxes];
        }

        return [
            'success' => true,
            'message' => sprintf(
                t('privacy.msg_erased'),
                $anonCdrs,
                $deletedRecs,
                $delVm,
                $delFax
            ),
        ];
    }
}
