# High Availability, Failover & Standby Deployments

> [!NOTE]
> Native built-in Active/Standby clustering (`aipbx-ha`, tracked under [issue #203](https://github.com/mahirgul/AiPBX/issues/203)) is now built into AiPBX alongside **Hypervisor HA** and manual **Warm-Standby** backups.

## What to expect during failover

Asterisk keeps active SIP/RTP call media in memory on a single host. Regardless of whether you fail over at the hypervisor level or switch to a standby AiPBX server:
- **In-progress calls drop** at the moment the primary node goes down.
- **Phones and SIP trunks reconnect** within roughly **15–30 seconds** (or after their registration/DNS TTL) once the surviving instance takes over the IP address.

---

## Option 3 — Managed Active/Standby (`aipbx-ha`)

AiPBX includes a managed Active/Standby replication and failover toolchain (`aipbx-ha`) and a **System → High Availability** portal page (`/high-availability`) for dual-node redundancy across separate physical hosts, VMs, or cloud instances without split-brain risk.

### Architecture & Security Model

![Active/Standby High Availability with forced-command SSH replication, standby fencing, and Keepalived VRRP VIP](img/high-availability.svg)

- **Forced-command SSH transport:** Standby and primary nodes can authorize each other's Ed25519 keys in `/root/.ssh/authorized_keys` with:

  ```text
  restrict,from="<peer-ip-or-host>",command="/usr/local/sbin/aipbx-ha receive" <peer-ed25519-pubkey>
  ```

  `aipbx-ha receive` strictly parses typed control/payload frames (`PROBE_V1`, `DEMOTE_V1`, `PROMOTE_V1`, `SYNC_V1`) from stdin and never executes arbitrary shell commands. Each node connects using an ephemeral `ssh_config` (`0600`) with `StrictHostKeyChecking yes` and a pinned `known_hosts` file fetched directly in the portal (**Fetch SSH Host Key**) or via `aipbx-ha scan-host`.
- **Standby fencing (`ha-standby.fence`):** On a standby node, `aipbx-ha` creates `/var/lib/aipbx-system/ha-standby.fence`, stops and disables active-only services, writes systemd drop-ins (`/etc/systemd/system/<unit>.d/90-ha-standby.conf` with `ConditionPathExists=!/var/lib/aipbx-system/ha-standby.fence`), and moves `/etc/cron.d/aipbx` to `/var/lib/aipbx-system/private/cron-aipbx.standby` so a rebooted standby never registers SIP trunks or fires scheduled jobs while fenced:
  - `asterisk.service`, `aipbx-webhook-worker.service`, `aipbx-call-events.service`, `aipbx-agi.service`, `aipbx-chat.service`, `aipbx-signaling.service`, `aipbx-dnsmasq.service`, `aipbx-vsftpd.service`, `aipbx-syslog.service`, `aipbx-mdns.service`
  - Glob-discovered isolated plugin units (`aipbx-plugin-*.service`) and VPN units (`aipbx-vpn@*.service`)
- **Replicated state:**
  - Consistent MariaDB dump (`mysqldump --single-transaction --routines --triggers --events --hex-blob`) verified by SHA-256 and restored via `/etc/ai-pbx-migrator.env` (`--binary-mode --one-database` with `DEFINER` stripping)
  - Runtime Asterisk `AstDB` snapshot excluding ephemeral `/registrar/` and `/dundi/` entries, written atomically into stopped `/var/lib/asterisk/astdb.sqlite3` (`asterisk:asterisk 0660`)
  - Encryption master key (`/var/lib/aipbx/settings.key`), `/etc/asterisk` (preserving node-local `asterisk.conf`, `manager.conf`, and `res_odbc.conf`), `/etc/letsencrypt`, `/etc/ssl/aipbx`, `/etc/aipbx`, `/var/lib/aipbx/plugins`, `/var/lib/aipbx-vpn` (excluding `run/`), `/var/www/html/assets/images/brand`, custom sounds/MOH, and filtered `/etc/ai-pbx.env` (preserving standby `DB_USER`, `DB_PASS`, `ODBC_DB_PASS`, `AMI_USER`, and `AMI_PASS`)
  - Optional media directories (`/var/spool/asterisk/monitor`, `/var/spool/asterisk/voicemail`, `/var/www/faxes`, `/var/lib/aipbx/chat_files`, `/var/lib/aipbx/tts`) when `sync_media` is enabled

### Pairing Primary & Standby Nodes (100% Web Portal)

1. Install the **exact same AiPBX version** (`/opt/aipbx/VERSION`) on both servers.
2. On both **Node A (Primary)** and **Node B (Standby)**, open **System → High Availability → Replication Setup** (`/high-availability`) and click **Generate SSH Key** (or **Copy Key**) to copy each node's Ed25519 public key (no SSH/CLI required).
3. On **Node B (Standby)**, fill in Node A's IP/hostname and public key, click **Fetch SSH Host Key** to pin Node A's host key into `known_hosts` (and inspect its SHA-256 fingerprint), then click **Save Standby & Fence** (`aipbx-ha init-standby`).
4. On **Node A (Primary)**, fill in Node B's IP/hostname, click **Fetch SSH Host Key** to pin Node B's host key, optionally paste Node B's public key into **Standby Ed25519 Public Key** (required for automatic failback and coordinated switchover), and click **Save Primary Config** (`aipbx-ha init-primary`).
5. Click **Sync Now** and **Run Check** in **Overview & Actions**. `init-primary` installs `/etc/cron.d/aipbx-ha` to run periodic replication (`/usr/local/sbin/aipbx-ha sync --scheduled`).

CLI equivalents (`sudo aipbx-ha ensure-key --json`, `sudo aipbx-ha scan-host --stdin-json`, `sudo aipbx-ha init-standby --stdin-json`, `sudo aipbx-ha init-primary --stdin-json`, `sudo aipbx-ha sync --force`, `sudo aipbx-ha check`) remain available for automation.

### Automatic Failover & Automatic Failback Watchdog

Open **System → High Availability → Auto-Failover & Failback** on both nodes (zero CLI needed) to enable `aipbx-ha-watchdog.service` and `aipbx-ha-boot-guard.service`:

- **Configurable Failover Timeout (`failover_timeout_sec`, default `20 s`, range `10–600 s`) & Check Interval (`check_interval_sec`, default `5 s`, range `2–30 s`):** When the Standby sees the Primary fail continuous health probes (`PROBE_V1` + Asterisk status) for `failover_timeout_sec`, it automatically lifts its fence, starts telephony services, and takes over traffic.
- **Boot Split-Brain Guard (`aipbx-ha-boot-guard.service`, `Before=asterisk.service`):** When a previously crashed Primary reboots after Standby has already taken over, `boot-guard` probes the peer *before* Asterisk starts and automatically fences the rebooted Primary as `standby` so trunk registrations and databases never diverge.
- **Configurable Automatic Failback (`auto_failback`, `failback_stable_sec`, default `60 s`, range `10–3600 s`):** Once the promoted Secondary (`preferred_role = standby`) confirms the Preferred Primary has remained continuously reachable and fenced for `failback_stable_sec` (resets to `0` on any transient outage) and optionally waits for `0` active Asterisk calls (`failback_wait_idle`), it automatically:
  1. Pushes a final **reverse `SYNC_V1`** (MariaDB, AstDB, configs) back to Node A (aborting safely if sync fails),
  2. Demotes and fences itself as `standby` (releasing Keepalived VRRP VIP), and
  3. Sends `PROMOTE_V1` over forced-command SSH to restore Node A as active `primary` (automatically rolling back onto Node B if `PROMOTE_V1` fails).
- **Optional Gateway / Quorum Host (`quorum_host`) & Auto-Readdress:** Standby refuses failover if both peer and gateway are unreachable (preventing self-isolated split-brain), and an isolated Primary self-fences if it loses both peer and gateway for `failover_timeout_sec`. In setups without a Floating VIP, `readdress_on_failover` passes `--readdress OLD_IP NEW_IP` automatically on failover/failback.

### Controlled Switchover, Failover Promotion & Demotion

- **Controlled switchover** (when both nodes are reachable):

  ```bash
  sudo aipbx-ha promote --switchover --yes
  ```

  Probes the peer, sends `DEMOTE_V1` to fence the old primary cleanly, removes the local standby fence, restores `/etc/cron.d/aipbx`, runs `asterisk_sync.php`, enables isolated plugins, starts services, and verifies runtime health.

- **Emergency failover promotion** (when primary is offline or isolated):

  ```bash
  sudo aipbx-ha promote --yes [--readdress OLD_IP NEW_IP] [--force]
  ```

  Refuses promotion if the peer still responds as `primary` unless `--force` is passed. If the promoted node takes over a different static IP, pass `--readdress OLD_IP NEW_IP` to update Asterisk, provisioning, coturn, mDNS, and self-signed certificate references in one step.

- **Manual demotion or returning to standalone mode:**

  ```bash
  sudo aipbx-ha demote --yes
  sudo aipbx-ha disable --yes
  ```

In **System → High Availability**, `promote`, `demote`, and `disable` require typing the confirmation phrase (`PROMOTE`, `DEMOTE`, or `DISABLE`) and verifying the administrator's password (unless SSO-only login is active).

### Optional L2 Floating VIP (`keepalived`)

For on-premises Layer-2 networks (or unicast-capable cloud VPCs), click **Install Keepalived** inside the **Floating VIP** tab (which installs `keepalived` non-interactively under `/run/aipbx-update.lock` — no CLI required) and configure VRRP via the **Floating VIP** form or `aipbx-ha vip-configure`:

- Generates `/etc/keepalived/keepalived.conf` (`0600`) with `vrrp_script chk_aipbx` (`/usr/local/sbin/aipbx-ha vrrp-check`), **mandatory `nopreempt`** (`state BACKUP` so an un-synced recovered node never steals the VIP unexpectedly; failed health checks transition `VI_AIPBX` cleanly into `FAULT` so controlled/automatic failback transfers the VIP immediately), `auth_pass`, optional `unicast_peer`, and `notify_master` / `notify_backup` / `notify_fault` hooks (`aipbx-ha vrrp-notify`).
- `vrrp-check` fails whenever the standby fence exists or core services (`asterisk`, `mariadb`, `nginx`, `apache2`) are inactive, keeping the VIP pinned to the active healthy primary.

---

## Option 1 — Hypervisor HA (Recommended for On-Premises)

For most installations, running AiPBX inside a single VM or system container on an HA hypervisor cluster gives automatic recovery without split-brain risk or duplicate database replication:

- **Proxmox VE HA** with **ZFS storage replication** (`pvesr`) or **Ceph** shared storage.
- **VMware vSphere HA** or **XCP-ng / Hyper-V HA** with shared storage.
- **Incus / LXD cluster** using distributed storage (see [Incus or LXD container](incus-lxd.md)).

Because only one VM/container image runs at a time, you avoid concurrent SIP trunk registrations, duplicate cron/worker jobs, and database divergence while keeping all upgrades, backups, and diagnostics identical to a standard single-node install.

---

## Option 2 — Warm-Standby Server (Controlled Failover)

When you prefer manual redundancy built purely on backup archives without persistent SSH peering, maintain a Warm-Standby node fed from `aipbx-backup` and `aipbx-restore`.

### 1. Prerequisites

- Install the **same (or newer) AiPBX release** on the standby host using the standard [installer](../INSTALL.md).
- Configure automated backups under **System → Backup & Restore** (`aipbx-backup`) to an off-server location (S3-compatible storage, SFTP, Explicit FTPS, NFS, or SSH rsync mirror) and keep your offline `age` recovery key (`AGE-SECRET-KEY-…` / `AGE-SECRET-KEY-PQ-1…`) if backup encryption is enabled.
- Use [S3-compatible File Storage](file-storage.md) when chat/voicemail/recording archives must persist across node loss.

### 2. Keep standby telephony and workers stopped

A standby server must **never** stay booted with active telephony or background workers while the primary is online — doing so causes dual SIP trunk `REGISTER` rejections, duplicate scheduled tasks/Auto Dialer calls, or DHCP conflicts. Disable and stop these units on the standby node until promotion (or let `aipbx-ha init-standby` fence them automatically):

```bash
sudo systemctl stop \
  asterisk.service \
  aipbx-webhook-worker.service \
  aipbx-call-events.service \
  aipbx-agi.service \
  'aipbx-plugin-*.service' \
  aipbx-dnsmasq.service \
  'aipbx-vpn@*.service'
```

*(Note: `aipbx-plugin-*.service` matches isolated plugin units when any are enabled; `aipbx-dnsmasq.service` and `aipbx-vpn@*.service` apply only if DHCP/TFTP or VPN server profiles are configured.)*

### 3. What is synced vs. handled separately

| State | Included in `aipbx-backup`? | Warm-Standby Notes |
|-------|-----------------------------|--------------------|
| MariaDB database (`db.sql.gz`: extensions, trunks, routes, CDR metadata, RBAC) | Yes | Restored atomically via restricted migration account |
| Encryption master key (`/var/lib/aipbx/settings.key`) | Yes | Restores decryption of trunk/SMTP/S3 secrets |
| Telephony & system config (`/etc/asterisk/`, `/etc/ai-pbx.env`, `/etc/aipbx/`, `/var/lib/aipbx/plugins/`) | Yes | Host local `DB_USER`/`DB_PASS` and `asterisk.conf` stay intact |
| TLS certificates (`/etc/letsencrypt/`, `/etc/ssl/aipbx/`) | Yes | Let's Encrypt renewals should run on the active node only |
| Custom prompts & hold music | Yes | Synced inside `config.tgz` |
| Recordings, faxes, and local voicemail audio files | No | Sync separately (S3 offload, `rsync`, or `aipbx-ha` `sync_media`) |
| Runtime Asterisk `AstDB` state (DND, call-forward toggles, spam list cache) | Partial (regenerated via `Apply` / blacklists) | Synced automatically by `aipbx-ha` (excluding `/registrar/` and `/dundi/`) |
| VPN device enrolments and Tailscale identity (`/var/lib/aipbx-vpn/`) | Skipped on untrusted `--import` | Synced by `aipbx-ha` (excluding `run/`) or `aipbx-backup` SSH mirror on trusted nodes |

### 4. Promoting the Standby Node

When the primary fails (manual backup restore workflow):

1. **Confirm the primary is down or isolated** so it cannot return onto the network with the same SIP trunks and IP.
2. **Fetch and decrypt** the latest archive if `age` encryption is enabled (see [Backups, recovery & rollback](backup-and-rollback.md#4-recover-when-the-portal-is-unavailable)):

   ```bash
   umask 077
   age -d -i /root/aipbx-recovery.key -o /tmp/aipbx-recovery.tar.gz /path/to/latest.tar.gz.age
   ```

3. **Import and restore** the archive on the standby node:

   ```bash
   sudo aipbx-restore --import /tmp/aipbx-recovery.tar.gz
   sudo aipbx-restore <printed-backup-name>
   ```

4. **Cut over network identity** (choose the model matching your environment):
   - Switch your Floating IP or DNS `A`/`AAAA`/`SRV` records to the promoted standby IP, **or**
   - If the standby takes over the primary's static IP or uses a new public IP in Asterisk/Nginx settings, update all AiPBX references in one step:

     ```bash
     sudo aipbx-readdress <OLD_IP> <NEW_IP> --yes
     ```

5. **Verify services and call readiness**:

   ```bash
   sudo aipbx-selftest
   ```

### 5. Safe Failback (Preventing Split-Brain)

Never reconnect a repaired former primary node straight to the production LAN/WAN while the standby is serving traffic:
- Disconnect or fence its network interface first, or boot it isolated and run `sudo aipbx-ha demote --yes` (or manually stop `asterisk.service`, `aipbx-webhook-worker.service`, `aipbx-call-events.service`, `aipbx-agi.service`, and `aipbx-plugin-*.service`).
- Treat the surviving server as the authoritative source: configure the repaired host as standby (or restore a fresh backup from the active server) before scheduling a controlled switchover (`sudo aipbx-ha promote --switchover --yes`).

---

## Planned Native Active/Standby Roadmap (`aipbx-ha`)

Native Active/Standby clustering (`aipbx-ha`, [issue #203](https://github.com/mahirgul/AiPBX/issues/203)) ships both phases described in the [Roadmap](roadmap.md#larger-proposals--research-notes):
- **Phase 1 — Managed Warm-Standby (`aipbx-ha`):** Automated MariaDB + config/key/plugin/AstDB state synchronization from primary to standby with single-command controlled switchover (`aipbx-ha promote --switchover --yes`) or failover (`aipbx-ha promote --yes`) without split-brain risk.
- **Phase 2 — Optional L2 Auto-Failover:** Opt-in `keepalived` VRRP Virtual IP with mandatory `nopreempt` (so a recovered node never hijacks active trunks back automatically) and the **System → High Availability** screen (`/high-availability`) in the portal.
