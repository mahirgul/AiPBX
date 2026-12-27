#!/usr/bin/env bash
# ============================================================================
# STEP 10: CHAT SERVICE (Go)
# ============================================================================
step "10. Building Chat Service"

if [[ -f "$INSTALL_DIR/chat/main.go" ]]; then
    info "Building chat service..."
    cd "$INSTALL_DIR/chat" || error "Could not enter $INSTALL_DIR/chat"
    # -buildvcs=false: when the install dir belongs to another user (dev
    # installs such as /home/pbx), git refuses the repo as "dubious ownership"
    # and VCS stamping would fail the whole build.
    # GOTOOLCHAIN=auto: build with at least the toolchain named in go.mod (security fixes the
    # distribution's Go may lack), even where go.env says "local"; an explicit choice wins.
    if build_out="$(GOTOOLCHAIN="${GOTOOLCHAIN:-auto}" CGO_ENABLED=0 go build -buildvcs=false -o aipbx-chat . 2>&1)"; then
        chat_built=true
    else
        chat_built=false
        warn "Chat service build failed:"
        # Go prints the root cause first; later lines are follow-on errors.
        printf '%s\n' "$build_out" | sed -n '1,20p'
        if is_upgrade && { [[ -f "$INSTALL_DIR/chat/aipbx-chat" ]] || systemctl is-enabled --quiet aipbx-chat; }; then
            error "Chat rebuild failed during upgrade; aborting before enabling or restarting the service"
        fi
    fi

    if [[ -f "$INSTALL_DIR/chat/aipbx-chat" ]]; then
        chat_db_env=/etc/aipbx-chat-db.env
        [[ "${DB_USER,,}" != aipbx_chat && "${MIGRATOR_USER,,}" != aipbx_chat ]] \
            || error "aipbx_chat is reserved for the chat database account"
        if [[ ! -e "$chat_db_env" && ! -L "$chat_db_env" ]]; then
            chat_db_pass=$(gen_hex 32)
            (
                umask 077
                set -o noclobber
                printf 'CHAT_DB_USER=aipbx_chat\nCHAT_DB_PASS=%s\n' "$chat_db_pass" > "$chat_db_env"
            ) || error "Could not provision the chat database credential file"
        fi
        [[ -f "$chat_db_env" && ! -L "$chat_db_env" && "$(stat -c '%u:%a' "$chat_db_env")" == '0:600' ]] \
            || error "The chat database credential file must be a root-owned regular file with mode 0600"
        chat_db_pass=$(sed -n 's/^CHAT_DB_PASS=//p' "$chat_db_env")
        [[ "$chat_db_pass" =~ ^[0-9a-f]{64}$ && "$(sed -n 's/^CHAT_DB_USER=//p' "$chat_db_env")" == aipbx_chat ]] \
            || error "The chat database credential file is invalid"
        chat_db_name="$(env_get DB_NAME)"; chat_db_name="${chat_db_name:-asterisk}"
        [[ "$chat_db_name" =~ ^[a-zA-Z0-9_]{1,64}$ ]] || error "Invalid database name for chat service: $chat_db_name"
        mysql <<EOF || error "Could not grant chat database permissions"
