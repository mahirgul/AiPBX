package main

import (
	"bytes"
	"database/sql"
	"encoding/json"
	"errors"
	"fmt"
	"log"
	"net"
	"path"
	"strings"
	"time"
	"unicode/utf8"

	"github.com/go-sql-driver/mysql"
)

var db *sql.DB

type User struct {
	ID        int    `json:"id"`
	Username  string `json:"username"`
	Extension string `json:"extension"`
	FullName  string `json:"full_name"`
	Role      string `json:"role"`
	IsActive  bool   `json:"is_active"`
	// Token revocation counter (v_chat_users.token_epoch); used only in signature verification.
	TokenEpoch int64 `json:"-"`
}

type Conversation struct {
	ID              int           `json:"id"`
	Type            string        `json:"type"`
	DirectKey       string        `json:"direct_key,omitempty"`
	Title           string        `json:"title,omitempty"`
	AvatarURL       string        `json:"avatar_url,omitempty"`
	Description     string        `json:"description,omitempty"`
	CreatedBy       string        `json:"created_by"`
	LastMessageText string        `json:"last_message_text,omitempty"`
	LastMessageAt   *string       `json:"last_message_at,omitempty"`
	LastSystemEvent string        `json:"last_system_event,omitempty"`
	LastSystemMeta  string        `json:"last_system_meta,omitempty"`
	CreatedAt       string        `json:"created_at"`
	UnreadCount     int           `json:"unread_count"`
	TargetExt       string        `json:"target_ext,omitempty"`
	TargetName      string        `json:"target_name,omitempty"`
	TargetOnline    bool          `json:"target_online,omitempty"`
	MemberCount     int           `json:"member_count,omitempty"`
	OnlineCount     int           `json:"online_count,omitempty"`
	MyRole          string        `json:"my_role,omitempty"`
	Participants    []Participant `json:"participants,omitempty"`
}

type Participant struct {
	Extension string `json:"extension"`
	FullName  string `json:"full_name"`
	Role      string `json:"role"`
	IsOnline  bool   `json:"is_online"`
	JoinedAt  string `json:"joined_at"`
}

type Message struct {
	ID             int64  `json:"id"`
	ConversationID int    `json:"conversation_id"`
	SenderExt      string `json:"sender_ext"`
	SenderName     string `json:"sender_name"`
	MsgType        string `json:"msg_type"`
	Message        string `json:"message"`
	AttachmentURL  string `json:"attachment_url,omitempty"`
	FileName       string `json:"file_name,omitempty"`
	FileSize       int    `json:"file_size,omitempty"`
	MimeType       string `json:"mime_type,omitempty"`
	SystemEvent    string `json:"system_event,omitempty"`
	SystemMeta     string `json:"system_meta,omitempty"`
	CreatedAt      string `json:"created_at"`
	IsMe           bool   `json:"is_me,omitempty"`
	Status         string `json:"status,omitempty"`
	IsDeleted      bool   `json:"is_deleted,omitempty"`
}

type Contact struct {
	Extension   string `json:"extension"`
	FullName    string `json:"full_name"`
	Role        string `json:"role"`
	IsOnline    bool   `json:"is_online"`
	UnreadCount int    `json:"unread_count"`
}

const timeLayout = "2006-01-02 15:04:05"

var displayLoc = time.Local

func fmtTime(t time.Time) string {
	return t.In(displayLoc).Format(timeLayout)
}

func truncateRunes(s string, max int) string {
	if utf8.RuneCountInString(s) <= max {
		return s
	}
	r := []rune(s)
	if max <= 3 {
		return string(r[:max])
	}
	return string(r[:max-3]) + "..."
}

func clipRunes(s string, max int) string {
	if utf8.RuneCountInString(s) <= max {
		return s
	}
	return string([]rune(s)[:max])
}

func marshalNoHTMLEscape(v interface{}) string {
	var buf bytes.Buffer
	enc := json.NewEncoder(&buf)
	enc.SetEscapeHTML(false)
	if err := enc.Encode(v); err != nil {
		return "{}"
	}
	return strings.TrimSuffix(buf.String(), "\n")
}

// systemMeta builds valid JSON without HTML-escaping expansion (<, >, &).
func systemMeta(fields map[string]string) string {
	return boundedSystemMeta(fields, 250)
}

// boundedSystemMeta builds valid JSON guaranteed to fit within maxRunes by
// shortening variable-length values BEFORE encoding (never slicing raw JSON).
func boundedSystemMeta(fields map[string]string, maxRunes int) string {
	copied := make(map[string]string, len(fields))
	for k, v := range fields {
		copied[k] = stripNUL(v)
	}
	encoded := marshalNoHTMLEscape(copied)
	if utf8.RuneCountInString(encoded) <= maxRunes {
		return encoded
	}
	for _, shrinkKey := range []string{"target_name", "actor_name", "target", "value"} {
		if val, ok := copied[shrinkKey]; ok && val != "" {
			for limit := min(utf8.RuneCountInString(val), maxRunes); limit >= 0; limit -= 10 {
				copied[shrinkKey] = clipRunes(val, limit)
				encoded = marshalNoHTMLEscape(copied)
				if utf8.RuneCountInString(encoded) <= maxRunes {
					return encoded
				}
			}
			copied[shrinkKey] = ""
			encoded = marshalNoHTMLEscape(copied)
			if utf8.RuneCountInString(encoded) <= maxRunes {
				return encoded
			}
		}
	}
	if actor, ok := copied["actor"]; ok {
		return marshalNoHTMLEscape(map[string]string{"actor": clipRunes(actor, 32)})
	}
	return "{}"
}

func writeChatAuditLog(userID int, actorName, entityType, entityID, action, label string) {
	if db == nil {
		return
	}
	label = clipRunes(stripNUL(label), 255)
	actorName = clipRunes(stripNUL(actorName), 100)
	var uid interface{}
	if userID > 0 {
		uid = userID
	}
	if _, err := db.Exec(
		"INSERT INTO sys_audit_log (domain, entity_type, entity_id, entity_label, action, user_id, username, created_at) VALUES ('chat', ?, ?, ?, ?, ?, ?, NOW())",
		entityType, entityID, label, action, uid, actorName,
	); err != nil {
		log.Printf("[Audit] Failed writing sys_audit_log (%s/%s/%s): %v", entityType, entityID, action, err)
	}
}

func dbAddr(cfg *Config) string {
	host := strings.TrimSpace(cfg.DBHost)
	if host == "" {
		host = "localhost"
	}
	if _, _, err := net.SplitHostPort(host); err == nil {
		return host
	}
	port := strings.TrimSpace(cfg.DBPort)
	if port == "" {
		port = "3306"
	}
	return net.JoinHostPort(host, port)
}

func InitDB(cfg *Config) error {
	if loc, err := time.LoadLocation(cfg.Timezone); err == nil {
		displayLoc = loc
	} else {
		log.Printf("[DB] Unknown TIMEZONE %q, falling back to system local time: %v", cfg.Timezone, err)
	}

	dsnCfg := mysql.NewConfig()
	dsnCfg.User = cfg.DBUser
	dsnCfg.Passwd = cfg.DBPass
	dsnCfg.Net = "tcp"
	dsnCfg.Addr = dbAddr(cfg)
	dsnCfg.DBName = cfg.DBName
	dsnCfg.Collation = "utf8mb4_general_ci"
	dsnCfg.ParseTime = true
	dsnCfg.Loc = time.Local
	dsnCfg.Params = map[string]string{"charset": "utf8mb4"}
	dsn := dsnCfg.FormatDSN()

	var err error
	db, err = sql.Open("mysql", dsn)
	if err != nil {
		return err
	}

	db.SetMaxOpenConns(25)
	db.SetMaxIdleConns(5)
	db.SetConnMaxLifetime(5 * time.Minute)

	if err := db.Ping(); err != nil {
		return fmt.Errorf("DB ping failed: %w", err)
	}

	log.Println("[DB] Connected to MariaDB successfully")
	return nil
}

