#!/bin/bash
set -uo pipefail
# ==========================================================
# Incoming FAX Processor - Asterisk Native ReceiveFAX()
# Converts TIF to PDF, inserts into MySQL, sends email with
# PDF attachment via sendmail (Postfix relay to configured IP)
# 100% Dynamic Configuration from MySQL sys_settings
# ==========================================================

LOGFILE="/var/log/fax_incoming.log"
# An unwritable log must not cost the fax: every `2>>"$LOGFILE"` below would
# fail, and with it the database insert it is attached to.
if ! { : >>"$LOGFILE"; } 2>/dev/null; then
    LOGFILE=/dev/null
fi
log() {
    echo "$(date '+%Y-%m-%d %H:%M:%S') [FAX-RX] $*" | tee -a "$LOGFILE"
}

# Environment fallbacks — no static values in code (rule: AGENTS.md)
# Read KEY=value lines; the file is not sourced: values such as
# "SITE_NAME=AI PBX Portal" are not shell syntax ("PBX: command not found").
if [ -r /etc/ai-pbx.env ]; then
    while IFS= read -r line || [ -n "$line" ]; do
        [[ "$line" =~ ^([A-Z_][A-Z0-9_]*)=(.*)$ ]] && export "${BASH_REMATCH[1]}=${BASH_REMATCH[2]}"
    done < /etc/ai-pbx.env
fi

TIF_FILE="${1:-}"
# The values go into SQL and file paths below: the dialplan already filters
# them, and here too only the expected characters are kept (second line of defence).
EXTEN="$(printf '%s' "${2:-}" | tr -cd '0-9+')"
CALLERID="$(printf '%s' "${3:-}" | tr -cd '0-9+')"
# Allow empty $TIF_FILE to reach the failed-fax DB recorder below; reject unexpected non-empty paths.
if [ -n "$TIF_FILE" ] && ! [[ "$TIF_FILE" =~ ^/var/spool/asterisk/fax/[A-Za-z0-9_.+-]+\.tif$ ]]; then
    log "ERROR: unexpected TIF path rejected"
    exit 1
fi
PAGES="${4:-1}"
FAX_STATUS="${5:-SUCCESS}"
if [ "$FAX_STATUS" != "SUCCESS" ]; then
    FAX_STATUS="FAILED"
fi
# Asterisk's reason ("NO_FAX: ..."); the dialplan filters it, and so does this.
FAX_ERROR="$(printf '%s' "${6:-}" | tr -cd 'A-Za-z0-9_ .:/' | cut -c1-250)"
# The dialplan sends "<error>: <statusstr>": ": OK" for a fax that arrived and
# often the same word twice ("NO_FAX: NO_FAX") for one that did not.
FAX_ERROR="${FAX_ERROR#: }"
FAX_ERROR="${FAX_ERROR%: }"
[[ "$FAX_ERROR" =~ ^([^:]+):\ (.+)$ && "${BASH_REMATCH[1]}" == "${BASH_REMATCH[2]}" ]] && FAX_ERROR="${BASH_REMATCH[1]}"
[ "$FAX_STATUS" = "SUCCESS" ] && FAX_ERROR=""

log "=== New incoming FAX: DID=$EXTEN CALLERID=$CALLERID PAGES=$PAGES STATUS=$FAX_STATUS ERROR=${FAX_ERROR:-none} TIF=$TIF_FILE ==="

# The password goes in the environment, not on the command line: -p<password> was visible to everyone in `ps`.
export MYSQL_PWD="${DB_PASS:-}"
MYSQL_EXEC=(mysql "-h${DB_HOST:-localhost}" "-u${DB_USER:-}" "${DB_NAME:-asterisk}")
MYSQL_QUERY=("${MYSQL_EXEC[@]}" -N -s)

if ! [[ "$PAGES" =~ ^[0-9]+$ ]]; then
    PAGES=0
fi

# No file: the fax failed before a page arrived. This used to stop here with no
# trace, so a fax that never came through could not be seen anywhere (116 such
# calls on a live system in a month). It is recorded as FAILED with the reason,
# already marked read: most of these are people who dialled a fax number, and
# they must not show up as unread faxes.
if [ -z "$TIF_FILE" ] || [ ! -f "$TIF_FILE" ] || [ -L "$TIF_FILE" ]; then
    "${MYSQL_EXEC[@]}" <<EOF 2>>"$LOGFILE" || log "ERROR: could not save the failed fax in the database"
