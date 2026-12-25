#!/bin/bash
set -uo pipefail
# ==========================================================
# Stale Outgoing FAX PENDING Sweeper
# With Asterisk's call-file mechanism, if the target NEVER answers
# (all MaxRetries attempts are used up) the dialplan is never entered,
# process_outgoing_fax_result.sh is not triggered and fax_sent.status
# stays PENDING forever. This script finds such records and closes them
# as FAILED, so the fax_retention_days cleanup does not delete them
# silently and the user sees the real state.
# ==========================================================

LOGFILE="/var/log/fax_cleanup.log"
if ! { : >>"$LOGFILE"; } 2>/dev/null; then
    LOGFILE=/dev/null
fi
log() {
    echo "$(date '+%Y-%m-%d %H:%M:%S') [FAX-SWEEP] $*" >> "$LOGFILE"
}

# Root logs in to MariaDB over its socket (unix_socket); /root/.my.cnf is used
# when there is one. install.sh never wrote that file, so until 1.20.0 these
# queries failed silently and nothing was cleaned up or swept.
if [ -r /root/.my.cnf ]; then
    MYSQL_CMD=(mysql --defaults-extra-file=/root/.my.cnf -N -s asterisk)
else
    MYSQL_CMD=(mysql -N -s asterisk)
fi

# ---- Faxes that never got through the handshake --------------------------
# A fax session that has not moved a single page two minutes after it started
# will not: the two ends failed to agree and then wait for each other for many
# minutes, keeping the line busy (live system, 2026-10-22: seven minutes until
# it was hung up by hand). A normal fax completes its handshake in 15-20 s.
# Only sessions with 0 pages are ended; a fax that has sent or received a page
# is left alone however long it runs. Hanging up lets the dialplan record the
# fax as FAILED with Asterisk's reason, as for any other failure.
# This runs once a minute, so a stalled session ends 2-3 minutes after it began.
STALL_SECONDS=120
# Keep state in a root-owned directory (never www-data-owned /var/lib/aipbx) to
# prevent symlink-based arbitrary file truncation/overwrite by a compromised www-data.
if [ -d /var/lib/aipbx-system/private ] && [ ! -L /var/lib/aipbx-system/private ]; then
    STALL_DIR=/var/lib/aipbx-system/private
else
    STALL_DIR=/run
fi
STALL_STATE="${STALL_DIR}/aipbx-fax-stall.state"
ACTIVE_CHANS=""
if command -v asterisk >/dev/null 2>&1; then
    now=$(date +%s)
    new_state=""
    while IFS= read -r faxid; do
        [[ "$faxid" =~ ^[0-9]+$ ]] || continue
        details=$(asterisk -rx "fax show session $faxid" 2>/dev/null || true)
        chan=$(awk -F' : ' '/^channel /{print $2; exit}' <<<"$details")
        [[ "$chan" =~ ^[A-Za-z0-9/_.@+-]+$ ]] || continue
        ACTIVE_CHANS+="$chan"$'\n'
        pages=$(awk -F: '/^(Tx|Rx) Pages/{gsub(/ /, "", $2); s += $2} END {print s + 0}' <<<"$details")
        first=""
        if [ -f "$STALL_STATE" ] && [ ! -L "$STALL_STATE" ]; then
            first=$(awk -v k="$faxid" '$1 == k {print $2; exit}' "$STALL_STATE" 2>/dev/null || true)
        fi
        [[ "$first" =~ ^[0-9]+$ ]] || first="$now"
        new_state+="$faxid $first"$'\n'
        if [ "$pages" -eq 0 ] && [ $((now - first)) -ge $STALL_SECONDS ]; then
            asterisk -rx "channel request hangup $chan" >/dev/null 2>&1 || true
            log "FAX session $faxid on $chan: no page after $((now - first)) s, handshake failed; hung up"
        fi
    done < <(asterisk -rx "fax show sessions" 2>/dev/null | awk '$3 ~ /^[0-9]+$/ {print $3}')
    if [ ! -L "$STALL_STATE" ]; then
        tmp_state=$(umask 077 && mktemp "${STALL_DIR}/.aipbx-fax-stall.XXXXXX" 2>/dev/null || true)
        if [ -n "$tmp_state" ]; then
            printf '%s' "$new_state" > "$tmp_state" 2>/dev/null && chmod 0600 "$tmp_state" 2>/dev/null && mv -Tf "$tmp_state" "$STALL_STATE" 2>/dev/null || rm -f "$tmp_state"
        fi
    fi
fi

# Asterisk call-file worst-case duration: (MaxRetries+1) * (WaitTime + RetryTime)
# plus a 5-minute transmission buffer, floored at 15 minutes.
MAX_RETRIES=$("${MYSQL_CMD[@]}" -e "SELECT setting_value FROM sys_settings WHERE setting_key = 'fax_max_retries' LIMIT 1;" 2>/dev/null || true)
RETRY_TIME=$("${MYSQL_CMD[@]}" -e "SELECT setting_value FROM sys_settings WHERE setting_key = 'fax_retry_time' LIMIT 1;" 2>/dev/null || true)
WAIT_TIME=$("${MYSQL_CMD[@]}" -e "SELECT setting_value FROM sys_settings WHERE setting_key = 'fax_wait_time' LIMIT 1;" 2>/dev/null || true)
[[ "$MAX_RETRIES" =~ ^[0-9]+$ ]] || MAX_RETRIES=2
[[ "$RETRY_TIME" =~ ^[0-9]+$ ]] || RETRY_TIME=60
[[ "$WAIT_TIME" =~ ^[0-9]+$ ]] || WAIT_TIME=30
STALE_MINUTES=$(( ((10#$MAX_RETRIES + 1) * (10#$WAIT_TIME + 10#$RETRY_TIME) + 300 + 59) / 60 ))
[ "$STALE_MINUTES" -lt 15 ] && STALE_MINUTES=15

STALE_IDS=$("${MYSQL_CMD[@]}" -e "SELECT id FROM fax_sent WHERE status = 'PENDING' AND created_at < DATE_SUB(NOW(), INTERVAL $STALE_MINUTES MINUTE);" 2>/dev/null || true)

if [ -z "$STALE_IDS" ]; then
    exit 0
fi

CALL_SPOOL_DIR="${ASTERISK_CALL_SPOOL:-/var/spool/asterisk/outgoing}"

while IFS= read -r id; do
    [[ "$id" =~ ^[0-9]+$ ]] || continue
    # Skip if Asterisk still holds the call file for a retry.
    if [ -e "${CALL_SPOOL_DIR}/fax_${id}.call" ]; then
        continue
    fi
    # Skip if an active fax session is still transmitting this FAX_ID.
    in_flight=0
    if [ -n "$ACTIVE_CHANS" ] && command -v asterisk >/dev/null 2>&1; then
        while IFS= read -r chan; do
            [[ "$chan" =~ ^[A-Za-z0-9/_.@+-]+$ ]] || continue
            if asterisk -rx "core show channel $chan" 2>/dev/null | grep -qE "^[[:space:]]*FAX_ID=${id}$"; then
                in_flight=1
                break
            fi
        done <<< "$ACTIVE_CHANS"
    fi
    [ "$in_flight" -eq 1 ] && continue
    "${MYSQL_CMD[@]}" -e "UPDATE fax_sent SET status = 'FAILED', error_message = 'No answer, or the number could not be dialled (closed automatically)', completed_at = NOW() WHERE id = $id AND status = 'PENDING';" 2>/dev/null || true
    log "FAX #$id: PENDING -> FAILED (no answer for >${STALE_MINUTES} min, closed automatically)"
done <<< "$STALE_IDS"
