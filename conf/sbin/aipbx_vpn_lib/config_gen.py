"""WireGuard, OpenVPN, and Yealink configuration rendering for aipbx-vpn."""

import io
import ipaddress
import tarfile
import time

from profiles import (
    OVPN_FLAGS,
    OVPN_INLINE,
    OVPN_INT,
    OVPN_PROTOS,
    OVPN_TOKEN,
    RE_CIPHERS,
    RE_INT,
    RE_PEM_BLOCK,
    RE_WG_KEY,
    RE_X509,
    Refused,
    valid_host,
    valid_peer_cn,
    valid_port,
    valid_v4_net,
)

SERVER_IF = 'aipbxs0'

# Yealink phones load OpenVPN as a .tar with vpn.cnf and a keys/ folder (Network ->
# Advanced -> VPN, or openvpn.url in their provisioning file) and read the files from
# /config/openvpn/keys. Their client is older: data-ciphers is skipped when it does
# not know it and the cipher is then agreed by NCP (OpenVPN 2.4 and later).
YEALINK_KEYS = '/config/openvpn/keys/'


def _format_endpoint(host, port):
    clean_host = valid_host(str(host))
    clean_port = valid_port(port)
    return f'[{clean_host}]:{clean_port}' if ':' in clean_host else f'{clean_host}:{clean_port}'


def server_address(net):
    return ipaddress.IPv4Network(net).network_address + 1


def tunnel_iface(t):
    raw_id = t.get('id')
    if isinstance(raw_id, bool) or not isinstance(raw_id, int) or not 1 <= raw_id <= 99999:
        raise Refused('Invalid tunnel ID.')
    return f'aipbxc{raw_id}'


def wg_conf_server(state, wg_server_keys_fn):
    server = state['server']
    port = valid_port(server['port'])
    lines = ['[Interface]', f'PrivateKey = {wg_server_keys_fn()[0]}', f'ListenPort = {port}']
    for p in server['peers']['wg']:
        pub = str(p.get('public', ''))
        psk = str(p.get('psk', ''))
        if not RE_WG_KEY.fullmatch(pub) or not RE_WG_KEY.fullmatch(psk):
            raise Refused('Invalid WireGuard peer key in state.')
        ip = str(ipaddress.IPv4Address(str(p.get('ip', ''))))
        lines += ['', '[Peer]', f'PublicKey = {pub}', f'PresharedKey = {psk}', f'AllowedIPs = {ip}/32']
    return '\n'.join(lines) + '\n'


def ovpn_conf_server(state, priv_fn):
    server = state['server']
    net = ipaddress.IPv4Network(server['net'])
    proto = 'tcp-server' if server['proto'] == 'tcp' else 'udp'
    lines = [
        '# Written by aipbx-vpn. Do not edit: the next start replaces it.',
        f'dev {SERVER_IF}', 'dev-type tun', 'topology subnet',
        f'server {net.network_address} {net.netmask}',
        f'port {int(server["port"])}', f'proto {proto}',
        f'ca {priv_fn("ovpn", "ca.crt")}', f'cert {priv_fn("ovpn", "server.crt")}', f'key {priv_fn("ovpn", "server.key")}',
        'dh none', f'tls-crypt {priv_fn("ovpn", "tls-crypt.key")}', 'tls-version-min 1.2',
        'data-ciphers AES-256-GCM:AES-128-GCM:CHACHA20-POLY1305',
        # Only a device with a ccd file gets in, so removing the file shuts it out.
        f'client-config-dir {priv_fn("ovpn", "ccd")}', 'ccd-exclusive', 'verify-client-cert require',
        # Kernel offload refuses every device where its netlink calls are not allowed (containers).
        'disable-dco',
        'keepalive 10 60', 'persist-key', 'persist-tun', 'script-security 1',
        f'status {priv_fn("run", "server.status")} 15', 'status-version 2', 'verb 3', 'mute 10',
        f'management {priv_fn("run", "server.mgmt")} unix',
    ]
    if proto == 'udp':
        lines.append('explicit-exit-notify 1')
    return '\n'.join(lines) + '\n'


