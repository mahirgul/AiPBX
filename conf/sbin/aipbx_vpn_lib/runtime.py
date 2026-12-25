"""Systemd unit control, WireGuard runtime lifecycle, and live VPN telemetry for aipbx-vpn."""

import ipaddress
import json
import re
import shutil
import signal
import socket
import subprocess
import sys
import time

from profiles import RE_IFACE, RE_PEER_CN, RE_WG_KEY, Refused, valid_host, valid_port


def unit(name):
    return f'aipbx-vpn@{name}.service'


def is_active(name):
    return subprocess.run(['systemctl', 'is-active', '--quiet', unit(name)]).returncode == 0


def stop_unit(name):
    subprocess.run(['systemctl', 'disable', '--now', unit(name)], capture_output=True, timeout=60)
    subprocess.run(['systemctl', 'reset-failed', unit(name)], capture_output=True, timeout=30)


def start_unit(name, changed, is_active_fn=None):
    """Restarts only what changed: an update or a reload must not drop running calls."""
    check_active = is_active_fn or is_active
    service = unit(name)
    action = 'restart' if changed or not check_active(name) else 'start'
    for operation in ('enable', action):
        result = subprocess.run(['systemctl', operation, service], capture_output=True, text=True, timeout=60)
        if result.returncode:
            detail = result.stderr.strip()
            raise Refused(f'systemctl {operation} {service} failed: {detail or result.returncode}')


def wg_up(iface, conf, addresses, routes, mtu=None, run_fn=None, read_file_fn=None):
    if not isinstance(iface, str) or not RE_IFACE.fullmatch(iface):
        raise Refused(f'Invalid WireGuard interface name: {str(iface)[:32]}')
    clean_addrs = []
    for a in addresses:
        try:
            clean_addrs.append(ipaddress.IPv4Interface(str(a)).with_prefixlen)
        except ValueError as exc:
            raise Refused(f'Invalid WireGuard interface address: {str(a)[:40]}') from exc
    clean_routes = []
    for r in routes:
        try:
            net = ipaddress.IPv4Network(str(r), strict=False)
        except ValueError as exc:
            raise Refused(f'Invalid WireGuard route: {str(r)[:40]}') from exc
        if net.prefixlen < 8:
            raise Refused(f'Refused overly broad WireGuard route: {net}')
        clean_routes.append(str(net))
    if mtu is not None:
        if isinstance(mtu, bool) or not 576 <= int(mtu) <= 9000:
            raise Refused('Invalid WireGuard MTU.')
    subprocess.run(['ip', 'link', 'del', iface], capture_output=True)
    run_fn(['ip', 'link', 'add', iface, 'type', 'wireguard'])
    # Through a pipe: the wg AppArmor profile lets it open files under /etc/wireguard only,
    # which the portal's sandbox cannot write, even as root.
    run_fn(['wg', 'setconf', iface, '/dev/stdin'], input_text=read_file_fn(conf))
    for a in clean_addrs:
        run_fn(['ip', 'addr', 'add', a, 'dev', iface])
    if mtu:
        run_fn(['ip', 'link', 'set', iface, 'mtu', str(int(mtu))])
    run_fn(['ip', 'link', 'set', iface, 'up'])
    for r in clean_routes:
        run_fn(['ip', 'route', 'replace', r, 'dev', iface])


def _is_ip_literal(value):
    try:
        ipaddress.ip_address(value)
        return True
    except ValueError:
        return False


def wg_stay(iface, peers=()):
    """Keeps the unit alive for the interface, removes it at the end, and looks a host-name
    endpoint up again so a peer on a dynamic address keeps working."""
    def finish(*_):
        subprocess.run(['ip', 'link', 'del', iface], capture_output=True)
        sys.exit(0)
    signal.signal(signal.SIGTERM, finish)
    signal.signal(signal.SIGINT, finish)
    while True:
        time.sleep(120)
        for p in peers:
            host = p.get('host')
            if host and not _is_ip_literal(host):
                try:
                    clean_host = valid_host(host)
                    clean_port = valid_port(p['port'])
                except Refused:
                    continue
                endpoint = f'[{clean_host}]:{clean_port}' if ':' in clean_host else f'{clean_host}:{clean_port}'
                subprocess.run(['wg', 'set', iface, 'peer', p['public'], 'endpoint', endpoint], capture_output=True)


def wg_dump(iface):
    """peer public key -> (last handshake, rx, tx)"""
    out = {}
    done = subprocess.run(['wg', 'show', iface, 'dump'], capture_output=True, text=True, timeout=20)
    for i, line in enumerate(done.stdout.splitlines()):
        f = line.split('\t')
        if i > 0 and len(f) >= 7:
            # WireGuard renews its handshake every two minutes while the peer is reachable.
            out[f[0]] = {'online': int(f[4]) > time.time() - 180, 'since': int(f[4]), 'rx': int(f[5]), 'tx': int(f[6])}
    return out


def wg_preshared_keys(iface):
    """peer public key -> bool (True when a non-empty 256-bit preshared key is configured)."""
    out = {}
    done = subprocess.run(['wg', 'show', iface, 'preshared-keys'], capture_output=True, text=True, timeout=20)
    if done.returncode != 0:
        return out
    for line in done.stdout.splitlines():
        parts = line.split('\t')
        if len(parts) < 2:
            parts = line.split()
        if len(parts) >= 2 and RE_WG_KEY.match(parts[0]):
            out[parts[0]] = parts[1] != '(none)' and bool(RE_WG_KEY.match(parts[1]))
    return out


def ovpn_status(priv_fn, read_file_fn):
    """common name -> (connected since, rx, tx), from OpenVPN's own status file."""
    out = {}
    for line in read_file_fn(priv_fn('run', 'server.status')).splitlines():
        f = line.split(',')
        if f[0] == 'CLIENT_LIST' and len(f) > 8:
            try:
                out[f[1]] = {'online': True, 'since': int(f[8]) if f[8].isdigit() else 0, 'rx': int(f[5]), 'tx': int(f[6])}
            except ValueError:
                continue
    return out


def tunnel_address(iface):
    done = subprocess.run(['ip', '-j', '-4', 'addr', 'show', 'dev', iface], capture_output=True, text=True, timeout=10)
    try:
        for i in json.loads(done.stdout or '[]'):
            for a in i.get('addr_info', []):
                return a.get('local', '')
    except ValueError:
        pass
    return ''


def caps():
    # /dev/net/tun cannot be checked from here: the portal's sandbox (PrivateDevices) hides it
    # from this process, while the service sees it. Where it is really missing (a container
    # without it), the service does not start and its log says why.
    return {'wg': shutil.which('wg') is not None, 'ovpn': shutil.which('openvpn') is not None}


def ovpn_kick(cn, priv_fn):
    """A connection already up keeps its session until told otherwise. Over the management
    socket, so that only this device is cut off and the others stay in their calls."""
    if not isinstance(cn, str) or not RE_PEER_CN.fullmatch(cn) or '..' in cn:
        return
    try:
        with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as s:
            s.settimeout(5)
            s.connect(priv_fn('run', 'server.mgmt'))
            s.sendall(f'kill {cn}\nquit\n'.encode())
            while s.recv(4096):
                pass
    except OSError:
        pass
