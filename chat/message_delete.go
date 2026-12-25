package main

import (
	"context"
	"database/sql"
	"encoding/json"
	"errors"
	"fmt"
	"log"
	"net/http"
	"os"
	"path"
	"path/filepath"
	"strconv"
	"strings"
	"time"
)

// Deleting a message: only the sender can delete their own message. The row
// stays (the conversation keeps its order and the receipts their ids), it is
// marked deleted, its text and attachment fields are cleared and the attached
// file is removed from disk/S3. Every participant gets a "message_deleted" event.

// deleteWindowSettingKey: sys_settings key with how many minutes after
// sending a message can still be deleted; 0 or missing means always.
const deleteWindowSettingKey = "chat_delete_window_minutes"

// messageForDelete is what the delete rules look at.
type messageForDelete struct {
	ConversationID int
	SenderExt      string
	MsgType        string
	AttachmentURL  string
	CreatedAt      time.Time
	IsDeleted      bool
}

// checkDeleteAllowed applies the delete rules to a stored message. It returns
// nil when ext may delete it now, otherwise the error to answer with.
func checkDeleteAllowed(m *messageForDelete, ext string, windowMinutes int, now time.Time) *sendError {
	if m.MsgType == "system" {
		return &sendError{http.StatusForbidden, "System messages cannot be deleted."}
	}
	if m.SenderExt != ext {
		return &sendError{http.StatusForbidden, "You can only delete your own messages."}
	}
	if m.IsDeleted {
		return &sendError{http.StatusConflict, "The message is already deleted."}
	}
	if windowMinutes > 0 && now.Sub(m.CreatedAt) > time.Duration(windowMinutes)*time.Minute {
		return &sendError{http.StatusForbidden, "The time to delete this message has passed."}
	}
	return nil
}

