<?php

declare(strict_types=1);

/**
 * Pure L0 voicemail PIN validation rules shared by MyPhoneRepository and
 * VoicemailPolicy so repositories do not depend upward on services.
 */
final class VoicemailPinPolicy
{
    /** key => [default, min, max] */
    public const LIMITS = [
        'vm_max_secs' => [0, 0, 3600],
        'vm_min_secs' => [3, 0, 60],
        'vm_max_msg' => [100, 10, 9999],
        'vm_max_silence' => [2, 0, 60],
        'vm_max_logins' => [3, 1, 10],
        'vm_pin_min' => [4, 4, 10],
    ];

    /** @return array<string, int|bool> */
    public static function settings(): array
    {
        $out = [];
        foreach (self::LIMITS as $k => [$def, $min, $max]) {
            $out[$k] = max($min, min($max, (int) getSystemSetting($k, (string) $def)));
        }
        $out['vm_pin_not_extension'] = getSystemSetting('vm_pin_not_extension', '1') === '1';
        return $out;
    }

    /** Null when the PIN may be used, else the reason (translated). */
    public static function pinError(string $pin, string $extension): ?string
    {
        $s = self::settings();
        if (!preg_match('/^\d+$/', $pin) || strlen($pin) < $s['vm_pin_min']) {
            return sprintf(t('voicemail_policy.err_pin_short'), $s['vm_pin_min']);
        }
        if ($s['vm_pin_not_extension'] && $pin === preg_replace('/\D/', '', $extension)) {
            return t('voicemail_policy.err_pin_extension');
        }
        if (self::isTrivialPin($pin)) {
            return t('voicemail_policy.err_pin_extension');
        }
        return null;
    }

    /** Rejects all-identical digits (0000, 111111) and strict ascending/descending sequences (1234, 4321). */
    public static function isTrivialPin(string $pin): bool
    {
        $len = strlen($pin);
        if ($len < 4) {
            return true;
        }
        if (preg_match('/^(\d)\1+$/', $pin) === 1) {
            return true;
        }
        $asc = true;
        $desc = true;
        for ($i = 1; $i < $len; $i++) {
            $diff = ord($pin[$i]) - ord($pin[$i - 1]);
            if ($diff !== 1) {
                $asc = false;
            }
            if ($diff !== -1) {
                $desc = false;
            }
        }
        return $asc || $desc;
    }
}
