package main

import (
	"bytes"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"image"
	"image/gif"
	"image/jpeg"
	"image/png"
	"io"
	"io/fs"
	"log"
	"mime"
	"net/http"
	"os"
	"path"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/gorilla/websocket"
	"golang.org/x/image/draw"
)

type Server struct {
	cfg            *Config
	hub            *Hub
	ccLive         *ccLive
	browserNotices *browserNoticeFeed
	storage        *Storage

	rateMu       sync.Mutex
	rateLimiters map[string]*tokenBucket
}

func NewServer(cfg *Config, hub *Hub) *Server {
	return &Server{
		cfg:            cfg,
		hub:            hub,
		ccLive:         newCcLive(),
		browserNotices: newBrowserNoticeFeed(),
		rateLimiters:   make(map[string]*tokenBucket),
	}
}

func (s *Server) portalDomain() string {
	if s != nil && s.cfg != nil {
		return s.cfg.PortalDomain
	}
	return ""
}

func (s *Server) wsUpgrader() websocket.Upgrader {
	u := upgrader
	pd := s.portalDomain()
	u.CheckOrigin = func(r *http.Request) bool {
		return checkWebSocketOrigin(r, pd)
	}
	return u
}

func (s *Server) allowUserAction(action, key string, ratePerSec float64, burst int) bool {
	if s == nil {
		return true
	}
	s.rateMu.Lock()
	if s.rateLimiters == nil {
		s.rateLimiters = make(map[string]*tokenBucket)
	}
	bucketKey := action + ":" + key
	b := s.rateLimiters[bucketKey]
	if b == nil {
		if len(s.rateLimiters) >= 4096 {
			for k := range s.rateLimiters {
				delete(s.rateLimiters, k)
				break
			}
		}
		b = newTokenBucket(ratePerSec, burst)
		s.rateLimiters[bucketKey] = b
	}
	s.rateMu.Unlock()
	return b.allow(time.Now())
}

func setSameHostCORS(w http.ResponseWriter, r *http.Request) {
	setSameHostCORSForDomain(w, r, "")
}

func setSameHostCORSForDomain(w http.ResponseWriter, r *http.Request, portalDomain string) {
	w.Header().Set("Vary", "Origin")
	origin := strings.TrimSpace(r.Header.Get("Origin"))
	if origin != "" && isSameHostOriginForDomain(r, origin, portalDomain) {
		w.Header().Set("Access-Control-Allow-Origin", origin)
	}
}

func (s *Server) authMiddleware(next func(http.ResponseWriter, *http.Request, *User)) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		setSameHostCORSForDomain(w, r, s.portalDomain())
		w.Header().Set("Access-Control-Allow-Headers", "Content-Type, Authorization")
		w.Header().Set("Access-Control-Allow-Methods", "GET, POST, OPTIONS")
		w.Header().Set("X-Content-Type-Options", "nosniff")
		w.Header().Set("Cache-Control", "no-store")

		if r.Method == http.MethodOptions {
			w.WriteHeader(http.StatusOK)
			return
		}

		token := ExtractToken(r)
		if token == "" {
			writeJSONError(w, http.StatusUnauthorized, "No session token.")
			return
		}

		user, err := ValidateBearerToken(token, s.cfg.SecretKey)
		if err != nil {
			writeJSONError(w, http.StatusUnauthorized, "Invalid or expired session.")
			return
		}

		next(w, r, user)
	}
}

func writeJSON(w http.ResponseWriter, status int, data interface{}) {
	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(data)
}

func writeJSONError(w http.ResponseWriter, status int, errMsg string) {
	writeJSON(w, status, map[string]interface{}{
		"success": false,
		"error":   errMsg,
	})
}

// GET /chat/api/me
func (s *Server) HandleMe(w http.ResponseWriter, r *http.Request, user *User) {
	if r.Method != http.MethodGet && r.Method != http.MethodHead {
		writeJSONError(w, http.StatusMethodNotAllowed, "Invalid request method.")
		return
	}
	writeJSON(w, http.StatusOK, map[string]interface{}{
		"success": true,
		"user":    user,
	})
}

// GET /chat/api/contacts
func (s *Server) HandleContacts(w http.ResponseWriter, r *http.Request, user *User) {
	if r.Method != http.MethodGet && r.Method != http.MethodHead {
		writeJSONError(w, http.StatusMethodNotAllowed, "Invalid request method.")
		return
	}
	contacts, err := GetContacts(user.Extension)
	if err != nil {
		writeInternalError(w, "Could not load the contacts", err)
		return
	}

	for i := range contacts {
		contacts[i].IsOnline = s.hub.IsOnline(contacts[i].Extension)
	}

	writeJSON(w, http.StatusOK, map[string]interface{}{
		"success":  true,
		"contacts": contacts,
	})
}

// GET /chat/api/conversations
func (s *Server) HandleConversations(w http.ResponseWriter, r *http.Request, user *User) {
	if r.Method != http.MethodGet && r.Method != http.MethodHead {
		writeJSONError(w, http.StatusMethodNotAllowed, "Invalid request method.")
		return
	}
	convs, err := GetConversations(user.Extension)
	if err != nil {
		writeInternalError(w, "Could not load the conversations", err)
		return
	}

	for i := range convs {
		if convs[i].TargetExt != "" {
			convs[i].TargetOnline = s.hub.IsOnline(convs[i].TargetExt)
		}
	}

	writeJSON(w, http.StatusOK, map[string]interface{}{
		"success":       true,
		"conversations": convs,
	})
}

// POST /chat/api/conversations/direct
func (s *Server) HandleCreateDirectConversation(w http.ResponseWriter, r *http.Request, user *User) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "Invalid request method.")
		return
	}
	if isReadOnlyUser(user) {
		writeJSONError(w, http.StatusForbidden, "Read-only users cannot create conversations.")
		return
	}
	if !s.allowUserAction("direct", user.Extension, 0.5, 10) {
		writeJSONError(w, http.StatusTooManyRequests, "Too many requests.")
		return
	}
	r.Body = http.MaxBytesReader(w, r.Body, 64*1024)
	var body struct {
		TargetExtension string `json:"target_extension"`
	}
	if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
		writeJSONError(w, http.StatusBadRequest, "target_extension is required.")
		return
	}

	targetExt := strings.TrimSpace(body.TargetExtension)
	if targetExt == "" {
		writeJSONError(w, http.StatusBadRequest, "target_extension is required.")
		return
	}
	if targetExt == user.Extension {
		writeJSONError(w, http.StatusBadRequest, "You cannot start a conversation with yourself.")
		return
	}

	conv, err := GetOrCreateDirectConversation(user.Extension, targetExt, user.Extension)
	if errors.Is(err, errNotChatUser) {
		writeJSONError(w, http.StatusBadRequest, errNotChatUser.Error()+".")
		return
	}
	if err != nil {
		writeActionError(w, "Could not create the conversation", err)
		return
	}

	conv.TargetOnline = s.hub.IsOnline(conv.TargetExt)

	writeJSON(w, http.StatusOK, map[string]interface{}{
		"success":      true,
		"conversation": conv,
	})
}