INSERT INTO fax_received (did_extension, caller_id, pages, tif_path, pdf_path, file_size, status, error_message, is_read, email_sent)
VALUES ('$EXTEN', '$CALLERID', $PAGES, '', '', 0, 'FAILED', '$FAX_ERROR', 1, 0);
EOF
    log "FAILED: no fax received (${FAX_ERROR:-no reason given}); recorded without a file"
    exit 0
fi

# 1. Convert TIF to PDF (never pass untrusted TIFF directly to Ghostscript's PostScript interpreter)
PDF_FILE="${TIF_FILE%.*}.pdf"
if [ -x /usr/bin/tiff2pdf ]; then
    /usr/bin/tiff2pdf -o "$PDF_FILE" -- "$TIF_FILE" 2>/dev/null || /usr/bin/tiff2pdf -o "$PDF_FILE" "$TIF_FILE" 2>/dev/null || true
fi

HAS_PDF=1
if [ ! -s "$PDF_FILE" ]; then
    log "ERROR: PDF conversion failed for $TIF_FILE; preserving TIFF archive"
    HAS_PDF=0
    rm -f "$PDF_FILE" 2>/dev/null || true
fi

if [ "$HAS_PDF" -eq 1 ]; then
    FILE_SIZE=$(stat -c %s "$PDF_FILE" 2>/dev/null || echo 0)
else
    FILE_SIZE=$(stat -c %s "$TIF_FILE" 2>/dev/null || echo 0)
fi
if ! [[ "$FILE_SIZE" =~ ^[0-9]+$ ]]; then
    FILE_SIZE=0
fi

# 2. Archive to web-accessible directory (/var/www/faxes/recvd/YYYY/)
YEAR=$(date +%Y)
ARCHIVE_DIR="/var/www/faxes/recvd/$YEAR"
mkdir -p "$ARCHIVE_DIR"
chmod 2775 "$ARCHIVE_DIR" 2>/dev/null || true   # group asterisk (the portal) must be able to write, too

ARCHIVE_TIF="$ARCHIVE_DIR/$(basename "$TIF_FILE")"
ARCHIVE_PDF=""

if ! cp -f -- "$TIF_FILE" "$ARCHIVE_TIF" 2>/dev/null || [ ! -s "$ARCHIVE_TIF" ]; then
    log "ERROR: failed to archive TIFF to $ARCHIVE_TIF; keeping spool file intact"
    rm -f "$ARCHIVE_TIF" 2>/dev/null || true
    exit 1
fi
chown asterisk:asterisk "$ARCHIVE_TIF" 2>/dev/null || true

if [ "$HAS_PDF" -eq 1 ]; then
    ARCHIVE_PDF="$ARCHIVE_DIR/$(basename "$PDF_FILE")"
    if cp -f -- "$PDF_FILE" "$ARCHIVE_PDF" 2>/dev/null && [ -s "$ARCHIVE_PDF" ]; then
        chown asterisk:asterisk "$ARCHIVE_PDF" 2>/dev/null || true
        log "Archived: $ARCHIVE_PDF"
    else
        log "WARNING: failed to archive PDF $ARCHIVE_PDF; keeping TIFF only"
        rm -f "$ARCHIVE_PDF" 2>/dev/null || true
        ARCHIVE_PDF=""
        HAS_PDF=0
    fi
else
    log "Archived TIFF only (PDF conversion failed): $ARCHIVE_TIF"
fi

# 3. Insert record into MySQL 'asterisk' database (use archived paths)
IS_READ=0
if [ "$FAX_STATUS" != "SUCCESS" ] && [ "$PAGES" -eq 0 ]; then
    IS_READ=1
fi
"${MYSQL_EXEC[@]}" <<EOF 2>>"$LOGFILE" || log "ERROR: could not save the fax in the database"
INSERT INTO fax_received (did_extension, caller_id, pages, tif_path, pdf_path, file_size, status, error_message, is_read, email_sent)
VALUES ('$EXTEN', '$CALLERID', $PAGES, '$ARCHIVE_TIF', '$ARCHIVE_PDF', $FILE_SIZE, '$FAX_STATUS', '$FAX_ERROR', $IS_READ, 0);
EOF

FAX_DB_ID=$("${MYSQL_QUERY[@]}" -e \
  "SELECT id FROM fax_received WHERE tif_path = '$ARCHIVE_TIF' ORDER BY id DESC LIMIT 1;" 2>/dev/null || true)

log "DB Record ID: #${FAX_DB_ID:-none}"

# 4. Fetch dynamic mail configuration from sys_settings
RX_ENABLED=$("${MYSQL_QUERY[@]}" -e \
  "SELECT setting_value FROM sys_settings WHERE setting_key = 'fax_email_rx_enabled' LIMIT 1;" 2>/dev/null || true)
