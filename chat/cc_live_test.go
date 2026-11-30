package main

import (
	"encoding/hex"
	"net/http"
	"net/http/httptest"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/gorilla/websocket"
)

func TestCcLiveSignalAndReconnectState(t *testing.T) {
	secret := strings.Repeat("x", 32)
	s := NewServer(&Config{SecretKey: secret}, NewHub())
	api := httptest.NewServer(http.HandlerFunc(s.HandleWS))
	defer api.Close()
	url := "ws" + strings.TrimPrefix(api.URL, "http")
	claim := "1." + strconv.FormatInt(time.Now().Add(5*time.Minute).Unix(), 10)
	ticket := claim + "." + hex.EncodeToString(hmacSHA256([]byte(secret), "cc-live:"+claim))
	dialer := websocket.Dialer{Subprotocols: []string{ccLiveProtocol, claim + ".wrong"}}
	if _, response, err := dialer.Dial(url, nil); err == nil || response == nil || response.StatusCode != 401 {
		t.Fatal("invalid ticket was accepted")
	}
	dialer.Subprotocols[1] = ticket
	conn, _, err := dialer.Dial(url, nil)
	if err != nil {
		t.Fatal(err)
	}
	defer conn.Close()
	if conn.Subprotocol() != ccLiveProtocol {
		t.Fatal("incorrect WebSocket protocol")
	}
	_ = conn.SetReadDeadline(time.Now().Add(2 * time.Second))

	read := func() ccLiveState {
		t.Helper()
		var state ccLiveState
		if err := conn.ReadJSON(&state); err != nil {
			t.Fatal(err)
		}
		return state
	}
	signal := func(event string, forwarded bool) int {
		req := httptest.NewRequest(http.MethodPost, "/api/internal/cc-live", nil)
		req.RemoteAddr = "127.0.0.1:12345"
		req.Header.Set("X-AiPBX-Internal", internalToken(secret))
		req.Header.Set("X-AiPBX-CC-Event", event)
		if forwarded {
			req.Header.Set("X-Forwarded-For", "127.0.0.1")
		}
		res := httptest.NewRecorder()
		s.handleCcLiveSignal(res, req)
		return res.Code
	}
	if read().Live || signal("change", true) != 403 {
		t.Fatal("unavailable or proxied signal was treated as live")
	}
	if signal("ready", false) != 204 || read() != (ccLiveState{Live: true, Revision: 1, AgentRevision: 1}) {
		t.Fatal("AMI availability was not delivered")
	}
	if signal("change", false) != 204 || read() != (ccLiveState{Live: true, Revision: 2, AgentRevision: 1}) {
		t.Fatal("change was not delivered")
	}
	if signal("agent-change", false) != 204 || read() != (ccLiveState{Live: true, Revision: 3, AgentRevision: 2}) {
		t.Fatal("agent pause or membership change was not delivered")
	}
	if signal("agent-edit", false) != 204 || read() != (ccLiveState{Live: true, Revision: 4, AgentRevision: 3}) {
		t.Fatal("database-only agent change was not delivered")
	}
	if signal("down", false) != 204 || read() != (ccLiveState{Live: false, Revision: 4, AgentRevision: 3}) {
		t.Fatal("AMI outage was not delivered")
	}
	if signal("agent-edit", false) != 204 || s.ccLive.snapshot().Live {
		t.Fatal("a portal edit incorrectly restored AMI availability")
	}
}
