<?php

declare(strict_types=1);

use App\Services\Push\WebPushCrypto;
use App\Services\Push\WebPushProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../src/services/push/WebPushCrypto.php';
require_once __DIR__ . '/../../src/services/push/WebPushProvider.php';

final class WebPushTest extends TestCase
{
    public function testGenerateVapidKeysAndSignJwt(): void
    {
        $keys = WebPushCrypto::generateVapidKeys();
        $pubBin = WebPushCrypto::base64UrlDecode($keys['public_key']);

        $this->assertSame(65, strlen($pubBin));
        $this->assertSame(0x04, ord($pubBin[0]));
        $this->assertStringContainsString('BEGIN', $keys['private_key']);

        $header = WebPushCrypto::buildVapidAuthHeader(
            'https://fcm.googleapis.com/fcm/send/abc',
            'mailto:admin@example.com',
            $keys['public_key'],
            $keys['private_key']
        );

        $this->assertMatchesRegularExpression('/^vapid t=[^.]+\.[^.]+\.[^,]+, k=/', $header);
        preg_match('/^vapid t=([^,]+), k=(.+)$/', $header, $m);
        $this->assertSame($keys['public_key'], $m[2]);

        [$h, $p, $s] = explode('.', $m[1]);
        $claims = json_decode(WebPushCrypto::base64UrlDecode($p), true);
        $this->assertSame('https://fcm.googleapis.com', $claims['aud']);
        $this->assertSame('mailto:admin@example.com', $claims['sub']);
        $this->assertSame(64, strlen(WebPushCrypto::base64UrlDecode($s)));
    }

    public function testEncryptPayloadProducesRfc8291Aes128GcmAndDecrypts(): void
    {
        $sub = openssl_pkey_new([
            'curve_name'       => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        $this->assertNotFalse($sub);
        $details = openssl_pkey_get_details($sub);
        $subPub = "\x04"
            . str_pad((string)$details['ec']['x'], 32, "\x00", STR_PAD_LEFT)
            . str_pad((string)$details['ec']['y'], 32, "\x00", STR_PAD_LEFT);
        $subAuth = random_bytes(16);

        $plaintext = '{"type":"incoming_call","title":"Incoming call: 1001"}';
        $enc = WebPushCrypto::encryptPayload(
            $plaintext,
            WebPushCrypto::base64UrlEncode($subPub),
            WebPushCrypto::base64UrlEncode($subAuth)
        );

        $this->assertSame('aes128gcm', $enc['content_encoding']);
        $body = $enc['body'];
        $salt = substr($body, 0, 16);
        $rs = unpack('N', substr($body, 16, 4))[1];
        $idlen = ord($body[20]);
        $localPub = substr($body, 21, $idlen);
        $cipherAndTag = substr($body, 21 + $idlen);
        $tag = substr($cipherAndTag, -16);
        $ciphertext = substr($cipherAndTag, 0, -16);

        $this->assertSame(4096, $rs);
        $this->assertSame(65, $idlen);

        $spkiPrefix = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200');
        $localPem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spkiPrefix . $localPub), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $localKey = openssl_pkey_get_public($localPem);
        $this->assertNotFalse($localKey);

        $shared = openssl_pkey_derive($localKey, $sub);
        $ikm = hash_hkdf('sha256', (string)$shared, 32, "WebPush: info\x00" . $subPub . $localPub, $subAuth);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\x00", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt);

        $decrypted = openssl_decrypt($ciphertext, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
        $this->assertSame($plaintext . "\x02", $decrypted);
    }

    public function testEndpointValidationBlocksNonHttpsAndPrivateHosts(): void
    {
        $this->assertTrue(WebPushProvider::isValidEndpoint('https://fcm.googleapis.com/fcm/send/xyz'));
        $this->assertTrue(WebPushProvider::isValidEndpoint('https://updates.push.services.mozilla.com/wpush/v2/abc'));
        $this->assertFalse(WebPushProvider::isValidEndpoint('http://fcm.googleapis.com/fcm/send/xyz'));
        $this->assertFalse(WebPushProvider::isValidEndpoint('https://127.0.0.1/push'));
        $this->assertFalse(WebPushProvider::isValidEndpoint('https://10.0.0.5/push'));
        $this->assertFalse(WebPushProvider::isValidEndpoint('https://localhost/push'));
        $this->assertFalse(WebPushProvider::isValidEndpoint('https://pbx.local/push'));
        $this->assertFalse(WebPushProvider::isValidEndpoint('https://[::1]/push'));
        $this->assertFalse(WebPushProvider::isValidEndpoint('https://[::ffff:127.0.0.1]/push'));
        $this->assertFalse(WebPushProvider::isValidEndpoint('https://[fe80::1]/push'));
        $this->assertFalse(WebPushProvider::isValidEndpoint('https://169.254.169.254/latest/meta-data/'));
        $this->assertFalse(WebPushProvider::isValidEndpoint('https://100.100.100.200/latest/meta-data/'));
        $this->assertFalse(WebPushProvider::isValidEndpoint('https://localhost.localdomain/push'));
        $this->assertFalse(WebPushProvider::isValidEndpoint('https://metadata.goog/push'));
        $this->assertFalse(WebPushProvider::isValidEndpoint('https://user:pass@fcm.googleapis.com/push'));
        $resolve = null;
        $this->assertFalse(WebPushProvider::isValidEndpoint('https://127.0.0.1/push', $resolve, true));
        $this->assertSame([], $resolve);
    }

    public function testProviderConfigurationState(): void
    {
        $unconfigured = new WebPushProvider('', '');
        $this->assertSame('webpush', $unconfigured->getIdentifier());
        $this->assertFalse($unconfigured->isConfigured());

        $keys = WebPushCrypto::generateVapidKeys();
        $configured = new WebPushProvider($keys['public_key'], $keys['private_key'], 'mailto:ops@example.com');
        $this->assertTrue($configured->isConfigured());
    }
}
