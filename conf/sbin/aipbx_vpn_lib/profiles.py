"""Pure validators and WireGuard/OpenVPN profile parsers for aipbx-vpn."""

import ipaddress
import re

RE_NAME = re.compile(r'^[A-Za-z0-9][A-Za-z0-9 ._-]{0,39}\Z')
RE_ID = re.compile(r'^[1-9][0-9]{0,4}\Z')
RE_HOST = re.compile(r'^(?=.{1,253}\Z)[A-Za-z0-9](?:[A-Za-z0-9-]{0,62}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,62}[A-Za-z0-9])?)*\Z')
RE_WG_KEY = re.compile(r'^[A-Za-z0-9+/]{42}[AEIMQUYcgkosw048]=\Z')
RE_INT = re.compile(r'^[0-9]{1,7}\Z')
RE_CIPHERS = re.compile(r'^[A-Za-z0-9_.:+-]{1,512}\Z')
RE_X509 = re.compile(r'^[A-Za-z0-9._@=,:*-]{1,128}\Z')
RE_PEM_BLOCK = re.compile(r'-----BEGIN ([A-Za-z0-9 -]{1,40})-----\n[A-Za-z0-9+/=\n]{16,65536}-----END \1-----')
RE_CREDENTIAL = re.compile(r'^[^\x00-\x1f\x7f]{1,256}\Z')
RE_PEER_CN = re.compile(r'^[A-Za-z0-9][A-Za-z0-9._-]{0,63}\Z')
RE_IFACE = re.compile(r'^aipbx[sc][0-9]{1,5}\Z')

WG_DROPPED = {'dns'}
WG_INTERFACE = {'privatekey', 'address', 'listenport', 'mtu'}
WG_PEER = {'publickey', 'presharedkey', 'endpoint', 'allowedips', 'persistentkeepalive'}

OVPN_FLAGS = {'client', 'tls-client', 'pull', 'nobind', 'persist-key', 'persist-tun', 'auth-nocache', 'float',
              'remote-random', 'mute-replay-warnings', 'ping-timer-rem', 'passtos', 'fast-io'}
OVPN_INT = {'port', 'rport', 'reneg-sec', 'tun-mtu', 'mssfix', 'fragment', 'ping', 'ping-restart', 'ping-exit',
            'connect-retry', 'connect-retry-max', 'connect-timeout', 'server-poll-timeout', 'hand-window',
            'tran-window', 'sndbuf', 'rcvbuf', 'verb', 'mute', 'explicit-exit-notify', 'key-direction',
            'reneg-bytes', 'reneg-pkts', 'tun-mtu-extra'}
OVPN_TOKEN = {'cipher', 'data-ciphers', 'data-ciphers-fallback', 'ncp-ciphers', 'auth', 'tls-cipher', 'tls-ciphersuites',
              'tls-groups', 'ecdh-curve', 'tls-version-min', 'tls-version-max', 'remote-cert-tls',
              'comp-lzo', 'compress', 'allow-compression', 'tls-cert-profile', 'resolv-retry', 'auth-retry'}
OVPN_INLINE = {'ca', 'cert', 'key', 'tls-auth', 'tls-crypt', 'tls-crypt-v2', 'extra-certs'}
OVPN_DROPPED = {'route-ipv6', 'redirect-gateway', 'redirect-private', 'dhcp-option', 'block-outside-dns',
                'register-dns', 'setenv', 'setenv-safe', 'ignore-unknown-option', 'route-method', 'route-delay',
                'dev-node', 'user', 'group', 'tun-ipv6', 'route-metric', 'ifconfig-ipv6',
                'push-peer-info', 'ip-win32', 'pull-filter', 'windows-driver', 'disable-dco',
                'auth-user-pass-optional', 'static-challenge', 'machine-readable-output', 'tcp-nodelay'}
OVPN_PROTOS = {'udp', 'udp4', 'tcp', 'tcp4', 'tcp-client', 'tcp4-client'}


class Refused(Exception):
    """A value or a request this helper will not act on; the text reaches the admin."""


def valid_name(v):
    v = v.strip()
    if not RE_NAME.match(v):
        raise Refused('The name may hold letters, digits, spaces, dots, dashes and underscores (40 at most).')
    return v


def valid_host(v):
    v = v.strip()
    try:
        return str(ipaddress.ip_address(v))
    except ValueError:
        pass
    if not RE_HOST.match(v):
        raise Refused(f'Not an address or host name: {v[:60]}')
    return v


def valid_port(v):
    if not RE_INT.match(str(v)) or not 1 <= int(v) <= 65535:
        raise Refused(f'Not a port: {str(v)[:20]}')
    return int(v)


def valid_peer_cn(v):
    if not isinstance(v, str) or not RE_PEER_CN.fullmatch(v) or '..' in v:
        raise Refused('Invalid OpenVPN peer common name.')
    return v


def valid_v4_net(v):
    try:
        net = ipaddress.IPv4Network(str(v).strip(), strict=False)
    except ValueError as e:
        raise Refused(f'Not an IPv4 network: {str(v)[:60]}') from e
    return net


