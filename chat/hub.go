package main

import (
	"encoding/json"
	"errors"
	"fmt"
	"log"
	"net"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/gorilla/websocket"
)

const (
	writeWait         = 10 * time.Second
	pongWait          = 60 * time.Second
	pingPeriod        = (pongWait * 9) / 10
	maxMessageSize    = 32 * 1024 // 32 KB for socket control frames (messages max 16 KB)
	maxChatWSPerExt   = 16
	maxChatWSTotal    = 4096
	maxLastSeenCount  = 4096
	lastSeenRetention = 7 * 24 * time.Hour
	wsRecheckInterval = 60 * time.Second
)

func hostWithoutPort(h string) string {
	h = strings.TrimSpace(h)
	if host, _, err := net.SplitHostPort(h); err == nil {
		return strings.ToLower(host)
	}
	return strings.ToLower(strings.Trim(h, "[]"))
}

func portOfHost(h string) string {
	h = strings.TrimSpace(h)
	if _, port, err := net.SplitHostPort(h); err == nil {
		return port
	}
	return ""
}

func isLoopbackHost(h string) bool {
	host := hostWithoutPort(h)
	return host == "localhost" || host == "127.0.0.1" || host == "::1"
}

func isLocalInterfaceIP(h string) bool {
	ip := net.ParseIP(hostWithoutPort(h))
	if ip == nil {
		return false
	}
	if ip.IsLoopback() {
		return true
	}
	addrs, err := net.InterfaceAddrs()
	if err != nil {
		return false
	}
	for _, a := range addrs {
		var ifaceIP net.IP
		switch v := a.(type) {
		case *net.IPNet:
			ifaceIP = v.IP
		case *net.IPAddr:
			ifaceIP = v.IP
		}
		if ifaceIP != nil && ip.Equal(ifaceIP) {
			return true
		}
	}
	return false
}

// requestTargetHost extracts the authoritative target host. When Apache
// mod_proxy_http appends to a client-supplied X-Forwarded-Host, the rightmost
// entry is the proxy-added host; taking index 0 would trust attacker input.
func requestTargetHost(r *http.Request) string {
	vals := r.Header.Values("X-Forwarded-Host")
	for i := len(vals) - 1; i >= 0; i-- {
		parts := strings.Split(vals[i], ",")
		for j := len(parts) - 1; j >= 0; j-- {
			if candidate := strings.TrimSpace(parts[j]); candidate != "" {
				return candidate
			}
		}
	}
	return strings.TrimSpace(r.Host)
}

func requestTargetProto(r *http.Request) string {
	vals := r.Header.Values("X-Forwarded-Proto")
	for i := len(vals) - 1; i >= 0; i-- {
		parts := strings.Split(vals[i], ",")
		for j := len(parts) - 1; j >= 0; j-- {
			if p := strings.ToLower(strings.TrimSpace(parts[j])); p == "http" || p == "https" {
				return p
			}
		}
	}
	if r.TLS != nil {
		return "https"
	}
	return ""
}

func parseHTTPOrigin(origin string) (*url.URL, bool) {
	if origin == "" || strings.ContainsAny(origin, "\r\n") {
		return nil, false
	}
	u, err := url.Parse(origin)
	if err != nil || u.Host == "" || (u.Scheme != "http" && u.Scheme != "https") {
		return nil, false
	}
	if u.User != nil || (u.Path != "" && u.Path != "/") || u.RawQuery != "" || u.Fragment != "" {
		return nil, false
	}
	return u, true
}

func effectivePort(scheme, rawPort string) string {
	if rawPort != "" {
		return rawPort
	}
	if scheme == "https" {
		return "443"
	}
	return "80"
}

func isSameHostOrigin(r *http.Request, origin string) bool {
	return isSameHostOriginForDomain(r, origin, "")
}

