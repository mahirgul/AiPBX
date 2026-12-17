package main

import (
	"bytes"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"mime/multipart"
	"net/http"
	"net/http/httptest"
	"strconv"
	"strings"
	"testing"
	"time"
)

func TestExtractToken(t *testing.T) {
	// 1. Authorization header
	req1, _ := http.NewRequest("GET", "/api/messages", nil)
	req1.Header.Set("Authorization", "Bearer test-token-123")
	if tok := ExtractToken(req1); tok != "test-token-123" {
		t.Fatalf("Expected test-token-123, got %s", tok)
	}

	// 2. Cookie
	req2, _ := http.NewRequest("GET", "/media/images/pic.jpg", nil)
	req2.AddCookie(&http.Cookie{Name: "chat_token", Value: "cookie-token-456"})
	if tok := ExtractToken(req2); tok != "cookie-token-456" {
		t.Fatalf("Expected cookie-token-456, got %s", tok)
	}

	// 2b. Cookie is ignored outside /media/: a page on another site makes the
	// browser send it (cross-site WebSocket hijacking, CSRF on the API)
	for _, p := range []string{"/chat/ws", "/ws", "/api/messages"} {
		r, _ := http.NewRequest("GET", p, nil)
		r.AddCookie(&http.Cookie{Name: "chat_token", Value: "cookie-token-456"})
		if tok := ExtractToken(r); tok != "" {
			t.Fatalf("cookie must not authenticate %s, got %s", p, tok)
		}
	}

	// 3. Query param for /ws (Allowed)
	req3, _ := http.NewRequest("GET", "/chat/ws?token=ws-token-789", nil)
	if tok := ExtractToken(req3); tok != "ws-token-789" {
		t.Fatalf("Expected ws-token-789 for /ws, got %s", tok)
	}

	// 4. Query param for /media/ (Allowed)
	req4, _ := http.NewRequest("GET", "/chat/media/images/pic.jpg?token=media-token-999", nil)
	if tok := ExtractToken(req4); tok != "media-token-999" {
		t.Fatalf("Expected media-token-999 for /media/, got %s", tok)
	}

	// 5. Query param for /api/ (CH-10: Must be REJECTED)
	req5, _ := http.NewRequest("GET", "/chat/api/messages?token=api-token-forbidden", nil)
	if tok := ExtractToken(req5); tok != "" {
		t.Fatalf("CH-10 violation: token query param must be rejected for /api/, got %s", tok)
	}

	// 6. Base64 '+' character preserved in query param, header, and cookie (DÜŞÜK-8)
	req6, _ := http.NewRequest("GET", "/chat/ws?token=abc%2Bdef%3D", nil)
	if tok := ExtractToken(req6); tok != "abc+def=" {
		t.Fatalf("Expected abc+def= for URL-encoded query param, got %q", tok)
	}
	req7, _ := http.NewRequest("GET", "/api/messages", nil)
	req7.Header.Set("Authorization", "Bearer abc+def%3D")
	if tok := ExtractToken(req7); tok != "abc+def=" {
		t.Fatalf("Expected abc+def= for header with + and %%3D, got %q", tok)
	}
	req8, _ := http.NewRequest("GET", "/chat/media/images/pic.jpg", nil)
	req8.AddCookie(&http.Cookie{Name: "chat_token", Value: "abc+def%3D"})
	if tok := ExtractToken(req8); tok != "abc+def=" {
		t.Fatalf("Expected abc+def= for cookie with + and %%3D, got %q", tok)
	}
}

func TestUploadExtensionWhitelist(t *testing.T) {
	dangerousExts := []string{".html", ".htm", ".svg", ".php", ".sh", ".exe", ".js", ".jsp"}
	for _, ext := range dangerousExts {
		if allowedUploadExts[ext] {
			t.Fatalf("CH-5 violation: %s must NOT be in allowedUploadExts whitelist", ext)
		}
	}

	safeExts := []string{".jpg", ".png", ".pdf", ".docx", ".mp3", ".txt"}
	for _, ext := range safeExts {
		if !allowedUploadExts[ext] {
			t.Fatalf("Safe extension %s should be in allowedUploadExts whitelist", ext)
		}
	}
}