// GET /chat/api/messages
func (s *Server) HandleGetMessages(w http.ResponseWriter, r *http.Request, user *User) {
	if r.Method != http.MethodGet && r.Method != http.MethodHead {
		writeJSONError(w, http.StatusMethodNotAllowed, "Invalid request method.")
		return
	}
	convIDStr := r.URL.Query().Get("conversation_id")
	convID, err := strconv.Atoi(convIDStr)
	if err != nil || convID <= 0 {
		writeJSONError(w, http.StatusBadRequest, "Invalid conversation_id.")
		return
	}

	isPart, err := IsParticipant(convID, user.Extension)
	if err != nil || !isPart {
		writeJSONError(w, http.StatusForbidden, "You have no access to this conversation.")
		return
	}

	limit := 50
	if lStr := r.URL.Query().Get("limit"); lStr != "" {
		if l, err := strconv.Atoi(lStr); err == nil && l > 0 && l <= 100 {
			limit = l
		}
	}

	var beforeID int64
	if bStr := r.URL.Query().Get("before_id"); bStr != "" {
		beforeID, _ = strconv.ParseInt(bStr, 10, 64)
	}

	messages, err := GetMessages(convID, limit, beforeID)
	if err != nil {
		writeInternalError(w, "Could not load the messages", err)
		return
	}

	// Only auto-mark read on initial GET page load for non-read-only users.
	if r.Method == http.MethodGet && beforeID == 0 && !isReadOnlyUser(user) {
		if _, err := MarkConversationAsRead(convID, user.Extension, 0); err == nil {
			s.hub.PushReceipts(convID)
		}
	}

	readUpto, deliveredUpto, _ := GetReceipts(convID, user.Extension)
	for i := range messages {
		messages[i].IsMe = messages[i].SenderExt == user.Extension
		if messages[i].IsMe && messages[i].SystemEvent == "" {
			messages[i].Status = MessageStatus(messages[i].ID, readUpto, deliveredUpto)
		}
	}

	writeJSON(w, http.StatusOK, map[string]interface{}{
		"success":  true,
		"messages": messages,
	})
}

// POST /chat/api/messages
func (s *Server) HandleSendMessage(w http.ResponseWriter, r *http.Request, user *User) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "Invalid request method.")
		return
	}
	if isReadOnlyUser(user) {
		writeJSONError(w, http.StatusForbidden, "Read-only users cannot send messages.")
		return
	}
	if !s.allowUserAction("send", user.Extension, 1.0, 15) {
		writeJSONError(w, http.StatusTooManyRequests, "Too many requests.")
		return
	}
	r.Body = http.MaxBytesReader(w, r.Body, 64*1024)
	var in InMessage
	if err := json.NewDecoder(r.Body).Decode(&in); err != nil {
		writeJSONError(w, http.StatusBadRequest, "Invalid request body.")
		return
	}

	saved, sendErr := s.hub.SendMessage(user, &in)
	if sendErr != nil {
		writeJSONError(w, sendErr.status, sendErr.msg)
		return
	}
	writeJSON(w, http.StatusOK, map[string]interface{}{
		"success": true,
		"message": saved,
	})
}

// POST /chat/api/read
func (s *Server) HandleMarkRead(w http.ResponseWriter, r *http.Request, user *User) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "Invalid request method.")
		return
	}
	if isReadOnlyUser(user) {
		writeJSONError(w, http.StatusForbidden, "Read-only users cannot mark messages as read.")
		return
	}
	r.Body = http.MaxBytesReader(w, r.Body, 64*1024)
	var body struct {
		ConversationID int   `json:"conversation_id"`
		LastMessageID  int64 `json:"last_message_id"`
	}
	if err := json.NewDecoder(r.Body).Decode(&body); err != nil || body.ConversationID <= 0 {
		writeJSONError(w, http.StatusBadRequest, "Invalid conversation_id.")
		return
	}

	isPart, err := IsParticipant(body.ConversationID, user.Extension)
	if err != nil || !isPart {
		writeJSONError(w, http.StatusForbidden, "You have no access to this conversation.")
		return
	}

	clampedID, err := MarkConversationAsRead(body.ConversationID, user.Extension, body.LastMessageID)
	if err != nil {
		writeInternalError(w, "Could not mark conversation as read", err)
		return
	}

	participants, _ := GetParticipants(body.ConversationID)
	out, _ := json.Marshal(map[string]interface{}{
		"event":           "messages_read",
		"conversation_id": body.ConversationID,
		"reader_ext":      user.Extension,
		"last_message_id": clampedID,
	})
	for _, ext := range participants {
		if ext != user.Extension {
			s.hub.SendToExtension(ext, out)
		}
	}
	s.hub.PushReceipts(body.ConversationID)

	writeJSON(w, http.StatusOK, map[string]interface{}{"success": true, "last_message_id": clampedID})
}

var allowedUploadExts = map[string]bool{
	".jpg":  true,
	".jpeg": true,
	".png":  true,
	".gif":  true,
	".webp": true,
	".pdf":  true,
	".doc":  true,
	".docx": true,
	".xls":  true,
	".xlsx": true,
	".txt":  true,
	".zip":  true,
	".ogg":  true,
	".mp3":  true,
	".m4a":  true,
	".wav":  true,
}

const defaultMaxChatStorageBytes int64 = 5 * 1024 * 1024 * 1024
const localDirCacheTTL = 30 * time.Second

type cachedDirUsage struct {
	used      int64
	checkedAt time.Time
}

var (
	uploadCapMu         sync.Mutex
	inFlightUploadBytes int64
	dirUsageCache       = make(map[string]cachedDirUsage)
)

func maxChatStorageBytes() int64 {
	if v := strings.TrimSpace(os.Getenv("CHAT_MAX_STORAGE_BYTES")); v != "" {
		if n, err := strconv.ParseInt(v, 10, 64); err == nil && n > 0 {
			return n
		}
	}
	return defaultMaxChatStorageBytes
}

func localDirBytes(dir string) (int64, error) {
	if dir == "" {
		return 0, nil
	}
	var total int64
	err := filepath.WalkDir(dir, func(_ string, d fs.DirEntry, err error) error {
		if err != nil {
			if os.IsNotExist(err) {
				return nil
			}
			return err
		}
		if d.IsDir() || !d.Type().IsRegular() {
			return nil
		}
		info, err := d.Info()
		if err != nil {
			if os.IsNotExist(err) {
				return nil
			}
			return err
		}
		total += info.Size()
		return nil
	})
	if os.IsNotExist(err) {
		return 0, nil
	}
	return total, err
}

