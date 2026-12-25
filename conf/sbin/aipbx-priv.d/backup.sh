#!/bin/bash
# Handler of `aipbx-priv backup`: read by aipbx-priv itself (load backup), never run on its own.
# Installed by install.sh to /usr/local/lib/aipbx-priv as root:root 0644; the dispatcher refuses a file that is not
# root's or that anybody else may write. It uses the dispatcher's die(), match(), permanent_flag() and RE_* patterns.

priv_backup() {
        # Backup page. Backups hold every secret of the system, so only root reads them.
        RE_BACKUP='^aipbx-[0-9]{8}-[0-9]{4}(-[a-z-]{1,20})?$'
        BACKUP_DIR="$(sed -n 's/^AIPBX_BACKUP_DIR=//p' /etc/ai-pbx.env 2>/dev/null | tail -n 1 | tr -d "\"'")"
        BACKUP_DIR="${BACKUP_DIR:-/var/backups/aipbx-daily}"
        sub="${1:-}"; [ $# -gt 0 ] && shift
        local storage=/usr/local/sbin/aipbx-backup-storage
        case "$sub" in
            list)
                # One line per backup: name, bytes, epoch, version, uploaded (0/1)
                [ $# -eq 0 ] || die "usage: backup list"
                for d in "$BACKUP_DIR"/aipbx-*/; do
                    [[ -f "$d/db.sql.gz" || -f "$d/backup.age" ]] || continue
                    n="$(basename "$d")"; [[ "$n" =~ $RE_BACKUP ]] || continue
                    printf '%s\t%s\t%s\t%s\t%s\t%s\n' "$n" "$(du -sb "$d" | cut -f1)" "$(stat -c %Y "$d")" \
                        "$(cat "$d/version" 2>/dev/null)" "$([ -f "$d/uploaded" ] && echo 1 || echo 0)" \
                        "$([ -f "$d/backup.age" ] && echo 1 || echo 0)"
                done
                ;;
            create)
                [ $# -eq 0 ] || die "usage: backup create"
                systemctl is-active --quiet aipbx-backup-now.service && die "a backup is already running"
                systemctl reset-failed aipbx-backup-now.service >/dev/null 2>&1 || true
                exec systemd-run --quiet --collect --unit=aipbx-backup-now \
                    --description="AiPBX backup" /usr/local/sbin/aipbx-backup
                ;;
            creating)
                [ $# -eq 0 ] || die "usage: backup creating"
                if systemctl is-active --quiet aipbx-backup-now.service \
                    || ! priv_lock_check /run/aipbx-backup.lock; then
                    echo yes
                else
                    echo no
                fi
                ;;
            delete)
                [ $# -eq 1 ] || die "usage: backup delete NAME"
                match "$1" "$RE_BACKUP"
                (
                    umask 077
                    [ ! -L /run/aipbx-restore.lock ] && [ ! -L /run/aipbx-backup.lock ] || die "unsafe lock path"
                    exec 8>/run/aipbx-restore.lock || exit 1
                    exec 9>/run/aipbx-backup.lock || exit 1
                    chmod 0600 /run/aipbx-restore.lock /run/aipbx-backup.lock || exit 1
                    flock -n 8 || die "backup or restore is running"
                    flock -n 9 || die "backup or restore is running"
                    [ ! -L "$BACKUP_DIR/$1" ] || die "no such backup"
                    [ -d "$BACKUP_DIR/$1" ] || die "no such backup"
                    rm -rf -- "${BACKUP_DIR:?}/$1"
                ) || exit $?
                ;;
            fetch)
                # The archive to stdout (Download).
                [ $# -eq 1 ] || die "usage: backup fetch NAME"
                match "$1" "$RE_BACKUP"
                [ ! -L /run/aipbx-restore.lock ] && [ ! -L /run/aipbx-backup.lock ] || die "unsafe lock path"
                exec 8>/run/aipbx-restore.lock || exit 1
                exec 9>/run/aipbx-backup.lock || exit 1
                flock -s -n 8 || die "backup or restore is running"
                flock -s -n 9 || die "backup or restore is running"
                [ ! -L "$BACKUP_DIR/$1" ] || die "no such backup"
                if [[ -f "$BACKUP_DIR/$1/backup.age" ]]; then
                    [ ! -L "$BACKUP_DIR/$1/backup.age" ] || die "no such backup"
                    exec cat -- "$BACKUP_DIR/$1/backup.age"
                fi
                [ -f "$BACKUP_DIR/$1/db.sql.gz" ] || die "no such backup"
                exec tar czf - -C "$BACKUP_DIR" --exclude=uploaded -- "$1"
                ;;
            import)
                # An upload the portal collected in its own folder. The name is not a
                # path, and aipbx-restore refuses a link.
                [ $# -eq 1 ] || die "usage: backup import FILE"
                match "$1" '^[0-9a-f]{32}\.part$'
                exec /usr/local/sbin/aipbx-restore --import "/var/lib/aipbx/backup-upload/$1"
                ;;
            restore)
                # backup restore NAME TOKENHASH [--db-only] [--allow-calls]. Its own unit:
                # Apache restarts during a restore.
                [ $# -ge 2 ] || die "usage: backup restore NAME TOKENHASH [--db-only] [--allow-calls]"
                match "$1" "$RE_BACKUP"; name="$1"
                match "$2" '^[0-9a-f]{64}$'; hash="$2"
                shift 2
                extra=()
                for a in "$@"; do
                    case "$a" in --db-only|--allow-calls) extra+=("$a") ;; *) die "unexpected argument: $a" ;; esac
                done
                systemctl is-active --quiet aipbx-restore.service && die "a restore is already running"
                systemctl is-active --quiet aipbx-backup-now.service && die "a backup is already running"
                systemctl is-active --quiet aipbx-update.service && die "an update is running"
                systemctl is-active --quiet aipbx-auto-update.service && die "an update is running"
                systemctl reset-failed aipbx-restore.service >/dev/null 2>&1 || true
                exec systemd-run --quiet --collect --unit=aipbx-restore \
                    --setenv=HOME=/root --description="AiPBX restore" \
                    /usr/local/sbin/aipbx-restore "$name" --token-hash "$hash" "${extra[@]}"
                ;;
            keep)
                [ $# -eq 1 ] || die "usage: backup keep DAYS"
                match "$1" '^[1-9][0-9]{0,2}$'
                exec /usr/local/sbin/aipbx-system-state keep "$1"
                ;;
            policy)
                [ $# -eq 7 ] || die "usage: backup policy FREQUENCY HOUR MINUTE WEEKDAY MONTHDAY DAYS COUNT"
                exec /usr/local/sbin/aipbx-system-state backup-policy "$@"
                ;;
            storage-settings|storage-configure|storage-test|remote-list|snapshot-list)
                [ $# -eq 0 ] || die "unexpected backup storage arguments"
                exec "$storage" "${sub#storage-}"
                ;;
            storage-keygen)
                [ $# -le 1 ] || die "usage: backup storage-keygen [pq|x25519]"
                if [ $# -eq 1 ]; then
                    match "$1" '^(pq|x25519)$'
                fi
                exec "$storage" keygen "$@"
                ;;
            remote-pull|snapshot-pull)
                [ $# -eq 1 ] || die "expected a backup or snapshot name"
                if [[ "$sub" == remote-pull ]]; then
                    match "$1" "${RE_BACKUP%$}\.tar\.gz(\.age)?$"
                else
                    match "$1" '^[0-9a-f]{64}$'
                fi
                (
                    umask 077
                    [ ! -L /run/aipbx-backup-pull.lock ] || die "unsafe lock path"
                    exec 6>/run/aipbx-backup-pull.lock || exit 1
                    chmod 0600 /run/aipbx-backup-pull.lock || exit 1
                    flock -n 6 || die "another archive is being imported"
                    systemctl is-active --quiet aipbx-backup-pull.service && die "another archive is being imported"
                    "$storage" pull-status running || exit 1
                    if ! systemd-run --quiet --collect --unit=aipbx-backup-pull "$storage" pull-job "$sub" "$1"; then
                        "$storage" pull-status failed
                        exit 1
                    fi
                ) || exit $?
                ;;
            *) die "unknown backup command: $sub" ;;
        esac
}