func TestHandleUploadRejectsDisallowedFiles(t *testing.T) {
	srv := &Server{}
	user := &User{ID: 1, Extension: "19000", FullName: "Test Admin"}

	// 1. Upload HTML file
	body := &bytes.Buffer{}
	writer := multipart.NewWriter(body)
	part, err := writer.CreateFormFile("file", "exploit.html")
	if err != nil {
		t.Fatal(err)
	}
	_, _ = part.Write([]byte("<html><script>alert(1)</script></html>"))
	_ = writer.Close()

	req, _ := http.NewRequest("POST", "/api/upload", body)
	req.Header.Set("Content-Type", writer.FormDataContentType())
	rr := httptest.NewRecorder()

	srv.HandleUpload(rr, req, user)

	if rr.Code != http.StatusBadRequest {
		t.Fatalf("Expected 400 Bad Request for .html upload, got %d", rr.Code)
	}
	if !strings.Contains(rr.Body.String(), "Unsupported file extension") {
		t.Fatalf("Unexpected response body: %s", rr.Body.String())
	}

	// 2. Upload SVG file
	body = &bytes.Buffer{}
	writer = multipart.NewWriter(body)
	part, err = writer.CreateFormFile("file", "graphic.svg")
	if err != nil {
		t.Fatal(err)
	}
	_, _ = part.Write([]byte("<svg onload=alert(1)></svg>"))
	_ = writer.Close()

	req, _ = http.NewRequest("POST", "/api/upload", body)
	req.Header.Set("Content-Type", writer.FormDataContentType())
	rr = httptest.NewRecorder()

	srv.HandleUpload(rr, req, user)

	if rr.Code != http.StatusBadRequest {
		t.Fatalf("Expected 400 Bad Request for .svg upload, got %d", rr.Code)
	}
}

func TestAttachmentUrlValidationInSendMessage(t *testing.T) {
	srv := &Server{hub: NewHub()}
	user := &User{ID: 1, Extension: "19000", FullName: "Test Admin"}

	maliciousUrls := []string{
		"');alert(1);//",
		"javascript:alert(1)",
		"http://attacker.com/evil.jpg",
		"https://evil.com/xss.png",
		"data:text/html;base64,PHNjcmlwdD4=",
		"/chat/media/images/extra/1_a_b.jpg",
	}

	for _, badURL := range maliciousUrls {
		jsonBody := `{"conversation_id":1,"message":"test","attachment_url":"` + badURL + `"}`
		req, _ := http.NewRequest("POST", "/api/messages", strings.NewReader(jsonBody))
		req.Header.Set("Content-Type", "application/json")
		rr := httptest.NewRecorder()

		srv.HandleSendMessage(rr, req, user)

		if rr.Code != http.StatusBadRequest && rr.Code != http.StatusForbidden {
			t.Fatalf("CH-4 violation: Expected rejection (400 or 403) for attachment_url %q, got HTTP %d", badURL, rr.Code)
		}
	}
}

func TestSendMessageRejectsSystemAndInvalidMessages(t *testing.T) {
	srv := &Server{hub: NewHub()}
	user := &User{ID: 1, Extension: "19000", FullName: "Test Admin"}

	cases := []struct {
		name string
		body string
	}{
		{"spoofed system msg_type", `{"conversation_id":1,"msg_type":"system","message":"fake system"}`},
		{"unknown msg_type", `{"conversation_id":1,"msg_type":"video","message":"x"}`},
		{"empty text message", `{"conversation_id":1,"msg_type":"text","message":"   "}`},
		{"oversized text message", `{"conversation_id":1,"msg_type":"text","message":"` + strings.Repeat("a", 17000) + `"}`},
	}
	for _, tc := range cases {
		req := httptest.NewRequest("POST", "/api/messages", strings.NewReader(tc.body))
		req.Header.Set("Content-Type", "application/json")
		rr := httptest.NewRecorder()
		srv.HandleSendMessage(rr, req, user)
		if rr.Code != http.StatusBadRequest {
			t.Fatalf("%s: expected 400 Bad Request, got %d (%s)", tc.name, rr.Code, rr.Body.String())
		}
	}
}

