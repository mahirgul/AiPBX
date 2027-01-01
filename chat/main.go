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
	retireLegacyMobileInboxConversations()

	setPushSecret(cfg.SecretKey)

	for _, sub := range []string{"images", "thumbs", "docs", "avatars"} {
		if err := os.MkdirAll(cfg.UploadDir+"/"+sub, 0750); err != nil {
			log.Printf("[Storage] Could not ensure upload directory %s/%s: %v", cfg.UploadDir, sub, err)
		}
	}

	hub := NewHub()
	hub.secretKey = cfg.SecretKey
	hub.uploadDir = cfg.UploadDir
	storage := NewStorage(cfg.UploadDir, cfg.SettingsKey)
	hub.storage = storage
	goSafe("hub.Run", hub.Run)

	ldapCtx, ldapCancel := context.WithCancel(context.Background())
	ldapDone := make(chan struct{})
	goSafe("RunLdapDirectory", func() {
		defer close(ldapDone)
		RunLdapDirectory(ldapCtx, db, cfg.SettingsKey)
	})

	server := NewServer(cfg, hub)
	server.storage = storage

	mux := http.NewServeMux()

	registerPublicRoutes := func(prefix string) {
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
			switch r.Method {
			case http.MethodPost:
				server.HandleSendMessage(w, r, user)
			case http.MethodGet, http.MethodHead:
				server.HandleGetMessages(w, r, user)
			default:
				writeJSONError(w, http.StatusMethodNotAllowed, "Invalid request method.")
			}
		}))
		mux.HandleFunc(prefix+"/api/messages/delete", server.authMiddleware(server.HandleDeleteMessage))
		mux.HandleFunc(prefix+"/api/read", server.authMiddleware(server.HandleMarkRead))
		mux.HandleFunc(prefix+"/api/upload", server.authMiddleware(server.HandleUpload))
		mux.HandleFunc(prefix+"/media/", server.authMiddleware(server.HandleMedia))
		mux.HandleFunc(prefix+"/api/browser-notices", server.handleBrowserNoticePoll)
		mux.HandleFunc(prefix+"/health", func(w http.ResponseWriter, r *http.Request) {
			w.Header().Set("Content-Type", "application/json")
			_, _ = w.Write([]byte(`{"status":"ok","service":"aipbx-chat"}`))
		})
	}

	// Public routes registered with and without /chat prefix for reverse proxying.
	registerPublicRoutes("")
	registerPublicRoutes("/chat")

	// Loopback-only internal endpoints registered ONLY without /chat prefix so
	// Apache /chat/api/ proxies can never accidentally reach them.
	mux.HandleFunc("/api/internal/presence", server.HandleInternalPresence)
	mux.HandleFunc("/api/internal/notify", server.HandleInternalNotify)
	mux.HandleFunc("/api/internal/revoke-user", server.HandleInternalRevokeUser)
	mux.HandleFunc("/api/internal/browser-call-notices", server.handleInternalBrowserCallNotices)
	mux.HandleFunc("/api/internal/cc-live", server.handleCcLiveSignal)
	mux.HandleFunc("/api/internal/call/ended", server.HandleInternalCallEnded)
	mux.HandleFunc("/api/internal/app-notice", server.HandleInternalAppNotice)
	mux.HandleFunc("/api/internal/files", server.HandlePbxFiles)
	mux.HandleFunc("/api/internal/storage/test", server.HandleStorageTest)
	mux.HandleFunc("/api/internal/storage/migrate", server.HandleStorageMigrate)
	mux.HandleFunc("/api/internal/storage/status", server.HandleStorageStatus)

	// Tight server-wide defaults; large media upload/download handlers extend
	// per-request deadlines via http.ResponseController.
	httpServer := &http.Server{
		Addr:              "127.0.0.1:" + cfg.Port,
		Handler:           mux,
		ReadHeaderTimeout: 10 * time.Second,
		ReadTimeout:       30 * time.Second,
		WriteTimeout:      30 * time.Second,
		IdleTimeout:       60 * time.Second,
		MaxHeaderBytes:    64 << 10,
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
	storage.CancelMigration()

	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()

	_ = httpServer.Shutdown(ctx)
	hub.Shutdown()
	stopPushWorkers(ctx)
	stopAuthCacheSweep()
	if db != nil {
		_ = db.Close()
	}
	log.Println("[AI-PBX Chat] Service stopped.")
}
