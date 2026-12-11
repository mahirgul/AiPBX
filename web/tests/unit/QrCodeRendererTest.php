<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once dirname(__DIR__, 2) . '/src/services/QrCodeRenderer.php';

final class QrCodeRendererTest extends TestCase
{
    public function testRenderSvgDataUriWithLogoProducesBrandedValidSvg(): void
    {
        $uri = QrCodeRenderer::renderSvgDataUri('https://pbx.example.com/qr?token=test123', true);
        self::assertStringStartsWith('data:image/svg+xml;base64,', $uri);

        $svg = base64_decode(substr($uri, strlen('data:image/svg+xml;base64,')), true);
        self::assertIsString($svg);
        self::assertStringContainsString('<svg', $svg);
        self::assertStringContainsString('#1d78c8', $svg);
        self::assertStringContainsString('#0f172a', $svg);
        self::assertStringContainsString('<circle', $svg);
        self::assertStringContainsString('data:image/png;base64,', $svg);

        // Ensure XML is well-formed
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($svg);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        self::assertNotFalse($xml, 'Rendered SVG must be valid XML.');
    }

    public function testRenderSvgDataUriWithoutLogoOmitsEmbeddedImage(): void
    {
        $uri = QrCodeRenderer::renderSvgDataUri('otpauth://totp/AiPBX:admin?secret=JBSWY3DPEHPK3PXP&issuer=AiPBX', false);
        self::assertStringStartsWith('data:image/svg+xml;base64,', $uri);

        $svg = base64_decode(substr($uri, strlen('data:image/svg+xml;base64,')), true);
        self::assertIsString($svg);
        self::assertStringContainsString('<svg', $svg);
        self::assertStringNotContainsString('<image', $svg);
    }

    public function testRenderPngBytesReturnsValidPngBinary(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('GD extension not available');
        }
        $png = QrCodeRenderer::renderPngBytes("[Interface]\nPrivateKey = test\n", 8, true);
        self::assertNotSame('', $png);
        self::assertStringStartsWith("\x89PNG\r\n\x1a\n", $png);
        self::assertGreaterThan(500, strlen($png));
    }
}