func TestWebSocketCheckOrigin(t *testing.T) {
	// Empty origin (native mobile apps): allowed
	req := httptest.NewRequest("GET", "http://127.0.0.1:8086/ws", nil)
	if !upgrader.CheckOrigin(req) {
		t.Fatal("empty Origin should be allowed")
	}

	// Same host via X-Forwarded-Host (behind Apache reverse proxy): allowed
	req = httptest.NewRequest("GET", "http://127.0.0.1:8086/ws", nil)
	req.Header.Set("Origin", "https://pbx.example.com")
	req.Header.Set("X-Forwarded-Host", "pbx.example.com")
	if !upgrader.CheckOrigin(req) {
		t.Fatal("same X-Forwarded-Host Origin should be allowed")
	}

	// Foreign origin: rejected
	req = httptest.NewRequest("GET", "http://127.0.0.1:8086/ws", nil)
	req.Header.Set("Origin", "https://evil.example.com")
	req.Header.Set("X-Forwarded-Host", "pbx.example.com")
	if upgrader.CheckOrigin(req) {
		t.Fatal("foreign Origin must be rejected")
	}

	// Non-HTTP(S) schemes: rejected
	for _, bad := range []string{"ws://pbx.example.com", "javascript://pbx.example.com", "file://localhost"} {
		req = httptest.NewRequest("GET", "http://127.0.0.1:8086/ws", nil)
		req.Header.Set("Origin", bad)
		req.Header.Set("X-Forwarded-Host", "pbx.example.com")
		if upgrader.CheckOrigin(req) {
			t.Fatalf("non-HTTP(S) Origin %q must be rejected", bad)
		}
	}

	// Loopback Origin against non-loopback target host (X-Forwarded-Host): rejected
	for _, loop := range []string{"http://localhost:3000", "http://127.0.0.1:8080", "http://[::1]:5173"} {
		req = httptest.NewRequest("GET", "http://127.0.0.1:8086/ws", nil)
		req.Header.Set("Origin", loop)
		req.Header.Set("X-Forwarded-Host", "pbx.example.com")
		if upgrader.CheckOrigin(req) {
			t.Fatalf("loopback Origin %q must be rejected against non-loopback target host", loop)
		}
	}

	// Loopback Origin against loopback target host: allowed
	for _, loop := range []string{"http://localhost:3000", "http://127.0.0.1:8080", "http://[::1]:5173"} {
		req = httptest.NewRequest("GET", "http://127.0.0.1:8086/ws", nil)
		req.Header.Set("Origin", loop)
		if !upgrader.CheckOrigin(req) {
			t.Fatalf("loopback Origin %q should be allowed against loopback target host", loop)
		}
	}
}

