"""Tailscale client of aipbx-vpn: a tailscaled of our own, as the unit aipbx-vpn@ts.

It is not the package's tailscaled.service (which stays masked): with our own unit,
interface and state file it is fenced, backed up and replicated like the other VPN
connections. Only the node's identity (STATE) is kept; caches and received files live
under run/, which neither the backup nor the standby gets.
"""

import ipaddress
import json
import os
import re
import shutil
import signal
import subprocess
import sys
import time
from datetime import datetime

from profiles import Refused, valid_host, valid_port

UNIT = 'ts'
IFACE = 'aipbxts0'
PORT = 41641
NET4 = '100.64.0.0/10'
NET6 = 'fd7a:115c:a1e0::/48'
CHAIN = 'AIPBX-TS'
DAEMON = '/usr/sbin/tailscaled'
CLIENT = '/usr/bin/tailscale'
PACKAGE_UNIT = 'tailscaled.service'
INSTALL_UNIT = 'aipbx-ts-install'
MAX_PEERS_SHOWN = 250

RE_KEY = re.compile(r'^[A-Za-z0-9_-]{16,256}\Z')
RE_HOSTNAME = re.compile(r'^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\Z')
RE_URL = re.compile(r'^(https)://([^/:@?#\s]+)(?::([0-9]{1,5}))?/?\Z')

# What an admin console or an earlier run may have changed goes back to these: the name
# servers, routes and firewall of the PBX stay its own.
FIXED_FLAGS = ('--accept-dns=false', '--accept-routes=false', '--netfilter-mode=off', '--ssh=false',
               '--advertise-exit-node=false', '--advertise-routes=', '--exit-node=')


def valid_key(v):
    v = str(v).strip()
    if not RE_KEY.match(v):
        raise Refused('Not a Tailscale auth key.')
    return v


def valid_hostname(v):
    v = str(v).strip().lower()
    if not RE_HOSTNAME.match(v):
        raise Refused('The device name may hold letters, digits and dashes (63 at most).')
    return v


def valid_login_server(v):
    """Empty is Tailscale's own; anything else is a server address without a path."""
    v = str(v).strip()
    if v == '':
        return ''
    m = RE_URL.match(v)
    if not m:
        raise Refused('The control server is an address such as https://headscale.example.com.')
    host = valid_host(m.group(2))
    return f'{m.group(1)}://{host}' + (f':{valid_port(m.group(3))}' if m.group(3) else '')


def installed():
    return os.access(DAEMON, os.X_OK) and os.access(CLIENT, os.X_OK)


def package_unit_masked():
    path = f'/etc/systemd/system/{PACKAGE_UNIT}'
    return os.path.islink(path) and os.readlink(path) == '/dev/null'


def foreign():
    """True when this server runs, or was set up with, a Tailscale that is not ours."""
    if os.path.exists('/sys/class/net/tailscale0') or os.path.exists('/var/lib/tailscale/tailscaled.state'):
        return True
    present = installed() or shutil.which('tailscaled') or shutil.which('tailscale')
    return bool(present) and not package_unit_masked()


def refuse_foreign():
    if foreign():
        raise Refused('This server already has a Tailscale of its own, which AiPBX leaves alone. '
                      'Remove it (with /var/lib/tailscale) to use this page.')


def daemon_args(priv_fn):
    return [DAEMON, f'--tun={IFACE}', f'--state={priv_fn("ts", "tailscaled.state")}', f'--statedir={priv_fn("run", "ts")}',
            f'--socket={priv_fn("run", "ts.sock")}', f'--port={PORT}',
            # A state sealed by this machine's TPM would be useless on the standby or after a restore.
            '--encrypt-state=false',
            # Otherwise its log goes to Tailscale's log server, even with a control server of one's own.
            '--no-logs-no-support']


def client(priv_fn, *args, timeout=60):
    return subprocess.run([CLIENT, f'--socket={priv_fn("run", "ts.sock")}', *args], capture_output=True, text=True, timeout=timeout)


def up_args(key_path, ts):
    # --force-reauth: the same command also gives an expired node a new key; it stays the same device.
    return ['up', '--reset', '--force-reauth', '--timeout=40s', f'--auth-key=file:{key_path}',
            f'--login-server={ts.get("login_server") or "https://controlplane.tailscale.com"}',
            f'--hostname={ts["hostname"]}', *FIXED_FLAGS]


