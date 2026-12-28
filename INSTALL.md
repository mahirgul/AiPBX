# AI PBX — Installation & Deployment Guide

This guide covers installing and configuring **AI PBX** on **Ubuntu Server 26.04 LTS or later** (amd64 and arm64).

> 📺 **Prefer to watch?** The installation step by step, narrated and subtitled:
> [English](https://www.youtube.com/watch?v=lH1-k_z5jFE) · [Türkçe](https://www.youtube.com/watch?v=eDHHHW6ZcvQ) ·
> [Deutsch](https://www.youtube.com/watch?v=1QuOM6Rtcbg) — more on the [AiPBX YouTube channel](https://www.youtube.com/@aipbx).

---

## System Requirements

- **Operating System**: Clean 64-bit Ubuntu Server 26.04 LTS or later
- **Supported Architectures**: `x86_64` (amd64) and `aarch64` (arm64 — e.g. Raspberry Pi 4/5, AWS Graviton, Ampere)
- **Minimum Specs**: 2 GB RAM, 2 vCPU, 15 GB SSD storage
- **Recommended Specs (Production)**: 4 GB+ RAM, 4 vCPU, 40 GB+ NVMe SSD
- **Network**: Static Public IPv4 and/or configured FQDN (e.g. `pbx.company.com`)
- **Privileges**: Root access (`sudo -i`)

Debian 13/Trixie and its derivatives require a separate compatible package source for
Asterisk 22. The standard Debian repositories do not supply the server package.

> ☁️ **Need a Cloud Server?** We recommend **[UpCloud](https://signup.upcloud.com/?promo=affiliate-aipbx250&amp;utm_source=aipbx&amp;utm_medium=affiliate&amp;utm_campaign=affiliate-aipbx250)** for low VoIP jitter and enterprise-grade MaxIOPS storage. Sign up with promo code `affiliate-aipbx250` for **$250 in free cloud credits**.

---

## 🚀 1. Quick Automated Install (Recommended)

For deployments using SSH-signed release tags, independently install the trusted release-signing
public keys in Git's allowed-signers format at `/etc/aipbx-release-signers` (root-owned, mode `0644`).
The updater then requires a trusted tag signature before applying a release. This opt-in applies
to updates. For the initial installation, obtain and verify the release with your own trusted
release key before running its local installer as root.

The installer sets up Asterisk 22, MariaDB, the web portal, the 443 edge (nginx + Apache), coturn,
the Go chat service and the security tooling in one command. It installs the **latest published
release** (see [CHANGELOG.md](CHANGELOG.md)).

```bash
# Ultra-fast one-liner installation
curl -fsSL https://aipbx.bid/i | sudo bash
```

Or via direct GitHub raw URL:

```bash
# Alternative direct GitHub script
curl -fsSL https://raw.githubusercontent.com/mahirgul/AiPBX/main/install.sh | sudo bash
```

Or clone manually:

```bash
git clone https://github.com/mahirgul/AiPBX.git /opt/aipbx
cd /opt/aipbx
git checkout "$(git tag -l 'v*' --sort=-v:refname | head -1)"   # latest release
sudo bash install.sh
```

On a server where AiPBX is already installed, `install.sh` stops: a new install would reset the admin password
and the secrets. Update with `sudo aipbx-update`. If an install stopped half way and you want to run it again,
use `sudo bash install.sh --reinstall`.

The installer asks nothing. It sets the portal up as `aipbx.local` (announced on the LAN via mDNS) with a
self-signed certificate; set your domain names and get a Let's Encrypt certificate later on
*System → Certificates*.

Useful variables: `AIPBX_FQDN=pbx.example.com` (the portal's name instead of `aipbx.local`), `AIPBX_REF=main` (install the
development branch instead of the latest release), `AIPBX_INSTALL_DIR` (default `/opt/aipbx`).

To run it in a container instead of on the server itself, see [Incus or LXD](docs/incus-lxd.md).

### What the installer automates:
1. **TLS without questions**: Installs a **self-signed TLS certificate** (SAN: the portal's name and the server IP). On *System → Certificates* you later enter your domain names (several are fine) and get a free **Let's Encrypt** certificate or upload your own.
2. **Dynamic Cryptographic Credentials**: Automatically generates unique, random secrets for:
   - MariaDB application runtime user (`aipbx_portal`)
   - MariaDB schema migration user (`aipbx_migrator`)
   - Asterisk Manager Interface user (`aipbx-manager`)
   - Asterisk → MariaDB ODBC user (`asterisk_odbc`, CDR and queue_log)
   - coturn WebRTC TURN secret key
   - Web portal initial `admin` user
3. **Software Stack Setup**: Installs Asterisk 22, MariaDB, nginx, Apache 2.4 + PHP 8.5 with all necessary extensions, Go, coturn, firewalld, fail2ban, and encrypted backup tooling (`age`, `restic`, `rclone`) on Ubuntu 26.04 LTS (OpenSSL 3.5+).
4. **Database Migration**: Builds (or upgrades) the schema with the Phinx migrations in `web/db/migrations` and loads initial data from `db/seed.sql`; creates the ODBC user Asterisk uses to write CDRs and queue logs.
5. **Edge & Reverse Proxy**: nginx on 443 (or a configured custom HTTPS portal port) routes TLS by ALPN to Apache (portal, `/ws` Asterisk WebRTC, `/chat/*` chat service) or coturn (TURNS), passing the real client address with the PROXY protocol. Drop-ins under `/etc/nginx/aipbx-stream.d/` configure custom portal HTTPS ports (`portal-port.conf`) and `preread_buffer_size 32k;` (`10-tls-preread.conf`) for hybrid post-quantum ClientHello messages.
6. **Credential Safe**: Prints full credentials in a formatted terminal summary and writes a protected file to `/root/aipbx-credentials.txt` (`chmod 600`). Pass `--secure` (or `AIPBX_SECURE=1`) to `install.sh` for hardened installs: direct SIP ports (`5060`/`5061`) stay closed until trusted phone/trunk networks are allowed in the Firewall, and bootstrap passwords are kept out of stdout (stored only in `/root/aipbx-credentials.txt`).

### Installer files and permissions

The installer entry point sources numbered steps from `scripts/install/`. Keep those scripts with
`install.sh` when using a repository checkout; run the entry point rather than individual steps.
The one-line installation path obtains the repository before those steps are needed.

Install and upgrade also separate runtime and migration database credentials, prepare protected
job state/log directories, and apply the service sandbox configuration. See
[Security](docs/security.md#database-and-asterisk-privileges) for the ownership model. An upgrade
preserves existing credentials; do not copy migrator credentials into the portal environment.

---

## 🌐 2. How Traffic Flows

![How traffic reaches the server](docs/img/traffic-flow.svg)

- nginx stream config: `/etc/nginx/aipbx-stream.conf` and drop-ins under `/etc/nginx/aipbx-stream.d/` (`10-tls-preread.conf`, `portal-port.conf`)
- Apache virtual host & policy drop-ins: `/etc/apache2/sites-available/aipbx.conf`, `/etc/apache2/aipbx/tls-policy.conf`, and `/etc/apache2/aipbx/plugins/*.conf`
- Apache only listens on loopback for HTTPS, so client addresses come from the PROXY protocol header
  (fail2ban, login throttling and audit logs see the real IP).

These files are managed by the installer and rewritten on every update — do not edit them by hand.

---

## 🔒 3. Post-Installation & Verification

### 3.1 Access the Management Portal
Open your browser and navigate to:
```
https://<your-server-ip-or-domain>
```
Log in using:
- **Username**: `admin`
- **Password**: *(Found in `/root/aipbx-credentials.txt`)*

### 3.2 Service Health Check
Run the following command to verify that all system services are active and running:
```bash
systemctl status asterisk mariadb nginx apache2 coturn aipbx-chat
```

### 3.3 Updating
Releases are published as git tags (`vX.Y.Z`, see [CHANGELOG.md](CHANGELOG.md)).

**From v1.80.1 to v1.81.0**, the ARI configuration change requires an Asterisk restart.
Wait for active calls to finish before starting the update. [Release notes](https://github.com/mahirgul/AiPBX/releases/tag/v1.81.0)

To update from the command line, run the following.

```bash
sudo aipbx-update --check   # installed vs. latest version
sudo aipbx-update           # update to the latest release
```

or from the portal: **System → System Update** (admin only). The update:
1. saves files under `/opt/aipbx` that were edited by hand and keeps them, unless the release changes the same file (then the release's version is used and the log names it). Asterisk is restarted only when the release needs it (an
   Asterisk configuration file or package changed); you choose what happens to calls in progress: `--wait-calls` waits until they end, `--allow-calls` ends them. At a terminal it asks, and keys e and c end the calls or cancel while it waits.
   Otherwise Asterisk is only reloaded and calls stay up. `--check` and the portal page say which applies;
2. backs up the database, `/etc/ai-pbx.env` and `/etc/asterisk` to `/var/backups/aipbx/` (last 5 kept);
3. checks out the release and runs `install.sh --upgrade` — database migrations, new packages and system settings are applied, **passwords, certificate, admin password and firewall choices are kept**;
4. verifies the services and the portal; on a failure it restores the previous code, database and settings automatically. Then it tests every page in the background (minutes on a small server): a problem found there does not undo the update, and the System Update page reports it.

**Installations older than 1.50.0** are updated in two steps: `aipbx-update` first installs 1.50.0
(the bridge release, which carries the old-to-new migrations), then the latest release. It does both
steps in one run. An installation on 1.34.0–1.34.2 must
first run `sudo git -C /opt/aipbx checkout -- web/bin/aipbx_ops.php`, see
[Troubleshooting](docs/troubleshooting.md#system-update-fails-with-code-was-modified-by-hand).

Keep local customisations out of `/opt/aipbx` (use the portal, `/etc/ai-pbx.env` and `*_custom.conf` files) — they survive updates.

### 3.4 Firewall (firewalld)
The installer configures **firewalld** and disables `ufw` (running both makes one
close what the other opens). Afterwards, manage ports and allowed networks from the
portal's **Firewall** page, or with `firewall-cmd`. Ports opened by default:

| Port | Purpose |
|------|---------|
| 80/tcp, 443/tcp | Portal (443 default or custom HTTPS port configured via **Network Settings**), WebRTC (WSS `/ws`), chat; TURNS too with `TURNS_PORT=443` ([WebRTC, NAT and TURN](docs/webrtc-nat.md)) |
| 5060/udp+tcp, 5061/tcp | SIP / SIP-TLS |
| 10000-20000/udp | RTP media |
| 4100-4999/udp | T.38 fax (UDPTL) |
| 3478/udp+tcp, 5349/udp+tcp | STUN/TURN |
| 49152-65535/udp | TURN relay media |

Do not enable `ufw` on top of this.

**Recommended:** if only your carrier and local phones use SIP, allow 5060/5061 only from those
addresses instead of the whole internet — see [docs/security.md](docs/security.md#firewall).

### 3.5 Certificates
One certificate serves the portal, TURNS and SIP-TLS. Manage it on **Security → Certificates**: get a
Let's Encrypt certificate (the domain in `PORTAL_DOMAIN` must point to the server and port 80 must be
reachable), upload your own (PEM or PFX/P12), or go back to self-signed. Renewals are applied to
Apache, coturn and Asterisk automatically. The same operations are available as `sudo aipbx-cert …`.
A self-signed certificate breaks WebRTC TURNS — see [docs/certificates.md](docs/certificates.md). The same page also manages configurable Post-Quantum TLS policy (`web_tls_policy`, `turns_tls_policy`) and live handshake probes — see [docs/post-quantum-cryptography.md](docs/post-quantum-cryptography.md).

### 3.6 E-mail Relay
Fax-to-e-mail, voicemail notifications and invitations are sent through postfix. Set your relay on
**System → E-Mail** — see [docs/mail.md](docs/mail.md).

### 3.7 Backups
`aipbx-backup` runs every night at 02:30 (`/etc/cron.d/aipbx`) and writes
`/var/backups/aipbx-daily/aipbx-YYYYmmdd-HHMM/` with a full database dump (`db.sql.gz`) and
`config.tgz` (`/etc/ai-pbx.env`, `/etc/asterisk`, uploaded sounds, music on hold, certificates,
the settings key `/var/lib/aipbx/settings.key` and the AI service token `/etc/aipbx/ai.token`).
The settings key decrypts the secrets kept in the database (cloud AI and TTS keys, S3, mail): restore
it together with the database, or those secrets have to be entered again. The backup is readable by
root only; keep off-server copies just as private. Backups older than 14 days are removed. Optional settings in `/etc/ai-pbx.env`:

| Setting | Default | Purpose |
|---------|---------|---------|
| `AIPBX_BACKUP_DIR` | `/var/backups/aipbx-daily` | where backups are written |
| `AIPBX_BACKUP_KEEP_DAYS` | `14` | retention |
| `AIPBX_BACKUP_COPY_TO` | — | rsync destination for an off-server copy (`user@host:/path`, root's SSH key) |

Run one by hand with `sudo aipbx-backup`; results are logged to `/var/log/aipbx/backup.log`. For remote encrypted offsite storage and incremental `restic` snapshots using `age` (`ML-KEM-768 + X25519` on `age >= 1.3.0`, or `X25519` fallback) via `/backup` and `/usr/local/sbin/aipbx-backup-storage`, see [Backup & Rollback](docs/backup-and-rollback.md) and [Post-Quantum Cryptography](docs/post-quantum-cryptography.md).
Call recordings are not included — copy `/var/spool/asterisk/monitor` separately. Restore a database
with `zcat db.sql.gz | sudo mysql` and the files with `sudo tar xzf config.tgz -C /`. Other databases on the same server are not backed up.

### 3.8 Next Steps
Trunks, routes, roles, recordings, sounds and troubleshooting: [documentation](docs/README.md).

---

## 📁 Key File Locations

| Purpose | File Path |
|---------|-----------|
| Installed code (git checkout of a release) | `/opt/aipbx` (`VERSION` = installed version) |
| Generated credentials (delete after noting) | `/root/aipbx-credentials.txt` |
| Service secrets | `/etc/ai-pbx.env` (`640 root:asterisk`) |
| Web document root | `/var/www/html` → `/opt/aipbx/web` |
| Generated Asterisk configuration | `/etc/asterisk/pbx/` |
| nginx 443 / HTTPS edge | `/etc/nginx/aipbx-stream.conf` · `/etc/nginx/aipbx-stream.d/` |
| Apache virtual host & drop-ins | `/etc/apache2/sites-available/aipbx.conf` · `/etc/apache2/aipbx/` |
| coturn | `/etc/turnserver.conf` |
| Chat service unit | `/etc/systemd/system/aipbx-chat.service` |
| Root helpers (`aipbx-priv` & tooling) | `/usr/local/sbin/aipbx-priv`, `aipbx-tls-policy`, `aipbx-plugin-unit`, `aipbx-backup-storage` |
| Plugin isolation code / tokens / sockets | `/var/lib/aipbx-plugin-code/` · `/etc/aipbx/plugins/` · `/run/aipbx-plugins/` |
| Updater | `/usr/local/sbin/aipbx-update` |
| Update backups / log | `/var/backups/aipbx/` · `/var/log/aipbx/update.log` |
| Daily backups / log | `/var/backups/aipbx-daily/` · `/var/log/aipbx/backup.log` |
| Fax archive | `/var/www/faxes/` |
| Call recordings (converted to MP3 every 5 min) | `/var/spool/asterisk/monitor/` |
| Uploaded / Turkish sounds | `/var/lib/asterisk/sounds/custom/` · `/var/lib/asterisk/sounds/tr/` (from the `asterisk-core-sounds-tr-*.tar.xz` packages) |
| Apache sandbox override | `/etc/systemd/system/apache2.service.d/override.conf` |
| Portal fail2ban overrides | `/etc/fail2ban/jail.d/zz-ai-pbx.local` |
| Maintenance cron jobs | `/etc/cron.d/aipbx` |
