package main

import (
	"strings"
	"testing"
)

func TestLoadConfigChatDBIsolation(t *testing.T) {
	jwtSecret := strings.Repeat("a", 40)

	t.Run("overrides DB host user and pass from CHAT_DB_* env vars", func(t *testing.T) {
		t.Setenv("DB_HOST", "portal-host")
		t.Setenv("DB_NAME", "asterisk_chat")
		t.Setenv("DB_USER", "aipbx_portal")
		t.Setenv("DB_PASS", "portal-pass")
		t.Setenv("CHAT_DB_HOST", "127.0.0.1")
		t.Setenv("CHAT_DB_USER", "aipbx_chat")
		t.Setenv("CHAT_DB_PASS", "chat-secret-pass")
		t.Setenv("CHAT_JWT_SECRET", jwtSecret)
		t.Setenv("AIPBX_SETTINGS_KEY", "settings-key-123")
		t.Setenv("PORTAL_DOMAIN", "pbx.example.com")
		t.Setenv("TIMEZONE", "UTC")

		cfg, err := LoadConfig()
		if err != nil {
			t.Fatalf("LoadConfig failed: %v", err)
		}
		if cfg.DBHost != "127.0.0.1" {
			t.Fatalf("DBHost = %q, want 127.0.0.1", cfg.DBHost)
		}
		if cfg.DBName != "asterisk_chat" {
			t.Fatalf("DBName = %q, want asterisk_chat", cfg.DBName)
		}
		if cfg.DBUser != "aipbx_chat" {
			t.Fatalf("DBUser = %q, want aipbx_chat", cfg.DBUser)
		}
		if cfg.DBPass != "chat-secret-pass" {
			t.Fatalf("DBPass = %q, want chat-secret-pass", cfg.DBPass)
		}
		if cfg.SettingsKey != "settings-key-123" {
			t.Fatalf("SettingsKey = %q, want settings-key-123", cfg.SettingsKey)
		}
		if cfg.PortalDomain != "pbx.example.com" {
			t.Fatalf("PortalDomain = %q, want pbx.example.com", cfg.PortalDomain)
		}
		if cfg.Timezone != "UTC" {
			t.Fatalf("Timezone = %q, want UTC", cfg.Timezone)
		}
	})

	t.Run("fails closed when CHAT_DB_USER is set without CHAT_DB_PASS", func(t *testing.T) {
		t.Setenv("DB_USER", "aipbx_portal")
		t.Setenv("DB_PASS", "portal-pass")
		t.Setenv("CHAT_DB_USER", "aipbx_chat")
		t.Setenv("CHAT_DB_PASS", "")
		t.Setenv("CHAT_JWT_SECRET", jwtSecret)

		cfg, err := LoadConfig()
		if err == nil {
			t.Fatalf("expected error when CHAT_DB_USER is set without CHAT_DB_PASS, got cfg=%+v", cfg)
		}
		if !strings.Contains(err.Error(), "CHAT_DB_PASS") {
			t.Fatalf("expected error mentioning CHAT_DB_PASS, got %v", err)
		}
	})

	t.Run("honors DB_PORT and CHAT_DB_PORT with 3306 default", func(t *testing.T) {
		t.Setenv("DB_HOST", "127.0.0.1")
		t.Setenv("DB_PORT", "")
		t.Setenv("CHAT_DB_PORT", "")
		t.Setenv("CHAT_JWT_SECRET", jwtSecret)

		cfg, err := LoadConfig()
		if err != nil {
			t.Fatalf("LoadConfig default port failed: %v", err)
		}
		if cfg.DBPort != "3306" {
			t.Fatalf("default DBPort = %q, want 3306", cfg.DBPort)
		}
		if got := dbAddr(cfg); got != "127.0.0.1:3306" {
			t.Fatalf("dbAddr(default) = %q, want 127.0.0.1:3306", got)
		}

		t.Setenv("DB_PORT", "13308")
		cfg, err = LoadConfig()
		if err != nil {
			t.Fatalf("LoadConfig DB_PORT failed: %v", err)
		}
		if cfg.DBPort != "13308" || dbAddr(cfg) != "127.0.0.1:13308" {
			t.Fatalf("DB_PORT: port=%q addr=%q", cfg.DBPort, dbAddr(cfg))
		}

		t.Setenv("CHAT_DB_PORT", "13309")
		cfg, err = LoadConfig()
		if err != nil {
			t.Fatalf("LoadConfig CHAT_DB_PORT failed: %v", err)
		}
		if cfg.DBPort != "13309" || dbAddr(cfg) != "127.0.0.1:13309" {
			t.Fatalf("CHAT_DB_PORT: port=%q addr=%q", cfg.DBPort, dbAddr(cfg))
		}

		if got := dbAddr(&Config{DBHost: "::1", DBPort: "3307"}); got != "[::1]:3307" {
			t.Fatalf("dbAddr(ipv6) = %q, want [::1]:3307", got)
		}
		if got := dbAddr(&Config{DBHost: "127.0.0.1:3308", DBPort: "3306"}); got != "127.0.0.1:3308" {
			t.Fatalf("dbAddr(host:port) = %q, want 127.0.0.1:3308", got)
		}
	})
}
