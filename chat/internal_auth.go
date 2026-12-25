package main

import (
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"log"
	"net"
	"net/http"
	"net/netip"
	"runtime/debug"
	"strings"
)

// Leaf internal authentication, crypto, and panic-recovery primitives.
// Zero dependency on feature handlers, DB, storage, or WebSocket state.

var internalProxyHeaders = []string{
	"X-Forwarded-For",
	"X-Forwarded-Host",
	"X-Forwarded-Server",
	"X-Forwarded-Proto",
	"X-Real-IP",
	"Forwarded",
	"Via",
}

func hmacSHA256(key []byte, data string) []byte {
	m := hmac.New(sha256.New, key)
	m.Write([]byte(data))
	return m.Sum(nil)
}

func internalToken(secret string) string {
	return hex.EncodeToString(hmacSHA256([]byte(secret), "chat-internal:storage"))
}

func internalTokenForScope(secret, scope string) string {
	return hex.EncodeToString(hmacSHA256([]byte(secret), "chat-internal:"+scope))
}

func internalDispatchToken(secret string) string {
	return hex.EncodeToString(hmacSHA256([]byte(secret), "internal:asterisk-dispatch"))
}

// localInternalRequest reports whether r arrived directly over local loopback
// with none of the standard reverse-proxy forwarding headers present.
func localInternalRequest(r *http.Request) bool {
	if r == nil {
		return false
	}
	for _, h := range internalProxyHeaders {
		if strings.TrimSpace(r.Header.Get(h)) != "" {
			return false
		}
	}
	host, _, err := net.SplitHostPort(strings.TrimSpace(r.RemoteAddr))
	if err != nil {
		return false
	}
	addr, err := netip.ParseAddr(host)
	if err != nil {
		return false
	}
	return addr.Unmap().IsLoopback()
}

// internalRequestAllowedForScope verifies strict loopback origin and either a
// scope-bound HMAC token or the shared legacy internal token.
func (s *Server) internalRequestAllowedForScope(r *http.Request, scope string) bool {
	if !localInternalRequest(r) || s == nil || s.cfg == nil || s.cfg.SecretKey == "" {
		return false
	}
	tok := r.Header.Get("X-AiPBX-Internal")
	if tok == "" {
		return false
	}
	if scope != "" && hmac.Equal([]byte(tok), []byte(internalTokenForScope(s.cfg.SecretKey, scope))) {
		return true
	}
	return hmac.Equal([]byte(tok), []byte(internalToken(s.cfg.SecretKey)))
}

// internalRequestAllowed verifies strict loopback origin and the internal HMAC token.
func (s *Server) internalRequestAllowed(r *http.Request) bool {
	return s.internalRequestAllowedForScope(r, "")
}

// goSafe runs fn in a goroutine with panic recovery so an unexpected error in
// a background task never brings down Chat, WebSockets, Storage, and LDAP.
func goSafe(name string, fn func()) {
	go func() {
		defer func() {
			if rec := recover(); rec != nil {
				log.Printf("[PANIC] recovered in %s: %v\n%s", name, rec, string(debug.Stack()))
			}
		}()
		fn()
	}()
}