// reserveLocalUploadSpace avoids synchronous full-tree WalkDir on every upload
// by caching per-directory byte usage and only re-walking outside the mutex
// when stale (>30s) or when the cached total approaches the storage cap.
func reserveLocalUploadSpace(dir string, incoming int64) (func(int64), bool, error) {
	if dir == "" {
		return func(int64) {}, true, nil
	}
	if incoming < 0 {
		return nil, false, nil
	}
	limit := maxChatStorageBytes()
	now := time.Now()

	uploadCapMu.Lock()
	cached, ok := dirUsageCache[dir]
	needScan := !ok || now.Sub(cached.checkedAt) > localDirCacheTTL || cached.used+inFlightUploadBytes+incoming > limit
	uploadCapMu.Unlock()

	if needScan {
		used, err := localDirBytes(dir)
		if err != nil {
			return nil, false, err
		}
		uploadCapMu.Lock()
		if len(dirUsageCache) >= 64 {
			dirUsageCache = make(map[string]cachedDirUsage)
		}
		dirUsageCache[dir] = cachedDirUsage{used: used, checkedAt: time.Now()}
		cached = dirUsageCache[dir]
		uploadCapMu.Unlock()
	}

	uploadCapMu.Lock()
	defer uploadCapMu.Unlock()
	cached = dirUsageCache[dir]
	if cached.used+inFlightUploadBytes+incoming > limit {
		return nil, false, nil
	}
	inFlightUploadBytes += incoming
	return func(written int64) {
		uploadCapMu.Lock()
		inFlightUploadBytes -= incoming
		if c, exists := dirUsageCache[dir]; exists && written > 0 {
			c.used += written
			dirUsageCache[dir] = c
		}
		uploadCapMu.Unlock()
	}, true, nil
}

func sanitizeUploadFilename(name string) string {
	var b strings.Builder
	for _, r := range name {
		if r < 0x20 || r == 0x7f {
			continue
		}
		if r == '\\' {
			b.WriteByte('/')
			continue
		}
		b.WriteRune(r)
	}
	base := strings.TrimSpace(filepath.Base(b.String()))
	if base == "" || base == "." || base == ".." {
		return "file"
	}
	return base
}

func validUploadMagic(ext string, head []byte, lowerMime string) bool {
	switch ext {
	case ".jpg", ".jpeg":
		return lowerMime == "image/jpeg"
	case ".png":
		return lowerMime == "image/png"
	case ".gif":
		return lowerMime == "image/gif"
	case ".webp":
		return lowerMime == "image/webp"
	case ".pdf":
		return bytes.HasPrefix(head, []byte("%PDF-"))
	case ".zip", ".docx", ".xlsx":
		return bytes.HasPrefix(head, []byte("PK\x03\x04"))
	case ".doc", ".xls":
		return bytes.HasPrefix(head, []byte{0xD0, 0xCF, 0x11, 0xE0, 0xA1, 0xB1, 0x1A, 0xE1})
	case ".ogg":
		return bytes.HasPrefix(head, []byte("OggS"))
	case ".wav":
		return len(head) >= 12 && bytes.HasPrefix(head, []byte("RIFF")) && bytes.Equal(head[8:12], []byte("WAVE"))
	case ".mp3":
		return bytes.HasPrefix(head, []byte("ID3")) || (len(head) >= 2 && head[0] == 0xFF && (head[1]&0xE0) == 0xE0)
	case ".m4a":
		return len(head) >= 8 && bytes.Equal(head[4:8], []byte("ftyp"))
	case ".txt":
		return bytes.IndexByte(head, 0) < 0
	default:
		return false
	}
}

// POST /chat/api/upload
func (s *Server) HandleUpload(w http.ResponseWriter, r *http.Request, user *User) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "Invalid request method.")
		return
	}
	if isReadOnlyUser(user) {
		writeJSONError(w, http.StatusForbidden, "Read-only users cannot upload files.")
		return
	}
	if !s.allowUserAction("upload", user.Extension, 0.35, 10) {
		writeJSONError(w, http.StatusTooManyRequests, "Too many upload requests.")
		return
	}
	// Extend per-request deadlines for legitimate up-to-25 MB uploads on slow links.
	rc := http.NewResponseController(w)
	_ = rc.SetReadDeadline(time.Now().Add(10 * time.Minute))
	_ = rc.SetWriteDeadline(time.Now().Add(10 * time.Minute))

	const maxUploadSize = 25 * 1024 * 1024
	r.Body = http.MaxBytesReader(w, r.Body, maxUploadSize)

	if err := r.ParseMultipartForm(4 << 20); err != nil {
		writeJSONError(w, http.StatusBadRequest, "The file is too large (max 25 MB).")
		return
	}
	defer func() {
		if r.MultipartForm != nil {
			_ = r.MultipartForm.RemoveAll()
		}
	}()

	file, handler, err := r.FormFile("file")
	if err != nil {
		writeJSONError(w, http.StatusBadRequest, "No file to upload.")
		return
	}
	defer file.Close()

	origName := sanitizeUploadFilename(handler.Filename)
	ext := strings.ToLower(filepath.Ext(origName))
	fileSize := handler.Size

	if !allowedUploadExts[ext] {
		writeJSONError(w, http.StatusBadRequest, "Unsupported file extension.")
		return
	}

	sniffBuf := make([]byte, 512)
	n, readErr := io.ReadFull(file, sniffBuf)
	if errors.Is(readErr, io.EOF) || n == 0 {
		writeJSONError(w, http.StatusBadRequest, "The uploaded file is empty.")
		return
	}
	if readErr != nil && !errors.Is(readErr, io.ErrUnexpectedEOF) {
		writeJSONError(w, http.StatusBadRequest, "Could not read the uploaded file.")
		return
	}
	head := sniffBuf[:n]
	detectedMime := http.DetectContentType(head)
	var reader io.Reader = io.MultiReader(bytes.NewReader(head), file)
	if seeker, ok := file.(io.Seeker); ok {
		if _, err := seeker.Seek(0, io.SeekStart); err == nil {
			reader = file
		}
	}

	lowerMime := strings.ToLower(detectedMime)
	if strings.Contains(lowerMime, "html") || strings.Contains(lowerMime, "xml") {
		writeJSONError(w, http.StatusBadRequest, "This file type cannot be uploaded for security reasons.")
		return
	}

	isImage := ext == ".jpg" || ext == ".jpeg" || ext == ".png" || ext == ".webp" || ext == ".gif"
	isAudio := ext == ".ogg" || ext == ".mp3" || ext == ".m4a" || ext == ".wav"
	if !validUploadMagic(ext, head, lowerMime) {
		if isImage {
			writeJSONError(w, http.StatusBadRequest, "Invalid image content.")
		} else {
			writeJSONError(w, http.StatusBadRequest, "Invalid file content for extension.")
		}
		return
	}

	randBytes := make([]byte, 8)
	if _, err := rand.Read(randBytes); err != nil {
		writeInternalError(w, "Could not generate upload identifier", err)
		return
	}
	secretKey := ""
	if s.cfg != nil {
		secretKey = s.cfg.SecretKey
	}
	uniqueBase := signedUploadBase(secretKey, user.Extension, fmt.Sprintf("%d_%s", time.Now().Unix(), hex.EncodeToString(randBytes)))
	savedFileName := uniqueBase + ext

	var subDir string
	var publicURL string
	var thumbURL string

	uploadType := r.URL.Query().Get("type")
	if uploadType == "" {
		uploadType = r.FormValue("type")
	}

	files := s.files()
	ctx := r.Context()
	if isImage {
		if uploadType == "avatar" {
			subDir = "avatars"
			publicURL = "/chat/media/avatars/" + savedFileName
		} else {
			subDir = "images"
			publicURL = "/chat/media/images/" + savedFileName
		}
	} else {
		subDir = "docs"
		publicURL = "/chat/media/docs/" + savedFileName
	}

	store := files.Primary()
	var writtenBytes int64
	if store.Name() == "local" && files.Local != nil {
		releaseSpace, allowed, capErr := reserveLocalUploadSpace(files.Local.dir, fileSize)
		if capErr != nil {
			writeInternalError(w, "Could not verify upload storage capacity", capErr)
			return
		}
		if !allowed {
			writeJSONError(w, http.StatusInsufficientStorage, "Chat upload storage limit reached.")
			return
		}
		defer func() { releaseSpace(writtenBytes) }()
	}
	if err := store.Put(ctx, subDir+"/"+savedFileName, reader, fileSize, detectedMime); err != nil {
		log.Printf("[Upload] Could not store %s/%s (%s): %v", subDir, savedFileName, store.Name(), err)
		writeInternalError(w, "Could not save the file", err)
		return
	}
	writtenBytes = fileSize

	if isImage {
		thumbFileName := uniqueBase + "_thumb" + ext
		if thumb, ok := makeThumbnail(file, ext); ok {
			if err := store.Put(ctx, "thumbs/"+thumbFileName, bytes.NewReader(thumb), int64(len(thumb)), detectedMime); err == nil {
				thumbURL = "/chat/media/thumbs/" + thumbFileName
				writtenBytes += int64(len(thumb))
			} else {
				log.Printf("[Upload] Could not store thumbnail %s: %v", thumbFileName, err)
			}
		}
		if thumbURL == "" {
			thumbURL = publicURL
		}
	}

	msgType := "file"
	if isImage {
		msgType = "image"
	} else if isAudio || uploadType == "audio" {
		msgType = "audio"
	}

	writeJSON(w, http.StatusOK, map[string]interface{}{
		"success":        true,
		"msg_type":       msgType,
		"attachment_url": publicURL,
		"thumb_url":      thumbURL,
		"file_name":      origName,
		"file_size":      fileSize,
		"mime_type":      detectedMime,
	})
}

