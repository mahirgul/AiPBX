#!/bin/bash
set -uo pipefail
# ==========================================================
# Fax Retention & Spool Cleanup
# fax_retention_days: deletes archived fax records (DB + file)
# sys_spool_cleanup_days: deletes stray temporary files left
# under /var/spool/asterisk/fax/
# The settings are read dynamically from the sys_settings table.
# ==========================================================

LOGFILE="/var/log/fax_cleanup.log"
if ! { : >>"$LOGFILE"; } 2>/dev/null; then
    LOGFILE=/dev/null
fi
log() {
    echo "$(date '+%Y-%m-%d %H:%M:%S') [FAX-CLEANUP] $*" >> "$LOGFILE"
}

# Root logs in to MariaDB over its socket (unix_socket); /root/.my.cnf is used
# when there is one. install.sh never wrote that file, so until 1.20.0 these
# queries failed silently and nothing was cleaned up or swept.
if [ -r /root/.my.cnf ]; then
    MYSQL_CMD=(mysql --defaults-extra-file=/root/.my.cnf -N -s asterisk)
else
    MYSQL_CMD=(mysql -N -s asterisk)
fi

RETENTION_DAYS=$("${MYSQL_CMD[@]}" -e "SELECT setting_value FROM sys_settings WHERE setting_key = 'fax_retention_days' LIMIT 1;" 2>/dev/null || true)
if ! [[ "$RETENTION_DAYS" =~ ^[0-9]+$ ]]; then RETENTION_DAYS=60; fi

SPOOL_DAYS=$("${MYSQL_CMD[@]}" -e "SELECT setting_value FROM sys_settings WHERE setting_key = 'sys_spool_cleanup_days' LIMIT 1;" 2>/dev/null || true)
if ! [[ "$SPOOL_DAYS" =~ ^[0-9]+$ ]] || [ "$SPOOL_DAYS" -lt 1 ]; then SPOOL_DAYS=7; fi

log "=== Cleanup start: retention=${RETENTION_DAYS}d spool=${SPOOL_DAYS}d ==="

# 1. Archive retention (0 = unlimited, leave alone)
if [ "$RETENTION_DAYS" -gt 0 ]; then
    if CLEANUP_OUTPUT=$(/usr/local/bin/fax_to_bucket.php --prune "$((10#$RETENTION_DAYS))" 2>&1); then
        log "$CLEANUP_OUTPUT"
    else
        log "Archive cleanup incomplete (will retry): $CLEANUP_OUTPUT"
    fi
else
    log "Retention unlimited (0), archive cleanup skipped"
fi

# 2. Stray temporary files left in the spool (unarchived/uncleaned leftovers)
# The spool is group-writable for asterisk (www-data is in that group) and this runs as root:
# find itself deletes (-delete works relative to the directory it opened, -P never follows a
# link), so swapping a directory for a symlink between listing and deleting cannot point rm at
# files elsewhere. A directory that is itself a link (or under a symlinked fax root) is skipped.
SPOOL_REMOVED=0
if [ -d /var/spool/asterisk/fax ] && [ ! -L /var/spool/asterisk/fax ]; then
    for DIR in /var/spool/asterisk/fax /var/spool/asterisk/fax/incoming /var/spool/asterisk/fax/outgoing; do
        [ -d "$DIR" ] && [ ! -L "$DIR" ] || continue
        N=$(find -P "$DIR" -maxdepth 1 -type f \( -name '*.tif' -o -name '*.pdf' -o -name '*.call' \) -mtime "+${SPOOL_DAYS}" -print -delete 2>/dev/null | wc -l)
        SPOOL_REMOVED=$((SPOOL_REMOVED + N))
    done
fi
log "Spool cleanup: $SPOOL_REMOVED files removed (>${SPOOL_DAYS}d)"

log "=== Cleanup complete ==="
