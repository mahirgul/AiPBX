package main

import (
	"crypto/hmac"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"fmt"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"sync"
	"time"
)

const (
	maxAuthCacheEntries = 4096
	authCacheTTL        = 15 * time.Second
	badAuthCacheTTL     = 5 * time.Second
)

type cachedAuth struct {
	user           *User
	userID         int
	tokenExpiresAt time.Time
	expiresAt      time.Time
}

var (
	authCacheMu       sync.RWMutex
	authCache         = make(map[string]cachedAuth)
	badAuthCache      = make(map[string]time.Time)
	authCacheSweep    sync.Once
	authCacheStopOnce sync.Once
	authCacheStopCh   = make(chan struct{})
)

// sweepAuthCache drops expired entries periodically until stopped on shutdown.
func sweepAuthCache() {
	ticker := time.NewTicker(time.Minute)
	defer ticker.Stop()
	for {
		select {
		case <-authCacheStopCh:
			return
		case now := <-ticker.C:
			authCacheMu.Lock()
			for k, v := range authCache {
				if !now.Before(v.expiresAt) {
					delete(authCache, k)
				}
			}
			for k, exp := range badAuthCache {
				if !now.Before(exp) {
					delete(badAuthCache, k)
				}
			}
			authCacheMu.Unlock()
		}
	}
}

func stopAuthCacheSweep() {
	authCacheStopOnce.Do(func() {
		close(authCacheStopCh)
	})
}

func authCacheKey(token, secretKey string) string {
	mac := hmac.New(sha256.New, []byte(secretKey))
	mac.Write([]byte(token))
	return hex.EncodeToString(mac.Sum(nil))
}

func authCacheExpiry(now time.Time, expiresAt int64) time.Time {
	capUntil := now.Add(authCacheTTL)
	tokenExp := time.Unix(expiresAt, 0)
	if tokenExp.Before(capUntil) {
		return tokenExp
	}
	return capUntil
}

func loadAuthCache(cacheKey string) (*User, bool) {
	u, _, ok := loadAuthCacheFull(cacheKey)
	return u, ok
}

func loadAuthCacheFull(cacheKey string) (*User, time.Time, bool) {
	now := time.Now()
	authCacheMu.RLock()
	c, ok := authCache[cacheKey]
	authCacheMu.RUnlock()
	if !ok {
		return nil, time.Time{}, false
	}
	if now.Before(c.expiresAt) && (c.tokenExpiresAt.IsZero() || now.Before(c.tokenExpiresAt)) {
		return c.user, c.tokenExpiresAt, true
	}
	authCacheMu.Lock()
	delete(authCache, cacheKey)
	authCacheMu.Unlock()
	return nil, time.Time{}, false
}

func storeAuthCache(cacheKey string, entry cachedAuth) {
	if entry.userID == 0 && entry.user != nil {
		entry.userID = entry.user.ID
	}
	now := time.Now()
	authCacheMu.Lock()
	defer authCacheMu.Unlock()
	if len(authCache) >= maxAuthCacheEntries {
		for k, v := range authCache {
			if !now.Before(v.expiresAt) {
				delete(authCache, k)
			}
		}
		// If still full after purging expired entries, drop one entry to stay bounded.
		if len(authCache) >= maxAuthCacheEntries {
			for k := range authCache {
				delete(authCache, k)
				break
			}
		}
	}
	authCache[cacheKey] = entry
}

// EvictAuthCacheUser immediately invalidates every cached Bearer token belonging to userID.
func EvictAuthCacheUser(userID int) {
	if userID <= 0 {
		return
	}
	authCacheMu.Lock()
	for k, v := range authCache {
		if v.userID == userID || (v.user != nil && v.user.ID == userID) {
			delete(authCache, k)
		}
	}
	authCacheMu.Unlock()
}

func isNegativeCached(cacheKey string) bool {
	now := time.Now()
	authCacheMu.RLock()
	exp, ok := badAuthCache[cacheKey]
	authCacheMu.RUnlock()
	if !ok {
		return false
	}
	if now.Before(exp) {
		return true
	}
	authCacheMu.Lock()
	delete(badAuthCache, cacheKey)
	authCacheMu.Unlock()
	return false
}

