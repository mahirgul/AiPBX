package main

import (
	"context"
	"log"
	"net/http"
	"os"
	"os/signal"
	"syscall"
	"time"
	_ "time/tzdata" // so TIMEZONE resolves even without the tzdata package on the system
)

func main() {
	log.Println("[AI-PBX Chat] Starting Chat & Media Service...")

	cfg, err := LoadConfig()
	if err != nil {
		log.Fatalf("[Config] Failed to load config: %v", err)
	}

	if err := InitDB(cfg); err != nil {
		log.Fatalf("[DB] Failed to connect: %v", err)
	}

	_ = os.MkdirAll(cfg.UploadDir+"/images", 0755)
	_ = os.MkdirAll(cfg.UploadDir+"/thumbs", 0755)
	_ = os.MkdirAll(cfg.UploadDir+"/docs", 0755)
	_ = os.MkdirAll(cfg.UploadDir+"/avatars", 0755)

	hub := NewHub()
	hub.secretKey = cfg.SecretKey
	hub.uploadDir = cfg.UploadDir
	storage := NewStorage(cfg.UploadDir, cfg.SettingsKey)
	hub.storage = storage
	go hub.Run()
	ldapCtx, ldapCancel := context.WithCancel(context.Background())
	ldapDone := make(chan struct{})
	go func() {
		defer close(ldapDone)
		RunLdapDirectory(ldapCtx, db, cfg.SettingsKey)
	}()

	server := NewServer(cfg, hub)
	server.storage = storage

	mux := http.NewServeMux()

	registerRoutes := func(prefix string) {
		mux.HandleFunc(prefix+"/ws", server.HandleWS)

		mux.HandleFunc(prefix+"/api/me", server.authMiddleware(server.HandleMe))
		mux.HandleFunc(prefix+"/api/contacts", server.authMiddleware(server.HandleContacts))
		mux.HandleFunc(prefix+"/api/conversations", server.authMiddleware(server.HandleConversations))
		mux.HandleFunc(prefix+"/api/conversations/direct", server.authMiddleware(server.HandleCreateDirectConversation))
		mux.HandleFunc(prefix+"/api/conversations/group", server.authMiddleware(func(w http.ResponseWriter, r *http.Request, user *User) {
			if r.Method == http.MethodPost {
				server.HandleCreateGroup(w, r, user)
			} else if r.Method == http.MethodGet {
				server.HandleGetGroupDetails(w, r, user)
			} else {
				writeJSONError(w, http.StatusMethodNotAllowed, "Invalid request method.")
			}
		}))
		mux.HandleFunc(prefix+"/api/conversations/call", server.authMiddleware(server.HandleCall))
		mux.HandleFunc(prefix+"/api/conversations/group/update", server.authMiddleware(server.HandleUpdateGroup))
		mux.HandleFunc(prefix+"/api/conversations/group/members/add", server.authMiddleware(server.HandleAddGroupMembers))
		mux.HandleFunc(prefix+"/api/conversations/group/members/remove", server.authMiddleware(server.HandleRemoveGroupMember))
		mux.HandleFunc(prefix+"/api/conversations/group/members/role", server.authMiddleware(server.HandleUpdateGroupMemberRole))
		mux.HandleFunc(prefix+"/api/conversations/group/leave", server.authMiddleware(server.HandleLeaveGroup))
		mux.HandleFunc(prefix+"/api/conversations/group/delete", server.authMiddleware(server.HandleDeleteGroup))

		mux.HandleFunc(prefix+"/api/messages", server.authMiddleware(func(w http.ResponseWriter, r *http.Request, user *User) {
			if r.Method == http.MethodPost {
				server.HandleSendMessage(w, r, user)
			} else {
				server.HandleGetMessages(w, r, user)
			}
		}))
		mux.HandleFunc(prefix+"/api/messages/delete", server.authMiddleware(server.HandleDeleteMessage))
		mux.HandleFunc(prefix+"/api/read", server.authMiddleware(server.HandleMarkRead))
		mux.HandleFunc(prefix+"/api/upload", server.authMiddleware(server.HandleUpload))
		mux.HandleFunc(prefix+"/media/", server.authMiddleware(server.HandleMedia))
		mux.HandleFunc(prefix+"/health", func(w http.ResponseWriter, r *http.Request) {
			w.Header().Set("Content-Type", "application/json")
			_, _ = w.Write([]byte(`{"status":"ok","service":"aipbx-chat"}`))
		})
		mux.HandleFunc(prefix+"/api/internal/presence", server.HandleInternalPresence)
		mux.HandleFunc(prefix+"/api/internal/notify", server.HandleInternalNotify)
		mux.HandleFunc(prefix+"/api/browser-notices", server.handleBrowserNoticePoll)
		mux.HandleFunc(prefix+"/api/internal/browser-call-notices", server.handleInternalBrowserCallNotices)
		mux.HandleFunc(prefix+"/api/internal/cc-live", server.handleCcLiveSignal)
		mux.HandleFunc(prefix+"/api/internal/call/ended", server.HandleInternalCallEnded)
		mux.HandleFunc(prefix+"/api/internal/files", server.HandlePbxFiles)
		mux.HandleFunc(prefix+"/api/internal/storage/test", server.HandleStorageTest)
		mux.HandleFunc(prefix+"/api/internal/storage/migrate", server.HandleStorageMigrate)
		mux.HandleFunc(prefix+"/api/internal/storage/status", server.HandleStorageStatus)
	}

	// Register with and without /chat prefix for seamless reverse proxying
	registerRoutes("")
	registerRoutes("/chat")

	httpServer := &http.Server{
		Addr:    "127.0.0.1:" + cfg.Port,
		Handler: mux,
		// A 25 MB file on a slow line takes minutes: the old 30 s cut it off. The
		// header timeout is what stops a client that sends nothing.
		ReadHeaderTimeout: 15 * time.Second,
		ReadTimeout:       15 * time.Minute,
		WriteTimeout:      15 * time.Minute,
		IdleTimeout:       2 * time.Minute,
	}

	stop := make(chan os.Signal, 1)
	signal.Notify(stop, os.Interrupt, syscall.SIGTERM)

	go func() {
		log.Printf("[AI-PBX Chat] Listening on 127.0.0.1:%s", cfg.Port)
		if err := httpServer.ListenAndServe(); err != nil && err != http.ErrServerClosed {
			log.Fatalf("[Server] Listen error: %v", err)
		}
	}()

	<-stop
	log.Println("[AI-PBX Chat] Shutting down gracefully...")

	ldapCancel()
	<-ldapDone

	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()

	_ = httpServer.Shutdown(ctx)
	if db != nil {
		_ = db.Close()
	}
	log.Println("[AI-PBX Chat] Service stopped.")
}