func isSameHostOriginForDomain(r *http.Request, origin, portalDomain string) bool {
	u, ok := parseHTTPOrigin(origin)
	if !ok {
		return false
	}
	originBare := hostWithoutPort(u.Host)
	targetHost := requestTargetHost(r)
	targetBare := hostWithoutPort(targetHost)
	if originBare == "" || targetBare == "" || originBare != targetBare {
		return false
	}
	// If a canonical non-loopback PortalDomain is configured, reject mismatched Host/X-Forwarded-Host
	// unless the browser connected directly to one of the host's own interface IPs (LAN/VPN access).
	if pd := strings.TrimSpace(portalDomain); pd != "" && !isLoopbackHost(pd) {
		if !strings.EqualFold(targetBare, hostWithoutPort(pd)) && !isLocalInterfaceIP(targetBare) {
			return false
		}
	}
	// Enforce scheme match when the proxy/server reports the external scheme.
	targetProto := requestTargetProto(r)
	if targetProto != "" && u.Scheme != targetProto {
		return false
	}
	// Enforce port consistency: non-default Origin ports must match the target port.
	originPort := u.Port()
	targetPort := portOfHost(targetHost)
	if targetPort != "" {
		return effectivePort(u.Scheme, originPort) == targetPort
	}
	if originPort != "" {
		return effectivePort(u.Scheme, originPort) == effectivePort(u.Scheme, "")
	}
	return true
}

func checkWebSocketOrigin(r *http.Request, portalDomain string) bool {
	origin := strings.TrimSpace(r.Header.Get("Origin"))
	if origin == "" {
		return true
	}
	u, ok := parseHTTPOrigin(origin)
	if !ok {
		return false
	}
	if isSameHostOriginForDomain(r, origin, portalDomain) {
		return true
	}
	targetHost := requestTargetHost(r)
	return isLoopbackHost(u.Host) && isLoopbackHost(targetHost)
}

var upgrader = websocket.Upgrader{
	ReadBufferSize:  1024,
	WriteBufferSize: 1024,
	// Allow native mobile clients (no Origin header), same-host origins, or loopback origins when target is loopback.
	CheckOrigin: func(r *http.Request) bool {
		return checkWebSocketOrigin(r, "")
	},
}

// tokenBucket implements a lightweight per-client/per-user rate limiter.
type tokenBucket struct {
	mu       sync.Mutex
	tokens   float64
	capacity float64
	rate     float64 // tokens per second
	last     time.Time
}

func newTokenBucket(ratePerSec float64, burst int) *tokenBucket {
	return &tokenBucket{
		tokens:   float64(burst),
		capacity: float64(burst),
		rate:     ratePerSec,
		last:     time.Now(),
	}
}

func (b *tokenBucket) allow(now time.Time) bool {
	b.mu.Lock()
	defer b.mu.Unlock()
	if b.last.IsZero() {
		b.last = now
		b.tokens = b.capacity
	}
	elapsed := now.Sub(b.last).Seconds()
	if elapsed > 0 {
		b.tokens += elapsed * b.rate
		if b.tokens > b.capacity {
			b.tokens = b.capacity
		}
		b.last = now
	}
	if b.tokens < 1.0 {
		return false
	}
	b.tokens -= 1.0
	return true
}

type Client struct {
	hub            *Hub
	conn           *websocket.Conn
	user           *User
	send           chan []byte
	tokenExpiresAt time.Time
	tokenEpoch     int64
	// active: the user is actually using this device (app in foreground /
	// portal tab visible). An extension is online while any client is active.
	// Guarded by hub.mu.
	active bool

	rlSetActive *tokenBucket
	rlTyping    *tokenBucket
	rlSend      *tokenBucket
	rlRead      *tokenBucket
	rlDelete    *tokenBucket
}

func (c *Client) initLimiters() {
	if c.rlSetActive == nil {
		c.rlSetActive = newTokenBucket(0.5, 3)
	}
	if c.rlTyping == nil {
		c.rlTyping = newTokenBucket(2.0, 5)
	}
	if c.rlSend == nil {
		c.rlSend = newTokenBucket(5.0, 10)
	}
	if c.rlRead == nil {
		c.rlRead = newTokenBucket(5.0, 10)
	}
	if c.rlDelete == nil {
		c.rlDelete = newTokenBucket(2.0, 5)
	}
}

