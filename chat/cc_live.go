package main

import (
	"crypto/hmac"
	"encoding/hex"
	"net/http"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/gorilla/websocket"
)

const ccLiveProtocol = "aipbx-cc-live"
const ccLiveMaxPerUser = 8

type ccLiveState struct {
	Live          bool   `json:"live"`
	Revision      uint64 `json:"revision"`
	AgentRevision uint64 `json:"agent_revision"`
}

// The feed carries invalidations only. PHP still authorizes and filters all PBX data.
type ccLive struct {
	mu            sync.Mutex
	alive         time.Time
	revision      uint64
	agentRevision uint64
	watchers      map[chan struct{}]struct{}
	perUser       map[uint64]int
	userConns     map[uint64]map[*websocket.Conn]struct{}
}

func newCcLive() *ccLive {
	return &ccLive{
		watchers:  make(map[chan struct{}]struct{}),
		perUser:   make(map[uint64]int),
		userConns: make(map[uint64]map[*websocket.Conn]struct{}),
	}
}

func (c *ccLive) revokeUser(userID uint64) {
	if c == nil || userID == 0 {
		return
	}
	c.mu.Lock()
	var conns []*websocket.Conn
	for conn := range c.userConns[userID] {
		conns = append(conns, conn)
	}
	c.mu.Unlock()
	for _, conn := range conns {
		_ = conn.Close()
	}
}

func (c *ccLive) snapshot() ccLiveState {
	c.mu.Lock()
	defer c.mu.Unlock()
	return ccLiveState{Live: time.Now().Before(c.alive), Revision: c.revision, AgentRevision: c.agentRevision}
}

func (c *ccLive) signal(event string) {
	c.mu.Lock()
	defer c.mu.Unlock()
	now := time.Now()
	wasLive := now.Before(c.alive)
	if event == "down" {
		c.alive = time.Time{}
	} else if event == "agent-edit" {
		if !wasLive {
			return
		}
		c.agentRevision++
		c.revision++
	} else {
		c.alive = now.Add(12 * time.Second)
		if event == "agent-change" || !wasLive {
			c.agentRevision++
		}
		if event == "change" || event == "agent-change" || !wasLive {
			c.revision++
		}
	}
	if event != "change" && event != "agent-change" && event != "agent-edit" && wasLive == now.Before(c.alive) {
		return
	}
	for watcher := range c.watchers {
		select {
		case watcher <- struct{}{}:
		default:
		}
	}
}

func (s *Server) handleCcLiveSignal(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost || !s.internalRequestAllowedForScope(r, "cc-live") {
		http.Error(w, "Forbidden", http.StatusForbidden)
		return
	}
	event := r.Header.Get("X-AiPBX-CC-Event")
	if event != "ready" && event != "change" && event != "agent-change" && event != "agent-edit" && event != "down" {
		http.Error(w, "Invalid event", http.StatusBadRequest)
		return
	}
	s.ccLive.signal(event)
	w.WriteHeader(http.StatusNoContent)
}

func ccLiveTicket(protocols []string, secret string, now time.Time) (uint64, time.Time, bool) {
	if len(protocols) != 2 || protocols[0] != ccLiveProtocol || len(protocols[1]) > 110 || len(secret) < 32 {
		return 0, time.Time{}, false
	}
	user, rest, ok := strings.Cut(protocols[1], ".")
	exp, signature, complete := strings.Cut(rest, ".")
	userID, idErr := strconv.ParseUint(user, 10, 64)
	unix, expErr := strconv.ParseInt(exp, 10, 64)
	expires := time.Unix(unix, 0)
	if !ok || !complete || idErr != nil || userID == 0 || expErr != nil || !expires.After(now) || expires.After(now.Add(11*time.Minute)) {
		return 0, time.Time{}, false
	}
	mac := hex.EncodeToString(hmacSHA256([]byte(secret), "cc-live:"+user+"."+exp))
	return userID, expires, hmac.Equal([]byte(signature), []byte(mac))
}

func (s *Server) handleCcLiveWS(w http.ResponseWriter, r *http.Request, protocols []string) {
	userID, expires, ok := ccLiveTicket(protocols, s.cfg.SecretKey, time.Now())
	if !ok {
		http.Error(w, "Unauthorized", http.StatusUnauthorized)
		return
	}
	changed := make(chan struct{}, 1)
	s.ccLive.mu.Lock()
	if len(s.ccLive.watchers) >= 2048 {
		s.ccLive.mu.Unlock()
		http.Error(w, "Unavailable", http.StatusServiceUnavailable)
		return
	}
	if s.ccLive.perUser[userID] >= ccLiveMaxPerUser {
		s.ccLive.mu.Unlock()
		http.Error(w, "Too many connections", http.StatusTooManyRequests)
		return
	}
	s.ccLive.watchers[changed] = struct{}{}
	s.ccLive.perUser[userID]++
	s.ccLive.mu.Unlock()
	defer func() {
		s.ccLive.mu.Lock()
		delete(s.ccLive.watchers, changed)
		s.ccLive.perUser[userID]--
		if s.ccLive.perUser[userID] == 0 {
			delete(s.ccLive.perUser, userID)
		}
		s.ccLive.mu.Unlock()
	}()

	ccUpgrader := s.wsUpgrader()
	ccUpgrader.Subprotocols = []string{ccLiveProtocol}
	conn, err := ccUpgrader.Upgrade(w, r, nil)
	if err != nil {
		return
	}
	s.ccLive.mu.Lock()
	if s.ccLive.userConns[userID] == nil {
		s.ccLive.userConns[userID] = make(map[*websocket.Conn]struct{})
	}
	s.ccLive.userConns[userID][conn] = struct{}{}
	s.ccLive.mu.Unlock()
	defer func() {
		s.ccLive.mu.Lock()
		delete(s.ccLive.userConns[userID], conn)
		if len(s.ccLive.userConns[userID]) == 0 {
			delete(s.ccLive.userConns, userID)
		}
		s.ccLive.mu.Unlock()
		conn.Close()
	}()
	conn.SetReadLimit(256)
	_ = conn.SetReadDeadline(expires)
	closed := make(chan struct{})
	goSafe("ccLiveRead", func() {
		defer close(closed)
		// The browser never sends application messages.
		_, _, _ = conn.ReadMessage()
	})

	tick := time.NewTicker(3 * time.Second)
	defer tick.Stop()
	var lastSent ccLiveState
	hasSent := false
	for {
		if !time.Now().Before(expires) {
			return
		}
		snap := s.ccLive.snapshot()
		_ = conn.SetWriteDeadline(time.Now().Add(2 * time.Second))
		if !hasSent || snap != lastSent {
			if conn.WriteJSON(snap) != nil {
				return
			}
			lastSent = snap
			hasSent = true
		} else if conn.WriteMessage(websocket.PingMessage, nil) != nil {
			return
		}
		select {
		case <-changed:
		case <-tick.C:
		case <-closed:
			return
		}
	}
}

func (s *Server) tryCcLiveWS(w http.ResponseWriter, r *http.Request) bool {
	protocols := websocket.Subprotocols(r)
	if len(protocols) == 0 || protocols[0] != ccLiveProtocol {
		return false
	}
	s.handleCcLiveWS(w, r, protocols)
	return true
}
