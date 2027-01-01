<?php
require_once dirname(__DIR__) . '/repositories/FaxInboxRepository.php';
require_once dirname(__DIR__) . '/repositories/FaxSettingsRepository.php';
require_once __DIR__ . '/../asterisk_helper.php';
require_once __DIR__ . '/../text_fax_helper.php';
require_once __DIR__ . '/../db_helper.php';
require_once __DIR__ . '/FaxCoverService.php';

/**
 * Fax send service
 */
class FaxSendService {
    /** Faxes one user may send in an hour, until an administrator changes it. */
    public const DEFAULT_LIMIT_PER_HOUR = 30;
    public const MAX_PDF_BYTES = 26214400; // 25 MiB
    public const MAX_PAGES = 100;

    /**
     * Uploads a PDF and converts it to TIFF G4, records it in fax_sent and
     * creates a .call spool file for Asterisk SendFAX(). It used to be
     * embedded in fax_send.php; moved here during the MVC migration
     * (2026-08-22), logic UNCHANGED (security notes included).
     *
     * @return array{success:bool, message?:string, error?:string}
     */
    public static function sendFax(array $post, array $files, int $userId, string $userExt): array
    {
        $csrf_token = $post['csrf_token'] ?? '';
        // These two fields are embedded raw into the Asterisk call file (.call)
        // (Channel:/SetVar: lines) — if non-digit characters (especially \r\n)
        // were accepted, arbitrary extra directives (e.g. Application: System)
        // could be injected into the file, so they are limited to digits.
        $dest_number = preg_replace('/[^0-9]/', '', trim($post['dest_number'] ?? ''));
        // The "Upload PDF" / "Write text" tabs share the same form (fax_send/index.php)
        // — this field says which tab is active; PDF is the default (backward compatible).
        $compose_mode = (($post['compose_mode'] ?? 'pdf') === 'text') ? 'text' : 'pdf';

        // Sender identity: a regular fax user ALWAYS uses their own extension —
        // a different value in the POST (the field is read-only, but that is
        // not a server-side guarantee) is silently ignored. An admin can pick
        // a real/active fax unit from a dropdown in the panel
        // (fax_send/index.php) and send ON ITS BEHALF — but the choice is still
        // checked against the DB, so a missing/inactive extension cannot be
        // injected into the TSID/header by tampering with the POST
        // (2026-08-31, user request).
        $requested_sender_did = preg_replace('/[^0-9]/', '', trim($post['sender_did'] ?? ''));
        $current_role = userEffectiveRole();
        $effective_user_id = $userId > 0 ? $userId : (int) ($_SESSION['user_id'] ?? 0);
        if ($current_role === 'admin' && $requested_sender_did !== '') {
            $sender_did = self::faxOwner($requested_sender_did) !== [] ? $requested_sender_did : $userExt;
        } elseif ($requested_sender_did !== '' && in_array($requested_sender_did, FaxInboxRepository::sendableNumbers($effective_user_id), true)) {
            // A fax user with several numbers sends from the one they choose, and only from theirs.
            $sender_did = $requested_sender_did;
        } else {
            // All of a user's numbers can be shared, and then they have no login number; a person
            // linked to a unit has a phone extension, which is no fax number.
            $sender_did = FaxInboxRepository::sendableNumbers($effective_user_id)[0] ?? ($current_role === 'admin' ? $userExt : '');
        }

        if (!verifyCSRFToken($csrf_token)) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }
        if (empty($sender_did) || !preg_match('/^\d+$/', (string)$sender_did)) {
            return ['success' => false, 'error' => t('fax_send.no_number')];
        }
        if (empty($dest_number)) {
            return ['success' => false, 'error' => t('srv_fax.err_to')];
        }