type Hub struct {
	clients         map[string]map[*Client]bool // ext -> set of active clients
	totalClients    int
	register        chan *Client
	unregister      chan *Client
	stop            chan struct{}
	stopOnce        sync.Once
	mu              sync.RWMutex
	secretKey       string
	uploadDir       string
	storage         *Storage
	lastSeen        map[string]time.Time
	deliverMu       sync.Mutex
	inFlightDeliver map[string]bool
}

func NewHub() *Hub {
	return &Hub{
		clients:         make(map[string]map[*Client]bool),
		register:        make(chan *Client, 64),
		unregister:      make(chan *Client, 64),
		stop:            make(chan struct{}),
		lastSeen:        make(map[string]time.Time),
		inFlightDeliver: make(map[string]bool),
	}
}

// CanAcceptClient checks per-extension and global connection caps before upgrading a WebSocket.
func (h *Hub) CanAcceptClient(ext string) bool {
	h.mu.RLock()
	defer h.mu.RUnlock()
	if h.totalClients >= maxChatWSTotal {
		return false
	}
	if len(h.clients[ext]) >= maxChatWSPerExt {
		return false
	}
	return true
}

// activeLocked reports whether ext has an active client; caller holds h.mu.
func (h *Hub) activeLocked(ext string) bool {
	for c := range h.clients[ext] {
		if c.active {
			return true
		}
	}
	return false
}

func (h *Hub) lastSeenLocked(ext string) string {
	if t, ok := h.lastSeen[ext]; ok {
		return t.Format(time.RFC3339)
	}
	return ""
}

func (h *Hub) setLastSeenLocked(ext string, now time.Time) {
	if h.lastSeen == nil {
		h.lastSeen = make(map[string]time.Time)
	}
	h.lastSeen[ext] = now
	if len(h.lastSeen) > maxLastSeenCount {
		cutoff := now.Add(-lastSeenRetention)
		oldestExt := ""
		var oldestTime time.Time
		for e, t := range h.lastSeen {
			if t.Before(cutoff) {
				delete(h.lastSeen, e)
				continue
			}
			if oldestExt == "" || t.Before(oldestTime) {
				oldestExt, oldestTime = e, t
			}
		}
		if len(h.lastSeen) > maxLastSeenCount && oldestExt != "" {
			delete(h.lastSeen, oldestExt)
		}
	}
}

// SetActive changes a client's active state and announces presence changes.
func (h *Hub) SetActive(c *Client, active bool) {
	h.mu.Lock()
	ext := c.user.Extension
	if _, ok := h.clients[ext][c]; !ok {
		h.mu.Unlock()
		return
	}
	before := h.activeLocked(ext)
	c.active = active
	after := h.activeLocked(ext)
	var presencePayload []byte
	if before && !after {
		h.setLastSeenLocked(ext, time.Now())
	}
	if before != after {
		presencePayload = buildPresencePayload(ext, after, h.lastSeenLocked(ext))
		h.broadcastToAllLocked(presencePayload)
	}
	h.mu.Unlock()
}

// RevokeUser forcefully closes every active WebSocket belonging to userID (and/or ext).
func (h *Hub) RevokeUser(userID int, ext string) int {
	var victims []*Client
	h.mu.RLock()
	for e, devMap := range h.clients {
		if ext != "" && e == ext {
			for c := range devMap {
				victims = append(victims, c)
			}
			continue
		}
		if userID > 0 {
			for c := range devMap {
				if c.user != nil && c.user.ID == userID {
					victims = append(victims, c)
				}
			}
		}
	}
	h.mu.RUnlock()
	for _, c := range victims {
		if c.conn != nil {
			_ = c.conn.WriteControl(
				websocket.CloseMessage,
				websocket.FormatCloseMessage(websocket.ClosePolicyViolation, "session revoked"),
				time.Now().Add(time.Second),
			)
			_ = c.conn.Close()
		}
	}
	return len(victims)
}

// Shutdown closes all connected clients and stops Hub.Run cleanly.
func (h *Hub) Shutdown() {
	h.stopOnce.Do(func() {
		close(h.stop)
	})
	var conns []*websocket.Conn
	h.mu.Lock()
	for ext, devMap := range h.clients {
		for c := range devMap {
			if c.conn != nil {
				conns = append(conns, c.conn)
			}
			delete(devMap, c)
			close(c.send)
		}
		delete(h.clients, ext)
	}
	h.totalClients = 0
	h.mu.Unlock()
	for _, conn := range conns {
		_ = conn.WriteControl(
			websocket.CloseMessage,
			websocket.FormatCloseMessage(websocket.CloseGoingAway, "server shutting down"),
			time.Now().Add(time.Second),
		)
		_ = conn.Close()
	}
}