CREATE USER IF NOT EXISTS 'aipbx_chat'@'127.0.0.1' IDENTIFIED BY '$chat_db_pass';
ALTER USER 'aipbx_chat'@'127.0.0.1' IDENTIFIED BY '$chat_db_pass';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'aipbx_chat'@'127.0.0.1';
GRANT SELECT (id, username, extension, full_name, email, role, is_active, is_device, extension_type, token_epoch)
    ON \`${chat_db_name}\`.sys_users TO 'aipbx_chat'@'127.0.0.1';
GRANT SELECT ON \`${chat_db_name}\`.v_chat_users TO 'aipbx_chat'@'127.0.0.1';
GRANT SELECT ON \`${chat_db_name}\`.v_chat_settings TO 'aipbx_chat'@'127.0.0.1';
GRANT SELECT ON \`${chat_db_name}\`.phonebook_contacts TO 'aipbx_chat'@'127.0.0.1';
GRANT INSERT ON \`${chat_db_name}\`.sys_audit_log TO 'aipbx_chat'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE ON \`${chat_db_name}\`.chat_calls TO 'aipbx_chat'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE ON \`${chat_db_name}\`.chat_conversations TO 'aipbx_chat'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE ON \`${chat_db_name}\`.chat_messages TO 'aipbx_chat'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE ON \`${chat_db_name}\`.chat_participants TO 'aipbx_chat'@'127.0.0.1';
FLUSH PRIVILEGES;
EOF

        # Dedicated chat-only environment file so aipbx-chat never receives
        # portal DB, AMI, TURN, or ODBC credentials from /etc/ai-pbx.env.
        chat_env=/etc/aipbx-chat.env
        [[ ! -L "$chat_env" ]] || error "The chat environment file must not be a symlink"
        chat_jwt_secret="$(env_get CHAT_JWT_SECRET)"
        chat_settings_key="$(env_get AIPBX_SETTINGS_KEY)"
        chat_portal_domain="$(env_get PORTAL_DOMAIN)"; chat_portal_domain="${chat_portal_domain:-${PORTAL_DOMAIN:-localhost}}"
        chat_timezone="$(env_get TIMEZONE)"; chat_timezone="${chat_timezone:-UTC}"
        chat_env_tmp="$(mktemp /etc/.aipbx-chat.env.XXXXXX)" \
            || error "Could not allocate temporary chat environment file"
        (
            umask 077
            printf 'DB_NAME=%s\nCHAT_DB_HOST=127.0.0.1\nCHAT_DB_USER=aipbx_chat\nCHAT_DB_PASS=%s\nCHAT_JWT_SECRET=%s\nAIPBX_SETTINGS_KEY=%s\nPORTAL_DOMAIN=%s\nTIMEZONE=%s\n' \
                "$chat_db_name" "$chat_db_pass" "$chat_jwt_secret" "$chat_settings_key" "$chat_portal_domain" "$chat_timezone" > "$chat_env_tmp"
        ) || { rm -f "$chat_env_tmp"; error "Could not write the chat environment file"; }
        chown root:www-data "$chat_env_tmp" && chmod 0640 "$chat_env_tmp" && mv -f "$chat_env_tmp" "$chat_env" \
            || { rm -f "$chat_env_tmp"; error "Could not install the chat environment file"; }
        unset chat_db_pass chat_db_name chat_jwt_secret chat_settings_key chat_portal_domain chat_timezone chat_env_tmp

        # Restore runs with umask 077 for the recovery files. The service
        # executable still has to be runnable by its www-data account.
        chmod 0755 "$INSTALL_DIR/chat/aipbx-chat" || error "Cannot set chat service executable permissions"
        # LDAP phonebook for desk phones (off until turned on in the portal):
        # ports 389/636 need the bind capability; the portal certificate is
        # handed over via a systemd drop-in so www-data never reads the key file
        # and aipbx-chat still starts cleanly before a certificate exists.
        cat > /etc/systemd/system/aipbx-chat.service << EOF
[Unit]
Description=AI-PBX Chat & Messaging Service
After=network.target mariadb.service

[Service]
Type=simple
User=www-data
WorkingDirectory=${INSTALL_DIR}/chat
EnvironmentFile=$chat_env
Environment="GODEBUG=multipathtcp=0"
NoNewPrivileges=yes
ProtectSystem=full
ProtectHome=yes
PrivateTmp=yes
ProtectKernelTunables=yes
ProtectControlGroups=yes
InaccessiblePaths=-/etc/ai-pbx-migrator.env -/etc/ai-pbx.env
UMask=0027
AmbientCapabilities=CAP_NET_BIND_SERVICE
CapabilityBoundingSet=CAP_NET_BIND_SERVICE
ExecStart=${INSTALL_DIR}/chat/aipbx-chat
Restart=always
RestartSec=3
LimitNOFILE=65536

[Install]
WantedBy=multi-user.target
EOF
        if [[ -f /etc/ssl/aipbx/active.crt && -f /etc/ssl/aipbx/active.key ]]; then
            mkdir -p /etc/systemd/system/aipbx-chat.service.d
            cat > /etc/systemd/system/aipbx-chat.service.d/tls.conf << 'EOF'
[Service]
LoadCredential=ldap.crt:/etc/ssl/aipbx/active.crt
LoadCredential=ldap.key:/etc/ssl/aipbx/active.key
EOF
            chmod 644 /etc/systemd/system/aipbx-chat.service.d/tls.conf
        else
            rm -f /etc/systemd/system/aipbx-chat.service.d/tls.conf
        fi
        systemctl daemon-reload
        systemctl enable aipbx-chat 2>/dev/null || true
        # restart (not start): on upgrade the freshly built binary must take over
        systemctl restart aipbx-chat 2>/dev/null || true
        sleep 2   # Type=simple is "active" at once; give a crash time to show
        if ! systemctl is-active --quiet aipbx-chat; then
            warn "Chat service is not running — check: journalctl -u aipbx-chat"
        elif [[ "$chat_built" == true ]]; then
            ok "Chat service built and started"
        else
            warn "Chat service build failed; the previous binary is running"
        fi
    fi
fi

# ============================================================================