def parse_wg_profile(text):
    """Returns the values of a wg-quick file. Anything not listed above is refused, so
    PostUp, PreDown, SaveConfig and the like never get anywhere."""
    iface, peers, ignored, section = {}, [], [], None
    for raw in text.splitlines():
        line = raw.split('#', 1)[0].strip()
        if line == '':
            continue
        low = line.lower()
        if low == '[interface]':
            section = iface
            continue
        if low == '[peer]':
            section = {}
            peers.append(section)
            continue
        key, sep, value = line.partition('=')
        key, value = key.strip().lower(), value.strip()
        if not sep or section is None:
            raise Refused('This is not a WireGuard file.')
        if key in WG_DROPPED:
            ignored.append(key)
            continue
        if key not in (WG_INTERFACE if section is iface else WG_PEER):
            raise Refused(f'This profile holds the setting "{key[:30]}", which is not accepted here: '
                          'some settings of these files can run commands on the server.')
        section[key] = value
    if not RE_WG_KEY.match(iface.get('privatekey', '')):
        raise Refused('The profile has no valid PrivateKey.')
    addresses = []
    for part in re.split(r'[\s,]+', iface.get('address', '')):
        if part == '' or ':' in part:
            continue
        try:
            addresses.append(ipaddress.IPv4Interface(part).with_prefixlen)
        except ValueError as e:
            raise Refused(f'Not an address: {part[:50]}') from e
    if not addresses:
        raise Refused('The profile has no IPv4 Address.')
    if not peers:
        raise Refused('The profile has no [Peer].')
    out_peers = []
    for p in peers[:16]:
        if not RE_WG_KEY.match(p.get('publickey', '')):
            raise Refused('A [Peer] has no valid PublicKey.')
        peer = {'public': p['publickey'], 'allowed': []}
        if p.get('presharedkey'):
            if not RE_WG_KEY.match(p['presharedkey']):
                raise Refused('The PresharedKey is not valid.')
            peer['psk'] = p['presharedkey']
        if p.get('endpoint'):
            m = re.match(r'^\[?([^\]]+?)\]?:([0-9]{1,5})\Z', p['endpoint'])
            if not m:
                raise Refused('The Endpoint is not host:port.')
            peer['host'], peer['port'] = valid_host(m.group(1)), valid_port(m.group(2))
        if p.get('persistentkeepalive') and p['persistentkeepalive'] != 'off':
            if not RE_INT.match(p['persistentkeepalive']) or int(p['persistentkeepalive']) > 65535:
                raise Refused('PersistentKeepalive is not a number.')
            peer['keepalive'] = int(p['persistentkeepalive'])
        for part in re.split(r'[\s,]+', p.get('allowedips', '')):
            if part == '' or ':' in part:
                continue
            peer['allowed'].append(str(valid_v4_net(part)))
        out_peers.append(peer)
    out = {'private': iface['privatekey'], 'addresses': addresses, 'peers': out_peers}
    if iface.get('listenport'):
        out['listen'] = valid_port(iface['listenport'])
    if iface.get('mtu'):
        if not RE_INT.match(iface['mtu']) or not 576 <= int(iface['mtu']) <= 9000:
            raise Refused('MTU is not valid.')
        out['mtu'] = int(iface['mtu'])
    return out, ignored


def wg_routes_from_profile(profile):
    """The networks of the profile's AllowedIPs that are safe to route: without the
    default route and the like, which the admin replaces by naming the real networks."""
    out = []
    for p in profile['peers']:
        for a in p['allowed']:
            if ipaddress.IPv4Network(a).prefixlen >= 8:
                out.append(a)
    return list(dict.fromkeys(out))


def check_routes_in_profile(profile, routes):
    allowed = [ipaddress.IPv4Network(a) for p in profile['peers'] for a in p['allowed']]
    for r in routes:
        net = ipaddress.IPv4Network(r)
        if not any(net.subnet_of(a) for a in allowed):
            raise Refused(f'{r} is outside the AllowedIPs of this profile, so WireGuard would drop its packets.')


def ovpn_tokens(line):
    """Splits the way OpenVPN does, without its escapes: a backslash is never needed in a
    value accepted here, and quoting tricks are one more reason not to pass it along."""
    if '\\' in line or "'" in line:
        raise Refused('The profile holds a line with characters that are not accepted: ' + line[:60])
    out, cur, quoted = [], '', False
    for c in line:
        if c == '"':
            quoted = not quoted
        elif c.isspace() and not quoted:
            if cur:
                out.append(cur)
                cur = ''
        else:
            cur += c
    if quoted:
        raise Refused('A quote is not closed in the profile: ' + line[:60])
    if cur:
        out.append(cur)
    return out


