#!/bin/bash
# AiPBX end-to-end checks, run as root inside a freshly installed or upgraded
# test machine (see scripts/e2e/run.sh). They exercise the installed system the
# way a user does — through the portal over HTTPS, Asterisk and the helpers —
# so problems that only appear on a real Ubuntu install (Apache sandbox, sudo,
# file permissions, sound paths, firewall) show up here.
#
# Exit code: 0 = all checks passed.

set -uo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin

PASS=0
FAIL=0
pass() { echo "PASS  $1"; PASS=$((PASS + 1)); }
fail() { echo "FAIL  $1${2:+ — $2}"; FAIL=$((FAIL + 1)); }
check() { local name="$1"; shift; if "$@" >/dev/null 2>&1; then pass "$name"; else fail "$name"; fi; }
skip() { echo "SKIP  $1${2:+ — $2}"; }

INSTALL_DIR="${AIPBX_INSTALL_DIR:-/opt/aipbx}"
DOMAIN="$(sed -n 's/^PORTAL_DOMAIN=//p' /etc/ai-pbx.env | tail -n 1)"
URL="https://$DOMAIN"
CURL=(curl -sk --max-time 30 --resolve "$DOMAIN:443:127.0.0.1")
JAR="$(mktemp)"
trap 'rm -f "$JAR"' EXIT

# The installer restarts Asterisk at the end; wait until it has fully booted.
asterisk -rx "core waitfullybooted" >/dev/null 2>&1 || true

echo "== AiPBX e2e checks — $(git -C "$INSTALL_DIR" log --oneline -1 2>/dev/null) on $DOMAIN"

# --- Services -----------------------------------------------------------------
for s in asterisk mariadb nginx apache2 coturn aipbx-chat fail2ban firewalld; do
    check "service $s is running" systemctl is-active --quiet "$s"
done

# The plugin transition must connect to the DB as the portal user on a fresh
# install too. Running it as root hides missing group membership and can create
# privileged files inside the web-writable plugin directory.
check "portal user can read its environment" runuser -u www-data -- php -r \
    '$f = @fopen("/etc/ai-pbx.env", "rb"); if ($f === false) { exit(1); } fclose($f);'
check "environment is not readable by unrelated users" runuser -u nobody -- php -r \
    '$f = @fopen("/etc/ai-pbx.env", "rb"); if ($f !== false) { fclose($f); exit(1); }'
check "migrator environment exists and is 0600 root:root" bash -c \
    'test -f /etc/ai-pbx-migrator.env && [ "$(stat -c "%u:%g:%a" /etc/ai-pbx-migrator.env 2>/dev/null)" = "0:0:600" ]'
check "portal user cannot read migrator environment" runuser -u www-data -- php -r \
    '$f = @fopen("/etc/ai-pbx-migrator.env", "rb"); if ($f !== false) { fclose($f); exit(1); }'
check "asterisk user cannot read migrator environment" runuser -u asterisk -- php -r \
    '$f = @fopen("/etc/ai-pbx-migrator.env", "rb"); if ($f !== false) { fclose($f); exit(1); }'
check "runtime environment does not contain DDL migrator secrets" bash -c \
    '! grep -q "^MIGRATOR_DB_" /etc/ai-pbx.env'
check "parent /etc/asterisk directory is not group writable" bash -c \
    'm="$(stat -c "%a" /etc/asterisk 2>/dev/null)"; [ "$m" = "755" ] || [ "$m" = "2755" ]'
check "cli_permissions.conf is protected 0640" bash -c \
    'test -f /etc/asterisk/cli_permissions.conf && [ "$(stat -c "%u:%a" /etc/asterisk/cli_permissions.conf 2>/dev/null)" = "0:640" ]'
check "plugin transition can be repeated as the portal user" \
    runuser -u www-data -- php "$INSTALL_DIR/web/bin/migrate-bundled-plugins.php"

# --- Portal login -------------------------------------------------------------
# A known admin password (the generated one is only in the credentials file).
E2E_PASS='E2e-Check-2026!'
HASH="$(php -r 'echo password_hash($argv[1], PASSWORD_DEFAULT);' "$E2E_PASS")"
mysql asterisk -e "UPDATE sys_users SET password_hash='${HASH}', must_reset_password=0 WHERE username='admin'"
mysql asterisk -e "UPDATE sys_users SET two_factor_enabled=0 WHERE username='admin'" 2>/dev/null || true
mysql asterisk -e "DELETE FROM sys_login_logs" 2>/dev/null || true

