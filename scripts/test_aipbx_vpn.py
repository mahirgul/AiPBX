#!/usr/bin/env python3
"""Unit tests of conf/sbin/aipbx-vpn: above all, that an uploaded profile cannot run anything."""

import importlib.machinery
import importlib.util
import ipaddress
import os
import sys
import unittest
from unittest import mock

PATH = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'conf', 'sbin', 'aipbx-vpn')
sys.dont_write_bytecode = True
_loader = importlib.machinery.SourceFileLoader('aipbx_vpn', PATH)
_spec = importlib.util.spec_from_loader('aipbx_vpn', _loader)
vpn = importlib.util.module_from_spec(_spec)
_loader.exec_module(vpn)

KEY = 'YAnz5TF+lXXJte14tji3zlMNq+hd2rYUIgJBgB3fBmk='
PUB = 'xTIBA5rboUvnH4htodjb6e697QjLERt1NAB4mZqp8Dg='
PEM = '-----BEGIN CERTIFICATE-----\nMIIBszCCAVmgAwIBAgIUQ0xvY2FsVGVzdENlcnRpZmljYXRl\n-----END CERTIFICATE-----'
PRIV = '-----BEGIN PRIVATE KEY-----\nMIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQg\n-----END PRIVATE KEY-----'


def wg(extra_iface='', extra_peer='', allowed='192.168.50.0/24'):
    return f"""[Interface]
PrivateKey = {KEY}
Address = 10.50.0.2/32
{extra_iface}

[Peer]
PublicKey = {PUB}
Endpoint = vpn.example.com:51820
AllowedIPs = {allowed}
{extra_peer}
"""


def ovpn(extra=''):
    return f"""client
dev tun
proto udp
remote vpn.example.com 1194
nobind
remote-cert-tls server
{extra}
<ca>
{PEM}
</ca>
<cert>
{PEM}
</cert>
<key>
{PRIV}
</key>
"""


class WireGuardProfile(unittest.TestCase):
    def test_good_profile(self):
        profile, ignored = vpn.parse_wg_profile(wg('DNS = 1.1.1.1'))
        self.assertEqual(profile['addresses'], ['10.50.0.2/32'])
        self.assertEqual(profile['peers'][0]['host'], 'vpn.example.com')
        self.assertEqual(ignored, ['dns'], 'DNS would change the name servers of the whole PBX')

    def test_commands_refused(self):
        for line in ('PostUp = id > /tmp/pwned', 'PreUp = id', 'PostDown = id', 'PreDown = id', 'SaveConfig = true',
                     'Table = off', 'FwMark = 1', 'postup=id', 'POSTUP = id'):
            with self.subTest(line=line), self.assertRaises(vpn.Refused):
                vpn.parse_wg_profile(wg(line))

    def test_comment_is_not_a_way_in(self):
        profile, _ = vpn.parse_wg_profile(wg('# PostUp = id'))
        self.assertNotIn('postup', profile)

    def test_newline_cannot_be_smuggled_into_generated_file(self):
        bad = wg().replace('Endpoint = vpn.example.com:51820', 'Endpoint = vpn.example.com\nPostUp=id:51820')
        with self.assertRaises(vpn.Refused):
            vpn.parse_wg_profile(bad)

    def test_bad_values(self):
        for text in (wg().replace(KEY, 'nope'), wg().replace(PUB, 'nope'),
                     wg().replace('vpn.example.com:51820', 'a;id:51820'),
                     wg().replace('vpn.example.com:51820', '$(id):51820'),
                     wg().replace('10.50.0.2/32', '$(id)'), wg().replace('192.168.50.0/24', '$(id)'),
                     'not a config', ''):
            with self.subTest(text=text[:30]), self.assertRaises(vpn.Refused):
                vpn.parse_wg_profile(text)

    def test_default_route_is_not_taken_from_the_profile(self):
        profile, _ = vpn.parse_wg_profile(wg(allowed='0.0.0.0/0, ::/0'))
        self.assertEqual(vpn.wg_routes_from_profile(profile), [])
        profile, _ = vpn.parse_wg_profile(wg(allowed='0.0.0.0/1, 128.0.0.0/1, 192.168.50.0/24'))
        self.assertEqual(vpn.wg_routes_from_profile(profile), ['192.168.50.0/24'])

    def test_route_must_fit_allowed_ips(self):
        profile, _ = vpn.parse_wg_profile(wg(allowed='0.0.0.0/0'))
        vpn.check_routes_in_profile(profile, ['192.168.9.0/24'])
        profile, _ = vpn.parse_wg_profile(wg())
        with self.assertRaises(vpn.Refused):
            vpn.check_routes_in_profile(profile, ['192.168.9.0/24'])

    def test_generated_file_holds_only_known_settings(self):
        profile, _ = vpn.parse_wg_profile(wg('MTU = 1400'))
        text = vpn.wg_conf_tunnel({'id': 3, 'profile': profile})
        keys = {l.split('=')[0].strip() for l in text.splitlines() if '=' in l}
        self.assertLessEqual(keys, {'PrivateKey', 'ListenPort', 'PublicKey', 'PresharedKey', 'Endpoint', 'AllowedIPs', 'PersistentKeepalive'})


