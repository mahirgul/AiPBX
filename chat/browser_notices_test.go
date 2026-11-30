package main

import (
	"encoding/hex"
	"fmt"
	"net/http"
	"net/http/httptest"
	"strconv"
	"strings"
	"testing"
	"time"
)

func TestBrowserNoticeTicketAudienceAndExpiry(t *testing.T) {
	now := time.Unix(1_800_000_000, 0)
	secret := strings.Repeat("b", 32)
	ticket := func(audience string, expires time.Time) string {
		claim := "9.4001.3." + strconv.FormatInt(expires.Unix(), 10)
		return claim + "." + hex.EncodeToString(hmacSHA256([]byte(secret), audience+claim))
	}
	valid := ticket("browser-notices:", now.Add(5*time.Minute))
	claim, ok := parseBrowserNoticeTicket(valid, secret, now)
	if !ok || claim.userID != 9 || claim.extension != "4001" || claim.epoch != 3 {
		t.Fatal("valid browser ticket was rejected")
	}

	for _, token := range []string{
		ticket("cc-live:", now.Add(5*time.Minute)),
		ticket("browser-notices:", now.Add(-time.Second)),
		ticket("browser-notices:", now.Add(time.Hour)),
		strings.Replace(valid, ".4001.", ".4002.", 1),
	} {
		if _, ok := parseBrowserNoticeTicket(token, secret, now); ok {
			t.Fatal("accepted a ticket with the wrong audience, expiry or extension")
		}
	}
	ordinaryPage := httptest.NewRequest(http.MethodGet, "/chat/ws", nil)
	ordinaryPage.Header.Set("Origin", "https://evil.example")
	if browserNoticeOrigin(ordinaryPage) {
		t.Fatal("accepted an ordinary website origin")
	}
	ordinaryPage.Header.Set("Origin", "chrome-extension://sample")
	if !browserNoticeOrigin(ordinaryPage) {
		t.Fatal("unexpected extension origin rejection")
	}
}

func TestBrowserCallNoticesAuthenticateAndScopeEvents(t *testing.T) {
	secret := strings.Repeat("x", 32)
	s := NewServer(&Config{SecretKey: secret}, NewHub())
	own, _ := s.browserNotices.subscribe("4001")
	other, _ := s.browserNotices.subscribe("4002")
	callID := strings.Repeat("b", 64)
	send := func(token, body string) int {
		req := httptest.NewRequest(http.MethodPost, "/api/internal/browser-call-notices", strings.NewReader(body))
		req.RemoteAddr = "127.0.0.1:12345"
		req.Header.Set("X-AiPBX-Internal", token)
		res := httptest.NewRecorder()
		s.handleInternalBrowserCallNotices(res, req)
		return res.Code
	}
	payload := func(event string) string {
		return fmt.Sprintf(`[{"extension":"4001","event":%q,"call_id":%q}]`, event, callID)
	}
	token := internalToken(secret)
	if code := send("", payload("call-ringing")); code != http.StatusForbidden {
		t.Fatalf("unauthenticated event returned %d", code)
	}
	if code := send(token, payload("unknown")); code != http.StatusBadRequest {
		t.Fatalf("invalid event returned %d", code)
	}
	for _, event := range []string{"call-ringing", "call-ring-ended", "missed-call"} {
		if code := send(token, payload(event)); code != http.StatusNoContent {
			t.Fatalf("%s returned %d", event, code)
		}
		select {
		case message := <-own:
			if message != (browserNoticeMessage{Event: event, CallID: callID}) {
				t.Fatalf("unexpected message: %+v", message)
			}
		default:
			t.Fatalf("target did not receive %s", event)
		}
		if (s.browserNotices.latest["4001"].Missed > 0) != (event == "missed-call") {
			t.Fatalf("unexpected missed-call marker after %s", event)
		}
	}
	select {
	case <-other:
		t.Fatal("unrelated extension received a call notification")
	default:
	}
	if s.browserNotices.latest["4002"].latest() != 0 {
		t.Fatal("unrelated extension got a poll marker")
	}
}

func TestBrowserNoticeFeedOnlyDeliversToTheTargetExtension(t *testing.T) {
	secret := strings.Repeat("x", 32)
	s := NewServer(&Config{SecretKey: secret}, NewHub())
	own, ok := s.browserNotices.subscribe("4001")
	if !ok {
		t.Fatal("could not subscribe")
	}
	other, ok := s.browserNotices.subscribe("4002")
	if !ok {
		t.Fatal("could not subscribe unrelated extension")
	}
	req := httptest.NewRequest(http.MethodPost, "/api/internal/notify", strings.NewReader(
		`{"extension":"4001","event":"voicemail","data":{"caller":"private","text":"private transcript"}}`,
	))
	req.RemoteAddr = "127.0.0.1:12345"
	req.Header.Set("X-AiPBX-Internal", internalToken(secret))
	res := httptest.NewRecorder()
	s.HandleInternalNotify(res, req)
	if res.Code != http.StatusOK {
		t.Fatalf("voicemail event returned %d", res.Code)
	}
	if s.browserNotices.latest["4001"].Voicemail <= 0 || s.browserNotices.latest["4002"].latest() != 0 {
		t.Fatal("poll marker was not restricted to the target extension")
	}
	unauthorized := httptest.NewRecorder()
	s.handleBrowserNoticePoll(unauthorized, httptest.NewRequest(http.MethodGet, "/chat/api/browser-notices", nil))
	if unauthorized.Code != http.StatusUnauthorized {
		t.Fatal("notification marker could be read without a ticket")
	}
	select {
	case event := <-own:
		if event != (browserNoticeMessage{Event: "voicemail"}) {
			t.Fatal("notification included additional information")
		}
	default:
		t.Fatal("target extension missed its event")
	}
	select {
	case <-other:
		t.Fatal("unrelated extension received a notification")
	default:
	}
}
