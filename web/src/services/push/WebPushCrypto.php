<?php

declare(strict_types=1);

namespace App\Services\Push;

use RuntimeException;

/**
 * Pure-PHP OpenSSL implementation of VAPID (RFC 8292) and Web Push
 * payload encryption (RFC 8291, Content-Encoding: aes128gcm).
 */
final class WebPushCrypto
{
    /** ASN.1 DER SubjectPublicKeyInfo prefix for uncompressed NIST P-256 keys. */
    private const P256_SPKI_PREFIX_HEX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public static function base64UrlEncode(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $str): string
    {
        $pad = strlen($str) % 4;
        if ($pad > 0) {
            $str .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode(strtr($str, '-_', '+/'), true);
        if ($decoded === false) {
            throw new RuntimeException('Invalid base64url input.');
        }
        return $decoded;
    }

    /**
     * Generate a fresh VAPID P-256 keypair.
     *
     * @return array{public_key: string, private_key: string}
     */
    public static function generateVapidKeys(): array
    {
        $res = openssl_pkey_new([
            'curve_name'       => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        if ($res === false) {
            throw new RuntimeException('Failed to generate P-256 VAPID keypair.');
        }

        $pem = '';
        if (!openssl_pkey_export($res, $pem)) {
            throw new RuntimeException('Failed to export VAPID private key.');
        }

        $details = openssl_pkey_get_details($res);
        $pub = self::extractUncompressedPoint($details);

        return [
            'public_key'  => self::base64UrlEncode($pub),
            'private_key' => $pem,
        ];
    }

    /**
     * Build the VAPID Authorization header value for a push endpoint.
     */
    public static function buildVapidAuthHeader(
        string $endpoint,
        string $subject,
        string $publicKeyB64u,
        string $privatePem,
        int $ttlSeconds = 43200
    ): string {
        $parts = parse_url($endpoint);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            throw new RuntimeException('Invalid push endpoint URL.');
        }
        $aud = strtolower((string)$parts['scheme']) . '://' . strtolower((string)$parts['host']);
        if (!empty($parts['port'])) {
            $aud .= ':' . (int)$parts['port'];
        }

        $header = self::base64UrlEncode((string)json_encode(['typ' => 'JWT', 'alg' => 'ES256'], JSON_UNESCAPED_SLASHES));
        $payload = self::base64UrlEncode((string)json_encode([
            'aud' => $aud,
            'exp' => time() + max(60, min(86400, $ttlSeconds)),
            'sub' => $subject,
        ], JSON_UNESCAPED_SLASHES));

        $signingInput = $header . '.' . $payload;
        $privKey = openssl_pkey_get_private($privatePem);
        if ($privKey === false) {
            throw new RuntimeException('Invalid VAPID private key.');
        }

        $derSig = '';
        if (!openssl_sign($signingInput, $derSig, $privKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Failed to sign VAPID JWT.');
        }

        $rawSig = self::derToRawEcdsa($derSig);
        $jwt = $signingInput . '.' . self::base64UrlEncode($rawSig);

        return 'vapid t=' . $jwt . ', k=' . $publicKeyB64u;
    }

    /**
     * Encrypt a JSON/text push payload using RFC 8291 (aes128gcm).
     *
     * @return array{body: string, content_encoding: string, content_type: string}
     */
    public static function encryptPayload(string $payload, string $userPublicKeyB64u, string $userAuthB64u): array
    {
        $userPub = self::base64UrlDecode($userPublicKeyB64u);
        $userAuth = self::base64UrlDecode($userAuthB64u);
        if (strlen($userPub) !== 65 || ord($userPub[0]) !== 0x04) {
            throw new RuntimeException('Invalid subscriber p256dh public key.');
        }
        if (strlen($userAuth) !== 16) {
            throw new RuntimeException('Invalid subscriber auth secret.');
        }

        $eph = openssl_pkey_new([
            'curve_name'       => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        if ($eph === false) {
            throw new RuntimeException('Failed to create ephemeral ECDH key.');
        }
        $ephDetails = openssl_pkey_get_details($eph);
        $localPub = self::extractUncompressedPoint($ephDetails);

        $peerDer = hex2bin(self::P256_SPKI_PREFIX_HEX) . $userPub;
        $peerPem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($peerDer), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $peerKey = openssl_pkey_get_public($peerPem);
        if ($peerKey === false) {
            throw new RuntimeException('Failed to load subscriber public key.');
        }

        $sharedSecret = openssl_pkey_derive($peerKey, $eph);
        if ($sharedSecret === false) {
            throw new RuntimeException('ECDH key derivation failed.');
        }

        $ikm = hash_hkdf('sha256', $sharedSecret, 32, "WebPush: info\x00" . $userPub . $localPub, $userAuth);
        $salt = random_bytes(16);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\x00", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt);

        $tag = '';
        $ciphertext = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($ciphertext === false) {
            throw new RuntimeException('AES-128-GCM encryption failed.');
        }

        $header = $salt . pack('N', 4096) . chr(65) . $localPub;

        return [
            'body'             => $header . $ciphertext . $tag,
            'content_encoding' => 'aes128gcm',
            'content_type'     => 'application/octet-stream',
        ];
    }

    private static function extractUncompressedPoint(mixed $details): string
    {
        if (!is_array($details) || empty($details['ec']['x']) || empty($details['ec']['y'])) {
            throw new RuntimeException('Missing EC key coordinates.');
        }
        $x = str_pad((string)$details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
        $y = str_pad((string)$details['ec']['y'], 32, "\x00", STR_PAD_LEFT);
        return "\x04" . $x . $y;
    }

    private static function derToRawEcdsa(string $der): string
    {
        if (strlen($der) < 8 || ord($der[0]) !== 0x30) {
            throw new RuntimeException('Invalid DER ECDSA signature.');
        }
        $offset = 2;
        $seqLen = ord($der[1]);
        if ($seqLen >= 0x80) {
            $offset += ($seqLen & 0x7f);
        }
        $r = self::readDerInt($der, $offset);
        $s = self::readDerInt($der, $offset);
        return $r . $s;
    }

    private static function readDerInt(string $der, int &$offset): string
    {
        if (ord($der[$offset++]) !== 0x02) {
            throw new RuntimeException('Invalid DER integer.');
        }
        $len = ord($der[$offset++]);
        $val = substr($der, $offset, $len);
        $offset += $len;
        if (strlen($val) > 32) {
            $val = substr($val, -32);
        }
        return str_pad($val, 32, "\x00", STR_PAD_LEFT);
    }
}
