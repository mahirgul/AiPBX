#!/bin/bash
# Handler of `aipbx-priv ha`: read by aipbx-priv itself (load ha), never run on its own.
# Installed by install.sh to /usr/local/lib/aipbx-priv as root:root 0644; the dispatcher refuses a file that is not
# root's or that anybody else may write. It uses the dispatcher's die(), match() and RE_* patterns.

priv_ha() {
    local HA_BIN=/usr/local/sbin/aipbx-ha
    [ -x "$HA_BIN" ] || die "aipbx-ha not found"

    local RE_HA_IPV4='^((25[0-5]|2[0-4][0-9]|1[0-9][0-9]|[1-9]?[0-9])\.){3}(25[0-5]|2[0-4][0-9]|1[0-9][0-9]|[1-9]?[0-9])$'
    local sub="${1:-}"
    [ $# -gt 0 ] && shift || die "usage: ha <status|check|ensure-key|scan-host|init-primary|init-standby|sync|promote|demote|disable|vip-configure|vip-disable|install-keepalived|watchdog-configure|watchdog-disable>"

    ha_run_sync() {
        if command -v systemd-run >/dev/null 2>&1 && [ -d /run/systemd/system ]; then
            exec systemd-run --pipe --wait --service-type=exec -q --setenv=HOME=/root \
                --description="AiPBX HA: $sub" "$HA_BIN" "$@"
        else
            exec "$HA_BIN" "$@"
        fi
    }

    ha_check_idle() {
        local u
        for u in aipbx-ha-sync.service aipbx-ha-promote.service aipbx-ha-demote.service aipbx-ha-install-keepalived.service; do
            if systemctl is-active --quiet "$u" 2>/dev/null; then
                die "an HA operation is already running"
            fi
        done
        if [[ -e /run/aipbx-ha.lock ]] && ! flock -n /run/aipbx-ha.lock true 2>/dev/null; then
            die "an HA operation is already running"
        fi
    }

    case "$sub" in
        status)
            [ $# -eq 0 ] || die "usage: ha status"
            ha_run_sync status --json
            ;;
        check)
            [ $# -eq 0 ] || die "usage: ha check"
            ha_run_sync check --json
            ;;
        ensure-key)
            [ $# -eq 0 ] || die "usage: ha ensure-key"
            ha_run_sync ensure-key --json
            ;;
        scan-host)
            [ $# -eq 0 ] || die "usage: ha scan-host"
            ha_run_sync scan-host --stdin-json
            ;;
        init-primary)
            [ $# -eq 0 ] || die "usage: ha init-primary"
            ha_run_sync init-primary --stdin-json
            ;;
        init-standby)
            [ $# -eq 0 ] || die "usage: ha init-standby"
            ha_run_sync init-standby --stdin-json
            ;;
        vip-configure)
            [ $# -eq 0 ] || die "usage: ha vip-configure"
            ha_run_sync vip-configure --stdin-json
            ;;
        vip-disable)
            [ $# -eq 0 ] || die "usage: ha vip-disable"
            ha_run_sync vip-disable
            ;;
        install-keepalived)
            [ $# -eq 0 ] || die "usage: ha install-keepalived"
            ha_check_idle
            local upu
            for upu in aipbx-update.service aipbx-apt-upgrade.service aipbx-auto-update.service; do
                if systemctl is-active --quiet "$upu" 2>/dev/null; then
                    die "an update is already running"
                fi
            done
            if ! flock -n /run/aipbx-update.lock true 2>/dev/null \
               || ! flock -n /run/aipbx-auto-update.lock true 2>/dev/null; then
                die "an update is already running"
            fi
            systemctl reset-failed aipbx-ha-install-keepalived.service >/dev/null 2>&1 || true
            exec systemd-run --quiet --collect --unit=aipbx-ha-install-keepalived \
                --setenv=HOME=/root --setenv=DEBIAN_FRONTEND=noninteractive \
                --description="AiPBX HA install keepalived" \
                "$HA_BIN" install-keepalived
            ;;
        watchdog-configure)
            [ $# -eq 0 ] || die "usage: ha watchdog-configure"
            ha_run_sync watchdog-configure --stdin-json
            ;;
        watchdog-disable)
            [ $# -eq 0 ] || die "usage: ha watchdog-disable"
            ha_run_sync watchdog-disable
            ;;
        disable)
            [ $# -eq 0 ] || die "usage: ha disable"
            ha_run_sync disable --yes
            ;;
        sync)
            [ $# -eq 0 ] || die "usage: ha sync"
            ha_check_idle
            systemctl reset-failed aipbx-ha-sync.service >/dev/null 2>&1 || true
            exec systemd-run --quiet --collect --unit=aipbx-ha-sync \
                --setenv=HOME=/root --description="AiPBX HA sync" \
                "$HA_BIN" sync --force
            ;;
        promote)
            local extra=() seen_force=0 seen_switchover=0 seen_readdress=0 old_ip new_ip
            while [ $# -gt 0 ]; do
                case "$1" in
                    --force)
                        [ "$seen_force" -eq 0 ] || die "duplicate --force"
                        seen_force=1
                        extra+=(--force)
                        shift
                        ;;
                    --switchover)
                        [ "$seen_switchover" -eq 0 ] || die "duplicate --switchover"
                        seen_switchover=1
                        extra+=(--switchover)
                        shift
                        ;;
                    --readdress)
                        [ "$seen_readdress" -eq 0 ] || die "duplicate --readdress"
                        [ $# -ge 3 ] || die "usage: ha promote [--force|--switchover] [--readdress OLD NEW]"
                        old_ip="$2"
                        new_ip="$3"
                        match "$old_ip" "$RE_HA_IPV4"
                        match "$new_ip" "$RE_HA_IPV4"
                        [ "$old_ip" != "$new_ip" ] || die "readdress IPs must differ"
                        seen_readdress=1
                        extra+=(--readdress "$old_ip" "$new_ip")
                        shift 3
                        ;;
                    *)
                        die "unexpected argument: $1"
                        ;;
                esac
            done
            if [ "$seen_force" -eq 1 ] && [ "$seen_switchover" -eq 1 ]; then
                die "--force and --switchover cannot be combined"
            fi
            ha_check_idle
            systemctl reset-failed aipbx-ha-promote.service >/dev/null 2>&1 || true
            exec systemd-run --quiet --collect --unit=aipbx-ha-promote \
                --setenv=HOME=/root --description="AiPBX HA promote" \
                "$HA_BIN" promote --yes "${extra[@]}"
            ;;
        demote)
            [ $# -eq 0 ] || die "usage: ha demote"
            ha_check_idle
            systemctl reset-failed aipbx-ha-demote.service >/dev/null 2>&1 || true
            exec systemd-run --quiet --collect --unit=aipbx-ha-demote \
                --setenv=HOME=/root --description="AiPBX HA demote" \
                "$HA_BIN" demote --yes
            ;;
        *)
            die "unknown ha command: $sub"
            ;;
    esac
}
