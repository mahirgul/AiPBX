# shellcheck shell=bash
# aipbx-priv handler: update
# System Update page: version check, manual updates, OS package upgrade, and scheduled policy.
# Updates run in background systemd units (Apache may restart), sharing
# /run/aipbx-update.lock and /run/aipbx-auto-update.lock so manual and
# scheduled maintenance never overlap.

priv_update_check_idle() {
    if systemctl is-active --quiet aipbx-update.service \
       || systemctl is-active --quiet aipbx-apt-upgrade.service \
       || systemctl is-active --quiet aipbx-auto-update.service; then
        die "an update is already running"
    fi
    if ! priv_lock_check /run/aipbx-update.lock \
       || ! priv_lock_check /run/aipbx-auto-update.lock; then
        die "an update is already running"
    fi
}

priv_update() {
    local sub="${1:-}" extra=""
    [ $# -gt 0 ] && shift
    case "$sub" in
        check)
            [ $# -eq 0 ] || die "usage: update check"
            exec /usr/local/sbin/aipbx-update --check
            ;;
        start)
            # update start [--allow-calls|--wait-calls]
            [ $# -le 1 ] || die "usage: update start [--allow-calls|--wait-calls]"
            case "${1:-}" in
                '') ;;
                --allow-calls) extra="--allow-calls" ;;
                --wait-calls) extra="--wait-calls" ;;
                *) die "unexpected argument: $1" ;;
            esac
            priv_update_check_idle
            systemctl reset-failed aipbx-update.service >/dev/null 2>&1 || true
            exec systemd-run --quiet --collect --unit=aipbx-update \
                --setenv=HOME=/root \
                --description="AiPBX update" /usr/local/sbin/aipbx-update --yes $extra
            ;;
        end-calls|cancel)
            # While an update waits for calls: end them after all, or give up.
            [ $# -eq 0 ] || die "usage: update $sub"
            # Also for an update started at the terminal, which is not that unit.
            grep -q '"waiting_calls":[1-9]' /var/lib/aipbx-system/update-status.json 2>/dev/null || die "no update is waiting for calls"
            if [ "$sub" = end-calls ]; then touch /run/aipbx-update-end-calls; else touch /run/aipbx-update-cancel; fi
            ;;
        apt-upgrade)
            [ $# -eq 0 ] || die "usage: update apt-upgrade"
            priv_update_check_idle
            systemctl reset-failed aipbx-apt-upgrade.service >/dev/null 2>&1 || true
            exec systemd-run --quiet --collect --unit=aipbx-apt-upgrade \
                --setenv=HOME=/root \
                --setenv=DEBIAN_FRONTEND=noninteractive \
                --description="AiPBX OS package upgrade" \
                /bin/bash -c '
                    set -o pipefail
                    /usr/local/sbin/aipbx-log-init apt-upgrade || exit 1
                    /usr/local/sbin/aipbx-system-state prepare || exit 1
                    LOG=/var/log/aipbx/apt-upgrade.log
                    ST=/var/lib/aipbx-system/apt-upgrade-status.json
                    write_st() {
                        local tmpf
                        tmpf="$(mktemp /var/lib/aipbx-system/.apt-upgrade-status.XXXXXX)"
                        python3 -c '\''import json,sys; print(json.dumps({"state":sys.argv[1],"step":sys.argv[2],"updated_at":sys.argv[3]}))'\'' "$1" "$2" "$(date -Iseconds)" > "$tmpf"
                        chmod 644 "$tmpf"
                        [[ -L "$ST" ]] && rm -f "$ST"
                        mv -f "$tmpf" "$ST"
                    }
                    (umask 077; [ ! -L /run/aipbx-update.lock ] && : >> /run/aipbx-update.lock && chmod 0600 /run/aipbx-update.lock) || exit 1
                    exec 9>/run/aipbx-update.lock
                    if ! flock -n 9; then
                        write_st failed "another update is already running"
                        exit 1
                    fi
                    : > "$LOG"
                    write_st running "apt-get update"
                    if ! apt-get update >> "$LOG" 2>&1; then
                        write_st failed "apt-get update failed"
                        exit 1
                    fi
                    write_st running "apt-get upgrade"
                    if ! apt-get -y -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" upgrade >> "$LOG" 2>&1; then
                        write_st failed "apt-get upgrade failed"
                        exit 1
                    fi
                    if [ -x /usr/local/sbin/aipbx-codec-reconcile ]; then
                        write_st running "Reconciling Asterisk codecs"
                        /usr/local/sbin/aipbx-codec-reconcile >> "$LOG" 2>&1 || true
                    fi
                    write_st done "OS packages up to date"
                '
            ;;
        policy)
            [ $# -eq 10 ] || die "usage: update policy FREQ HOUR MIN WDAY MDAY OS AIPBX PLUGINS CALLS RELOAD"
            match "$1" '^(disabled|daily|weekly|monthly)$'
            match "$2" '^[0-9]{1,2}$'
            match "$3" '^[0-9]{1,2}$'
            match "$4" '^[0-6]$'
            match "$5" '^[0-9]{1,2}$'
            match "$6" '^[01]$'
            match "$7" '^[01]$'
            match "$8" '^[01]$'
            match "$9" '^(skip|wait)$'
            match "${10}" '^[01]$'
            exec /usr/local/sbin/aipbx-system-state update-policy "$@"
            ;;
        channel)
            [ $# -eq 1 ] || die "usage: update channel stable|next"
            match "$1" '^(stable|next)$'
            priv_update_check_idle
            exec /usr/local/sbin/aipbx-system-state update-channel "$1"
            ;;
        reboot-policy)
            [ $# -eq 5 ] || die "usage: update reboot-policy MODE HOUR MIN WDAY CALLS"
            match "$1" '^(disabled|once|daily|weekly)$'
            match "$2" '^[0-9]{1,2}$'
            match "$3" '^[0-9]{1,2}$'
            match "$4" '^[0-6]$'
            match "$5" '^(skip|wait)$'
            exec /usr/local/sbin/aipbx-system-state reboot-policy "$@"
            ;;
        reboot)
            [ $# -eq 0 ] || die "usage: update reboot"
            [ -f /var/run/reboot-required ] && [ ! -L /var/run/reboot-required ] || die "server reboot is not currently required"
            priv_update_check_idle
            if systemctl is-active --quiet aipbx-backup.service || ! priv_lock_check /run/aipbx-backup.lock; then
                die "a backup is currently running"
            fi
            if systemctl is-active --quiet aipbx-reboot.service || systemctl is-active --quiet aipbx-reboot.timer; then
                die "a server reboot is already scheduled"
            fi
            /usr/local/sbin/aipbx-system-state reboot-status rebooting "Server reboot initiated" manual
            systemctl reset-failed aipbx-reboot.service >/dev/null 2>&1 || true
            exec systemd-run --quiet --collect --on-active=3 --unit=aipbx-reboot \
                --description="AiPBX server reboot" \
                /bin/bash -c '
                    if command -v asterisk >/dev/null 2>&1 && systemctl is-active --quiet asterisk; then
                        timeout 15 asterisk -rx "channel request hangup all" >/dev/null 2>&1 || true
                        sleep 2
                    fi
                    sync
                    exec systemctl reboot
                '
            ;;
        auto-run)
            [ $# -eq 0 ] || die "usage: update auto-run"
            priv_update_check_idle
            systemctl reset-failed aipbx-auto-update.service >/dev/null 2>&1 || true
            exec systemd-run --quiet --collect --unit=aipbx-auto-update \
                --setenv=HOME=/root \
                --setenv=DEBIAN_FRONTEND=noninteractive \
                --description="AiPBX scheduled update" \
                /usr/local/sbin/aipbx-auto-update --run-now
            ;;
        *) die "unknown update command: $sub" ;;
    esac
}
