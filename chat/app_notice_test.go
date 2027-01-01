package main

import (
	"encoding/json"
	"fmt"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"
)

func TestAppNoticeKeyFitsTheColumnAndSeparatesApps(t *testing.T) {
	long := strings.Repeat("a", 48)
	k := appNoticeKey(long, "1234567890123456")
	if len(k) > 50 || !isAppNoticeKey(k) {
		t.Fatalf("key %q: %d characters, app key %v", k, len(k), isAppNoticeKey(k))
	}
	if appNoticeKey("helpdesk-bridge", "1001") == appNoticeKey("helpdesk-bridge", "1002") ||
		appNoticeKey("helpdesk-bridge", "1001") == appNoticeKey("sms-gateway", "1001") {
		t.Fatal("one conversation per app and user")
	}
	if isAppNoticeKey("1001:1002") || isAppNoticeKey("") {
		t.Fatal("a direct conversation key is not an app key")
	}
}

func TestCleanAppNoticeRefusesWhatDoesNotLookRight(t *testing.T) {
	good := appNoticeRequest{Extension: "1001", App: "helpdesk-bridge", Title: "Support", Text: "Ticket #42 answered"}
	for name, mut := range map[string]func(*appNoticeRequest){
		"extension with letters": func(r *appNoticeRequest) { r.Extension = "10a1" },
		"empty extension":        func(r *appNoticeRequest) { r.Extension = "" },
		"slug with a slash":      func(r *appNoticeRequest) { r.App = "../x" },
		"slug in capitals":       func(r *appNoticeRequest) { r.App = "Helpdesk" },
		"empty title":            func(r *appNoticeRequest) { r.Title = " \t " },
		"empty text":             func(r *appNoticeRequest) { r.Text = "\x00 " },
		"broken UTF-8":           func(r *appNoticeRequest) { r.Text = "\xff\xfe" },
	} {
		in := good
		mut(&in)
		if _, ok := cleanAppNotice(in); ok {
			t.Errorf("%s: accepted", name)
		}
	}

	in := good
	in.Title = " Support\n desk "
	in.Text = strings.Repeat("é", 400)
	in.Focus = "ticket:42"
	in.Page = true
	out, ok := cleanAppNotice(in)
	if !ok || out.Title != "Support desk" || len([]rune(out.Text)) != appNoticeMaxText || out.Focus != "ticket:42" {
		t.Fatalf("tidy: %+v %v", out, ok)
	}
	in.Focus = "x?y=<b>"
	if out, _ := cleanAppNotice(in); out.Focus != "" {
		t.Fatalf("a focus that does not look right is dropped, got %q", out.Focus)
	}
	in.Focus = ".hidden"
	if out, _ := cleanAppNotice(in); out.Focus != "" {
		t.Fatalf("a focus starting with punctuation is dropped, got %q", out.Focus)
	}
	in.Focus, in.Page = "ticket:42", false
	if out, _ := cleanAppNotice(in); out.Focus != "" || out.Page || out.MobileInbox {
		t.Fatalf("no user page, nothing to link to: %+v", out)
	}
	in.Focus, in.Page, in.MobileInbox = "42", true, true
	if out, ok := cleanAppNotice(in); !ok || !out.MobileInbox || out.Focus != "42" {
		t.Fatalf("valid mobile inbox notice should keep mobile_inbox=true: %+v", out)
	}
	in.Focus, in.Page, in.MobileInbox = "", true, true
	if out, ok := cleanAppNotice(in); !ok || out.MobileInbox {
		t.Fatalf("empty focus must clear mobile_inbox: %+v", out)
	}
}

func TestPushClientAdvertisesHttp11Alpn(t *testing.T) {
	tr, ok := pushClient.Transport.(*http.Transport)
	if !ok || tr == nil || tr.TLSClientConfig == nil {
		t.Fatal("pushClient must configure a TLS transport")
	}
	found := false
	for _, proto := range tr.TLSClientConfig.NextProtos {
		if proto == "http/1.1" {
			found = true
			break
		}
	}
	if !found {
		t.Fatalf("pushClient TLSClientConfig.NextProtos must include http/1.1 so nginx stream routes to Apache instead of TURNS; got %v", tr.TLSClientConfig.NextProtos)
	}
}

