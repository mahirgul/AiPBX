package main

import (
	"crypto/hmac"
	"encoding/hex"
	"encoding/json"
	"net/http"
	"net/url"
	"os"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/gorilla/websocket"
)

const browserNoticesProtocol = "aipbx-browser-notices"

type browserNoticeMessage struct {
	Event  string `json:"event"`
	CallID string `json:"call_id,omitempty"`
}

type browserNoticeMarkers struct {
	Voicemail int64 `json:"last_voicemail"`
	Missed    int64 `json:"last_missed"`
}

func (m browserNoticeMarkers) latest() int64 {
	return max(m.Voicemail, m.Missed)
}

type browserNoticeFeed struct {
	mu          sync.Mutex
	watchers    map[string]map[chan browserNoticeMessage]struct{}
	latest      map[string]browserNoticeMarkers
	userConns   map[int]map[*websocket.Conn]struct{}
	pollLimiter map[string]*tokenBucket
	total       int
}

func newBrowserNoticeFeed() *browserNoticeFeed {
	return &browserNoticeFeed{
		watchers:    make(map[string]map[chan browserNoticeMessage]struct{}),
		latest:      make(map[string]browserNoticeMarkers),
		userConns:   make(map[int]map[*websocket.Conn]struct{}),
		pollLimiter: make(map[string]*tokenBucket),
	}
}

func (f *browserNoticeFeed) allowPoll(ext string, now time.Time) bool {
	f.mu.Lock()
	if f.pollLimiter == nil {
		f.pollLimiter = make(map[string]*tokenBucket)
	}
	b := f.pollLimiter[ext]
	if b == nil {
		if len(f.pollLimiter) >= 2048 {
			for k := range f.pollLimiter {
				delete(f.pollLimiter, k)
				break
			}
		}
		b = newTokenBucket(0.5, 15) // 30 polls/min steady, burst 15
		f.pollLimiter[ext] = b
	}
	f.mu.Unlock()
	return b.allow(now)
}

func (f *browserNoticeFeed) revokeUser(userID int) {
	if f == nil || userID <= 0 {
		return
	}
	f.mu.Lock()
	var conns []*websocket.Conn
	for conn := range f.userConns[userID] {
		conns = append(conns, conn)
	}
	f.mu.Unlock()
	for _, conn := range conns {
		_ = conn.Close()
	}
}

func (f *browserNoticeFeed) subscribe(extension string) (chan browserNoticeMessage, bool) {
	f.mu.Lock()
	defer f.mu.Unlock()
	if f.total >= 2048 || len(f.watchers[extension]) >= 8 {
		return nil, false
	}
	if f.watchers[extension] == nil {
		f.watchers[extension] = make(map[chan browserNoticeMessage]struct{})
	}
	listener := make(chan browserNoticeMessage, 16)
	f.watchers[extension][listener] = struct{}{}
	f.total++
	return listener, true
}

func (f *browserNoticeFeed) unsubscribe(extension string, listener chan browserNoticeMessage) {
	f.mu.Lock()
	defer f.mu.Unlock()
	if _, ok := f.watchers[extension][listener]; !ok {
		return
	}
	delete(f.watchers[extension], listener)
	if len(f.watchers[extension]) == 0 {
		delete(f.watchers, extension)
	}
	if f.total > 0 {
		f.total--
	}
}

func (f *browserNoticeFeed) publish(extension string, message browserNoticeMessage) {
	f.mu.Lock()
	defer f.mu.Unlock()
	if message.Event == "voicemail" || message.Event == "missed-call" {
		f.record(extension, message.Event, time.Now())
	}
	for listener := range f.watchers[extension] {
		select {
		case listener <- message:
		default:
		}
	}
}

// The caller holds f.mu. Keep the latest completed event of each kind.
func (f *browserNoticeFeed) record(extension, event string, now time.Time) {
	current := f.latest[extension]
	if current.latest() == 0 && len(f.latest) >= 2048 {
		threshold := now.Add(-10 * time.Minute).UnixMilli()
		oldestExtension, oldest := "", int64(0)
		for ext, marker := range f.latest {
			stamp := marker.latest()
			if stamp < threshold {
				delete(f.latest, ext)
			} else if oldestExtension == "" || stamp < oldest {
				oldestExtension, oldest = ext, stamp
			}
		}
		if len(f.latest) >= 2048 {
			delete(f.latest, oldestExtension)
		}
	}
	stamp := now.UnixMilli()
	if event == "voicemail" {
		current.Voicemail = max(stamp, current.Voicemail+1)
	} else {
		current.Missed = max(stamp, current.Missed+1)
	}
	f.latest[extension] = current
}