class OpenVpnProfile(unittest.TestCase):
    def test_good_profile(self):
        profile, _ = vpn.parse_ovpn_profile(ovpn('cipher AES-256-GCM\nverb 4\nkeepalive 10 60'))
        self.assertEqual(profile['remotes'], [{'host': 'vpn.example.com', 'port': 1194}])
        self.assertIn(['cipher', 'AES-256-GCM'], profile['opts'])

    def test_common_settings_pass(self):
        for line in ('tls-version-min 1.2', 'tls-version-min 1.2 or-highest', 'data-ciphers AES-256-GCM:AES-128-GCM:CHACHA20-POLY1305',
                     'auth SHA256', 'resolv-retry infinite', 'comp-lzo no', 'reneg-sec 0', 'explicit-exit-notify 2', 'key-direction 1',
                     'verify-x509-name server_abc name', 'ignore-unknown-option block-outside-dns', 'block-outside-dns', 'tun-mtu 1500'):
            with self.subTest(line=line):
                vpn.parse_ovpn_profile(ovpn(line))

    def test_our_own_device_profile_is_accepted(self):
        state = {'server': {'type': 'ovpn', 'port': 1194, 'proto': 'udp', 'net': '10.99.0.0/24', 'endpoint': 'pbx.example.com'}}
        def fake(path):
            return PRIV if path.endswith('.key') and 'tls' not in path else ('-----BEGIN OpenVPN Static key V1-----\nabcdef0123456789abcdef\n-----END OpenVPN Static key V1-----' if 'tls' in path else PEM)
        with mock.patch.object(vpn, 'read_file', side_effect=fake):
            text = vpn.ovpn_profile_peer(state, {'name': 'x', 'cn': 'peer-1'})
        vpn.parse_ovpn_profile(text)
        with mock.patch.object(vpn, 'read_file', return_value=KEY), mock.patch.object(vpn, 'wg_server_keys', return_value=(KEY, PUB)):
            text = vpn.wg_profile_peer({'server': {**state['server']}}, {'id': 1, 'name': 'x', 'ip': '10.99.0.2', 'psk': KEY})
        vpn.parse_wg_profile(text)

    def test_yealink_tar_has_vpn_cnf_and_keys(self):
        import io
        import tarfile
        state = {'server': {'type': 'ovpn', 'port': 1194, 'proto': 'udp', 'net': '10.99.0.0/24', 'endpoint': 'pbx.example.com'}}
        with mock.patch.object(vpn, 'read_file', side_effect=lambda path: 'DATA ' + os.path.basename(path)):
            raw = vpn.yealink_tar_peer(state, {'name': 'desk 1', 'cn': 'peer-7'})
        with tarfile.open(fileobj=io.BytesIO(raw)) as tar:
            names = tar.getnames()
            files = {n: tar.extractfile(n).read().decode() for n in names if tar.getmember(n).isfile()}
        self.assertEqual(names, ['./keys', './vpn.cnf', './keys/ca.crt', './keys/client.crt', './keys/client.key', './keys/ta.key'])
        self.assertEqual(files['./keys/client.key'], 'DATA peer-7.key\n')
        self.assertEqual(files['./keys/ta.key'], 'DATA tls-crypt.key\n')
        cnf = files['./vpn.cnf']
        for line in ('remote pbx.example.com 1194', 'proto udp', 'tls-crypt /config/openvpn/keys/ta.key',
                     'key /config/openvpn/keys/client.key', 'ignore-unknown-option data-ciphers'):
            self.assertIn(line + '\n', cnf)
        self.assertLess(cnf.index('ignore-unknown-option data-ciphers'), cnf.index('data-ciphers AES'))

    def test_commands_and_file_access_refused(self):
        for line in ('up /tmp/x.sh', 'down /tmp/x.sh', 'script-security 2', 'plugin /tmp/x.so', 'route-up /tmp/x',
                     'route-pre-down /tmp/x', 'ipchange /tmp/x', 'tls-verify /tmp/x', 'tls-export-cert /tmp',
                     'config /etc/shadow', 'ca /etc/shadow', 'cert /etc/shadow', 'key /etc/shadow', 'tls-auth /etc/shadow 1',
                     'log /etc/cron.d/x', 'log-append /etc/cron.d/x', 'status /etc/cron.d/x', 'writepid /etc/cron.d/x', 'cd /tmp',
                     'management 0.0.0.0 7505', 'daemon', 'dev-type tap', 'dev tap0', 'http-proxy evil 80', 'socks-proxy evil 80', 'askpass /etc/shadow',
                     'learn-address /tmp/x', 'client-connect /tmp/x', 'auth-user-pass-verify /tmp/x via-file', 'iproute /tmp/x', 'tmp-dir /tmp',
                     'chroot /tmp', 'replay-persist /etc/x', 'ifconfig 1.1.1.1 2.2.2.2', 'UP /tmp/x', '"up" /tmp/x', 'u"p" /tmp/x'):
            with self.subTest(line=line):
                # UP is not OpenVPN's option either; every spelling ends the same way.
                with self.assertRaises(vpn.Refused):
                    vpn.parse_ovpn_profile(ovpn(line))

    def test_quoted_name_cannot_slip_by(self):
        with self.assertRaises(vpn.Refused):
            vpn.parse_ovpn_profile(ovpn('verb"\nup /tmp/x"'))

    def test_inline_blocks(self):
        with self.assertRaises(vpn.Refused):
            vpn.parse_ovpn_profile(ovpn('<connection>\nremote evil\n</connection>'))
        with self.assertRaises(vpn.Refused, msg='not closed'):
            vpn.parse_ovpn_profile(ovpn().replace('</key>', ''))
        with self.assertRaises(vpn.Refused, msg='not a key'):
            vpn.parse_ovpn_profile(ovpn().replace(PRIV, 'up /tmp/x'))

    def test_a_block_cannot_end_early_and_add_options(self):
        text = ovpn().replace(PRIV, PRIV + '\n</key>\nup /tmp/x\n<key>\n' + PRIV)
        with self.assertRaises(vpn.Refused):
            vpn.parse_ovpn_profile(text)

    def test_text_around_a_certificate_is_dropped(self):
        profile, _ = vpn.parse_ovpn_profile(ovpn().replace(PEM, 'Certificate:\n  up /tmp/x\n' + PEM, 1))
        self.assertNotIn('up /tmp/x', profile['inline']['ca'])

    def test_password_protected_key_refused(self):
        with self.assertRaises(vpn.Refused):
            vpn.parse_ovpn_profile(ovpn().replace('PRIVATE KEY', 'ENCRYPTED PRIVATE KEY'))

    def test_generated_file(self):
        profile, ignored = vpn.parse_ovpn_profile(ovpn('redirect-gateway def1\ndhcp-option DNS 1.1.1.1\nroute 8.8.8.0 255.255.255.0'))
        self.assertEqual(sorted(ignored), ['dhcp-option', 'redirect-gateway'])
        self.assertEqual(profile['routes'], ['8.8.8.0/24'])
        text = vpn.ovpn_conf_tunnel({'id': 7, 'profile': profile, 'routes': ['192.168.50.0/24']})
        self.assertIn('dev aipbxc7', text)
        self.assertIn('route-nopull', text, 'a server must not be able to push the default route')
        self.assertIn('script-security 1', text)
        self.assertIn('route 192.168.50.0 255.255.255.0', text)
        self.assertNotIn('redirect-gateway', text)
        self.assertNotIn('8.8.8.0', text)

    def test_login_file_is_never_used(self):
        profile, _ = vpn.parse_ovpn_profile(ovpn('auth-user-pass /etc/shadow'))
        self.assertTrue(profile['login'])
        text = vpn.ovpn_conf_tunnel({'id': 7, 'profile': profile, 'routes': []})
        self.assertNotIn('/etc/shadow', text)
        self.assertIn('auth-user-pass ' + vpn.priv('run', 't7.auth'), text)

    def test_login_inside_the_profile(self):
        profile, _ = vpn.parse_ovpn_profile(ovpn('<auth-user-pass>\nuser1\nsecret pass\n</auth-user-pass>'))
        self.assertTrue(profile['login'])
        self.assertEqual(profile['credentials'], ['user1', 'secret pass'])
        self.assertNotIn('secret pass', vpn.ovpn_conf_tunnel({'id': 7, 'profile': profile, 'routes': []}))
        for bad in ('<auth-user-pass>\nonly-one\n</auth-user-pass>', '<auth-user-pass>\na\nb\nc\n</auth-user-pass>'):
            with self.subTest(bad=bad), self.assertRaises(vpn.Refused):
                vpn.parse_ovpn_profile(ovpn(bad))

    def test_profile_routes(self):
        profile, ignored = vpn.parse_ovpn_profile(ovpn('route 192.168.5.0 255.255.255.0\nroute 10.1.2.3\nroute 0.0.0.0 0.0.0.0\nroute 0.0.0.0 128.0.0.0\nroute evil x\nroute 212.1.1.1 255.255.255.255 net_gateway\nroute 172.16.0.0 255.255.0.0 vpn_gateway'))
        self.assertEqual(profile['routes'], ['192.168.5.0/24', '10.1.2.3/32', '172.16.0.0/16'])
        self.assertEqual(ignored.count('route'), 4)

    def test_login_profile(self):
        profile, _ = vpn.parse_ovpn_profile(ovpn('auth-user-pass').replace(f'<cert>\n{PEM}\n</cert>\n<key>\n{PRIV}\n</key>\n', ''))
        self.assertTrue(profile['login'])
        text = vpn.ovpn_conf_tunnel({'id': 7, 'profile': profile, 'routes': []})
        self.assertIn('auth-user-pass ' + vpn.priv('run', 't7.auth'), text)

    def test_tampered_state_rejected_by_ovpn_conf_tunnel(self):
        import copy
        base_profile, _ = vpn.parse_ovpn_profile(ovpn())

        tampered_up = copy.deepcopy(base_profile)
        tampered_up['opts'].append(['up', '/bin/sh'])
        with self.assertRaises(vpn.Refused):
            vpn.ovpn_conf_tunnel({'id': 7, 'profile': tampered_up, 'routes': []})

        tampered_nl = copy.deepcopy(base_profile)
        tampered_nl['opts'].append(['cipher', 'AES-256-GCM\nup /bin/sh'])
        with self.assertRaises(vpn.Refused):
            vpn.ovpn_conf_tunnel({'id': 7, 'profile': tampered_nl, 'routes': []})

        tampered_proto = copy.deepcopy(base_profile)
        tampered_proto['proto'] = 'udp\nup /bin/sh'
        with self.assertRaises(vpn.Refused):
            vpn.ovpn_conf_tunnel({'id': 7, 'profile': tampered_proto, 'routes': []})

        tampered_remote = copy.deepcopy(base_profile)
        tampered_remote['remotes'] = [{'host': 'vpn.example.com\nup /bin/sh', 'port': 1194}]
        with self.assertRaises(vpn.Refused):
            vpn.ovpn_conf_tunnel({'id': 7, 'profile': tampered_remote, 'routes': []})

        tampered_inline = copy.deepcopy(base_profile)
        tampered_inline['inline']['ca'] = PEM + '\n</ca>\nup /bin/sh\n'
        with self.assertRaises(vpn.Refused):
            vpn.ovpn_conf_tunnel({'id': 7, 'profile': tampered_inline, 'routes': []})

        tampered_enc = copy.deepcopy(base_profile)
        tampered_enc['inline']['key'] = PRIV.replace('PRIVATE KEY', 'ENCRYPTED PRIVATE KEY')
        with self.assertRaises(vpn.Refused):
            vpn.ovpn_conf_tunnel({'id': 7, 'profile': tampered_enc, 'routes': []})

        tampered_route = copy.deepcopy(base_profile)
        with self.assertRaises(vpn.Refused):
            vpn.ovpn_conf_tunnel({'id': 7, 'profile': tampered_route, 'routes': ['0.0.0.0/0']})