login_page="$("${CURL[@]}" -c "$JAR" -b "$JAR" "$URL/login")"
csrf="$(grep -o 'name="csrf_token" value="[^"]*"' <<<"$login_page" | head -n 1 | sed 's/.*value="//; s/"$//')"
captcha="$(grep -oE '[0-9]+ \+ [0-9]+ = \?' <<<"$login_page" | head -n 1)"
answer=$(( $(awk '{print $1}' <<<"$captcha") + $(awk '{print $3}' <<<"$captcha") ))
"${CURL[@]}" -c "$JAR" -b "$JAR" -o /dev/null --data-urlencode "csrf_token=$csrf" \
    --data-urlencode "username=admin" --data-urlencode "password=$E2E_PASS" \
    --data-urlencode "captcha_answer=$answer" "$URL/login"
dash="$("${CURL[@]}" -c "$JAR" -b "$JAR" -w '\n%{http_code} %{url_effective}' "$URL/dashboard")"
if tail -n 1 <<<"$dash" | grep -q '^200 .*/dashboard$' && grep -q 'id="dash-root"' <<<"$dash"; then
    pass "portal login as admin, dashboard renders"
else
    fail "portal login as admin, dashboard renders" "$(tail -n 1 <<<"$dash")"
fi
APP_CSRF="$(grep -o 'window.CSRF_TOKEN = "[^"]*"' <<<"$dash" | head -n 1 | sed 's/.*= "//; s/"$//')"

live="$("${CURL[@]}" -b "$JAR" "$URL/api/dashboard_live.php")"
check "dashboard live API answers" grep -q '"success":true' <<<"$live"

# --- Save through the portal and Apply ----------------------------------------
# Writes /etc/asterisk/pbx from inside Apache's systemd sandbox.
"${CURL[@]}" -b "$JAR" -o /dev/null --data-urlencode "csrf_token=$APP_CSRF" \
    -d save_trunk=1 -d trunk_name=e2etrunk -d title=E2E -d ip_address=192.0.2.55 -d port=5060 \
    -d transport=udp -d codecs=alaw,ulaw -d qualify_frequency=60 -d connection_mode=ip -d is_active=1 \
    "$URL/trunks"
check "trunk saved from the portal" mysql -Nse "SELECT 1 FROM asterisk.pbx_trunks WHERE trunk_name='e2etrunk'"
apply="$("${CURL[@]}" -b "$JAR" -H 'Content-Type: application/json' -d "{\"csrf_token\":\"$APP_CSRF\"}" \
    "$URL/api/pending_sync.php?action=apply")"
if grep -q '"success":true' <<<"$apply"; then pass "Apply succeeds"; else fail "Apply succeeds" "${apply:0:200}"; fi
check "Apply wrote the trunk config" grep -q '^\[e2etrunk\]' /etc/asterisk/pbx/pjsip_trunks.conf
check "Asterisk loaded the new trunk" bash -c 'asterisk -rx "pjsip show endpoint e2etrunk" | grep -q "Endpoint:  *e2etrunk"'
check "nothing left pending after Apply" test "$(mysql -Nse 'SELECT COUNT(*) FROM asterisk.sys_pending_sync')" = 0

# --- Root helper through Apache (sudo inside the sandbox) ---------------------
f2b="$("${CURL[@]}" -b "$JAR" "$URL/fail2ban")"
check "portal reaches root helper (fail2ban page lists jails)" grep -q 'aipbx-web' <<<"$f2b"

# --- Certificates (aipbx-cert through systemd-run, outside Apache's sandbox) ---
served_fp() {   # fingerprint of the certificate Apache serves through the 443 multiplexer
    # ALPN http/1.1 goes to Apache; without ALPN the multiplexer would hand it to coturn.
    echo | openssl s_client -connect 127.0.0.1:443 -servername "$DOMAIN" -alpn http/1.1 2>/dev/null \
        | openssl x509 -noout -fingerprint -sha256 2>/dev/null
}
file_fp() { openssl x509 -noout -fingerprint -sha256 -in "$1" 2>/dev/null; }
copies_match() {
    local a; a="$(file_fp /etc/ssl/aipbx/active.crt)"
    [ -n "$a" ] && [ "$a" = "$(file_fp /etc/coturn/aipbx.crt)" ] \
        && [ "$a" = "$(file_fp /etc/asterisk/keys/fullchain.pem)" ] && [ "$a" = "$(served_fp)" ]
}
check "fresh install: certificate mode recorded" grep -qE '^(selfsigned|letsencrypt)$' /etc/ssl/aipbx/mode
check "Apache, coturn and Asterisk use the active certificate" copies_match
certs_page="$("${CURL[@]}" -b "$JAR" "$URL/certificates")"
check "certificates page renders" grep -q 'fa-certificate' <<<"$certs_page"

PKI="$(mktemp -d)"
openssl req -x509 -nodes -newkey rsa:2048 -days 30 -subj "/CN=E2E Test CA" \
    -addext "basicConstraints=critical,CA:TRUE" -keyout "$PKI/ca.key" -out "$PKI/ca.crt" 2>/dev/null
openssl req -nodes -newkey rsa:2048 -subj "/CN=$DOMAIN" -keyout "$PKI/leaf.key" -out "$PKI/leaf.csr" 2>/dev/null
openssl x509 -req -in "$PKI/leaf.csr" -CA "$PKI/ca.crt" -CAkey "$PKI/ca.key" -days 30 \
    -extfile <(printf 'subjectAltName=DNS:%s\nbasicConstraints=CA:FALSE\n' "$DOMAIN") -out "$PKI/leaf.crt" 2>/dev/null
"${CURL[@]}" -b "$JAR" -o /dev/null -F "csrf_token=$APP_CSRF" -F action=upload \
    -F "cert=@$PKI/leaf.crt" -F "chain=@$PKI/ca.crt" -F "key=@$PKI/leaf.key" "$URL/certificates"
sleep 2
check "uploaded certificate becomes active" grep -qx custom /etc/ssl/aipbx/mode
check "uploaded certificate is served and copied to coturn and Asterisk" \
    bash -c "[ \"\$(openssl x509 -noout -fingerprint -sha256 -in $PKI/leaf.crt)\" = \"\$(openssl x509 -noout -fingerprint -sha256 -in /etc/ssl/aipbx/active.crt)\" ]"
check "after upload all services use the same certificate" copies_match
check "upload stage is cleaned up" bash -c '! ls /var/lib/aipbx/cert-stage/*.pem 2>/dev/null | grep -q .'

# A key that does not belong to the certificate must be refused by the portal.
openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 -out "$PKI/other.key" 2>/dev/null
"${CURL[@]}" -b "$JAR" -o /dev/null -F "csrf_token=$APP_CSRF" -F action=upload \
    -F "cert=@$PKI/leaf.crt" -F "key=@$PKI/other.key" "$URL/certificates"
check "mismatched key is refused, active certificate unchanged" \
    bash -c "[ \"\$(openssl x509 -noout -fingerprint -sha256 -in $PKI/leaf.crt)\" = \"\$(openssl x509 -noout -fingerprint -sha256 -in /etc/ssl/aipbx/active.crt)\" ]"

"${CURL[@]}" -b "$JAR" -o /dev/null --data-urlencode "csrf_token=$APP_CSRF" -d action=selfsigned "$URL/certificates"
sleep 2
check "switch back to self-signed" grep -qx selfsigned /etc/ssl/aipbx/mode
check "after switching back all services use the same certificate" copies_match
rm -rf "$PKI"

# --- Sounds -------------------------------------------------------------------
E2E_DP=/etc/asterisk/pbx/extensions_zz_e2e.conf
cat > "$E2E_DP" <<'EOF'
[aipbx-e2e]
exten => 1,1,Answer()
 same => n,Playback(custom/welcome)
 same => n,Log(NOTICE,E2E custom=${PLAYBACKSTATUS})
 same => n,Set(CHANNEL(language)=tr)
 same => n,Playback(vm-intro)
 same => n,Log(NOTICE,E2E tr=${PLAYBACKSTATUS})
 same => n,Hangup()
EOF
asterisk -rx "dialplan reload" >/dev/null
# One retry: a single call right after a restart can end early without a reason.
# shellcheck disable=SC2034
for attempt in 1 2; do
    mark="$(wc -l < /var/log/asterisk/messages.log)"
    asterisk -rx "channel originate Local/1@aipbx-e2e application Wait 30" >/dev/null
    for _ in $(seq 1 30); do tail -n +"$mark" /var/log/asterisk/messages.log | grep -q 'E2E tr=' && break; sleep 1; done
    tail -n +"$mark" /var/log/asterisk/messages.log | grep -q 'E2E tr=SUCCESS' && break
done
check "portal user can write to /var/lib/asterisk/sounds/custom" runuser -u www-data -- bash -c 'test -w /var/lib/asterisk/sounds/custom'
check "Asterisk plays an uploaded (custom) sound" bash -c "grep 'E2E custom=' /var/log/asterisk/messages.log | tail -n 1 | grep -q SUCCESS"
check "Asterisk plays a Turkish prompt" bash -c "grep 'E2E tr=' /var/log/asterisk/messages.log | tail -n 1 | grep -q SUCCESS"
rm -f "$E2E_DP"; asterisk -rx "dialplan reload" >/dev/null

# --- Turkish prompts and Cloud TTS ---------------------------------------------
# Every prompt listed in sounds/core-sounds-tr.txt is installed from the
# package in exactly the shipped formats (a leftover .g729/.sln of the same
# name would win on format cost).
# A fresh install is English and leaves the Turkish packages out (install.sh,
# AIPBX_TR_SOUNDS=auto); they are checked when installed.
if compgen -G "/var/lib/aipbx-system/sound-packs/core-tr-*.list" >/dev/null; then
    tr_bad=""
    while IFS='|' read -r name _; do
        got=$(cd /var/lib/asterisk/sounds/tr && compgen -G "$name.*" | sed 's/.*\.//' | sort | tr '\n' ' ')
        [[ "$got" == "alaw g722 gsm sln16 ulaw wav " ]] || tr_bad+=" $name($got)"
    done < <(grep -E '^[A-Za-z0-9_/-]+\|' "$INSTALL_DIR/sounds/core-sounds-tr.txt")
    if [[ -z "$tr_bad" ]]; then pass "Turkish prompts installed (all six formats)"; else fail "Turkish prompts installed (all six formats)" "${tr_bad:0:200}"; fi
    check "Asterisk finds a Turkish prompt" bash -c 'asterisk -rx "core show file formats" >/dev/null && test -r /usr/share/asterisk/sounds/tr/vm-intro.wav'
else
    skip "Turkish prompts" "not installed (English install)"
fi
check "clients are given TURNS on 443" grep -q "^TURNS_PORT=443$" /etc/ai-pbx.env
# Port 80: plugin endpoints answer plain HTTP only for the PBX itself (Asterisk
# CURL callbacks); any other client is redirected to HTTPS.
lan_ip="$(hostname -I | awk '{print $1}')"
check "port 80 plugin callback not redirected for 127.0.0.1" bash -c '[[ "$(curl -s -o /dev/null -w "%{http_code}" http://127.0.0.1/api/plugins/auto-dialer/callback)" != 301 ]]'
check "port 80 plugin endpoint redirected to HTTPS for others" bash -c '[[ "$(curl -s -o /dev/null -w "%{http_code}" "http://$1/api/plugins/auto-dialer/callback")" == 301 ]]' _ "$lan_ip"
# Cloud TTS is the ai-tts plugin (off by default): its page only exists when enabled.
if [[ "$(mysql -N asterisk -e "SELECT enabled FROM sys_plugins WHERE slug='ai-tts'" 2>/dev/null)" == 1 ]]; then
    tts_page="$("${CURL[@]}" -c "$JAR" -b "$JAR" -w '\n%{http_code}' "$URL/ai-tts?tab=providers")"
    check "Cloud TTS page renders" bash -c '[[ "$(tail -n 1 <<<"$1")" == 200 ]] && grep -q "save_provider" <<<"$1"' _ "$tts_page"
else
    # In a file: this page is over 128 KB, the limit for one command argument on Linux.
    plugins_page="$(mktemp)"
    "${CURL[@]}" -c "$JAR" -b "$JAR" -o "$plugins_page" -w '%{http_code}' "$URL/plugins" > "$plugins_page.code"
    check "plugins page renders and lists ai-tts" bash -c '[[ "$(cat "$1.code")" == 200 ]] && grep -q "ai-tts" "$1"' _ "$plugins_page"
    rm -f "$plugins_page" "$plugins_page.code"
fi

# --- Security and maintenance --------------------------------------------------
check "Asterisk WSS 8089 listens on loopback only" bash -c '! ss -ltn | grep -E "(0\.0\.0\.0|\*|\[::\]):8089 "'
check "port 8089 closed in the firewall" bash -c '! firewall-cmd --query-port=8089/tcp'
check "portal fail2ban overrides read last (zz-ai-pbx.local)" test -f /etc/fail2ban/jail.d/zz-ai-pbx.local
check "daily backup runs" /usr/local/sbin/aipbx-backup
check "recording converter runs" /usr/local/bin/recordings_to_mp3.php
check "database migrations applied" bash -c "cd $INSTALL_DIR/web && out=\$(php vendor/bin/phinx status -e production 2>&1) && ! grep -q ' down ' <<<\"\$out\""

# --- Clean up -------------------------------------------------------------------
mysql asterisk -e "DELETE FROM pbx_trunks WHERE trunk_name='e2etrunk'"

echo "== $PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
