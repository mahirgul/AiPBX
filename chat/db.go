package main

import (
	"database/sql"
	"encoding/json"
	"errors"
	"fmt"
	"log"
	"net"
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
	// Own messages only: "sent", "delivered" or "read" (see GetReceipts).
	Status string `json:"status,omitempty"`
	// Deleted by its sender: text and attachment are cleared (message_delete.go).
	IsDeleted bool `json:"is_deleted,omitempty"`
}

type Contact struct {
	Extension   string `json:"extension"`
	FullName    string `json:"full_name"`
	Role        string `json:"role"`
	IsOnline    bool   `json:"is_online"`
	UnreadCount int    `json:"unread_count"`
}

// Timestamps are written to the DB with NOW(), i.e. in MariaDB's system
// timezone; the chat service runs on the same machine as the DB, so loc=Local
// reads them correctly (UTC on a UTC system, local time on a Europe/Istanbul
// system — existing data needs no conversion). The text sent to the clients
// is produced in the portal's TIMEZONE: with a UTC system the chat times used
// to show 3 hours behind the portal.
const timeLayout = "2006-01-02 15:04:05"

var displayLoc = time.Local

func fmtTime(t time.Time) string {
	return t.In(displayLoc).Format(timeLayout)
}

// truncateRunes shortens s to at most max characters, ending with "..." when
// it was cut. It counts runes, not bytes: a byte cut could split a multi-byte
// character (ş, ğ, emoji) and strict MariaDB rejects the invalid UTF-8, which
// failed the whole message. VARCHAR(n) on utf8mb4 also counts characters.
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

// clipRunes shortens s to at most max characters without a marker.
func clipRunes(s string, max int) string {
	if utf8.RuneCountInString(s) <= max {
		return s
	}
	return string([]rune(s)[:max])
}