class Values(unittest.TestCase):
    def test_names(self):
        self.assertEqual(vpn.valid_name('  Mahir laptop '), 'Mahir laptop')
        for bad in ('', '../x', 'a;b', '$(id)', 'a\nb', 'x' * 41):
            with self.subTest(bad=bad), self.assertRaises(vpn.Refused):
                vpn.valid_name(bad)

    def test_hosts(self):
        self.assertEqual(vpn.valid_host('vpn.example.com'), 'vpn.example.com')
        self.assertEqual(vpn.valid_host('1.2.3.4'), '1.2.3.4')
        for bad in ('', '-x', 'a b', 'a;b', 'a\nb', '$(id)'):
            with self.subTest(bad=bad), self.assertRaises(vpn.Refused):
                vpn.valid_host(bad)

    def test_args(self):
        self.assertEqual(vpn.parse_args(['id=3'], {'id'}), {'id': '3'})
        with self.assertRaises(vpn.Refused):
            vpn.parse_args(['evil=3'], {'id'})


class Routes(unittest.TestCase):
    """The tunnel must not take the PBX's own networks or its default route."""
    ROUTES = [(ipaddress.IPv4Network('10.42.3.0/24'), 'ens192'), (ipaddress.IPv4Network('10.77.0.0/24'), 'tun0')]

    def setUp(self):
        p = mock.patch.object(vpn, 'connected_networks', return_value=self.ROUTES)
        p.start()
        self.addCleanup(p.stop)

    def state(self, **kw):
        return {'server': {'type': 'off', 'net': '10.99.0.0/24'}, 'tunnels': [], **kw}

    def test_default_and_near_default_refused(self):
        for r in ('0.0.0.0/0', '0.0.0.0/1', '128.0.0.0/1', '1.0.0.0/7'):
            with self.subTest(r=r), self.assertRaises(vpn.Refused):
                vpn.valid_routes(r, self.state())

    def test_network_in_use_refused(self):
        for r in ('10.0.0.0/8', '10.42.3.0/24', '10.42.3.80/32', '10.77.0.0/16'):
            with self.subTest(r=r), self.assertRaises(vpn.Refused):
                vpn.valid_routes(r, self.state())

    def test_good(self):
        self.assertEqual(vpn.valid_routes('192.168.50.0/24, 172.16.1.5/32 192.168.50.0/24', self.state()), ['192.168.50.0/24', '172.16.1.5/32'])

    def test_overlap_with_vpn_server_and_other_connections(self):
        s = self.state(server={'type': 'wg', 'net': '10.99.0.0/24'})
        with self.assertRaises(vpn.Refused):
            vpn.valid_routes('10.99.0.0/25', s)
        s = self.state(tunnels=[{'id': 1, 'name': 'a', 'routes': ['192.168.50.0/24']}])
        with self.assertRaises(vpn.Refused):
            vpn.valid_routes('192.168.50.0/24', s)
        self.assertEqual(vpn.valid_routes('192.168.50.0/24', s, skip_tunnel=1), ['192.168.50.0/24'], 'a connection may keep its own networks')

    def test_endpoint_inside_tunnel_refused(self):
        with self.assertRaises(vpn.Refused):
            vpn.check_endpoint_outside('192.168.50.9', ['192.168.50.0/24'])
        vpn.check_endpoint_outside('192.168.51.9', ['192.168.50.0/24'])