func (s *Server) handleInternalBrowserCallNotices(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost || !s.internalRequestAllowedForScope(r, "browser-notices") {
		http.Error(w, "Forbidden", http.StatusForbidden)
		return
	}
	var notices []struct {
		Extension string `json:"extension"`
		browserNoticeMessage
	}
	if err := json.NewDecoder(http.MaxBytesReader(w, r.Body, 24*1024)).Decode(&notices); err != nil ||
		len(notices) == 0 || len(notices) > 128 {
		http.Error(w, "Invalid call notices", http.StatusBadRequest)
		return
	}
	for _, notice := range notices {
		_, hexErr := hex.DecodeString(notice.CallID)
		if len(notice.Extension) < 2 || len(notice.Extension) > 8 || strings.Trim(notice.Extension, "0123456789") != "" ||
			len(notice.CallID) != 64 || hexErr != nil ||
			(notice.Event != "call-ringing" && notice.Event != "call-ring-ended" && notice.Event != "missed-call") {
			http.Error(w, "Invalid call notice", http.StatusBadRequest)
			return
		}
	}
	for _, notice := range notices {
		s.browserNotices.publish(notice.Extension, notice.browserNoticeMessage)
	}
	w.WriteHeader(http.StatusNoContent)
}

type browserNoticeClaims struct {
	userID    int
	extension string
	epoch     int64
	expires   time.Time
}

func parseBrowserNoticeTicket(ticket, secret string, now time.Time) (browserNoticeClaims, bool) {
	if len(ticket) > 140 || len(secret) < 32 {
		return browserNoticeClaims{}, false
	}
	parts := strings.Split(ticket, ".")
	if len(parts) != 5 || len(parts[1]) < 2 || len(parts[1]) > 8 ||
		strings.Trim(parts[1], "0123456789") != "" {
		return browserNoticeClaims{}, false
	}
	id, idErr := strconv.Atoi(parts[0])
	epoch, epochErr := strconv.ParseInt(parts[2], 10, 64)
	exp, expErr := strconv.ParseInt(parts[3], 10, 64)
	expires := time.Unix(exp, 0)
	if idErr != nil || epochErr != nil || expErr != nil || id <= 0 || epoch < 0 ||
		!expires.After(now) || expires.After(now.Add(6*time.Minute)) {
		return browserNoticeClaims{}, false
	}
	signature := hex.EncodeToString(hmacSHA256([]byte(secret), "browser-notices:"+strings.Join(parts[:4], ".")))
	if !hmac.Equal([]byte(parts[4]), []byte(signature)) {
		return browserNoticeClaims{}, false
	}
	return browserNoticeClaims{id, parts[1], epoch, expires}, true
}

func browserNoticeOrigin(r *http.Request) bool {
	raw := strings.TrimSpace(r.Header.Get("Origin"))
	if raw == "" || strings.ContainsAny(raw, "\r\n") {
		return false
	}
	origin, err := url.Parse(raw)
	if err != nil || origin.Host == "" || origin.User != nil ||
		(origin.Path != "" && origin.Path != "/") || origin.RawQuery != "" || origin.Fragment != "" {
		return false
	}
	if origin.Scheme != "chrome-extension" && origin.Scheme != "moz-extension" {
		return false
	}
	if allow := strings.TrimSpace(os.Getenv("AIPBX_EXTENSION_ORIGINS")); allow != "" {
		for _, entry := range strings.Split(allow, ",") {
			if strings.EqualFold(strings.TrimSpace(entry), raw) {
				return true
			}
		}
		return false
	}
	return true
}

func (s *Server) browserNoticeUser(ticket string) (browserNoticeClaims, bool) {
	claim, valid := parseBrowserNoticeTicket(ticket, s.cfg.SecretKey, time.Now())
	if !valid {
		return browserNoticeClaims{}, false
	}
	user, err := GetUserByID(claim.userID)
	if err != nil || user.Extension != claim.extension || user.TokenEpoch != claim.epoch {
		return browserNoticeClaims{}, false
	}
	return claim, true
}

