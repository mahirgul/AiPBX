<?php

declare(strict_types=1);

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Data\QRMatrix;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/**
 * Branded AiPBX QR code renderer (SVG data URI + PNG bytes):
 * - Blue & black palette (#1d78c8 finder eyes + #0f172a circular data dots)
 * - Rounded outer frame and rounded finder eyes with circular centers
 * - Tight circular cutout in the center so dots wrap organically around the
 *   transparent AiPBX icon without an oversized white square
 * - ECC Level H (30% error correction) so every mobile camera scans reliably
 */
final class QrCodeRenderer
{
    private const COLOR_DOT = '#0f172a';
    private const COLOR_BLUE = '#1d78c8';
    private const COLOR_BORDER = '#e2e8f0';

    private const LOGO_CANDIDATES = [
        '/assets/images/icon-192.png',
        '/assets/images/aipbx-logo.png',
        '/assets/images/favicon.png',
    ];

    /**
     * Render a branded blue/black rounded QR code as an inline `data:image/svg+xml;base64,...` URI.
     */
    public static function renderSvgDataUri(string $data, bool $withLogo = true): string
    {
        if (!class_exists(QRCode::class)) {
            return '';
        }

        $logoPath = $withLogo ? self::findLogoPath() : null;
        $useLogo = ($logoPath !== null);

        $opts = new QROptions([
            'eccLevel'      => $useLogo ? EccLevel::H : EccLevel::M,
            'addQuietzone'  => true,
            'quietzoneSize' => 3,
        ]);

        $qr = new QRCode($opts);
        $matrix = $qr->addByteSegment($data)->getQRMatrix();

        $size = $matrix->getSize();
        $qz = 3;
        $inner = $size - ($qz * 2);
        $cx = $size / 2.0;
        $cy = $size / 2.0;

        // Circular center cutout (~21% of inner QR width, well within ECC-H 30% recovery)
        $logoRadius = $useLogo ? ($inner * 0.145) : 0.0;
        $dotExcludeRadius = $useLogo ? ($logoRadius + 0.55) : 0.0;

        $darkDots = [];
        $blueDots = [];
        $r = 0.45;
        $d = $r * 2;

        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                $val = $matrix->get($x, $y);
                if (!($val & QRMatrix::IS_DARK)) {
                    continue;
                }
                // Finder eyes are drawn below as sleek rounded vector rings + circles
                if (($val & QRMatrix::M_FINDER_DARK) === QRMatrix::M_FINDER_DARK
                    || ($val & QRMatrix::M_FINDER_DOT) === QRMatrix::M_FINDER_DOT) {
                    continue;
                }
                // Tight circular cutout around the center logo so dots wrap organically
                if ($useLogo) {
                    $dx = ($x + 0.5) - $cx;
                    $dy = ($y + 0.5) - $cy;
                    if (($dx * $dx + $dy * $dy) < ($dotExcludeRadius * $dotExcludeRadius)) {
                        continue;
                    }
                }
                $seg = sprintf('M%.2f %.2f a%.2f %.2f 0 1 0 %.2f 0 a%.2f %.2f 0 1 0 -%.2f 0Z', $x + 0.5 - $r, $y + 0.5, $r, $r, $d, $r, $r, $d);
                if (($val & QRMatrix::M_ALIGNMENT_DARK) === QRMatrix::M_ALIGNMENT_DARK) {
                    $blueDots[] = $seg;
                } else {
                    $darkDots[] = $seg;
                }
            }
        }

        $outerR = round($size * 0.075, 2);
        $finders = [
            [$qz, $qz],
            [$qz + $inner - 7, $qz],
            [$qz, $qz + $inner - 7],
        ];

        $finderSvg = '';
        foreach ($finders as [$fx, $fy]) {
            // Outer 7x7 rounded blue ring (stroke centered at +0.5, 6x6 box => exact 7x7 outer bounds)
            $finderSvg .= sprintf(
                '<rect x="%.2f" y="%.2f" width="6" height="6" rx="1.85" ry="1.85" fill="none" stroke="%s" stroke-width="1"/>',
                $fx + 0.5,
                $fy + 0.5,
                self::COLOR_BLUE
            );
            // Inner 3x3 solid dark circle centered at (+3.5, +3.5)
            $finderSvg .= sprintf(
                '<circle cx="%.2f" cy="%.2f" r="1.5" fill="%s"/>',
                $fx + 3.5,
                $fy + 3.5,
                self::COLOR_DOT
            );
        }

        $logoSvg = '';
        if ($logoPath !== null) {
            $rawLogo = @file_get_contents($logoPath);
            if (is_string($rawLogo) && $rawLogo !== '') {
                $logoB64 = base64_encode($rawLogo);
                $imgSize = round($logoRadius * 2.02, 2);
                $imgX = round($cx - ($imgSize / 2.0), 2);
                $imgY = round($cy - ($imgSize / 2.0), 2);
                $haloR = round($logoRadius + 0.25, 2);
                $logoSvg = sprintf(
                    '<circle cx="%.2f" cy="%.2f" r="%.2f" fill="#ffffff"/>'
                    . '<image x="%.2f" y="%.2f" width="%.2f" height="%.2f" href="data:image/png;base64,%s" preserveAspectRatio="xMidYMid meet"/>',
                    $cx,
                    $cy,
                    $haloR,
                    $imgX,
                    $imgY,
                    $imgSize,
                    $imgSize,
                    $logoB64
                );
            }
        }

        $svg = '<?xml version="1.0" encoding="UTF-8"?>'
            . sprintf('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %d %d" preserveAspectRatio="xMidYMid meet">', $size, $size)
            . sprintf('<rect x="0.25" y="0.25" width="%.2f" height="%.2f" rx="%.2f" ry="%.2f" fill="#ffffff" stroke="%s" stroke-width="0.35"/>', $size - 0.5, $size - 0.5, $outerR, $outerR, self::COLOR_BORDER)
            . ($darkDots ? '<path fill="' . self::COLOR_DOT . '" d="' . implode(' ', $darkDots) . '"/>' : '')
            . ($blueDots ? '<path fill="' . self::COLOR_BLUE . '" d="' . implode(' ', $blueDots) . '"/>' : '')
            . $finderSvg
            . $logoSvg
            . '</svg>';

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /**
     * Render a branded blue/black QR code as raw PNG bytes (e.g. email attachments).
     */
    public static function renderPngBytes(string $data, int $scale = 8, bool $withLogo = true): string
    {
        if (!class_exists(QRCode::class) || !class_exists(QRGdImagePNG::class)) {
            return '';
        }

        $logoPath = $withLogo ? self::findLogoPath() : null;
        $useLogo = ($logoPath !== null);

        $opts = new QROptions([
            'outputInterface'     => QRGdImagePNG::class,
            'outputBase64'        => false,
            'eccLevel'            => $useLogo ? EccLevel::H : EccLevel::M,
            'addQuietzone'        => true,
            'quietzoneSize'       => 3,
            'scale'               => max(4, min(12, $scale)),
            'drawCircularModules' => true,
            'circleRadius'        => 0.45,
            'keepAsSquare'        => [
                QRMatrix::M_FINDER_DARK,
                QRMatrix::M_FINDER_DOT,
            ],
            'moduleValues'        => [
                QRMatrix::M_FINDER_DARK    => [29, 120, 200],
                QRMatrix::M_FINDER_DOT     => [15, 23, 42],
                QRMatrix::M_ALIGNMENT_DARK => [29, 120, 200],
                QRMatrix::M_DATA_DARK      => [15, 23, 42],
                QRMatrix::M_TIMING_DARK    => [15, 23, 42],
                QRMatrix::M_FORMAT_DARK    => [15, 23, 42],
                QRMatrix::M_VERSION_DARK   => [15, 23, 42],
                QRMatrix::M_DARKMODULE     => [15, 23, 42],
            ],
            'addLogoSpace'        => $useLogo,
            'logoSpaceWidth'      => 7,
            'logoSpaceHeight'     => 7,
        ]);

        $png = (string) (new QRCode($opts))->render($data);
        if (!$useLogo || !function_exists('imagecreatefromstring') || !function_exists('imagecreatefrompng')) {
            return $png;
        }

        return self::compositeLogoOnPng($png, $logoPath) ?? $png;
    }

    private static function compositeLogoOnPng(string $qrPngBytes, string $logoPath): ?string
    {
        $qrImg = @imagecreatefromstring($qrPngBytes);
        $logoImg = @imagecreatefrompng($logoPath);
        if (!$qrImg || !$logoImg) {
            if ($qrImg) {
                imagedestroy($qrImg);
            }
            if ($logoImg) {
                imagedestroy($logoImg);
            }
            return null;
        }

        try {
            $w = imagesx($qrImg);
            $h = imagesy($qrImg);
            $true = imagecreatetruecolor($w, $h);
            if (!$true) {
                return null;
            }
            imagealphablending($true, true);
            imagesavealpha($true, true);
            $white = imagecolorallocate($true, 255, 255, 255);
            imagefill($true, 0, 0, $white);
            imagecopy($true, $qrImg, 0, 0, 0, 0, $w, $h);

            $haloDiameter = (int) round(min($w, $h) * 0.25);
            imagefilledellipse($true, (int) round($w / 2), (int) round($h / 2), $haloDiameter, $haloDiameter, $white);

            $dstSize = (int) round(min($w, $h) * 0.22);
            $dstX = (int) round(($w - $dstSize) / 2);
            $dstY = (int) round(($h - $dstSize) / 2);
            imagecopyresampled(
                $true,
                $logoImg,
                $dstX,
                $dstY,
                0,
                0,
                $dstSize,
                $dstSize,
                imagesx($logoImg),
                imagesy($logoImg)
            );

            ob_start();
            imagepng($true);
            $out = ob_get_clean();
            imagedestroy($true);
            return is_string($out) && $out !== '' ? $out : null;
        } finally {
            imagedestroy($qrImg);
            imagedestroy($logoImg);
        }
    }

    private static function findLogoPath(): ?string
    {
        $webRoot = dirname(__DIR__, 2);
        foreach (self::LOGO_CANDIDATES as $rel) {
            $full = $webRoot . $rel;
            if (is_file($full) && is_readable($full)) {
                return $full;
            }
        }
        return null;
    }
}
