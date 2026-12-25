#!/bin/bash
# Handler of `aipbx-priv f2b`: read by aipbx-priv itself (load f2b), never run on its own.
# Installed by install.sh to /usr/local/lib/aipbx-priv as root:root 0644; the dispatcher refuses a file that is not
# root's or that anybody else may write. It uses the dispatcher's die(), match(), permanent_flag() and RE_* patterns.

sync_sip_jail_ports() (
    local configured="$1" live ports target work port
    [[ "$configured" =~ ^([0-9]{1,5}(,[0-9]{1,5})*)?$ && ${#configured} -le 4096 ]] \
        || die "invalid SIP port list"
    while IFS= read -r port; do
        [[ -z "$port" ]] || (( 10#$port >= 1 && 10#$port <= 65535 )) \
            || die "SIP port outside the allowed range"
    done < <(tr ',' '\n' <<< "$configured")

    umask 077
    [[ ! -L /run/aipbx-f2b-sip-ports.lock ]] || die "unsafe lock path"
    exec 9>/run/aipbx-f2b-sip-ports.lock || exit 1
    chmod 0600 /run/aipbx-f2b-sip-ports.lock || exit 1
    flock -w 30 -x 9 || exit 1
    # A transport can stay bound to its old port until Asterisk restarts.
    # Keep protecting that listener while also adding the configured port.
    live=$(timeout 3 asterisk -rx 'pjsip show transports' 2>/dev/null | awk '
        $1 == "Transport:" && $3 ~ /^(udp|tcp|tls)$/ && $6 ~ /:[0-9]+$/ {
            sub(/^.*:/, "", $6)
            print $6
        }
    ') || true
    ports=$(printf '%s\n%s\n' "$configured" "$live" | tr ',' '\n' \
        | awk '/^[0-9]+$/ && $0 >= 1 && $0 <= 65535 { print $0 + 0 }' \
        | sort -nu | paste -sd, -) || exit 1

    [[ -d /etc/fail2ban/jail.d ]] || exit 0
    target=/etc/fail2ban/jail.d/za-ai-pbx-sip-ports.local
    work=$(mktemp -d /etc/fail2ban/jail.d/.aipbx-sip-ports.XXXXXX) || exit 1
    trap 'rm -rf -- "$work"' EXIT
    printf '[asterisk]\nport = %s\n' "${ports:-5060,5061}" > "$work/new" || exit 1
    chmod 0644 "$work/new" || exit 1
    cmp -s "$work/new" "$target" && exit 0
    if [[ -f "$target" ]]; then
        cp -p -- "$target" "$work/previous" || exit 1
    fi
    mv -T -- "$work/new" "$target" || exit 1
    # A fresh install creates the jail in the following security step.
    if [[ -f /etc/fail2ban/jail.d/asterisk.local ]] && systemctl is-active --quiet fail2ban; then
        if ! timeout 15 fail2ban-client reload --restart --if-exists asterisk; then
            if [[ -f "$work/previous" ]]; then
                mv -T -- "$work/previous" "$target" || exit 1
            else
                rm -f -- "$target" || exit 1
            fi
            timeout 15 fail2ban-client reload --restart --if-exists asterisk || true
            exit 1
        fi
    fi
)

sync_web_jail_ports() (
    local port ports target work
    port="$1"
    [[ "$port" =~ ^[0-9]{1,5}$ ]] || die "invalid web port"
    (( 10#$port >= 1 && 10#$port <= 65535 )) || die "web port outside the allowed range"
    port=$((10#$port))

    umask 077
    [[ ! -L /run/aipbx-f2b-web-ports.lock ]] || die "unsafe lock path"
    exec 9>/run/aipbx-f2b-web-ports.lock || exit 1
    chmod 0600 /run/aipbx-f2b-web-ports.lock || exit 1
    flock -w 30 -x 9 || exit 1

    # The base jail (13-security.sh) already protects 80 and 443; this override
    # adds the portal's own HTTPS port so a ban also cuts that listener.
    ports='http,https'
    [[ "$((10#$port))" = 443 ]] || ports="http,https,${port}"

    [[ -d /etc/fail2ban/jail.d ]] || exit 0
    target=/etc/fail2ban/jail.d/za-ai-pbx-web-ports.local
    work=$(mktemp -d /etc/fail2ban/jail.d/.aipbx-web-ports.XXXXXX) || exit 1
    trap 'rm -rf -- "$work"' EXIT
    printf '[aipbx-web]\nport = %s\n' "$ports" > "$work/new" || exit 1
    chmod 0644 "$work/new" || exit 1
    cmp -s "$work/new" "$target" && exit 0
    if [[ -f "$target" ]]; then
        cp -p -- "$target" "$work/previous" || exit 1
    fi
    mv -T -- "$work/new" "$target" || exit 1
    # A fresh install creates the jail in the security step.
    if [[ -f /etc/fail2ban/jail.d/aipbx-web.local ]] && systemctl is-active --quiet fail2ban; then
        if ! timeout 15 fail2ban-client reload --restart --if-exists aipbx-web; then
            if [[ -f "$work/previous" ]]; then
                mv -T -- "$work/previous" "$target" || exit 1
            else
                rm -f -- "$target" || exit 1
            fi
            timeout 15 fail2ban-client reload --restart --if-exists aipbx-web || true
            exit 1
        fi
    fi
)

priv_f2b() {
        sub="${1:-}"; [ $# -gt 0 ] && shift
        case "$sub" in
            sync-sip-ports)
                [ $# -eq 1 ] || die "usage: f2b sync-sip-ports PORTS"
                sync_sip_jail_ports "$1"
                ;;
            sync-web-ports)
                # f2b sync-web-ports PORT — the portal's own HTTPS port goes into
                # the aipbx-web jail, or 443 means only http,https.
                [ $# -eq 1 ] || die "usage: f2b sync-web-ports PORT"
                sync_web_jail_ports "$1"
                ;;
            overview)
                # f2b overview — everything the Fail2ban page shows: the jail list, then the
                # status, bantime, findtime and maxretry of every jail and the ignoreip of the
                # first one. Each reply follows a line "### COMMAND".
                # Every fail2ban-client start costs about 0.13 s, and the page used to run five
                # per jail. Here a single interactive session answers all the per-jail commands:
                # it prints "fail2ban> " before reading each command, so the Nth prompt starts the
                # reply to the Nth command. The commands are built here from the jail list, never
                # taken from the caller.
                [ $# -eq 0 ] || die "usage: f2b overview"
                list="$(timeout 15 fail2ban-client status)" || exit 1
                echo "### status"
                printf '%s\n' "$list"
                cmds=()
                first=""
                while IFS= read -r jail; do
                    [ -n "$jail" ] || continue
                    match "$jail" "$RE_JAIL"
                    [ -n "$first" ] || first="$jail"
                    cmds+=("status $jail" "get $jail bantime" "get $jail findtime" "get $jail maxretry")
                done < <(sed -n 's/^.*Jail list:[[:space:]]*//p' <<< "$list" | tr ',' '\n' | tr -d '[:blank:]')
                [ -n "$first" ] || exit 0
                cmds+=("get $first ignoreip")
                printf '%s\n' "${cmds[@]}" exit | timeout 15 fail2ban-client -i 2>/dev/null \
                    | awk -v cmds="$(printf '%s\037' "${cmds[@]}")" '
                        BEGIN { n = split(cmds, c, "\037") - 1; k = 0 }
                        {
                            # A command that printed nothing leaves two prompts on one line.
                            prompt = 0
                            while (index($0, "fail2ban> ") == 1) {
                                k++
                                if (k > n) exit
                                print "### " c[k]
                                $0 = substr($0, 11)
                                prompt = 1
                            }
                            if (k >= 1 && !(prompt && $0 == "")) print
                        }
                    '
                ;;
            status)
                # f2b status [JAIL]
                [ $# -le 1 ] || die "usage: f2b status [JAIL]"
                [ $# -eq 1 ] && match "$1" "$RE_JAIL"
                exec fail2ban-client status "$@"
                ;;
            get)
                # f2b get JAIL bantime|findtime|maxretry|ignoreip
                [ $# -eq 2 ] || die "usage: f2b get JAIL KEY"
                match "$1" "$RE_JAIL"
                case "$2" in bantime|findtime|maxretry|ignoreip) ;; *) die "key not allowed: $2" ;; esac
                exec fail2ban-client get "$1" "$2"
                ;;
            set)
                # f2b set JAIL bantime|findtime|maxretry N
                # f2b set JAIL unbanip|addignoreip|delignoreip IP
                [ $# -eq 3 ] || die "usage: f2b set JAIL KEY VALUE"
                match "$1" "$RE_JAIL"
                case "$2" in
                    bantime|findtime|maxretry)       match "$3" "$RE_INT" ;;
                    unbanip|addignoreip|delignoreip) match "$3" "$RE_IP" ;;
                    *) die "key not allowed: $2" ;;
                esac
                exec fail2ban-client set "$1" "$2" "$3"
                ;;
            install-override)
                # Validates persistent settings received on stdin from the panel and
                # installs it into jail.d. jail.d must stay root-owned: a jail file
                # can define commands to run, so a web-writable one meant root.
                [ $# -eq 0 ] || die "usage: f2b install-override"
                tmp="$(mktemp)" || exit 1
                trap 'rm -f "$tmp"' EXIT
                # Capture stdin once; validate and install this private snapshot.
                dd of="$tmp" iflag=fullblock bs=65536 count=1 status=none \
                    || die "staged file could not be read"
                [ "$(stat -c %s "$tmp")" -lt 65536 ] || die "staged file too large"
                [ -s "$tmp" ] || die "empty override input"
                n=0
                while IFS= read -r line || [ -n "$line" ]; do
                    n=$((n + 1))
                    [[ "$line" =~ ^$ ]] && continue
                    [[ "$line" =~ ^#[^[:cntrl:]]*$ ]] && continue
                    [[ "$line" =~ ^\[(DEFAULT|[A-Za-z0-9_-]{1,64})\]$ ]] && continue
                    [[ "$line" =~ ^ignoreip\ =\ [0-9A-Fa-f:./\ ]{1,4000}$ ]] && continue
                    [[ "$line" =~ ^(bantime|findtime|maxretry)\ =\ [0-9]{1,9}$ ]] && continue
                    # Only the line number is reported, never its content.
                    die "line not allowed in staged file: $n"
                done < "$tmp"
                # zz-: fail2ban reads jail.d in name order and this must win.
                install -o root -g root -m 0644 "$tmp" /etc/fail2ban/jail.d/zz-ai-pbx.local
                rm -f /etc/fail2ban/jail.d/99-ai-pbx.local
                ;;
            *) die "unknown f2b command: $sub" ;;
        esac
}
