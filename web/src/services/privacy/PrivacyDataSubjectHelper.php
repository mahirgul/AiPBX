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
            }
        }

        // 2. Voicemail archive & AI transcripts older than ret_voicemail_days
        $vmDays = (int)$cfg['ret_voicemail_days'];
        if ($vmDays > 0) {
            foreach (['voicemail_archive', 'pbx_voicemail_archive'] as $vmTable) {
                try {
                    if ($vmTable === 'voicemail_archive') {
                        $stKeys = $db->prepare("SELECT object_key FROM voicemail_archive WHERE origtime < UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY)) AND object_key IS NOT NULL AND object_key != ''");
                        $stKeys->execute([$vmDays]);
                        foreach ($stKeys->fetchAll(PDO::FETCH_COLUMN) as $objKey) {
                            if (!empty($objKey)) {
                                BucketFiles::delete($objKey);
                            }
                        }
                    }
                    $stmt = $db->prepare("DELETE FROM {$vmTable} WHERE origtime < UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))");
                    $stmt->execute([$vmDays]);
                    $counts['voicemail'] += $stmt->rowCount();
                } catch (\Throwable $e) {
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
                }
            }
        }

        // 3. Fax logs older than ret_fax_days (fax_received, fax_sent, and legacy pbx_fax_log)
        $faxDays = (int)$cfg['ret_fax_days'];
        if ($faxDays > 0) {
            $faxTables = [
                ['table' => 'fax_received', 'ts' => 'received_at', 'cols' => ['tif_path', 'pdf_path']],
                ['table' => 'fax_sent',     'ts' => 'created_at',  'cols' => ['tif_path', 'pdf_path']],
                ['table' => 'pbx_fax_log',  'ts' => 'created_at',  'cols' => ['file_path', 'pdf_path']],
            ];
            foreach ($faxTables as $ft) {
                try {
                    $colList = implode(', ', $ft['cols']);
                    $stmt = $db->prepare("SELECT id, {$colList} FROM {$ft['table']} WHERE {$ft['ts']} < DATE_SUB(NOW(), INTERVAL ? DAY)");
                    $stmt->execute([$faxDays]);
                    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        foreach ($ft['cols'] as $col) {
                            $p = (string)($row[$col] ?? '');
                            if ($p !== '') {
                                FaxStorage::remove($p);
                            }
                        }
                    }
                    $del = $db->prepare("DELETE FROM {$ft['table']} WHERE {$ft['ts']} < DATE_SUB(NOW(), INTERVAL ? DAY)");
                    $del->execute([$faxDays]);
                    $counts['fax'] += $del->rowCount();
                } catch (\Throwable $e) {
                }
            }
        }

        // 4. Chat messages older than ret_chat_days
        $chatDays = (int)$cfg['ret_chat_days'];
        if ($chatDays > 0) {
            try {
                $stmt = $db->prepare("DELETE FROM chat_messages WHERE created_at < DATE_SUB(NOW(), INTERVAL ? DAY)");
                $stmt->execute([$chatDays]);
                $counts['chat'] += $stmt->rowCount();
            } catch (\Throwable $e) {
            }
        }

        // 5. CDR records older than ret_cdr_days across both asteriskcdr and cdrs/callcenter_notes
        $cdrDays = (int)$cfg['ret_cdr_days'];
        if ($cdrDays > 0) {
            try {
                $stmt = $db->prepare("UPDATE queue_survey_results SET caller = '' WHERE caller <> '' AND created_at < DATE_SUB(NOW(), INTERVAL ? DAY)");
                $stmt->execute([$cdrDays]);
            } catch (\Throwable $e) {
            }
            try {
                $stmtAi = $db->prepare("DELETE FROM cdr_ai WHERE cdr_id IN (SELECT id FROM asteriskcdr WHERE calldate < DATE_SUB(NOW(), INTERVAL ? DAY))");
                $stmtAi->execute([$cdrDays]);
            } catch (\Throwable $e) {
            }
            try {
                $notes = $cfg['ret_cdr_action'] === 'delete'
                    ? "DELETE FROM callcenter_notes WHERE call_id IN (SELECT call_id FROM cdrs WHERE start_time < DATE_SUB(NOW(), INTERVAL ? DAY))"
                    : "UPDATE callcenter_notes SET customer_name = 'REDACTED', phone = 'REDACTED', notes = '[REDACTED]'
                       WHERE call_id IN (SELECT call_id FROM cdrs WHERE start_time < DATE_SUB(NOW(), INTERVAL ? DAY))";
                $db->prepare($notes)->execute([$cdrDays]);
            } catch (Throwable $e) {
            }
            try {
                $delete = $cfg['ret_cdr_action'] === 'delete';
                if ($delete) {
                    // Recording retention is independent of CDR retention. Keep only the
                    // anonymized CDR and its storage reference until the worker removes it.
                    $unconfirmed = $recDays > 0 ? "AND LOCATE(?, userfield) <> 1 AND userfield NOT LIKE 's3:recordings/%'" : '';
                    $stmt = $db->prepare("DELETE FROM asteriskcdr WHERE calldate < DATE_SUB(NOW(), INTERVAL ? DAY)
                        AND NOT EXISTS (SELECT 1 FROM privacy_recording_removals WHERE path_hash = SHA2(asteriskcdr.userfield, 256))
                        {$unconfirmed}");
                    $stmt->execute($recDays > 0 ? [$cdrDays, PrivacyRecordingRemoval::monitorPrefix()] : [$cdrDays]);
                    $counts['cdr'] += $stmt->rowCount();
                }
                $stmt = $db->prepare(
                    "UPDATE asteriskcdr
                     SET src = 'REDACTED', dst = 'REDACTED', clid = 'REDACTED'
                     WHERE calldate < DATE_SUB(NOW(), INTERVAL ? DAY)
                       AND (src != 'REDACTED' OR dst != 'REDACTED' OR clid != 'REDACTED')"
                );
                $stmt->execute([$cdrDays]);
                $counts['cdr'] += $stmt->rowCount();
            } catch (\Throwable $e) {
            }
        }

        $now = date('Y-m-d H:i:s');
        $summary = sprintf(
            'recordings=%d, recordings_pending=%d, voicemail=%d, fax=%d, chat=%d, cdr=%d',
            $counts['recordings'],
            $counts['recordings_pending'],
            $counts['voicemail'],
            $counts['fax'],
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
                 WHERE src = ? OR dst = ? OR src LIKE ? OR dst LIKE ?
                 ORDER BY calldate DESC LIMIT 200"
            );
            $stmt->execute([$clean, $clean, $like, $like]);
            $cdrs = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($cdrs as $c) {
                $uf = trim((string)($c['userfield'] ?? ''));
                if ($uf !== '' && PrivacyRecordingRemoval::isRecordingPath($uf) && (RecordingStorage::isRemote($uf) || is_file($uf))) {
                    $recordingFiles[$uf] = $uf;
                }
            }
        } catch (\Throwable $e) {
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
            }
        }

        $signalingCount = 0;
        try {
            $stmt = $db->prepare(
                "SELECT COUNT(*) FROM pbx_signaling_events WHERE from_uri LIKE ? OR to_uri LIKE ?"
            );
            $stmt->execute([$uriLike, $uriLike]);
            $signalingCount = (int)$stmt->fetchColumn();
        } catch (\Throwable $e) {
        }

        return [
            'query'           => $clean,
            'digits'          => $digitsOnly,
            'cdr_count'       => count($cdrs),
            'cdrs'            => array_slice($cdrs, 0, 25),
            'all_cdrs'        => $cdrs,
            'recording_count' => count($recordingFiles),
            'recording_files' => array_values($recordingFiles),
            'voicemail_count' => count($voicemails),
            'voicemails'      => $voicemails,
            'fax_count'       => count($faxes),
            'faxes'           => $faxes,
            'signaling_count' => $signalingCount,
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
                WHERE (src = ? OR dst = ? OR src LIKE ? OR dst LIKE ?) AND userfield <> ''");
            $stmt->execute([$clean, $clean, $like, $like]);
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
        }

        $anonCdrs = 0;
        try {
            $stmt = $db->prepare("UPDATE queue_survey_results SET caller = '' WHERE caller = ? OR caller LIKE ?");
            $stmt->execute([$clean, $like]);
        } catch (\Throwable $e) {
        }
        try {
            $stmtAi = $db->prepare(
                "DELETE FROM cdr_ai WHERE cdr_id IN (
                    SELECT id FROM asteriskcdr WHERE src = ? OR dst = ? OR src LIKE ? OR dst LIKE ?
                )"
            );
            $stmtAi->execute([$clean, $clean, $like, $like]);
        } catch (\Throwable $e) {
        }
        try {
            $stmt = $db->prepare(
                "UPDATE asteriskcdr
                 SET src = IF(src = ? OR src LIKE ?, 'REDACTED', src),
                     dst = IF(dst = ? OR dst LIKE ?, 'REDACTED', dst),
                     clid = 'REDACTED'
                 WHERE src = ? OR dst = ? OR src LIKE ? OR dst LIKE ?"
            );
            $stmt->execute([$clean, $like, $clean, $like, $clean, $clean, $like, $like]);
            $anonCdrs += $stmt->rowCount();
        } catch (\Throwable $e) {
        }

        $delVm = 0;
        try {
            $stmt = $db->prepare("DELETE FROM voicemail_ai WHERE mailbox = ?");
            $stmt->execute([$digits]);
        } catch (\Throwable $e) {
        }
        try {
            $stmtArchive = $db->prepare("SELECT object_key FROM voicemail_archive WHERE (mailbox = ? OR callerid LIKE ?) AND object_key IS NOT NULL AND object_key != ''");
            $stmtArchive->execute([$digits, $cidLike]);
            foreach ($stmtArchive->fetchAll(PDO::FETCH_COLUMN) as $objKey) {
                if (!empty($objKey)) {
                    BucketFiles::delete($objKey);
                }
            }
            $stmt = $db->prepare("DELETE FROM voicemail_archive WHERE mailbox = ? OR callerid LIKE ?");
            $stmt->execute([$digits, $cidLike]);
            $delVm += $stmt->rowCount();
        } catch (\Throwable $e) {
        }
        try {
            $stmt = $db->prepare("DELETE FROM pbx_voicemail_archive WHERE mailboxuser = ? OR callerid LIKE ?");
            $stmt->execute([$digits, $cidLike]);
            $delVm += $stmt->rowCount();
        } catch (\Throwable $e) {
        }
        // The same messages in the spool: the person's own mailbox and what they left.
        require_once dirname(__DIR__) . '/VoicemailService.php';
        $cidRe = '/^' . str_replace('%', '.*', preg_quote($cidLike, '/')) . '$/';
        $delVm += VoicemailService::purgeSpool(fn(string $box, int $t, string $cid) => $box === $digits || preg_match($cidRe, $cid) === 1);
        try {
            $stmt = $db->prepare("DELETE FROM ai_requests WHERE caller = ? OR caller LIKE ?");
            $stmt->execute([$clean, $like]);
        } catch (\Throwable $e) {
        }

        $delFax = 0;
        $faxFilePaths = [];
        foreach ($info['faxes'] as $fax) {
            foreach (['file_path', 'pdf_path', 'tif_path'] as $col) {
                $p = (string)($fax[$col] ?? '');
                if ($p !== '') {
                    $faxFilePaths[$p] = $p;
                }
            }
        }
        foreach ([
            ['SELECT tif_path, pdf_path FROM fax_received WHERE caller_id LIKE ? OR did_extension LIKE ?', ['tif_path', 'pdf_path']],
            ['SELECT tif_path, pdf_path FROM fax_sent WHERE sender_extension LIKE ? OR destination_number LIKE ?', ['tif_path', 'pdf_path']],
            ['SELECT file_path, pdf_path FROM pbx_fax_log WHERE caller_id LIKE ? OR destination LIKE ?', ['file_path', 'pdf_path']],
        ] as [$sql, $cols]) {
            try {
                $stmtFax = $db->prepare($sql);
                $stmtFax->execute([$like, $like]);
                foreach ($stmtFax->fetchAll(PDO::FETCH_ASSOC) as $faxRow) {
                    foreach ($cols as $col) {
                        $p = (string)($faxRow[$col] ?? '');
                        if ($p !== '') {
                            $faxFilePaths[$p] = $p;
                        }
                    }
                }
            } catch (\Throwable $e) {
            }
        }
        foreach ($faxFilePaths as $p) {
            FaxStorage::remove($p);
        }
        try {
            $stmt = $db->prepare("DELETE FROM fax_received WHERE caller_id LIKE ? OR did_extension LIKE ?");
            $stmt->execute([$like, $like]);
            $delFax += $stmt->rowCount();
        } catch (\Throwable $e) {
        }
        try {
            $stmt = $db->prepare("DELETE FROM fax_sent WHERE sender_extension LIKE ? OR destination_number LIKE ?");
            $stmt->execute([$like, $like]);
            $delFax += $stmt->rowCount();
        } catch (\Throwable $e) {
        }
        try {
            $stmt = $db->prepare("DELETE FROM pbx_fax_log WHERE caller_id LIKE ? OR destination LIKE ?");
            $stmt->execute([$like, $like]);
            $delFax += $stmt->rowCount();
        } catch (\Throwable $e) {
        }

        $delSig = 0;
        try {
            $stmt = $db->prepare("DELETE FROM pbx_signaling_events WHERE from_uri LIKE ? OR to_uri LIKE ?");
            $stmt->execute([$uriLike, $uriLike]);
            $delSig = $stmt->rowCount();
        } catch (\Throwable $e) {
        }

        $maskedTarget = substr($digits, 0, 3) . str_repeat('*', max(2, strlen($digits) - 5)) . substr($digits, -2);
        if (function_exists('writeAuditLog')) {
            writeAuditLog(
                'privacy',
                'subject_erasure',
                $maskedTarget,
                "Subject erasure {$maskedTarget}: cdr_anonymized={$anonCdrs}, recordings_deleted={$deletedRecs}, recordings_pending={$pendingRecs}, voicemail_deleted={$delVm}, fax_deleted={$delFax}, signaling_deleted={$delSig}",
                'delete',
                $_SESSION['user_id'] ?? null
            );
        }

        if ($pendingRecs > 0) {
            return ['success' => false, 'error' => sprintf(t('privacy.msg_erased_pending'), $pendingRecs),
                'recordings_deleted' => $deletedRecs, 'recordings_pending' => $pendingRecs];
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
