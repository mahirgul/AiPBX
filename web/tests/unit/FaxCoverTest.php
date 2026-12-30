<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/helpers.php';
require_once dirname(__DIR__, 2) . '/src/services/FaxCoverService.php';
require_once dirname(__DIR__, 2) . '/src/services/FaxSendService.php';

final class FaxCoverTest extends TestCase
{
    public function testTheCoverFollowsTheMode(): void
    {
        $this->assertFalse(FaxCoverService::wanted(['cover_enabled' => '1'], ['mode' => 'off']));
        $this->assertTrue(FaxCoverService::wanted(['cover_enabled' => '1'], ['mode' => 'optional']));
        $this->assertFalse(FaxCoverService::wanted([], ['mode' => 'optional']));
        $this->assertTrue(FaxCoverService::wanted([], ['mode' => 'required']), 'the sender cannot turn off a required cover');
    }

    public function testEverythingPeopleTypeIsEscaped(): void
    {
        $evil = '<img src="http://attacker.example/x.png"><script>x</script>';
        $html = FaxCoverService::html(
            ['to' => $evil, 'subject' => $evil, 'message' => $evil],
            ['company' => $evil, 'notice' => $evil],
            ['name' => $evil, 'number' => '1000', 'to_number' => '2000', 'date' => '2026-11-02 10:00', 'pages' => 3]
        );
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('&lt;img', $html);
    }

    public function testTheFactsAreOnThePage(): void
    {
        $html = FaxCoverService::html(
            ['to' => 'Acme', 'subject' => 'Invoice', 'message' => "Line one\nLine two"],
            ['company' => 'Our Company', 'notice' => 'Confidential'],
            ['name' => 'Sender', 'number' => '902125550000', 'to_number' => '02129990001', 'date' => '2026-11-02 10:00', 'pages' => 4]
        );
        foreach (['Acme', 'Invoice', 'Our Company', 'Confidential', 'Sender', '902125550000', '02129990001', '2026-11-02 10:00', '>4<', 'Line one<br'] as $part) {
            $this->assertStringContainsString($part, $html);
        }
        $this->assertStringNotContainsString('<img', $html, 'no logo unless asked');
        $this->assertStringContainsString('<img src="/x/logo.png"', FaxCoverService::html(
            ['to' => '', 'subject' => '', 'message' => ''],
            ['company' => '', 'notice' => ''],
            ['name' => '', 'number' => '', 'to_number' => '', 'date' => '', 'pages' => 1],
            '/x/logo.png'
        ));
    }

    public function testTypedFieldsAreLimited(): void
    {
        $fields = FaxCoverService::fieldsFromPost(['cover_to' => str_repeat('a', 500), 'cover_subject' => ' b ', 'cover_message' => str_repeat('c', 5000)]);
        $this->assertSame(120, mb_strlen($fields['to']));
        $this->assertSame('b', $fields['subject']);
        $this->assertSame(2000, mb_strlen($fields['message']));
    }

    public function testLogoPathFallsBackToDefaultBrandLogo(): void
    {
        $prevType = getSystemSetting('site_logo_type', 'image');
        $prevImg = getSystemSetting('site_logo_image', '');
        try {
            setSystemSetting('site_logo_type', 'image');
            setSystemSetting('site_logo_image', '');
            $path = FaxCoverService::logoPath();
            $this->assertNotNull($path);
            $this->assertFileExists($path);
            $this->assertStringEndsWith('aipbx-logo.png', $path);

            setSystemSetting('site_logo_type', 'icon');
            $this->assertNull(FaxCoverService::logoPath());
        } finally {
            setSystemSetting('site_logo_type', $prevType);
            setSystemSetting('site_logo_image', $prevImg);
        }
    }

