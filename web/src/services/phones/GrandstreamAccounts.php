<?php

/**
 * Where a Grandstream model keeps its SIP accounts, from the vendor's configuration templates
 * (config.gdms.cloud; tests/fixtures/grandstream-settings.json holds an extract).
 */
final class GrandstreamAccounts
{
    /** Account 1, field => P-value. Codecs take six in a row. */
    private const FIRST = [
        'active' => 271, 'name' => 270, 'server' => 47, 'proxy' => 48, 'user' => 35, 'auth' => 36, 'password' => 34,
        'display' => 3, 'voicemail' => 33, 'transport' => 130, 'srtp' => 183, 'pickup' => 1347, 'codecs' => 57,
    ];

    /** Accounts 2…: field => place after the account's base. */
    private const NEXT = [
        'active' => 1, 'name' => 17, 'server' => 2, 'proxy' => 3, 'user' => 4, 'auth' => 5, 'password' => 6,
        'display' => 7, 'voicemail' => 26, 'transport' => 48, 'srtp' => 43, 'pickup' => 81, 'codecs' => 51,
    ];

    /** The DP750/752 keep server settings in a profile (the first one has the P-values of account 1) and the account elsewhere. */
    private const DP750 = ['active' => 4595, 'user' => 4060, 'auth' => 4090, 'password' => 4120, 'display' => 4180, 'voicemail' => 27680]
        + self::FIRST;

    /** DP750/752: the account on line 1 of handsets 1 to 5. */
    private const DP750_HANDSETS = [4300, 4310, 4320, 4250, 21328];

    private const CODEC_SLOTS = 6;

    /** RTP payload numbers. */
    private const CODECS = ['pcmu' => 0, 'pcma' => 8, 'g722' => 9, 'g729' => 18, 'opus' => 123];

    /**
     * The settings of account $n (1 = the user's own line).
     *
     * @param array<string, string> $fields values by field name, see FIRST
     * @param list<string> $codecs
     * @return array<string, string> P-value name => value
     */
    public static function settings(string $model, int $n, array $fields, array $codecs): array
    {
        $dp750 = in_array($model, ['grandstream-dp750', 'grandstream-dp752'], true);
        $at = $dp750 ? self::DP750 : self::FIRST;
        if ($n > 1) {
            $base = $dp750 ? null : self::base($model, $n);
            if ($base === null) {
                return [];
            }
            $at = array_map(static fn(int $offset): int => $base + $offset, self::NEXT);
        }
        if (!self::hasPickupPrefix($model)) {
            unset($fields['pickup']);
        }
        if ($dp750) {
            unset($fields['name']);
        }
        if ($model === 'grandstream-gac2570') {
            unset($fields['voicemail']);
        }
        $p = [];
        foreach ($fields as $field => $value) {
            $p['P' . $at[$field]] = $value;
        }
        $slot = 0;
        foreach ($codecs as $codec) {
            $number = self::codec($model, $codec);
            if ($number !== null && $slot < self::CODEC_SLOTS) {
                $p['P' . ($at['codecs'] + $slot++)] = (string) $number;
            }
        }
        return $n === 1 ? $p + self::handsets($model) : $p;
    }

    /** A DECT base rings the extension on all its handsets at once. */
    private static function handsets(string $model): array
    {
        $p = [];
        if ($model === 'grandstream-dp755') {
            for ($handset = 0; $handset < 10; $handset++) {
                $p['P' . (31700 + 20 * $handset)] = '1';
            }
        } elseif ($model === 'grandstream-dp750' || $model === 'grandstream-dp752') {
            $p['P4150'] = '0'; // the account uses profile 1
            foreach (self::DP750_HANDSETS as $line) {
                $p['P' . $line] = '1';
            }
        } else {
            return [];
        }
        return $p + ['P27080' => '103']; // ring mode: parallel
    }

    /** P-value base of account 2 and up. */
    private static function base(string $model, int $n): ?int
    {
        if ($model === 'grandstream-dp755' && $n >= 17 && $n <= 20) {
            return 30900 + 100 * ($n - 17);
        }
        if ($n > 16) {
            return null;
        }
        if ($n > 6) {
            return 50600 + 100 * ($n - 7);
        }
        return $n > 4 && preg_match('/^grandstream-(gxv|wp856$|dp755$)/', $model) ? 1700 + 100 * ($n - 5) : 200 + 100 * $n;
    }

    private static function hasPickupPrefix(string $model): bool
    {
        return !preg_match('/^grandstream-(gxp16|gxv34|wp|dp|ghp|gac2570$)/', $model);
    }

    private static function codec(string $model, string $codec): ?int
    {
        if ($codec === 'opus') {
            if (str_starts_with($model, 'grandstream-gxp16')) {
                return null;
            }
            if ($model === 'grandstream-dp750' || $model === 'grandstream-dp752') {
                return 125;
            }
        }
        return self::CODECS[$codec] ?? null;
    }
}
