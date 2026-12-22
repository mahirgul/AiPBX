<?php

/**
 * Pure codec normalization, priority ordering, and Asterisk <-> Phone Provisioning mapping.
 *
 * Single source of truth for codec priority order across:
 *  - PBX Settings (/asterisk-settings: pjsip_codecs & pjsip_wired_codecs)
 *  - Asterisk PJSIP config sync (SyncExtensions, SyncWidgets, SyncTrunks)
 *  - Desk phone provisioning & regions (PhoneProvisionService, PhoneRegionService)
 */
final class CodecPriority
{
    /** WebRTC audio codecs shown in /asterisk-settings (canonical fallback order). */
    public const WEBRTC_UI_CODECS = ['opus', 'alaw', 'ulaw', 'g722'];

    /** Wired / classic SIP audio codecs shown in /asterisk-settings (canonical fallback order). */
    public const WIRED_AUDIO_CODECS = ['g722', 'alaw', 'ulaw', 'g729', 'opus'];

    /** All accepted audio codec names for Asterisk PJSIP endpoints. */
    public const ALL_AUDIO_CODECS = ['opus', 'alaw', 'ulaw', 'g722', 'g729'];

    /** All accepted codecs for pjsip_codecs (including legacy video entries). */
    public const ALL_WEBRTC_CODECS = ['opus', 'alaw', 'ulaw', 'g722', 'g729', 'vp8', 'h264'];

    /** Canonical provisioning codec names (default fallback order matching DEFAULT_WIRED + opus). */
    public const PROVISIONING_CODECS = ['g722', 'pcma', 'pcmu', 'g729', 'opus'];

    public const DEFAULT_WEBRTC = 'opus';
    public const DEFAULT_WIRED = 'g722,alaw,ulaw,g729';

    /** @var array<string, string> Asterisk codec name => provisioning codec name */
    private const ASTERISK_TO_PROVISIONING = [
        'g722' => 'g722',
        'alaw' => 'pcma',
        'ulaw' => 'pcmu',
        'g729' => 'g729',
        'opus' => 'opus',
    ];

    /**
     * Parses a CSV string or list of codec names, filters to $allowed while strictly
     * preserving the caller's priority order, and deduplicates. Falls back to $fallback
     * when no valid codec remains.
     *
     * @param array<int|string, mixed>|string $raw
     * @param list<string> $allowed
     * @param list<string> $fallback
     * @return list<string>
     */
    public static function normalize(array|string $raw, array $allowed, array $fallback): array
    {
        $items = is_array($raw) ? $raw : explode(',', $raw);
        $out = [];
        foreach ($items as $item) {
            $codec = strtolower(trim((string) $item));
            if ($codec !== '' && in_array($codec, $allowed, true) && !in_array($codec, $out, true)) {
                $out[] = $codec;
            }
        }
        return $out !== [] ? $out : $fallback;
    }

    /**
     * Normalizes submitted WebRTC codecs while preserving priority order.
     *
     * @param array<int|string, mixed>|string $raw
     */
    public static function normalizeWebrtc(array|string $raw): string
    {
        return implode(',', self::normalize($raw, self::ALL_WEBRTC_CODECS, ['opus']));
    }

    /**
     * Normalizes submitted wired / desk SIP codecs while preserving priority order.
     *
     * @param array<int|string, mixed>|string $raw
     */
    public static function normalizeWired(array|string $raw): string
    {
        return implode(',', self::normalize($raw, self::ALL_AUDIO_CODECS, ['g722', 'alaw', 'ulaw', 'g729']));
    }

    /**
     * Extracts audio codecs from a stored comma-separated list, stripping video codecs
     * (vp8, h264), deduplicating, and preserving exact priority order.
     *
     * @param list<string> $fallback
     * @return list<string>
     */
    public static function audioOnly(string $raw, array $fallback = []): array
    {
        $out = [];
        foreach (explode(',', $raw) as $item) {
            $codec = strtolower(trim($item));
            if ($codec !== '' && $codec !== 'vp8' && $codec !== 'h264' && !in_array($codec, $out, true)) {
                $out[] = $codec;
            }
        }
        return $out !== [] ? $out : $fallback;
    }

    /**
     * Orders $canonical codecs for UI display: active codecs first in their saved
     * priority order, followed by remaining inactive codecs in canonical order.
     *
     * @param array<int|string, mixed>|string $active
     * @param list<string> $canonical
     * @return list<string>
     */
    public static function displayOrder(array|string $active, array $canonical): array
    {
        $enabled = self::normalize($active, $canonical, []);
        foreach ($canonical as $codec) {
            if (!in_array($codec, $enabled, true)) {
                $enabled[] = $codec;
            }
        }
        return $enabled;
    }

    /**
     * Maps Asterisk codec names (alaw, ulaw, g722, g729, opus) to provisioning codec
     * names (pcma, pcmu, g722, g729, opus), preserving order and deduplicating.
     *
     * @param array<int|string, mixed>|string $asteriskCodecs
     * @return list<string>
     */
    public static function toProvisioningCodecs(array|string $asteriskCodecs): array
    {
        $items = is_array($asteriskCodecs) ? $asteriskCodecs : explode(',', $asteriskCodecs);
        $out = [];
        foreach ($items as $item) {
            $key = strtolower(trim((string) $item));
            if (isset(self::ASTERISK_TO_PROVISIONING[$key])) {
                $mapped = self::ASTERISK_TO_PROVISIONING[$key];
                if (!in_array($mapped, $out, true)) {
                    $out[] = $mapped;
                }
            }
        }
        return $out;
    }

    /**
     * Returns all provisioning codecs ordered by PBX Settings -> Desk Phone / Classic SIP
     * codec priority (pjsip_wired_codecs), with any inactive codecs appended in fallback order.
     *
     * @return list<string>
     */
    public static function provisioningOrder(?string $wiredSetting = null): array
    {
        $wired = $wiredSetting ?? self::storedWiredSetting();
        $active = self::toProvisioningCodecs(self::normalize($wired, self::ALL_AUDIO_CODECS, ['g722', 'alaw', 'ulaw', 'g729']));
        foreach (self::PROVISIONING_CODECS as $codec) {
            if (!in_array($codec, $active, true)) {
                $active[] = $codec;
            }
        }
        return $active;
    }

    /**
     * Returns the default active provisioning codecs derived directly from pjsip_wired_codecs.
     *
     * @return list<string>
     */
    public static function defaultProvisioningCodecs(?string $wiredSetting = null): array
    {
        $wired = $wiredSetting ?? self::storedWiredSetting();
        return self::toProvisioningCodecs(self::normalize($wired, self::ALL_AUDIO_CODECS, ['g722', 'alaw', 'ulaw', 'g729']));
    }

    /**
     * Filters and orders a selected provisioning codec set according to the PBX wired
     * codec priority order (pjsip_wired_codecs).
     *
     * @param array<int|string, mixed>|string $selected
     * @return list<string>
     */
    public static function orderProvisioningSelection(array|string $selected, ?string $wiredSetting = null): array
    {
        $picked = self::normalize($selected, self::PROVISIONING_CODECS, []);
        if ($picked === []) {
            return [];
        }
        return array_values(array_intersect(self::provisioningOrder($wiredSetting), $picked));
    }

    private static function storedWiredSetting(): string
    {
        if (function_exists('getSystemSetting')) {
            return (string) getSystemSetting('pjsip_wired_codecs', self::DEFAULT_WIRED);
        }
        return self::DEFAULT_WIRED;
    }
}