// systemMeta builds the system_meta JSON of a system message. Values come from
// users (group titles), so they must be encoded, not formatted into a string.
func systemMeta(fields map[string]string) string {
	b, err := json.Marshal(fields)
	if err != nil {
		return "{}"
	}
	return string(b)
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

func GetConversations(ext string) ([]Conversation, error) {
	query := `
		SELECT c.id, c.type, COALESCE(c.direct_key, ''), COALESCE(c.title, ''),
		       COALESCE(c.avatar_url, ''), COALESCE(c.description, ''), c.created_by,
		       COALESCE(c.last_message_text, ''), c.last_message_at, c.created_at,
		       (SELECT COUNT(*) FROM chat_messages m WHERE m.conversation_id = c.id AND m.id > p.last_read_message_id AND m.sender_ext != p.extension AND m.is_deleted = 0) AS unread_count,
		       CASE WHEN c.type = 'group' THEN '' ELSE COALESCE((SELECT p2.extension FROM chat_participants p2 WHERE p2.conversation_id = c.id AND p2.extension != p.extension AND p2.left_at IS NULL LIMIT 1), '') END AS target_ext,
		       CASE WHEN c.type = 'group' THEN '' ELSE COALESCE((SELECT COALESCE(u.full_name, u.username, p2.extension) FROM chat_participants p2 LEFT JOIN v_chat_users u ON u.id = (SELECT su.id FROM v_chat_users su WHERE su.extension = p2.extension AND su.is_active = 1 AND su.is_device = 0 ORDER BY su.id LIMIT 1) WHERE p2.conversation_id = c.id AND p2.extension != p.extension AND p2.left_at IS NULL LIMIT 1), '') END AS target_name,
		       (SELECT COUNT(*) FROM chat_participants cp WHERE cp.conversation_id = c.id AND cp.left_at IS NULL) AS member_count,
		       COALESCE(p.role, 'member') AS my_role
		FROM chat_conversations c
		JOIN chat_participants p ON c.id = p.conversation_id
		WHERE p.extension = ? AND p.left_at IS NULL AND c.is_deleted = 0
		ORDER BY COALESCE(c.last_message_at, c.created_at) DESC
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
	return convs, nil
}

// errNotChatUser: the other side of a direct chat is not an active chat user.
var errNotChatUser = errors.New("Invalid or inactive user extension")

// userError marks a validation error whose message is safe to return to the client.
type userError string

func (e userError) Error() string { return string(e) }

func GetOrCreateDirectConversation(ext1, ext2, creatorExt string) (*Conversation, error) {
	if ext1 == ext2 {
		return nil, userError("You cannot start a conversation with yourself")
	}

	// Validate both participants are active chat users (not inactive or fax_user)
	// before returning an existing conversation or creating a new one (CH-G2 / YÜKSEK-8b).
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

	// Try find existing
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
		// Ensure both participants are active (left_at is cleared)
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

	// Create in a transaction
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
		// Both sides opened the chat at the same moment: the other request made it.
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

	// Reverse to chronological order (oldest to newest)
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

	clippedName := clipRunes(fileName, 250)
	res, err := tx.Exec(`
		INSERT INTO chat_messages (conversation_id, sender_ext, msg_type, message, attachment_url, file_name, file_size, mime_type, created_at)
		VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
	`, convID, senderExt, msgType, message, attachmentURL, clippedName, fileSize, mimeType)
	if err != nil {
		return nil, err
	}

	msgID, err := res.LastInsertId()
	if err != nil {
		return nil, err
	}

	lastPreview := message
	// User-visible texts stored in the database (conversation preview, group system
	// messages below) are still Turkish: the apps and the web chat show them as they are.
	// Translating them needs the clients to render a structured event in their own
	// language; until then they stay as they are (changing them would show English to
	// Turkish users).
	if msgType == "image" {
		lastPreview = "📷 [Fotoğraf]"
	} else if msgType == "file" {
		lastPreview = "📎 [Dosya] " + fileName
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

	// Sender automatically marks their own sent message as read
	_, _ = tx.Exec(`
		UPDATE chat_participants
		SET last_read_message_id = ?
		WHERE conversation_id = ? AND extension = ?
	`, msgID, convID, senderExt)

	if err := tx.Commit(); err != nil {
		return nil, err
	}

	senderName := senderExt
	if u, _ := GetUserByExt(senderExt); u != nil {
		senderName = u.FullName
	}

	return &Message{
		ID:             msgID,
		ConversationID: convID,
		SenderExt:      senderExt,
		SenderName:     senderName,
		MsgType:        msgType,
		Message:        message,
		AttachmentURL:  attachmentURL,
		FileName:       fileName,
		FileSize:       fileSize,
		MimeType:       mimeType,
		CreatedAt:      fmtTime(time.Now()),
	}, nil
}

func MarkConversationAsRead(convID int, ext string, lastMsgID int64) error {
	if lastMsgID <= 0 {
		// Get max message id in conversation
		_ = db.QueryRow("SELECT COALESCE(MAX(id), 0) FROM chat_messages WHERE conversation_id = ?", convID).Scan(&lastMsgID)
	}

	_, err := db.Exec(`
		UPDATE chat_participants
		SET last_read_message_id = GREATEST(last_read_message_id, ?),
		    last_delivered_message_id = GREATEST(last_delivered_message_id, ?)
		WHERE conversation_id = ? AND extension = ?
	`, lastMsgID, lastMsgID, convID, ext)
	return err
}

// MarkDelivered records that messages up to msgID reached one of ext's devices.
func MarkDelivered(convID int, ext string, msgID int64) error {
	_, err := db.Exec(`
		UPDATE chat_participants
		SET last_delivered_message_id = GREATEST(last_delivered_message_id, ?)
		WHERE conversation_id = ? AND extension = ?
	`, msgID, convID, ext)
	return err
}

// MarkAllDelivered is called when ext connects: everything sent to it so far
// has now been delivered. Returns the conversations whose marker moved.
func MarkAllDelivered(ext string) ([]int, error) {
	rows, err := db.Query(`
		SELECT p.conversation_id, MAX(m.id)
		FROM chat_participants p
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

// GetReceipts returns, from viewerExt's point of view, up to which message id
// every other active participant has read and has received.
func GetReceipts(convID int, viewerExt string) (readUpto, deliveredUpto int64, err error) {
	var r, d sql.NullInt64
	err = db.QueryRow(`
		SELECT MIN(last_read_message_id), MIN(last_delivered_message_id)
		FROM chat_participants
		WHERE conversation_id = ? AND extension <> ? AND left_at IS NULL
	`, convID, viewerExt).Scan(&r, &d)
	return r.Int64, d.Int64, err
}

// MessageStatus maps an own message id to its receipt state.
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

// IsParticipant verifies whether the given extension belongs to the conversation (CH-1, CH-2, CH-G6).
// A deleted conversation has no participants: deleting a group only sets
// is_deleted, so without this check its members could still read and post.
func IsParticipant(convID int, ext string) (bool, error) {
	if db == nil {
		return false, nil
	}
	return isParticipantQ(db, convID, ext)
}

// rowQuerier is *sql.DB or *sql.Tx.
type rowQuerier interface {
	QueryRow(query string, args ...any) *sql.Row
}

// isParticipantQ runs the participant check on q: inside a transaction it must
// use that transaction's connection. Asking the pool for a second one while the
// transaction holds the first deadlocks once every pooled connection sits in
// such a transaction (review of 2026-10-16).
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

// CanAccessAttachment: does the file name (the thumbnail's original name) appear
// as a message attachment or group picture in a chat this extension is an active
// participant of? attachment_url/avatar_url look like "/chat/media/<subdir>/<name>".
func CanAccessAttachment(filename, ext string) (bool, error) {
	if filename == "" || ext == "" || db == nil {
		return false, nil
	}
	var one int
	err := db.QueryRow(`
		SELECT 1 FROM chat_messages m
		JOIN chat_participants p ON p.conversation_id = m.conversation_id AND p.extension = ? AND p.left_at IS NULL
		JOIN chat_conversations mc ON mc.id = m.conversation_id AND mc.is_deleted = 0
		WHERE m.is_deleted = 0 AND SUBSTRING_INDEX(m.attachment_url, '/', -1) = ?
		UNION ALL
		SELECT 1 FROM chat_conversations c
		JOIN chat_participants p ON p.conversation_id = c.id AND p.extension = ? AND p.left_at IS NULL
		WHERE c.is_deleted = 0 AND SUBSTRING_INDEX(c.avatar_url, '/', -1) = ?
		LIMIT 1`, ext, filename, ext, filename).Scan(&one)
	if err == sql.ErrNoRows {
		return false, nil
	}
	if err != nil {
		return false, err
	}
	return true, nil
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
	title = strings.TrimSpace(title)
	title = strings.ReplaceAll(title, "\r", "")
	title = strings.ReplaceAll(title, "\n", "")
	if title == "" {
		return nil, nil, userError("The group name cannot be empty")
	}
	title = clipRunes(title, 100)
	description = clipRunes(strings.TrimSpace(description), 255)

	// Clean and deduplicate members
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

	// CH-G3: at most 256 members
	if len(memberMap) > 256 {
		return nil, nil, userError("A group can have at most 256 members")
	}

	// CH-G2: v_chat_users validation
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

	// The creator is added with the admin role
	_, err = tx.Exec(`
		INSERT INTO chat_participants (conversation_id, extension, role, joined_at)
		VALUES (?, ?, 'admin', NOW())
	`, convID, creatorExt)
	if err != nil {
		return nil, nil, err
	}

	// The other members are added
	for _, m := range cleanMembers {
		_, err = tx.Exec(`
			INSERT INTO chat_participants (conversation_id, extension, role, added_by, joined_at)
			VALUES (?, ?, 'member', ?, NOW())
		`, convID, m, creatorExt)
		if err != nil {
			return nil, nil, err
		}
	}

	// Save a system message
	creatorName := getUserNameTx(tx, creatorExt)
	sysMsgText := clipRunes(fmt.Sprintf("%s \"%s\" grubunu oluşturdu", creatorName, title), 250)
	sysMeta := clipRunes(systemMeta(map[string]string{"actor": creatorExt, "value": title}), 250)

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

	// The creator marks the system message as read
	_, _ = tx.Exec(`
		UPDATE chat_participants
		SET last_read_message_id = ?
		WHERE conversation_id = ? AND extension = ?
	`, sysMsgID, convID, creatorExt)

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
		CreatedAt:       nowStr,
		UnreadCount:     0,
		MemberCount:     len(memberMap),
		MyRole:          "admin",
	}, sysMsg, nil
}

// GetGroupDetails returns conversation metadata and active participant list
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

// AddGroupMembers adds new members to a group
func AddGroupMembers(convID int, actorExt string, exts []string) ([]string, *Message, error) {
	isAdmin, err := IsGroupAdmin(convID, actorExt)
	if err != nil || !isAdmin {
		return nil, nil, userError("You must be a group admin to add members")
	}

	var currentCount int
	_ = db.QueryRow("SELECT COUNT(*) FROM chat_participants WHERE conversation_id = ? AND left_at IS NULL", convID).Scan(&currentCount)

	seen := make(map[string]bool)
	var validExts []string
	for _, e := range exts {
		e = strings.TrimSpace(e)
		if e == "" || seen[e] {
			continue
		}
		seen[e] = true
		u, err := GetUserByExt(e)
		if err != nil || u == nil || !u.IsActive || u.Role == "fax_user" {
			continue
		}
		var activeExists int
		_ = db.QueryRow("SELECT 1 FROM chat_participants WHERE conversation_id = ? AND extension = ? AND left_at IS NULL", convID, e).Scan(&activeExists)
		if activeExists == 1 {
			continue
		}
		validExts = append(validExts, e)
	}

	if len(validExts) == 0 {
		return nil, nil, userError("No valid new user to add")
	}

	if currentCount+len(validExts) > 256 {
		return nil, nil, userError("A group can have at most 256 members")
	}

	tx, err := db.Begin()
	if err != nil {
		return nil, nil, err
	}
	defer tx.Rollback()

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

	sysMsgText := clipRunes(fmt.Sprintf("%s, %s kullanıcısını gruba ekledi", actorName, strings.Join(targetNames, ", ")), 250)
	sysMeta := clipRunes(systemMeta(map[string]string{"actor": actorExt, "target": strings.Join(added, ",")}), 250)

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
			SET last_read_message_id = ?, last_delivered_message_id = ?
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

// RemoveGroupMember removes a member from group (soft removal via left_at)
func RemoveGroupMember(convID int, actorExt, targetExt string) (*Message, error) {
	isAdmin, err := IsGroupAdmin(convID, actorExt)
	if err != nil || !isAdmin {
		return nil, userError("You must be a group admin to remove members")
	}
	if actorExt == targetExt {
		return nil, userError("You cannot remove yourself; use leave group instead")
	}

	res, err := db.Exec(`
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

	actorName := actorExt
	if u, _ := GetUserByExt(actorExt); u != nil {
		actorName = u.FullName
	}
	targetName := targetExt
	if u, _ := GetUserByExt(targetExt); u != nil {
		targetName = u.FullName
	}

	sysMsgText := fmt.Sprintf("%s, %s kullanıcısını gruptan çıkardı", actorName, targetName)
	sysMeta := systemMeta(map[string]string{"actor": actorExt, "target": targetExt})
	sysMsg, err := SaveSystemMessage(convID, "member_removed", actorExt, targetExt, sysMsgText, sysMeta)
	if err != nil {
		return nil, err
	}

	return sysMsg, nil
}

// LeaveGroup handles a member voluntarily leaving a group
func LeaveGroup(convID int, ext string) (*Message, error) {
	isPart, err := IsParticipant(convID, ext)
	if err != nil || !isPart {
		return nil, userError("You are not an active member of this group")
	}
	// Leaving is for groups only: on a direct chat the "no admin left" step
	// below would make the other person admin of the private conversation.
	if conv, err := GetConversationByID(convID); err != nil || conv.Type != "group" {
		return nil, userError("This conversation is not a group")
	}

	tx, err := db.Begin()
	if err != nil {
		return nil, err
	}
	defer tx.Rollback()

	// Two admins leaving at once would each still see the other as an admin (a
	// plain read in a transaction sees its snapshot), nobody would be promoted and
	// the group would stay without an admin for good. The lock on the group's rows
	// comes first, so the second leaver waits and then counts what is left. It has
	// to come before the UPDATE: locked after it, the two would deadlock.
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
		if err := tx.Commit(); err != nil {
			return nil, err
		}
		return nil, nil
	}

	// If the last admin leaves, make the oldest member admin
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

	if err := tx.Commit(); err != nil {
		return nil, err
	}

	userName := ext
	if u, _ := GetUserByExt(ext); u != nil {
		userName = u.FullName
	}
	sysMsgText := fmt.Sprintf("%s gruptan ayrıldı", userName)
	sysMeta := systemMeta(map[string]string{"actor": ext})
	sysMsg, _ := SaveSystemMessage(convID, "member_left", ext, "", sysMsgText, sysMeta)

	return sysMsg, nil
}

// UpdateGroupInfo updates group title, avatar, and description
func UpdateGroupInfo(convID int, actorExt, title, avatarURL, description string) (*Message, error) {
	isAdmin, err := IsGroupAdmin(convID, actorExt)
	if err != nil || !isAdmin {
		return nil, userError("You must be a group admin to update the group")
	}

	title = strings.TrimSpace(title)
	title = strings.ReplaceAll(title, "\r", "")
	title = strings.ReplaceAll(title, "\n", "")
	if title == "" {
		return nil, userError("The group name cannot be empty")
	}
	title = clipRunes(title, 100)
	description = clipRunes(strings.TrimSpace(description), 255)

	_, err = db.Exec(`
		UPDATE chat_conversations
		SET title = ?, avatar_url = ?, description = ?, updated_at = NOW()
		WHERE id = ? AND is_deleted = 0
	`, title, avatarURL, description, convID)
	if err != nil {
		return nil, err
	}

	actorName := actorExt
	if u, _ := GetUserByExt(actorExt); u != nil {
		actorName = u.FullName
	}
	sysMsgText := fmt.Sprintf("%s grup bilgilerini güncelledi", actorName)
	sysMeta := systemMeta(map[string]string{"actor": actorExt, "value": title})
	sysMsg, _ := SaveSystemMessage(convID, "group_updated", actorExt, "", sysMsgText, sysMeta)

	return sysMsg, nil
}

// UpdateGroupMemberRole updates an active participant's role (admin|member)
func UpdateGroupMemberRole(convID int, actorExt, targetExt, newRole string) error {
	isAdmin, err := IsGroupAdmin(convID, actorExt)
	if err != nil || !isAdmin {
		return userError("You must be a group admin to change roles")
	}
	if newRole != "admin" && newRole != "member" {
		return userError(fmt.Sprintf("Invalid role: %s", newRole))
	}

	tx, err := db.Begin()
	if err != nil {
		return err
	}
	defer tx.Rollback()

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

	_, err = tx.Exec(`
		UPDATE chat_participants
		SET role = ?
		WHERE conversation_id = ? AND extension = ? AND left_at IS NULL
	`, newRole, convID, targetExt)
	if err != nil {
		return err
	}
	return tx.Commit()
}

// DeleteGroup soft-deletes a group conversation
func DeleteGroup(convID int, actorExt string) error {
	isAdmin, err := IsGroupAdmin(convID, actorExt)
	if err != nil || !isAdmin {
		return userError("You must be a group admin to delete the group")
	}

	_, err = db.Exec("UPDATE chat_conversations SET is_deleted = 1, updated_at = NOW() WHERE id = ?", convID)
	return err
}

// IsGroupAdmin verifies whether the extension is an active group admin (CH-G1).
// Only a live group has admins: an admin row on a direct chat (left over from
// before LeaveGroup checked the type) must not unlock the group operations,
// or a third person could be added to a private conversation.
func IsGroupAdmin(convID int, ext string) (bool, error) {
	if convID <= 0 || ext == "" || db == nil {
		return false, nil
	}
	var exists int
	err := db.QueryRow(`
		SELECT 1 FROM chat_participants p
		JOIN chat_conversations c ON c.id = p.conversation_id AND c.type = 'group' AND c.is_deleted = 0
		WHERE p.conversation_id = ? AND p.extension = ? AND p.role = 'admin' AND p.left_at IS NULL
		LIMIT 1
	`, convID, ext).Scan(&exists)
	if err == sql.ErrNoRows {
		return false, nil
	}
	if err != nil {
		return false, err
	}
	return true, nil
}

// SaveSystemMessage records a system event in the chat stream
func SaveSystemMessage(convID int, event, actorExt, targetExt, text, meta string) (*Message, error) {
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

// GetGroupMemberExtensions returns active member extensions in conversation
func GetGroupMemberExtensions(convID int) ([]string, error) {
	return GetParticipants(convID)
}
