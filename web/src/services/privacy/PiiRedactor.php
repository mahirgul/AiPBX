<?php

declare(strict_types=1);

/**
 * Pure leaf PII / PCI-DSS transcript redactor.
 *
 * Extracted out of PrivacyService so CdrAiService, VoicemailAiService, and
 * BuiltinAiAgentService can redact transcripts without introducing circular
 * dependencies through PrivacyService -> PrivacyDataSubjectHelper ->
 * CdrRecordingDeletion / VoicemailService.
 */
final class PiiRedactor
{
    /**
     * Redact sensitive PII / PCI-DSS patterns (credit card PANs, IBANs, SSN/TCKN, emails) from text.
     */
    public static function redactText(string $text): string
    {
        if ($text === '') {
            return '';
        }
        // 1. IBAN (e.g. TR33 0006 1005 1978 6457 8413 26 or DE89370400440532013000)
        $text = preg_replace('/\b[A-Z]{2}\d{2}(?:[\s-]?[A-Z0-9]{4}){3,7}(?:[\s-]?[A-Z0-9]{1,4})?\b/i', '[REDACTED-IBAN]', $text) ?? $text;
        // 2. Credit/Debit Card PANs (13 to 19 digits, optionally grouped by spaces or hyphens)
        $text = preg_replace_callback('/\b(?:\d[ -]*?){13,19}\b/', static function (array $m): string {
            $digits = preg_replace('/\D/', '', $m[0]) ?? '';
            return (strlen($digits) >= 13 && strlen($digits) <= 19) ? '[REDACTED-CARD]' : $m[0];
        }, $text) ?? $text;
        // 3. US SSN (XXX-XX-XXXX) and 11-digit National ID / TCKN
        $text = preg_replace('/\b\d{3}-\d{2}-\d{4}\b/', '[REDACTED-ID]', $text) ?? $text;
        $text = preg_replace('/\b[1-9]\d{10}\b/', '[REDACTED-ID]', $text) ?? $text;
        // 4. Email addresses
        $text = preg_replace('/\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}\b/', '[REDACTED-EMAIL]', $text) ?? $text;

        return $text;
    }

    /**
     * Automatically redacts sensitive PII/PCI data in live AGI / AI / Voicemail transcripts
     * whenever PCI-DSS protection, Cloud AI lock, or an active privacy jurisdiction profile is enabled.
     * When all privacy rules are disabled ('off'), returns the transcript unchanged.
     */
    public static function redactTranscriptIfEnabled(string $text): string
    {
        if ($text === '') {
            return '';
        }
        $pciPause = getSystemSetting('privacy_pci_pause_enabled', '0') === '1';
        $profile = (string) getSystemSetting('privacy_jurisdiction_profile', 'off');
        $blockCloudAi = getSystemSetting('privacy_block_cloud_ai', '0') === '1';
        if ($pciPause || ($profile !== '' && $profile !== 'off') || $blockCloudAi) {
            return self::redactText($text);
        }
        return $text;
    }
}