if [ -z "$RX_ENABLED" ]; then RX_ENABLED="yes"; fi

ATTACH_PDF_ENABLED=$("${MYSQL_QUERY[@]}" -e \
  "SELECT setting_value FROM sys_settings WHERE setting_key = 'fax_email_rx_attach_pdf' LIMIT 1;" 2>/dev/null || true)
if [ -z "$ATTACH_PDF_ENABLED" ]; then ATTACH_PDF_ENABLED="yes"; fi

# The notification email and unit name follow a three-level priority:
# 1) sys_did_mappings.notification_email/department_name (exact DID match, entered explicitly by the admin)
# 2) sys_did_mappings.assigned_user_id -> sys_users (the fax user linked on the Fax Units page)
# 3) sys_users.extension equal to EXTEN (a fax user dialled by their own number)
NOTIFY_EMAIL=$("${MYSQL_QUERY[@]}" -e \
  "SELECT notification_email FROM sys_did_mappings WHERE did_extension = '$EXTEN' AND is_active = 1 AND notification_email != '' LIMIT 1;" 2>/dev/null || true)

DEPT_NAME=$("${MYSQL_QUERY[@]}" -e \
  "SELECT department_name FROM sys_did_mappings WHERE did_extension = '$EXTEN' AND is_active = 1 LIMIT 1;" 2>/dev/null || true)

if [ -z "$NOTIFY_EMAIL" ] || [ -z "$DEPT_NAME" ]; then
    ASSIGNED_ROW=$("${MYSQL_QUERY[@]}" -e \
      "SELECT u.email, u.full_name FROM sys_did_mappings m JOIN sys_users u ON u.id = m.assigned_user_id WHERE m.did_extension = '$EXTEN' AND m.is_active = 1 LIMIT 1;" 2>/dev/null || true)
    ASSIGNED_EMAIL=$(echo "$ASSIGNED_ROW" | cut -f1)
    ASSIGNED_NAME=$(echo "$ASSIGNED_ROW" | cut -f2)

    if [ -z "$NOTIFY_EMAIL" ] && [ -n "$ASSIGNED_EMAIL" ]; then NOTIFY_EMAIL="$ASSIGNED_EMAIL"; fi
    if [ -z "$DEPT_NAME" ] && [ -n "$ASSIGNED_NAME" ]; then DEPT_NAME="$ASSIGNED_NAME"; fi
fi

if [ -z "$NOTIFY_EMAIL" ] || [ -z "$DEPT_NAME" ]; then
    FALLBACK_ROW=$("${MYSQL_QUERY[@]}" -e \
      "SELECT email, full_name FROM sys_users WHERE extension = '$EXTEN' AND extension_type = 'fax' LIMIT 1;" 2>/dev/null || true)
    FALLBACK_EMAIL=$(echo "$FALLBACK_ROW" | cut -f1)
    FALLBACK_NAME=$(echo "$FALLBACK_ROW" | cut -f2)

    if [ -z "$NOTIFY_EMAIL" ] && [ -n "$FALLBACK_EMAIL" ]; then NOTIFY_EMAIL="$FALLBACK_EMAIL"; fi
    if [ -z "$DEPT_NAME" ] && [ -n "$FALLBACK_NAME" ]; then DEPT_NAME="$FALLBACK_NAME"; fi
fi

if [ -z "$DEPT_NAME" ]; then
    DEPT_NAME="$EXTEN"
fi

log "Department: $DEPT_NAME | Email: ${NOTIFY_EMAIL:-NONE} | RX_Enabled: $RX_ENABLED"

# 5. Send email notification if enabled
# Everyone on the number who wants it gets the e-mail, and the unit's own address if it has one. A
# number with users answers for them all; only a number without users falls back to the address above.
MEMBER_COUNT=$("${MYSQL_QUERY[@]}" -e \
  "SELECT COUNT(*) FROM pbx_fax_number_users f JOIN sys_did_mappings m ON m.id = f.did_mapping_id WHERE m.did_extension = '$EXTEN';" 2>/dev/null || true)
if [ "${MEMBER_COUNT:-0}" -gt 0 ] 2>/dev/null; then
    NOTIFY_EMAIL=$("${MYSQL_QUERY[@]}" -e \
      "SELECT GROUP_CONCAT(DISTINCT e) FROM (SELECT LOWER(TRIM(u.email)) AS e FROM pbx_fax_number_users f JOIN sys_did_mappings m ON m.id = f.did_mapping_id JOIN sys_users u ON u.id = f.user_id WHERE m.did_extension = '$EXTEN' AND u.is_active = 1 AND f.mail = 1 AND u.email <> '' UNION SELECT LOWER(TRIM(notification_email)) FROM sys_did_mappings WHERE did_extension = '$EXTEN' AND is_active = 1 AND notification_email <> '') x;" 2>/dev/null || true)
    [ "$NOTIFY_EMAIL" = "NULL" ] && NOTIFY_EMAIL=""