// GET /chat/media/* (CH-3, CH-5)
func (s *Server) HandleMedia(w http.ResponseWriter, r *http.Request, user *User) {
	if r.Method != http.MethodGet && r.Method != http.MethodHead {
		writeJSONError(w, http.StatusMethodNotAllowed, "Invalid request method.")
		return
	}
	setSameHostCORSForDomain(w, r, s.portalDomain())
	w.Header().Set("Cache-Control", "private, max-age=86400")
	w.Header().Set("X-Content-Type-Options", "nosniff")
	w.Header().Set("Content-Security-Policy", "default-src 'none'; sandbox")

	subPath := strings.TrimPrefix(r.URL.Path, "/chat/media/")
	subPath = strings.TrimPrefix(subPath, "/media/")
	cleanPath := filepath.Clean(subPath)

	if strings.Contains(cleanPath, "..") {
		http.Error(w, "Forbidden", http.StatusForbidden)
		return
	}

	key := filepath.ToSlash(cleanPath)
	if !validMediaKey(key) {
		http.NotFound(w, r)
		return
	}

	filename := path.Base(key)

	secretKey := ""
	if s.cfg != nil {
		secretKey = s.cfg.SecretKey
	}
	if !attachmentOwnedBy(secretKey, key, user.Extension) {
		ok, err := CanAccessAttachment(key, user.Extension)
		if err != nil || !ok {
			http.Error(w, "Forbidden: you have no access to this media", http.StatusForbidden)
			return
		}
	}

	ext := strings.ToLower(path.Ext(key))
	isImage := ext == ".jpg" || ext == ".jpeg" || ext == ".png" || ext == ".webp" || ext == ".gif"

	if !isImage {
		w.Header().Set("Content-Disposition", fmt.Sprintf("attachment; filename=%q", filename))
	} else {
		w.Header().Set("Content-Disposition", "inline")
	}

	// Extend per-request write deadline for large media streaming.
	_ = http.NewResponseController(w).SetWriteDeadline(time.Now().Add(15 * time.Minute))

	ctype := mime.TypeByExtension(ext)
	if ctype == "" {
		ctype = "application/octet-stream"
	}

	files := s.files()
	// Open local file atomically via LocalStore.openRegular (os.OpenRoot +
	// Lstat + os.SameFile) and serve with http.ServeContent — eliminates
	// os.Stat -> ServeFile TOCTOU during live Local->S3 migration and blocks
	// both escaping and intra-root planted symlinks.
	if files.Local != nil && files.Local.dir != "" {
		if f, st, openErr := files.Local.openRegular(key); openErr == nil {
			defer f.Close()
			w.Header().Set("Content-Type", ctype)
			http.ServeContent(w, r, filename, st.ModTime(), f)
			return
		}
	}

	rc, size, err := files.Open(r.Context(), key)
	if errors.Is(err, ErrNotFound) {
		http.NotFound(w, r)
		return
	}
	if err != nil {
		log.Printf("[Media] Could not read %s: %v", key, err)
		http.Error(w, "Storage unavailable", http.StatusBadGateway)
		return
	}
	defer rc.Close()
	w.Header().Set("Content-Type", ctype)
	if size > 0 {
		w.Header().Set("Content-Length", strconv.FormatInt(size, 10))
	}
	if r.Method == http.MethodHead {
		return
	}
	_, _ = io.Copy(w, rc)
}

// Thumbnail bounds: cap BOTH total pixels (25 MP) AND per-axis width/height
// (8192 px) BEFORE decoding pixels so extreme aspect ratios like 40,000,000x1
// cannot trigger multi-GB resampler allocations, and bound concurrent thumbnail
// decodes to 2 goroutines at once.
const (
	maxThumbPixels = 25_000_000
	maxThumbDim    = 8192
	thumbMaxEdge   = 300
)

