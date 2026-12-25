package main

import (
	"crypto/hkdf"
	"crypto/sha256"
	"encoding/base64"
	"io"
	"log"
	"os"
	"strings"
	"syscall"

	"golang.org/x/crypto/chacha20poly1305"
	"golang.org/x/crypto/nacl/secretbox"
)

// Reads credentials the portal stored encrypted in sys_settings (the S3
// secret key and LDAP phonebook password). Counterpart of web/src/secret_box.php:
//   - "sb1:" + base64(nonce || secretbox)             (legacy XSalsa20-Poly1305)
//   - "sb2:" + base64(nonce || xchacha20poly1305)     (context-bound AEAD)
// Key source order matches SecretBox::key():
//   1. AIPBX_SETTINGS_KEY env var through HKDF-SHA256 ("aipbx-settings")
//   2. /etc/aipbx/settings.key  (0640 root:www-data, canonical path)
//   3. /var/lib/aipbx/settings.key (legacy fallback before migration)

const (
	secretBoxPrefix   = "sb1:"
	secretBoxPrefixV2 = "sb2:"
	settingsKeyFile   = "/etc/aipbx/settings.key"
	legacyKeyFile     = "/var/lib/aipbx/settings.key"
	secretBoxKeySize  = 32
	secretBoxNonce    = 24
)

// settingsKeyPaths can be overridden in tests to verify key-file security checks.
var settingsKeyPaths = []string{settingsKeyFile, legacyKeyFile}

// readVerifiedKeyFile opens path with O_NOFOLLOW|O_NONBLOCK, checks regular
// file type, nlink==1, and exact 32-byte length (matching PHP SecretBox).
func readVerifiedKeyFile(path string) ([]byte, bool) {
	fd, err := syscall.Open(path, syscall.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if err != nil {
		return nil, false
	}
	f := os.NewFile(uintptr(fd), path)
	defer f.Close()

	var st syscall.Stat_t
	if err := syscall.Fstat(fd, &st); err != nil {
		return nil, false
	}
	if (st.Mode&syscall.S_IFMT) != syscall.S_IFREG || st.Nlink != 1 || st.Size != secretBoxKeySize {
		log.Printf("[SecretBox] Refusing unsafe key file %s (mode=%o nlink=%d size=%d)", path, st.Mode, st.Nlink, st.Size)
		return nil, false
	}
	raw, err := io.ReadAll(io.LimitReader(f, secretBoxKeySize+1))
	if err != nil || len(raw) != secretBoxKeySize {
		return nil, false
	}
	return raw, true
}

// settingsKey returns the 32-byte key, or nil when none is configured.
func settingsKey(envKey string) *[secretBoxKeySize]byte {
	var key [secretBoxKeySize]byte
	if envKey != "" {
		k, err := hkdf.Key(sha256.New, []byte(envKey), nil, "aipbx-settings", secretBoxKeySize)
		if err != nil {
			return nil
		}
		copy(key[:], k)
		return &key
	}
	for _, candidate := range settingsKeyPaths {
		if raw, ok := readVerifiedKeyFile(candidate); ok {
			copy(key[:], raw)
			return &key
		}
	}
	return nil
}

// openSecret decrypts a stored sb1: value; returns "" when empty, plaintext, or
// unauthenticated (other key / damaged), matching SecretBox::decrypt.
func openSecret(stored string, key *[secretBoxKeySize]byte) string {
	return openSecretWithContext(stored, "", key)
}

// openSecretWithContext decrypts sb2: (context-bound XChaCha20-Poly1305 AEAD,
// matching SecretBox::decryptWithContext) or legacy sb1: ciphertexts.
func openSecretWithContext(stored, ctx string, key *[secretBoxKeySize]byte) string {
	if key == nil || stored == "" {
		return ""
	}
	if strings.HasPrefix(stored, secretBoxPrefixV2) {
		if ctx == "" {
			return ""
		}
		raw, err := base64.StdEncoding.DecodeString(stored[len(secretBoxPrefixV2):])
		if err != nil || len(raw) <= chacha20poly1305.NonceSizeX {
			log.Printf("[SecretBox] Invalid sb2 envelope for context %q", ctx)
			return ""
		}
		subkey, err := hkdf.Key(sha256.New, key[:], nil, "aipbx-aead-"+ctx, chacha20poly1305.KeySize)
		if err != nil {
			return ""
		}
		aead, err := chacha20poly1305.NewX(subkey)
		if err != nil {
			return ""
		}
		nonce := raw[:chacha20poly1305.NonceSizeX]
		ct := raw[chacha20poly1305.NonceSizeX:]
		plain, err := aead.Open(nil, nonce, ct, []byte(ctx))
		if err != nil {
			log.Printf("[SecretBox] Context decryption failed (sb2 MAC/context mismatch for %q)", ctx)
			return ""
		}
		return string(plain)
	}
	if !strings.HasPrefix(stored, secretBoxPrefix) {
		return ""
	}
	raw, err := base64.StdEncoding.DecodeString(stored[len(secretBoxPrefix):])
	if err != nil || len(raw) <= secretBoxNonce {
		log.Printf("[SecretBox] Invalid sb1 envelope")
		return ""
	}
	var nonce [secretBoxNonce]byte
	copy(nonce[:], raw[:secretBoxNonce])
	plain, ok := secretbox.Open(nil, raw[secretBoxNonce:], &nonce, key)
	if !ok {
		log.Printf("[SecretBox] Decryption failed (sb1 MAC/key mismatch)")
		return ""
	}
	return string(plain)
}