class ServerFiles(unittest.TestCase):
    def state(self, kind='wg'):
        return {'server': {'type': kind, 'port': 1194, 'proto': 'udp', 'net': '10.99.0.0/24', 'endpoint': 'pbx.example.com', 'peers': {'wg': [], 'ovpn': []}}, 'tunnels': []}

    def test_openvpn_server_needs_a_known_device(self):
        text = vpn.ovpn_conf_server(self.state('ovpn'))
        for needed in ('ccd-exclusive', 'verify-client-cert require', 'script-security 1', 'tls-crypt '):
            self.assertIn(needed, text)
        for never in ('client-to-client', 'redirect-gateway', 'push '):
            self.assertNotIn(never, text)

    def test_peer_reaches_only_the_server(self):
        with mock.patch.object(vpn, 'read_file', return_value='KEY\n'), mock.patch.object(vpn, 'wg_server_keys', return_value=('s', 'PUB')):
            text = vpn.wg_profile_peer(self.state(), {'id': 1, 'name': 'x', 'ip': '10.99.0.2', 'psk': 'P'})
        self.assertIn('AllowedIPs = 10.99.0.1/32', text)

    def test_tcp_has_no_exit_notify(self):
        s = self.state('ovpn')
        s['server']['proto'] = 'tcp'
        text = vpn.ovpn_conf_server(s)
        self.assertIn('proto tcp-server', text)
        self.assertNotIn('explicit-exit-notify', text)

    def test_address_allocation(self):
        s = self.state()['server']
        s['peers']['wg'] = [{'ip': '10.99.0.2'}]
        self.assertEqual(vpn.free_ip(s, 'wg'), '10.99.0.3')

    def test_wg_conf_tunnel_revalidates_tampered_state_and_brackets_ipv6(self):
        profile, _ = vpn.parse_wg_profile(wg())
        profile['peers'][0]['host'] = '2001:db8::1'
        rendered = vpn.wg_conf_tunnel({'id': 2, 'profile': profile})
        self.assertIn('Endpoint = [2001:db8::1]:51820', rendered)

        tampered = {**profile, 'private': KEY + '\nPostUp = id'}
        with self.assertRaises(vpn.Refused):
            vpn.wg_conf_tunnel({'id': 2, 'profile': tampered})

    def test_wg_up_rejects_broad_routes_and_bad_iface(self):
        with self.assertRaises(vpn.Refused):
            vpn._runtime.wg_up('eth0', '/dev/null', ['10.99.0.1/24'], [], run_fn=lambda *a, **k: '', read_file_fn=lambda *_: '')
        with self.assertRaises(vpn.Refused):
            vpn._runtime.wg_up('aipbxc1', '/dev/null', ['10.99.0.1/24'], ['0.0.0.0/0'], run_fn=lambda *a, **k: '', read_file_fn=lambda *_: '')

    def test_reconcile_ovpn_peers_removes_orphaned_ccd_and_certs(self):
        import tempfile
        with tempfile.TemporaryDirectory() as td:
            with mock.patch.object(vpn, 'STATE_DIR', td), \
                 mock.patch.object(vpn, 'is_active', return_value=True), \
                 mock.patch.object(vpn, 'ovpn_kick') as kick:
                vpn.ensure_dirs()
                vpn.write_private(vpn.priv('ovpn', 'ccd', 'peer-9-orphan'), 'ifconfig-push 10.99.0.9 255.255.255.0\n')
                vpn.write_private(vpn.priv('ovpn', 'peer-9-orphan.crt'), 'CERT')
                vpn.write_private(vpn.priv('ovpn', 'peer-9-orphan.key'), 'KEY')
                s = self.state('ovpn')
                s['server']['peers']['ovpn'] = [{'id': 1, 'name': 'active', 'ip': '10.99.0.2', 'cn': 'peer-1-valid'}]
                vpn.reconcile_ovpn_peers(s)
                self.assertTrue(os.path.exists(vpn.priv('ovpn', 'ccd', 'peer-1-valid')))
                self.assertFalse(os.path.exists(vpn.priv('ovpn', 'ccd', 'peer-9-orphan')))
                self.assertFalse(os.path.exists(vpn.priv('ovpn', 'peer-9-orphan.crt')))
                self.assertFalse(os.path.exists(vpn.priv('ovpn', 'peer-9-orphan.key')))
                kick.assert_called_once_with('peer-9-orphan')


