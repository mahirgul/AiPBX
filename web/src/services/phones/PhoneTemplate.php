<?php
require_once __DIR__ . '/PhoneModels.php';

/**
 * One vendor's provisioning file: which file names the phone asks for, and
 * the per-phone configuration rendered from a context array.
 *
 * Context keys (built by PhoneProvisionService::buildContext()):
 *   mac, model, extension, display_name, sip_password, server, port,
 *   transport ('udp'|'tls'), srtp (0 off, 1 optional, 2 required),
 *   codecs (list, preferred first: g722, pcma, pcmu, g729, opus), ntp,
 *   utc_offset (minutes east of UTC), timezone (IANA name), language (UI code: en, tr, de …),
 *   voicemail (*97), pickup_prefix (*21), admin_password,
 *   keys: list of [page, position, type, target, label]
 *         (page 0 = the phone, 1..n = expansion modules; type blf,
 *         speeddial, park, dnd or line).
 *
 * To add a vendor: a subclass here, its models in
 * PhoneModels::MODELS, its notify events in conf/asterisk/pjsip_notify.conf
 * and a case in PhoneTemplates::forVendor().
 */
abstract class PhoneTemplate
{
    abstract public function vendor(): string;

    /** MAC named by a per-phone file name of this vendor ('' when the name is not one). */
    abstract public function macFromFile(string $file): string;

    /** The per-phone file name the phone asks for first (shown on the page). */
    abstract public function deviceFile(string $mac): string;

    abstract public function contentType(): string;

    abstract public function render(array $ctx): string;

    /**
     * Files written for one phone into the TFTP/FTP folder (provisioning
     * setting): the device file; a vendor with several files lists them all.
     * @return list<string>
     */
    public function exportFiles(string $mac, string $model = ''): array
    {
        return [$this->deviceFile($mac)];
    }

    /**
     * The answer to one per-phone file name. Most vendors have a single file;
     * a vendor with several (Poly: master file + settings file) overrides this.
     */
    public function renderFile(string $file, array $ctx): string
    {
        return $this->render($ctx);
    }

    /**
     * What goes after the phone's URL when it is entered by hand: most phones ask for their file under
     * the URL by themselves, and those that need its name given return it here.
     */
    public function urlFile(string $mac): string
    {
        return '';
    }

    /**
     * A file without secrets that every phone of this vendor may download from /provision/
     * (Cisco MPP: Cisco's language files), as ['path' => absolute path, 'type' => content type],
     * or null. The implementation must confine the name to its own folder and never return a
     * script or anything outside that folder.
     *
     * @return array{path: string, type: string}|null
     */
    public function publicFile(string $file): ?array
    {
        return null;
    }

    /**
     * The answer to a phone that asks for a vendor-default file name before it knows its own
     * (Cisco MPP out of the box), told apart by its User-Agent; null when not one. The answer
     * must hold no secrets: it only points the phone at its per-phone file.
     */
    public function bootstrapFor(string $file, string $userAgent, string $baseUrl): ?string
    {
        return null;
    }

    /**
     * Files without secrets written into the TFTP/FTP folder for phones that ask by a vendor
     * default name before they know their own (name => content).
     *
     * @return array<string, string>
     */
    public function staticExportFiles(string $baseUrl): array
    {
        return [];
    }

    /**
     * The settings that keep this vendor's display lit ("Display always on" in Provisioning
     * settings); [] when AiPBX does not know them. They go under the model's and the phone's own
     * settings, so either can give another value.
     *
     * @return array<string, string>
     */
    public function alwaysOnDisplay(): array
    {
        return [];
    }

    /**
     * The settings that point this vendor's phone at the AiPBX LDAP phonebook ("Phonebook on the
     * phone" in Provisioning settings); [] when AiPBX does not know them. Like alwaysOnDisplay(),
     * they go under the model's and the phone's own settings.
     *
     * @param array{host: string, base: string, bind_dn: string, password: string, name: string, work: string, mobile: string, other: string} $book
     *        the server as the phone reaches it, and the words shown on the phone in its language
     * @return array<string, string>
     */
    public function ldapPhonebook(array $book): array
    {
        return [];
    }

    /** A word for a phone's LDAP display list: no separators of that list in it. */
    protected static function ldapLabel(string $word): string
    {
        return trim((string) preg_replace('/[;,=:()\x00-\x1F\x7F]+/u', ' ', $word));
    }