func TestSameHostCORSAndMediaCSP(t *testing.T) {
	srv := &Server{cfg: &Config{SecretKey: "test-secret", UploadDir: t.TempDir()}}
	handler := srv.authMiddleware(func(w http.ResponseWriter, r *http.Request, user *User) {
		w.WriteHeader(http.StatusOK)
	})

	// Same host via X-Forwarded-Host reflects exact Origin + Vary: Origin
	req := httptest.NewRequest(http.MethodOptions, "http://127.0.0.1:8086/chat/api/me", nil)
	req.Header.Set("Origin", "https://pbx.example.com")
	req.Header.Set("X-Forwarded-Host", "pbx.example.com")
	rr := httptest.NewRecorder()
	handler(rr, req)
	if got := rr.Header().Get("Access-Control-Allow-Origin"); got != "https://pbx.example.com" {
		t.Fatalf("same-host CORS header = %q, want https://pbx.example.com", got)
	}
	if rr.Header().Get("Vary") != "Origin" {
		t.Fatalf("Vary header = %q, want Origin", rr.Header().Get("Vary"))
	}

	// Foreign Origin gets no Access-Control-Allow-Origin (never *)
	req = httptest.NewRequest(http.MethodOptions, "http://127.0.0.1:8086/chat/api/me", nil)
	req.Header.Set("Origin", "https://evil.example.com")
	req.Header.Set("X-Forwarded-Host", "pbx.example.com")
	rr = httptest.NewRecorder()
	handler(rr, req)
	if got := rr.Header().Get("Access-Control-Allow-Origin"); got != "" {
		t.Fatalf("foreign Origin should not get Access-Control-Allow-Origin, got %q", got)
	}

	// Native app (no Origin) gets no Access-Control-Allow-Origin
	req = httptest.NewRequest(http.MethodOptions, "http://127.0.0.1:8086/chat/api/me", nil)
	rr = httptest.NewRecorder()
	handler(rr, req)
	if got := rr.Header().Get("Access-Control-Allow-Origin"); got != "" {
		t.Fatalf("empty Origin should not get Access-Control-Allow-Origin, got %q", got)
	}

	// HandleMedia emits sandbox CSP + same-host CORS
	req = httptest.NewRequest(http.MethodGet, "/chat/media/images/nonexistent.jpg", nil)
	req.Header.Set("Origin", "https://evil.example.com")
	req.Header.Set("X-Forwarded-Host", "pbx.example.com")
	rr = httptest.NewRecorder()
	srv.HandleMedia(rr, req, &User{ID: 1, Extension: "1001"})
	if csp := rr.Header().Get("Content-Security-Policy"); csp != "default-src 'none'; sandbox" {
		t.Fatalf("HandleMedia CSP = %q", csp)
	}
	if acao := rr.Header().Get("Access-Control-Allow-Origin"); acao != "" {
		t.Fatalf("HandleMedia foreign Access-Control-Allow-Origin = %q", acao)
	}
}