class NothingForwards(unittest.TestCase):
    def test_no_forwarding_or_nat_in_the_helper(self):
        with open(PATH) as f:
            code = f.read()
        for word in ('ip_forward', 'masquerade', 'MASQUERADE', '--add-forward'):
            self.assertNotIn(word, code)


class Tailscale(unittest.TestCase):
    def setUp(self):
        import tempfile
        self.dir = tempfile.TemporaryDirectory()
        self.addCleanup(self.dir.cleanup)
        self.calls = []
        for target, value in ((vpn, {'STATE_DIR': self.dir.name, 'stop_unit': self.note('stop'), 'fw_bind': self.note('bind'),
                                     'fw_unbind': self.note('unbind'), 'ts_fw_port': self.note('port'), 'start_unit': self.note('start'),
                                     'connected_networks': lambda *_: [], 'check_port_free': lambda *_: None, 'is_active': lambda *_: True}),
                              (vpn._ts, {'guard': self.note('guard'), 'installed': lambda: True, 'foreign': lambda: False,
                                         'wait_socket': lambda *_: None})):
            for name, fake in value.items():
                patcher = mock.patch.object(target, name, fake)
                patcher.start()
                self.addCleanup(patcher.stop)
        vpn.ensure_dirs()

    def note(self, what):
        return lambda *a, **_: self.calls.append((what, *a))

    def connect(self, rc=0, key='made-up-key-for-tests', args=('host=pbx', 'manage=0'), err=''):
        """Runs ts-connect with a client that answers rc; returns the arguments it was called with."""
        seen = []

        def client(_priv, *a, **_):
            seen.extend(a)
            path = next((x.split('file:')[1] for x in a if x.startswith('--auth-key=')), None)
            if path:
                self.assertEqual(vpn.read_file(path).strip(), key)
                self.assertEqual(os.stat(path).st_mode & 0o077, 0)
                if rc:
                    vpn.write_private(vpn.priv('ts', 'tailscaled.state'), 'signed out')
            return mock.Mock(returncode=rc, stdout='', stderr=err)
        with mock.patch.object(vpn._ts, 'client', client), mock.patch.object(vpn, 'read_stdin_json', return_value={'key': key}):
            vpn.cmd_ts_connect(list(args))
        return seen

    def everything_on_disk(self):
        out = ''
        for root, _, files in os.walk(self.dir.name):
            for f in files:
                with open(os.path.join(root, f)) as fh:
                    out += fh.read()
        return out

    def test_the_pbx_keeps_its_own_dns_routes_and_firewall(self):
        flags = self.connect()
        for flag in ('--accept-dns=false', '--accept-routes=false', '--netfilter-mode=off', '--ssh=false',
                     '--advertise-exit-node=false', '--advertise-routes=', '--exit-node=', '--reset',
                     '--auto-update=false', '--webclient=false'):
            self.assertIn(flag, flags)

    def test_key_is_not_kept_nor_passed_on_the_command_line(self):
        self.assertNotIn('made-up-key', ' '.join(self.connect()))
        self.assertNotIn('made-up-key', self.everything_on_disk())
        self.assertFalse(os.path.exists(vpn.priv('run', 'ts.key')))

    def test_first_sign_in_that_fails_leaves_nothing(self):
        with self.assertRaises(vpn.Refused) as e:
            self.connect(rc=1, err='bad made-up-key-for-tests')
        self.assertNotIn('made-up-key', str(e.exception))
        self.assertNotIn('tailscale', vpn.load_state())
        self.assertFalse(os.path.exists(vpn.priv('ts')))
        self.assertIn(('guard', False), self.calls)

    def test_wrong_key_does_not_sign_a_working_node_out(self):
        self.connect()
        vpn.write_private(vpn.priv('ts', 'tailscaled.state'), 'identity')
        with self.assertRaises(vpn.Refused):
            self.connect(rc=1)
        self.assertEqual(vpn.read_file(vpn.priv('ts', 'tailscaled.state')), 'identity')
        self.assertTrue(vpn.load_state()['tailscale']['enabled'])
        self.assertEqual(self.calls[-1][0], 'start')

    def test_bad_values(self):
        for args, key in ((('host=a b',), 'k' * 20), (('host=-a',), 'k' * 20), (('host=a', 'server=ftp://x'), 'k' * 20),
                          (('host=a', 'server=http://hs.example.com'), 'k' * 20),
                          (('host=a', 'server=https://x.example.com/path'), 'k' * 20), (('host=a', 'server=https://u@x.example.com'), 'k' * 20),
                          (('host=a', 'server=https://$(id)'), 'k' * 20), (('host=a', 'manage=2'), 'k' * 20), (('host=a', 'x=1'), 'k' * 20),
                          (('host=a',), 'short'), (('host=a',), 'k' * 20 + '\nx'), (('host=a',), 'file:/etc/shadow-xxxxxxxx')):
            with self.subTest(args=args, key=key), self.assertRaises(vpn.Refused):
                self.connect(key=key, args=args)
            self.assertNotIn('tailscale', vpn.load_state())

    def test_control_server_changes_only_after_signing_out(self):
        self.connect(args=('host=a', 'server=https://hs.example.com:8443/'))
        self.assertEqual(vpn.load_state()['tailscale']['login_server'], 'https://hs.example.com:8443')
        with self.assertRaises(vpn.Refused):
            self.connect(args=('host=a',))

    def test_a_tailscale_of_the_server_is_left_alone(self):
        with mock.patch.object(vpn._ts, 'foreign', lambda: True):
            for call in (self.connect, lambda: vpn.cmd_ts_install([])):
                with self.assertRaises(vpn.Refused):
                    call()
        self.assertEqual(self.calls, [])

    def test_range_in_use_is_refused_and_then_reserved(self):
        lan = [(ipaddress.IPv4Network('100.72.0.0/16'), 'eth0')]
        with mock.patch.object(vpn, 'connected_networks', lambda *_: lan), self.assertRaises(vpn.Refused):
            self.connect()
        self.connect()
        with self.assertRaises(vpn.Refused):
            vpn.valid_routes('100.64.5.0/24', vpn.load_state())

    def test_ssh_only_on_request(self):
        self.connect()
        bind = [c for c in self.calls if c[0] == 'bind'][-1]
        self.assertEqual(bind[2], 'aipbx-vpnt')
        self.assertNotIn('22/tcp', bind[3])
        vpn.cmd_ts_set(['manage=1'])
        bind = [c for c in self.calls if c[0] == 'bind'][-1]
        self.assertEqual(bind[2], 'aipbx-vpntm')
        self.assertIn('22/tcp', bind[3])

    def test_logout_forgets_the_identity(self):
        self.connect()
        vpn.write_private(vpn.priv('ts', 'tailscaled.state'), 'identity')
        with mock.patch.object(vpn._ts, 'client', return_value=mock.Mock(returncode=0)), mock.patch('builtins.print'):
            vpn.cmd_ts_logout([])
        self.assertNotIn('identity', self.everything_on_disk())
        self.assertNotIn('tailscale', vpn.load_state())

    def test_reapply_without_the_package_says_so_and_never_touches_an_unused_server(self):
        vpn.save_state(vpn.load_state())
        vpn.apply_ts(vpn.load_state())
        self.assertEqual(self.calls, [])
        state = {**vpn.load_state(), 'tailscale': {'enabled': True, 'hostname': 'a'}}
        with mock.patch.object(vpn._ts, 'installed', lambda: False), self.assertRaises(vpn.Refused) as e:
            vpn.apply_ts(state)
        self.assertIn('ts-install', str(e.exception))

    def test_only_the_identity_is_outside_run(self):
        args = vpn._ts.daemon_args(vpn.priv)
        self.assertIn(f'--statedir={self.dir.name}/run/ts', args)
        self.assertIn(f'--state={self.dir.name}/ts/tailscaled.state', args)
        self.assertIn('--encrypt-state=false', args)
        self.assertIn('--no-logs-no-support', args)
        env = vpn._ts.daemon_env(vpn.priv, {})
        self.assertEqual(env['TS_LOGS_DIR'], f'{self.dir.name}/run/ts')
        self.assertEqual(env['TS_SSH_DISABLE_FORWARDING'], '1')

    def test_status_summary(self):
        out = vpn._ts.summarize({'BackendState': 'Running', 'TailscaleIPs': ['100.64.0.2', 'fd7a::2'],
                                 'Self': {'Online': True, 'KeyExpiry': '2027-01-02T03:04:05Z'}, 'Peer': {
            'a': {'HostName': 'z', 'Online': True, 'CurAddr': '1.2.3.4:5', 'TailscaleIPs': ['fd7a::3', '100.64.0.3']},
            'b': {'HostName': 'b', 'Online': True, 'Active': True, 'CurAddr': '', 'Relay': 'mad'},
            'c': {'HostName': 'a', 'Online': False}, 'd': {'HostName': 'y', 'Online': True}}})
        self.assertEqual([(p['name'], p['path']) for p in out['peers']], [('b', 'relay'), ('y', 'idle'), ('z', 'direct'), ('a', 'offline')])
        self.assertEqual((out['address'], out['online'], out['key_expiry']), ('100.64.0.2', True, 1798859045))
        self.assertEqual(vpn._ts.summarize({})['peers'], [])

    def test_apt_source(self):
        url, line = vpn._ts.apt_source('ID=ubuntu\nVERSION_CODENAME=resolute\n')
        self.assertEqual(url, 'https://pkgs.tailscale.com/stable/ubuntu/resolute.noarmor.gpg')
        self.assertIn('signed-by=', line)
        for bad in ('ID=fedora\nVERSION_CODENAME=x\n', 'ID=ubuntu\nVERSION_CODENAME=../x\n', ''):
            with self.assertRaises(vpn.Refused):
                vpn._ts.apt_source(bad)

    def test_failed_install_cleans_up_apt_files(self):
        keyring = os.path.join(self.dir.name, 'tailscale-archive-keyring.gpg')
        source_path = os.path.join(self.dir.name, 'tailscale.list')

        def fake_run(cmd):
            if cmd[0] == 'curl':
                out_path = cmd[cmd.index('-o') + 1]
                with open(out_path, 'w') as fh:
                    fh.write('fake-key')

        with mock.patch.object(vpn._ts, 'installed', lambda: False), \
             mock.patch.object(vpn._ts, 'package_unit_masked', lambda: False), \
             mock.patch.object(vpn._ts.subprocess, 'run', return_value=mock.Mock(returncode=100, stdout='', stderr='404 Not Found')):
            with self.assertRaises(vpn.Refused):
                vpn._ts.install(fake_run, lambda _: 'ID=ubuntu\nVERSION_CODENAME=resolute\n',
                                keyring=keyring, source_path=source_path)
        self.assertFalse(os.path.exists(source_path))
        self.assertFalse(os.path.exists(source_path + '.new'))
        self.assertFalse(os.path.exists(keyring))
        self.assertFalse(os.path.exists(keyring + '.new'))