// Firefox event pages may sleep between alarms. Return the last notification
// marker so they can catch up without asking PHP for each poll.
func (s *Server) handleBrowserNoticePoll(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		http.Error(w, "Method not allowed", http.StatusMethodNotAllowed)
		return
	}
	w.Header().Set("Cache-Control", "no-store")
	ticket, ok := strings.CutPrefix(r.Header.Get("Authorization"), "Bearer ")
	if !ok {
		http.Error(w, "Unauthorized", http.StatusUnauthorized)
		return
	}
	claim, valid := s.browserNoticeUser(ticket)
	if !valid {
		http.Error(w, "Unauthorized", http.StatusUnauthorized)
		return
	}
	if !s.browserNotices.allowPoll(claim.extension, time.Now()) {
		http.Error(w, "Too many requests", http.StatusTooManyRequests)
		return
	}
	s.browserNotices.mu.Lock()
	markers := s.browserNotices.latest[claim.extension]
	s.browserNotices.mu.Unlock()
	cutoff := time.Now().Add(-10 * time.Minute).UnixMilli()
	if markers.Voicemail < cutoff {
		markers.Voicemail = 0
	}
	if markers.Missed < cutoff {
		markers.Missed = 0
	}
	writeJSON(w, http.StatusOK, markers)
}

func (s *Server) tryBrowserNoticesWS(w http.ResponseWriter, r *http.Request) bool {
	protocols := websocket.Subprotocols(r)
	if len(protocols) == 0 || protocols[0] != browserNoticesProtocol {
		return false
	}
	if len(protocols) != 2 || !browserNoticeOrigin(r) {
		http.Error(w, "Unauthorized", http.StatusUnauthorized)
		return true
	}
	claim, valid := s.browserNoticeUser(protocols[1])
	if !valid {
		http.Error(w, "Unauthorized", http.StatusUnauthorized)
		return true
	}
	listener, ok := s.browserNotices.subscribe(claim.extension)
	if !ok {
		http.Error(w, "Unavailable", http.StatusServiceUnavailable)
		return true
	}
	defer s.browserNotices.unsubscribe(claim.extension, listener)

	browserUpgrader := upgrader
	browserUpgrader.CheckOrigin = browserNoticeOrigin
	browserUpgrader.Subprotocols = []string{browserNoticesProtocol}
	conn, err := browserUpgrader.Upgrade(w, r, nil)
	if err != nil {
		return true
	}
	s.browserNotices.mu.Lock()
	if s.browserNotices.userConns[claim.userID] == nil {
		s.browserNotices.userConns[claim.userID] = make(map[*websocket.Conn]struct{})
	}
	s.browserNotices.userConns[claim.userID][conn] = struct{}{}
	s.browserNotices.mu.Unlock()
	defer func() {
		s.browserNotices.mu.Lock()
		delete(s.browserNotices.userConns[claim.userID], conn)
		if len(s.browserNotices.userConns[claim.userID]) == 0 {
			delete(s.browserNotices.userConns, claim.userID)
		}
		s.browserNotices.mu.Unlock()
		conn.Close()
	}()
	conn.SetReadLimit(64)
	_ = conn.SetReadDeadline(claim.expires)
	closed := make(chan struct{})
	goSafe("browserNoticesRead", func() {
		defer close(closed)
		// This is a receive-only subscription.
		_, _, _ = conn.ReadMessage()
	})
	send := func(event browserNoticeMessage) error {
		_ = conn.SetWriteDeadline(time.Now().Add(2 * time.Second))
		return conn.WriteJSON(event)
	}
	if send(browserNoticeMessage{Event: "ready"}) != nil {
		return true
	}
	heartbeat := time.NewTicker(20 * time.Second)
	defer heartbeat.Stop()
	for {
		select {
		case <-closed:
			return true
		case <-heartbeat.C:
			if send(browserNoticeMessage{Event: "ready"}) != nil {
				return true
			}
		case event := <-listener:
			if !time.Now().Before(claim.expires) || send(event) != nil {
				return true
			}
		}
	}
}
