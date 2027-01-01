package main

import (
	"crypto/sha256"
	"database/sql"
	"encoding/hex"
	"encoding/json"
	"errors"
	"log"
	"net/http"
	"regexp"
	"strconv"
	"strings"
	"unicode/utf8"

	"github.com/go-sql-driver/mysql"
)

// App notices: a plugin tells one user something in the chat ("your ticket #42 was answered").
//
// General plugins (mobile_inbox=false) get a read-only conversation per app and user, titled with
// the app's name and created on the first notice: a group with that user as its only member, marked
// by its direct_key ("app:<hash of the slug>:<extension>"). Nobody can write or call there: the user
// only reads, and leaving the conversation stops that app's notices.
//
// External messaging inbox plugins (mobile_inbox=true, e.g. WhatsApp/Telegram/Messenger/SMS) already
// have their own dedicated inbox UI on web and mobile, so they do NOT create a chat conversation at
// all: they emit a live "external_message" WebSocket event and trigger a direct "external_message"
// push notification with deep-link metadata, and silently retire any legacy notice group.
//
// Only the portal calls this (PluginChat::notice), on loopback, signed for the "app-notice" scope.

const (
	appNoticeSender   = "app"
	appNoticeMaxText  = 250 // a system message's limit (SaveSystemMessage)
	appNoticeMaxTitle = 60
)

