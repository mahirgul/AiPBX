#!/usr/bin/env bash
# ============================================================================
# STEP 4: DIRECTORY STRUCTURE
# ============================================================================
step "4. Creating Directory Structure"

if [[ "$(realpath "$SCRIPT_DIR")" != "$(realpath "$INSTALL_DIR")" ]]; then
    mkdir -p "$INSTALL_DIR"
    rsync -a \
        --exclude='/.git' \
        --exclude='/.claude' \
        --exclude='/rapor' \
        --exclude='*.jks' \
        --exclude='keystore.properties' \
        "$SCRIPT_DIR"/ "$INSTALL_DIR"/
    rm -rf "$INSTALL_DIR/android" "$INSTALL_DIR/ios" "$INSTALL_DIR/asterisk-config" "$INSTALL_DIR/rapor" "$INSTALL_DIR/.claude" 2>/dev/null || true
    find "$INSTALL_DIR" \( -name '*.jks' -o -name 'keystore.properties' \) -delete 2>/dev/null || true
fi

rm -rf /var/www/html
ln -sf "$INSTALL_DIR/web" /var/www/html

# Symlink helper binaries and dialplan scripts to /usr/local/bin.
# web/bin must stay traversable (755, root-owned): Asterisk runs these scripts
# as the asterisk user through the symlinks (feature codes, web widget calls,
# fax processing).
# A root-only 750 bin/ silently broke *60/*72 because System(... &) logs nothing.
chmod 755 "$INSTALL_DIR/web/bin"
for script in queue_callback.php queue_record.php feature_code_action.php widget_claim.php ai_request.php ai_job_worker.php push_dispatcher.php process_incoming_fax.sh process_outgoing_fax_result.sh fax_cleanup.sh fax_pending_sweep.sh sync_queue_logs.php recordings_to_mp3.php aipbx_health.php voicemail_notify.php fax_to_bucket.php voicemail_to_bucket.php provision_tftp.php privacy_purge.php phonebook_extdb_sync.php reminder_worker.php task_dispatcher.php cdr_qa.php wakeup_dialplan.php directory_sync.php; do
    if [[ -f "$INSTALL_DIR/web/bin/$script" ]]; then
        ln -sf "$INSTALL_DIR/web/bin/$script" "/usr/local/bin/$script"
        chmod 755 "$INSTALL_DIR/web/bin/$script"
    fi
done

# AI PBX automated maintenance and queue sync crons (fenced standbys stage cron offline)
AIPBX_CRON_TARGET="/etc/cron.d/aipbx"
AIPBX_CRON_MODE=644
if [[ -f /var/lib/aipbx-system/ha-standby.fence ]]; then
    install -d -o root -g root -m 0700 /var/lib/aipbx-system /var/lib/aipbx-system/private
    rm -f /etc/cron.d/aipbx
    AIPBX_CRON_TARGET="/var/lib/aipbx-system/private/cron-aipbx.standby"
    AIPBX_CRON_MODE=600
fi
cat > "$AIPBX_CRON_TARGET" << 'CRON'
# AI PBX Automated Maintenance & Synchronization Crons
# Asterisk Queue Log to MariaDB DB Synchronization
* * * * * www-data /usr/local/bin/sync_queue_logs.php >/dev/null 2>&1

# Dispatch pending automatic queue callbacks
* * * * * asterisk /usr/local/bin/queue_callback.php dispatch >/dev/null

# Daily fax retention & spool cleanup (fax_retention_days)
15 3 * * * root /usr/local/bin/fax_cleanup.sh >/dev/null 2>&1

# Outgoing fax pending sweep (detect unanswered / stale spool files)
* * * * * root /usr/local/bin/fax_pending_sweep.sh >/dev/null 2>&1

# Call recordings: finished WAVs → mono 16 kbps MP3 (~8x smaller), into the S3 bucket when chosen
*/5 * * * * root /usr/local/bin/recordings_to_mp3.php >/dev/null 2>&1