def wait_socket(priv_fn, seconds=15):
    end = time.time() + seconds
    while time.time() < end:
        if client(priv_fn, 'status', '--json', timeout=10).returncode == 0:
            return
        time.sleep(0.5)
    raise Refused('Tailscale did not start. The log says why.')


# ------------------------------------------------------------------ anti-spoofing

def _ipv6_enabled():
    try:
        with open('/proc/sys/net/ipv6/conf/all/disable_ipv6') as f:
            return f.read().strip() != '1'
    except OSError:
        return False


def guard(on):
    """With --netfilter-mode=off Tailscale does not drop packets that claim a tailnet
    address on another card, so we do. Before connection tracking, in a chain of our own."""
    for cmd, net in (('iptables', NET4), ('ip6tables', NET6)):
        def ipt(*args, cmd=cmd):
            return subprocess.run([cmd, '-w', '5', '-t', 'raw', *args], capture_output=True).returncode == 0
        while ipt('-D', 'PREROUTING', '-j', CHAIN):
            pass
        ipt('-F', CHAIN)
        ipt('-X', CHAIN)
        if on:
            ok = (ipt('-N', CHAIN) and ipt('-A', CHAIN, '-i', 'lo', '-j', 'RETURN')
                  and ipt('-A', CHAIN, '-i', IFACE, '-j', 'RETURN') and ipt('-A', CHAIN, '-s', net, '-j', 'DROP')
                  and ipt('-I', 'PREROUTING', '-j', CHAIN))
            if not ok:
                print(f'{cmd}: could not protect {net} against spoofing', file=sys.stderr)
                if cmd == 'iptables' or _ipv6_enabled():
                    raise Refused(f'The firewall rule for tailnet addresses ({cmd}) could not be set.')


def daemon_env(priv_fn, base_env=None):
    # TS_LOGS_DIR avoids creating /var/lib/tailscale (which belongs to the masked package unit).
    # TS_SSH_DISABLE_FORWARDING=1 is defense-in-depth alongside --ssh=false (TS-2026-014).
    return {**(os.environ if base_env is None else base_env),
            'TS_LOGS_DIR': priv_fn('run', 'ts'),
            'TS_SSH_DISABLE_FORWARDING': '1'}


def supervise(priv_fn):
    """The unit's main process: the rule is there before the tunnel and goes with it."""
    os.makedirs(priv_fn('run', 'ts'), mode=0o700, exist_ok=True)
    guard(True)
    child = None
    try:
        child = subprocess.Popen(daemon_args(priv_fn), env=daemon_env(priv_fn))

        def forward(*_):
            child.terminate()
        signal.signal(signal.SIGTERM, forward)
        signal.signal(signal.SIGINT, forward)
        return child.wait()
    finally:
        guard(False)


# ------------------------------------------------------------------------ status

def expiry_epoch(value):
    try:
        return int(datetime.fromisoformat(str(value).replace('Z', '+00:00')).timestamp())
    except ValueError:
        return 0


def path_of(peer):
    if not peer.get('Online'):
        return 'offline'
    if peer.get('CurAddr'):
        return 'direct'
    # Without recent traffic there is no path to speak of: the next packet picks one.
    return 'relay' if peer.get('Active') else 'idle'


def summarize(data):
    """What the page shows, out of `tailscale status --json`."""
    me = data.get('Self') or {}
    peers = []
    for p in (data.get('Peer') or {}).values():
        ips = p.get('TailscaleIPs') or []
        peers.append({'name': str(p.get('HostName', ''))[:80], 'ip': next((i for i in ips if ':' not in i), ''),
                      'os': str(p.get('OS', ''))[:20], 'path': path_of(p), 'relay': str(p.get('PeerRelay') or p.get('Relay') or '')[:60],
                      'rx': int(p.get('RxBytes') or 0), 'tx': int(p.get('TxBytes') or 0)})
    peers.sort(key=lambda p: (p['path'] == 'offline', p['name'].lower()))
    return {'state': str(data.get('BackendState', '')), 'online': data.get('BackendState') == 'Running' and bool(me.get('Online')),
            'address': next((i for i in data.get('TailscaleIPs') or [] if ':' not in i), ''),
            'key_expiry': expiry_epoch(me.get('KeyExpiry') or ''), 'health': [str(h)[:300] for h in (data.get('Health') or [])[:5]],
            'peers': peers[:MAX_PEERS_SHOWN]}