        $safe_text_html = '';
        if ($compose_mode === 'pdf') {
            if (!isset($files['pdf_file']) || $files['pdf_file']['error'] !== UPLOAD_ERR_OK) {
                return ['success' => false, 'error' => t('srv_fax.err_pdf')];
            }

            $file_tmp = $files['pdf_file']['tmp_name'];
            $file_name = $files['pdf_file']['name'];
            $ext = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));
            $file_size = (int) ($files['pdf_file']['size'] ?? @filesize($file_tmp));

            if ($file_size <= 0 || $file_size > self::MAX_PDF_BYTES) {
                return ['success' => false, 'error' => t('srv_fax.err_pdf_only')];
            }
            if ($ext !== 'pdf' || !self::hasPdfSignature($file_tmp)) {
                return ['success' => false, 'error' => t('srv_fax.err_pdf_only')];
            }
        } else {
            // The editor's HTML comes from the browser (it can be tampered with
            // in the POST, untrusted) — it is cleaned against a whitelist by
            // TextFaxHelper::sanitizeHtml().
            $safe_text_html = TextFaxHelper::sanitizeHtml($post['fax_text_content'] ?? '');
            if (trim(strip_tags($safe_text_html)) === '') {
                return ['success' => false, 'error' => t('srv_fax.err_text')];
            }
        }
        if (AsteriskHelper::getPrimaryTrunkName() === null && !FaxSettingsRepository::isActiveFaxNumber($dest_number)) {
            return ['success' => false, 'error' => t('srv_fax.err_no_trunk')];
        }
        $refused = self::refusalFor($dest_number, (string) $sender_did, $effective_user_id, (string) $current_role);
        if ($refused !== null) {
            return ['success' => false, 'error' => $refused];
        }

        $db = getDB();

        // Process Fax Upload
        $timestamp = date('Ymd_His');
        $unique_id = uniqid();
        $year = date('Y');

        // Web-accessible archive directory for sent faxes (yol: /etc/ai-pbx.env)
        $sent_archive_dir = FAX_STORAGE_PATH . "/sent/$year";
        if (!is_dir($sent_archive_dir)) {
            @mkdir($sent_archive_dir, 0775, true);
            @chown($sent_archive_dir, 'asterisk');
        }
        // Group-writable whoever made it: mkdir's mode goes through the umask
        // (0775 -> 0755), and once an upgrade hands the directory to asterisk
        // (chown -R), the portal, which writes through group asterisk, could
        // no longer save an upload ("Permission denied", live system 2026-10-22).
        if (is_dir($sent_archive_dir) && (fileperms($sent_archive_dir) & 0020) === 0) {
            @chmod($sent_archive_dir, 02775);
        }

        $spool_dir = FAX_OUTGOING_SPOOL; // /etc/ai-pbx.env
        if (!is_dir($spool_dir)) {
            @mkdir($spool_dir, 0775, true);
            @chown($spool_dir, 'asterisk');
        }

        $file_sender = (string) preg_replace('/[^0-9]/', '', (string) $sender_did) ?: 'fax';
        $archived_pdf = "$sent_archive_dir/send_{$file_sender}_{$timestamp}_{$unique_id}.pdf";
        $archived_tif = "$sent_archive_dir/send_{$file_sender}_{$timestamp}_{$unique_id}.tif";

        if ($compose_mode === 'pdf') {
            if (!move_uploaded_file($file_tmp, $archived_pdf)) {
                return ['success' => false, 'error' => t('srv_fax.err_save')];
            }
        } else {
            try {
                TextFaxHelper::htmlToPdf($safe_text_html, $archived_pdf);
            } catch (\Throwable $e) {
                return ['success' => false, 'error' => sprintf(t('srv_fax.err_text_pdf'), $e->getMessage())];
            }
        }
        $coverSettings = FaxCoverService::effectiveSettingsFor($post, $effective_user_id, (string) $current_role, (string) $sender_did);
        if (FaxCoverService::wanted($post, $coverSettings)) {
            try {
                FaxCoverService::prepend($archived_pdf, FaxCoverService::fieldsFromPost($post), (string) $sender_did, $coverSettings, (string) $dest_number);
            } catch (\Throwable $e) {
                @unlink($archived_pdf);
                return ['success' => false, 'error' => sprintf(t('fax_cover.err_make'), $e->getMessage())];
            }
        }
        @chown($archived_pdf, 'asterisk');

        // Convert PDF to Fax TIFF G4 format via Ghostscript (gs) with strict sandboxing & page cap.
        $gs_cmd = 'timeout 30 ' . escapeshellarg(GS_BINARY)
            . ' -q -P- -dSAFER -dNOPLATFONTS -dNOPAUSE -dBATCH -dFirstPage=1 -dLastPage=' . (self::MAX_PAGES + 1)
            . ' -sDEVICE=tiffg4 -r204x196 -sOutputFile=' . escapeshellarg($archived_tif)
            . ' -f ' . escapeshellarg($archived_pdf) . ' 2>&1';
        exec($gs_cmd, $output, $return_code);

        if ($return_code !== 0 || !(file_exists($archived_tif) && filesize($archived_tif) > 0)) {
            error_log('[FaxSendService] Ghostscript failed (rc=' . $return_code . '): ' . implode(' ', $output));
            @unlink($archived_pdf);
            @unlink($archived_tif);
            return ['success' => false, 'error' => sprintf(t('srv_fax.err_tiff'), 'PDF conversion failed')];
        }
        @chown($archived_tif, 'asterisk');

        // Detect page count using tiffinfo
        $page_count = 1;
        $tiffinfo_cmd = 'tiffinfo -- ' . escapeshellarg($archived_tif) . " 2>/dev/null | grep -c 'TIFF Directory'";
        $detected_pages = intval(trim((string) shell_exec($tiffinfo_cmd)));
        if ($detected_pages > 0) {
            $page_count = $detected_pages;
        }
        if ($page_count > self::MAX_PAGES) {
            @unlink($archived_pdf);
            @unlink($archived_tif);
            return ['success' => false, 'error' => sprintf(t('srv_fax.err_tiff'), 'Max ' . self::MAX_PAGES . ' pages')];
        }

        // Insert record into MySQL fax_sent table
        try {
            $stmt = $db->prepare('INSERT INTO fax_sent (user_id, sender_extension, destination_number, pdf_path, tif_path, pages, status, created_at) VALUES (?, ?, ?, ?, ?, ?, "PENDING", NOW())');
            $stmt->execute([$effective_user_id, $sender_did, $dest_number, $archived_pdf, $archived_tif, $page_count]);
            $fax_id = $db->lastInsertId();
        } catch (\Throwable $e) {
            @unlink($archived_pdf);
            @unlink($archived_tif);
            throw $e;
        }

        // Create Asterisk Call File for outbound SendFAX()
        try {
            self::submitCallFile((int)$fax_id, $dest_number, $sender_did, $archived_tif);
        } catch (\Exception $e) {
            $db->prepare("UPDATE fax_sent SET status = 'FAILED', error_message = ?, completed_at = NOW() WHERE id = ?")
               ->execute([$e->getMessage(), $fax_id]);
            return ['success' => false, 'error' => $e->getMessage()];
        }

        if (function_exists('writeAuditLog')) {
            writeAuditLog('fax', 'fax_sent', $fax_id, $sender_did . ' -> ' . $dest_number, 'create', $_SESSION['user_id'] ?? $effective_user_id);
        }

        return ['success' => true, 'message' => sprintf(t('srv_fax.queued'), $fax_id, $page_count)];
    }

    /**
     * Renders an exact monochrome fax preview (cover + uploaded PDF or written text, or cover-only)
     * without writing to the database, fax storage, or Asterisk spool.
     *
     * @return array{success: true, content_type: string, filename: string, bytes: string}|array{success: false, error: string}
     */
    public static function buildPreview(array $post, array $files, int $userId, string $userExt, string $userRole, bool $allowDraftCoverOverride = false): array
    {
        $reqSender = (string) preg_replace('/[^0-9]/', '', trim((string) ($post['sender_did'] ?? '')));
        if ($userRole === 'admin' && $reqSender !== '' && self::faxOwner($reqSender) !== []) {
            $previewSender = $reqSender;
        } elseif ($reqSender !== '' && in_array($reqSender, FaxInboxRepository::sendableNumbers($userId), true)) {
            $previewSender = $reqSender;
        } else {
            $previewSender = FaxInboxRepository::sendableNumbers($userId)[0] ?? $userExt;
        }

        $settings = FaxCoverService::effectiveSettingsFor($post, $userId, $userRole, (string) $previewSender);
        $isComposeForm = array_key_exists('compose_mode', $post);

        // The settings page previews what is in its form before saving.
        if (isset($post['fax_cover_company']) && ($userRole === 'admin' || $allowDraftCoverOverride)) {
            $settings['company'] = mb_substr(trim((string) $post['fax_cover_company']), 0, 120);
            $settings['notice'] = mb_substr(trim((string) ($post['fax_cover_notice'] ?? '')), 0, 1000);
            $settings['logo'] = !empty($post['fax_cover_logo']);
        }

        $fields = FaxCoverService::fieldsFromPost($post);
        $destNumber = (string) preg_replace('/[^0-9+]/', '', (string) ($post['dest_number'] ?? ''));

        // Cover-only preview from Fax Settings -> Cover Page (global form or shared template row).
        if (!$isComposeForm) {
            return self::buildCoverOnlyPreview($fields, $settings, (string) $previewSender, $destNumber);
        }

        $composeMode = (($post['compose_mode'] ?? 'pdf') === 'text') ? 'text' : 'pdf';
        $wantsCover = FaxCoverService::wanted($post, $settings);
        $hasBody = false;
        $safeHtml = '';
        $uploadedPdfTmp = '';

        if ($composeMode === 'text') {
            $safeHtml = TextFaxHelper::sanitizeHtml((string) ($post['fax_text_content'] ?? ''));
            $hasBody = trim(strip_tags($safeHtml)) !== '';
        } else {
            $fileErr = (int) ($files['pdf_file']['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($fileErr === UPLOAD_ERR_OK) {
                $uploadedPdfTmp = (string) ($files['pdf_file']['tmp_name'] ?? '');
                $fileName = (string) ($files['pdf_file']['name'] ?? '');
                $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
                $fileSize = (int) ($files['pdf_file']['size'] ?? @filesize($uploadedPdfTmp));
                if ($fileSize <= 0 || $fileSize > self::MAX_PDF_BYTES || $ext !== 'pdf' || !self::hasPdfSignature($uploadedPdfTmp)) {
                    return ['success' => false, 'error' => t('srv_fax.err_pdf_only')];
                }
                $hasBody = true;
            } elseif ($fileErr !== UPLOAD_ERR_NO_FILE) {
                return ['success' => false, 'error' => t('srv_fax.err_pdf')];
            }
        }

        if (!$hasBody) {
            if (!$wantsCover) {
                return ['success' => false, 'error' => $composeMode === 'text' ? t('srv_fax.err_text') : t('srv_fax.err_pdf')];
            }
            return self::buildCoverOnlyPreview($fields, $settings, (string) $previewSender, $destNumber);
        }

        $workPdf = tempnam(sys_get_temp_dir(), 'aipbx_faxprev');
        if ($workPdf === false) {
            return ['success' => false, 'error' => t('fax_cover.err_read')];
        }
        try {
            if ($composeMode === 'pdf') {
                if (!@copy($uploadedPdfTmp, $workPdf)) {
                    return ['success' => false, 'error' => t('srv_fax.err_pdf')];
                }
            } else {
                TextFaxHelper::htmlToPdf($safeHtml, $workPdf);
            }

            $bodyPages = FaxCoverService::pageCount($workPdf);
            if ($bodyPages < 1) {
                return ['success' => false, 'error' => t('fax_cover.err_read')];
            }
            if ($bodyPages + ($wantsCover ? 1 : 0) > self::MAX_PAGES) {
                return ['success' => false, 'error' => sprintf(t('srv_fax.err_tiff'), 'Max ' . self::MAX_PAGES . ' pages')];
            }

            if ($wantsCover) {
                FaxCoverService::prepend($workPdf, $fields, (string) $previewSender, $settings, $destNumber);
            }

            $faxPdf = FaxCoverService::pdfToMonochromeFaxPdf($workPdf, self::MAX_PAGES);
            if ($faxPdf === null) {
                $faxPdf = (string) file_get_contents($workPdf);
            }
            if ($faxPdf === '') {
                return ['success' => false, 'error' => t('fax_cover.err_read')];
            }
            return [
                'success' => true,
                'content_type' => 'application/pdf',
                'filename' => 'fax_preview.pdf',
                'bytes' => $faxPdf,
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        } finally {
            @unlink($workPdf);
        }
    }

    /**
     * @param array{to: string, subject: string, message: string} $fields
     * @param array{company: string, notice: string, logo: bool} $settings
     * @return array{success: true, content_type: string, filename: string, bytes: string}|array{success: false, error: string}
     */
    private static function buildCoverOnlyPreview(array $fields, array $settings, string $senderExt, string $destNumber): array
    {
        try {
            $pdf = FaxCoverService::previewPdf($fields, $settings, $senderExt, $destNumber);
            if ($pdf !== null) {
                return [
                    'success' => true,
                    'content_type' => 'application/pdf',
                    'filename' => 'fax_cover_preview.pdf',
                    'bytes' => $pdf,
                ];
            }
            $png = FaxCoverService::previewPng($fields, $settings, $senderExt, $destNumber);
            if ($png === '') {
                return ['success' => false, 'error' => t('fax_cover.err_read')];
            }
            return [
                'success' => true,
                'content_type' => 'image/png',
                'filename' => 'fax_cover_preview.png',
                'bytes' => $png,
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Why this fax must not be sent, or null. Shared by a new send and a resend.
     *
     * The hourly limit stops a stolen account from sending in bulk (live system,
     * 2026-11-01). Deleted faxes count too: deleting the history must not free the
     * limit. Administrators are not limited.
     */
    public static function refusalFor(string $destNumber, string $senderExt, int $userId, string $role): ?string
    {
        $limit = (int) getSystemSetting('fax_send_limit_per_hour', (string) self::DEFAULT_LIMIT_PER_HOUR);
        if ($role !== 'admin' && $limit > 0 && self::sentInLastHour($userId) >= $limit) {
            writeAuditLog(null, 'fax_sent', $userId, "Fax refused: hourly limit of {$limit} reached (extension {$senderExt})", 'security');
            return sprintf(t('srv_fax.err_limit'), $limit);
        }
        if (!self::hasDialplanMatch($destNumber, self::dialContextFor($senderExt))) {
            return t('srv_fax.err_no_route');
        }
        return null;
    }

    private static function sentInLastHour(int $userId): int
    {
        $sent = (int) DBHelper::fetchColumn(
            'SELECT COUNT(*) FROM fax_sent WHERE user_id = ? AND created_at > (NOW() - INTERVAL 1 HOUR)',
            [$userId]
        );
        $deleted = (int) DBHelper::fetchColumn(
            "SELECT COUNT(*) FROM sys_audit_log WHERE user_id = ? AND entity_type = 'fax_sent' AND action = 'delete'
             AND created_at > (NOW() - INTERVAL 1 HOUR)",
            [$userId]
        );
        return $sent + $deleted;
    }

    /**
     * Asks Asterisk whether the number can be dialled from this context: a number
     * with no route used to wait out every retry and then read "no answer". Only a
     * clear "no" refuses the fax; if Asterisk cannot be asked, the fax goes on.
     */
    private static function hasDialplanMatch(string $number, string $context): bool
    {
        $res = AsteriskHelper::execCLI("dialplan show {$number}@{$context}");
        return !str_contains((string) ($res['output'] ?? ''), 'There is no existence');
    }

    /** Checks that the file begins with a PDF magic header (%PDF-x.y) and is not a PostScript polyglot. */
    public static function hasPdfSignature(string $path): bool
    {
        $head = @file_get_contents($path, false, null, 0, 1024);
        if (!is_string($head) || str_contains($head, '%!PS')) {
            return false;
        }
        $trimmed = ltrim($head, "\xEF\xBB\xBF \t\r\n");
        return (bool) preg_match('/^%PDF-[12]\.[0-9]/', $trimmed);
    }

    /**
     * The active fax user or fax unit a number belongs to.
     *
     * @return array<string, mixed>
     */
    private static function faxOwner(string $number): array
    {
        return FaxSettingsRepository::findActiveSenderIdentity($number);
    }

    private static function dialContextFor(string $senderExt): string
    {
        $row = self::faxOwner($senderExt);
        if (!isset($row['outbound_group'])) {
            $row = DBHelper::fetchOne('SELECT outbound_group FROM sys_users WHERE extension = ?', [$senderExt]) ?: [];
        }
        $group = max(1, (int) ($row['outbound_group'] ?? 1));
        return $group > 1 ? "from-internal-desktop-{$group}" : 'from-internal-desktop';
    }

    /**
     * Creates and submits the real Asterisk .call spool file for the given
     * fax_sent record — SHARED by sendFax() (a new send) and
     * FaxSentService::resendFax() (re-sending a failed record with the same
     * TIFF, 2026-08-31). Kept in one place so the MaxRetries/header/TSID logic
     * does not drift apart in two places.
     */
    public static function submitCallFile(int $faxId, string $destNumber, string $senderExt, string $tifPath): void
    {
        $max_retries = intval(getSystemSetting('fax_max_retries', '2'));
        $retry_time = intval(getSystemSetting('fax_retry_time', '60'));
        $wait_time = intval(getSystemSetting('fax_wait_time', '30'));

        // Sender name shown in the fax header (the dialplan's FAXOPT(headerinfo)
        // appends to it) — ALWAYS the owner of the extension that really sends
        // (senderExt), NOT the name of the signed-in person (an admin may have
        // picked another fax unit; for a regular fax user senderExt is their
        // own extension anyway, same behaviour as the old code).
        $db = getDB();
        $sender_row = self::faxOwner($senderExt);
        if ($sender_row === []) {
            $stmt = $db->prepare("SELECT full_name, cid_external, permission_group_id, outbound_group FROM sys_users WHERE extension = ?");
            $stmt->execute([$senderExt]);
            $sender_row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        }

        $perm_grp = (int) ($sender_row['permission_group_id'] ?? 0);
        $has_group = isset($sender_row['outbound_group']);
        $out_grp = $has_group ? max(1, (int) $sender_row['outbound_group']) : 1;
        if (!$has_group && !empty($_SESSION['user_id'])) {
            $uStmt = $db->prepare("SELECT permission_group_id, outbound_group FROM sys_users WHERE id = ?");
            $uStmt->execute([(int) $_SESSION['user_id']]);
            $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
            if ($uRow) {
                if ($perm_grp === 0) {
                    $perm_grp = (int) ($uRow['permission_group_id'] ?? 0);
                }
                $out_grp = max(1, (int) ($uRow['outbound_group'] ?? 1));
            }
        }
        $dial_context = $out_grp > 1 ? "from-internal-desktop-{$out_grp}" : 'from-internal-desktop';

        $sender_name = trim(preg_replace('/[\r\n]+/', ' ', $sender_row['full_name'] ?? ''));
        $sender_name_var = $sender_name !== '' ? "{$sender_name} ({$senderExt})" : $senderExt;

        // The call file used to specify NO CallerID: at all — the call went out
        // as "Anonymous" and was blocked by the trunk (2026-08-31).
        // sys_users.cid_external (e.g. area code/prefix + extension) is used
        // here. When it is empty (cid_external not set) we fall back to the
        // extension itself (better than sending no CID at all).
        $sender_cid = preg_replace('/[^0-9]/', '', trim($sender_row['cid_external'] ?? ''));
        $has_own_cid = $sender_cid !== '';
        if ($sender_cid === '') $sender_cid = $senderExt;
        $caller_id_line = "<$sender_cid>";

        // Fax calls NEVER send a display name — this is fixed ON PURPOSE and
        // does NOT look at the send_caller_name option in the trunk settings
        // (2026-08-31, the user clarified: "fax calls must never send a name,
        // the other subscribers' calls should follow that setting" — that
        // setting is applied only to normal extension->outside calls in
        // SyncDialplan.php::buildTrunkCallerIdLine()).
        // Faxes no longer go out through a fixed PJSIP trunk but through the
        // system's real numbering plan and outbound routes (pbx_outbound_routes)
        // over a native Local channel (Local/$dest@from-internal-pbx/n).
        $dest_dial = preg_replace('/[^0-9+*#]/', '', trim($destNumber));
        $safe_fax_dest = preg_replace('/[^0-9+*#]/', '', trim($destNumber));
        $safe_fax_sender = preg_replace('/[^0-9]/', '', trim($senderExt));
        $safe_sender_name = str_replace(["\r", "\n"], '', (string)$sender_name_var);

        $call_file_content = "Channel: Local/$dest_dial@$dial_context/n\n" .
                             "CallerID: $caller_id_line\n" .
                             "MaxRetries: $max_retries\n" .
                             "RetryTime: $retry_time\n" .
                             "WaitTime: $wait_time\n" .
                             "Context: outbound-fax\n" .
                             "Extension: s\n" .
                             "Priority: 1\n" .
                             ($perm_grp > 0 ? "SetVar: __PERMISSION_GROUP_ID=$perm_grp\n" : '') .
                             // The fax account's own outside number beats the trunk's, as on a phone call
                             // (the route reads CID_EXTERNAL; a Local channel has none of its own) (#157).
                             ($has_own_cid ? "SetVar: __CID_EXTERNAL=$sender_cid\n" : '') .
                             "SetVar: FAX_TIF_PATH=$tifPath\n" .
                             "SetVar: FAX_DEST=$safe_fax_dest\n" .
                             "SetVar: FAX_SENDER=$safe_fax_sender\n" .
                             "SetVar: FAX_SENDER_NAME=$safe_sender_name\n" .
                             "SetVar: FAX_ID=$faxId\n" .
                             // Inherited by the outbound leg: the route skips call recording
                             // and the jitter buffer for a fax.
                             "SetVar: __AIPBX_FAX=1\n";

        // The temp file is written on the SAME file system as the spool: only
        // then is rename() atomic — moving from /tmp becomes copy+delete and
        // Asterisk could read a half file. 0660 instead of 0666 (world-writable).
        $tmp_call_file = FAX_OUTGOING_SPOOL . "/.fax_$faxId.call.tmp";
        $asterisk_spool = ASTERISK_CALL_SPOOL . "/fax_$faxId.call";

        if (file_put_contents($tmp_call_file, $call_file_content) === false) {
            throw new \Exception('Fax call file could not be written: ' . $tmp_call_file);
        }
        @chgrp($tmp_call_file, 'asterisk');
        chmod($tmp_call_file, 0660);
        if (!rename($tmp_call_file, $asterisk_spool)) {
            @unlink($tmp_call_file);
            throw new \Exception('Fax call file could not be placed in the Asterisk spool: ' . ASTERISK_CALL_SPOOL);
        }
    }
}