# Faxes into the S3 bucket an hour after they finished (Admin -> File storage)
*/5 * * * * root /usr/local/bin/fax_to_bucket.php >/dev/null 2>&1

# Heard voicemail older than N days archived to the S3 bucket (Admin -> File storage)
17 * * * * root /usr/local/bin/voicemail_to_bucket.php >/dev/null 2>&1

# Phone files into the TFTP/FTP folder when switched on (PBX -> Phones -> settings)
*/5 * * * * www-data /usr/local/bin/provision_tftp.php >/dev/null 2>&1

# Daily check for a new AiPBX release (shown on the portal's System Update page)
37 4 * * * root /usr/local/sbin/aipbx-update --check >/dev/null 2>&1

# Scheduled automatic updates (opt-in; disabled by default, configurable in System Update)
* * * * * root /usr/local/sbin/aipbx-auto-update --scheduled >/dev/null 2>&1

# Database and configuration backup (default: daily at 02:30, configurable in the portal)
* * * * * root /usr/local/sbin/aipbx-backup --scheduled >/dev/null 2>&1

# Health checks: the checks that are due, alarm e-mails, daily summary (Admin -> Health checks)
* * * * * root /usr/local/bin/aipbx_health.php >/dev/null 2>&1

# Nightly KVKK / GDPR data retention auto-purge (Security -> GDPR & Data Privacy)
45 3 * * * root /usr/local/bin/privacy_purge.php >/dev/null 2>&1

# Nightly external DB -> Phonebook contact sync (Phonebook -> Import from External DB)
15 2 * * * root /usr/local/bin/phonebook_extdb_sync.php >/dev/null 2>&1

# AI Reminders & Wake-Up Calls dispatcher
* * * * * www-data sh -c 'umask 077; [ ! -L /var/lib/aipbx/sync-locks/aipbx-reminder-worker.lock ] && exec flock -n /var/lib/aipbx/sync-locks/aipbx-reminder-worker.lock /usr/local/bin/reminder_worker.php' >/dev/null 2>&1

# Automatic call quality review, when an administrator turned it on (AI -> Cloud services)
*/10 * * * * root /usr/local/bin/cdr_qa.php >/dev/null 2>&1

# AI job queue worker for pending/retried voicemail & call-analysis jobs
* * * * * www-data sh -c 'umask 077; [ ! -L /var/lib/aipbx/sync-locks/aipbx-ai-jobs.lock ] && exec flock -n /var/lib/aipbx/sync-locks/aipbx-ai-jobs.lock /usr/local/bin/ai_job_worker.php --drain' >/dev/null 2>&1

# Scheduled tasks (System -> Scheduled tasks; sandboxed, as aipbx-task), SIP debug
# switch-off and the night restart window (PBX settings)
* * * * * root /usr/local/bin/task_dispatcher.php >/dev/null 2>&1

# Desk phones found on the network (PBX -> Phones -> Discovered on the network):
# the engine looks, then the portal provisions what its settings allow. Both halves
# are in one script so the second can never run without the first.
*/5 * * * * www-data /usr/local/sbin/aipbx-phone-discovery >/dev/null 2>&1

# Directory user lifecycle sync (Integration -> Directory Sync)
*/5 * * * * root /usr/local/bin/directory_sync.php >/dev/null 2>&1
CRON
chmod "$AIPBX_CRON_MODE" "$AIPBX_CRON_TARGET"

# Scheduled tasks run as this user only (never root, never www-data), in a
# systemd sandbox where nothing but their own folder is writable.
id -u aipbx-task >/dev/null 2>&1 || useradd --system --no-create-home --home-dir /nonexistent \
    --shell /usr/sbin/nologin --user-group aipbx-task