    public function testFullFaxPreviewIncludesCoverAndBodyAndRespectsCoverToggle(): void
    {
        $prevMode = getSystemSetting('fax_cover_mode', 'off');
        $prevCompany = getSystemSetting('fax_cover_company', '');
        $prevLogo = getSystemSetting('fax_cover_logo', '0');
        try {
            setSystemSetting('fax_cover_mode', 'optional');
            setSystemSetting('fax_cover_company', 'Test Corp');
            setSystemSetting('fax_cover_logo', '1');

            // 1. Text fax + cover enabled -> 2 pages (cover + typed body)
            $withCover = FaxSendService::buildPreview([
                'compose_mode' => 'text',
                'fax_text_content' => '<p>Merhaba faks metni ığüşöç</p>',
                'cover_enabled' => '1',
                'cover_to' => 'Alici',
                'cover_subject' => 'Deneme',
                'dest_number' => '05551234567',
            ], [], 1, '1000', 'admin');
            $this->assertTrue($withCover['success'] ?? false, (string) ($withCover['error'] ?? ''));
            $this->assertSame('application/pdf', $withCover['content_type']);
            $this->assertStringStartsWith('%PDF-', $withCover['bytes']);
            $tmpWith = tempnam(sys_get_temp_dir(), 'aipbx_prevtest');
            file_put_contents($tmpWith, $withCover['bytes']);
            try {
                $this->assertSame(2, FaxCoverService::pageCount($tmpWith), 'cover + 1-page text body must produce 2 pages');
            } finally {
                @unlink($tmpWith);
            }

            // 2. Text fax + cover unchecked -> 1 page (body only)
            $withoutCover = FaxSendService::buildPreview([
                'compose_mode' => 'text',
                'fax_text_content' => '<p>Sadece metin sayfasi</p>',
                'dest_number' => '05551234567',
            ], [], 1, '1000', 'admin');
            $this->assertTrue($withoutCover['success'] ?? false, (string) ($withoutCover['error'] ?? ''));
            $this->assertSame('application/pdf', $withoutCover['content_type']);
            $tmpWithout = tempnam(sys_get_temp_dir(), 'aipbx_prevtest');
            file_put_contents($tmpWithout, $withoutCover['bytes']);
            try {
                $this->assertSame(1, FaxCoverService::pageCount($tmpWithout), 'body-only preview must produce 1 page');
            } finally {
                @unlink($tmpWithout);
            }

            // 3. Uploaded PDF + cover enabled -> 2 pages (cover + uploaded PDF)
            $samplePdf = tempnam(sys_get_temp_dir(), 'aipbx_sample');
            TextFaxHelper::htmlToPdf('<p>Uploaded PDF page</p>', $samplePdf);
            try {
                $pdfWithCover = FaxSendService::buildPreview([
                    'compose_mode' => 'pdf',
                    'cover_enabled' => '1',
                    'cover_subject' => 'PDF eki',
                ], [
                    'pdf_file' => [
                        'name' => 'doc.pdf',
                        'tmp_name' => $samplePdf,
                        'size' => filesize($samplePdf),
                        'error' => UPLOAD_ERR_OK,
                    ],
                ], 1, '1000', 'admin');
                $this->assertTrue($pdfWithCover['success'] ?? false, (string) ($pdfWithCover['error'] ?? ''));
                $this->assertSame('application/pdf', $pdfWithCover['content_type']);
                $tmpPdf = tempnam(sys_get_temp_dir(), 'aipbx_prevtest');
                file_put_contents($tmpPdf, $pdfWithCover['bytes']);
                try {
                    $this->assertSame(2, FaxCoverService::pageCount($tmpPdf), 'cover + 1-page PDF upload must produce 2 pages');
                } finally {
                    @unlink($tmpPdf);
                }
            } finally {
                @unlink($samplePdf);
            }

            // 4. Cover-settings preview (no compose_mode) works even when global mode is off
            setSystemSetting('fax_cover_mode', 'off');
            $settingsPreview = FaxSendService::buildPreview([
                'fax_cover_company' => 'Unsaved Co',
                'fax_cover_notice' => 'Unsaved notice',
                'fax_cover_logo' => '1',
            ], [], 1, '1000', 'admin');
            $this->assertTrue($settingsPreview['success'] ?? false, (string) ($settingsPreview['error'] ?? ''));
            $this->assertStringStartsWith('%PDF-', $settingsPreview['bytes']);

            // 5. Empty text + cover off -> clear error instead of empty output
            $emptyFail = FaxSendService::buildPreview([
                'compose_mode' => 'text',
                'fax_text_content' => '',
            ], [], 1, '1000', 'admin');
            $this->assertFalse($emptyFail['success'] ?? true);
            $this->assertNotEmpty($emptyFail['error'] ?? '');
        } finally {
            setSystemSetting('fax_cover_mode', $prevMode);
            setSystemSetting('fax_cover_company', $prevCompany);
            setSystemSetting('fax_cover_logo', $prevLogo);
        }
    }
}
