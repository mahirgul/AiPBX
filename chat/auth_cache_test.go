package main

import (
	"encoding/base64"
	"strings"
	"testing"
	"time"
)

func TestCachedTokenCannotOutliveItsSignedExpiry(t *testing.T) {
	token := base64.StdEncoding.EncodeToString([]byte("1:1:" + strings.Repeat("a", 64)))
	key := authCacheKey(token, "test-secret")
	storeAuthCache(key, cachedAuth{user: &User{ID: 1}, expiresAt: time.Now().Add(time.Minute)})
	t.Cleanup(func() { authCacheMu.Lock(); delete(authCache, key); authCacheMu.Unlock() })
	if user, err := ValidateBearerToken(token, "test-secret"); err == nil || user != nil {
		t.Fatal("expired token accepted from cache")
	}
}

func TestExpiredAuthCacheEntryIsEvicted(t *testing.T) {
	const token = "expired-cache-test"
	key := authCacheKey(token, "test-secret")
	storeAuthCache(key, cachedAuth{user: &User{ID: 1}, expiresAt: time.Now().Add(-time.Second)})
	if _, ok := loadAuthCache(key); ok {
		t.Fatal("expired entry returned")
	}
	authCacheMu.RLock()
	_, remains := authCache[key]
	authCacheMu.RUnlock()
	if remains {
		t.Fatal("expired entry was not evicted")
	}
}

func TestAuthCacheKeyRotatesWithSecretAndHidesRawToken(t *testing.T) {
	token := base64.StdEncoding.EncodeToString([]byte("1:1999999999:" + strings.Repeat("b", 64)))
	k1 := authCacheKey(token, "secret-v1")
	k2 := authCacheKey(token, "secret-v2")
	if k1 == k2 {
		t.Fatal("authCacheKey did not change when secret rotated")
	}
	if strings.Contains(k1, token) || k1 == token {
		t.Fatal("raw token leaked into authCacheKey")
	}
	storeAuthCache(k1, cachedAuth{user: &User{ID: 1, Extension: "1001"}, expiresAt: time.Now().Add(time.Minute)})
	t.Cleanup(func() { authCacheMu.Lock(); delete(authCache, k1); authCacheMu.Unlock() })
	if _, ok := loadAuthCache(k2); ok {
		t.Fatal("cache entry under old secret matched rotated secret")
	}
}

func TestAuthCacheExpiryIsCappedToTokenExpiry(t *testing.T) {
	now := time.Unix(1700000000, 0)
	shortCap := authCacheExpiry(now, now.Unix()+15)
	if !shortCap.Equal(time.Unix(now.Unix()+15, 0)) {
		t.Fatalf("short-lived token cap = %v, want %v", shortCap, time.Unix(now.Unix()+15, 0))
	}
	longCap := authCacheExpiry(now, now.Unix()+3600)
	if !longCap.Equal(now.Add(60 * time.Second)) {
		t.Fatalf("long-lived token cap = %v, want %v", longCap, now.Add(60*time.Second))
	}
}
