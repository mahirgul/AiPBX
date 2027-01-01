<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/db_helper.php';
require_once dirname(__DIR__) . '/text_fax_helper.php';
require_once dirname(__DIR__) . '/repositories/FaxSettingsRepository.php';

/**
 * The cover page of a sent fax: one template for the whole organisation, set on the Fax Units page.
 * The cover is made as a PDF and goes in front of the document before it becomes a fax image, so the
 * archived PDF shows what was sent.
 */
final class FaxCoverService
{
    public const MODES = ['off', 'optional', 'required'];
    public const UNIT_MODES = ['inherit', 'off', 'optional', 'required'];

    /** @return array{mode: string, company: string, notice: string, logo: bool} */
    public static function settings(): array
    {
        $mode = (string) getSystemSetting('fax_cover_mode', 'off');
        return [
            'mode' => in_array($mode, self::MODES, true) ? $mode : 'off',
            'company' => (string) getSystemSetting('fax_cover_company', ''),
            'notice' => (string) getSystemSetting('fax_cover_notice', ''),
            'logo' => getSystemSetting('fax_cover_logo', '0') === '1',
        ];
    }

    /** @return list<array{id: int|string, name: string, company: string, notice: string, logo: int|string}> organization-wide shared cover templates */
    public static function sharedTemplates(): array
    {
        return getDB()->query('SELECT id, name, company, notice, logo FROM pbx_fax_cover_templates WHERE user_id IS NULL ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array{id: int|string, name: string, company: string, notice: string, logo: int|string}> a user's own templates */
    public static function templatesFor(int $userId): array
    {
        $stmt = getDB()->prepare('SELECT id, name, company, notice, logo FROM pbx_fax_cover_templates WHERE user_id = ? ORDER BY name');
        $stmt->execute([$userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Parses a Fax Unit's dropdown choice ('inherit', 'off', 'optional', 'required', or 'tpl:<id>')
     * into normalized DB columns.
     *
     * @return array{mode: string, template_id: ?int}
     */
    public static function parseUnitCoverChoice(string $choice): array
    {
        $choice = trim($choice);
        if (in_array($choice, self::UNIT_MODES, true)) {
            return ['mode' => $choice, 'template_id' => null];
        }
        if (preg_match('/^tpl:(\d+)$/', $choice, $m) === 1) {
            $tplId = (int) $m[1];
            $stmt = getDB()->prepare('SELECT id FROM pbx_fax_cover_templates WHERE id = ? AND user_id IS NULL LIMIT 1');
            $stmt->execute([$tplId]);
            if ($stmt->fetchColumn() !== false) {
                return ['mode' => 'inherit', 'template_id' => $tplId];
            }
        }
        return ['mode' => 'inherit', 'template_id' => null];
    }

    public static function formatUnitCoverChoice(string $mode, ?int $templateId): string
    {
        if ($templateId !== null && $templateId > 0) {
            return 'tpl:' . $templateId;
        }
        return in_array($mode, self::MODES, true) ? $mode : 'inherit';
    }

    /**
     * Effective cover policy for a given sending fax number (combines the unit's override
     * with the organization's default cover mode).
     *
     * @return array{mode: string, template_id: int}
     */
    public static function unitPolicyForSender(string $senderExt): array
    {
        $global = self::settings();
        $senderExt = trim($senderExt);
        if ($senderExt === '') {
            return ['mode' => $global['mode'], 'template_id' => 0];
        }
        $identity = FaxSettingsRepository::findActiveSenderIdentity($senderExt);
        $unitMode = (string) ($identity['fax_cover_mode'] ?? 'inherit');
        $unitTplId = (int) ($identity['fax_cover_template_id'] ?? 0);
        if ($unitTplId > 0) {
            $chk = getDB()->prepare('SELECT id FROM pbx_fax_cover_templates WHERE id = ? AND user_id IS NULL LIMIT 1');
            $chk->execute([$unitTplId]);
            if ($chk->fetchColumn() === false) {
                $unitTplId = 0;
            }
        }
        if (in_array($unitMode, self::MODES, true)) {
            $mode = $unitMode;
        } elseif ($unitTplId > 0) {
            // Assigning a specific cover template to a fax unit enables cover pages for that unit
            // even when the global default mode is 'off'.
            $mode = $global['mode'] === 'off' ? 'optional' : $global['mode'];
        } else {
            $mode = $global['mode'];
        }
        return ['mode' => $mode, 'template_id' => $unitTplId];
    }

    /**
     * Map of sender number => effective cover policy for client-side dynamic form updates.
     *
     * @param list<string> $numbers
     * @return array<string, array{mode: string, template_id: int}>
     */
    public static function unitCoverMap(array $numbers): array
    {
        $map = [];
        foreach (array_unique($numbers) as $num) {
            $num = trim((string) $num);
            if ($num !== '') {
                $map[$num] = self::unitPolicyForSender($num);
            }
        }
        return $map;
    }

    /**
     * Effective cover settings combining global defaults, the sending fax unit's policy/template,
     * and an optional template chosen by the sender. Shared templates (user_id IS NULL) are
     * usable by every sender; personal templates remain scoped to their owner (or admin).
     *
     * @return array{mode: string, company: string, notice: string, logo: bool}
     */
    public static function effectiveSettingsFor(array $post, int $userId, string $role, string $senderExt = ''): array
    {
        $global = self::settings();
        $policy = $senderExt !== '' ? self::unitPolicyForSender($senderExt) : ['mode' => $global['mode'], 'template_id' => 0];
        $resolved = [
            'mode' => $policy['mode'],
            'company' => $global['company'],
            'notice' => $global['notice'],
            'logo' => $global['logo'],
        ];

        $hasExplicit = array_key_exists('cover_template', $post);
        $id = $hasExplicit ? (int) $post['cover_template'] : $policy['template_id'];
        if ($id <= 0) {
            return $resolved;
        }
        $stmt = getDB()->prepare('SELECT user_id, company, notice, logo FROM pbx_fax_cover_templates WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return $resolved;
        }
        $isShared = $row['user_id'] === null;
        if (!$isShared && (int) $row['user_id'] !== $userId && $role !== 'admin') {
            return $resolved;
        }
        return [
            'mode' => $policy['mode'],
            'company' => (string) $row['company'],
            'notice' => (string) $row['notice'],
            'logo' => (int) $row['logo'] === 1,
        ];
    }

    /**
     * The organisation's settings with the template the sender chose. A template is its owner's: an
     * id of someone else's falls back to the organisation's, except for an administrator.
     *
     * @return array{mode: string, company: string, notice: string, logo: bool}
     */
    public static function settingsFor(array $post, int $userId, string $role): array
    {
        return self::effectiveSettingsFor($post, $userId, $role, '');
    }

    public static function saveSharedTemplate(array $post): array
    {
        if (!verifyCSRFToken($post['csrf_token'] ?? '')) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }
        $name = mb_substr(trim((string) ($post['template_name'] ?? '')), 0, 60);
        if ($name === '') {
            return ['success' => false, 'error' => t('fax_cover.err_template_name')];
        }
        $id = (int) ($post['template_id'] ?? 0);
        $db = getDB();
        $same = $db->prepare('SELECT id FROM pbx_fax_cover_templates WHERE user_id IS NULL AND name = ? AND id <> ?');
        $same->execute([$name, $id]);
        if ($same->fetchColumn() !== false) {
            return ['success' => false, 'error' => t('fax_cover.err_template_taken')];
        }
        $values = [
            $name,
            mb_substr(trim((string) ($post['template_company'] ?? '')), 0, 120),
            mb_substr(trim((string) ($post['template_notice'] ?? '')), 0, 1000),
            empty($post['template_logo']) ? 0 : 1,
        ];
        if ($id > 0) {
            $db->prepare('UPDATE pbx_fax_cover_templates SET name = ?, company = ?, notice = ?, logo = ? WHERE id = ? AND user_id IS NULL')->execute([...$values, $id]);
        } else {
            $db->prepare('INSERT INTO pbx_fax_cover_templates (name, company, notice, logo, user_id) VALUES (?, ?, ?, ?, NULL)')->execute($values);
        }
        writeAuditLog(null, 'fax_cover', 'template', "Shared cover template: {$name}", $id > 0 ? 'update' : 'create', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => sprintf(t('fax_cover.template_saved'), $name)];
    }

    public static function deleteSharedTemplate(array $post): array
    {
        if (!verifyCSRFToken($post['csrf_token'] ?? '')) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }
        $id = (int) ($post['template_id'] ?? 0);
        if ($id > 0) {
            $db = getDB();
            $db->prepare('UPDATE sys_did_mappings SET fax_cover_template_id = NULL WHERE fax_cover_template_id = ?')->execute([$id]);
            $db->prepare('UPDATE sys_users SET fax_cover_template_id = NULL WHERE fax_cover_template_id = ?')->execute([$id]);
            $db->prepare('DELETE FROM pbx_fax_cover_templates WHERE id = ? AND user_id IS NULL')->execute([$id]);
            writeAuditLog(null, 'fax_cover', (string) $id, 'Shared cover template deleted', 'delete', $_SESSION['user_id'] ?? null);
        }
        return ['success' => true, 'message' => t('fax_cover.template_deleted')];
    }

    public static function saveTemplate(array $post, int $userId): array
    {
        if (!verifyCSRFToken($post['csrf_token'] ?? '')) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }
        $name = mb_substr(trim((string) ($post['template_name'] ?? '')), 0, 60);
        if ($name === '') {
            return ['success' => false, 'error' => t('fax_cover.err_template_name')];
        }
        $id = (int) ($post['template_id'] ?? 0);
        $db = getDB();
        $same = $db->prepare('SELECT id FROM pbx_fax_cover_templates WHERE user_id = ? AND name = ? AND id <> ?');
        $same->execute([$userId, $name, $id]);
        if ($same->fetchColumn() !== false) {
            return ['success' => false, 'error' => t('fax_cover.err_template_taken')];
        }
        $values = [$name, mb_substr(trim((string) ($post['template_company'] ?? '')), 0, 120), mb_substr(trim((string) ($post['template_notice'] ?? '')), 0, 1000), empty($post['template_logo']) ? 0 : 1];
        if ($id > 0) {
            $db->prepare('UPDATE pbx_fax_cover_templates SET name = ?, company = ?, notice = ?, logo = ? WHERE id = ? AND user_id = ?')->execute([...$values, $id, $userId]);
        } else {
            $db->prepare('INSERT INTO pbx_fax_cover_templates (name, company, notice, logo, user_id) VALUES (?, ?, ?, ?, ?)')->execute([...$values, $userId]);
        }
        writeAuditLog(null, 'fax_cover', 'template', "Personal cover template: {$name}", $id > 0 ? 'update' : 'create', $_SESSION['user_id'] ?? $userId);
        return ['success' => true, 'message' => sprintf(t('fax_cover.template_saved'), $name)];
    }

    public static function deleteTemplate(array $post, int $userId): array
    {
        if (!verifyCSRFToken($post['csrf_token'] ?? '')) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }
        $id = (int) ($post['template_id'] ?? 0);
        $stmt = getDB()->prepare('DELETE FROM pbx_fax_cover_templates WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $userId]);
        if ($stmt->rowCount() > 0) {
            writeAuditLog(null, 'fax_cover', (string) $id, 'Personal cover template deleted', 'delete', $_SESSION['user_id'] ?? $userId);
        }
        return ['success' => true, 'message' => t('fax_cover.template_deleted')];
    }

    public static function saveSettings(array $post): array
    {
        if (!verifyCSRFToken($post['csrf_token'] ?? '')) {
            return ['success' => false, 'error' => t('common.invalid_csrf')];
        }
        $values = [
            'fax_cover_mode' => in_array($post['fax_cover_mode'] ?? '', self::MODES, true) ? $post['fax_cover_mode'] : 'off',
            'fax_cover_company' => mb_substr(trim((string) ($post['fax_cover_company'] ?? '')), 0, 120),
            'fax_cover_notice' => mb_substr(trim((string) ($post['fax_cover_notice'] ?? '')), 0, 1000),
            'fax_cover_logo' => empty($post['fax_cover_logo']) ? '0' : '1',
        ];
        $stmt = getDB()->prepare('INSERT INTO sys_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        foreach ($values as $key => $value) {
            $stmt->execute([$key, $value]);
        }
        resetSystemSettingsCache();
        writeAuditLog(null, 'fax_cover', 'general', 'Fax cover page settings', 'update', $_SESSION['user_id'] ?? null);
        return ['success' => true, 'message' => t('fax_cover.saved')];
    }

    /** Should this fax get a cover? An administrator's "required" cannot be turned off in the form. */
    public static function wanted(array $post, ?array $settings = null): bool
    {
        $mode = ($settings ?? self::settings())['mode'];
        return $mode === 'required' || ($mode === 'optional' && !empty($post['cover_enabled']));
    }

    /**
     * What the sender typed, limited in length.
     *
     * @return array{to: string, subject: string, message: string}
     */
    public static function fieldsFromPost(array $post): array
    {
        return [
            'to' => mb_substr(trim((string) ($post['cover_to'] ?? '')), 0, 120),
            'subject' => mb_substr(trim((string) ($post['cover_subject'] ?? '')), 0, 200),
            'message' => mb_substr(trim((string) ($post['cover_message'] ?? '')), 0, 2000),
        ];
    }

    /**
     * The page as HTML for mPDF. Everything from people is escaped, so no tag or address in it can
     * reach mPDF. Black on white only: a fax has no greys.
     *
     * @param array{to: string, subject: string, message: string} $fields
     * @param array{company: string, notice: string} $settings
     * @param array{name: string, number: string, to_number: string, date: string, pages: int} $facts
     */
    public static function html(array $fields, array $settings, array $facts, ?string $logoPath = null): string
    {
        $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $row = static fn(string $label, string $value): string => '<tr><td style="width: 32%; padding: 6px 0; font-weight: bold; border-bottom: 1px solid #000;">'
            . $e($label) . '</td><td style="padding: 6px 0; border-bottom: 1px solid #000;">' . nl2br($e($value)) . '</td></tr>';

        $html = '';
        if ($logoPath !== null) {
            $html .= '<div style="margin-bottom: 8mm;"><img src="' . $e($logoPath) . '" style="max-height: 22mm; max-width: 70mm;"></div>';
        }
        if ($settings['company'] !== '') {
            $html .= '<div style="font-size: 16pt; font-weight: bold;">' . $e($settings['company']) . '</div>';
        }
        $html .= '<div style="font-size: 30pt; font-weight: bold; margin: 8mm 0 8mm;">FAX</div>';
        $html .= '<table style="width: 100%; font-size: 12pt; border-collapse: collapse;">'
            . $row(t('fax_cover.label_to'), trim($fields['to'] . "\n" . $facts['to_number']))
            . $row(t('fax_cover.label_from'), trim($facts['name'] . "\n" . $facts['number']))
            . $row(t('fax_cover.label_date'), $facts['date'])
            . $row(t('fax_cover.label_pages'), (string) $facts['pages'])
            . $row(t('fax_cover.label_subject'), $fields['subject'])
            . '</table>';
        if ($fields['message'] !== '') {
            $html .= '<div style="font-size: 12pt; margin-top: 10mm;">' . nl2br($e($fields['message'])) . '</div>';
        }
        if ($settings['notice'] !== '') {
            $html .= '<div style="font-size: 9pt; margin-top: 14mm; border-top: 2px solid #000; padding-top: 3mm;">' . nl2br($e($settings['notice'])) . '</div>';
        }
        return $html;
    }

    /**
     * The logo from the Appearance page as a file on this server; falls back to
     * BRAND_DEFAULT_LOGO_URL when image logo mode is active without a custom upload,
     * matching the rest of the portal (header, email templates, PDF exports).
     */
    public static function logoPath(): ?string
    {
        if ((string) getSystemSetting('site_logo_type', 'image') === 'icon') {
            return null;
        }
        $url = (string) preg_replace('/\?.*$/', '', (string) getSystemSetting('site_logo_image', ''));
        if ($url === '') {
            $defaultRel = defined('BRAND_DEFAULT_LOGO_URL') ? (string) BRAND_DEFAULT_LOGO_URL : '/assets/images/aipbx-logo.png';
            $defaultPath = dirname(__DIR__, 2) . $defaultRel;
            return is_file($defaultPath) ? $defaultPath : null;
        }
        require_once __DIR__ . '/BrandSettingsService.php';
        $path = BrandSettingsService::uploadDir() . '/' . basename($url);
        return is_file($path) && preg_match('/\.(png|jpe?g|svg|webp)$/i', $path) ? $path : null;
    }

    /**
     * Prepares a logo file for mPDF/fax rendering. Transparent WebP files lose their alpha
     * channel inside mPDF (turning transparent areas black), so WebP logos are flattened onto
     * a white temporary PNG when GD supports WebP.
     */
    private static function prepareLogoForMpdf(?string $logoPath, ?string &$tempFile): ?string
    {
        $tempFile = null;
        if ($logoPath === null || !is_file($logoPath)) {
            return null;
        }
        if (preg_match('/\.webp$/i', $logoPath) === 1 && function_exists('imagecreatefromwebp') && function_exists('imagepng')) {
            $src = @imagecreatefromwebp($logoPath);
            if ($src !== false) {
                $w = imagesx($src);
                $h = imagesy($src);
                $canvas = imagecreatetruecolor($w, $h);
                if ($canvas !== false) {
                    $white = imagecolorallocate($canvas, 255, 255, 255);
                    if ($white !== false) {
                        imagefill($canvas, 0, 0, $white);
                    }
                    imagealphablending($canvas, true);
                    imagecopy($canvas, $src, 0, 0, 0, 0, $w, $h);
                    $tmp = tempnam(sys_get_temp_dir(), 'aipbx_logo');
                    if ($tmp !== false) {
                        $pngTmp = $tmp . '.png';
                        @unlink($tmp);
                        if (@imagepng($canvas, $pngTmp)) {
                            $tempFile = $pngTmp;
                            imagedestroy($canvas);
                            imagedestroy($src);
                            return $pngTmp;
                        }
                    }
                    imagedestroy($canvas);
                }
                imagedestroy($src);
            }
            return null;
        }
        return $logoPath;
    }

    /** @return array{name: string, number: string, to_number: string, date: string, pages: int} */
    public static function factsForSender(string $senderExt, string $toNumber, int $pages): array
    {
        $row = FaxSettingsRepository::findActiveSenderIdentity($senderExt);
        if ($row === []) {
            $row = DBHelper::fetchOne('SELECT full_name, cid_external FROM sys_users WHERE extension = ? LIMIT 1', [$senderExt]) ?: [];
        }
        return [
            'name' => (string) ($row['full_name'] ?? ''),
            'number' => (string) (($row['cid_external'] ?? '') ?: $senderExt),
            'to_number' => $toNumber,
            'date' => formatDateTime(),
            'pages' => $pages,
        ];
    }

    /** @return array{name: string, number: string, to_number: string, date: string, pages: int} */
    private static function facts(string $senderExt, string $toNumber, int $pages): array
    {
        return self::factsForSender($senderExt, $toNumber, $pages);
    }

    /** Pages of a PDF, counted the way the fax itself will be: by making the image. */
    public static function pageCount(string $pdf): int
    {
        $tif = tempnam(sys_get_temp_dir(), 'aipbx_cover');
        exec('timeout 30 ' . escapeshellarg(GS_BINARY) . ' -q -P- -dSAFER -dNOPLATFONTS -dNOPAUSE -dBATCH -sDEVICE=tiffg4 -r50 -sOutputFile=' . escapeshellarg($tif) . ' -f ' . escapeshellarg($pdf) . ' 2>/dev/null');
        $count = (int) trim((string) shell_exec('tiffinfo -- ' . escapeshellarg($tif) . " 2>/dev/null | grep -c 'TIFF Directory'"));
        @unlink($tif);
        return $count;
    }

    /**
     * Puts the cover in front of a PDF, replacing the file.
     *
     * @param array{to: string, subject: string, message: string} $fields
     */
    public static function prepend(string $pdf, array $fields, string $senderExt, array $settings, string $toNumber): void
    {
        $pages = self::pageCount($pdf);
        if ($pages < 1) {
            throw new \RuntimeException(t('fax_cover.err_read'));
        }
        $cover = tempnam(sys_get_temp_dir(), 'aipbx_cover');
        $merged = $pdf . '.merged';
        $tempLogo = null;
        try {
            $logo = !empty($settings['logo']) ? self::prepareLogoForMpdf(self::logoPath(), $tempLogo) : null;
            TextFaxHelper::htmlToPdf(
                self::html($fields, $settings, self::facts($senderExt, $toNumber, $pages + 1), $logo),
                $cover
            );
            exec('timeout 30 ' . escapeshellarg(GS_BINARY) . ' -q -P- -dSAFER -dNOPLATFONTS -dNOPAUSE -dBATCH -sDEVICE=pdfwrite -sOutputFile=' . escapeshellarg($merged) . ' -f ' . escapeshellarg($cover) . ' -f ' . escapeshellarg($pdf) . ' 2>/dev/null', $out, $rc);
            if ($rc !== 0 || !is_file($merged) || filesize($merged) === 0 || !rename($merged, $pdf)) {
                throw new \RuntimeException(t('fax_cover.err_read'));
            }
        } finally {
            @unlink($cover);
            @unlink($merged);
            if ($tempLogo !== null) {
                @unlink($tempLogo);
            }
        }
    }

    /**
     * Converts a PDF through the exact same Ghostscript G4 fax rasterizer (204x196 1-bit B&W)
     * that Asterisk SendFAX transmits, then wraps all pages in an A4 PDF via tiff2pdf so the
     * browser previews every page at true A4 proportions with exact monochrome dithering.
     */
    public static function pdfToMonochromeFaxPdf(string $pdfPath, int $maxPages = 100): ?string
    {
        $tiff2pdf = is_executable('/usr/bin/tiff2pdf')
            ? '/usr/bin/tiff2pdf'
            : trim((string) shell_exec('command -v tiff2pdf 2>/dev/null'));
        if ($tiff2pdf === '' || !is_executable($tiff2pdf)) {
            return null;
        }
        $tif = tempnam(sys_get_temp_dir(), 'aipbx_faxprev');
        $outPdf = tempnam(sys_get_temp_dir(), 'aipbx_faxprev');
        if ($tif === false || $outPdf === false) {
            if ($tif !== false) {
                @unlink($tif);
            }
            if ($outPdf !== false) {
                @unlink($outPdf);
            }
            return null;
        }
        try {
            $cap = max(1, $maxPages);
            exec(
                'timeout 30 ' . escapeshellarg(GS_BINARY)
                . ' -q -P- -dSAFER -dNOPLATFONTS -dNOPAUSE -dBATCH -dFirstPage=1 -dLastPage=' . $cap
                . ' -sDEVICE=tiffg4 -r204x196 -sOutputFile=' . escapeshellarg($tif)
                . ' -f ' . escapeshellarg($pdfPath) . ' 2>/dev/null',
                $gsOut,
                $gsRc
            );
            if ($gsRc !== 0 || !is_file($tif) || filesize($tif) === 0) {
                return null;
            }
            exec(
                'timeout 30 ' . escapeshellarg($tiff2pdf)
                . ' -p A4 -F -o ' . escapeshellarg($outPdf)
                . ' -- ' . escapeshellarg($tif) . ' 2>/dev/null',
                $tpOut,
                $tpRc
            );
            if ($tpRc !== 0 || !is_file($outPdf) || filesize($outPdf) === 0) {
                exec(
                    'timeout 30 ' . escapeshellarg($tiff2pdf)
                    . ' -p A4 -F -o ' . escapeshellarg($outPdf)
                    . ' ' . escapeshellarg($tif) . ' 2>/dev/null',
                    $tpOut2,
                    $tpRc
                );
            }
            if ($tpRc !== 0 || !is_file($outPdf) || filesize($outPdf) === 0) {
                return null;
            }
            $bytes = (string) file_get_contents($outPdf);
            return str_starts_with($bytes, '%PDF-') ? $bytes : null;
        } finally {
            @unlink($tif);
            @unlink($outPdf);
        }
    }

    /**
     * Single-page cover preview as an A4 monochrome fax PDF (matches what the far end prints).
     * Returns null when tiff2pdf is unavailable so callers can fall back to previewPng().
     *
     * @param array{to: string, subject: string, message: string} $fields
     * @param array{company: string, notice: string, logo: bool} $settings
     */
    public static function previewPdf(array $fields, array $settings, string $senderExt, string $toNumber): ?string
    {
        $cover = tempnam(sys_get_temp_dir(), 'aipbx_cover');
        if ($cover === false) {
            return null;
        }
        $tempLogo = null;
        try {
            $logo = !empty($settings['logo']) ? self::prepareLogoForMpdf(self::logoPath(), $tempLogo) : null;
            TextFaxHelper::htmlToPdf(
                self::html($fields, $settings, self::facts($senderExt, $toNumber, 1), $logo),
                $cover
            );
            return self::pdfToMonochromeFaxPdf($cover, 1);
        } finally {
            @unlink($cover);
            if ($tempLogo !== null) {
                @unlink($tempLogo);
            }
        }
    }

    /**
     * The cover as the far end will receive it: black and white at fax resolution.
     *
     * @param array{to: string, subject: string, message: string} $fields
     * @param array{company: string, notice: string, logo: bool} $settings
     */
    public static function previewPng(array $fields, array $settings, string $senderExt, string $toNumber): string
    {
        $cover = tempnam(sys_get_temp_dir(), 'aipbx_cover');
        $png = tempnam(sys_get_temp_dir(), 'aipbx_cover');
        $tempLogo = null;
        try {
            $logo = !empty($settings['logo']) ? self::prepareLogoForMpdf(self::logoPath(), $tempLogo) : null;
            TextFaxHelper::htmlToPdf(
                self::html($fields, $settings, self::facts($senderExt, $toNumber, 1), $logo),
                $cover
            );
            exec('timeout 30 ' . escapeshellarg(GS_BINARY) . ' -q -P- -dSAFER -dNOPLATFONTS -dNOPAUSE -dBATCH -sDEVICE=pngmono -r204x196 -dFirstPage=1 -dLastPage=1 -sOutputFile=' . escapeshellarg($png) . ' -f ' . escapeshellarg($cover) . ' 2>/dev/null');
            return (string) file_get_contents($png);
        } finally {
            @unlink($cover);
            @unlink($png);
            if ($tempLogo !== null) {
                @unlink($tempLogo);
            }
        }
    }
}