var (
	appNoticeSlugPattern  = regexp.MustCompile(`^[a-z0-9][a-z0-9-]{1,47}$`)
	appNoticeFocusPattern = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$`)
	errAppNoticeMuted     = errors.New("the user left this app's notices")
)

type appNoticeRequest struct {
	Extension   string `json:"extension"`
	App         string `json:"app"`
	Title       string `json:"title"`
	Text        string `json:"text"`
	Focus       string `json:"focus"`
	Page        bool   `json:"page"`         // the app has a user page: the notice links to it
	MobileInbox bool   `json:"mobile_inbox"` // the app implements user/mobile_inbox.php (deep-linkable on iOS/Android)
}

// appNoticeKey is the direct_key of one app's notice conversation with one extension: at most
// 4 + 24 + 1 + 16 = 45 characters (the column holds 50), whatever the slug's length.
func appNoticeKey(app, ext string) string {
	sum := sha256.Sum256([]byte(app))
	return "app:" + hex.EncodeToString(sum[:])[:24] + ":" + ext
}

func isAppNoticeKey(directKey string) bool {
	return strings.HasPrefix(directKey, "app:")
}

// cleanAppNotice checks a request and returns it tidied: one line of title, the text without
// NUL or surrounding space, cut to the system message limit; a focus that does not look right
// is dropped (the notice still goes out, without the link).
func cleanAppNotice(in appNoticeRequest) (appNoticeRequest, bool) {
	out := appNoticeRequest{
		Extension: strings.TrimSpace(in.Extension),
		App:       strings.TrimSpace(in.App),
		Title:     strings.Join(strings.Fields(stripNUL(in.Title)), " "),
		Text:      strings.TrimSpace(stripNUL(in.Text)),
		Focus:     strings.TrimSpace(in.Focus),
		Page:      in.Page,
	}
	if !validNotifyExt(out.Extension) || !appNoticeSlugPattern.MatchString(out.App) ||
		!utf8.ValidString(out.Title) || !utf8.ValidString(out.Text) || out.Title == "" || out.Text == "" {
		return appNoticeRequest{}, false
	}
	out.Title = truncateRunes(out.Title, appNoticeMaxTitle)
	out.Text = truncateRunes(out.Text, appNoticeMaxText)
	if !out.Page || !appNoticeFocusPattern.MatchString(out.Focus) {
		out.Focus = ""
	}
	out.MobileInbox = in.MobileInbox && out.Page && out.Focus != ""
	return out, true
}

// POST /api/internal/app-notice (Internal only):
// {"extension": "1001", "app": "helpdesk-bridge", "title": "Support", "text": "…", "page": true, "focus": "ref"}
func (s *Server) HandleInternalAppNotice(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost || !s.internalRequestAllowedForScope(r, "app-notice") {
		writeJSONError(w, http.StatusForbidden, "Access denied.")
		return
	}
	var raw appNoticeRequest
	if err := json.NewDecoder(http.MaxBytesReader(w, r.Body, 8*1024)).Decode(&raw); err != nil {
		writeJSONError(w, http.StatusBadRequest, "invalid request")
		return
	}
	in, ok := cleanAppNotice(raw)
	if !ok {
		writeJSONError(w, http.StatusBadRequest, "invalid request")
		return
	}
	if db == nil {
		writeJSONError(w, http.StatusServiceUnavailable, "Chat database unavailable.")
		return
	}
	// External messaging channels (mobile_inbox) use a separate higher-throughput bucket
	// (burst 30, then 1 every 3s per app/user) so general notices never throttle inbox replies.
	rlAction, rlRate, rlBurst := "app-notice", 1.0/30, 20
	if in.MobileInbox {
		rlAction, rlRate, rlBurst = "app-notice-inbox", 1.0/3, 30
	}
	if !s.allowUserAction(rlAction, in.App+":"+in.Extension, rlRate, rlBurst) {
		writeJSONError(w, http.StatusTooManyRequests, "Too many notices.")
		return
	}
	if u, err := GetUserByExt(in.Extension); err != nil || u == nil || !u.IsActive || u.Role == "fax_user" {
		writeJSONError(w, http.StatusNotFound, errNotChatUser.Error()+".")
		return
	}

	if in.MobileInbox {
		if retiredID := retireLegacyMobileInboxNotice(in.App, in.Extension); retiredID > 0 {
			delPayload, _ := json.Marshal(map[string]interface{}{
				"event":           "conversation_deleted",
				"conversation_id": retiredID,
			})
			s.hub.SendToExtension(in.Extension, delPayload)
		}
		extPayload, _ := json.Marshal(map[string]interface{}{
			"event": "external_message",
			"data": map[string]interface{}{
				"channel":   in.App,
				"thread_id": in.Focus,
				"title":     in.Title,
				"text":      in.Text,
				"page":      in.Page,
			},
		})
		delivered := s.hub.SendToExtension(in.Extension, extPayload)
		pushExtra := map[string]string{
			"sender_ext":         appNoticeSender,
			"sender_name":        in.Title,
			"app_slug":           in.App,
			"app_focus":          in.Focus,
			"channel":            in.App,
			"thread_id":          in.Focus,
			"external_channel":   in.App,
			"external_thread_id": in.Focus,
		}
		TriggerFcmPush(in.Extension, in.Title, truncateRunes(in.Text, 100), "external_message", pushExtra)
		writeJSON(w, http.StatusOK, map[string]interface{}{
			"success":         true,
			"delivered":       delivered,
			"direct_push":     true,
			"conversation_id": 0,
		})
		return
	}

	convID, created, err := openAppNoticeConversation(in.App, in.Title, in.Extension)
	if errors.Is(err, errAppNoticeMuted) {
		writeJSON(w, http.StatusOK, map[string]interface{}{"success": true, "delivered": false, "muted": true})
		return
	}
	if err != nil {
		writeInternalError(w, "Could not open the notice conversation", err)
		return
	}
	page := ""
	if in.Page {
		page = "1"
	}
	metaFields := map[string]string{"app": in.App, "page": page, "focus": in.Focus}
	if in.MobileInbox {
		metaFields["mobile_inbox"] = "1"
	}
	meta := systemMeta(metaFields)
	msg, err := SaveSystemMessage(convID, "app_notice", appNoticeSender, "", in.Text, meta)
	if err != nil {
		writeInternalError(w, "Could not save the notice", err)
		return
	}
	msg.SenderName = in.Title

	if created {
		if conv, err := GetConversationByID(convID); err == nil {
			payload, _ := json.Marshal(map[string]interface{}{"event": "group_created", "data": conv})
			s.hub.SendToExtension(in.Extension, payload)
		}
	}
	payload, _ := json.Marshal(map[string]interface{}{"event": "new_message", "data": msg})
	delivered := s.hub.SendToExtension(in.Extension, payload)
	if delivered {
		_ = MarkDelivered(convID, in.Extension, msg.ID)
	}
	pushExtra := map[string]string{
		"conversation_id":   strconv.Itoa(convID),
		"sender_ext":        appNoticeSender,
		"sender_name":       in.Title,
		"msg_id":            strconv.FormatInt(msg.ID, 10),
		"msg_type":          "system",
		"system_event":      "app_notice",
		"conversation_type": "group",
		"group_title":       in.Title,
		"app_slug":          in.App,
		"app_focus":         in.Focus,
	}
	if in.MobileInbox && in.Focus != "" {
		pushExtra["external_channel"] = in.App
		pushExtra["external_thread_id"] = in.Focus
	}
	TriggerFcmPush(in.Extension, in.Title, truncateRunes(in.Text, 100), "new_message", pushExtra)
	writeJSON(w, http.StatusOK, map[string]interface{}{
		"success":         true,
		"delivered":       delivered,
		"conversation_id": convID,
	})
}

// openAppNoticeConversation finds the app's conversation with the extension, or makes it on the
// first notice. errAppNoticeMuted when the user left it (or it was removed): it stays closed.
func openAppNoticeConversation(app, title, ext string) (int, bool, error) {
	key := appNoticeKey(app, ext)
	for attempt := 0; attempt < 2; attempt++ {
		id, created, err := openAppNoticeConversationOnce(key, title, ext)
		if err == nil || errors.Is(err, errAppNoticeMuted) || !isDuplicateKeyError(err) {
			return id, created, err
		}
		// Two first notices at the same moment: the other one made it, read it again.
	}
	return 0, false, errors.New("notice conversation could not be opened")
}

func openAppNoticeConversationOnce(key, title, ext string) (int, bool, error) {
	tx, err := db.Begin()
	if err != nil {
		return 0, false, err
	}
	defer tx.Rollback()

	var id, deleted int
	err = tx.QueryRow("SELECT id, is_deleted FROM chat_conversations WHERE direct_key = ? FOR UPDATE", key).Scan(&id, &deleted)
	if errors.Is(err, sql.ErrNoRows) {
		res, err := tx.Exec(`
			INSERT INTO chat_conversations (type, direct_key, title, avatar_url, description, created_by, created_at, updated_at, is_deleted)
			VALUES ('group', ?, ?, '', '', ?, NOW(), NOW(), 0)`, key, title, ext)
		if err != nil {
			return 0, false, err
		}
		newID, err := res.LastInsertId()
		if err != nil {
			return 0, false, err
		}
		if _, err := tx.Exec(`
			INSERT INTO chat_participants (conversation_id, extension, role, joined_at)
			VALUES (?, ?, 'member', NOW())`, newID, ext); err != nil {
			return 0, false, err
		}
		if err := tx.Commit(); err != nil {
			return 0, false, err
		}
		log.Printf("[AppNotice] conversation %d opened for extension %s", newID, ext)
		return int(newID), true, nil
	}
	if err != nil {
		return 0, false, err
	}
	if deleted != 0 {
		return 0, false, errAppNoticeMuted
	}
	var active int
	if err := tx.QueryRow("SELECT COUNT(*) FROM chat_participants WHERE conversation_id = ? AND extension = ? AND left_at IS NULL", id, ext).Scan(&active); err != nil {
		return 0, false, err
	}
	if active == 0 {
		return 0, false, errAppNoticeMuted
	}
	return id, false, tx.Commit()
}

func isDuplicateKeyError(err error) bool {
	var me *mysql.MySQLError
	return errors.As(err, &me) && me.Number == 1062
}

// isAppNoticeConversation: an app's notice conversation, where nobody writes or calls.
func isAppNoticeConversation(convID int) bool {
	if convID <= 0 || db == nil {
		return false
	}
	var key string
	if err := db.QueryRow("SELECT COALESCE(direct_key, '') FROM chat_conversations WHERE id = ?", convID).Scan(&key); err != nil {
		return false
	}
	return isAppNoticeKey(key)
}

// retireLegacyMobileInboxNotice hides any previously auto-created read-only notice group for an
// external inbox plugin (e.g. WhatsApp/Telegram/Messenger/SMS) so it no longer clutters the user's
// main chat list now that external inbox alerts go via direct external_message push/WS events.
func retireLegacyMobileInboxNotice(app, ext string) int {
	if db == nil {
		return 0
	}
	key := appNoticeKey(app, ext)
	var id int
	if err := db.QueryRow("SELECT id FROM chat_conversations WHERE direct_key = ? AND is_deleted = 0 LIMIT 1", key).Scan(&id); err != nil {
		return 0
	}
	res, err := db.Exec("UPDATE chat_conversations SET is_deleted = 1 WHERE id = ? AND is_deleted = 0", id)
	if err != nil {
		return 0
	}
	if n, _ := res.RowsAffected(); n > 0 {
		log.Printf("[AppNotice] retired legacy mobile_inbox notice conversation %d for ext %s", id, ext)
		return id
	}
	return 0
}

// retireLegacyMobileInboxConversations runs once at startup to hide any existing app_notice
// groups that belonged to mobile_inbox channels without hardcoding plugin slugs.
func retireLegacyMobileInboxConversations() {
	if db == nil {
		return
	}
	res, err := db.Exec(`
		UPDATE chat_conversations c
		SET c.is_deleted = 1
		WHERE c.direct_key LIKE 'app:%'
		  AND c.is_deleted = 0
		  AND EXISTS (
		      SELECT 1 FROM chat_messages m
		      WHERE m.conversation_id = c.id
		        AND m.system_event = 'app_notice'
		        AND m.system_meta LIKE '%"mobile_inbox":"1"%'
		  )`)
	if err != nil {
		log.Printf("[AppNotice] Could not retire legacy mobile_inbox notice conversations: %v", err)
		return
	}
	if n, _ := res.RowsAffected(); n > 0 {
		log.Printf("[AppNotice] Retired %d legacy mobile_inbox notice conversation(s) on startup", n)
	}
}