// deliverPending marks everything sent to ext so far as delivered (ext just
// connected) and updates the senders' receipts. Deduplicated per extension.
func (h *Hub) deliverPending(ext string) {
	h.deliverMu.Lock()
	if h.inFlightDeliver == nil {
		h.inFlightDeliver = make(map[string]bool)
	}
	if h.inFlightDeliver[ext] {
		h.deliverMu.Unlock()
		return
	}
	h.inFlightDeliver[ext] = true
	h.deliverMu.Unlock()

	defer func() {
		h.deliverMu.Lock()
		delete(h.inFlightDeliver, ext)
		h.deliverMu.Unlock()
	}()

	convs, err := MarkAllDelivered(ext)
	if err != nil {
		log.Printf("[Hub] MarkAllDelivered(%s): %v", ext, err)
		return
	}
	for _, convID := range convs {
		h.PushReceipts(convID)
	}
}

// PushReceipts sends every participant of convID up to which message id the
// others have received and read ("receipts" event) in a single O(N) SQL query.
func (h *Hub) PushReceipts(convID int) {
	receipts, err := GetAllReceipts(convID)
	if err != nil {
		return
	}
	for ext, pair := range receipts {
		msg, _ := json.Marshal(map[string]interface{}{
			"event":           "receipts",
			"conversation_id": convID,
			"read_upto":       pair[0],
			"delivered_upto":  pair[1],
		})
		h.SendToExtension(ext, msg)
	}
}

func buildPresencePayload(ext string, isOnline bool, lastSeen string) []byte {
	payload := map[string]interface{}{
		"event":     "presence",
		"extension": ext,
		"is_online": isOnline,
	}
	if lastSeen != "" {
		payload["last_seen"] = lastSeen
	}
	msg, _ := json.Marshal(payload)
	return msg
}

func (h *Hub) Run() {
	for {
		select {
		case <-h.stop:
			return
		case client := <-h.register:
			h.mu.Lock()
			ext := client.user.Extension
			if h.totalClients >= maxChatWSTotal || len(h.clients[ext]) >= maxChatWSPerExt {
				h.mu.Unlock()
				if client.conn != nil {
					_ = client.conn.Close()
				}
				continue
			}
			before := h.activeLocked(ext)
			if _, ok := h.clients[ext]; !ok {
				h.clients[ext] = make(map[*Client]bool)
			}
			h.clients[ext][client] = true
			h.totalClients++
			after := h.activeLocked(ext)

			var onlineExts []string
			seenMap := map[string]string{}
			for e := range h.clients {
				if e != ext && h.activeLocked(e) {
					onlineExts = append(onlineExts, e)
				}
			}
			for e := range h.lastSeen {
				if e != ext && !h.activeLocked(e) {
					seenMap[e] = h.lastSeenLocked(e)
				}
			}
			remaining := len(h.clients[ext])
			if !before && after {
				h.broadcastToAllLocked(buildPresencePayload(ext, true, ""))
			}
			h.mu.Unlock()

			if onlineExts == nil {
				onlineExts = []string{}
			}
			snapshotMsg, _ := json.Marshal(map[string]interface{}{
				"event":      "presence_snapshot",
				"extensions": onlineExts,
				"last_seen":  seenMap,
			})
			h.mu.RLock()
			if _, stillPresent := h.clients[ext][client]; stillPresent {
				select {
				case client.send <- snapshotMsg:
				default:
				}
			}
			h.mu.RUnlock()

			log.Printf("[WS] Client connected: %s (%s) [Total devices for ext: %d]",
				client.user.FullName, ext, remaining)
			goSafe("deliverPending", func() { h.deliverPending(ext) })

		case client := <-h.unregister:
			h.mu.Lock()
			ext := client.user.Extension
			if clients, ok := h.clients[ext]; ok {
				if _, ok := clients[client]; ok {
					before := h.activeLocked(ext)
					delete(clients, client)
					if h.totalClients > 0 {
						h.totalClients--
					}
					close(client.send)
					if len(clients) == 0 {
						delete(h.clients, ext)
						log.Printf("[WS] All devices disconnected for ext: %s", ext)
					}
					if before && !h.activeLocked(ext) {
						h.setLastSeenLocked(ext, time.Now())
						h.broadcastToAllLocked(buildPresencePayload(ext, false, h.lastSeenLocked(ext)))
					}
				}
			}
			h.mu.Unlock()
		}
	}
}

