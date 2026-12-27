package main

import (
	"crypto/hmac"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"fmt"
	"strconv"
	"strings"
	"testing"
	"time"
)

func signTestToken(userID int, expiresAt int64, epoch int64, secret string) string {
	payload := fmt.Sprintf("%d:%d", userID, expiresAt)
	if epoch > 0 {
		payload += ":" + strconv.FormatInt(epoch, 10)
	}
	mac := hmac.New(sha256.New, []byte(secret))
	mac.Write([]byte(payload))
	sig := hex.EncodeToString(mac.Sum(nil))
	raw := fmt.Sprintf("%d:%d:%s", userID, expiresAt, sig)
	return base64.StdEncoding.EncodeToString([]byte(raw))
}

func resetAuthCacheForTest() {
	authCacheMu.Lock()
	authCache = make(map[string]cachedAuth)
	authCacheMu.Unlock()
}

func TestValidateBearerTokenHMACAndAuthorization(t *testing.T) {
	const secret = "test-chat-secret-key-32bytes-min"
	exp := time.Now().Add(10 * time.Minute).Unix()

	activeUser := &User{
		ID:         42,
		Username:   "alice",
		Extension:  "1001",
		Role:       "user",
		TokenEpoch: 0,
	}
	loader := func(id int) (*User, error) {
		if id == activeUser.ID {
			return activeUser, nil
		}
		return nil, fmt.Errorf("not found")
	}

	t.Run("accepts valid HMAC signature", func(t *testing.T) {
		resetAuthCacheForTest()
		tok := signTestToken(activeUser.ID, exp, 0, secret)
		u, err := validateBearerTokenWithLoader(tok, secret, loader)
		if err != nil {
			t.Fatalf("expected valid token to succeed, got err: %v", err)
		}
		if u.ID != activeUser.ID || u.Extension != "1001" {
			t.Fatalf("unexpected user returned: %+v", u)
		}
	})

	t.Run("rejects wrong secret or tampered signature", func(t *testing.T) {
		resetAuthCacheForTest()
		badTok := signTestToken(activeUser.ID, exp, 0, "wrong-secret-key")
		if _, err := validateBearerTokenWithLoader(badTok, secret, loader); err == nil || !strings.Contains(err.Error(), "invalid signature") {
			t.Fatalf("expected invalid signature error, got: %v", err)
		}
	})

	t.Run("enforces TokenEpoch rotation", func(t *testing.T) {
		resetAuthCacheForTest()
		rotatedUser := &User{
			ID:         43,
			Username:   "bob",
			Extension:  "1002",
			Role:       "user",
			TokenEpoch: 3,
		}
		rotLoader := func(id int) (*User, error) { return rotatedUser, nil }

		staleTok := signTestToken(rotatedUser.ID, exp, 0, secret)
		if _, err := validateBearerTokenWithLoader(staleTok, secret, rotLoader); err == nil || !strings.Contains(err.Error(), "invalid signature") {
			t.Fatalf("expected stale epoch token to fail signature verification, got: %v", err)
		}

		freshTok := signTestToken(rotatedUser.ID, exp, 3, secret)
		u, err := validateBearerTokenWithLoader(freshTok, secret, rotLoader)
		if err != nil || u.ID != rotatedUser.ID {
			t.Fatalf("expected current epoch token to succeed, got u=%+v err=%v", u, err)
		}
	})

	t.Run("blocks fax_user role even with valid signature", func(t *testing.T) {
		resetAuthCacheForTest()
		faxUser := &User{
			ID:        44,
			Username:  "fax1",
			Extension: "2000",
			Role:      "fax_user",
		}
		tok := signTestToken(faxUser.ID, exp, 0, secret)
		if _, err := validateBearerTokenWithLoader(tok, secret, func(int) (*User, error) { return faxUser, nil }); err == nil || !strings.Contains(err.Error(), "no assigned chat extension") {
			t.Fatalf("expected fax_user to be rejected, got: %v", err)
		}
	})

	t.Run("blocks user without extension even with valid signature", func(t *testing.T) {
		resetAuthCacheForTest()
		noExtUser := &User{
			ID:        45,
			Username:  "viewer",
			Extension: "",
			Role:      "user",
		}
		tok := signTestToken(noExtUser.ID, exp, 0, secret)
		if _, err := validateBearerTokenWithLoader(tok, secret, func(int) (*User, error) { return noExtUser, nil }); err == nil || !strings.Contains(err.Error(), "no assigned chat extension") {
			t.Fatalf("expected empty extension user to be rejected, got: %v", err)
		}
	})

	t.Run("rejects expired token before DB lookup", func(t *testing.T) {
		resetAuthCacheForTest()
		expiredTok := signTestToken(activeUser.ID, time.Now().Add(-5*time.Minute).Unix(), 0, secret)
		called := false
		_, err := validateBearerTokenWithLoader(expiredTok, secret, func(int) (*User, error) {
			called = true
			return activeUser, nil
		})
		if err == nil || !strings.Contains(err.Error(), "token expired") {
			t.Fatalf("expected token expired error, got: %v", err)
		}
		if called {
			t.Fatalf("expired token must not trigger DB lookup")
		}
	})
}

// A web chat token (signed with the key derived for "chat-web", MobileAuthService::generateChatToken)
// works on the chat service; a token signed with any other key does not.
func TestWebChatTokenIsAcceptedByTheChatService(t *testing.T) {
	const secret = "test-chat-secret-key-32bytes-min"
	exp := time.Now().Add(10 * time.Minute).Unix()
	user := &User{ID: 43, Username: "bob", Extension: "1002", Role: "user", TokenEpoch: 3}
	loader := func(id int) (*User, error) {
		if id == user.ID {
			return user, nil
		}
		return nil, fmt.Errorf("not found")
	}
	webKey := hex.EncodeToString(hmacSHA256([]byte(secret), "chat-web"))
	resetAuthCacheForTest()
	if u, err := validateBearerTokenWithLoader(signTestToken(user.ID, exp, 3, webKey), secret, loader); err != nil || u.ID != user.ID {
		t.Fatalf("web chat token: %v", err)
	}
	resetAuthCacheForTest()
	if _, err := validateBearerTokenWithLoader(signTestToken(user.ID, exp, 3, "another-key"), secret, loader); err == nil {
		t.Fatal("a token signed with another key must be refused")
	}
	resetAuthCacheForTest()
	if _, err := validateBearerTokenWithLoader(signTestToken(user.ID, exp, 2, webKey), secret, loader); err == nil {
		t.Fatal("a web chat token of an old epoch must be refused")
	}
}
