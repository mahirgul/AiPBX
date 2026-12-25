#!/usr/bin/env bash
# ============================================================================
# STEP 12: COTURN (WebRTC TURN)
# ============================================================================
step "12. Configuring coturn"

# TURN may relay only to the PBX, including its configured public media address.
# A deny-all range plus individual allowed-peer-ip entries is coturn's allowlist.
TURN_ALLOWED=""
declare -A _turn_seen=()
for ip in $(hostname -I); do
    [[ -n "${_turn_seen[$ip]:-}" ]] && continue
    _turn_seen["$ip"]=1
    TURN_ALLOWED+="allowed-peer-ip=${ip}"$'\n'
done
# Match aipbx-netcfg's resolved NAT peers so NATted upgrades keep /etc/turnserver.conf
# identical and avoid dropping live TURN calls with an unnecessary coturn restart.
COTURN_DB_NAME="${DB_NAME:-$(env_get DB_NAME 2>/dev/null || true)}"
COTURN_DB_NAME="${COTURN_DB_NAME:-asterisk}"
[[ "$COTURN_DB_NAME" =~ ^[a-zA-Z0-9_]{1,64}$ ]] || COTURN_DB_NAME="asterisk"
TURN_NAT_RAW="$(mysql -N -B "$COTURN_DB_NAME" -e "SELECT setting_value FROM sys_settings WHERE setting_key IN ('pjsip_external_ip','pjsip_external_media_ip') ORDER BY setting_key" 2>/dev/null || true)"
if [[ -n "$TURN_NAT_RAW" ]]; then
    while IFS= read -r ip; do
        [[ -n "$ip" && -z "${_turn_seen[$ip]:-}" ]] || continue
        _turn_seen["$ip"]=1
        TURN_ALLOWED+="allowed-peer-ip=${ip}"$'\n'
    done < <(python3 -c '
import ipaddress, re, socket, sys
seen = set()
for raw in sys.stdin:
    value = raw.strip()
    if not value:
        continue
    try:
        addr = ipaddress.ip_address(value)
    except ValueError:
        if not re.fullmatch(r"[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?", value):
            continue
        try:
            infos = socket.getaddrinfo(value, None, type=socket.SOCK_STREAM)
        except OSError:
            continue
        for info in infos:
            try:
                cand = ipaddress.ip_address(str(info[4][0]).strip())
            except ValueError:
                continue
            s = str(cand)
            if cand.is_global and s not in seen:
                seen.add(s)
                print(s)
        continue
    s = str(addr)
    if addr.is_global and s not in seen:
        seen.add(s)
        print(s)
' <<< "$TURN_NAT_RAW" 2>/dev/null || true)
fi
unset _turn_seen TURN_NAT_RAW

# The shared auth key is readable only by root and the coturn service account.
# Repair old files even when their content is unchanged (no restart needed).
for turn_config in /etc/turnserver.conf /etc/turnserver.conf.new /etc/turnserver.conf.before-readdress; do
    if [[ -e "$turn_config" || -L "$turn_config" ]]; then
        [[ -f "$turn_config" && ! -L "$turn_config" ]] || error "Unsafe coturn configuration path: $turn_config"
        chmod 0600 "$turn_config"
        chown root:turnserver "$turn_config"
        chmod 0640 "$turn_config"
    fi
done
# Optional TURNS TLS policy from sys_settings (default|tls13_only; default: default).
# Never emit ec-curve-name: coturn 4.6.1 uses legacy EC_KEY_new_by_curve_name() and
# rejects PQ groups, whereas OpenSSL 3.5 negotiates X25519MLKEM768 natively on TLS 1.3.
TURNS_TLS_POLICY="$(mysql -N -B "$COTURN_DB_NAME" -e "SELECT setting_value FROM sys_settings WHERE setting_key='turns_tls_policy'" 2>/dev/null | tr -cd 'a-z0-9_' || true)"
case "$TURNS_TLS_POLICY" in
    tls13_only)
        TURN_TLS_BLOCK=$'no-tlsv1\nno-tlsv1_1\nno-tlsv1_2'
        ;;
    *)
        TURN_TLS_POLICY="default"
        TURN_TLS_BLOCK=$'no-tlsv1\nno-tlsv1_1'
        ;;