func GetUserByID(id int) (*User, error) {
	if db == nil {
		return nil, fmt.Errorf("database not connected")
	}
	row := db.QueryRow("SELECT id, username, COALESCE(extension, ''), COALESCE(full_name, ''), role, is_active, token_epoch FROM v_chat_users WHERE id = ? AND is_active = 1 AND is_device = 0 AND role != 'fax_user' LIMIT 1", id)
	var u User
	var active int
	err := row.Scan(&u.ID, &u.Username, &u.Extension, &u.FullName, &u.Role, &active, &u.TokenEpoch)
	if err != nil {
		return nil, err
	}
	if u.Role == "fax_user" {
		return nil, fmt.Errorf("fax_user cannot use chat")
	}
	u.IsActive = active == 1
	if u.FullName == "" {
		u.FullName = u.Username
	}
	return &u, nil
}

func GetUserByExt(ext string) (*User, error) {
	row := db.QueryRow("SELECT id, username, COALESCE(extension, ''), COALESCE(full_name, ''), role, is_active FROM v_chat_users WHERE extension = ? AND is_active = 1 AND is_device = 0 LIMIT 1", ext)
	var u User
	var active int
	err := row.Scan(&u.ID, &u.Username, &u.Extension, &u.FullName, &u.Role, &active)
	if err != nil {
		return nil, err
	}
	u.IsActive = active == 1
	if u.FullName == "" {
		u.FullName = u.Username
	}
	return &u, nil
}

func getUserNameTx(tx *sql.Tx, ext string) string {
	var fullName, username string
	err := tx.QueryRow("SELECT COALESCE(full_name, ''), username FROM v_chat_users WHERE extension = ? AND is_active = 1 AND is_device = 0 LIMIT 1", ext).Scan(&fullName, &username)
	if err != nil {
		return ext
	}
	if fullName != "" {
		return fullName
	}
	if username != "" {
		return username
	}
	return ext
}

func GetContacts(currentExt string) ([]Contact, error) {
	query := `
		SELECT u.extension, COALESCE(u.full_name, u.username), u.role,
		       COALESCE((
		           SELECT COUNT(m.id)
		           FROM chat_participants p
		           JOIN chat_conversations c ON c.id = p.conversation_id AND c.type = 'direct' AND c.is_deleted = 0
		           JOIN chat_participants p2 ON p2.conversation_id = c.id AND p2.extension = u.extension
		           JOIN chat_messages m ON m.conversation_id = c.id AND m.id > p.last_read_message_id AND m.sender_ext = u.extension AND m.is_deleted = 0
		           WHERE p.extension = ? AND p.left_at IS NULL
		       ), 0) AS unread_count
		FROM v_chat_users u
		WHERE u.is_active = 1 AND u.is_device = 0 AND u.extension IS NOT NULL AND u.extension != '' AND u.extension != ? AND u.role != 'fax_user'
		ORDER BY (u.extension REGEXP '^[0-9]+$') DESC, CAST(u.extension AS UNSIGNED) ASC, u.extension ASC
		LIMIT 5000
	`
	rows, err := db.Query(query, currentExt, currentExt)
	if err != nil {
		return nil, err
	}
	defer rows.Close()

	var contacts []Contact
	for rows.Next() {
		var c Contact
		if err := rows.Scan(&c.Extension, &c.FullName, &c.Role, &c.UnreadCount); err != nil {
			return nil, err
		}
		contacts = append(contacts, c)
	}
	if err := rows.Err(); err != nil {
		return nil, err
	}
	return contacts, nil
}

func getUserNameCached(ext string, cache map[string]string) string {
	ext = strings.TrimSpace(ext)
	if ext == "" {
		return ""
	}
	if name, ok := cache[ext]; ok {
		return name
	}
	name := ext
	if db != nil {
		var fullName, username string
		if err := db.QueryRow("SELECT COALESCE(full_name, ''), username FROM v_chat_users WHERE extension = ? AND is_active = 1 AND is_device = 0 ORDER BY id LIMIT 1", ext).Scan(&fullName, &username); err == nil {
			if fullName != "" {
				name = fullName
			} else if username != "" {
				name = username
			}
		}
	}
	cache[ext] = name
	return name
}

// enrichSystemEventMeta ensures group/call system_meta carries actor_name and target_name
// (including legacy DB rows written before those fields were persisted) so clients can render
// system messages in each viewer's own UI language.
func enrichSystemEventMeta(event, rawMeta, fallbackActorName string, cache map[string]string) string {
	switch event {
	case "group_created", "member_added", "member_removed", "member_left", "group_updated", "call_started":
	default:
		return rawMeta
	}
	meta := map[string]string{}
	if strings.TrimSpace(rawMeta) != "" {
		if err := json.Unmarshal([]byte(rawMeta), &meta); err != nil {
			return rawMeta
		}
	}
	changed := false
	if actor := strings.TrimSpace(meta["actor"]); actor != "" && strings.TrimSpace(meta["actor_name"]) == "" {
		if strings.TrimSpace(fallbackActorName) != "" {
			meta["actor_name"] = strings.TrimSpace(fallbackActorName)
		} else {
			meta["actor_name"] = getUserNameCached(actor, cache)
		}
		changed = true
	}
	if target := strings.TrimSpace(meta["target"]); target != "" && strings.TrimSpace(meta["target_name"]) == "" {
		parts := strings.Split(target, ",")
		names := make([]string, 0, len(parts))
		for _, p := range parts {
			if resolved := getUserNameCached(p, cache); resolved != "" {
				names = append(names, resolved)
			}
		}
		if len(names) > 0 {
			meta["target_name"] = strings.Join(names, ", ")
			changed = true
		}
	}
	if !changed {
		return rawMeta
	}
	return marshalNoHTMLEscape(meta)
}

func GetConversations(ext string) ([]Conversation, error) {
	query := `
		SELECT c.id, c.type, COALESCE(c.direct_key, ''), COALESCE(c.title, ''),
		       COALESCE(c.avatar_url, ''), COALESCE(c.description, ''), c.created_by,
		       COALESCE(c.last_message_text, ''), c.last_message_at, c.created_at,
		       (SELECT COUNT(*) FROM chat_messages m WHERE m.conversation_id = c.id AND m.id > p.last_read_message_id AND m.sender_ext != p.extension AND m.is_deleted = 0) AS unread_count,
		       CASE WHEN c.type = 'group' THEN '' ELSE COALESCE((SELECT p2.extension FROM chat_participants p2 WHERE p2.conversation_id = c.id AND p2.extension != p.extension AND p2.left_at IS NULL LIMIT 1), '') END AS target_ext,
		       CASE WHEN c.type = 'group' THEN '' ELSE COALESCE((SELECT COALESCE(u.full_name, u.username, p2.extension) FROM chat_participants p2 LEFT JOIN v_chat_users u ON u.id = (SELECT su.id FROM v_chat_users su WHERE su.extension = p2.extension AND su.is_active = 1 AND su.is_device = 0 ORDER BY su.id LIMIT 1) WHERE p2.conversation_id = c.id AND p2.extension != p.extension AND p2.left_at IS NULL LIMIT 1), '') END AS target_name,
		       (SELECT COUNT(*) FROM chat_participants cp WHERE cp.conversation_id = c.id AND cp.left_at IS NULL) AS member_count,
		       COALESCE(p.role, 'member') AS my_role,
		       COALESCE((SELECT m.system_event FROM chat_messages m WHERE m.conversation_id = c.id AND m.is_deleted = 0 ORDER BY m.id DESC LIMIT 1), '') AS last_system_event,
		       COALESCE((SELECT m.system_meta FROM chat_messages m WHERE m.conversation_id = c.id AND m.is_deleted = 0 ORDER BY m.id DESC LIMIT 1), '') AS last_system_meta
		FROM chat_conversations c
		JOIN chat_participants p ON c.id = p.conversation_id
		WHERE p.extension = ? AND p.left_at IS NULL AND c.is_deleted = 0
		ORDER BY COALESCE(c.last_message_at, c.created_at) DESC
		LIMIT 500
	`
	rows, err := db.Query(query, ext)
	if err != nil {
		return nil, err
	}
	defer rows.Close()

	var convs []Conversation
	for rows.Next() {
		var cv Conversation
		var lastMsgAt sql.NullTime
		var createdAt time.Time
		err := rows.Scan(
			&cv.ID, &cv.Type, &cv.DirectKey, &cv.Title,
			&cv.AvatarURL, &cv.Description, &cv.CreatedBy,
			&cv.LastMessageText, &lastMsgAt, &createdAt,
			&cv.UnreadCount, &cv.TargetExt, &cv.TargetName,
			&cv.MemberCount, &cv.MyRole,
			&cv.LastSystemEvent, &cv.LastSystemMeta,
		)
		if err != nil {
			return nil, err
		}
		cv.CreatedAt = fmtTime(createdAt)
		if lastMsgAt.Valid {
			tStr := fmtTime(lastMsgAt.Time)
			cv.LastMessageAt = &tStr
		}
		convs = append(convs, cv)
	}
	if err := rows.Err(); err != nil {
		return nil, err
	}
	nameCache := map[string]string{}
	for i := range convs {
		if convs[i].LastSystemEvent != "" {
			convs[i].LastSystemMeta = enrichSystemEventMeta(convs[i].LastSystemEvent, convs[i].LastSystemMeta, "", nameCache)
		}
	}
	return convs, nil
}

