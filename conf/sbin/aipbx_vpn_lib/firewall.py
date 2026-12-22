"""Firewalld zone and port management for aipbx-vpn."""

import re
import subprocess

ZONE_SERVER = 'aipbx-vpn'
ZONE_CLIENT = 'aipbx-vpnc'
ZONE_MANAGED = 'aipbx-vpnm'
ZONE_TS = 'aipbx-vpnt'
ZONE_TS_MANAGED = 'aipbx-vpntm'

# Reached by VPN devices on this server: portal, SIP, media, T.38, TURN. Not SSH or
# the phone file services: those stay under the admin's own firewall rules.
SERVER_ZONE_PORTS = (
    '80/tcp', '443/tcp', '5060/udp', '5060/tcp', '5061/tcp', '10000-20000/udp',
    '4100-4999/udp', '3478/udp', '3478/tcp', '5349/tcp', '5349/udp', '49152-65535/udp',
)
# Reached through a client connection: signalling and media of a trunk over the tunnel.
CLIENT_ZONE_PORTS = ('5060/udp', '5060/tcp', '5061/tcp', '10000-20000/udp', '4100-4999/udp')
# A connection the admin also manages this server through: SSH and the portal on top.
MANAGED_ZONE_PORTS = CLIENT_ZONE_PORTS + ('22/tcp', '80/tcp', '443/tcp')
# Over Tailscale phones and the portal come in like on the VPN server; SSH only on request.
TS_MANAGED_ZONE_PORTS = SERVER_ZONE_PORTS + ('22/tcp',)


def fw_running():
    return subprocess.run(['firewall-cmd', '--state'], capture_output=True).returncode == 0


def fw_ensure_zone(zone, ports):
    """A zone of our own: open only these ports and do not forward, whatever the default
    zone allows. Created once; the reload is what makes a new permanent zone exist."""
    if subprocess.run(['firewall-cmd', '--permanent', f'--zone={zone}', '--get-target'], capture_output=True).returncode != 0:
        subprocess.run(['firewall-cmd', '--permanent', f'--new-zone={zone}'], capture_output=True)
        for p in ports:
            subprocess.run(['firewall-cmd', '--permanent', f'--zone={zone}', f'--add-port={p}'], capture_output=True)
        subprocess.run(['firewall-cmd', '--reload'], capture_output=True)


def fw_bind(iface, zone, ports):
    if not fw_running():
        return
    fw_ensure_zone(zone, ports)
    for extra in ([], ['--permanent']):
        current = subprocess.run(['firewall-cmd', *extra, f'--get-zone-of-interface={iface}'], capture_output=True, text=True).stdout.strip()
        if current == zone:
            continue
        verb = '--change-interface' if current and current != 'no zone' else '--add-interface'
        subprocess.run(['firewall-cmd', *extra, f'--zone={zone}', f'{verb}={iface}'], capture_output=True)


def fw_unbind(iface):
    if not fw_running():
        return
    for extra in ([], ['--permanent']):
        current = subprocess.run(['firewall-cmd', *extra, f'--get-zone-of-interface={iface}'], capture_output=True, text=True).stdout.strip()
        if current and current != 'no zone':
            subprocess.run(['firewall-cmd', *extra, f'--zone={current}', f'--remove-interface={iface}'], capture_output=True)


def fw_port(state, port_spec, priv_fn, read_file_fn, write_private_fn):
    """Opens the server's port and closes the one opened before. The file records what we
    opened, so a port the admin opened by hand is not closed on them."""
    path = priv_fn('run', 'firewall.port')
    before = read_file_fn(path).strip()
    if before == (port_spec or ''):
        if not port_spec or not fw_running() or subprocess.run(['firewall-cmd', f'--query-port={port_spec}'], capture_output=True).returncode == 0:
            return
    if fw_running():
        # A card with its own firewall rules (Firewall page) has its own zone: the tunnel may
        # arrive on it too.
        out = subprocess.run(['firewall-cmd', '--get-zones'], capture_output=True, text=True).stdout
        zones = [[]] + [[f'--zone={z}'] for z in out.split() if re.fullmatch(r'aipbx-card[0-9]+', z)]
        for zone in zones:
            if before and re.match(r'^[0-9]{1,5}/(udp|tcp)$', before):
                for extra in ([], ['--permanent']):
                    subprocess.run(['firewall-cmd', *extra, *zone, f'--remove-port={before}'], capture_output=True)
            if port_spec:
                for extra in ([], ['--permanent']):
                    subprocess.run(['firewall-cmd', *extra, *zone, f'--add-port={port_spec}'], capture_output=True)
    write_private_fn(path, (port_spec or '') + '\n')