var thumbSem = make(chan struct{}, 2)

// makeThumbnail scales JPEG/PNG/GIF images to fit 300x300 using stdlib decoders
// + golang.org/x/image/draw (no abandoned imaging / TIFF / BMP decoders).
func makeThumbnail(file io.ReadSeeker, ext string) (out []byte, ok bool) {
	ext = strings.ToLower(ext)
	if ext != ".jpg" && ext != ".jpeg" && ext != ".png" && ext != ".gif" {
		return nil, false
	}
	// Acquire thumbnail semaphore with short timeout so bursts never pile up RAM.
	select {
	case thumbSem <- struct{}{}:
		defer func() { <-thumbSem }()
	case <-time.After(2 * time.Second):
		return nil, false
	}
	defer func() {
		if rec := recover(); rec != nil {
			log.Printf("[Upload] Thumbnail panic recovered: %v", rec)
			out = nil
			ok = false
		}
	}()

	if _, err := file.Seek(0, io.SeekStart); err != nil {
		return nil, false
	}
	cfg, format, err := image.DecodeConfig(file)
	if err != nil || cfg.Width <= 0 || cfg.Height <= 0 ||
		cfg.Width > maxThumbDim || cfg.Height > maxThumbDim ||
		int64(cfg.Width)*int64(cfg.Height) > maxThumbPixels {
		return nil, false
	}
	if format != "jpeg" && format != "png" && format != "gif" {
		return nil, false
	}
	if _, err := file.Seek(0, io.SeekStart); err != nil {
		return nil, false
	}
	img, _, err := image.Decode(file)
	if err != nil {
		return nil, false
	}

	b := img.Bounds()
	srcW, srcH := b.Dx(), b.Dy()
	if srcW <= 0 || srcH <= 0 {
		return nil, false
	}
	dstW, dstH := srcW, srcH
	if srcW > thumbMaxEdge || srcH > thumbMaxEdge {
		if srcW >= srcH {
			dstW = thumbMaxEdge
			dstH = max(1, (srcH*thumbMaxEdge+srcW/2)/srcW)
		} else {
			dstH = thumbMaxEdge
			dstW = max(1, (srcW*thumbMaxEdge+srcH/2)/srcH)
		}
	}

	dst := image.NewRGBA(image.Rect(0, 0, dstW, dstH))
	draw.BiLinear.Scale(dst, dst.Bounds(), img, b, draw.Over, nil)

	var buf bytes.Buffer
	switch ext {
	case ".jpg", ".jpeg":
		err = jpeg.Encode(&buf, dst, &jpeg.Options{Quality: 85})
	case ".png":
		err = png.Encode(&buf, dst)
	case ".gif":
		err = gif.Encode(&buf, dst, nil)
	default:
		return nil, false
	}
	if err != nil {
		return nil, false
	}
	return buf.Bytes(), true
}

func writeInternalError(w http.ResponseWriter, msg string, err error) {
	log.Printf("[HTTP] %s: %v", msg, err)
	writeJSONError(w, http.StatusInternalServerError, msg+".")
}

func writeActionError(w http.ResponseWriter, fallbackMsg string, err error) {
	var ue userError
	if errors.As(err, &ue) {
		writeJSONError(w, http.StatusBadRequest, ue.Error())
		return
	}
	if errors.Is(err, errNotChatUser) {
		writeJSONError(w, http.StatusBadRequest, errNotChatUser.Error()+".")
		return
	}
	writeInternalError(w, fallbackMsg, err)
}

func (s *Server) files() *Storage {
	if s.storage != nil {
		return s.storage
	}
	dir := ""
	if s.cfg != nil {
		dir = s.cfg.UploadDir
	}
	return NewStorage(dir, "")
}

// GET /chat/ws
func (s *Server) HandleWS(w http.ResponseWriter, r *http.Request) {
	if s.tryCcLiveWS(w, r) || s.tryBrowserNoticesWS(w, r) {
		return
	}
	token := ExtractToken(r)
	if token == "" {
		log.Printf("[WS Auth Failed] Missing token for %s (from %s)", r.URL.Path, r.RemoteAddr)
		http.Error(w, "Unauthorized: missing token", http.StatusUnauthorized)
		return
	}

	user, tokenExp, err := validateBearerTokenWithExpiry(token, s.cfg.SecretKey)
	if err != nil {
		log.Printf("[WS Auth Failed] Invalid token for %s: %v (remote: %s)", r.URL.Path, err, r.RemoteAddr)
		http.Error(w, "Unauthorized: invalid or expired session", http.StatusUnauthorized)
		return
	}

	if !s.hub.CanAcceptClient(user.Extension) {
		http.Error(w, "Too many active connections", http.StatusTooManyRequests)
		return
	}

	u := s.wsUpgrader()
	conn, err := u.Upgrade(w, r, nil)
	if err != nil {
		log.Printf("[WS] Upgrade failed for ext %s: %v", user.Extension, err)
		return
	}

	client := &Client{
		hub:            s.hub,
		conn:           conn,
		user:           user,
		send:           make(chan []byte, 256),
		tokenExpiresAt: tokenExp,
		tokenEpoch:     user.TokenEpoch,
		active:         r.URL.Query().Get("active") != "0",
	}

	select {
	case client.hub.register <- client:
	case <-client.hub.stop:
		_ = conn.Close()
		return
	}

	goSafe("ws.writePump", client.writePump)
	goSafe("ws.readPump", client.readPump)
}

func validateGroupAvatarURL(secret, rawURL, ext string) (string, bool) {
	if rawURL == "" {
		return "", true
	}
	if !validMediaURL(rawURL) {
		return "", false
	}
	key := canonicalMediaKey(rawURL)
	if !strings.HasPrefix(key, "avatars/") {
		return "", false
	}
	if !attachmentOwnedBy(secret, rawURL, ext) {
		return "", false
	}
	return "/chat/media/" + key, true
}