var errNotChatUser = errors.New("Invalid or inactive user extension")
var errNotParticipant = errors.New("not an active participant")

type userError string

func (e userError) Error() string { return string(e) }

func GetOrCreateDirectConversation(ext1, ext2, creatorExt string) (*Conversation, error) {
	if ext1 == ext2 {
		return nil, userError("You cannot start a conversation with yourself")
	}

	for _, ext := range []string{ext1, ext2} {
		u, err := GetUserByExt(ext)
		if err != nil || u == nil || !u.IsActive || u.Role == "fax_user" {
			return nil, fmt.Errorf("%w: %s", errNotChatUser, ext)
		}
	}

	directKey := ext1 + ":" + ext2
	if ext1 > ext2 {
		directKey = ext2 + ":" + ext1
	}

	var cv Conversation
	var lastMsgAt sql.NullTime
	var createdAt time.Time
	err := db.QueryRow(`
		SELECT id, type, direct_key, COALESCE(title, ''), created_by,
		       COALESCE(last_message_text, ''), last_message_at, created_at
		FROM chat_conversations
		WHERE direct_key = ? AND is_deleted = 0
		LIMIT 1
	`, directKey).Scan(&cv.ID, &cv.Type, &cv.DirectKey, &cv.Title, &cv.CreatedBy,
		&cv.LastMessageText, &lastMsgAt, &createdAt)

	if err == nil {
		_, _ = db.Exec("UPDATE chat_participants SET left_at = NULL WHERE conversation_id = ? AND extension IN (?, ?)", cv.ID, ext1, ext2)

		cv.CreatedAt = fmtTime(createdAt)
		if lastMsgAt.Valid {
			tStr := fmtTime(lastMsgAt.Time)
			cv.LastMessageAt = &tStr
		}
		targetExt := ext2
		if creatorExt == ext2 {
			targetExt = ext1
		}
		cv.TargetExt = targetExt
		if targetUser, _ := GetUserByExt(targetExt); targetUser != nil {
			cv.TargetName = targetUser.FullName
		}
		cv.MemberCount = 2
		cv.MyRole = "member"
		return &cv, nil
	}

	tx, err := db.Begin()
	if err != nil {
		return nil, err
	}
	defer tx.Rollback()

	res, err := tx.Exec(`
		INSERT INTO chat_conversations (type, direct_key, created_by, created_at, updated_at, is_deleted)
		VALUES ('direct', ?, ?, NOW(), NOW(), 0)
	`, directKey, creatorExt)
	if err != nil {
		tx.Rollback()
		var exists int
		if db.QueryRow("SELECT 1 FROM chat_conversations WHERE direct_key = ? AND is_deleted = 0 LIMIT 1", directKey).Scan(&exists) == nil {
			return GetOrCreateDirectConversation(ext1, ext2, creatorExt)
		}
		return nil, err
	}

	convID, err := res.LastInsertId()
	if err != nil {
		return nil, err
	}

	_, err = tx.Exec(`
		INSERT INTO chat_participants (conversation_id, extension, role, joined_at)
		VALUES (?, ?, 'member', NOW()), (?, ?, 'member', NOW())
	`, convID, ext1, convID, ext2)
	if err != nil {
		return nil, err
	}

	if err := tx.Commit(); err != nil {
		return nil, err
	}

	cv.ID = int(convID)
	cv.Type = "direct"
	cv.DirectKey = directKey
	cv.CreatedBy = creatorExt
	cv.CreatedAt = fmtTime(time.Now())
	cv.MemberCount = 2
	cv.MyRole = "member"

	targetExt := ext2
	if creatorExt == ext2 {
		targetExt = ext1
	}
	cv.TargetExt = targetExt
	if targetUser, _ := GetUserByExt(targetExt); targetUser != nil {
		cv.TargetName = targetUser.FullName
	}

	return &cv, nil
}

func GetMessages(convID int, limit int, beforeID int64) ([]Message, error) {
	if limit <= 0 || limit > 100 {
		limit = 50
	}

	var rows *sql.Rows
	var err error

	if beforeID > 0 {
		query := `
			SELECT m.id, m.conversation_id, m.sender_ext, COALESCE(u.full_name, u.username, m.sender_ext) AS sender_name,
			       m.msg_type, COALESCE(m.message, ''), COALESCE(m.attachment_url, ''),
			       COALESCE(m.file_name, ''), m.file_size, COALESCE(m.mime_type, ''),
			       COALESCE(m.system_event, ''), COALESCE(m.system_meta, ''), m.created_at, m.is_deleted
			FROM chat_messages m
			LEFT JOIN v_chat_users u ON u.id = (
                SELECT su.id FROM v_chat_users su WHERE su.extension = m.sender_ext
                    AND su.is_active = 1 AND su.is_device = 0 ORDER BY su.id LIMIT 1
            )
			WHERE m.conversation_id = ? AND m.id < ?
			ORDER BY m.id DESC
			LIMIT ?
		`
		rows, err = db.Query(query, convID, beforeID, limit)
	} else {
		query := `
			SELECT m.id, m.conversation_id, m.sender_ext, COALESCE(u.full_name, u.username, m.sender_ext) AS sender_name,
			       m.msg_type, COALESCE(m.message, ''), COALESCE(m.attachment_url, ''),
			       COALESCE(m.file_name, ''), m.file_size, COALESCE(m.mime_type, ''),
			       COALESCE(m.system_event, ''), COALESCE(m.system_meta, ''), m.created_at, m.is_deleted
			FROM chat_messages m
			LEFT JOIN v_chat_users u ON u.id = (
                SELECT su.id FROM v_chat_users su WHERE su.extension = m.sender_ext
                    AND su.is_active = 1 AND su.is_device = 0 ORDER BY su.id LIMIT 1
            )
			WHERE m.conversation_id = ?
			ORDER BY m.id DESC
			LIMIT ?
		`
		rows, err = db.Query(query, convID, limit)
	}

	if err != nil {
		return nil, err
	}
	defer rows.Close()

	var list []Message
	for rows.Next() {
		var m Message
		var createdAt time.Time
		err := rows.Scan(
			&m.ID, &m.ConversationID, &m.SenderExt, &m.SenderName,
			&m.MsgType, &m.Message, &m.AttachmentURL,
			&m.FileName, &m.FileSize, &m.MimeType,
			&m.SystemEvent, &m.SystemMeta, &createdAt, &m.IsDeleted,
		)
		if err != nil {
			return nil, err
		}
		m.CreatedAt = fmtTime(createdAt)
		list = append(list, m)
	}
	if err := rows.Err(); err != nil {
		return nil, err
	}

	nameCache := map[string]string{}
	for i := range list {
		if list[i].SystemEvent != "" {
			list[i].SystemMeta = enrichSystemEventMeta(list[i].SystemEvent, list[i].SystemMeta, list[i].SenderName, nameCache)
		}
	}

	for i, j := 0, len(list)-1; i < j; i, j = i+1, j-1 {
		list[i], list[j] = list[j], list[i]
	}

	return list, nil
}