esac

# mktemp creates mode 0600 before any secret is written; never use a predictable
# world-readable .new file. A failed install may leave this private file behind.
TURN_CONFIG_TMP="$(mktemp /etc/turnserver.conf.XXXXXXXX)"
cat > "$TURN_CONFIG_TMP" << TURNCONF
listening-port=3478
tls-listening-port=5349
fingerprint
use-auth-secret
static-auth-secret=${TURN_SECRET}
realm=${PORTAL_DOMAIN}
server-name=${PORTAL_DOMAIN}
cert=/etc/coturn/aipbx.crt
pkey=/etc/coturn/aipbx.key
${TURN_TLS_BLOCK}
no-cli
no-multicast-peers
stale-nonce=600
log-file=/var/log/turnserver/turnserver.log
simple-log
min-port=49152
max-port=65535
# Relay on the server's own address. TURNS arrives through the 443 nginx
# multiplexer (127.0.0.1), and coturn relays on the address the client came
# in on: a loopback relay that Asterisk's media never matched, so calls that
# needed TURN had no audio.
relay-ip=${SERVER_IP}
denied-peer-ip=0.0.0.0-255.255.255.255
denied-peer-ip=::-ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff
user-quota=12
total-quota=400
max-bps=1250000
${TURN_ALLOWED}
TURNCONF
chown root:turnserver "$TURN_CONFIG_TMP"
chmod 0640 "$TURN_CONFIG_TMP"

# coturn's certificate (/etc/coturn/aipbx.*) is the copy aipbx-cert wrote in step 7.

# Let's Encrypt renews every ~60-90 days, but coturn and Asterisk read copies
# and Apache keeps the old certificate in memory: the deploy hook hands each
# renewal to aipbx-cert. Written on every install, because Let's Encrypt can
# be switched on later from the Certificates page.
mkdir -p /etc/letsencrypt/renewal-hooks/deploy
cat > /etc/letsencrypt/renewal-hooks/deploy/aipbx.sh << 'LEHOOK'
#!/bin/bash
# AiPBX: deploy a renewed certificate while Let's Encrypt is the active source.
exec /usr/local/sbin/aipbx-cert renewal-hook
LEHOOK
chmod 755 /etc/letsencrypt/renewal-hooks/deploy/aipbx.sh

mkdir -p /var/log/turnserver
chown turnserver:turnserver /var/log/turnserver 2>/dev/null || true
# Restart only when the configuration changed (or coturn is down): a restart
# drops every WebRTC/app call relayed through TURN, and an update that keeps
# Asterisk running must not drop them here instead.
# coturn serves the addresses it finds at its start: the list follows the cards then.
mkdir -p /etc/systemd/system/coturn.service.d
cat > /etc/systemd/system/coturn.service.d/aipbx-addresses.conf << 'TURNDROPIN'
[Unit]
After=network-online.target mariadb.service
Wants=network-online.target

[Service]
ExecStartPre=-+/usr/local/sbin/aipbx-netcfg coturn-addresses
Restart=on-failure
RestartSec=5
TURNDROPIN
systemctl daemon-reload
if cmp -s "$TURN_CONFIG_TMP" /etc/turnserver.conf && systemctl is-active --quiet coturn; then
    rm -f "$TURN_CONFIG_TMP"
else
    mv -f "$TURN_CONFIG_TMP" /etc/turnserver.conf
    timeout 150 systemctl restart coturn 2>/dev/null || warn "coturn did not restart in time: systemctl status coturn"
fi
systemctl enable coturn 2>/dev/null || true

ok "coturn configured"

# ============================================================================