// POST /chat/api/conversations/group (CH-G1, CH-G2, CH-G3, CH-G4)
func (s *Server) HandleCreateGroup(w http.ResponseWriter, r *http.Request, user *User) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "Invalid request method.")
		return
	}
	if isReadOnlyUser(user) {
		writeJSONError(w, http.StatusForbidden, "Read-only users cannot create groups.")
		return
	}
	if !s.allowUserAction("create_group", user.Extension, 0.2, 5) {
		writeJSONError(w, http.StatusTooManyRequests, "Too many requests.")
		return
	}

	r.Body = http.MaxBytesReader(w, r.Body, 64*1024)
	var body struct {
		Title       string   `json:"title"`
		AvatarURL   string   `json:"avatar_url"`
		Description string   `json:"description"`
		Members     []string `json:"members"`
	}
	if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
		writeJSONError(w, http.StatusBadRequest, "Invalid request body.")
		return
	}

	body.Title = strings.TrimSpace(body.Title)
	if body.Title == "" {
		writeJSONError(w, http.StatusBadRequest, "The group name is required.")
		return
	}

	avatarURL, ok := validateGroupAvatarURL(s.cfg.SecretKey, strings.TrimSpace(body.AvatarURL), user.Extension)
	if !ok {
		writeJSONError(w, http.StatusBadRequest, "Invalid group image.")
		return
	}

	conv, sysMsg, err := CreateGroupConversation(body.Title, user.Extension, avatarURL, body.Description, body.Members)
	if err != nil {
		writeActionError(w, "Could not create the group", err)
		return
	}

	participants, _ := GetParticipants(conv.ID)
	createdPayload, _ := json.Marshal(map[string]interface{}{
		"event": "group_created",
		"data":  conv,
	})
	var sysMsgPayload []byte
	if sysMsg != nil {
		sysMsgPayload, _ = json.Marshal(map[string]interface{}{
			"event": "new_message",
			"data":  sysMsg,
		})
	}

	for _, ext := range participants {
		s.hub.SendToExtension(ext, createdPayload)
		if sysMsgPayload != nil {
			s.hub.SendToExtension(ext, sysMsgPayload)
		}

		if ext != user.Extension {
			pushTitle := conv.Title
			pushBody := fmt.Sprintf("%s sizi \"%s\" grubuna ekledi", user.FullName, conv.Title)
			TriggerFcmPush(ext, pushTitle, pushBody, "group_created", map[string]string{
				"conversation_id":   strconv.Itoa(conv.ID),
				"conversation_type": "group",
				"group_title":       conv.Title,
			})
		}
	}

	writeJSON(w, http.StatusOK, map[string]interface{}{
		"success":      true,
		"conversation": conv,
	})
}

// GET /chat/api/conversations/group?conversation_id=X (CH-G1)
func (s *Server) HandleGetGroupDetails(w http.ResponseWriter, r *http.Request, user *User) {
	if r.Method != http.MethodGet && r.Method != http.MethodHead {
		writeJSONError(w, http.StatusMethodNotAllowed, "Invalid request method.")
		return
	}
	convIDStr := r.URL.Query().Get("conversation_id")
	convID, err := strconv.Atoi(convIDStr)
	if err != nil || convID <= 0 {
		writeJSONError(w, http.StatusBadRequest, "Invalid conversation_id.")
		return
	}

	isPart, err := IsParticipant(convID, user.Extension)
	if err != nil || !isPart {
		writeJSONError(w, http.StatusForbidden, "You have no access to this conversation.")
		return
	}

	conv, err := GetGroupDetails(convID, user.Extension)
	if err != nil {
		writeActionError(w, "Could not load the group details", err)
		return
	}

	onlineCount := 0
	for i := range conv.Participants {
		conv.Participants[i].IsOnline = s.hub.IsOnline(conv.Participants[i].Extension)
		if conv.Participants[i].IsOnline {
			onlineCount++
		}
	}
	conv.OnlineCount = onlineCount

	writeJSON(w, http.StatusOK, map[string]interface{}{
		"success":      true,
		"conversation": conv,
	})
}

// POST /chat/api/conversations/group/update (CH-G1, CH-G4)
func (s *Server) HandleUpdateGroup(w http.ResponseWriter, r *http.Request, user *User) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "Invalid request method.")
		return
	}
	if isReadOnlyUser(user) {
		writeJSONError(w, http.StatusForbidden, "Read-only users cannot update groups.")
		return
	}
	if !s.allowUserAction("group_mut", user.Extension, 0.5, 10) {
		writeJSONError(w, http.StatusTooManyRequests, "Too many requests.")
		return
	}

	r.Body = http.MaxBytesReader(w, r.Body, 64*1024)
	var body struct {
		ConversationID int    `json:"conversation_id"`
		Title          string `json:"title"`
		AvatarURL      string `json:"avatar_url"`
		Description    string `json:"description"`
	}
	if err := json.NewDecoder(r.Body).Decode(&body); err != nil || body.ConversationID <= 0 {
		writeJSONError(w, http.StatusBadRequest, "Invalid request parameters.")
		return
	}

	isAdmin, err := IsGroupAdmin(body.ConversationID, user.Extension)
	if err != nil || !isAdmin {
		writeJSONError(w, http.StatusForbidden, "You must be a group admin to update the group.")
		return
	}

	cur, _ := GetConversationByID(body.ConversationID)
	avatarURL := strings.TrimSpace(body.AvatarURL)
	if avatarURL != "" {
		if cur == nil || cur.AvatarURL != avatarURL {
			canonical, ok := validateGroupAvatarURL(s.cfg.SecretKey, avatarURL, user.Extension)
			if !ok {
				writeJSONError(w, http.StatusBadRequest, "Invalid group image.")
				return
			}
			avatarURL = canonical
		}
	}

	sysMsg, err := UpdateGroupInfo(body.ConversationID, user.Extension, body.Title, avatarURL, body.Description)
	if err != nil {
		writeActionError(w, "Could not update the group", err)
		return
	}
	if cur != nil && cur.AvatarURL != avatarURL {
		s.hub.removeUnusedAvatar(cur.AvatarURL)
	}

	conv, err := GetConversationByID(body.ConversationID)
	if err != nil {
		writeActionError(w, "Could not read the updated group", err)
		return
	}
	participants, _ := GetParticipants(body.ConversationID)

	updatePayload, _ := json.Marshal(map[string]interface{}{
		"event": "group_updated",
		"data": map[string]interface{}{
			"conversation_id": body.ConversationID,
			"title":           conv.Title,
			"avatar_url":      conv.AvatarURL,
			"description":     conv.Description,
		},
	})
	var sysMsgPayload []byte
	if sysMsg != nil {
		sysMsgPayload, _ = json.Marshal(map[string]interface{}{
			"event": "new_message",
			"data":  sysMsg,
		})
	}

	for _, ext := range participants {
		s.hub.SendToExtension(ext, updatePayload)
		if sysMsgPayload != nil {
			s.hub.SendToExtension(ext, sysMsgPayload)
		}
	}

	writeJSON(w, http.StatusOK, map[string]interface{}{
		"success":      true,
		"conversation": conv,
	})
}