def ovpn_profile_peer(state, peer, priv_fn, read_file_fn):
    server = state['server']
    cn = valid_peer_cn(peer.get('cn', ''))
    proto = 'tcp-client' if server['proto'] == 'tcp' else 'udp'
    body = [
        '# AiPBX VPN profile: ' + peer['name'],
        'client', 'dev tun', f'proto {proto}', f'remote {valid_host(server["endpoint"])} {valid_port(server["port"])}',
        'nobind', 'persist-key', 'persist-tun', 'remote-cert-tls server', 'verb 3',
        'data-ciphers AES-256-GCM:AES-128-GCM:CHACHA20-POLY1305', 'tls-version-min 1.2',
    ]
    for tag, path in (('ca', 'ca.crt'), ('cert', cn + '.crt'), ('key', cn + '.key'), ('tls-crypt', 'tls-crypt.key')):
        body += [f'<{tag}>', read_file_fn(priv_fn('ovpn', path)).strip(), f'</{tag}>']
    return '\n'.join(body) + '\n'


def yealink_vpn_cnf(state, peer):
    server = state['server']
    proto = 'tcp-client' if server['proto'] == 'tcp' else 'udp'
    return '\n'.join([
        '# AiPBX VPN profile for a Yealink phone: ' + peer['name'],
        'client', 'dev tun', f'proto {proto}', f'remote {server["endpoint"]} {int(server["port"])}',
        'resolv-retry infinite', 'nobind', 'persist-key', 'persist-tun', 'remote-cert-tls server', 'verb 3',
        'ignore-unknown-option data-ciphers', 'data-ciphers AES-256-GCM:AES-128-GCM:CHACHA20-POLY1305',
        'tls-version-min 1.2',
        f'ca {YEALINK_KEYS}ca.crt', f'cert {YEALINK_KEYS}client.crt', f'key {YEALINK_KEYS}client.key',
        f'tls-crypt {YEALINK_KEYS}ta.key',
    ]) + '\n'


def yealink_tar_peer(state, peer, priv_fn, read_file_fn):
    """The phone's .tar: ./vpn.cnf and ./keys/ (Yealink wants exactly these names)."""
    cn = valid_peer_cn(peer.get('cn', ''))
    now = int(time.time())
    files = [('./vpn.cnf', yealink_vpn_cnf(state, peer))]
    for name, path in (('ca.crt', 'ca.crt'), ('client.crt', cn + '.crt'),
                       ('client.key', cn + '.key'), ('ta.key', 'tls-crypt.key')):
        files.append(('./keys/' + name, read_file_fn(priv_fn('ovpn', path)).strip() + '\n'))
    buf = io.BytesIO()
    with tarfile.open(fileobj=buf, mode='w', format=tarfile.USTAR_FORMAT) as tar:
        info = tarfile.TarInfo('./keys')
        info.type, info.mode, info.mtime = tarfile.DIRTYPE, 0o755, now
        tar.addfile(info)
        for name, text in files:
            data = text.encode()
            info = tarfile.TarInfo(name)
            info.size, info.mode, info.mtime = len(data), 0o600, now
            tar.addfile(info, io.BytesIO(data))
    return buf.getvalue()


def wg_profile_peer(state, peer, priv_fn, read_file_fn, wg_server_keys_fn):
    server = state['server']
    return '\n'.join([
        '# AiPBX VPN profile: ' + peer['name'],
        '[Interface]', f'PrivateKey = {read_file_fn(priv_fn("wg", "peer-" + str(peer["id"]) + ".key")).strip()}',
        f'Address = {peer["ip"]}/32', '',
        '[Peer]', f'PublicKey = {wg_server_keys_fn()[1]}', f'PresharedKey = {peer["psk"]}',
        f'Endpoint = {_format_endpoint(server["endpoint"], server["port"])}',
        f'AllowedIPs = {server_address(server["net"])}/32', 'PersistentKeepalive = 25', '',
    ])


