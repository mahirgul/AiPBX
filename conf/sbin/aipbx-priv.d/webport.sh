#!/bin/bash
# Handler of `aipbx-priv web-port`: read by aipbx-priv itself (load webport), never run on its own.
# Installed by install.sh to /usr/local/lib/aipbx-priv as root:root 0644; the dispatcher refuses a file that is not
# root's or that anybody else may write. It uses the dispatcher's die() and match().

priv_webport() {
        # web-port apply PORT — the portal's own HTTPS port. 443 is the default and
        # needs no file: nginx's edge multiplexer (/etc/nginx/aipbx-stream.conf)
        # already sends HTTPS there. Any other port gets one extra stream listener
        # that hands the TLS connection to Apache's 127.0.0.1:8443 unchanged, so
        # 443 stays free for TURNS, SIP-TLS and the ALPN multiplexer.
        [ "${1:-}" = apply ] && [ $# -eq 2 ] || die "usage: web-port apply PORT"
        port="$2"
        match "$port" '^[0-9]{1,5}$'
        (( 10#$port >= 1 && 10#$port <= 65535 )) || die "port outside the allowed range"
        port=$((10#$port))
        case "$((10#$port))" in
            21|22|25|53|69|80|389|636|3306|5038|5060|5061|3478|5349|8088|8089|8443|15349) die "port belongs to another AiPBX service" ;;
        esac
        (( 10#$port >= 10000 && 10#$port <= 20000 )) && die "port belongs to the RTP media range"
        (( 10#$port >= 40000 && 10#$port <= 40049 )) && die "port belongs to the FTP passive range"

        # Only manage portal-port.conf; preserve sibling drop-ins such as
        # /etc/nginx/aipbx-stream.d/10-tls-preread.conf and /etc/apache2/aipbx/tls-policy.conf.
        dir=/etc/nginx/aipbx-stream.d
        file="$dir/portal-port.conf"
        [ ! -L "$file" ] || die "$file must not be a symlink"
        install -d -o root -g root -m 0755 "$dir" || die "cannot prepare $dir"
        work="$(mktemp)" busy="$(mktemp -d "$dir/.webport.XXXXXX")" || die "cannot stage the portal listener"
        trap 'rm -f "$work"; rm -rf "$busy"' EXIT

        remove_only=0
        if [ "$((10#$port))" = 443 ]; then
            remove_only=1
            [ -e "$file" ] || exit 0        # nothing to remove, nothing to reload
        else
            cat > "$work" << CONFIG
# Managed by aipbx-priv web-port (Network -> Reverse Proxy); do not edit.
# The portal's own HTTPS port. 443 stays with the edge multiplexer for TURNS,
# SIP-TLS and the ALPN routing.
server {
    listen ${port};
    listen [::]:${port};
    ssl_preread on;
    limit_conn aipbx_stream_conn 128;
    proxy_pass 127.0.0.1:8443;
    proxy_protocol on;
    proxy_timeout 3600s;
    proxy_connect_timeout 5s;
}
CONFIG
            chmod 0644 "$work" || die "cannot prepare the portal listener"
        fi

        if [ -f "$file" ]; then
            cp -p -- "$file" "$busy/previous" || die "cannot back up $file"
        fi
        restore_webport() {
            if [ -f "$busy/previous" ]; then
                mv -f -- "$busy/previous" "$file" || return 1
            else
                rm -f -- "$file" || return 1
            fi
        }

        if [ "$remove_only" = 1 ]; then
            rm -f -- "$file" || die "cannot remove $file"
        else
            install -m 0644 "$work" "$file" || die "cannot install $file"
        fi
        if ! nginx -t -q 2>/dev/null; then
            restore_webport || die "could not restore the previous portal listener"
            die "nginx refused the portal HTTPS port; previous configuration restored"
        fi
        if ! systemctl reload nginx; then
            restore_webport || die "could not restore the previous portal listener"
            systemctl reload nginx || die "nginx could not reload the restored portal listener"
            die "nginx did not reload the portal HTTPS port; previous configuration restored"
        fi
}