def install_state(priv_fn, read_file_fn):
    if installed():
        return False, ''
    if subprocess.run(['systemctl', 'is-active', '--quiet', INSTALL_UNIT + '.service']).returncode == 0:
        return True, ''
    return False, read_file_fn(priv_fn('run', 'ts-install.error')).strip()[:400]


def status(ts, active, priv_fn, read_file_fn):
    installing, error = install_state(priv_fn, read_file_fn)
    out = {'installed': installed(), 'foreign': foreign(), 'installing': installing, 'install_error': error,
           'configured': ts is not None, 'enabled': bool(ts and ts.get('enabled')), 'manage': bool(ts and ts.get('manage')),
           'hostname': ts['hostname'] if ts else '', 'login_server': ts.get('login_server', '') if ts else '',
           'net': NET4, 'iface': IFACE, 'active': active, 'state': '', 'online': False, 'address': '', 'key_expiry': 0,
           'health': [], 'peers': []}
    if active and out['installed']:
        try:
            done = client(priv_fn, 'status', '--json', timeout=10)
            if done.returncode == 0:
                out.update(summarize(json.loads(done.stdout)))
        except (ValueError, subprocess.TimeoutExpired):
            pass
    return out


# ----------------------------------------------------------------------- install

def apt_source(os_release):
    """(key URL, sources line) for this distribution."""
    values = dict(line.split('=', 1) for line in os_release.splitlines() if '=' in line)
    distro = values.get('ID', '').strip('"')
    codename = values.get('VERSION_CODENAME', '').strip('"')
    if distro not in ('ubuntu', 'debian') or not re.match(r'^[a-z]{3,20}\Z', codename):
        raise Refused('Tailscale packages are only set up on Ubuntu and Debian.')
    base = f'https://pkgs.tailscale.com/stable/{distro}'
    return (f'{base}/{codename}.noarmor.gpg',
            f'deb [signed-by=/usr/share/keyrings/tailscale-archive-keyring.gpg] {base} {codename} main\n')


def install(run_fn, read_file_fn,
            keyring='/usr/share/keyrings/tailscale-archive-keyring.gpg',
            source_path='/etc/apt/sources.list.d/tailscale.list'):
    """Under INSTALL_UNIT, outside the portal's sandbox. The package's service is masked
    first, so that installing the package starts nothing."""
    refuse_foreign()
    if installed():
        return
    key_url, source = apt_source(read_file_fn('/etc/os-release'))
    had_source = os.path.exists(source_path)
    had_keyring = os.path.exists(keyring)
    had_mask = package_unit_masked()
    try:
        run_fn(['systemctl', 'mask', PACKAGE_UNIT])
        run_fn(['curl', '-fsSL', '--proto', '=https', '--max-time', '30', '-o', keyring + '.new', key_url])
        os.chmod(keyring + '.new', 0o644)
        os.replace(keyring + '.new', keyring)
        with open(source_path + '.new', 'w') as f:
            f.write(source)
        os.chmod(source_path + '.new', 0o644)
        os.replace(source_path + '.new', source_path)
        env = {**os.environ, 'DEBIAN_FRONTEND': 'noninteractive', 'NEEDRESTART_MODE': 'l'}
        options = ['-o', 'DPkg::Lock::Timeout=120', '-o', 'Acquire::Retries=2', '-o', 'Acquire::https::Timeout=20']
        for step in (['update', '-qq', '-o', f'Dir::Etc::sourcelist={source_path}', '-o', 'Dir::Etc::sourceparts=-', '-o', 'APT::Get::List-Cleanup=0'],
                     ['install', '-y', '-qq', '--no-install-recommends', 'tailscale']):
            done = subprocess.run(['apt-get', *options, *step], capture_output=True, text=True, timeout=600, env=env)
            if done.returncode:
                raise Refused('apt-get: ' + (done.stderr or done.stdout).strip()[-300:])
        if not installed():
            raise Refused('The Tailscale package was installed but its programs are missing.')
    except BaseException:
        for tmp in (keyring + '.new', source_path + '.new'):
            if os.path.exists(tmp):
                os.unlink(tmp)
        if not installed():
            if not had_source and os.path.exists(source_path):
                os.unlink(source_path)
            if not had_keyring and os.path.exists(keyring):
                os.unlink(keyring)
            if not had_mask and package_unit_masked():
                subprocess.run(['systemctl', 'unmask', PACKAGE_UNIT], capture_output=True)
        raise