    /** Can this vendor's file take "name = value" settings from the Phones page? */
    public function supportsExtraSettings(): bool
    {
        return false;
    }

    /** @return array<string, string> the model's extra settings (PhoneModelSettingsService) */
    protected static function extras(array $ctx): array
    {
        return $ctx['extra_settings'] ?? [];
    }

    /**
     * An extra setting replaces what the template writes under the same name, whatever its case:
     * the name the template uses is the one kept, so the file cannot end up with both.
     *
     * @param array<string, mixed> $settings
     */
    protected static function settingName(array $settings, string $name): string
    {
        foreach (array_keys($settings) as $existing) {
            if (strcasecmp((string) $existing, $name) === 0) {
                return (string) $existing;
            }
        }
        return $name;
    }

    /** pjsip_notify.conf section that makes the phone fetch its configuration again. */
    abstract public function notifyResync(): string;

    /** pjsip_notify.conf section that reboots the phone ('' when not supported). */
    abstract public function notifyReboot(): string;

    /**
     * A value written into a line-based file: no line breaks or other control
     * characters, so a display name or label cannot add settings of its own.
     */
    protected static function clean(string $value, int $max = 64): string
    {
        $value = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $value);
        return mb_substr(trim($value), 0, $max);
    }

    /** A value for an XML element or attribute: cleaned like clean(), then escaped. */
    protected static function xml(string $value, int $max = 64): string
    {
        return htmlspecialchars(self::clean($value, $max), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** Allowlisted SIP transport protocol ('udp', 'tcp', or 'tls'). */
    protected static function transport(array $ctx): string
    {
        $t = strtolower(trim((string) ($ctx['transport'] ?? 'udp')));
        return in_array($t, ['udp', 'tcp', 'tls'], true) ? $t : 'udp';
    }

    /** Formats a host for URI / host:port usage, bracketing bare IPv6 literals per RFC 3986. */
    protected static function uriHost(string $host, int $max = 255): string
    {
        $clean = self::clean($host, $max);
        if ($clean !== '' && str_contains($clean, ':') && !str_starts_with($clean, '[') && filter_var($clean, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return '[' . $clean . ']';
        }
        return $clean;
    }

    /** Formats host:port safely for both IPv4/hostnames and IPv6 literals. */
    protected static function hostPort(string $host, int $port, int $max = 255): string
    {
        return self::uriHost($host, $max) . ':' . $port;
    }

    /** True when $name is a valid, non-reserved XML element/attribute name (no leading digits or ^xml). */
    protected static function validXmlName(string $name): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_.-]{0,99}$/D', $name) === 1
            && preg_match('/^xml/i', $name) !== 1;
    }

    /**
     * Keys numbered across the phone and its expansion modules (1-based):
     * page 0 keeps its positions, module n follows the phone's keys and the
     * modules before it. For vendors that number all keys in one list.
     */
    protected static function keysFlat(array $keys, string $model): array
    {
        $m = PhoneModels::get($model) ?? ['keys' => 0, 'exp_keys' => 0];
        $out = [];
        foreach ($keys as $k) {
            $page = (int) $k['page'];
            $pos = (int) $k['position'];
            $n = $page === 0 ? $pos : $m['keys'] + ($page - 1) * $m['exp_keys'] + $pos;
            $out[$n] = $k;
        }
        ksort($out);
        return $out;
    }

    /** Number of keys on the phone plus all its expansion modules. */
    protected static function totalKeys(string $model): int
    {
        $m = PhoneModels::get($model) ?? ['keys' => 0, 'exp_keys' => 0, 'exp_max' => 0];
        return $m['keys'] + $m['exp_keys'] * $m['exp_max'];
    }

    /** Keys of one page, indexed by position. */
    protected static function keysByPage(array $keys, int $page): array
    {
        $out = [];
        foreach ($keys as $k) {
            if ((int) $k['page'] === $page) {
                $out[(int) $k['position']] = $k;
            }
        }
        ksort($out);
        return $out;
    }

    /** "+3", "-5", "+5:30" */
    public static function offsetHours(int $minutes): string
    {
        $sign = $minutes < 0 ? '-' : '+';
        $abs = abs($minutes);
        $h = intdiv($abs, 60);
        $m = $abs % 60;
        return $sign . $h . ($m ? ':' . str_pad((string) $m, 2, '0', STR_PAD_LEFT) : '');
    }
}
