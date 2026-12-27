# Backups, Disaster Recovery & Upgrade Rollback

AiPBX provides daily database/configuration backups and automatic recovery when an update fails:
- **Reproducible daily automated backups** (`aipbx-backup`)
- **Automated atomic rollback during upgrades** (`aipbx-update`)
- **Deterministic disaster recovery restoration procedures**

---

## 1. Automated AiPBX Backups (`aipbx-backup`)

AiPBX schedules backups daily at **02:30** in the server time zone by default. In **System → Backup & Restore → Schedule and retention**, set the time and select daily, weekly, monthly (days 1–28), or disabled. Manual and maintenance backups are always available.

### 1.1. Archive Structure & Contents

Each backup execution produces a timestamped directory under `/var/backups/aipbx-daily/`:

```
/var/backups/aipbx-daily/aipbx-YYYYmmdd-HHMM/
├── db.sql.gz      # Complete mysqldump with triggers, routines, events & hex-blobs
├── config.tgz     # System configuration, certificates, sounds, and cryptographic keys
└── version        # AiPBX release that created the backup
```

The configuration archive (`config.tgz`) includes the following AiPBX files and directories. Call recordings and the host operating system are outside this backup’s scope.
- `/etc/ai-pbx.env` (runtime credentials and deployment settings)
- `/etc/ai-pbx-migrator.env` (root-only migration credentials, when present)
- `/etc/asterisk/` (complete telephony dialplan, PJSIP, queues, voicemail configs)
- `/var/lib/asterisk/sounds/custom/` & `/var/lib/asterisk/moh/custom/` (uploaded custom prompts and music-on-hold)
- `/etc/letsencrypt/` & `/etc/ssl/aipbx/` (TLS certificates and private keys)
- `/var/lib/aipbx/settings.key` (the master key required to decrypt database secrets)
- `/var/lib/aipbx/plugins/` (custom or installed plugins)
- `/etc/aipbx/` (AI service tokens and localized models metadata)
- `/var/lib/aipbx-vpn/` (VPN settings and keys; generated runtime sockets are excluded)

> [!IMPORTANT]
> The encryption master key (`/var/lib/aipbx/settings.key`) is included in `config.tgz`. Restoring a database dump without this key makes encrypted passwords (SMTP, S3 buckets, trunk secrets) unreadable. Keep these backup archives secured with root-only permissions (`0700` / `umask 077`).

### 1.2. Configuration & Off-Site Replication

In **Schedule and retention**, enter the maximum backup age in days and optionally the maximum number of backups. A value of 0 for the count uses the age limit alone. Cleanup runs after a new regular backup and applies both limits. Automatic cleanup preserves `-before-restore` safety backups. Delete them from the portal once you have confirmed the restore.

The root-owned `/var/lib/aipbx-system/backup-policy.json` holds the portal settings and persists across upgrades. Until the new settings are saved, the previous portal retention value takes precedence, followed by `AIPBX_BACKUP_KEEP_DAYS` in `/etc/ai-pbx.env` and the default of 14 days. The local destination and optional SSH mirror remain in the env file:

```bash
# Destination directory on local disk (default: /var/backups/aipbx-daily)
AIPBX_BACKUP_DIR="/var/backups/aipbx-daily"

# Days to retain on disk before automatic pruning (default: 14)
AIPBX_BACKUP_KEEP_DAYS=14

# Optional: Off-site replication via SSH rsync (using root's SSH key)
AIPBX_BACKUP_COPY_TO="backup@nas.example.com:/srv/aipbx-backups"
```

For an unlabelled backup, `AIPBX_BACKUP_COPY_TO` mirrors the backup directory over SSH with
`rsync -a --delete` after successful completion. Labelled maintenance backups do not trigger this copy.
Use a dedicated remote directory: files removed by local retention are removed from that mirror too.

### 1.3. Health Check Monitoring

The backup page shows the latest scheduled or manual run. It reports whether the run completed and where a failure occurred. The local backup remains available when the SSH copy fails.