class FirewallPortalPort(unittest.TestCase):
    def test_custom_portal_port_added_only_to_portal_zones(self):
        import tempfile
        with tempfile.TemporaryDirectory() as td:
            conf = os.path.join(td, 'portal-port.conf')
            self.assertIsNone(vpn._firewall.configured_portal_port(conf))
            with open(conf, 'w') as fh:
                fh.write('server {\n    listen 8444;\n    listen [::]:8444;\n}\n')
            self.assertEqual(vpn._firewall.configured_portal_port(conf), 8444)

            for z, base in (
                (vpn.ZONE_SERVER, vpn.SERVER_ZONE_PORTS),
                (vpn.ZONE_MANAGED, vpn.MANAGED_ZONE_PORTS),
                (vpn.ZONE_TS, vpn.SERVER_ZONE_PORTS),
                (vpn.ZONE_TS_MANAGED, vpn.TS_MANAGED_ZONE_PORTS),
            ):
                eff = vpn._firewall.effective_zone_ports(z, base, conf_path=conf)
                self.assertIn('8444/tcp', eff, z)

            client_eff = vpn._firewall.effective_zone_ports(vpn.ZONE_CLIENT, vpn.CLIENT_ZONE_PORTS, conf_path=conf)
            self.assertNotIn('8444/tcp', client_eff, 'unmanaged VPN client zone must not open the portal port')

            cmds = []
            def fake_run(cmd, **_kw):
                cmds.append(cmd)
                # Simulate zone already existing without 8444/tcp opened yet.
                if '--get-target' in cmd:
                    return mock.Mock(returncode=0)
                if '--query-port=8444/tcp' in cmd:
                    return mock.Mock(returncode=1)
                return mock.Mock(returncode=0)

            with mock.patch.object(vpn._firewall.subprocess, 'run', side_effect=fake_run):
                vpn._firewall.fw_ensure_zone(vpn.ZONE_TS, vpn.SERVER_ZONE_PORTS, conf_path=conf)
            self.assertIn(['firewall-cmd', '--zone=aipbx-vpnt', '--add-port=8444/tcp'], cmds)
            self.assertIn(['firewall-cmd', '--permanent', '--zone=aipbx-vpnt', '--add-port=8444/tcp'], cmds)


if __name__ == '__main__':
    unittest.main()