func (h *Hub) IsOnline(ext string) bool {
	h.mu.RLock()
	defer h.mu.RUnlock()
	return h.activeLocked(ext)
}

func (h *Hub) GetOnlineExtensions() []string {
	h.mu.RLock()
	defer h.mu.RUnlock()
	var list []string
	for ext := range h.clients {
		if h.activeLocked(ext) {
			list = append(list, ext)
		}
	}
	return list
}

func (h *Hub) BroadcastToAll(msg []byte) {
	h.mu.RLock()
	defer h.mu.RUnlock()
	h.broadcastToAllLocked(msg)
}

func (h *Hub) broadcastToAllLocked(msg []byte) {
	for _, devMap := range h.clients {
		for c := range devMap {
			select {
			case c.send <- msg:
			default:
			}
		}
	}
}

// SendToExtension queues msg for every connected device of ext. It reports
// whether at least one device took it: a device whose send buffer is full
// drops the message, and that must not count as delivered.
func (h *Hub) SendToExtension(ext string, msg []byte) bool {
	h.mu.RLock()
	defer h.mu.RUnlock()
	queued := false
	for c := range h.clients[ext] {
		select {
		case c.send <- msg:
			queued = true
		default:
		}
	}
	return queued
}

func (h *Hub) BroadcastToConversation(convID int, msg []byte, excludeExt string) {
	participants, err := GetParticipants(convID)
	if err != nil {
		log.Printf("[Hub] Error fetching participants for conv %d: %v", convID, err)
		return
	}

	for _, ext := range participants {
		if excludeExt != "" && ext == excludeExt {
			continue
		}
		h.SendToExtension(ext, msg)
	}
}

type InMessage struct {
	Action         string `json:"action"`
	ConversationID int    `json:"conversation_id"`
	MsgType        string `json:"msg_type"` // text, image, file, audio
	Message        string `json:"message"`
	Content        string `json:"content"`
	AttachmentURL  string `json:"attachment_url"`
	FileName       string `json:"file_name"`
	FileSize       int    `json:"file_size"`
	MimeType       string `json:"mime_type"`
	LastMessageID  int64  `json:"last_message_id"`
	MessageID      int64  `json:"message_id"`
	IsTyping       bool   `json:"is_typing"`
	TargetExt      string `json:"target_ext"`
	Active         *bool  `json:"active"`
}

func (c *Client) sessionStillValid(now time.Time) bool {
	if !c.tokenExpiresAt.IsZero() && !now.Before(c.tokenExpiresAt) {
		return false
	}
	if db == nil || c.user == nil || c.user.ID <= 0 {
		return true
	}
	u, err := GetUserByID(c.user.ID)
	if err != nil || u == nil {
		return false
	}
	if u.TokenEpoch != c.tokenEpoch || u.Extension != c.user.Extension || u.Role != c.user.Role {
		return false
	}
	return true
}