def wg_conf_tunnel(t):
    p = t['profile']
    priv_key = str(p.get('private', ''))
    if not RE_WG_KEY.fullmatch(priv_key):
        raise Refused('Invalid WireGuard PrivateKey in tunnel profile.')
    lines = ['[Interface]', f'PrivateKey = {priv_key}']
    if p.get('listen') is not None and p.get('listen') != '':
        if isinstance(p['listen'], bool):
            raise Refused('Invalid WireGuard ListenPort in tunnel profile.')
        lines.append(f'ListenPort = {valid_port(p["listen"])}')
    peers = p.get('peers')
    if not isinstance(peers, list) or not peers:
        raise Refused('WireGuard tunnel profile has no peers.')
    for peer in peers:
        if not isinstance(peer, dict):
            raise Refused('Invalid peer entry in WireGuard tunnel profile.')
        pub = str(peer.get('public', ''))
        if not RE_WG_KEY.fullmatch(pub):
            raise Refused('Invalid WireGuard peer PublicKey in tunnel profile.')
        lines += ['', '[Peer]', f'PublicKey = {pub}']
        if peer.get('psk'):
            psk = str(peer['psk'])
            if not RE_WG_KEY.fullmatch(psk):
                raise Refused('Invalid WireGuard PresharedKey in tunnel profile.')
            lines.append(f'PresharedKey = {psk}')
        if peer.get('host'):
            lines.append(f'Endpoint = {_format_endpoint(peer["host"], peer.get("port"))}')
        allowed = peer.get('allowed') or []
        if not isinstance(allowed, list):
            raise Refused('Invalid AllowedIPs in WireGuard tunnel profile.')
        if allowed:
            clean_allowed = [str(valid_v4_net(a)) for a in allowed]
            lines.append('AllowedIPs = ' + ','.join(clean_allowed))
        if peer.get('keepalive') is not None and peer.get('keepalive') != '':
            ka = peer['keepalive']
            if isinstance(ka, bool) or not RE_INT.fullmatch(str(ka)) or int(ka) > 65535:
                raise Refused('Invalid PersistentKeepalive in WireGuard tunnel profile.')
            lines.append(f'PersistentKeepalive = {int(ka)}')
    return '\n'.join(lines) + '\n'


def _valid_ovpn_opt(o):
    if not isinstance(o, list) or not o or not all(isinstance(x, str) for x in o):
        return False
    if any(any(c.isspace() or ord(c) < 0x20 or ord(c) == 0x7F for c in x) for x in o):
        return False
    name, args = o[0], o[1:]
    if name in OVPN_FLAGS and not args:
        return True
    if name in OVPN_INT and len(args) <= 1 and all(RE_INT.fullmatch(a) for a in args):
        return True
    if name in ('tls-version-min', 'tls-version-max') and args and args[1:] in ([], ['or-highest']) and RE_CIPHERS.fullmatch(args[0]):
        return True
    if name == 'keepalive' and len(args) == 2 and all(RE_INT.fullmatch(a) for a in args):
        return True
    if name in OVPN_TOKEN and len(args) <= 1 and all(RE_CIPHERS.fullmatch(a) for a in args):
        return True
    return False