func TestAppNoticeIsForThePortalOnly(t *testing.T) {
	const secret = "0123456789abcdef0123456789abcdef"
	s := NewServer(&Config{SecretKey: secret}, NewHub())
	body := `{"extension":"1001","app":"helpdesk-bridge","title":"Support","text":"hi"}`
	post := func(remote, token string) int {
		req := httptest.NewRequest(http.MethodPost, "/api/internal/app-notice", strings.NewReader(body))
		req.RemoteAddr = remote
		if token != "" {
			req.Header.Set("X-AiPBX-Internal", token)
		}
		rec := httptest.NewRecorder()
		s.HandleInternalAppNotice(rec, req)
		return rec.Code
	}
	if code := post("203.0.113.9:4000", internalTokenForScope(secret, "app-notice")); code != http.StatusForbidden {
		t.Fatalf("from outside: want 403, got %d", code)
	}
	if code := post("127.0.0.1:4000", ""); code != http.StatusForbidden {
		t.Fatalf("unsigned: want 403, got %d", code)
	}
	if code := post("127.0.0.1:4000", internalTokenForScope(secret, "notify")); code != http.StatusForbidden {
		t.Fatalf("signed for another scope: want 403, got %d", code)
	}
	req := httptest.NewRequest(http.MethodPost, "/api/internal/app-notice", strings.NewReader(`{"extension":"1001","app":"../x","title":"S","text":"hi"}`))
	req.RemoteAddr = "127.0.0.1:4000"
	req.Header.Set("X-AiPBX-Internal", internalTokenForScope(secret, "app-notice"))
	rec := httptest.NewRecorder()
	s.HandleInternalAppNotice(rec, req)
	if rec.Code != http.StatusBadRequest {
		t.Fatalf("bad slug: want 400, got %d", rec.Code)
	}
}

// With a database: the first notice opens the conversation, the next ones reuse it, nobody can
// write or call there, and leaving it stops the app's notices.
func TestAppNoticeConversationLifecycle(t *testing.T) {
	ext, _ := testExtensions(t)
	const secret = "0123456789abcdef0123456789abcdef"
	// A new app each run: the chat account may not DELETE, so a run's rows can stay behind.
	app := fmt.Sprintf("zz-notice-%d", time.Now().UnixNano())
	s := NewServer(&Config{SecretKey: secret}, NewHub())
	key := appNoticeKey(app, ext)
	cleanup := func() { // best effort, see above
		var id int
		if db.QueryRow("SELECT id FROM chat_conversations WHERE direct_key = ?", key).Scan(&id) == nil {
			_, _ = db.Exec("DELETE FROM chat_messages WHERE conversation_id = ?", id)
			_, _ = db.Exec("DELETE FROM chat_participants WHERE conversation_id = ?", id)
			_, _ = db.Exec("DELETE FROM chat_conversations WHERE id = ?", id)
		}
	}
	cleanup()
	defer cleanup()

	send := func(text string) map[string]interface{} {
		body, _ := json.Marshal(map[string]interface{}{"extension": ext, "app": app, "title": "Test app", "text": text, "page": true, "focus": "t-1"})
		req := httptest.NewRequest(http.MethodPost, "/api/internal/app-notice", strings.NewReader(string(body)))
		req.RemoteAddr = "127.0.0.1:4000"
		req.Header.Set("X-AiPBX-Internal", internalTokenForScope(secret, "app-notice"))
		rec := httptest.NewRecorder()
		s.HandleInternalAppNotice(rec, req)
		if rec.Code != http.StatusOK {
			t.Fatalf("notice %q: %d %s", text, rec.Code, rec.Body.String())
		}
		var out map[string]interface{}
		_ = json.Unmarshal(rec.Body.Bytes(), &out)
		return out
	}
	first := send("first notice")
	second := send("second notice")
	convID, _ := first["conversation_id"].(float64)
	if convID <= 0 || second["conversation_id"] != first["conversation_id"] {
		t.Fatalf("one conversation reused: %v / %v", first, second)
	}
	var n int
	_ = db.QueryRow("SELECT COUNT(*) FROM chat_messages WHERE conversation_id = ? AND system_event = 'app_notice' AND sender_ext = 'app'", int(convID)).Scan(&n)
	if n != 2 {
		t.Fatalf("two app_notice messages, got %d", n)
	}
	var unread int
	for _, c := range mustConversations(t, ext) {
		if c.ID == int(convID) {
			unread = c.UnreadCount
		}
	}
	if unread != 2 {
		t.Fatalf("notices count as unread: %d", unread)
	}

	if _, err := s.hub.SendMessage(&User{ID: 1, Extension: ext, Role: "user"}, &InMessage{ConversationID: int(convID), Message: "hello?"}); err == nil || err.status != http.StatusForbidden {
		t.Fatalf("writing in a notice conversation: %v", err)
	}
	callBody := strings.NewReader(`{"conversation_id":` + jsonNumber(convID) + `}`)
	rec := httptest.NewRecorder()
	s.HandleCall(rec, httptest.NewRequest(http.MethodPost, "/api/conversations/call", callBody), &User{ID: 1, Extension: ext, Role: "user"})
	if rec.Code != http.StatusForbidden {
		t.Fatalf("calling in a notice conversation: want 403, got %d", rec.Code)
	}

	if _, err := LeaveGroup(int(convID), ext); err != nil {
		t.Fatalf("leave: %v", err)
	}
	if out := send("after leaving"); out["muted"] != true || out["delivered"] != false {
		t.Fatalf("after leaving the app's notices stop: %v", out)
	}
}

