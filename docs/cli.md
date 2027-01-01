# AiPBX — Server Command-Line Interface (CLI)

AiPBX provides dedicated command-line utilities in `/usr/local/sbin` and helper scripts in `/opt/aipbx/web/bin` for system administration, lifecycle management, disaster recovery, network configuration, and automated diagnostics.

Update, restore and network changes have their own recovery paths. Read the relevant command section
before using options that restart services, replace data or change network connectivity.

---

## Overview of Commands

| Command | Purpose | Typical Usage | Requires Root? |
|---------|---------|---------------|----------------|
| [`aipbx-update`](#aipbx-update--system-updating--rollback) | Upgrades, checks, or rolls back AiPBX releases | `sudo aipbx-update` | Yes |
| [`aipbx-auto-update`](#aipbx-update--system-updating--rollback) | Opt-in scheduled maintenance updates (AiPBX, plugins, OS) | `sudo aipbx-auto-update --scheduled` | Yes |
| [`aipbx-backup`](#aipbx-backup--database--configuration-backups) | Creates full DB and configuration backups | `sudo aipbx-backup --label pre-change` | Yes |
| [`aipbx-ha`](#aipbx-ha--activestandby-high-availability) | Manages Active/Standby replication, fencing, promotion & VRRP VIP | `sudo aipbx-ha status --json` | Yes |
| [`aipbx-restore`](#aipbx-restore--disaster-recovery--restore) | Restores system state from backup archives | `sudo aipbx-restore <backup-name>` | Yes |
| [`aipbx-selftest`](#aipbx-selftest--instant-system-health-check) | Immediate diagnostic check of all subsystems | `sudo aipbx-selftest` | Yes |
| [`aipbx-diag`](troubleshooting.md#problem-recording) | Problem recording start/stop/status/delete (masked diagnostic zip) | `sudo aipbx-diag start minutes=15` | Yes |
| [`aipbx-cert`](#aipbx-cert--ssltls-certificate-management) | SSL/TLS certificate issuance, renewal & sync | `sudo aipbx-cert renew` | Yes |
| [`aipbx-readdress`](#aipbx-readdress--server-ip-migration-tool) | Updates PBX configuration when server IP changes | `sudo aipbx-readdress <old-ip> <new-ip> --yes` | Yes |
| [`aipbx-netcfg`](#aipbx-netcfg--network-interface--static-routing) | Manages network cards, IP, gateway & routing | `sudo aipbx-netcfg status` | Yes |
| [`aipbx-vpn`](#aipbx-vpn--vpn-server-and-client-management) | WireGuard & OpenVPN server, tunnel and Tailscale management | `sudo aipbx-vpn status` | Yes |
| [`aipbx-ai-setup`](#aipbx-ai-setup--on-device-ai-engine-management) | Installs or removes local AI model Python venv | `sudo aipbx-ai-setup install` | Yes |
| [`aipbx-sounds`](#aipbx-sounds--voice-prompts--music-on-hold-packs) | Installs official voice prompts & MOH packs | `sudo aipbx-sounds install core tr g722` | Yes |
| [`aipbx-asterisk-plc`](#aipbx-asterisk-plc--ubuntu-2604-asterisk-plc-patch) | Installs/reverts Ed25519-signed Ubuntu 26.04 Asterisk PLC fix (`LP#2053070`) | `sudo aipbx-asterisk-plc status` | Yes |
| [`aipbx-codec-opus`](#aipbx-codec-opus--patched-open-source-opus-transcoder) | Installs/restores patched open-source Opus transcoder (`AiPBX-open-opus`) | `sudo aipbx-codec-opus status` | Yes |
| [`aipbx-codec-g729`](extensions.md#g729) | Installs/removes signed G.729 Asterisk codec module | `sudo aipbx-codec-g729 status` | Yes |
| [`aipbx-plugin-unit`](#security-tls-policy-backups-vpn--plugin-isolation) | Manages isolated plugin systemd units and logs | `sudo aipbx-plugin-unit status <slug>` | Yes |
| [`aipbx-tls-policy`](#security-tls-policy-backups-vpn--plugin-isolation) | Configures hybrid/strict post-quantum TLS policies and live probes | `sudo aipbx-tls-policy status` | Yes |
| [`aipbx-phone-discovery`](#aipbx-phone-discovery--aipbx-dhcp-probe) | Scans LAN for desk phones and provisions them | `sudo aipbx-phone-discovery` | Yes (or www-data) |
| [`aipbx-dhcp-probe`](#aipbx-phone-discovery--aipbx-dhcp-probe) | Detects competing DHCP servers on an interface | `sudo aipbx-dhcp-probe eth0` | Yes |
| [`aipbx_sso_recovery.php`](#single-sign-on-sso-emergency-recovery) | Emergency login link when SSO provider fails | `sudo php /opt/aipbx/web/bin/aipbx_sso_recovery.php` | Yes |

---

## `aipbx-update` — System Updating & Rollback

Updates the PBX to the latest (or a specific) published GitHub release (`git tag vX.Y.Z`).

```bash
# Check if a new release is available (prints status, updates portal status file)
sudo aipbx-update --check

# Interactive update on the active channel (asks for confirmation)
sudo aipbx-update

# Check or update against the Nightly (next) branch without changing the saved channel
sudo aipbx-update --channel next --check
sudo aipbx-update --channel next

# Persist the Nightly (next) or Stable channel for manual & scheduled updates
sudo /usr/local/sbin/aipbx-system-state update-channel next
sudo /usr/local/sbin/aipbx-system-state update-channel stable

# Non-interactive update (used by automated pipelines and web portal)
sudo aipbx-update --yes

# Select a specific release tag (not a general database downgrade mechanism)
sudo aipbx-update --to v1.72.10

# When an Asterisk restart is required:
sudo aipbx-update --wait-calls    # Waits until active calls finish before restarting
sudo aipbx-update --allow-calls   # Drops active calls immediately to apply update

# Scheduled automatic maintenance updates (configured on System Update page, off by default):
sudo aipbx-auto-update --scheduled   # Exit quietly unless maintenance window is due
sudo aipbx-auto-update --run-now     # Run configured OS / AiPBX / plugin updates immediately
```

### Call handling and rollback
- **Asterisk Reload vs Restart:** Before applying an update, `scripts/asterisk-restart-needed.sh` evaluates the diff between versions. If only web portal, dialplan generators, translations, or database migrations changed, Asterisk is **reloaded** rather than restarted. Calls in progress stay connected.
- **Automated Rollback:** If any database migration or post-install verification step fails, code, database, and system configs are restored to the previous release automatically.

---

## `aipbx-backup` — Database & Configuration Backups

Creates a point-in-time backup containing the full MariaDB database dump, Asterisk configuration files, environment variables, SSL certificates, custom audio prompts, MOH, and VPN keys.

```bash
# Standard backup (stored in /var/backups/aipbx-daily/aipbx-YYYYmmdd-HHMM/)
sudo aipbx-backup

# Labelled backup (e.g. before major maintenance or migration)
sudo aipbx-backup --label pre-cutover
# Creates: /var/backups/aipbx-daily/aipbx-20261109-1430-pre-cutover/
```

- **Backup Content:**
  - `db.sql.gz`: Compressed full MariaDB dump of `asterisk` database.
  - `config.tgz`: `/etc/ai-pbx.env`, `/etc/asterisk`, `/etc/ssl/aipbx`, uploaded audio files, VPN keys, and secret keys.
- **Retention:** Automatically purges backups older than the retention setting configured in the portal (**System → Backup**) or `AIPBX_BACKUP_KEEP_DAYS`.

---

## `aipbx-restore` — Disaster Recovery & Restore

Imports an external archive for validation, or restores an existing named backup. Importing does
not start a restore; use the name it prints in the restore command.

```bash
# List available backups
ls -la /var/backups/aipbx-daily/

# Validate and import an archive downloaded from another AiPBX server
sudo aipbx-restore --import /tmp/aipbx-recovery.tar.gz

# Restore a specific backup
sudo aipbx-restore aipbx-20261109-1430-pre-cutover

# Restore only the database (keeps current config files intact)
sudo aipbx-restore aipbx-20261109-1430-pre-cutover --db-only

# Import and restore an uploaded backup file from another server
sudo aipbx-restore --import /tmp/aipbx-backup-transfer.tar.gz
```

> [!NOTE]
> `aipbx-restore` automatically takes a safety backup of the current state before restoring. If the restore encounters any error, it rolls back to the safety backup immediately.

---

Uploaded backups preserve the current runtime DB credentials and do not replace migration credentials
or VPN enrolments. See [Backups and recovery](backup-and-rollback.md#3-the-backup--restore-page)
for the full policy. Root job status is in `/var/lib/aipbx-system`; root logs are in `/var/log/aipbx`.
The portal reads these areas but must not own them. See [Job state](root-state-paths.md) and
[Log permissions](root-log-paths.md).

## `aipbx-selftest` — Instant System Health Check

Runs all health checks and prints the current status of all PBX subsystems directly to the terminal.

```bash
sudo aipbx-selftest
```

- **What it checks:** Service statuses (Asterisk, MariaDB, Chat, AI, Webhook worker), trunk registration states, disk usage, memory pressure, SSL certificate expiry, backup age, and firewall jail status.
- **Exit Code:** Returns `0` if all checks pass; returns `1` if any warning or error is detected (ideal for external monitoring scripts like Zabbix, Nagios, or Prometheus Node Exporter).
- **Silent:** Does not send notification emails or alter portal alert acknowledgment states.

---

## `aipbx-cert` — SSL/TLS Certificate Management

Manages certificates for Apache (web portal), Asterisk (SIP-TLS, WebRTC WSS), and coturn (TURNS). The active certificate and private key are stored in `/etc/ssl/aipbx/active.{crt,key}` and synchronized with the respective system services.

```bash
# Request a Let's Encrypt certificate for the server domain
sudo aipbx-cert letsencrypt --email admin@example.com

# Test Let's Encrypt issuance with dry-run
sudo aipbx-cert letsencrypt --dry-run

# Renew existing Let's Encrypt certificate and reload Asterisk/coturn/Apache
sudo aipbx-cert renew

# Generate and install self-signed certificates (useful for lab / intranet setups)
sudo aipbx-cert selfsigned
```

---

## `aipbx-readdress` — Server IP Migration Tool

When the physical or virtual IP address of the AiPBX server changes, this tool updates all references across Asterisk transports, PJSIP endpoints, portal configurations, and phone provisioning files.

```bash
# Dry run: preview what files and configurations would change without applying
sudo aipbx-readdress 192.168.1.100 192.168.1.200

# Apply IP change system-wide
sudo aipbx-readdress 192.168.1.100 192.168.1.200 --yes
```

---

## `aipbx-netcfg` — Network Interface & Static Routing

Manages Linux network interfaces, Netplan configurations, secondary routing tables, and default gateways with safety timeouts.

```bash
# Show current interfaces, IP assignments, and modes
sudo aipbx-netcfg status

# Configure static IP on an interface with fallback safety
sudo aipbx-netcfg apply iface=eth0 mode=static address=192.168.1.50/24 gateway=192.168.1.1 dns=1.1.1.1,8.8.8.8 default=1

# Confirm configuration (if connectivity works)
sudo aipbx-netcfg confirm

# Revert immediately if something is wrong
sudo aipbx-netcfg revert
```

---

## `aipbx-vpn` — VPN Server and Client Management

Manages WireGuard and OpenVPN site-to-site tunnels, client connections and the Tailscale client.

```bash
# Check status of VPN interfaces (aipbx-wg0, aipbx-tun0)
sudo aipbx-vpn status

# Install the Tailscale package without connecting (on an HA standby, before a failover needs it)
sudo aipbx-vpn ts-install

# Sign in to a tailnet; the auth key is read from stdin, not from the command line
echo '{"key":"tskey-auth-..."}' | sudo aipbx-vpn ts-connect host=aipbx manage=0

# Turn Tailscale off and on, or leave the tailnet
sudo aipbx-vpn ts-set enabled=0
sudo aipbx-vpn ts-logout
```

- Operates with strict isolation: client connections never override the PBX default gateway, preventing external traffic hijacking while keeping trunk media intact.

---

## `aipbx-ai-setup` — On-Device AI Engine Management

Installs or purges the dedicated Python virtual environment, ONNX Runtime for local AI models (EMA Lightning, TinyVoca, Piper, Kokoro TTS; Silero VAD / Smart Turn), and the isolated GPL-3.0 `aipbx-tinyasr` local STT worker.

```bash
# Check current AI runtime status
sudo aipbx-ai-setup status

# Install / update the local AI runtime environment in /opt/aipbx-ai/venv
sudo aipbx-ai-setup install

# Remove AI virtual environment and downloaded models to reclaim disk space
sudo aipbx-ai-setup remove
```

---

## `aipbx-sounds` — Voice Prompts & Music On Hold Packs

Installs or removes official voice sound packages from downloads.asterisk.org and AiPBX Turkish voice prompt packs.

```bash
# Install Turkish high-definition prompts (G.722)
sudo aipbx-sounds install core tr g722

# Install English standard prompts (alaw/ulaw)
sudo aipbx-sounds install core en alaw

# Install Opsound Music on Hold
sudo aipbx-sounds install moh opsound wav

# Remove a sound package
sudo aipbx-sounds remove core tr g722
```

---

## `aipbx-asterisk-plc` — Ubuntu 26.04 Asterisk PLC Patch

Installs or reverts the Ed25519-signed single-patch rebuild of Ubuntu 26.04's stock `asterisk` package from [AiPBX-asterisk](https://github.com/mahirgul/AiPBX-asterisk) (fixing `2016_opus_plc.patch` / Debian `#1151451` / Ubuntu `LP#2053070`, which otherwise causes intermittent one-way transcoded audio and one-sided MixMonitor recordings). Versioned strictly below Ubuntu's next SRU so standard `apt upgrade` automatically returns to Ubuntu's official package once patched upstream:

```bash
sudo aipbx-asterisk-plc status                   # prints affected / patched / not affected
sudo aipbx-asterisk-plc install                  # add --allow-calls during a maintenance window
sudo aipbx-asterisk-plc revert                   # optional: revert to Ubuntu stock package
```

---

## `aipbx-codec-opus` — Patched Open-Source Opus Transcoder

Builds and loads the patched `codec_opus_open_source.so` module from [AiPBX-open-opus](https://github.com/mahirgul/AiPBX-open-opus) (fixing Asterisk 18/20/22 `opus_attr` ABI mismatches and PLC fallback on corrupted/DTX frames), or restores the stock distribution module:

```bash
sudo aipbx-codec-opus install   # build and load patched codec_opus_open_source.so
sudo aipbx-codec-opus status    # prints "installed" or "stock"
sudo aipbx-codec-opus remove    # restore stock codec_opus_open_source.so and reload
```

---

## `aipbx-phone-discovery` & `aipbx-dhcp-probe`

### Desk Phone Discovery:
```bash
# Run one discovery cycle to detect phones on LAN (LLDP/ARP/DHCP)
sudo aipbx-phone-discovery
```

### Rogue DHCP Detection:
```bash
# Send a DHCPDISCOVER on an interface and list any responding DHCP servers
sudo aipbx-dhcp-probe eth1
```
Use this before enabling AiPBX's built-in DHCP server (**Network Services**) to verify no conflicting DHCP server is active on the voice VLAN.

---

## Emergency Recovery & Helper Scripts

### Single Sign-On (SSO) Emergency Recovery:
If SSO is enforced (`auth_sso_only = 1`) and your identity provider (Google, Microsoft, Keycloak) is down:

```bash
# Generate a one-time 15-minute emergency admin login URL:
sudo php /opt/aipbx/web/bin/aipbx_sso_recovery.php

# Turn off SSO enforcement so administrators can log in with local username/password:
sudo php /opt/aipbx/web/bin/aipbx_sso_recovery.php --off
```

### Asterisk Management:
```bash
# Connect to interactive Asterisk console with verbose output
sudo asterisk -rvvv

# Reload dialplan without affecting active calls
sudo asterisk -rx "dialplan reload"

# Reload PJSIP endpoints and trunks
sudo asterisk -rx "pjsip reload"
```

### Service Control & Logs:
```bash
# View status of AiPBX services
sudo systemctl status aipbx-chat
sudo systemctl status aipbx-ai
sudo systemctl status aipbx-signaling
sudo systemctl status aipbx-webhook-worker

# Live log inspection
sudo journalctl -u aipbx-chat -f
sudo journalctl -u aipbx-ai -f
sudo journalctl -u asterisk -f
```

---

## Security, TLS Policy, Backups, VPN & Plugin Isolation

```bash
# Post-quantum TLS policy & live handshake probes
sudo aipbx-tls-policy status
sudo aipbx-tls-policy apply-web hybrid          # hybrid | strict_tls13 | classical
sudo aipbx-tls-policy apply-turns default       # default | tls13_only
sudo aipbx-tls-policy probe 127.0.0.1 8443 http/1.1

# Offsite encrypted backup storage & PQ age key generation
sudo aipbx-backup-storage age-capability
sudo aipbx-backup-storage keygen auto           # auto | pq | x25519
sudo aipbx-backup-storage remote-list

# WireGuard live PSK rotation (no tunnel restart)
sudo aipbx-vpn peer-rotate-psk <iface> <pubkey>

# Isolated plugin systemd unit & journalctl inspection
sudo aipbx-plugin-unit status <slug>
sudo aipbx-plugin-unit logs <slug> 80
```

---

## `aipbx-ha` — Active/Standby High Availability

Manages dual-node Active/Standby replication, deterministic standby service fencing, coordinated switchover/failover, and optional Keepalived VRRP Virtual IP configuration (paired with **System → High Availability**).

```bash
# Inspect local role, sync lag, fenced service state, and VIP health
sudo aipbx-ha status --json

# Check peer reachability, version parity, and split-brain guards
sudo aipbx-ha check --json

# Trigger immediate state replication from primary to standby
sudo aipbx-ha sync --force

# Promote standby to primary (or coordinated switchover / failback)
sudo aipbx-ha promote --switchover
sudo aipbx-ha demote

# Enable or disable optional VRRP Floating VIP
sudo aipbx-ha vip-configure --stdin-json
sudo aipbx-ha vip-disable
```

See [High Availability](high-availability.md#option-3--managed-activestandby-aipbx-ha) for pairing and security details.