Health Checks shows the last scheduled local backup, the last manual or safety backup, the last off-server copy and the restic snapshot separately. The default daily check warns if the last scheduled backup is over 26 hours old. Manual backups and upgrade snapshots do not reset this check. A failed off-server copy or restic snapshot can raise its own alarm even when the local archive succeeded. Configure email recipients under **Health checks**. The backup page shows the result of the latest manual run. [Health Checks](health.md#checks)

---

### 1.4. Encrypting backup archives

Use **System → Backup & Restore → Encryption, remote storage and incremental backups**.
The page shows the host `age` version, post-quantum capability badge (`age >= 1.3.0` `-pq` flag vs `X25519` fallback on `age 1.2.1` or older), and active key scheme (**ML-KEM-768 + X25519** or **X25519**).

You can click **Generate Key** directly in the portal (which saves the key root-only via `aipbx-priv backup storage-keygen` and shows the secret key and public recipient once for offline vaulting) or generate one on a trusted machine:

```bash
umask 077
# With age >= 1.3.0 (post-quantum hybrid ML-KEM-768 + X25519):
age-keygen -pq -o aipbx-recovery.key
# Or classical X25519 (supported on all age releases):
age-keygen -o aipbx-recovery.key
```

Paste the `AGE-SECRET-KEY-PQ-1…` (requires `age >= 1.3.0`) or `AGE-SECRET-KEY-1…` line and enable **Encrypt archives with age**. Keep the key
offline. The saved key is root-only and is kept separately from the backups. See [Post-Quantum Cryptography & Configurable TLS](post-quantum-cryptography.md#4-post-quantum-remote-backup-encryption-age) for runtime validation and fallback details. Standard
scheduled and manually created archives are stored and downloaded as `.tar.gz.age`.
Local maintenance and rollback snapshots stay under root-only permissions for automatic
rollback. They are never published to the managed remote destination. With encryption
enabled, the legacy SSH mirror receives only new encrypted archive files and does
not mirror or prune the directory. Clean up any plaintext files already copied to the
legacy mirror separately.

For manual recovery on a machine with age installed:

```bash
age -d -i aipbx-recovery.key -o backup.tar.gz backup.tar.gz.age
sudo aipbx-restore --import backup.tar.gz
```

You can also upload a `.tar.gz.age` in the portal with its recovery key. The server
checks the archive before importing it. Keep old keys after rotating. To restore an
archive made with an old key, download the encrypted file and import it using that
old key.

### 1.5. Remote archives and recovery

Set a destination, save, then use **Test destination**. Give each PBX its own backup
folder or S3 prefix. **Create backup** uploads a fresh archive on demand. The target
keeps up to its configured number of archives. It removes older archives after the new
upload and its catalog are published. Transfer errors leave the local archive available.

- **S3-compatible** uses AWS or the HTTPS endpoint you specify. Enable path-style
  addressing where the provider requires it.
- **SFTP** requires the expected server host key in OpenSSH `known_hosts` format.
  Supply either a password or a private SSH key.
- **Explicit FTPS** verifies the server certificate using the operating system trust
  store. Plain **FTP** requires age encryption because it transports data and login
  credentials without TLS.
- **NFS** mounts the configured export for a single operation. The backup host needs
  read and write access to the export, including when root squashing is enabled.

A remote archive's SHA-256 catalog entry detects accidental corruption in transfer.
The age payload also authenticates the ciphertext before AiPBX uses its contents.
The catalog contains filenames, versions and hashes. All imports still pass the
existing archive validation and follow the regular restore confirmation workflow.

For recovery on a clean AiPBX install, set the remote destination and recovery key,
then use **List remote archives → Import**. Wait for the import to complete and restore
the new row from the local list. The equivalent root commands are:

```bash
sudo aipbx-backup-storage remote-list
sudo aipbx-restore --from-remote aipbx-20261202-0230.tar.gz.age
```

To configure a clean host before the portal is available, pass a root-readable JSON
file via standard input to `sudo aipbx-backup-storage configure`. For example, an S3
target takes the following fields. Substitute the endpoint, credentials and recovery
key on the clean host. Keep the configuration file root-readable only.

```json
{
  "type": "s3",
  "mode": "archive",
  "encrypted": true,
  "identity": "<AGE-SECRET-KEY-1...>",
  "endpoint": "https://storage.example.com",
  "region": "us-east-1",
  "bucket": "aipbx-backups",
  "path": "office-pbx",
  "user": "<access key>",
  "secret": "<secret key>",
  "remote_keep": "14",
  "path_style": true
}
```

### 1.6. Incremental snapshots and call recordings

Select **Incremental snapshot (restic)**, enter a recovery password of at least
12 characters, and store it offline. Each run keeps the standard local AiPBX archive
and updates the encrypted restic repository. The repository is
`/var/backups/aipbx-restic` in local-only mode or the `snapshots` folder on an S3, SFTP or NFS target. With FTP and FTPS, the
snapshot repository stays local and standard archives are copied remotely. Snapshot retention uses the local keep count if set, otherwise the local age
limit. Call recordings are included only if their checkbox is selected.

**List snapshots → Import** stages database and configuration from the snapshot in
the local list. For console recovery, use `aipbx-backup-storage snapshot-list` and
`aipbx-restore --from-snapshot SNAPSHOT_ID`. Restoring configuration leaves the live
recordings folder intact. Recover recordings separately to a new directory so you
can review the files before copying them back:

```bash
sudo aipbx-backup-storage extract-recordings SNAPSHOT_ID /root/recovered-aipbx-recordings
```

---

## 2. Updates and automatic rollback (`aipbx-update`)

![AiPBX update flow with backup, installation, health verification and automatic rollback](img/update-rollback.svg)

Update from **System → System Update** or on the server:

```
sudo aipbx-update                 # the latest release on the active channel (asks first)
sudo aipbx-update --channel next  # preview build from the nightly next branch
sudo aipbx-update --to v1.72.2    # a given release tag
sudo aipbx-update --check         # is a newer release/build out?
sudo aipbx-update --yes           # no question (automation); add one of the two below
sudo aipbx-update --wait-calls    # if Asterisk must restart: wait until the calls end
sudo aipbx-update --allow-calls   # if Asterisk must restart: end the calls
```

**Release channels.** By default AiPBX tracks **Stable** (`vX.Y.Z` release tags). To test upcoming features early — or pull nightly updates automatically — switch **Release channel** to **Nightly (`next` branch)** under **System → System Update** (also applies to **Scheduled Automatic Updates** and the signed `catalog-next` community plugin feed). See [Testing Preview Features (`next` / Nightly)](testing-next.md).

**Server reboots after OS updates.** When Debian/Ubuntu kernel or core library upgrades create `/var/run/reboot-required`, **System → System Update** displays a banner listing the triggering packages and a **Reboot Server** button (only enabled when a reboot is actually required and no update or backup is running). Administrators can also opt in to **Scheduled Automatic Reboot** under **System → System Update → Scheduled Automatic Updates** (*Once*, *Daily*, or *Weekly* at a chosen hour, off by default); scheduled reboots only fire when `/var/run/reboot-required` is present, never overlap with running updates or backups, and never force-drop active calls (*skip* or *wait up to 60 minutes*).

**Calls.** Asterisk restarts only when the release needs it (the release notes say so); otherwise it
is reloaded and calls stay up. When a restart is needed, you choose: wait for the calls to end or end
them. While it waits, the System Update page offers *End the calls now* and *Cancel the update*.
At a terminal `aipbx-update` asks; with `--yes` and neither option it stops instead.

**The steps:**

1. **Backup**: first a full backup with the daily backup tool, named `aipbx-YYYYmmdd-HHMM-before-update`.
   It is listed on the Backup & Restore page and can be restored from there like any other (it is
   kept as long as the daily backups). Then the database, `/etc/ai-pbx.env` and `/etc/asterisk` into
   `/var/backups/aipbx/` for the automatic rollback (the last few are kept). If either backup fails,
   nothing is changed. (The full backup is taken by updates from 1.76.0 on.)
2. **Check out** the release tag and run `install.sh --upgrade` (migrations, permissions, services;
   secrets are never made again).
3. **Check**: `mariadb`, `apache2`, `nginx`, `asterisk` and `aipbx-webhook-worker` must be running
   (checked twice, so a service that keeps crashing is caught), and the portal must answer `/login`
   with HTTP 200.
4. **Page test afterwards**: `web/bin/smoke.php` tests every page in the background (minutes on a
   one-CPU server). It decides nothing: if it finds a problem, the update stays and the System Update
   page says so; the details are in `/var/log/aipbx/update.log`.

**If step 2 or 3 fails**, the update rolls back by itself: the previous code, database and Asterisk
configuration come back, and the previous version keeps running.

**Files changed by hand** do not stop an update. They go into the backup and stay in place, unless
the new release changes the same file: then the new version is used and the log names the file.

Questions to Asterisk and restarts have a time limit, so a stuck service cannot hang the update, and
an update that died (in a reboot, for example) does not block the next one.

---

## 3. The Backup & Restore Page

**System → Backup & Restore** is for administrators only. It lists the backups, and from there you can:

- **Back up now.** The nightly backup runs as well.
- **Download** a backup as a `.tar.gz` file. It holds every password and secret key of the system, so keep it safe. The download is written to the audit log.
- **Upload** a backup from this or another AiPBX server. It is checked and added to the list; nothing is restored until you choose to.
- **Restore** everything, or the database only. You type the name of the backup and your password. On a system with SSO-only sign-in, only the name is asked.
- **Set how many days** backups are kept.

A restore:

1. Refuses a backup from a newer release than this system. Update first.
2. Stops if calls are in progress, unless you tick the box. With the box ticked, Asterisk is reloaded rather than restarted.
3. Makes a backup of the present state (`aipbx-…-before-restore`).
4. Replaces the database and, unless you chose database only, the configuration.
5. Runs `install.sh --upgrade` and regenerates Asterisk configuration. The normal restore path
   restarts Asterisk; `--allow-calls` uses a core reload in the restore helper instead.
6. Checks that the services run and the portal answers. If any step fails, it puts the state from step 3 back.

The portal may ask you to sign in again afterwards: the users are now those in the backup. A backup restored on another server brings the settings of the old server, including its portal address (`PORTAL_DOMAIN`), so check them afterwards.

**Uploaded backups are not trusted.** Only the files `aipbx-backup` writes are accepted. The database dump runs as the migration user, which has rights on this one database only; a dump asking for more stops the restore, and the safety backup goes back. Links out of their folder, device files, `#exec` in `/etc/asterisk`, and values in the environment file that could break into a generated configuration are refused. `asterisk.conf` is not taken from an uploaded backup, and the database dump cannot run client commands.

For uploaded backups, local `DB_USER` and `DB_PASS` are preserved, migration credentials are not
imported, and the host's `asterisk.conf` is retained. Uploaded VPN settings/keys are skipped so the
archive cannot enrol an unknown device; configure VPN devices again when recovering onto a new host.
The restored settings encryption key is owned by `www-data` with mode `0600`.

The page does not cover call recordings and faxes, which are not in the backup. From the command line: `sudo aipbx-restore NAME [--db-only] [--allow-calls]`. Progress is in `/var/log/aipbx/restore.log`.

---

## 4. Recover when the portal is unavailable

Install a clean AiPBX server at the same or a newer release than the backup. Use the normal
[installer](../INSTALL.md); then work in a root terminal with `umask 077` so backup copies remain private.
Do not extract an external `config.tgz` onto `/` or import its SQL as database root: that skips the
restore helper's archive validation, credential isolation and safety backup.

Copy an archive downloaded from **Backup & Restore** to the new host, then import it:

```bash
sudo aipbx-restore --import /tmp/aipbx-recovery.tar.gz
```

If your off-site copy is a backup directory instead, package that one directory first (it contains
`db.sql.gz`, `config.tgz` and normally `version`):

```bash
umask 077
tar -czf /tmp/aipbx-recovery.tar.gz -C /tmp \
  aipbx-20261031-0230/db.sql.gz \
  aipbx-20261031-0230/config.tgz \
  aipbx-20261031-0230/version
sudo aipbx-restore --import /tmp/aipbx-recovery.tar.gz
```

Package only those backup files, not unrelated notes, logs or upload markers.

Import validates the archive and prints its new local name, such as `aipbx-20261111-1800-upload`.
It does not restore anything yet. Use exactly the name printed on your server:

```bash
sudo aipbx-restore aipbx-20261111-1800-upload
sudo aipbx-selftest
```

The restore helper makes a safety backup, imports through the restricted migration account,
applies the installation and checks services. Review the portal address, certificates, network
settings and VPN enrolments before returning the recovered system to service. Historical call records
in the database return with the dump; call-recording audio and fax files need a separate backup.

For multi-host failover planning, standby service fencing, and hypervisor HA recommendations, see [High Availability & Standby Deployments](high-availability.md).