fi

if [ "$FAX_STATUS" != "SUCCESS" ]; then
    log "SKIP: Notification email skipped because incoming fax status is $FAX_STATUS (DID $EXTEN)"
elif [ "$RX_ENABLED" = "yes" ] && [ -n "$NOTIFY_EMAIL" ] && [[ "$NOTIFY_EMAIL" =~ @ ]]; then

    TIMESTAMP=$(date '+%d.%m.%Y %H:%M:%S')
    STAMP_FILE=$(date +%Y%m%d_%H%M%S)
    ATTACH_NAME="fax_${EXTEN}_${STAMP_FILE}.pdf"

    # PORTAL_DOMAIN: sys_settings pjsip_external_domain → the env fallback sourced above
    # (the query returns empty if the key is not in the DB; override the env value ONLY when filled, so the link does not break)
    _db_portal_domain=$("${MYSQL_QUERY[@]}" -e \
      "SELECT setting_value FROM sys_settings WHERE setting_key = 'pjsip_external_domain' LIMIT 1;" 2>/dev/null || true)
    if [ -n "$_db_portal_domain" ]; then
        PORTAL_DOMAIN="$_db_portal_domain"
    fi

    # The text is the "fax_received" e-mail template (Admin → E-Mail →
    # Templates), in the recipient's language, with the PDF attached when enabled.
    ATTACH_ARG=()
    if [ "$ATTACH_PDF_ENABLED" = "yes" ]; then
        if [ -n "$ARCHIVE_PDF" ] && [ -f "$ARCHIVE_PDF" ]; then
            ATTACH_ARG=("--attach=$ARCHIVE_PDF|$ATTACH_NAME|application/pdf")
        elif [ -f "$ARCHIVE_TIF" ]; then
            ATTACH_ARG=("--attach=$ARCHIVE_TIF|fax_${EXTEN}_${STAMP_FILE}.tif|image/tiff")
        fi
    fi
    # One mail per person: the template is in each recipient's own language (split safely without glob expansion).
    MAIL_STATUS=1
    IFS=',' read -ra EMAIL_LIST <<< "$NOTIFY_EMAIL"
    for ONE_EMAIL in "${EMAIL_LIST[@]}"; do
        ONE_EMAIL="${ONE_EMAIL#"${ONE_EMAIL%%[![:space:]]*}"}"
        ONE_EMAIL="${ONE_EMAIL%"${ONE_EMAIL##*[![:space:]]}"}"
        [ -z "$ONE_EMAIL" ] && continue
        if /usr/bin/php "$(dirname "$(readlink -f "$0")")/send_template_mail.php" fax_received "$ONE_EMAIL" --sender=fax \
            "${ATTACH_ARG[@]}" \
            "department=$DEPT_NAME" "did=$EXTEN" "caller=$CALLERID" "pages=$PAGES" "date=$TIMESTAMP" \
            "portal_link=https://${PORTAL_DOMAIN:-localhost}/fax-inbox" >>"$LOGFILE" 2>&1; then
            MAIL_STATUS=0
        fi
    done

    if [ $MAIL_STATUS -eq 0 ]; then
        [[ "$FAX_DB_ID" =~ ^[0-9]+$ ]] && "${MYSQL_QUERY[@]}" -e \
          "UPDATE fax_received SET email_sent = 1 WHERE id = $FAX_DB_ID;" 2>>"$LOGFILE" || true
        log "SUCCESS: Email sent to $NOTIFY_EMAIL (FAX #$FAX_DB_ID)"
    else
        log "ERROR: Email send failed (exit code: $MAIL_STATUS) to $NOTIFY_EMAIL"
    fi
else
    log "SKIP: Notification email disabled or no email configured for DID $EXTEN"
fi

# 6. Clean up original spool files only when archived TIFF is verified non-empty
if [ -s "$ARCHIVE_TIF" ] && [ "$TIF_FILE" != "$ARCHIVE_TIF" ]; then
    rm -f -- "$TIF_FILE" "${TIF_FILE%.*}.pdf" 2>/dev/null || true
    log "Cleaned up spool files"
fi

log "=== FAX processing complete: #$FAX_DB_ID (${ARCHIVE_PDF:-$ARCHIVE_TIF}) ==="