def parse_ovpn_profile(text):
    """Returns the values of a .ovpn file. Only what is listed above passes: up, down,
    plugin, script-security, config, log, management, and files named by path never do."""
    opts, inline, remotes, ignored, routes = [], {}, [], [], []
    uses_login = False
    credentials = None
    block, block_lines = None, []
    verify = None
    seen_dev = False
    proto = ''
    for raw in text.splitlines():
        line = raw.strip()
        if block is not None:
            if line == f'</{block}>':
                if block == 'auth-user-pass':
                    # The login inside the profile: two lines, never written back into a config.
                    if len(block_lines) != 2 or not all(RE_CREDENTIAL.match(v) for v in block_lines):
                        raise Refused('The <auth-user-pass> block must hold a username and a password.')
                    credentials = block_lines
                    uses_login = True
                else:
                    inline[block] = '\n'.join(block_lines).strip() + '\n'
                block, block_lines = None, []
            else:
                block_lines.append(line)
            continue
        if line == '' or line[0] in '#;':
            continue
        m = re.match(r'^<([a-z0-9-]{1,30})>\Z', line)
        if m:
            if m.group(1) not in OVPN_INLINE and m.group(1) != 'auth-user-pass':
                raise Refused(f'This profile holds a <{m.group(1)}> block, which is not accepted here.')
            block = m.group(1)
            continue
        tok = ovpn_tokens(line)
        name, args = tok[0], tok[1:]
        if name in OVPN_DROPPED:
            ignored.append(name)
        elif name == 'route' and len(args) > 2 and args[2] != 'vpn_gateway':
            ignored.append(name)
        elif name == 'route' and args:
            try:
                net = ipaddress.IPv4Network(f'{args[0]}/{args[1] if len(args) > 1 and args[1] != "default" else "255.255.255.255"}', strict=False)
            except ValueError:
                ignored.append(name)
                continue
            if net.prefixlen >= 8:
                routes.append(str(net))
            else:
                ignored.append(name)
        elif name in OVPN_FLAGS and not args:
            opts.append([name])
        elif name in OVPN_INT and len(args) <= 1 and all(RE_INT.match(a) for a in args):
            opts.append([name] + args)
        elif name in ('tls-version-min', 'tls-version-max') and args and args[1:] in ([], ['or-highest']) and RE_CIPHERS.match(args[0]):
            opts.append([name] + args)
        elif name == 'keepalive' and len(args) == 2 and all(RE_INT.match(a) for a in args):
            opts.append([name] + args)
        elif name in OVPN_TOKEN and len(args) <= 1 and all(RE_CIPHERS.match(a) for a in args):
            opts.append([name] + args)
        elif name == 'dev' and len(args) == 1:
            if not args[0].startswith('tun'):
                raise Refused('Only tun connections are accepted, not tap.')
            seen_dev = True
        elif name == 'dev-type' and args == ['tun']:
            seen_dev = True
        elif name == 'proto' and len(args) == 1 and args[0] in OVPN_PROTOS:
            proto = args[0]
        elif name == 'remote' and 1 <= len(args) <= 3:
            r = {'host': valid_host(args[0])}
            if len(args) > 1:
                r['port'] = valid_port(args[1])
            if len(args) > 2:
                if args[2] not in OVPN_PROTOS:
                    raise Refused('The protocol of a remote line is not valid.')
                r['proto'] = args[2]
            remotes.append(r)
        elif name == 'verify-x509-name' and 1 <= len(args) <= 2 and RE_X509.match(args[0]) \
                and (len(args) == 1 or args[1] in ('name', 'name-prefix', 'subject')):
            verify = args
        elif name == 'auth-user-pass' and len(args) <= 1:
            uses_login = True
        elif name in OVPN_INLINE:
            raise Refused(f'"{name}" names a file. Put its content into the profile (<{name}> ... </{name}>).')
        else:
            raise Refused(f'This profile holds the setting "{name[:30]}", which is not accepted here: '
                          'some settings of these files can run commands on the server.')
    if block is not None:
        raise Refused(f'<{block}> is not closed in the profile.')
    if not remotes:
        raise Refused('The profile has no remote line.')
    if not seen_dev:
        raise Refused('This is not an OpenVPN client file (no dev line).')
    if 'ca' not in inline:
        raise Refused('The profile has no <ca> block.')
    for k, v in list(inline.items()):
        found = [m.group(0) for m in RE_PEM_BLOCK.finditer(v)]
        if not found:
            raise Refused(f'The <{k}> block is not a key or certificate (a key protected by a password is not accepted).')
        if any('ENCRYPTED' in b.splitlines()[0] for b in found):
            raise Refused(f'The key in <{k}> is protected by a password, which a service cannot type in.')
        inline[k] = '\n'.join(found) + '\n'
    if 'cert' in inline and 'key' not in inline:
        raise Refused('The profile has a certificate but no <key> block.')
    if 'cert' not in inline and not uses_login:
        raise Refused('The profile has neither a certificate nor a login.')
    return {'opts': opts, 'inline': inline, 'remotes': remotes, 'proto': proto, 'verify': verify,
            'login': uses_login, 'routes': list(dict.fromkeys(routes)), 'credentials': credentials}, ignored