func (c *Client) readPump() {
	c.initLimiters()
	defer func() {
		select {
		case c.hub.unregister <- c:
		case <-c.hub.stop:
		}
		c.conn.Close()
	}()

	c.conn.SetReadLimit(maxMessageSize)
	_ = c.conn.SetReadDeadline(time.Now().Add(pongWait))
	lastRecheck := time.Now()
	c.conn.SetPongHandler(func(string) error {
		now := time.Now()
		if !c.tokenExpiresAt.IsZero() && !now.Before(c.tokenExpiresAt) {
			return errors.New("token expired")
		}
		if now.Sub(lastRecheck) >= wsRecheckInterval {
			lastRecheck = now
			if !c.sessionStillValid(now) {
				return errors.New("session revoked")
			}
		}
		_ = c.conn.SetReadDeadline(now.Add(pongWait))
		return nil
	})

	for {
		_, message, err := c.conn.ReadMessage()
		if err != nil {
			if websocket.IsUnexpectedCloseError(err, websocket.CloseGoingAway, websocket.CloseAbnormalClosure) {
				log.Printf("[WS] Read error for %s: %v", c.user.Extension, err)
			}
			break
		}

		now := time.Now()
		if !c.tokenExpiresAt.IsZero() && !now.Before(c.tokenExpiresAt) {
			break
		}
		if now.Sub(lastRecheck) >= wsRecheckInterval {
			lastRecheck = now
			if !c.sessionStillValid(now) {
				break
			}
		}

		var in InMessage
		if err := json.Unmarshal(message, &in); err != nil {
			log.Printf("[WS] Invalid JSON from %s: %v", c.user.Extension, err)
			continue
		}

		switch in.Action {
		case "ping":
			c.sendPong()

		case "send_message":
			if isReadOnlyUser(c.user) || !c.rlSend.allow(now) {
				continue
			}
			c.handleSendMessage(&in)

		case "typing":
			if isReadOnlyUser(c.user) || !c.rlTyping.allow(now) {
				continue
			}
			c.handleTyping(&in)

		case "mark_read":
			if isReadOnlyUser(c.user) || !c.rlRead.allow(now) {
				continue
			}
			c.handleMarkRead(&in)

		case "delete_message":
			if isReadOnlyUser(c.user) || !c.rlDelete.allow(now) {
				continue
			}
			c.handleDeleteMessage(&in)

		case "set_active":
			if in.Active != nil && c.rlSetActive.allow(now) {
				c.hub.SetActive(c, *in.Active)
			}
		}
	}
}

func (c *Client) sendPong() {
	pong, _ := json.Marshal(map[string]string{"event": "pong"})
	select {
	case c.send <- pong:
	default:
	}
}

// sendError is a rejected send: status is what the REST endpoint answers,
// the WebSocket path only logs it.
type sendError struct {
	status int
	msg    string
}

func (e *sendError) Error() string { return e.msg }

func sanitizeMimeType(raw string) string {
	raw = strings.TrimSpace(stripNUL(raw))
	if len(raw) > 100 {
		raw = raw[:100]
	}
	var b strings.Builder
	for i := 0; i < len(raw); i++ {
		c := raw[i]
		if c >= 0x20 && c < 0x7f && c != '\r' && c != '\n' {
			b.WriteByte(c)
		}
	}
	return b.String()
}

