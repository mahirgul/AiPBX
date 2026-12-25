#!/bin/bash
# Handler of `aipbx-priv sip443`: read by aipbx-priv itself (load sip443), never run on its own.
# Installed by install.sh to /usr/local/lib/aipbx-priv as root:root 0644; the dispatcher refuses a file that is not
# root's or that anybody else may write. It uses the dispatcher's die(), match(), permanent_flag() and RE_* patterns.

priv_sip443() {
        # sip443 set < lines — "name HOST" or "addr ADDRESS[/PREFIX]" per line (none: SIP on 443
        # off). nginx on 443 sends a TLS connection naming HOST, or one without ALPN from ADDRESS,
        # to Asterisk's TLS transport instead of Apache or coturn (aipbx-stream.conf includes both
        # files). Phone regions in the portal give the lines; Apache's sandbox lets only this
        # folder under /etc/nginx be written.
        [ "${1:-}" = set ] && [ $# -eq 1 ] || die "usage: sip443 set < lines"
        sip443_dir=/etc/nginx/aipbx-sip443
        [ -d "$sip443_dir" ] && [ ! -L "$sip443_dir" ] || die "missing or unsafe SIP 443 directory"
        lock_file="$sip443_dir/.lock"
        [ ! -L "$lock_file" ] || die "refusing symlink lock file"
        exec 9>"$lock_file" || die "cannot open SIP 443 lock"
        chmod 0600 "$lock_file" 2>/dev/null || true
        flock -w 15 9 || die "SIP 443 update already in progress"

        names="$sip443_dir/names.conf" addrs="$sip443_dir/addresses.conf"
        [ ! -L "$names" ] && [ ! -L "$addrs" ] || die "refusing symlink SIP 443 list"
        tn="$(mktemp "$sip443_dir/.names.XXXXXX")" ta="$(mktemp "$sip443_dir/.addrs.XXXXXX")"
        backup="$(mktemp -d "$sip443_dir/.sip443.XXXXXX")" || { rm -f "$tn" "$ta"; die "cannot stage SIP 443 lists"; }
        trap 'rm -f "$tn" "$ta"; rm -rf "$backup"' EXIT
        echo "# Host names of phone regions with SIP on 443 (Provisioning → Regions; written by aipbx-priv)" > "$tn"
        echo "# Addresses of phone regions with SIP on 443 and no own name (Provisioning → Regions; written by aipbx-priv)" > "$ta"
        n=0
        while read -r kind value rest; do
            [ -n "$kind" ] || continue
            [ -z "$rest" ] && [ $((n += 1)) -le 1000 ] || die "invalid line or too many lines"
            case "$kind" in
                name)
                    # Require a multi-label DNS hostname (reject single-label Nginx map keywords like default/include/hostnames/volatile and empty labels).
                    [[ "$value" =~ ^[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?)+$ ]] \
                        && [ "${#value}" -le 253 ] || die "invalid name: $value"
                    printf '"%s" 1;\n' "$value" >> "$tn" ;;
                addr)
                    match "$value" "$RE_IP"
                    python3 -c '
import ipaddress, sys
net = ipaddress.ip_network(sys.argv[1], strict=False)
if net.prefixlen == 0:
    sys.exit(1)
' "$value" || die "invalid addr: $value"
                    printf '%s 1;\n' "$value" >> "$ta" ;;
                *) die "invalid line: $kind" ;;
            esac
        done
        chmod 0644 "$tn" "$ta"
        for f in "$names" "$addrs"; do
            if [ -f "$f" ]; then cp -p "$f" "$backup/${f##*/}" || die "cannot back up $f"; fi
        done
        restore_sip443() {
            local f
            for f in "$names" "$addrs"; do
                if [ -f "$backup/${f##*/}" ]; then
                    mv -f "$backup/${f##*/}" "$f" || return 1
                else
                    rm -f "$f" || return 1
                fi
            done
        }
        if ! mv -f "$tn" "$names" || ! mv -f "$ta" "$addrs" || ! nginx -t -q 2>/dev/null; then
            restore_sip443 || die "could not restore SIP 443 lists"
            die "could not install valid SIP 443 lists; restored previous files"
        fi
        if ! systemctl reload nginx; then
            restore_sip443 || die "could not restore SIP 443 lists"
            systemctl reload nginx || die "nginx could not reload the restored SIP 443 lists"
            die "nginx did not reload the new SIP 443 lists; restored previous files"
        fi
}
