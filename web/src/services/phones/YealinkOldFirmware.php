<?php

/**
 * Setting names of older Yealink firmware, from the vendor's Auto Provisioning Guides V72 and V80.
 * The SIP-T21P ends at V72 and knows only these. A SIP-T21P E2 may run V80 or a later version, and
 * which one is not known here: it gets both names, and a phone ignores the one it does not have.
 */
final class YealinkOldFirmware
{
    /** Codec => position and name in the model's own list (account.X.codec.Y.*). Opus is in neither. */
    private const CODECS = [
        'yealink-t21p' => ['pcmu' => [1, 'PCMU'], 'pcma' => [2, 'PCMA'], 'g729' => [5, 'G729'], 'g722' => [6, 'G722']],
        'yealink-t21pe2' => ['pcmu' => [1, 'PCMU'], 'pcma' => [2, 'PCMA'], 'g729' => [3, 'G729'], 'g722' => [4, 'G722']],
    ];

    /** Languages of the SIP-T21P; any other becomes English. */
    private const T21P_LANGUAGES = [
        'lang.gui' => ['English', 'German', 'French', 'Turkish', 'Italian', 'Polish', 'Spanish', 'Portuguese'],
        'lang.wui' => ['English', 'German', 'Turkish', 'Italian'],
    ];

    /**
     * @param list<string> $lines "name = value", with the names of current firmware
     * @return list<string> the same settings, with the names the model may need
     */
    public static function apply(string $model, array $lines): array
    {
        if (!isset(self::CODECS[$model])) {
            return $lines;
        }
        $oldOnly = $model === 'yealink-t21p';
        $codecs = self::usableCodecs($model, $lines);
        $out = [];
        foreach ($lines as $line) {
            [$name, $value] = array_map('trim', explode('=', $line, 2)) + [1 => ''];
            $old = str_starts_with($line, '#') ? null : self::oldLines($name, $value, $oldOnly, $codecs);
            if ($old === null) {
                $out[] = $line;
                continue;
            }
            array_push($out, ...$old);
            if (!$oldOnly) {
                $out[] = $line;
            }
        }
        return $out;
    }

    /**
     * The model's codec list; empty when none of the chosen codecs is in it, so that the phone keeps
     * its own selection instead of ending up without any.
     *
     * @param list<string> $lines
     * @return array<string, array{0: int, 1: string}>
     */
    private static function usableCodecs(string $model, array $lines): array
    {
        foreach (self::CODECS[$model] as $codec => $entry) {
            if (in_array("account.1.codec.{$codec}.enable = 1", $lines, true)) {
                return self::CODECS[$model];
            }
        }
        return [];
    }

    /**
     * @param array<string, array{0: int, 1: string}> $codecs
     * @return list<string>|null null: the name is the same in old firmware
     */
    private static function oldLines(string $name, string $value, bool $oldOnly, array $codecs): ?array
    {
        if ($name === 'static.security.user_password') {
            return ['security.user_password = ' . $value];
        }
        if (isset(self::T21P_LANGUAGES[$name])) {
            // V81 to V83 call it static.lang.*, the versions before and after them lang.*.
            return $oldOnly
                ? [$name . ' = ' . (in_array($value, self::T21P_LANGUAGES[$name], true) ? $value : 'English')]
                : ["static.{$name} = {$value}"];
        }
        if (!preg_match('/^(account\.\d+)\.(.+)$/', $name, $m)) {
            return null;
        }
        [, $account, $setting] = $m;
        if (preg_match('/^codec\.([a-z]\w*)\.(enable|priority)$/', $setting, $c)) {
            if (!isset($codecs[$c[1]])) {
                return [];
            }
            [$position, $payload] = $codecs[$c[1]];
            $lines = ["{$account}.codec.{$position}.{$c[2]} = {$value}"];
            if ($c[2] === 'enable') {
                $lines[] = "{$account}.codec.{$position}.payload_type = {$payload}";
            }
            return $lines;
        }
        return match ($setting) {
            // V80 already has the current name.
            'sip_server.1.transport_type' => $oldOnly ? ["{$account}.transport = {$value}"] : null,
            'outbound_proxy.1.address' => ["{$account}.outbound_host = {$value}"],
            'outbound_proxy.1.port' => ["{$account}.outbound_port = {$value}"],
            default => null,
        };
    }
}