// POST /chat/api/conversations/group/members/add (CH-G1, CH-G2, CH-G3)
func (s *Server) HandleAddGroupMembers(w http.ResponseWriter, r *http.Request, user *User) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "Invalid request method.")
		return
	}
	if isReadOnlyUser(user) {
		writeJSONError(w, http.StatusForbidden, "Read-only users cannot modify group membership.")
		return
	}
	if !s.allowUserAction("group_mut", user.Extension, 0.5, 10) {
		writeJSONError(w, http.StatusTooManyRequests, "Too many requests.")
		return
	}

	r.Body = http.MaxBytesReader(w, r.Body, 64*1024)
	var body struct {
		ConversationID int      `json:"conversation_id"`
		Extensions     []string `json:"extensions"`
	}
	if err := json.NewDecoder(r.Body).Decode(&body); err != nil || body.ConversationID <= 0 || len(body.Extensions) == 0 {
		writeJSONError(w, http.StatusBadRequest, "Invalid request parameters.")
		return
	}

	isAdmin, err := IsGroupAdmin(body.ConversationID, user.Extension)
	if err != nil || !isAdmin {
		writeJSONError(w, http.StatusForbidden, "You must be a group admin to add members.")
		return
	}

	added, sysMsg, err := AddGroupMembers(body.ConversationID, user.Extension, body.Extensions)
	if err != nil {
		writeActionError(w, "Could not add the members", err)
		return
	}

	conv, _ := GetConversationByID(body.ConversationID)
	participants, _ := GetParticipants(body.ConversationID)

	addedPayload, _ := json.Marshal(map[string]interface{}{
		"event": "group_member_added",
		"data": map[string]interface{}{
			"conversation_id": body.ConversationID,
			"members":         added,
			"actor":           user.Extension,
		},
	})
	var sysMsgPayload []byte
	if sysMsg != nil {
		sysMsgPayload, _ = json.Marshal(map[string]interface{}{
			"event": "new_message",
			"data":  sysMsg,
		})
	}

	for _, ext := range participants {
		s.hub.SendToExtension(ext, addedPayload)
		if sysMsgPayload != nil {
			s.hub.SendToExtension(ext, sysMsgPayload)
		}
	}

	title := ""
	if conv != nil {
		title = conv.Title
	}
	for _, ext := range added {
		pushBody := fmt.Sprintf("%s sizi \"%s\" grubuna ekledi", user.FullName, title)
		TriggerFcmPush(ext, title, pushBody, "group_member_added", map[string]string{
			"conversation_id":   strconv.Itoa(body.ConversationID),
			"conversation_type": "group",
			"group_title":       title,
		})
	}

	writeJSON(w, http.StatusOK, map[string]interface{}{
		"success": true,
		"added":   added,
	})
}

// POST /chat/api/conversations/group/members/remove (CH-G1, CH-G6)
func (s *Server) HandleRemoveGroupMember(w http.ResponseWriter, r *http.Request, user *User) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "Invalid request method.")
		return
	}
	if isReadOnlyUser(user) {
		writeJSONError(w, http.StatusForbidden, "Read-only users cannot modify group membership.")
		return
	}
	if !s.allowUserAction("group_mut", user.Extension, 0.5, 10) {
		writeJSONError(w, http.StatusTooManyRequests, "Too many requests.")
		return
	}

	r.Body = http.MaxBytesReader(w, r.Body, 64*1024)
	var body struct {
		ConversationID int    `json:"conversation_id"`
		Extension      string `json:"extension"`
	}
	if err := json.NewDecoder(r.Body).Decode(&body); err != nil || body.ConversationID <= 0 || body.Extension == "" {
		writeJSONError(w, http.StatusBadRequest, "Invalid request parameters.")
		return
	}

	isAdmin, err := IsGroupAdmin(body.ConversationID, user.Extension)
	if err != nil || !isAdmin {
		writeJSONError(w, http.StatusForbidden, "You must be a group admin to remove members.")
		return
	}

	sysMsg, err := RemoveGroupMember(body.ConversationID, user.Extension, body.Extension)
	if err != nil {
		writeActionError(w, "Could not remove the member", err)
		return
	}

	removedPayload, _ := json.Marshal(map[string]interface{}{
		"event": "group_member_removed",
		"data": map[string]interface{}{
			"conversation_id": body.ConversationID,
			"extension":       body.Extension,
			"actor":           user.Extension,
		},
	})
	s.hub.SendToExtension(body.Extension, removedPayload)

	participants, _ := GetParticipants(body.ConversationID)
	var sysMsgPayload []byte
	if sysMsg != nil {
		sysMsgPayload, _ = json.Marshal(map[string]interface{}{
			"event": "new_message",
			"data":  sysMsg,
		})
	}

	for _, ext := range participants {
		s.hub.SendToExtension(ext, removedPayload)
		if sysMsgPayload != nil {
			s.hub.SendToExtension(ext, sysMsgPayload)
		}
	}

	writeJSON(w, http.StatusOK, map[string]interface{}{
		"success": true,
	})
}

// POST /chat/api/conversations/group/members/role (CH-G1)
func (s *Server) HandleUpdateGroupMemberRole(w http.ResponseWriter, r *http.Request, user *User) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "Invalid request method.")
		return
	}
	if isReadOnlyUser(user) {
		writeJSONError(w, http.StatusForbidden, "Read-only users cannot change group roles.")
		return
	}
	if !s.allowUserAction("group_mut", user.Extension, 0.5, 10) {
		writeJSONError(w, http.StatusTooManyRequests, "Too many requests.")
		return
	}

	r.Body = http.MaxBytesReader(w, r.Body, 64*1024)
	var body struct {
		ConversationID int    `json:"conversation_id"`
		Extension      string `json:"extension"`
		Role           string `json:"role"`
	}
	if err := json.NewDecoder(r.Body).Decode(&body); err != nil || body.ConversationID <= 0 || body.Extension == "" || (body.Role != "admin" && body.Role != "member") {
		writeJSONError(w, http.StatusBadRequest, "Invalid request parameters.")
		return
	}

	isAdmin, err := IsGroupAdmin(body.ConversationID, user.Extension)
	if err != nil || !isAdmin {
		writeJSONError(w, http.StatusForbidden, "You must be a group admin to change roles.")
		return
	}

	err = UpdateGroupMemberRole(body.ConversationID, user.Extension, body.Extension, body.Role)
	if err != nil {
		writeActionError(w, "Could not update the member role", err)
		return
	}

	participants, _ := GetParticipants(body.ConversationID)
	rolePayload, _ := json.Marshal(map[string]interface{}{
		"event": "group_role_updated",
		"data": map[string]interface{}{
			"conversation_id": body.ConversationID,
			"extension":       body.Extension,
			"role":            body.Role,
			"actor":           user.Extension,
		},
	})
	for _, ext := range participants {
		s.hub.SendToExtension(ext, rolePayload)
	}

	writeJSON(w, http.StatusOK, map[string]interface{}{
		"success": true,
	})
}

