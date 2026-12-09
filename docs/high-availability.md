# High Availability, Failover & Standby Deployments

> [!NOTE]
> Native built-in Active/Standby clustering (`aipbx-ha`) is not shipped yet; see the [Roadmap](roadmap.md#larger-proposals--research-notes) for the phased plan tracked under [issue #203](https://github.com/mahirgul/AiPBX/issues/203). In the meantime, AiPBX supports reliable failover using **Hypervisor HA** (recommended for most deployments) or a **Warm-Standby** server built on `aipbx-backup` and `aipbx-restore`.

## What to expect during failover

Asterisk keeps active SIP/RTP call media in memory on a single host. Regardless of whether you fail over at the hypervisor level or switch to a standby AiPBX server:
- **In-progress calls drop** at the moment the primary node goes down.
- **Phones and SIP trunks reconnect** within roughly **15–30 seconds** (or after their registration/DNS TTL) once the surviving instance takes over the IP address.

---

## Option 1 — Hypervisor HA (Recommended for On-Premises)

For most installations, running AiPBX inside a single VM or system container on an HA hypervisor cluster gives automatic recovery without split-brain risk or duplicate database replication:

- **Proxmox VE HA** with **ZFS storage replication** (`pvesr`) or **Ceph** shared storage.
- **VMware vSphere HA** or **XCP-ng / Hyper-V HA** with shared storage.
- **Incus / LXD cluster** using distributed storage (see [Incus or LXD container](incus-lxd.md)).

Because only one VM/container image runs at a time, you avoid concurrent SIP trunk registrations, duplicate cron/worker jobs, and database divergence while keeping all upgrades, backups, and diagnostics identical to a standard single-node install.

---

## Option 2 — Warm-Standby Server (Controlled Failover)

When you need standby redundancy across separate physical hosts or cloud regions without shared hypervisor storage, maintain a matching Warm-Standby node fed from AiPBX backups.

### 1. Prerequisites

- Install the **same (or newer) AiPBX release** on the standby host using the standard [installer](../INSTALL.md).
- Configure automated backups under **System → Backup & Restore** (`aipbx-backup`) to an off-server location (S3-compatible storage, SFTP, Explicit FTPS, NFS, or SSH rsync mirror) and keep your offline `age` recovery key (`AGE-SECRET-KEY-…` / `AGE-SECRET-KEY-PQ-1…`) if backup encryption is enabled.
- Use [S3-compatible File Storage](file-storage.md) when chat/voicemail/recording archives must persist across node loss.

### 2. Keep standby telephony and workers stopped

A standby server must **never** stay booted with active telephony or background workers while the primary is online — doing so causes dual SIP trunk `REGISTER` rejections, duplicate scheduled tasks/Auto Dialer calls, or DHCP conflicts. Disable and stop these units on the standby node until promotion:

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
| Recordings, faxes, and local voicemail audio files | No | Sync separately (S3 offload or periodic `rsync`) |
| Runtime Asterisk `AstDB` state (DND, call-forward toggles, spam list cache) | Partial (regenerated via `Apply` / blacklists) | Dynamic endpoint feature toggles live in runtime `AstDB` unless synced |
| VPN device enrolments (`/var/lib/aipbx-vpn/`) | Skipped on untrusted `--import` | Re-issue VPN client profiles or use `aipbx-backup` SSH mirror on trusted nodes |

### 4. Promoting the Standby Node

When the primary fails:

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
- Disconnect or fence its network interface first, or boot it isolated and stop `asterisk.service`, `aipbx-webhook-worker.service`, `aipbx-call-events.service`, `aipbx-agi.service`, and `aipbx-plugin-*.service`.
- Treat the surviving server as the authoritative source: create a fresh backup from the active server and import/restore it onto the repaired host before scheduling a planned cutover back.

---

## Planned Native Active/Standby Roadmap (`aipbx-ha`)

Future releases track native High Availability in two phases ([Roadmap](roadmap.md#larger-proposals--research-notes)):
- **Phase 1 — Managed Warm-Standby (`aipbx-ha`):** Automated MariaDB + config/key/plugin/AstDB state synchronization from primary to standby with a single-command controlled switchover (`aipbx-ha promote`) for both cloud and on-premises environments without split-brain risk.
- **Phase 2 — Optional L2 Auto-Failover:** Opt-in `keepalived` VRRP Virtual IP with mandatory `nopreempt` (so a recovered node never hijacks active trunks back automatically) and a **System → High Availability** status screen in the portal.