func TestHandleUploadSecurityHardening(t *testing.T) {
	dir := t.TempDir()
	srv := &Server{cfg: &Config{SecretKey: "test-secret", UploadDir: dir}}
	user := &User{ID: 1, Extension: "19000", FullName: "Test Admin"}

	postFile := func(filename string, content []byte) *httptest.ResponseRecorder {
		body := &bytes.Buffer{}
		mw := multipart.NewWriter(body)
		part, err := mw.CreateFormFile("file", filename)
		if err != nil {
			t.Fatal(err)
		}
		_, _ = part.Write(content)
		_ = mw.Close()
		req := httptest.NewRequest(http.MethodPost, "/api/upload", body)
		req.Header.Set("Content-Type", mw.FormDataContentType())
		rr := httptest.NewRecorder()
		srv.HandleUpload(rr, req, user)
		return rr
	}

	// Reject spoofed magic bytes for PDF, OOXML/ZIP, OLE2
	for _, tc := range []struct {
		name    string
		content []byte
	}{
		{"fake.pdf", []byte("MZ\x90\x00not a pdf")},
		{"fake.docx", []byte("not a zip archive")},
		{"fake.xlsx", []byte("<html>not xlsx</html>")},
		{"fake.zip", []byte("plain text zip")},
		{"fake.doc", []byte("not ole2")},
		{"fake.xls", []byte("MZnot ole2")},
	} {
		rr := postFile(tc.name, tc.content)
		if rr.Code != http.StatusBadRequest {
			t.Fatalf("%s: expected 400 for invalid magic bytes, got %d (%s)", tc.name, rr.Code, rr.Body.String())
		}
	}

	// Verify sanitizeUploadFilename directly for traversal, backslashes, and \r\n\x00/control chars
	if got := sanitizeUploadFilename("../../dir/report\r\n\x00.pdf"); got != "report.pdf" {
		t.Fatalf("sanitizeUploadFilename = %q, want report.pdf", got)
	}
	if got := sanitizeUploadFilename(`C:\fakepath\photo` + "\x1b" + `.jpg`); got != "photo.jpg" {
		t.Fatalf("sanitizeUploadFilename windows path = %q, want photo.jpg", got)
	}

	// Valid PDF with traversal in filename -> sanitized file_name
	rr := postFile("../../dir/report.pdf", []byte("%PDF-1.7\n1 0 obj\n<<>>\nendobj\n"))
	if rr.Code != http.StatusOK {
		t.Fatalf("valid pdf rejected: %d %s", rr.Code, rr.Body.String())
	}
	var out map[string]interface{}
	if err := json.Unmarshal(rr.Body.Bytes(), &out); err != nil {
		t.Fatal(err)
	}
	if out["file_name"] != "report.pdf" {
		t.Fatalf("sanitized file_name = %q, want report.pdf", out["file_name"])
	}

	// Valid OOXML/ZIP and OLE2 succeed
	if rr := postFile("archive.docx", []byte("PK\x03\x04dummy-ooxml-content")); rr.Code != http.StatusOK {
		t.Fatalf("valid docx rejected: %d %s", rr.Code, rr.Body.String())
	}
	if rr := postFile("legacy.doc", []byte("\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1dummy-ole2")); rr.Code != http.StatusOK {
		t.Fatalf("valid doc rejected: %d %s", rr.Code, rr.Body.String())
	}

	// CHAT_MAX_STORAGE_BYTES cap rejects upload that would exceed limit
	used, err := localDirBytes(dir)
	if err != nil || used == 0 {
		t.Fatalf("localDirBytes = %d, %v", used, err)
	}
	t.Setenv("CHAT_MAX_STORAGE_BYTES", strconv.FormatInt(used+10, 10))
	if rr := postFile("overcap.pdf", []byte("%PDF-1.7\n0123456789abcdef")); rr.Code != http.StatusInsufficientStorage {
		t.Fatalf("over-cap upload: got %d, want 507 (%s)", rr.Code, rr.Body.String())
	}
}

func TestIsParticipantWithDB(t *testing.T) {
	cfg, err := LoadConfig()
	if err != nil {
		t.Skip("Cannot load config for DB test")
	}
	if err := InitDB(cfg); err != nil {
		t.Skip("Cannot connect to DB for test:", err)
	}

	// 0 or empty extension must always return false
	if ok, _ := IsParticipant(0, "19000"); ok {
		t.Fatal("IsParticipant(0, ...) should return false")
	}
	if ok, _ := IsParticipant(1, ""); ok {
		t.Fatal("IsParticipant(..., '') should return false")
	}

	// Non-existent participant
	if ok, _ := IsParticipant(999999, "nonexistent-ext"); ok {
		t.Fatal("Non-existent conversation/ext should return false")
	}
}

// TestValidateBearerTokenRejectsForgedTokens: the signature/expiry/format
// checks happen before the database is touched, so the test needs neither a DB
// nor the live secret. (The previous test connected to the real DB with the
// live system's secret and an embedded token that would expire on 2026-10-06.)
func TestValidateBearerTokenRejectsForgedTokens(t *testing.T) {
	const secret = "test-secret-not-used-anywhere"
	sign := func(payload, key string) string {
		mac := hmac.New(sha256.New, []byte(key))
		mac.Write([]byte(payload))
		return hex.EncodeToString(mac.Sum(nil))
	}
	future := strconv.FormatInt(time.Now().Add(time.Hour).Unix(), 10)
	past := strconv.FormatInt(time.Now().Add(-time.Hour).Unix(), 10)
	enc := func(s string) string { return base64.StdEncoding.EncodeToString([]byte(s)) }

	cases := map[string]string{
		"empty":         "",
		"not base64":    "%%%not-base64%%%",
		"wrong format":  enc("1:" + future),
		"expired":       enc("1:" + past + ":" + sign("1:"+past, secret)),
		"wrong secret":  enc("1:" + future + ":" + sign("1:"+future, "another-secret")),
		"tampered user": enc("2:" + future + ":" + sign("1:"+future, secret)),
		"bad expiry":    enc("1:soon:" + sign("1:soon", secret)),
	}
	for name, tok := range cases {
		if _, err := ValidateBearerToken(tok, secret); err == nil {
			t.Errorf("%s: forged token was accepted", name)
		}
	}
}