func storeNegativeCache(cacheKey string) {
	now := time.Now()
	authCacheMu.Lock()
	defer authCacheMu.Unlock()
	if len(badAuthCache) >= maxAuthCacheEntries {
		for k, exp := range badAuthCache {
			if !now.Before(exp) {
				delete(badAuthCache, k)
			}
		}
		if len(badAuthCache) >= maxAuthCacheEntries {
			for k := range badAuthCache {
				delete(badAuthCache, k)
				break
			}
		}
	}
	badAuthCache[cacheKey] = now.Add(badAuthCacheTTL)
}

func containsControlOrSpace(s string) bool {
	for i := 0; i < len(s); i++ {
		c := s[i]
		if c <= 0x20 || c == 0x7f {
			return true
		}
	}
	return false
}

// isReadOnlyUser reports whether a chat user holds the viewer-only role and
// must be blocked from mutating chat state.
func isReadOnlyUser(u *User) bool {
	return u != nil && u.Role == "read_only_admin"
}

// tokenSignatureOK accepts a mobile token (signed with the secret) and a web chat token, signed
// with the key the portal derives for "chat-web" (MobileAuthService::chatWebSecret()). The
// portal's mobile API only accepts the first kind, so a web chat token cannot be renewed into a
// 30-day mobile token or read the SIP password.
func tokenSignatureOK(sig, payload, secretKey string) bool {
	if hmac.Equal([]byte(sig), []byte(hex.EncodeToString(hmacSHA256([]byte(secretKey), payload)))) {
		return true
	}
	webKey := hex.EncodeToString(hmacSHA256([]byte(secretKey), "chat-web"))
	return hmac.Equal([]byte(sig), []byte(hex.EncodeToString(hmacSHA256([]byte(webKey), payload))))
}

func ValidateBearerToken(tokenStr string, secretKey string) (*User, error) {
	u, _, err := validateBearerTokenWithExpiryLoader(tokenStr, secretKey, GetUserByID)
	return u, err
}

func validateBearerTokenWithExpiry(tokenStr string, secretKey string) (*User, time.Time, error) {
	return validateBearerTokenWithExpiryLoader(tokenStr, secretKey, GetUserByID)
}

func validateBearerTokenWithLoader(tokenStr string, secretKey string, lookupUser func(int) (*User, error)) (*User, error) {
	u, _, err := validateBearerTokenWithExpiryLoader(tokenStr, secretKey, lookupUser)
	return u, err
}