// SendMessage checks, stores and delivers a message from user: live over the
// WebSocket to every participant's devices, as a push notification to the
// other participants, then the receipts.
func (h *Hub) SendMessage(user *User, in *InMessage) (*Message, *sendError) {
	if isReadOnlyUser(user) {
		return nil, &sendError{http.StatusForbidden, "Read-only users cannot send messages."}
	}

	msgType := in.MsgType
	if msgType == "" {
		msgType = "text"
	}
	switch msgType {
	case "text", "image", "file", "audio":
	default:
		return nil, &sendError{http.StatusBadRequest, "Invalid message type."}
	}

	textMsg := stripNUL(in.Message)
	if textMsg == "" && in.Content != "" {
		textMsg = stripNUL(in.Content)
	}
	if len(textMsg) > 16384 {
		return nil, &sendError{http.StatusBadRequest, "Message is too long (max 16 KB)."}
	}
	if msgType == "text" && strings.TrimSpace(textMsg) == "" && in.AttachmentURL == "" {
		return nil, &sendError{http.StatusBadRequest, "Message cannot be empty."}
	}
	if msgType != "text" && strings.TrimSpace(in.AttachmentURL) == "" {
		return nil, &sendError{http.StatusBadRequest, "Attachment is required for media messages."}
	}

	// CH-4: attachment_url may only be one of our own message media paths (images/ or docs/)
	// uploaded by the sender; avatars/ and thumbs/ cannot be attached as message files.
	attachmentURL := strings.TrimSpace(in.AttachmentURL)
	fileName := ""
	fileSize := 0
	mimeType := ""
	if attachmentURL != "" {
		if !validMediaURL(attachmentURL) {
			return nil, &sendError{http.StatusBadRequest, "Invalid attachment_url format."}
		}
		key := canonicalMediaKey(attachmentURL)
		dir := strings.SplitN(key, "/", 2)[0]
		if dir != "images" && dir != "docs" {
			return nil, &sendError{http.StatusBadRequest, "Invalid attachment directory."}
		}
		if msgType == "image" && dir != "images" {
			return nil, &sendError{http.StatusBadRequest, "Image messages must reference an uploaded image."}
		}
		if (msgType == "file" || msgType == "audio") && dir != "docs" {
			return nil, &sendError{http.StatusBadRequest, "File or audio messages must reference an uploaded document or audio file."}
		}
		if !attachmentOwnedBy(h.secretKey, attachmentURL, user.Extension) {
			return nil, &sendError{http.StatusForbidden, "You may not attach this file."}
		}
		attachmentURL = "/chat/media/" + key
		fileName = clipRunes(sanitizeUploadFilename(stripNUL(in.FileName)), 250)
		if in.FileSize > 0 {
			if in.FileSize > 25*1024*1024 {
				fileSize = 25 * 1024 * 1024
			} else {
				fileSize = in.FileSize
			}
		}
		mimeType = sanitizeMimeType(in.MimeType)
	}

	convID := in.ConversationID

	// No conversation ID but a target extension: get or create the direct chat
	if convID <= 0 && in.TargetExt != "" {
		conv, err := GetOrCreateDirectConversation(user.Extension, in.TargetExt, user.Extension)
		if err != nil {
			if errors.Is(err, errNotChatUser) {
				return nil, &sendError{http.StatusBadRequest, errNotChatUser.Error() + "."}
			}
			log.Printf("[Hub] direct conversation %s -> %s: %v", user.Extension, in.TargetExt, err)
			return nil, &sendError{http.StatusInternalServerError, "Could not start the conversation."}
		}
		convID = conv.ID
	}
	if convID <= 0 {
		return nil, &sendError{http.StatusBadRequest, "conversation_id or target_ext is required."}
	}

	// CH-2: participant check (re-verified atomically inside SaveMessage tx)
	if isPart, err := IsParticipant(convID, user.Extension); err != nil || !isPart {
		return nil, &sendError{http.StatusForbidden, "You may not send messages to this conversation."}
	}
	if isAppNoticeConversation(convID) {
		return nil, &sendError{http.StatusForbidden, "This conversation only receives notices from an app."}
	}

	saved, err := SaveMessage(convID, user.Extension, msgType, textMsg, attachmentURL, fileName, fileSize, mimeType)
	if err != nil {
		if errors.Is(err, errNotParticipant) {
			return nil, &sendError{http.StatusForbidden, "You may not send messages to this conversation."}
		}
		log.Printf("[Hub] message not saved (conversation %d): %v", convID, err)
		return nil, &sendError{http.StatusInternalServerError, "The message could not be saved."}
	}

	participants, _ := GetParticipants(convID)

	// The sender's own devices get it flagged as is_me
	saved.IsMe = true
	saved.Status = "sent"
	senderPayload, _ := json.Marshal(map[string]interface{}{
		"event": "new_message",
		"data":  saved,
	})
	h.SendToExtension(user.Extension, senderPayload)

	otherMsg := *saved
	otherMsg.IsMe = false
	otherMsg.Status = ""
	otherPayload, _ := json.Marshal(map[string]interface{}{
		"event": "new_message",
		"data":  &otherMsg,
	})

	conv, _ := GetConversationByID(convID)
	isGroup := conv != nil && conv.Type == "group"

	senderTitle := user.FullName
	if senderTitle == "" {
		senderTitle = "Dahili " + user.Extension
	}
	bodyPreview := saved.Message
	if saved.MsgType == "image" {
		bodyPreview = "📷 [Fotoğraf]" // user-visible, Turkish on purpose (see the note in db.go)
	} else if saved.MsgType == "file" {
		bodyPreview = "📎 [Dosya] " + saved.FileName
	} else if saved.MsgType == "audio" {
		bodyPreview = "🎤 [Ses Kaydı]"
	}
	bodyPreview = truncateRunes(bodyPreview, 100)

	anyDelivered := false
	for _, ext := range participants {
		if ext == user.Extension {
			continue
		}
		if h.SendToExtension(ext, otherPayload) {
			_ = MarkDelivered(convID, ext, saved.ID)
			anyDelivered = true
		}

		// Push even when a device got it live: the mobile app may be in the background
		pushTitle := senderTitle
		pushBody := bodyPreview
		extra := map[string]string{
			"conversation_id":   strconv.Itoa(convID),
			"sender_ext":        user.Extension,
			"sender_name":       senderTitle,
			"msg_id":            strconv.FormatInt(saved.ID, 10),
			"msg_type":          saved.MsgType,
			"conversation_type": "direct",
		}
		if isGroup {
			pushTitle = conv.Title
			pushBody = fmt.Sprintf("%s: %s", senderTitle, bodyPreview)
			extra["conversation_type"] = "group"
			extra["group_title"] = conv.Title
		}
		TriggerFcmPush(ext, pushTitle, pushBody, "new_message", extra)
	}
	h.PushReceipts(convID)

	saved.IsMe = true
	if anyDelivered && (!isGroup || len(participants) <= 2) {
		saved.Status = "delivered"
	} else {
		saved.Status = "sent"
	}
	return saved, nil
}