// POST /chat/api/conversations/group/leave (CH-G1)
func (s *Server) HandleLeaveGroup(w http.ResponseWriter, r *http.Request, user *User) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "Invalid request method.")
		return
	}
	if isReadOnlyUser(user) {
		writeJSONError(w, http.StatusForbidden, "Read-only users cannot leave groups.")
		return
	}

	r.Body = http.MaxBytesReader(w, r.Body, 64*1024)
	var body struct {
		ConversationID int `json:"conversation_id"`
	}
	if err := json.NewDecoder(r.Body).Decode(&body); err != nil || body.ConversationID <= 0 {
		writeJSONError(w, http.StatusBadRequest, "Invalid request parameters.")
		return
	}

	isPart, err := IsParticipant(body.ConversationID, user.Extension)
	if err != nil || !isPart {
		writeJSONError(w, http.StatusForbidden, "You are not an active member of this group.")
		return
	}

	sysMsg, err := LeaveGroup(body.ConversationID, user.Extension)
	if err != nil {
		writeActionError(w, "Could not leave the group", err)
		return
	}

	leftPayload, _ := json.Marshal(map[string]interface{}{
		"event": "group_member_removed",
		"data": map[string]interface{}{
			"conversation_id": body.ConversationID,
			"extension":       user.Extension,
			"actor":           user.Extension,
		},
	})
	s.hub.SendToExtension(user.Extension, leftPayload)

	participants, _ := GetParticipants(body.ConversationID)
	var sysMsgPayload []byte
	if sysMsg != nil {
		sysMsgPayload, _ = json.Marshal(map[string]interface{}{
			"event": "new_message",
			"data":  sysMsg,
		})
	}

	for _, ext := range participants {
		s.hub.SendToExtension(ext, leftPayload)
		if sysMsgPayload != nil {
			s.hub.SendToExtension(ext, sysMsgPayload)
		}
	}

	writeJSON(w, http.StatusOK, map[string]interface{}{
		"success": true,
	})
}

// POST /chat/api/conversations/group/delete (CH-G1, CH-G7)
func (s *Server) HandleDeleteGroup(w http.ResponseWriter, r *http.Request, user *User) {
	if r.Method != http.MethodPost {
		writeJSONError(w, http.StatusMethodNotAllowed, "Invalid request method.")
		return
	}
	if isReadOnlyUser(user) {
		writeJSONError(w, http.StatusForbidden, "Read-only users cannot delete groups.")
		return
	}
	if !s.allowUserAction("group_mut", user.Extension, 0.5, 10) {
		writeJSONError(w, http.StatusTooManyRequests, "Too many requests.")
		return
	}

	r.Body = http.MaxBytesReader(w, r.Body, 64*1024)
	var body struct {
		ConversationID int `json:"conversation_id"`
	}
	if err := json.NewDecoder(r.Body).Decode(&body); err != nil || body.ConversationID <= 0 {
		writeJSONError(w, http.StatusBadRequest, "Invalid request parameters.")
		return
	}

	isAdmin, err := IsGroupAdmin(body.ConversationID, user.Extension)
	if err != nil || !isAdmin {
		writeJSONError(w, http.StatusForbidden, "You must be a group admin to delete the group.")
		return
	}

	participants, _ := GetParticipants(body.ConversationID)

	err = DeleteGroup(body.ConversationID, user.Extension)
	if err != nil {
		writeActionError(w, "Could not delete the group", err)
		return
	}

	deletedPayload, _ := json.Marshal(map[string]interface{}{
		"event": "group_deleted",
		"data": map[string]interface{}{
			"conversation_id": body.ConversationID,
		},
	})

	for _, ext := range participants {
		s.hub.SendToExtension(ext, deletedPayload)
	}

	writeJSON(w, http.StatusOK, map[string]interface{}{
		"success": true,
	})
}

// internalNotifyEvents: what the PBX may push to the apps over this endpoint.
var internalNotifyEvents = map[string]bool{"voicemail": true}

func validNotifyExt(ext string) bool {
	if len(ext) < 2 || len(ext) > 16 {
		return false
	}
	for i := 0; i < len(ext); i++ {
		if ext[i] < '0' || ext[i] > '9' {
			return false
		}
	}
	return true
}

// POST /api/internal/notify (Internal only): {"extension": "1001", "event": "voicemail", "data": {...}}
func (s *Server) HandleInternalNotify(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost || !s.internalRequestAllowedForScope(r, "notify") {
		writeJSONError(w, http.StatusForbidden, "Access denied.")
		return
	}
	var req struct {
		Extension string                 `json:"extension"`
		Event     string                 `json:"event"`
		Data      map[string]interface{} `json:"data"`
	}
	if err := json.NewDecoder(http.MaxBytesReader(w, r.Body, 16*1024)).Decode(&req); err != nil ||
		!validNotifyExt(req.Extension) || !internalNotifyEvents[req.Event] {
		writeJSONError(w, http.StatusBadRequest, "invalid request")
		return
	}
	s.browserNotices.publish(req.Extension, browserNoticeMessage{Event: req.Event})
	msg, _ := json.Marshal(map[string]interface{}{"event": req.Event, "data": req.Data})
	writeJSON(w, http.StatusOK, map[string]interface{}{
		"success":   true,
		"delivered": s.hub.SendToExtension(req.Extension, msg),
	})
}

// POST /api/internal/revoke-user (Internal only): immediately evicts cached Bearer
// tokens and disconnects active WebSockets for a revoked/deactivated user.
func (s *Server) HandleInternalRevokeUser(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost || !s.internalRequestAllowedForScope(r, "revoke") {
		writeJSONError(w, http.StatusForbidden, "Access denied.")
		return
	}
	var req struct {
		UserID    int    `json:"user_id"`
		Extension string `json:"extension"`
	}
	if err := json.NewDecoder(http.MaxBytesReader(w, r.Body, 4096)).Decode(&req); err != nil || (req.UserID <= 0 && req.Extension == "") {
		writeJSONError(w, http.StatusBadRequest, "invalid request")
		return
	}
	if req.UserID > 0 {
		EvictAuthCacheUser(req.UserID)
		if s.ccLive != nil {
			s.ccLive.revokeUser(uint64(req.UserID))
		}
		if s.browserNotices != nil {
			s.browserNotices.revokeUser(req.UserID)
		}
	}
	disconnected := 0
	if s.hub != nil {
		disconnected = s.hub.RevokeUser(req.UserID, strings.TrimSpace(req.Extension))
	}
	writeJSON(w, http.StatusOK, map[string]interface{}{
		"success":      true,
		"disconnected": disconnected,
	})
}

// GET /api/internal/presence (Internal only)
func (s *Server) HandleInternalPresence(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet && r.Method != http.MethodHead {
		writeJSONError(w, http.StatusMethodNotAllowed, "GET only.")
		return
	}
	if !s.internalRequestAllowedForScope(r, "presence") {
		writeJSONError(w, http.StatusForbidden, "Access denied.")
		return
	}
	exts := s.hub.GetOnlineExtensions()
	writeJSON(w, http.StatusOK, map[string]interface{}{
		"success": true,
		"online":  exts,
	})
}