def ovpn_conf_tunnel(t, priv_fn):
    p = t['profile']
    iface = tunnel_iface(t)
    lines = ['# Written by aipbx-vpn. Do not edit: the next start replaces it.', 'client', f'dev {iface}', 'dev-type tun',
             # The server's pushed routes and redirect-gateway are ignored: only the listed networks use the tunnel.
             'route-nopull', 'script-security 1', 'verb 3', 'mute 10', 'auth-nocache', 'disable-dco']
    if p.get('proto'):
        if p['proto'] not in OVPN_PROTOS:
            raise Refused('Invalid OpenVPN protocol in tunnel profile.')
        lines.append(f'proto {p["proto"]}')
    remotes = p.get('remotes')
    if not isinstance(remotes, list) or not remotes:
        raise Refused('Tunnel profile has no remote.')
    for r in remotes:
        if not isinstance(r, dict):
            raise Refused('Invalid remote entry in tunnel profile.')
        host = valid_host(str(r.get('host', '')))
        parts = ['remote', host]
        if r.get('port') is not None and r.get('port') != '':
            if isinstance(r['port'], bool):
                raise Refused('Invalid remote port in tunnel profile.')
            parts.append(str(valid_port(r['port'])))
        if r.get('proto'):
            if r['proto'] not in OVPN_PROTOS:
                raise Refused('Invalid remote protocol in tunnel profile.')
            parts.append(r['proto'])
        lines.append(' '.join(parts))
    for o in p.get('opts', []):
        if not _valid_ovpn_opt(o):
            raise Refused(f'Refused OpenVPN option in tunnel profile: {str(o[:1])[:30]}')
        if o[0] not in ('client', 'verb', 'mute', 'auth-nocache'):
            lines.append(' '.join(o))
    if p.get('verify'):
        v = p['verify']
        if (
            not isinstance(v, list)
            or not (1 <= len(v) <= 2)
            or not all(isinstance(x, str) and not any(c.isspace() or ord(c) < 0x20 or ord(c) == 0x7F for c in x) for x in v)
            or not RE_X509.fullmatch(v[0])
            or (len(v) == 2 and v[1] not in ('name', 'name-prefix', 'subject'))
        ):
            raise Refused('Invalid verify-x509-name in tunnel profile.')
        lines.append('verify-x509-name ' + ' '.join(v))
    for r in t.get('routes', []):
        if not isinstance(r, str) or any(c.isspace() or ord(c) < 0x20 or ord(c) == 0x7F for c in r):
            raise Refused('Invalid tunnel route.')
        try:
            net = ipaddress.IPv4Network(r, strict=False)
        except ValueError as exc:
            raise Refused(f'Invalid tunnel route: {r[:40]}') from exc
        if net.prefixlen < 8:
            raise Refused('Tunnel route prefix too broad.')
        lines.append(f'route {net.network_address} {net.netmask}')
    if p.get('login'):
        lines.append(f'auth-user-pass {priv_fn("run", "t" + str(int(t["id"])) + ".auth")}')
    inline = p.get('inline')
    if not isinstance(inline, dict) or 'ca' not in inline:
        raise Refused('Tunnel profile is missing inline CA block.')
    for tag, v in inline.items():
        if tag not in OVPN_INLINE or not isinstance(v, str):
            raise Refused(f'Invalid inline block in tunnel profile: {str(tag)[:30]}')
        found = [m.group(0) for m in RE_PEM_BLOCK.finditer(v)]
        if not found or '\n'.join(found).strip() != v.strip():
            raise Refused(f'Invalid PEM data in <{tag}> block.')
        if any('ENCRYPTED' in b.splitlines()[0] for b in found):
            raise Refused(f'Encrypted key in <{tag}> block is not allowed.')
        lines += [f'<{tag}>', v.strip(), f'</{tag}>']
    return '\n'.join(lines) + '\n'


def render_server(state, wg_server_keys_fn, priv_fn):
    """(conf text, firewall port) of the server for its type."""
    server = state['server']
    if server['type'] == 'wg':
        return wg_conf_server(state, wg_server_keys_fn), f'{int(server["port"])}/udp'
    if server['type'] == 'ovpn':
        return ovpn_conf_server(state, priv_fn), f'{int(server["port"])}/{"tcp" if server["proto"] == "tcp" else "udp"}'
    return '', None