func SaveMessage(convID int, senderExt, msgType, message, attachmentURL, fileName string, fileSize int, mimeType string) (*Message, error) {
	tx, err := db.Begin()
	if err != nil {
		return nil, err
	}
	defer tx.Rollback()

	// Canonical lock #1: conversation row (serializes with DeleteMessage / group mutations).
	var isDeleted int
	if err := tx.QueryRow("SELECT is_deleted FROM chat_conversations WHERE id = ? FOR UPDATE", convID).Scan(&isDeleted); err != nil || isDeleted != 0 {
		return nil, errNotParticipant
	}
	if ok, perr := isParticipantQ(tx, convID, senderExt); perr != nil || !ok {
		return nil, errNotParticipant
	}

	clippedName := clipRunes(stripNUL(fileName), 250)
	clippedMime := clipRunes(stripNUL(mimeType), 100)
	if fileSize < 0 {
		fileSize = 0
	}
	res, err := tx.Exec(`
		INSERT INTO chat_messages (conversation_id, sender_ext, msg_type, message, attachment_url, file_name, file_size, mime_type, created_at)
		VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
	`, convID, senderExt, msgType, message, attachmentURL, clippedName, fileSize, clippedMime)
	if err != nil {
		return nil, err
	}

	msgID, err := res.LastInsertId()
	if err != nil {
		return nil, err
	}

	lastPreview := message
	if msgType == "image" {
		lastPreview = "📷 [Fotoğraf]"
	} else if msgType == "file" {
		lastPreview = "📎 [Dosya] " + clippedName
	} else if msgType == "audio" {
		lastPreview = "🎤 [Ses Kaydı]"
	}
	lastPreview = truncateRunes(lastPreview, 250)

	_, err = tx.Exec(`
		UPDATE chat_conversations
		SET last_message_text = ?, last_message_at = NOW(), updated_at = NOW()
		WHERE id = ?
	`, lastPreview, convID)
	if err != nil {
		return nil, err
	}

	// Monotonic cursor update so concurrent sends cannot regress last_read_message_id.
	_, _ = tx.Exec(`
		UPDATE chat_participants
		SET last_read_message_id = GREATEST(last_read_message_id, ?),
		    last_delivered_message_id = GREATEST(last_delivered_message_id, ?)
		WHERE conversation_id = ? AND extension = ?
	`, msgID, msgID, convID, senderExt)

	senderName := getUserNameTx(tx, senderExt)
	if err := tx.Commit(); err != nil {
		return nil, err
	}

	return &Message{
		ID:             msgID,
		ConversationID: convID,
		SenderExt:      senderExt,
		SenderName:     senderName,
		MsgType:        msgType,
		Message:        message,
		AttachmentURL:  attachmentURL,
		FileName:       clippedName,
		FileSize:       fileSize,
		MimeType:       clippedMime,
		CreatedAt:      fmtTime(time.Now()),
	}, nil
}

// MarkConversationAsRead clamps lastMsgID to [0, MAX(id)] so a client cannot
// poison unread/read markers by sending MaxInt64. Returns the clamped ID.
func MarkConversationAsRead(convID int, ext string, lastMsgID int64) (int64, error) {
	var maxID int64
	if err := db.QueryRow("SELECT COALESCE(MAX(id), 0) FROM chat_messages WHERE conversation_id = ?", convID).Scan(&maxID); err != nil {
		return 0, err
	}
	if lastMsgID <= 0 || lastMsgID > maxID {
		lastMsgID = maxID
	}

	_, err := db.Exec(`
		UPDATE chat_participants
		SET last_read_message_id = GREATEST(last_read_message_id, ?),
		    last_delivered_message_id = GREATEST(last_delivered_message_id, ?)
		WHERE conversation_id = ? AND extension = ?
	`, lastMsgID, lastMsgID, convID, ext)
	return lastMsgID, err
}

func MarkDelivered(convID int, ext string, msgID int64) error {
	_, err := db.Exec(`
		UPDATE chat_participants
		SET last_delivered_message_id = GREATEST(last_delivered_message_id, ?)
		WHERE conversation_id = ? AND extension = ?
	`, msgID, convID, ext)
	return err
}

// MarkAllDelivered marks messages delivered across active (non-deleted) conversations only.
func MarkAllDelivered(ext string) ([]int, error) {
	rows, err := db.Query(`
		SELECT p.conversation_id, MAX(m.id)
		FROM chat_participants p
		JOIN chat_conversations c ON c.id = p.conversation_id AND c.is_deleted = 0
		JOIN chat_messages m ON m.conversation_id = p.conversation_id AND m.id > p.last_delivered_message_id
		WHERE p.extension = ? AND p.left_at IS NULL
		GROUP BY p.conversation_id
	`, ext)
	if err != nil {
		return nil, err
	}
	type mark struct {
		conv int
		upto int64
	}
	var marks []mark
	for rows.Next() {
		var m mark
		if err := rows.Scan(&m.conv, &m.upto); err == nil {
			marks = append(marks, m)
		}
	}
	rows.Close()

	var changed []int
	for _, m := range marks {
		if MarkDelivered(m.conv, ext, m.upto) == nil {
			changed = append(changed, m.conv)
		}
	}
	return changed, nil
}

// GetAllReceipts computes (readUpto, deliveredUpto) for EVERY active participant
// in convID using a SINGLE SQL query (O(N) in memory instead of N+1 queries).
func GetAllReceipts(convID int) (map[string][2]int64, error) {
	if db == nil {
		return nil, fmt.Errorf("database not connected")
	}
	rows, err := db.Query(`
		SELECT extension, last_read_message_id, last_delivered_message_id
		FROM chat_participants
		WHERE conversation_id = ? AND left_at IS NULL
	`, convID)
	if err != nil {
		return nil, err
	}
	defer rows.Close()

	type row struct {
		ext  string
		read int64
		del  int64
	}
	var all []row
	for rows.Next() {
		var r row
		if err := rows.Scan(&r.ext, &r.read, &r.del); err != nil {
			return nil, err
		}
		all = append(all, r)
	}
	if err := rows.Err(); err != nil {
		return nil, err
	}

	out := make(map[string][2]int64, len(all))
	if len(all) <= 1 {
		for _, r := range all {
			out[r.ext] = [2]int64{0, 0}
		}
		return out, nil
	}

	// Track smallest & second-smallest across all active members for read & delivered.
	minR1, minR2, idxR1 := all[0].read, int64(0), 0
	minD1, minD2, idxD1 := all[0].del, int64(0), 0
	hasR2, hasD2 := false, false
	for i := 1; i < len(all); i++ {
		if all[i].read < minR1 {
			minR2, hasR2 = minR1, true
			minR1, idxR1 = all[i].read, i
		} else if !hasR2 || all[i].read < minR2 {
			minR2, hasR2 = all[i].read, true
		}

		if all[i].del < minD1 {
			minD2, hasD2 = minD1, true
			minD1, idxD1 = all[i].del, i
		} else if !hasD2 || all[i].del < minD2 {
			minD2, hasD2 = all[i].del, true
		}
	}

	for i, r := range all {
		readOther := minR1
		if i == idxR1 {
			readOther = minR2
		}
		delOther := minD1
		if i == idxD1 {
			delOther = minD2
		}
		out[r.ext] = [2]int64{readOther, delOther}
	}
	return out, nil
}

func GetReceipts(convID int, viewerExt string) (readUpto, deliveredUpto int64, err error) {
	var r, d sql.NullInt64
	err = db.QueryRow(`
		SELECT MIN(last_read_message_id), MIN(last_delivered_message_id)
		FROM chat_participants
		WHERE conversation_id = ? AND extension <> ? AND left_at IS NULL
	`, convID, viewerExt).Scan(&r, &d)
	return r.Int64, d.Int64, err
}

func MessageStatus(id, readUpto, deliveredUpto int64) string {
	switch {
	case readUpto > 0 && id <= readUpto:
		return "read"
	case deliveredUpto > 0 && id <= deliveredUpto:
		return "delivered"
	default:
		return "sent"
	}
}

func GetParticipants(convID int) ([]string, error) {
	rows, err := db.Query("SELECT extension FROM chat_participants WHERE conversation_id = ? AND left_at IS NULL", convID)
	if err != nil {
		return nil, err
	}
	defer rows.Close()

	var exts []string
	for rows.Next() {
		var ext string
		if err := rows.Scan(&ext); err != nil {
			return nil, err
		}
		exts = append(exts, ext)
	}
	if err := rows.Err(); err != nil {
		return nil, err
	}
	return exts, nil
}

func IsParticipant(convID int, ext string) (bool, error) {
	if db == nil {
		return false, nil
	}
	return isParticipantQ(db, convID, ext)
}

type rowQuerier interface {
	QueryRow(query string, args ...any) *sql.Row
}