func TestMobileInboxNoticeSkipsChatGroupAndRetiresLegacy(t *testing.T) {
	ext, _ := testExtensions(t)
	const secret = "0123456789abcdef0123456789abcdef"
	app := fmt.Sprintf("zz-wa-%d", time.Now().UnixNano())
	h := NewHub()
	s := NewServer(&Config{SecretKey: secret}, h)
	c := newTestClient(h, ext, false)
	key := appNoticeKey(app, ext)
	cleanup := func() {
		var id int
		if db.QueryRow("SELECT id FROM chat_conversations WHERE direct_key = ?", key).Scan(&id) == nil {
			_, _ = db.Exec("DELETE FROM chat_messages WHERE conversation_id = ?", id)
			_, _ = db.Exec("DELETE FROM chat_participants WHERE conversation_id = ?", id)
			_, _ = db.Exec("DELETE FROM chat_conversations WHERE id = ?", id)
		}
	}
	cleanup()
	defer cleanup()

	sendMobile := func(text, focus string) map[string]interface{} {
		body, _ := json.Marshal(map[string]interface{}{
			"extension":    ext,
			"app":          app,
			"title":        "WhatsApp",
			"text":         text,
			"page":         true,
			"focus":        focus,
			"mobile_inbox": true,
		})
		req := httptest.NewRequest(http.MethodPost, "/api/internal/app-notice", strings.NewReader(string(body)))
		req.RemoteAddr = "127.0.0.1:4000"
		req.Header.Set("X-AiPBX-Internal", internalTokenForScope(secret, "app-notice"))
		rec := httptest.NewRecorder()
		s.HandleInternalAppNotice(rec, req)
		if rec.Code != http.StatusOK {
			t.Fatalf("mobile_inbox notice %q: %d %s", text, rec.Code, rec.Body.String())
		}
		var out map[string]interface{}
		_ = json.Unmarshal(rec.Body.Bytes(), &out)
		return out
	}

	out := sendMobile("Jane: Hello", "42")
	if out["direct_push"] != true || out["delivered"] != true {
		t.Fatalf("expected direct_push=true, delivered=true; got %v", out)
	}
	if cid, _ := out["conversation_id"].(float64); cid != 0 {
		t.Fatalf("mobile_inbox notice must not create a chat conversation, got conversation_id=%v", cid)
	}
	var convCount int
	_ = db.QueryRow("SELECT COUNT(*) FROM chat_conversations WHERE direct_key = ?", key).Scan(&convCount)
	if convCount != 0 {
		t.Fatalf("expected 0 chat_conversations rows for mobile_inbox notice, got %d", convCount)
	}
	var ev map[string]interface{}
	if err := json.Unmarshal(<-c.send, &ev); err != nil || ev["event"] != "external_message" {
		t.Fatalf("expected external_message WS event, got %v (%v)", ev, err)
	}
	data, _ := ev["data"].(map[string]interface{})
	if data["channel"] != app || data["thread_id"] != "42" || data["title"] != "WhatsApp" || data["text"] != "Jane: Hello" {
		t.Fatalf("unexpected external_message payload: %v", data)
	}

	// If a legacy read-only notice group existed from an older server version, the next
	// mobile_inbox notice silently retires it (is_deleted=1) and still delivers the alert.
	legacyID, _, err := openAppNoticeConversation(app, "WhatsApp", ext)
	if err != nil || legacyID <= 0 {
		t.Fatalf("setup legacy group: id=%d err=%v", legacyID, err)
	}
	out2 := sendMobile("Jane: Follow-up", "42")
	if out2["direct_push"] != true || out2["muted"] != nil {
		t.Fatalf("legacy group must not block direct mobile_inbox delivery: %v", out2)
	}
	var isDeleted int
	_ = db.QueryRow("SELECT is_deleted FROM chat_conversations WHERE id = ?", legacyID).Scan(&isDeleted)
	if isDeleted != 1 {
		t.Fatalf("expected legacy mobile_inbox notice group %d to be retired (is_deleted=1), got %d", legacyID, isDeleted)
	}
	var delEv map[string]interface{}
	if err := json.Unmarshal(<-c.send, &delEv); err != nil || delEv["event"] != "conversation_deleted" {
		t.Fatalf("expected conversation_deleted event for retired legacy group, got %v (%v)", delEv, err)
	}
	var followEv map[string]interface{}
	if err := json.Unmarshal(<-c.send, &followEv); err != nil || followEv["event"] != "external_message" {
		t.Fatalf("expected follow-up external_message event, got %v (%v)", followEv, err)
	}
}

func mustConversations(t *testing.T, ext string) []Conversation {
	t.Helper()
	convs, err := GetConversations(ext)
	if err != nil {
		t.Fatalf("conversations: %v", err)
	}
	return convs
}

func jsonNumber(f float64) string {
	b, _ := json.Marshal(int(f))
	return string(b)
}