func TestGroupSecurityCH_G(t *testing.T) {
	cfg, err := LoadConfig()
	if err != nil {
		t.Skip("Cannot load config for DB test")
	}
	if err := InitDB(cfg); err != nil {
		t.Skip("Cannot connect to DB for test:", err)
	}

	// CH-G1: Non-existent or empty conversation/ext must return false
	if ok, _ := IsGroupAdmin(0, "19000"); ok {
		t.Fatal("IsGroupAdmin(0, ...) should return false")
	}
	if ok, _ := IsGroupAdmin(1, ""); ok {
		t.Fatal("IsGroupAdmin(..., '') should return false")
	}

	// CH-G3: at most 256 members
	var excessiveMembers []string
	for i := 0; i < 300; i++ {
		excessiveMembers = append(excessiveMembers, fmt.Sprintf("ext%d", i))
	}
	_, _, err = CreateGroupConversation("Test Group", "19000", "", "", excessiveMembers)
	if err == nil {
		t.Fatal("CH-G3 violation: Expected error for group with >256 members")
	}

	// Find 2 real active users from DB
	rows, err := db.Query("SELECT extension FROM sys_users WHERE is_active = 1 AND extension IS NOT NULL AND extension != '' AND role != 'fax_user' ORDER BY id ASC LIMIT 2")
	if err != nil {
		t.Skip("Cannot query sys_users:", err)
	}
	var exts []string
	for rows.Next() {
		var e string
		if err := rows.Scan(&e); err == nil {
			exts = append(exts, e)
		}
	}
	rows.Close()

	if len(exts) < 2 {
		t.Skip("Need at least 2 active extensions for group test")
	}

	creatorExt := exts[0]
	memberExt := exts[1]

	// Create test group
	conv, sysMsg, err := CreateGroupConversation("CH-G Test Group", creatorExt, "", "Description", []string{memberExt})
	if err != nil {
		t.Fatalf("CreateGroupConversation failed: %v", err)
	}
	defer func() {
		_ = DeleteGroup(conv.ID, creatorExt)
		_, _ = db.Exec("DELETE FROM chat_messages WHERE conversation_id = ?", conv.ID)
		_, _ = db.Exec("DELETE FROM chat_participants WHERE conversation_id = ?", conv.ID)
		_, _ = db.Exec("DELETE FROM chat_conversations WHERE id = ?", conv.ID)
	}()

	if sysMsg == nil || sysMsg.SystemEvent != "group_created" {
		t.Fatalf("Expected group_created system message, got: %v", sysMsg)
	}

	// Verify creator is admin, member is not admin
	creatorIsAdmin, _ := IsGroupAdmin(conv.ID, creatorExt)
	if !creatorIsAdmin {
		t.Fatal("Creator must be group admin")
	}
	memberIsAdmin, _ := IsGroupAdmin(conv.ID, memberExt)
	if memberIsAdmin {
		t.Fatal("Regular member must not be group admin")
	}

	// Verify both are participants
	if isPart, _ := IsParticipant(conv.ID, creatorExt); !isPart {
		t.Fatal("Creator must be participant")
	}
	if isPart, _ := IsParticipant(conv.ID, memberExt); !isPart {
		t.Fatal("Added member must be participant")
	}
	if isPart, _ := IsParticipant(conv.ID, "nonexistent-ext"); isPart {
		t.Fatal("Non-member must not be participant")
	}

	// CH-G1 Fail-closed: HTTP handler tests
	srv := NewServer(cfg, NewHub())
	nonMemberUser := &User{Extension: "99999", FullName: "Attacker"}

	// 1. Non-member cannot get group details
	req, _ := http.NewRequest("GET", fmt.Sprintf("/api/conversations/group?conversation_id=%d", conv.ID), nil)
	rr := httptest.NewRecorder()
	srv.HandleGetGroupDetails(rr, req, nonMemberUser)
	if rr.Code != http.StatusForbidden {
		t.Fatalf("CH-G1 violation: Expected 403 Forbidden for non-member GetGroupDetails, got %d", rr.Code)
	}

	// 2. Non-admin member cannot update group
	memberUser := &User{Extension: memberExt, FullName: "Member"}
	reqBody := fmt.Sprintf(`{"conversation_id":%d,"title":"Hacked Title"}`, conv.ID)
	req, _ = http.NewRequest("POST", "/api/conversations/group/update", strings.NewReader(reqBody))
	rr = httptest.NewRecorder()
	srv.HandleUpdateGroup(rr, req, memberUser)
	if rr.Code != http.StatusForbidden {
		t.Fatalf("CH-G1 violation: Expected 403 Forbidden for non-admin HandleUpdateGroup, got %d", rr.Code)
	}

	// 3. Non-admin member cannot remove others
	reqBody = fmt.Sprintf(`{"conversation_id":%d,"extension":"%s"}`, conv.ID, creatorExt)
	req, _ = http.NewRequest("POST", "/api/conversations/group/members/remove", strings.NewReader(reqBody))
	rr = httptest.NewRecorder()
	srv.HandleRemoveGroupMember(rr, req, memberUser)
	if rr.Code != http.StatusForbidden {
		t.Fatalf("CH-G1 violation: Expected 403 Forbidden for non-admin HandleRemoveGroupMember, got %d", rr.Code)
	}

	// 4. CH-G6: a member removed from the group (left_at) no longer counts as a participant
	adminUser := &User{Extension: creatorExt, FullName: "Creator"}
	reqBody = fmt.Sprintf(`{"conversation_id":%d,"extension":"%s"}`, conv.ID, memberExt)
	req, _ = http.NewRequest("POST", "/api/conversations/group/members/remove", strings.NewReader(reqBody))
	rr = httptest.NewRecorder()
	srv.HandleRemoveGroupMember(rr, req, adminUser)
	if rr.Code != http.StatusOK {
		t.Fatalf("Admin failed to remove member: %d %s", rr.Code, rr.Body.String())
	}

	if isPart, _ := IsParticipant(conv.ID, memberExt); isPart {
		t.Fatal("CH-G6 violation: Removed member should NOT be active participant")
	}

	// 5. Admin promotes member back, tests leave and last admin promotion
	_, _, err = AddGroupMembers(conv.ID, creatorExt, []string{memberExt})
	if err != nil {
		t.Fatalf("Re-adding member failed: %v", err)
	}
	// Creator leaves group -> member should automatically be promoted to admin
	_, err = LeaveGroup(conv.ID, creatorExt)
	if err != nil {
		t.Fatalf("Creator LeaveGroup failed: %v", err)
	}
	promotedAdmin, _ := IsGroupAdmin(conv.ID, memberExt)
	if !promotedAdmin {
		t.Fatal("Remaining member should have been promoted to admin after last admin left")
	}
}

func TestUploadImageTypeMatchesExtension(t *testing.T) {
	cases := []struct {
		extension string
		mime      string
		allowed   bool
	}{
		{".jpg", "image/jpeg", true},
		{".jpeg", "image/jpeg", true},
		{".png", "image/png", true},
		{".gif", "image/gif", true},
		{".webp", "image/webp", true},
		{".png", "image/jpeg", false},
		{".jpg", "application/octet-stream", false},
	}
	for _, tc := range cases {
		if got := validUploadMagic(tc.extension, nil, tc.mime); got != tc.allowed {
			t.Errorf("%s with %s: allowed = %t, want %t", tc.extension, tc.mime, got, tc.allowed)
		}
	}
}