func isParticipantQ(q rowQuerier, convID int, ext string) (bool, error) {
	if convID <= 0 || ext == "" {
		return false, nil
	}
	var exists int
	err := q.QueryRow(`
		SELECT 1 FROM chat_participants p
		JOIN chat_conversations c ON c.id = p.conversation_id AND c.is_deleted = 0
		WHERE p.conversation_id = ? AND p.extension = ? AND p.left_at IS NULL
		LIMIT 1`, convID, ext).Scan(&exists)
	if err == sql.ErrNoRows {
		return false, nil
	}
	if err != nil {
		return false, err
	}
	return true, nil
}

func isGroupAdminQ(q rowQuerier, convID int, ext string) (bool, error) {
	if convID <= 0 || ext == "" {
		return false, nil
	}
	var exists int
	err := q.QueryRow(`
		SELECT 1 FROM chat_participants p
		JOIN chat_conversations c ON c.id = p.conversation_id AND c.type = 'group' AND c.is_deleted = 0
		WHERE p.conversation_id = ? AND p.extension = ? AND p.role = 'admin' AND p.left_at IS NULL
		LIMIT 1`, convID, ext).Scan(&exists)
	if err == sql.ErrNoRows {
		return false, nil
	}
	if err != nil {
		return false, err
	}
	return true, nil
}

// CanAccessAttachment checks whether the media key (e.g. "images/1_a.jpg" or
// "thumbs/1_a_thumb.jpg") or bare filename belongs to an active conversation of ext.
// Uses sargable exact IN (...) URL matching so idx_chat_msg_attachment is used.
func CanAccessAttachment(keyOrName, ext string) (bool, error) {
	if keyOrName == "" || ext == "" || db == nil {
		return false, nil
	}
	var msgURLs, avatarURLs []string
	if strings.Contains(keyOrName, "/") && validMediaKey(keyOrName) {
		dir, name := path.Split(keyOrName)
		dir = strings.TrimSuffix(dir, "/")
		switch dir {
		case "images", "docs":
			msgURLs = []string{"/chat/media/" + dir + "/" + name, "/media/" + dir + "/" + name}
		case "avatars":
			avatarURLs = []string{"/chat/media/avatars/" + name, "/media/avatars/" + name}
		case "thumbs":
			orig := strings.Replace(name, "_thumb.", ".", 1)
			msgURLs = []string{"/chat/media/images/" + orig, "/media/images/" + orig}
			avatarURLs = []string{"/chat/media/avatars/" + orig, "/media/avatars/" + orig}
		}
	} else {
		orig := strings.Replace(keyOrName, "_thumb.", ".", 1)
		msgURLs = []string{
			"/chat/media/images/" + orig, "/media/images/" + orig,
			"/chat/media/docs/" + orig, "/media/docs/" + orig,
		}
		avatarURLs = []string{
			"/chat/media/avatars/" + orig, "/media/avatars/" + orig,
		}
	}

	var one int
	if len(msgURLs) > 0 {
		ph := "?" + strings.Repeat(",?", len(msgURLs)-1)
		args := make([]any, 0, len(msgURLs)+1)
		args = append(args, ext)
		for _, u := range msgURLs {
			args = append(args, u)
		}
		err := db.QueryRow(`
			SELECT 1 FROM chat_messages m
			JOIN chat_participants p ON p.conversation_id = m.conversation_id AND p.extension = ? AND p.left_at IS NULL
			JOIN chat_conversations mc ON mc.id = m.conversation_id AND mc.is_deleted = 0
			WHERE m.is_deleted = 0 AND m.attachment_url IN (`+ph+`)
			LIMIT 1`, args...).Scan(&one)
		if err == nil {
			return true, nil
		}
		if err != sql.ErrNoRows {
			return false, err
		}
	}
	if len(avatarURLs) > 0 {
		ph := "?" + strings.Repeat(",?", len(avatarURLs)-1)
		args := make([]any, 0, len(avatarURLs)+1)
		args = append(args, ext)
		for _, u := range avatarURLs {
			args = append(args, u)
		}
		err := db.QueryRow(`
			SELECT 1 FROM chat_conversations c
			JOIN chat_participants p ON p.conversation_id = c.id AND p.extension = ? AND p.left_at IS NULL
			WHERE c.is_deleted = 0 AND c.avatar_url IN (`+ph+`)
			LIMIT 1`, args...).Scan(&one)
		if err == nil {
			return true, nil
		}
		if err != sql.ErrNoRows {
			return false, err
		}
	}
	return false, nil
}

func GetConversationByID(convID int) (*Conversation, error) {
	if convID <= 0 || db == nil {
		return nil, userError("Invalid conversation ID")
	}
	var cv Conversation
	var lastMsgAt sql.NullTime
	var createdAt time.Time
	err := db.QueryRow(`
		SELECT id, type, COALESCE(direct_key, ''), COALESCE(title, ''), COALESCE(avatar_url, ''),
		       COALESCE(description, ''), created_by, COALESCE(last_message_text, ''),
		       last_message_at, created_at,
		       (SELECT COUNT(*) FROM chat_participants cp WHERE cp.conversation_id = chat_conversations.id AND cp.left_at IS NULL) AS member_count
		FROM chat_conversations
		WHERE id = ? AND is_deleted = 0
		LIMIT 1
	`, convID).Scan(&cv.ID, &cv.Type, &cv.DirectKey, &cv.Title, &cv.AvatarURL,
		&cv.Description, &cv.CreatedBy, &cv.LastMessageText, &lastMsgAt, &createdAt, &cv.MemberCount)
	if err != nil {
		return nil, err
	}
	cv.CreatedAt = fmtTime(createdAt)
	if lastMsgAt.Valid {
		tStr := fmtTime(lastMsgAt.Time)
		cv.LastMessageAt = &tStr
	}
	return &cv, nil
}

// CreateGroupConversation creates a new group chat and seeds group_created system message
func CreateGroupConversation(title, creatorExt, avatarURL, description string, members []string) (*Conversation, *Message, error) {
	title = strings.TrimSpace(stripNUL(title))
	title = strings.ReplaceAll(title, "\r", "")
	title = strings.ReplaceAll(title, "\n", "")
	if title == "" {
		return nil, nil, userError("The group name cannot be empty")
	}
	title = clipRunes(title, 100)
	description = clipRunes(strings.TrimSpace(stripNUL(description)), 255)

	memberMap := make(map[string]bool)
	memberMap[creatorExt] = true
	var cleanMembers []string
	for _, m := range members {
		m = strings.TrimSpace(m)
		if m != "" && m != creatorExt && !memberMap[m] {
			memberMap[m] = true
			cleanMembers = append(cleanMembers, m)
		}
	}

	if len(memberMap) > 256 {
		return nil, nil, userError("A group can have at most 256 members")
	}

	for m := range memberMap {
		u, err := GetUserByExt(m)
		if err != nil || u == nil || !u.IsActive || u.Role == "fax_user" {
			return nil, nil, userError(fmt.Sprintf("Invalid or inactive user extension: %s", m))
		}
	}

	tx, err := db.Begin()
	if err != nil {
		return nil, nil, err
	}
	defer tx.Rollback()

	res, err := tx.Exec(`
		INSERT INTO chat_conversations (type, title, avatar_url, description, created_by, created_at, updated_at, is_deleted)
		VALUES ('group', ?, ?, ?, ?, NOW(), NOW(), 0)
	`, title, avatarURL, description, creatorExt)
	if err != nil {
		return nil, nil, err
	}
	convID64, err := res.LastInsertId()
	if err != nil {
		return nil, nil, err
	}
	convID := int(convID64)

	_, err = tx.Exec(`
		INSERT INTO chat_participants (conversation_id, extension, role, joined_at)
		VALUES (?, ?, 'admin', NOW())
	`, convID, creatorExt)
	if err != nil {
		return nil, nil, err
	}

	for _, m := range cleanMembers {
		_, err = tx.Exec(`
			INSERT INTO chat_participants (conversation_id, extension, role, added_by, joined_at)
			VALUES (?, ?, 'member', ?, NOW())
		`, convID, m, creatorExt)
		if err != nil {
			return nil, nil, err
		}
	}

	creatorName := getUserNameTx(tx, creatorExt)
	sysMsgText := truncateRunes(fmt.Sprintf("%s created the group \"%s\"", creatorName, title), 250)
	sysMeta := boundedSystemMeta(map[string]string{"actor": creatorExt, "actor_name": creatorName, "value": title}, 250)

	sRes, err := tx.Exec(`
		INSERT INTO chat_messages (conversation_id, sender_ext, msg_type, message, system_event, system_meta, created_at)
		VALUES (?, ?, 'system', ?, 'group_created', ?, NOW())
	`, convID, creatorExt, sysMsgText, sysMeta)
	if err != nil {
		return nil, nil, err
	}
	sysMsgID, _ := sRes.LastInsertId()

	_, err = tx.Exec(`
		UPDATE chat_conversations
		SET last_message_text = ?, last_message_at = NOW()
		WHERE id = ?
	`, sysMsgText, convID)
	if err != nil {
		return nil, nil, err
	}

	_, _ = tx.Exec(`
		UPDATE chat_participants
		SET last_read_message_id = ?, last_delivered_message_id = ?
		WHERE conversation_id = ? AND extension = ?
	`, sysMsgID, sysMsgID, convID, creatorExt)

	if err := tx.Commit(); err != nil {
		return nil, nil, err
	}

	nowStr := fmtTime(time.Now())
	sysMsg := &Message{
		ID:             sysMsgID,
		ConversationID: convID,
		SenderExt:      creatorExt,
		SenderName:     creatorName,
		MsgType:        "system",
		Message:        sysMsgText,
		SystemEvent:    "group_created",
		SystemMeta:     sysMeta,
		CreatedAt:      nowStr,
	}
	return &Conversation{
		ID:              convID,
		Type:            "group",
		Title:           title,
		AvatarURL:       avatarURL,
		Description:     description,
		CreatedBy:       creatorExt,
		LastMessageText: sysMsgText,
		LastMessageAt:   &nowStr,
		LastSystemEvent: "group_created",
		LastSystemMeta:  sysMeta,
		CreatedAt:       nowStr,
		UnreadCount:     0,
		MemberCount:     len(memberMap),
		MyRole:          "admin",
	}, sysMsg, nil
}