# Root's own folder, not under /var/lib/aipbx: www-data owns that one and could swap
# what the root dispatcher works on. Task data of older versions moves along.
install -d -o root -g root -m 0755 /var/lib/aipbx-tasks
if [[ -d /var/lib/aipbx/tasks && ! -L /var/lib/aipbx/tasks ]]; then
    find /var/lib/aipbx/tasks -mindepth 1 -maxdepth 1 -type d -regex '.*/[0-9]+' -exec mv -n -t /var/lib/aipbx-tasks {} +
    find /var/lib/aipbx-tasks -mindepth 1 -type l -name '.run_*' -delete
    rm -rf --one-file-system /var/lib/aipbx/tasks
fi
chown -R -h aipbx-task:aipbx-task /var/lib/aipbx-tasks/* 2>/dev/null || true

mkdir -p /var/www/faxes
mkdir -p /var/spool/asterisk/fax/outgoing
mkdir -p /var/spool/asterisk/monitor
mkdir -p /var/lib/asterisk/sounds/custom
mkdir -p /var/lib/asterisk/sounds/tr
mkdir -p /var/lib/asterisk/moh
mkdir -p /var/lib/asterisk/moh/custom   # seed.sql's "custom" MOH class
# The "default" MOH class plays /var/lib/asterisk/moh, but Ubuntu installs its
# tracks (asterisk-moh-opsound-*) in /usr/share/asterisk/moh. An empty folder
# makes Asterisk drop the class ("No music on hold classes configured") and
# callers on hold or in a queue hear silence. Link the stock tracks in — only
# while the folder has no audio of its own, so an admin's music is never touched.
if ! find /var/lib/asterisk/moh -maxdepth 1 \( -type f -o -type l \) | grep -q .; then
    for track in /usr/share/asterisk/moh/*; do
        [[ -f "$track" ]] && ln -sf "$track" /var/lib/asterisk/moh/
    done
fi
mkdir -p /var/lib/aipbx/chat_files /var/lib/aipbx/tts
install -d -o root -g www-data -m 0750 /etc/aipbx
# Key that encrypts credentials stored in the database (SecretBox).
# Stored under root-owned /etc/aipbx (0750 root:www-data) as 0640 root:www-data so
# www-data can read it but can never unlink/replace it with a symlink. Migrates any
# legacy 32-byte key from /var/lib/aipbx/settings.key using O_NOFOLLOW descriptors.
python3 -I - <<'PY'
import grp, os, secrets, stat
www_gid = grp.getgrnam('www-data').gr_gid
etc_dfd = os.open('/etc/aipbx', os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
try:
    try:
        est = os.lstat('settings.key', dir_fd=etc_dfd)
        if stat.S_ISLNK(est.st_mode):
            os.unlink('settings.key', dir_fd=etc_dfd)
            est = None
    except FileNotFoundError:
        est = None
    need_create = est is None or not stat.S_ISREG(est.st_mode) or est.st_size != 32
    key_bytes = None
    if need_create:
        try:
            leg_dfd = os.open('/var/lib/aipbx', os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
            try:
                lfd = os.open('settings.key', os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=leg_dfd)
                try:
                    lst = os.fstat(lfd)
                    if stat.S_ISREG(lst.st_mode) and lst.st_nlink == 1 and lst.st_size == 32:
                        data = os.read(lfd, 33)
                        if len(data) == 32:
                            key_bytes = data
                finally:
                    os.close(lfd)
            except OSError:
                pass
            finally:
                os.close(leg_dfd)
        except OSError:
            pass
        if est is not None and not stat.S_ISREG(est.st_mode):
            os.unlink('settings.key', dir_fd=etc_dfd)
        tmp_name = f'.settings.key.{secrets.token_hex(6)}'
        fd = os.open(tmp_name, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600, dir_fd=etc_dfd)
        try:
            os.write(fd, key_bytes if key_bytes is not None else secrets.token_bytes(32))
            os.fsync(fd)
            os.fchown(fd, 0, www_gid)
            os.fchmod(fd, 0o640)
        finally:
            os.close(fd)
        os.replace(tmp_name, 'settings.key', src_dir_fd=etc_dfd, dst_dir_fd=etc_dfd)
    else:
        fd = os.open('settings.key', os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=etc_dfd)
        try:
            fst = os.fstat(fd)
            if stat.S_ISREG(fst.st_mode) and fst.st_nlink == 1:
                os.fchown(fd, 0, www_gid)
                os.fchmod(fd, 0o640)
        finally:
            os.close(fd)
    # Remove legacy /var/lib/aipbx/settings.key once /etc/aipbx/settings.key is verified in place.
    try:
        leg_dfd = os.open('/var/lib/aipbx', os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        try:
            os.unlink('settings.key', dir_fd=leg_dfd)
        except FileNotFoundError:
            pass
        finally:
            os.close(leg_dfd)
    except OSError:
        pass
finally:
    os.close(etc_dfd)
PY
mkdir -p /etc/asterisk/pbx
mkdir -p /etc/asterisk/keys
install -o root -g root -m 0755 "$INSTALL_DIR/conf/sbin/aipbx-system-state" /usr/local/sbin/aipbx-system-state
/usr/local/sbin/aipbx-system-state prepare || error "Could not prepare protected system state"

# Fixed root log paths must be secured before any privileged helper writes.
install -o root -g root -m 0755 "$INSTALL_DIR/conf/sbin/aipbx-log-init" /usr/local/sbin/aipbx-log-init
/usr/local/sbin/aipbx-log-init install || error "Could not prepare safe log paths"

chown -R www-data:www-data /var/lib/aipbx
chmod 1755 /var/lib/aipbx
# Configuration sync locks, shared by the portal (www-data), feature codes
# (asterisk) and root (asterisk_sync.php): group asterisk, no one else.
# Use O_NOFOLLOW + fchown/fchmod so symlinks inside sync-locks cannot hijack root.
install -d -o www-data -g asterisk -m 2770 /var/lib/aipbx/sync-locks
python3 -I - <<'PY'
import grp, os, stat
gid = grp.getgrnam('asterisk').gr_gid
dfd = os.open('/var/lib/aipbx/sync-locks', os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
try:
    for entry in os.scandir(dfd):
        if not entry.name.endswith('.lock'):
            continue
        try:
            fd = os.open(entry.name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=dfd)
        except OSError:
            continue
        try:
            st = os.fstat(fd)
            if stat.S_ISREG(st.st_mode) and st.st_nlink == 1:
                os.fchown(fd, -1, gid)
                os.fchmod(fd, 0o660)
        finally:
            os.close(fd)
finally:
    os.close(dfd)
PY
# Logo / favicon uploads (Appearance → Branding). The code checkout belongs to
# root, so without this folder the portal could not save an uploaded logo.
mkdir -p "$INSTALL_DIR/web/assets/images/brand"
chown www-data:www-data "$INSTALL_DIR/web/assets/images/brand"
# User profile photo uploads (My Phone → Appearance / Security).
mkdir -p "$INSTALL_DIR/web/assets/images/avatars"
chown www-data:www-data "$INSTALL_DIR/web/assets/images/avatars"
chmod 0755 "$INSTALL_DIR/web/assets/images/avatars"
# TWO processes write to the fax directories: Asterisk (user asterisk; incoming
# faxes, send results) and the portal (www-data, member of group asterisk;
# outgoing fax archive and the .call file). Previously /var/www/faxes belonged to
# www-data, /var/spool/asterisk/fax to root and the outgoing spool was
# asterisk:root 750: incoming TIFFs could never be written and outgoing .call
# files could not be dropped. setgid (2775): subdirectories inherit group asterisk.
mkdir -p /var/www/faxes/recvd /var/www/faxes/sent /var/spool/asterisk/outgoing
# Walk /var/www/faxes via pinned O_NOFOLLOW dir_fds so symlinks cannot be followed.
python3 -I - <<'PY'
import os, pwd, stat
pw = pwd.getpwnam('asterisk')
def fix_tree(dir_fd):
    os.fchown(dir_fd, pw.pw_uid, pw.pw_gid)
    os.fchmod(dir_fd, 0o2775)
    for entry in os.scandir(dir_fd):
        try:
            st = os.lstat(entry.name, dir_fd=dir_fd)
        except OSError:
            continue
        if stat.S_ISLNK(st.st_mode):
            continue
        if stat.S_ISDIR(st.st_mode):
            try:
                cfd = os.open(entry.name, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=dir_fd)
            except OSError:
                continue
            try:
                fix_tree(cfd)
            finally:
                os.close(cfd)
        elif stat.S_ISREG(st.st_mode):
            try:
                ffd = os.open(entry.name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=dir_fd)
            except OSError:
                continue
            try:
                fst = os.fstat(ffd)
                if stat.S_ISREG(fst.st_mode) and fst.st_nlink == 1:
                    os.fchown(ffd, pw.pw_uid, pw.pw_gid)
            finally:
                os.close(ffd)
root_fd = os.open('/var/www/faxes', os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
try:
    fix_tree(root_fd)
finally:
    os.close(root_fd)
PY
# /var/spool/asterisk: the Debian asterisk package resets EVERY directory here
# to "asterisk: 750" on each upgrade (postinst) but leaves directories with a
# dpkg-statoverride alone. The permissions the portal needs — reading call
# recordings (monitor) and voicemail, writing .call and outgoing fax files —
# are pinned here. (Previously /var/spool/asterisk was asterisk:root 750:
# recording playback and fax sending never worked for www-data.)
for spec in "0750 /var/spool/asterisk" "2750 /var/spool/asterisk/monitor" \
            "2770 /var/spool/asterisk/outgoing" "2775 /var/spool/asterisk/fax" \
            "2775 /var/spool/asterisk/fax/outgoing" \
            "2775 /var/lib/asterisk/sounds/custom" \
            "2775 /var/lib/asterisk/moh" "2775 /var/lib/asterisk/moh/custom"; do
    mode="${spec%% *}"; dir="${spec#* }"
    dpkg-statoverride --list "$dir" >/dev/null 2>&1 && dpkg-statoverride --remove "$dir" >/dev/null 2>&1
    dpkg-statoverride --update --add asterisk asterisk "$mode" "$dir"
done
# Ubuntu 26.04 confines Ghostscript with an AppArmor profile that reaches only
# HOME, /mnt, /media and /tmp: every outgoing fax failed at the PDF -> TIFF step
# ("Could not open the file"), and so did the TIFF -> PDF fallback for received
# faxes. The local include extends the packaged profile instead of replacing it.
if [ -f /etc/apparmor.d/gs ]; then
    mkdir -p /etc/apparmor.d/local
    cat > /etc/apparmor.d/local/gs <<'EOF'
# AiPBX: Ghostscript converts faxes here (PDF -> TIFF to send, TIFF -> PDF for
# received faxes). Written by install.sh; rewritten on every upgrade.
file rw /var/www/faxes/**,
file rw /var/spool/asterisk/fax/**,
EOF
    command -v apparmor_parser >/dev/null 2>&1 && { apparmor_parser -r /etc/apparmor.d/gs 2>/dev/null || true; }
fi
python3 - <<'PY' 2>/dev/null || true
import grp, os, stat
try:
    gid = grp.getgrnam("asterisk").gr_gid
except KeyError:
    raise SystemExit(0)
dir_flags = os.O_RDONLY | os.O_NOFOLLOW | os.O_DIRECTORY | getattr(os, "O_CLOEXEC", 0)
file_flags = os.O_RDONLY | os.O_NOFOLLOW | getattr(os, "O_CLOEXEC", 0)
def walk(fd, depth, dir_bits):
    st = os.fstat(fd)
    if not stat.S_ISDIR(st.st_mode):
        return
    if st.st_gid != gid:
        os.fchown(fd, -1, gid)
    want = stat.S_IMODE(st.st_mode) | dir_bits
    if stat.S_IMODE(st.st_mode) != want:
        os.fchmod(fd, want)
    if depth >= 6:
        return
    try:
        names = os.listdir(fd)
    except OSError:
        return
    for name in names:
        try:
            est = os.lstat(name, dir_fd=fd)
        except OSError:
            continue
        if stat.S_ISLNK(est.st_mode):
            continue
        if stat.S_ISDIR(est.st_mode):
            try:
                cfd = os.open(name, dir_flags, dir_fd=fd)
            except OSError:
                continue
            try:
                walk(cfd, depth + 1, dir_bits)
            finally:
                os.close(cfd)
        elif stat.S_ISREG(est.st_mode):
            try:
                ffd = os.open(name, file_flags, dir_fd=fd)
            except OSError:
                continue
            try:
                fst = os.fstat(ffd)
                if not stat.S_ISREG(fst.st_mode):
                    continue
                if fst.st_gid != gid:
                    os.fchown(ffd, -1, gid)
                fwant = stat.S_IMODE(fst.st_mode) | 0o040
                if stat.S_IMODE(fst.st_mode) != fwant:
                    os.fchmod(ffd, fwant)
            finally:
                os.close(ffd)
for root, dir_bits in (("/var/spool/asterisk/voicemail", 0o070), ("/var/spool/asterisk/monitor", 0o050)):
    try:
        rfd = os.open(root, dir_flags)
    except OSError:
        continue
    try:
        walk(rfd, 0, dir_bits)
    finally:
        os.close(rfd)
PY
# Root owns the directory; only this individual file is writable by the portal.
# Its ownership is restored on rotation too (aipbx-web Fail2ban jail).
cat > /etc/logrotate.d/aipbx << 'ROT'
/var/log/aipbx/backup.log /var/log/aipbx/restore.log /var/log/aipbx/update.log /var/log/aipbx/apt-upgrade.log /var/log/aipbx/auto-update.log /var/log/aipbx/ai-setup.log /var/log/aipbx/sound-packs.log /var/log/aipbx/ha.log {
    daily
    maxsize 10M
    missingok
    rotate 14
    compress
    delaycompress
    notifempty
    # Long-running scripts may hold stderr open. Keep that inode and its mode.
    copytruncate
}
/var/log/aipbx/web_login_failures.log {
    daily
    maxsize 10M
    missingok
    rotate 14
    compress
    delaycompress
    notifempty
    create 0640 www-data adm
}
ROT
# The fax scripts run as the asterisk user (System()) and write these files;
# they cannot create files in /var/log themselves, so nothing was ever logged.
# The logrotate "create" line keeps logrotate from recreating them as root.
for f in fax_incoming fax_outgoing; do
    touch "/var/log/$f.log"
    chown asterisk:adm "/var/log/$f.log"
    chmod 640 "/var/log/$f.log"
done
cat > /etc/logrotate.d/aipbx-fax << 'ROT'
/var/log/fax_incoming.log /var/log/fax_outgoing.log {
    su root syslog
    daily
    missingok
    rotate 30
    compress
    delaycompress
    notifempty
    create 0640 asterisk adm
}
ROT

cat > /etc/logrotate.d/asterisk << 'ROT'
/var/log/asterisk/*.log /var/log/asterisk/*_log {
    daily
    maxsize 50M
    missingok
    rotate 14
    compress
    delaycompress
    sharedscripts
    postrotate
        /usr/sbin/invoke-rc.d asterisk logger-reload > /dev/null 2>&1 || asterisk -rx "logger reload" > /dev/null 2>&1 || true
    endscript
}
ROT
chmod 755 "$(dirname "$INSTALL_DIR")" "$INSTALL_DIR"

ok "Directory structure created"