// attachmentKeys maps a message attachment URL to its stored files: the file
// itself and, for an image, its thumbnail ("images/<name>", "thumbs/<name>").
// Anything that is not one of our message media paths gives no key, so a
// stored value can never make the service delete another file.
func attachmentKeys(url string) []string {
	if url == "" || !validMediaURL(url) {
		return nil
	}
	rel := canonicalMediaKey(url)
	dir, name := path.Split(rel)
	dir = strings.TrimSuffix(dir, "/")
	if name == "" || name == "." || strings.ContainsAny(name, `/\`) {
		return nil
	}
	switch dir {
	case "images":
		ext := path.Ext(name)
		thumb := strings.TrimSuffix(name, ext) + "_thumb" + ext
		return []string{"images/" + name, "thumbs/" + thumb}
	case "docs":
		return []string{"docs/" + name}
	}
	// Avatars and thumbnails are never message attachments.
	return nil
}

// avatarKeys maps a group avatar URL to its stored avatar and thumbnail keys.
func avatarKeys(url string) []string {
	if url == "" || !validMediaURL(url) {
		return nil
	}
	rel := canonicalMediaKey(url)
	dir, name := path.Split(rel)
	dir = strings.TrimSuffix(dir, "/")
	if dir != "avatars" || name == "" || name == "." || strings.ContainsAny(name, `/\`) {
		return nil
	}
	ext := path.Ext(name)
	thumb := strings.TrimSuffix(name, ext) + "_thumb" + ext
	return []string{"avatars/" + name, "thumbs/" + thumb}
}

// attachmentFilePaths: attachmentKeys as files in the local upload folder.
func attachmentFilePaths(uploadDir, url string) []string {
	var out []string
	for _, k := range attachmentKeys(url) {
		out = append(out, filepath.Join(uploadDir, filepath.FromSlash(k)))
	}
	return out
}

// deleteWindowOnReadError is the limit while the setting cannot be read.
const deleteWindowOnReadError = 5

// GetDeleteWindowMinutes reads the admin setting; 0 = no time limit.
func GetDeleteWindowMinutes() int {
	if db == nil {
		return 0
	}
	var v string
	err := db.QueryRow("SELECT setting_value FROM v_chat_settings WHERE setting_key = ? LIMIT 1", deleteWindowSettingKey).Scan(&v)
	if err == sql.ErrNoRows {
		return 0
	}
	if err != nil {
		return deleteWindowOnReadError
	}
	n, err := strconv.Atoi(strings.TrimSpace(v))
	if err != nil || n < 0 {
		return 0
	}
	return n
}

// DeleteMessage marks msgID deleted for ext and returns the conversation id,
// the time it was deleted and the attachment URL it had.
func DeleteMessage(msgID int64, ext string, windowMinutes int) (int, time.Time, string, *sendError) {
	return DeleteMessageByUser(msgID, &User{Extension: ext}, windowMinutes)
}

// DeleteMessageByUser performs atomic message deletion with conversation-first
// locking (preventing AB-BA deadlocks and last_message_text races) and audit logging.
func DeleteMessageByUser(msgID int64, user *User, windowMinutes int) (int, time.Time, string, *sendError) {
	ext := ""
	if user != nil {
		ext = user.Extension
	}
	if msgID <= 0 || ext == "" {
		return 0, time.Time{}, "", &sendError{http.StatusBadRequest, "Invalid message_id."}
	}
	if isReadOnlyUser(user) {
		return 0, time.Time{}, "", &sendError{http.StatusForbidden, "Read-only users cannot delete messages."}
	}
	if db == nil {
		return 0, time.Time{}, "", &sendError{http.StatusServiceUnavailable, "Database unavailable."}
	}

	// Resolve conversation_id before starting the transaction so we can acquire
	// locks in the canonical order: chat_conversations -> chat_messages.
	var convID int
	if err := db.QueryRow("SELECT conversation_id FROM chat_messages WHERE id = ?", msgID).Scan(&convID); err != nil {
		if errors.Is(err, sql.ErrNoRows) {
			return 0, time.Time{}, "", &sendError{http.StatusNotFound, "Message not found."}
		}
		return 0, time.Time{}, "", &sendError{http.StatusInternalServerError, "The message could not be deleted."}
	}

	tx, err := db.Begin()
	if err != nil {
		return 0, time.Time{}, "", &sendError{http.StatusInternalServerError, "The message could not be deleted."}
	}
	defer tx.Rollback()

	// Canonical lock #1: conversation row (serializes preview updates with SaveMessage).
	var isDeletedConv int
	if err := tx.QueryRow("SELECT is_deleted FROM chat_conversations WHERE id = ? FOR UPDATE", convID).Scan(&isDeletedConv); err != nil {
		if errors.Is(err, sql.ErrNoRows) {
			return 0, time.Time{}, "", &sendError{http.StatusNotFound, "Message not found."}
		}
		return 0, time.Time{}, "", &sendError{http.StatusInternalServerError, "The message could not be deleted."}
	}
	if isDeletedConv != 0 {
		return 0, time.Time{}, "", &sendError{http.StatusForbidden, "You are not a participant of this conversation."}
	}

	// Canonical lock #2: message row.
	var m messageForDelete
	var deleted int
	err = tx.QueryRow(`
		SELECT conversation_id, sender_ext, msg_type, COALESCE(attachment_url, ''), created_at, is_deleted
		FROM chat_messages WHERE id = ? FOR UPDATE`, msgID).
		Scan(&m.ConversationID, &m.SenderExt, &m.MsgType, &m.AttachmentURL, &m.CreatedAt, &deleted)
	if err == sql.ErrNoRows {
		return 0, time.Time{}, "", &sendError{http.StatusNotFound, "Message not found."}
	}
	if err != nil {
		return 0, time.Time{}, "", &sendError{http.StatusInternalServerError, "The message could not be deleted."}
	}
	m.IsDeleted = deleted == 1

	if isPart, err := isParticipantQ(tx, m.ConversationID, ext); err != nil || !isPart {
		return 0, time.Time{}, "", &sendError{http.StatusForbidden, "You are not a participant of this conversation."}
	}
	if e := checkDeleteAllowed(&m, ext, windowMinutes, time.Now()); e != nil {
		return 0, time.Time{}, "", e
	}

	if _, err := tx.Exec(`
		UPDATE chat_messages
		SET is_deleted = 1, deleted_at = NOW(), message = '', attachment_url = NULL,
		    file_name = NULL, file_size = 0, mime_type = NULL
		WHERE id = ?`, msgID); err != nil {
		return 0, time.Time{}, "", &sendError{http.StatusInternalServerError, "The message could not be deleted."}
	}

	// Unconditionally refresh last_message_text/last_message_at from the latest
	// non-deleted message so deleting a message below an already-deleted newer
	// message can NEVER leave deleted plaintext stuck in chat_conversations.
	var prevType, prevMsg, prevFile string
	var prevAt time.Time
	err = tx.QueryRow(`
		SELECT msg_type, COALESCE(message, ''), COALESCE(file_name, ''), created_at
		FROM chat_messages
		WHERE conversation_id = ? AND is_deleted = 0
		ORDER BY id DESC
		LIMIT 1`, m.ConversationID).Scan(&prevType, &prevMsg, &prevFile, &prevAt)
	if err == nil {
		prevPreview := prevMsg
		switch prevType {
		case "image":
			prevPreview = "📷 [Photo]"
		case "file":
			prevPreview = "📎 [File] " + prevFile
		case "audio":
			prevPreview = "🎤 [Voice]"
		}
		prevPreview = truncateRunes(prevPreview, 250)
		if _, err := tx.Exec(
			"UPDATE chat_conversations SET last_message_text = ?, last_message_at = ?, updated_at = NOW() WHERE id = ?",
			prevPreview, prevAt, m.ConversationID,
		); err != nil {
			return 0, time.Time{}, "", &sendError{http.StatusInternalServerError, "The message could not be deleted."}
		}
	} else if errors.Is(err, sql.ErrNoRows) {
		if _, err := tx.Exec(
			"UPDATE chat_conversations SET last_message_text = '', updated_at = NOW() WHERE id = ?",
			m.ConversationID,
		); err != nil {
			return 0, time.Time{}, "", &sendError{http.StatusInternalServerError, "The message could not be deleted."}
		}
	} else {
		return 0, time.Time{}, "", &sendError{http.StatusInternalServerError, "The message could not be deleted."}
	}

	if err := tx.Commit(); err != nil {
		return 0, time.Time{}, "", &sendError{http.StatusInternalServerError, "The message could not be deleted."}
	}

	actorName := ext
	actorID := 0
	if user != nil {
		actorID = user.ID
		if user.FullName != "" {
			actorName = user.FullName
		} else if user.Username != "" {
			actorName = user.Username
		}
	}
	label := clipRunes(fmt.Sprintf("Message %d deleted in conversation %d by ext %s", msgID, m.ConversationID, ext), 255)
	writeChatAuditLog(actorID, actorName, "chat_message", strconv.FormatInt(msgID, 10), "delete", label)
	return m.ConversationID, time.Now(), m.AttachmentURL, nil
}

// attachmentStillUsed checks both /chat/media/<key> and /media/<key> variants
// so deleting a message under one prefix never deletes a file still referenced
// under the alternate prefix.
func attachmentStillUsed(url string) bool {
	if url == "" || db == nil {
		return false
	}
	key := canonicalMediaKey(url)
	u1 := "/chat/media/" + key
	u2 := "/media/" + key
	var one int
	err := db.QueryRow(`
		SELECT 1 FROM chat_messages WHERE attachment_url IN (?, ?) AND is_deleted = 0
		UNION ALL
		SELECT 1 FROM chat_conversations WHERE avatar_url IN (?, ?) AND is_deleted = 0
		LIMIT 1`, u1, u2, u1, u2).Scan(&one)
	if err != nil {
		if errors.Is(err, sql.ErrNoRows) {
			return false
		}
		log.Printf("[Chat] attachmentStillUsed query error for %s: %v", url, err)
		return true
	}
	return true
}

// removeAttachmentFiles deletes an attachment and its thumbnail from disk.
func removeAttachmentFiles(uploadDir, url string) {
	for _, p := range attachmentFilePaths(uploadDir, url) {
		if err := os.Remove(p); err != nil && !os.IsNotExist(err) {
			log.Printf("[Chat] Could not remove attachment file %s: %v", p, err)
		}
	}
}

func removeKeysFromDisk(uploadDir string, keys []string) {
	if uploadDir == "" {
		return
	}
	for _, k := range keys {
		p := filepath.Join(uploadDir, filepath.FromSlash(k))
		if err := os.Remove(p); err != nil && !os.IsNotExist(err) {
			log.Printf("[Chat] Could not remove media file %s: %v", p, err)
		}
	}
}

// removeUnusedAttachment deletes the file behind url unless a message or group
// picture still uses it, using a bounded timeout so slow S3 never stalls WS loops.
func (h *Hub) removeUnusedAttachment(url string) {
	if url == "" || attachmentStillUsed(url) {
		return
	}
	keys := attachmentKeys(url)
	if len(keys) == 0 {
		return
	}
	if h.storage != nil {
		ctx, cancel := context.WithTimeout(context.Background(), 15*time.Second)
		defer cancel()
		h.storage.Remove(ctx, keys)
	} else {
		removeAttachmentFiles(h.uploadDir, url)
	}
}

// removeUnusedAvatar deletes a replaced group avatar (and its thumbnail) when
// no active group references it anymore.
func (h *Hub) removeUnusedAvatar(url string) {
	if url == "" || attachmentStillUsed(url) {
		return
	}
	keys := avatarKeys(url)
	if len(keys) == 0 {
		return
	}
	if h.storage != nil {
		ctx, cancel := context.WithTimeout(context.Background(), 15*time.Second)
		defer cancel()
		h.storage.Remove(ctx, keys)
	} else {
		removeKeysFromDisk(h.uploadDir, keys)
	}
}

// DeleteMessage is the one delete path behind POST /api/messages/delete and
// the "delete_message" WebSocket action.
func (h *Hub) DeleteMessage(user *User, msgID int64) (map[string]interface{}, *sendError) {
	convID, deletedAt, attachmentURL, e := DeleteMessageByUser(msgID, user, GetDeleteWindowMinutes())
	if e != nil {
		return nil, e
	}

	h.removeUnusedAttachment(attachmentURL)

	data := map[string]interface{}{
		"conversation_id": convID,
		"message_id":      msgID,
		"deleted_at":      fmtTime(deletedAt),
	}
	payload, _ := json.Marshal(map[string]interface{}{
		"event": "message_deleted",
		"data":  data,
	})
	h.BroadcastToConversation(convID, payload, "")
	return data, nil
}

func (c *Client) handleDeleteMessage(in *InMessage) {
	if _, err := c.hub.DeleteMessage(c.user, in.MessageID); err != nil {
		log.Printf("[WS] Delete from %s rejected: %s", c.user.Extension, err.msg)
	}
}

// POST /chat/api/messages/delete {"message_id": 123}
func (s *Server) HandleDeleteMessage(w http.ResponseWriter, r *http.Request, user *User) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "Invalid request method.")
		return
	}
	if isReadOnlyUser(user) {
		writeJSONError(w, http.StatusForbidden, "Read-only users cannot delete messages.")
		return
	}
	if !s.allowUserAction("delete", user.Extension, 0.5, 10) {
		writeJSONError(w, http.StatusTooManyRequests, "Too many requests.")
		return
	}
	r.Body = http.MaxBytesReader(w, r.Body, 64*1024)
	var body struct {
		MessageID int64 `json:"message_id"`
	}
	if err := json.NewDecoder(r.Body).Decode(&body); err != nil || body.MessageID <= 0 {
		writeJSONError(w, http.StatusBadRequest, "Invalid message_id.")
		return
	}
	data, e := s.hub.DeleteMessage(user, body.MessageID)
	if e != nil {
		writeJSONError(w, e.status, e.msg)
		return
	}
	writeJSON(w, http.StatusOK, map[string]interface{}{
		"success": true,
		"data":    data,
	})
}