func GetGroupDetails(convID int, requesterExt string) (*Conversation, error) {
	conv, err := GetConversationByID(convID)
	if err != nil {
		return nil, err
	}
	if conv.Type != "group" {
		return nil, userError("This conversation is not a group")
	}

	rows, err := db.Query(`
		SELECT p.extension, COALESCE(u.full_name, u.username, p.extension) AS full_name,
		       COALESCE(p.role, 'member') AS role, p.joined_at
		FROM chat_participants p
		LEFT JOIN v_chat_users u ON u.id = (
                SELECT su.id FROM v_chat_users su WHERE su.extension = p.extension
                    AND su.is_active = 1 AND su.is_device = 0 ORDER BY su.id LIMIT 1
            )
		WHERE p.conversation_id = ? AND p.left_at IS NULL
		ORDER BY (p.role = 'admin') DESC, p.joined_at ASC
	`, convID)
	if err != nil {
		return nil, err
	}
	defer rows.Close()

	var parts []Participant
	for rows.Next() {
		var pt Participant
		var joinedAt time.Time
		if err := rows.Scan(&pt.Extension, &pt.FullName, &pt.Role, &joinedAt); err != nil {
			return nil, err
		}
		pt.JoinedAt = fmtTime(joinedAt)
		if pt.Extension == requesterExt {
			conv.MyRole = pt.Role
		}
		parts = append(parts, pt)
	}
	if err := rows.Err(); err != nil {
		return nil, err
	}
	conv.Participants = parts
	conv.MemberCount = len(parts)

	return conv, nil
}

// AddGroupMembers validates candidate count BEFORE querying DB (preventing 8000-query
// amplification DoS) and acquires chat_conversations FOR UPDATE so the 256-member cap
// and admin check cannot be bypassed by concurrent requests.
func AddGroupMembers(convID int, actorExt string, exts []string) ([]string, *Message, error) {
	if len(exts) == 0 {
		return nil, nil, userError("No valid new user to add")
	}
	if len(exts) > 256 {
		return nil, nil, userError("A group can have at most 256 members")
	}

	// Deduplicate candidate extensions before hitting DB.
	seen := make(map[string]bool, len(exts))
	candidates := make([]string, 0, len(exts))
	for _, e := range exts {
		e = strings.TrimSpace(e)
		if e == "" || seen[e] {
			continue
		}
		seen[e] = true
		candidates = append(candidates, e)
	}
	if len(candidates) == 0 {
		return nil, nil, userError("No valid new user to add")
	}

	tx, err := db.Begin()
	if err != nil {
		return nil, nil, err
	}
	defer tx.Rollback()

	// Canonical lock #1: group conversation row.
	var convType string
	var isDeleted int
	if err := tx.QueryRow("SELECT type, is_deleted FROM chat_conversations WHERE id = ? FOR UPDATE", convID).Scan(&convType, &isDeleted); err != nil || isDeleted != 0 || convType != "group" {
		return nil, nil, userError("You must be a group admin to add members")
	}
	isAdmin, err := isGroupAdminQ(tx, convID, actorExt)
	if err != nil || !isAdmin {
		return nil, nil, userError("You must be a group admin to add members")
	}

	// Batch-resolve active eligible users in a single query.
	ph := "?" + strings.Repeat(",?", len(candidates)-1)
	args := make([]any, len(candidates))
	for i, c := range candidates {
		args[i] = c
	}
	uRows, err := tx.Query(`SELECT extension FROM v_chat_users WHERE extension IN (`+ph+`) AND is_active = 1 AND is_device = 0 AND role != 'fax_user'`, args...)
	if err != nil {
		return nil, nil, err
	}
	eligible := make(map[string]bool, len(candidates))
	for uRows.Next() {
		var ext string
		if uRows.Scan(&ext) == nil {
			eligible[ext] = true
		}
	}
	uRows.Close()

	// Load currently active participants under lock.
	pRows, err := tx.Query("SELECT extension FROM chat_participants WHERE conversation_id = ? AND left_at IS NULL FOR UPDATE", convID)
	if err != nil {
		return nil, nil, err
	}
	activeSet := make(map[string]bool)
	for pRows.Next() {
		var ext string
		if pRows.Scan(&ext) == nil {
			activeSet[ext] = true
		}
	}
	pRows.Close()

	var validExts []string
	for _, e := range candidates {
		if eligible[e] && !activeSet[e] {
			validExts = append(validExts, e)
		}
	}
	if len(validExts) == 0 {
		return nil, nil, userError("No valid new user to add")
	}
	if len(activeSet)+len(validExts) > 256 {
		return nil, nil, userError("A group can have at most 256 members")
	}

	var lastMsgID int64
	_ = tx.QueryRow(`SELECT COALESCE(MAX(id), 0) FROM chat_messages WHERE conversation_id = ?`, convID).Scan(&lastMsgID)

	var added []string
	for _, e := range validExts {
		_, err = tx.Exec(`
			INSERT INTO chat_participants (conversation_id, extension, role, added_by, joined_at, left_at, last_read_message_id, last_delivered_message_id)
			VALUES (?, ?, 'member', ?, NOW(), NULL, ?, ?)
			ON DUPLICATE KEY UPDATE left_at = NULL, role = 'member', added_by = VALUES(added_by), joined_at = NOW(),
			                        last_read_message_id = IF(last_read_message_id < VALUES(last_read_message_id), VALUES(last_read_message_id), last_read_message_id),
			                        last_delivered_message_id = IF(last_delivered_message_id < VALUES(last_delivered_message_id), VALUES(last_delivered_message_id), last_delivered_message_id)
		`, convID, e, actorExt, lastMsgID, lastMsgID)
		if err == nil {
			added = append(added, e)
		}
	}

	if len(added) == 0 {
		return nil, nil, userError("Could not add the members")
	}

	actorName := getUserNameTx(tx, actorExt)
	var targetNames []string
	for _, ae := range added {
		targetNames = append(targetNames, getUserNameTx(tx, ae))
	}

	sysMsgText := truncateRunes(fmt.Sprintf("%s added %s to the group", actorName, strings.Join(targetNames, ", ")), 250)
	sysMeta := boundedSystemMeta(map[string]string{
		"actor":       actorExt,
		"actor_name":  actorName,
		"target":      strings.Join(added, ","),
		"target_name": strings.Join(targetNames, ", "),
	}, 250)

	sRes, err := tx.Exec(`
		INSERT INTO chat_messages (conversation_id, sender_ext, msg_type, message, system_event, system_meta, created_at)
		VALUES (?, ?, 'system', ?, 'member_added', ?, NOW())
	`, convID, actorExt, sysMsgText, sysMeta)
	if err != nil {
		return nil, nil, err
	}
	sysMsgID, _ := sRes.LastInsertId()

	for _, ae := range added {
		_, _ = tx.Exec(`
			UPDATE chat_participants
			SET last_read_message_id = GREATEST(last_read_message_id, ?),
			    last_delivered_message_id = GREATEST(last_delivered_message_id, ?)
			WHERE conversation_id = ? AND extension = ?
		`, sysMsgID, sysMsgID, convID, ae)
	}

	_, _ = tx.Exec(`
		UPDATE chat_conversations
		SET last_message_text = ?, last_message_at = NOW(), updated_at = NOW()
		WHERE id = ?
	`, sysMsgText, convID)

	if err := tx.Commit(); err != nil {
		return nil, nil, err
	}

	sysMsg := &Message{
		ID:             sysMsgID,
		ConversationID: convID,
		SenderExt:      actorExt,
		SenderName:     actorName,
		MsgType:        "system",
		Message:        sysMsgText,
		SystemEvent:    "member_added",
		SystemMeta:     sysMeta,
		CreatedAt:      fmtTime(time.Now()),
	}

	return added, sysMsg, nil
}