func (c *Client) handleSendMessage(in *InMessage) {
	if _, err := c.hub.SendMessage(c.user, in); err != nil {
		log.Printf("[WS] Send from %s rejected: %s", c.user.Extension, err.msg)
	}
}

func (c *Client) handleTyping(in *InMessage) {
	if in.ConversationID <= 0 {
		return
	}
	if isPart, _ := IsParticipant(in.ConversationID, c.user.Extension); !isPart {
		return
	}
	participants, _ := GetParticipants(in.ConversationID)
	out, _ := json.Marshal(map[string]interface{}{
		"event":           "typing",
		"conversation_id": in.ConversationID,
		"from_ext":        c.user.Extension,
		"from_name":       c.user.FullName,
		"is_typing":       in.IsTyping,
	})
	for _, ext := range participants {
		if ext != c.user.Extension {
			c.hub.SendToExtension(ext, out)
		}
	}
}

func (c *Client) handleMarkRead(in *InMessage) {
	if in.ConversationID <= 0 {
		return
	}
	isPart, _ := IsParticipant(in.ConversationID, c.user.Extension)
	if !isPart {
		return
	}
	clampedID, err := MarkConversationAsRead(in.ConversationID, c.user.Extension, in.LastMessageID)
	if err != nil {
		return
	}

	participants, _ := GetParticipants(in.ConversationID)
	out, _ := json.Marshal(map[string]interface{}{
		"event":           "messages_read",
		"conversation_id": in.ConversationID,
		"reader_ext":      c.user.Extension,
		"last_message_id": clampedID,
	})
	for _, ext := range participants {
		if ext != c.user.Extension {
			c.hub.SendToExtension(ext, out)
		}
	}
	c.hub.PushReceipts(in.ConversationID)
}

func (c *Client) writePump() {
	ticker := time.NewTicker(pingPeriod)
	defer func() {
		ticker.Stop()
		c.conn.Close()
	}()

	for {
		select {
		case message, ok := <-c.send:
			_ = c.conn.SetWriteDeadline(time.Now().Add(writeWait))
			if !ok {
				_ = c.conn.WriteMessage(websocket.CloseMessage, []byte{})
				return
			}

			w, err := c.conn.NextWriter(websocket.TextMessage)
			if err != nil {
				return
			}
			_, _ = w.Write(message)

			// Add queued messages to the current websocket frame
			n := len(c.send)
			for i := 0; i < n; i++ {
				_, _ = w.Write([]byte{'\n'})
				_, _ = w.Write(<-c.send)
			}

			if err := w.Close(); err != nil {
				return
			}

		case <-ticker.C:
			_ = c.conn.SetWriteDeadline(time.Now().Add(writeWait))
			if err := c.conn.WriteMessage(websocket.PingMessage, nil); err != nil {
				return
			}
		}
	}
}
