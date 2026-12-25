<?php
/**
 * Encryption for credentials stored in the database (cloud API keys, OAuth secrets, 2FA seeds).
 *
 * A database dump alone does not reveal them: the key lives outside the database —
 * AIPBX_SETTINGS_KEY (never placed in root:asterisk /etc/ai-pbx.env; only in a
 * www-data-scoped environment) or a root-owned key file at /etc/aipbx/settings.key
 * (0640 root:www-data inside 0750 root:www-data /etc/aipbx). Losing the key only
 * means re-entering the stored credentials.
 */
final class SecretBox
{
    private const PREFIX = 'sb1:';
    private const PREFIX_V2 = 'sb2:';
    public const KEY_FILE = '/etc/aipbx/settings.key';
    public const LEGACY_KEY_FILE = '/var/lib/aipbx/settings.key';

    private static ?string $key = null;

    /** For tests: use a fixed key instead of the environment / key file. */
    public static function useKey(?string $key): void
    {
        self::$key = $key;
    }

    /** A key of its own for one purpose, from the settings key (never the key itself). */
    public static function derivedKey(string $purpose): string
    {
        return hash_hkdf('sha256', self::key(), 32, 'aipbx-' . $purpose);
    }

    private static function key(): string
    {
        if (self::$key !== null) {
            return self::$key;
        }
        $env = function_exists('portalEnv') ? (string) portalEnv('AIPBX_SETTINGS_KEY', '') : '';
        if ($env !== '') {
            return self::$key = hash_hkdf('sha256', $env, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'aipbx-settings');
        }
        foreach ([self::KEY_FILE, self::LEGACY_KEY_FILE] as $candidate) {
            $loaded = self::readVerifiedKeyFile($candidate);
            if ($loaded !== null) {
                return self::$key = $loaded;
            }
        }
        return self::$key = self::persistentKey(self::KEY_FILE);
    }

    /**
     * Safely reads an existing key file without following symlinks or hardlinks,
     * and without ever mutating ownership/permissions when running as root.
     */
    private static function readVerifiedKeyFile(string $file): ?string
    {
        $lst = @lstat($file);
        if ($lst === false) {
            return null;
        }
        if (($lst['mode'] & 0170000) !== 0100000 || (int) $lst['nlink'] !== 1) {
            throw new RuntimeException('The settings encryption key path is unsafe.');
        }
        $fp = @fopen($file, 'rb');
        if ($fp === false) {
            return null;
        }
        try {
            $fst = @fstat($fp);
            if (
                $fst === false
                || ($fst['mode'] & 0170000) !== 0100000
                || $fst['dev'] !== $lst['dev']
                || $fst['ino'] !== $lst['ino']
                || (int) $fst['nlink'] !== 1
            ) {
                throw new RuntimeException('The settings encryption key path changed unexpectedly.');
            }
            $raw = stream_get_contents($fp, SODIUM_CRYPTO_SECRETBOX_KEYBYTES + 1);
            if ($raw === false) {
                throw new RuntimeException('Cannot read the settings encryption key.');
            }
            if (strlen($raw) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
                return $raw;
            }
            if ($raw !== '') {
                throw new RuntimeException('The settings encryption key is damaged.');
            }
            return null;
        } finally {
            fclose($fp);
        }
    }

    /** Never encrypt with an ephemeral key: stored credentials would be lost. */
    private static function persistentKey(string $file): string
    {
        $existing = self::readVerifiedKeyFile($file);
        if ($existing !== null) {
            return $existing;
        }
        $isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
        $dir = dirname($file);
        $dirSt = @lstat($dir);
        if ($dirSt === false || ($dirSt['mode'] & 0170000) !== 0040000) {
            throw new RuntimeException('Cannot open the settings encryption key.');
        }
        if ($isRoot && ((int) $dirSt['uid'] !== 0 || (((int) $dirSt['mode']) & 0022) !== 0)) {
            // Root must never create or chown files inside a non-root-owned directory (prevents www-data -> root symlink LPE).
            throw new RuntimeException('Cannot create the settings encryption key in an untrusted directory.');
        }
        $old = umask(0077);
        try {
            $fp = @fopen($file, 'c+');
            if ($fp === false) {
                throw new RuntimeException('Cannot open the settings encryption key.');
            }
            try {
                $lst = @lstat($file);
                $fst = @fstat($fp);
                if (
                    $lst === false || $fst === false
                    || ($lst['mode'] & 0170000) !== 0100000
                    || ($fst['mode'] & 0170000) !== 0100000
                    || $fst['dev'] !== $lst['dev']
                    || $fst['ino'] !== $lst['ino']
                    || (int) $fst['nlink'] !== 1
                ) {
                    throw new RuntimeException('The settings encryption key path is unsafe.');
                }
                if (!flock($fp, LOCK_EX)) {
                    throw new RuntimeException('Cannot lock the settings encryption key.');
                }
                $raw = stream_get_contents($fp);
                if ($raw === false) {
                    throw new RuntimeException('Cannot read the settings encryption key.');
                }
                if (strlen($raw) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
                    return $raw;
                }
                if ($raw !== '') {
                    throw new RuntimeException('The settings encryption key is damaged.');
                }
                $raw = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
                if (fwrite($fp, $raw) !== strlen($raw) || !fflush($fp) || !fsync($fp)) {
                    throw new RuntimeException('Cannot persist the settings encryption key.');
                }
                return $raw;
            } finally {
                flock($fp, LOCK_UN);
                fclose($fp);
            }
        } finally {
            umask($old);
        }
    }

    public static function encrypt(string $plain): string
    {
        if ($plain === '') {
            return '';
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return self::PREFIX . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::key()));
    }

    /** Context-bound AEAD encryption (XChaCha20-Poly1305) preventing cross-column ciphertext transplantation. */
    public static function encryptWithContext(string $plain, string $context): string
    {
        if ($plain === '') {
            return '';
        }
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $subkey = self::derivedKey('aead-' . $context);
        $ct = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, $context, $nonce, $subkey);
        return self::PREFIX_V2 . base64_encode($nonce . $ct);
    }

    /** Plain text, or '' when the value cannot be decrypted (other key, damaged). */
    public static function decrypt(string $stored): string
    {
        if ($stored === '' || !str_starts_with($stored, self::PREFIX)) {
            return '';
        }
        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return '';
        }
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), self::key());
        if ($plain === false) {
            error_log('[SecretBox] Decryption failed (sb1 MAC/key mismatch)');
            return '';
        }
        return $plain;
    }

    /** Context-bound decryption supporting sb2: (strict AAD) and legacy sb1: envelopes. */
    public static function decryptWithContext(string $stored, string $context): string
    {
        if ($stored === '') {
            return '';
        }
        if (str_starts_with($stored, self::PREFIX_V2)) {
            $raw = base64_decode(substr($stored, strlen(self::PREFIX_V2)), true);
            $nlen = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
            if ($raw === false || strlen($raw) <= $nlen) {
                return '';
            }
            $subkey = self::derivedKey('aead-' . $context);
            $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw, $nlen), $context, substr($raw, 0, $nlen), $subkey);
            if ($plain === false) {
                error_log('[SecretBox] Context decryption failed (sb2 MAC/context mismatch)');
                return '';
            }
            return $plain;
        }
        return self::decrypt($stored);
    }

    /** What the page shows instead of a secret: "••••1234". */
    public static function mask(string $plain): string
    {
        return $plain === '' ? '' : '••••' . (strlen($plain) > 8 ? substr($plain, -4) : '');
    }
}