// RemoveGroupMember removes a member atomically under chat_conversations FOR UPDATE
// so two admins removing each other concurrently can never leave a group with 0 admins.
func RemoveGroupMember(convID int, actorExt, targetExt string) (*Message, error) {
	if actorExt == targetExt {
		return nil, userError("You cannot remove yourself; use leave group instead")
	}

	tx, err := db.Begin()
	if err != nil {
		return nil, err
	}
	defer tx.Rollback()

	var convType string
	var isDeleted int
	if err := tx.QueryRow("SELECT type, is_deleted FROM chat_conversations WHERE id = ? FOR UPDATE", convID).Scan(&convType, &isDeleted); err != nil || isDeleted != 0 || convType != "group" {
		return nil, userError("You must be a group admin to remove members")
	}
	isAdmin, err := isGroupAdminQ(tx, convID, actorExt)
	if err != nil || !isAdmin {
		return nil, userError("You must be a group admin to remove members")
	}

	res, err := tx.Exec(`
		UPDATE chat_participants
		SET left_at = NOW()
		WHERE conversation_id = ? AND extension = ? AND left_at IS NULL
	`, convID, targetExt)
	if err != nil {
		return nil, err
	}
	rowsAff, _ := res.RowsAffected()
	if rowsAff == 0 {
		return nil, userError("The user is not an active member of the group")
	}

	actorName := getUserNameTx(tx, actorExt)
	targetName := getUserNameTx(tx, targetExt)
	sysMsgText := truncateRunes(fmt.Sprintf("%s removed %s from the group", actorName, targetName), 250)
	sysMeta := boundedSystemMeta(map[string]string{
		"actor":       actorExt,
		"actor_name":  actorName,
		"target":      targetExt,
		"target_name": targetName,
	}, 250)

	sRes, err := tx.Exec(`
		INSERT INTO chat_messages (conversation_id, sender_ext, msg_type, message, system_event, system_meta, created_at)
		VALUES (?, ?, 'system', ?, 'member_removed', ?, NOW())
	`, convID, actorExt, sysMsgText, sysMeta)
	if err != nil {
		return nil, err
	}
	sysMsgID, _ := sRes.LastInsertId()
	if _, err := tx.Exec("UPDATE chat_conversations SET last_message_text = ?, last_message_at = NOW(), updated_at = NOW() WHERE id = ?", sysMsgText, convID); err != nil {
		return nil, err
	}
	if err := tx.Commit(); err != nil {
		return nil, err
	}

	writeChatAuditLog(0, actorName, "chat_group_member", fmt.Sprintf("%d:%s", convID, targetExt), "delete",
		fmt.Sprintf("Removed ext %s from group %d by ext %s", targetExt, convID, actorExt))

	return &Message{
		ID:             sysMsgID,
		ConversationID: convID,
		SenderExt:      actorExt,
		SenderName:     actorName,
		MsgType:        "system",
		Message:        sysMsgText,
		SystemEvent:    "member_removed",
		SystemMeta:     sysMeta,
		CreatedAt:      fmtTime(time.Now()),
	}, nil
}

// LeaveGroup handles a member voluntarily leaving a group under canonical conversation lock.
func LeaveGroup(convID int, ext string) (*Message, error) {
	tx, err := db.Begin()
	if err != nil {
		return nil, err
	}
	defer tx.Rollback()

	var convType string
	var isDeleted int
	if err := tx.QueryRow("SELECT type, is_deleted FROM chat_conversations WHERE id = ? FOR UPDATE", convID).Scan(&convType, &isDeleted); err != nil || isDeleted != 0 {
		return nil, userError("You are not an active member of this group")
	}
	if convType != "group" {
		return nil, userError("This conversation is not a group")
	}

	lockRows, err := tx.Query("SELECT id FROM chat_participants WHERE conversation_id = ? FOR UPDATE", convID)
	if err != nil {
		return nil, err
	}
	lockRows.Close()

	res, err := tx.Exec(`
		UPDATE chat_participants
		SET left_at = NOW()
		WHERE conversation_id = ? AND extension = ? AND left_at IS NULL
	`, convID, ext)
	if err != nil {
		return nil, err
	}
	if aff, _ := res.RowsAffected(); aff == 0 {
		return nil, userError("You are not an active member of this group")
	}

	var remainingCount int
	if err := tx.QueryRow("SELECT COUNT(*) FROM chat_participants WHERE conversation_id = ? AND left_at IS NULL FOR UPDATE", convID).Scan(&remainingCount); err != nil {
		return nil, err
	}

	if remainingCount == 0 {
		if _, err := tx.Exec("UPDATE chat_conversations SET is_deleted = 1, updated_at = NOW() WHERE id = ?", convID); err != nil {
			return nil, err
		}
		_, _ = tx.Exec("UPDATE chat_calls SET ended_at = NOW() WHERE conversation_id = ? AND ended_at IS NULL", convID)
		if err := tx.Commit(); err != nil {
			return nil, err
		}
		return nil, nil
	}

	var adminCount int
	if err := tx.QueryRow("SELECT COUNT(*) FROM chat_participants WHERE conversation_id = ? AND role = 'admin' AND left_at IS NULL FOR UPDATE", convID).Scan(&adminCount); err != nil {
		return nil, err
	}
	if adminCount == 0 {
		if _, err := tx.Exec(`
			UPDATE chat_participants
			SET role = 'admin'
			WHERE conversation_id = ? AND left_at IS NULL
			ORDER BY joined_at ASC
			LIMIT 1
		`, convID); err != nil {
			return nil, err
		}
	}

	userName := getUserNameTx(tx, ext)
	sysMsgText := truncateRunes(fmt.Sprintf("%s left the group", userName), 250)
	sysMeta := boundedSystemMeta(map[string]string{"actor": ext, "actor_name": userName}, 250)
	sRes, err := tx.Exec(`
		INSERT INTO chat_messages (conversation_id, sender_ext, msg_type, message, system_event, system_meta, created_at)
		VALUES (?, ?, 'system', ?, 'member_left', ?, NOW())
	`, convID, ext, sysMsgText, sysMeta)
	if err != nil {
		return nil, err
	}
	sysMsgID, _ := sRes.LastInsertId()
	if _, err := tx.Exec("UPDATE chat_conversations SET last_message_text = ?, last_message_at = NOW(), updated_at = NOW() WHERE id = ?", sysMsgText, convID); err != nil {
		return nil, err
	}
	if err := tx.Commit(); err != nil {
		return nil, err
	}

	return &Message{
		ID:             sysMsgID,
		ConversationID: convID,
		SenderExt:      ext,
		SenderName:     userName,
		MsgType:        "system",
		Message:        sysMsgText,
		SystemEvent:    "member_left",
		SystemMeta:     sysMeta,
		CreatedAt:      fmtTime(time.Now()),
	}, nil
}