func validateBearerTokenWithExpiryLoader(tokenStr string, secretKey string, lookupUser func(int) (*User, error)) (*User, time.Time, error) {
	tokenStr = strings.Trim(tokenStr, " ")
	if tokenStr == "" || len(tokenStr) > 256 {
		return nil, time.Time{}, fmt.Errorf("empty or oversized token")
	}

	if strings.Contains(tokenStr, "%") {
		if unescaped, err := url.PathUnescape(tokenStr); err == nil && unescaped != "" {
			tokenStr = unescaped
		}
	}
	// Reject embedded/trailing \r, \n, spaces, or control characters before base64 decoding
	// so attackers cannot generate thousands of equivalent tokens to thrash authCache.
	if containsControlOrSpace(tokenStr) {
		return nil, time.Time{}, fmt.Errorf("invalid token characters")
	}

	authCacheSweep.Do(func() { goSafe("sweepAuthCache", sweepAuthCache) })

	decodedBytes, err := base64.StdEncoding.DecodeString(tokenStr)
	if err != nil {
		return nil, time.Time{}, fmt.Errorf("invalid base64 encoding")
	}

	parts := strings.Split(string(decodedBytes), ":")
	if len(parts) != 3 && len(parts) != 4 {
		return nil, time.Time{}, fmt.Errorf("invalid token format")
	}

	userIDStr := parts[0]
	expiresAtStr := parts[1]
	var claimedEpochStr string
	var sig string
	hasEmbeddedEpoch := len(parts) == 4
	if hasEmbeddedEpoch {
		claimedEpochStr = parts[2]
		sig = parts[3]
	} else {
		sig = parts[2]
	}

	if len(sig) != sha256.Size*2 {
		return nil, time.Time{}, fmt.Errorf("invalid signature format")
	}
	if _, err := hex.DecodeString(sig); err != nil {
		return nil, time.Time{}, fmt.Errorf("invalid signature encoding")
	}

	expiresAt, err := strconv.ParseInt(expiresAtStr, 10, 64)
	if err != nil {
		return nil, time.Time{}, fmt.Errorf("invalid expiration timestamp")
	}
	tokenExp := time.Unix(expiresAt, 0)

	if time.Now().Unix() > expiresAt {
		return nil, time.Time{}, fmt.Errorf("token expired")
	}

	userID, err := strconv.Atoi(userIDStr)
	if err != nil || userID <= 0 || strconv.Itoa(userID) != userIDStr {
		return nil, time.Time{}, fmt.Errorf("invalid user id")
	}

	var claimedEpoch int64
	if hasEmbeddedEpoch {
		claimedEpoch, err = strconv.ParseInt(claimedEpochStr, 10, 64)
		if err != nil || claimedEpoch < 0 || strconv.FormatInt(claimedEpoch, 10) != claimedEpochStr {
			return nil, time.Time{}, fmt.Errorf("invalid token epoch")
		}
		// Verify HMAC strictly BEFORE touching MariaDB on v2 tokens with embedded epoch.
		payload := userIDStr + ":" + expiresAtStr
		if claimedEpoch > 0 {
			payload += ":" + claimedEpochStr
		}
		if !tokenSignatureOK(sig, payload, secretKey) {
			return nil, time.Time{}, fmt.Errorf("invalid signature")
		}
	}

	// Canonical cache key (invariant to base64 padding/escaping variants).
	canon := userIDStr + ":" + expiresAtStr + ":" + sig
	if hasEmbeddedEpoch {
		canon = userIDStr + ":" + expiresAtStr + ":" + claimedEpochStr + ":" + sig
	}
	cacheKey := authCacheKey(canon, secretKey)

	if user, cachedExp, ok := loadAuthCacheFull(cacheKey); ok {
		if cachedExp.IsZero() {
			cachedExp = tokenExp
		}
		return user, cachedExp, nil
	}
	if !hasEmbeddedEpoch && isNegativeCached(cacheKey) {
		return nil, time.Time{}, fmt.Errorf("invalid signature")
	}

	user, err := lookupUser(userID)
	if err != nil || user == nil {
		return nil, time.Time{}, fmt.Errorf("user not found or inactive: %w", err)
	}

	if hasEmbeddedEpoch {
		if user.TokenEpoch != claimedEpoch {
			return nil, time.Time{}, fmt.Errorf("invalid signature")
		}
	} else {
		// Legacy 3-part token matching mobileTokenPayload() in PHP: "id:exp"
		// while token_epoch is 0, otherwise "id:exp:epoch".
		payload := userIDStr + ":" + expiresAtStr
		if user.TokenEpoch > 0 {
			payload += ":" + strconv.FormatInt(user.TokenEpoch, 10)
		}
		if !tokenSignatureOK(sig, payload, secretKey) {
			storeNegativeCache(cacheKey)
			return nil, time.Time{}, fmt.Errorf("invalid signature")
		}
	}

	if user.Extension == "" || user.Role == "fax_user" {
		return nil, time.Time{}, fmt.Errorf("user has no assigned chat extension")
	}

	storeAuthCache(cacheKey, cachedAuth{
		user:           user,
		userID:         user.ID,
		tokenExpiresAt: tokenExp,
		expiresAt:      authCacheExpiry(time.Now(), expiresAt),
	})

	return user, tokenExp, nil
}

func ExtractToken(r *http.Request) string {
	// 1. Authorization header: Bearer <token>
	authHeader := r.Header.Get("Authorization")
	if authHeader != "" {
		parts := strings.Fields(authHeader)
		if len(parts) == 2 && strings.EqualFold(parts[0], "Bearer") {
			tok := parts[1]
			if strings.Contains(tok, "%") {
				if unescaped, err := url.PathUnescape(tok); err == nil {
					return unescaped
				}
			}
			return tok
		}
	}

	// 2. Query param ?token=... (ONLY for WebSocket /ws or /media/ requests, CH-10)
	path := r.URL.Path
	if strings.HasSuffix(path, "/ws") || strings.Contains(path, "/media/") {
		if qToken := r.URL.Query().Get("token"); qToken != "" {
			if strings.Contains(qToken, " ") {
				qToken = strings.ReplaceAll(qToken, " ", "+")
			}
			return qToken
		}
	}

	// 3. Cookie: ONLY for /media/ (<img> tags cannot send a header).
	if !strings.Contains(path, "/media/") {
		return ""
	}
	if cookie, err := r.Cookie("chat_token"); err == nil && cookie.Value != "" {
		val := cookie.Value
		if strings.Contains(val, "%") {
			if unescaped, err := url.PathUnescape(val); err == nil {
				return unescaped
			}
		}
		return val
	}

	return ""
}
