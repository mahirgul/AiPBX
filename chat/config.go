package main

import (
	"bufio"
	"fmt"
	"os"
	"strconv"
	"strings"
)

func unquoteEnvValue(v string) string {
	v = strings.TrimSpace(v)
	if len(v) >= 2 {
		if (v[0] == '"' && v[len(v)-1] == '"') || (v[0] == '\'' && v[len(v)-1] == '\'') {
			return v[1 : len(v)-1]
		}
	}
	return v
}

type Config struct {
	Port         string
	DBHost       string
	DBPort       string
	DBName       string
	DBUser       string
	DBPass       string
	SecretKey    string
	UploadDir    string
	PortalDomain string
	// Timezone, the same TIMEZONE setting as the portal (e.g. Europe/Istanbul) —
	// message times are shown in this zone. The database always stores UTC.
	Timezone string
	// AIPBX_SETTINGS_KEY: decrypts credentials the portal stored (secretbox.go).
	SettingsKey string
}

func LoadConfig() (*Config, error) {
	cfg := &Config{
		Port:         "8086",
		DBHost:       "localhost",
		DBPort:       "3306",
		DBName:       "asterisk",
		DBUser:       "aipbx_portal",
		DBPass:       "",
		SecretKey:    "",
		UploadDir:    "/var/lib/aipbx/chat_files",
		PortalDomain: "localhost",
		Timezone:     "Europe/Istanbul",
	}

	var chatJwtSecret string

	envFile := strings.TrimSpace(os.Getenv("AIPBX_ENV_FILE"))
	if envFile == "" {
		envFile = "/etc/ai-pbx.env"
	}
	f, err := os.Open(envFile)
	if err == nil {
		defer f.Close()
		scanner := bufio.NewScanner(f)
		for scanner.Scan() {
			line := strings.TrimSpace(scanner.Text())
			if line == "" || strings.HasPrefix(line, "#") {
				continue
			}
			parts := strings.SplitN(line, "=", 2)
			if len(parts) == 2 {
				k := strings.TrimSpace(parts[0])
				v := unquoteEnvValue(parts[1])
				switch k {
				case "DB_HOST":
					cfg.DBHost = v
				case "DB_PORT":
					if v != "" {
						cfg.DBPort = v
					}
				case "DB_NAME":
					cfg.DBName = v
				case "DB_USER":
					cfg.DBUser = v
				case "DB_PASS":
					cfg.DBPass = v
				case "CHAT_JWT_SECRET":
					if v != "" {
						chatJwtSecret = v
					}
				case "PORTAL_DOMAIN":
					cfg.PortalDomain = v
				case "CHAT_PORT":
					cfg.Port = v
				case "CHAT_UPLOAD_DIR":
					cfg.UploadDir = v
				case "AIPBX_SETTINGS_KEY":
					cfg.SettingsKey = v
				case "TIMEZONE":
					if v != "" {
						cfg.Timezone = v
					}
				}
			}
		}
		if err := scanner.Err(); err != nil {
			return nil, fmt.Errorf("failed reading %s: %w", envFile, err)
		}
	}

	if v := strings.TrimSpace(os.Getenv("DB_HOST")); v != "" {
		cfg.DBHost = v
	}
	if v := strings.TrimSpace(os.Getenv("DB_PORT")); v != "" {
		cfg.DBPort = v
	}
	if v := strings.TrimSpace(os.Getenv("DB_NAME")); v != "" {
		cfg.DBName = v
	}
	if v := strings.TrimSpace(os.Getenv("DB_USER")); v != "" {
		cfg.DBUser = v
	}
	if v := os.Getenv("DB_PASS"); strings.TrimSpace(v) != "" {
		cfg.DBPass = v
	}
	if v := strings.TrimSpace(os.Getenv("PORTAL_DOMAIN")); v != "" {
		cfg.PortalDomain = v
	}
	if v := strings.TrimSpace(os.Getenv("CHAT_UPLOAD_DIR")); v != "" {
		cfg.UploadDir = v
	}
	if v := os.Getenv("AIPBX_SETTINGS_KEY"); strings.TrimSpace(v) != "" {
		cfg.SettingsKey = v
	}
	if v := strings.TrimSpace(os.Getenv("TIMEZONE")); v != "" {
		cfg.Timezone = v
	}
	if envJwt := strings.TrimSpace(os.Getenv("CHAT_JWT_SECRET")); envJwt != "" {
		chatJwtSecret = envJwt
	}

	// Dedicated least-privilege chat DB credentials override portal DB settings.
	if chatDBHost := strings.TrimSpace(os.Getenv("CHAT_DB_HOST")); chatDBHost != "" {
		cfg.DBHost = chatDBHost
	}
	if chatDBPort := strings.TrimSpace(os.Getenv("CHAT_DB_PORT")); chatDBPort != "" {
		cfg.DBPort = chatDBPort
	}
	if chatDBUser := strings.TrimSpace(os.Getenv("CHAT_DB_USER")); chatDBUser != "" {
		chatDBPass := os.Getenv("CHAT_DB_PASS")
		if strings.TrimSpace(chatDBPass) == "" {
			return nil, fmt.Errorf("CHAT_DB_PASS must be set when CHAT_DB_USER is configured")
		}
		cfg.DBUser = chatDBUser
		cfg.DBPass = chatDBPass
	}

	if len(chatJwtSecret) < 32 {
		// No fallback to TURN_SECRET or database password: CHAT_JWT_SECRET must be a dedicated secret >= 32 bytes.
		return nil, fmt.Errorf("CHAT_JWT_SECRET must be set (at least 32 bytes)")
	}
	cfg.SecretKey = chatJwtSecret

	if envPort := strings.TrimSpace(os.Getenv("CHAT_PORT")); envPort != "" {
		cfg.Port = envPort
	}
	portNum, portErr := strconv.Atoi(cfg.Port)
	if portErr != nil || portNum < 1 || portNum > 65535 {
		return nil, fmt.Errorf("CHAT_PORT must be a valid port number (1-65535), got %q", cfg.Port)
	}
	cfg.Port = strconv.Itoa(portNum)

	return cfg, nil
}