// UpdateGroupInfo updates group title, avatar, and description atomically.
func UpdateGroupInfo(convID int, actorExt, title, avatarURL, description string) (*Message, error) {
	title = strings.TrimSpace(stripNUL(title))
	title = strings.ReplaceAll(title, "\r", "")
	title = strings.ReplaceAll(title, "\n", "")
	if title == "" {
		return nil, userError("The group name cannot be empty")
	}
	title = clipRunes(title, 100)
	description = clipRunes(strings.TrimSpace(stripNUL(description)), 255)

	tx, err := db.Begin()
	if err != nil {
		return nil, err
	}
	defer tx.Rollback()

	var convType string
	var isDeleted int
	if err := tx.QueryRow("SELECT type, is_deleted FROM chat_conversations WHERE id = ? FOR UPDATE", convID).Scan(&convType, &isDeleted); err != nil || isDeleted != 0 || convType != "group" {
		return nil, userError("You must be a group admin to update the group")
	}
	isAdmin, err := isGroupAdminQ(tx, convID, actorExt)
	if err != nil || !isAdmin {
		return nil, userError("You must be a group admin to update the group")
	}

	if _, err := tx.Exec(`
		UPDATE chat_conversations
		SET title = ?, avatar_url = ?, description = ?, updated_at = NOW()
		WHERE id = ? AND is_deleted = 0
	`, title, avatarURL, description, convID); err != nil {
		return nil, err
	}

	actorName := getUserNameTx(tx, actorExt)
	sysMsgText := truncateRunes(fmt.Sprintf("%s updated the group info", actorName), 250)
	sysMeta := boundedSystemMeta(map[string]string{"actor": actorExt, "actor_name": actorName, "value": title}, 250)
	sRes, err := tx.Exec(`
		INSERT INTO chat_messages (conversation_id, sender_ext, msg_type, message, system_event, system_meta, created_at)
		VALUES (?, ?, 'system', ?, 'group_updated', ?, NOW())
	`, convID, actorExt, sysMsgText, sysMeta)
	if err != nil {
		return nil, err
	}
	sysMsgID, _ := sRes.LastInsertId()
	if _, err := tx.Exec("UPDATE chat_conversations SET last_message_text = ?, last_message_at = NOW(), updated_at = NOW() WHERE id = ?", sysMsgText, convID); err != nil {
		return nil, err
	}
	if err := tx.Commit(); err != nil {
		return nil, err
	}

	return &Message{
		ID:             sysMsgID,
		ConversationID: convID,
		SenderExt:      actorExt,
		SenderName:     actorName,
		MsgType:        "system",
		Message:        sysMsgText,
		SystemEvent:    "group_updated",
		SystemMeta:     sysMeta,
		CreatedAt:      fmtTime(time.Now()),
	}, nil
}

// UpdateGroupMemberRole acquires chat_conversations FOR UPDATE first (canonical
// lock order) to prevent AB-BA deadlocks and 0-admin races.
func UpdateGroupMemberRole(convID int, actorExt, targetExt, newRole string) error {
	if newRole != "admin" && newRole != "member" {
		return userError(fmt.Sprintf("Invalid role: %s", newRole))
	}

	tx, err := db.Begin()
	if err != nil {
		return err
	}
	defer tx.Rollback()

	var convType string
	var isDeleted int
	if err := tx.QueryRow("SELECT type, is_deleted FROM chat_conversations WHERE id = ? FOR UPDATE", convID).Scan(&convType, &isDeleted); err != nil || isDeleted != 0 || convType != "group" {
		return userError("You must be a group admin to change roles")
	}
	isAdmin, err := isGroupAdminQ(tx, convID, actorExt)
	if err != nil || !isAdmin {
		return userError("You must be a group admin to change roles")
	}

	var currentRole string
	err = tx.QueryRow(`
		SELECT COALESCE(role, 'member')
		FROM chat_participants
		WHERE conversation_id = ? AND extension = ? AND left_at IS NULL
		FOR UPDATE
	`, convID, targetExt).Scan(&currentRole)
	if err == sql.ErrNoRows {
		return userError("The user is not an active member of the group")
	}
	if err != nil {
		return err
	}
	if currentRole == newRole {
		return nil
	}

	if newRole == "member" && currentRole == "admin" {
		var otherAdmins int
		if err := tx.QueryRow(`
			SELECT COUNT(*)
			FROM chat_participants
			WHERE conversation_id = ? AND role = 'admin' AND left_at IS NULL AND extension != ?
			FOR UPDATE
		`, convID, targetExt).Scan(&otherAdmins); err != nil {
			return err
		}
		if otherAdmins == 0 {
			return userError("The group must have at least one admin")
		}
	}

	if _, err := tx.Exec(`
		UPDATE chat_participants
		SET role = ?
		WHERE conversation_id = ? AND extension = ? AND left_at IS NULL
	`, newRole, convID, targetExt); err != nil {
		return err
	}
	actorName := getUserNameTx(tx, actorExt)
	if err := tx.Commit(); err != nil {
		return err
	}
	writeChatAuditLog(0, actorName, "chat_group_member", fmt.Sprintf("%d:%s", convID, targetExt), "update",
		fmt.Sprintf("Role of ext %s in group %d changed to %s by ext %s", targetExt, convID, newRole, actorExt))
	return nil
}

// DeleteGroup soft-deletes a group conversation atomically and closes any open chat_calls.
func DeleteGroup(convID int, actorExt string) error {
	tx, err := db.Begin()
	if err != nil {
		return err
	}
	defer tx.Rollback()

	var convType string
	var isDeleted int
	if err := tx.QueryRow("SELECT type, is_deleted FROM chat_conversations WHERE id = ? FOR UPDATE", convID).Scan(&convType, &isDeleted); err != nil || isDeleted != 0 || convType != "group" {
		return userError("You must be a group admin to delete the group")
	}
	isAdmin, err := isGroupAdminQ(tx, convID, actorExt)
	if err != nil || !isAdmin {
		return userError("You must be a group admin to delete the group")
	}

	if _, err := tx.Exec("UPDATE chat_conversations SET is_deleted = 1, updated_at = NOW() WHERE id = ?", convID); err != nil {
		return err
	}
	_, _ = tx.Exec("UPDATE chat_calls SET ended_at = NOW() WHERE conversation_id = ? AND ended_at IS NULL", convID)
	actorName := getUserNameTx(tx, actorExt)
	if err := tx.Commit(); err != nil {
		return err
	}
	writeChatAuditLog(0, actorName, "chat_group", fmt.Sprintf("%d", convID), "delete",
		fmt.Sprintf("Group %d deleted by ext %s", convID, actorExt))
	return nil
}

func IsGroupAdmin(convID int, ext string) (bool, error) {
	if convID <= 0 || ext == "" || db == nil {
		return false, nil
	}
	return isGroupAdminQ(db, convID, ext)
}

func SaveSystemMessage(convID int, event, actorExt, targetExt, text, meta string) (*Message, error) {
	text = truncateRunes(stripNUL(text), 250)
	if utf8.RuneCountInString(meta) > 250 {
		meta = boundedSystemMeta(map[string]string{"actor": actorExt}, 250)
	}
	res, err := db.Exec(`
		INSERT INTO chat_messages (conversation_id, sender_ext, msg_type, message, system_event, system_meta, created_at)
		VALUES (?, ?, 'system', ?, ?, ?, NOW())
	`, convID, actorExt, text, event, meta)
	if err != nil {
		return nil, err
	}
	msgID, err := res.LastInsertId()
	if err != nil {
		return nil, err
	}

	_, _ = db.Exec(`
		UPDATE chat_conversations
		SET last_message_text = ?, last_message_at = NOW(), updated_at = NOW()
		WHERE id = ?
	`, text, convID)

	actorName := actorExt
	if u, _ := GetUserByExt(actorExt); u != nil {
		actorName = u.FullName
	}

	return &Message{
		ID:             msgID,
		ConversationID: convID,
		SenderExt:      actorExt,
		SenderName:     actorName,
		MsgType:        "system",
		Message:        text,
		SystemEvent:    event,
		SystemMeta:     meta,
		CreatedAt:      fmtTime(time.Now()),
	}, nil
}
