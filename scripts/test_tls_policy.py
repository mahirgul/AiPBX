#!/usr/bin/env python3
"""Unit and boundary tests for optional Post-Quantum Cryptography (PQC) stack."""

import importlib.machinery
import importlib.util
import io
import json
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]


def load_script(mod_name, rel_path):
    loader = importlib.machinery.SourceFileLoader(mod_name, str(ROOT / rel_path))
    spec = importlib.util.spec_from_loader(mod_name, loader)
    module = importlib.util.module_from_spec(spec)
    loader.exec_module(module)
    return module


tls_policy = load_script('aipbx_tls_policy', 'conf/sbin/aipbx-tls-policy')
backup_storage = load_script('aipbx_backup_storage', 'conf/sbin/aipbx-backup-storage')
vpn_helper = load_script('aipbx_vpn', 'conf/sbin/aipbx-vpn')


class TlsPolicyTest(unittest.TestCase):
    def test_render_web_modes_and_rejection(self):
        hybrid = tls_policy.render_web('hybrid')
        self.assertIn('SSLProtocol -all +TLSv1.2 +TLSv1.3', hybrid)
        self.assertIn('X25519MLKEM768:SecP256r1MLKEM768:X25519:prime256v1:secp384r1', hybrid)

        strict = tls_policy.render_web('strict_tls13')
        self.assertIn('SSLProtocol -all +TLSv1.3', strict)
        self.assertNotIn('+TLSv1.2', strict)
        self.assertIn('X25519MLKEM768:SecP256r1MLKEM768', strict)

        classical = tls_policy.render_web('classical')
        self.assertIn('SSLProtocol -all +TLSv1.2 +TLSv1.3', classical)
        self.assertIn('Groups X25519:prime256v1:secp384r1', classical)
        self.assertNotIn('MLKEM', classical)

        for bad in ('', 'unknown', 'hybrid\nInclude /tmp/pwn', '../hybrid', None):
            with self.subTest(mode=bad), self.assertRaises(ValueError):
                tls_policy.render_web(bad)

    def test_render_turns_never_emits_ec_curve_name(self):
        existing = (
            'listening-port=3478\n'
            'tls-listening-port=5349\n'
            'no-tlsv1\n'
            'no-tlsv1_1\n'
            'no-tlsv1_2\n'
            'ec-curve-name=prime256v1\n'
            'stale-nonce=600\n'
        )
        default_cfg = tls_policy.render_turns(existing, 'default')
        self.assertIn('no-tlsv1\n', default_cfg)
        self.assertIn('no-tlsv1_1\n', default_cfg)
        self.assertNotIn('no-tlsv1_2', default_cfg)
        self.assertNotIn('ec-curve-name', default_cfg.lower())

        strict_cfg = tls_policy.render_turns(default_cfg, 'tls13_only')
        self.assertIn('no-tlsv1\n', strict_cfg)
        self.assertIn('no-tlsv1_1\n', strict_cfg)
        self.assertIn('no-tlsv1_2\n', strict_cfg)
        self.assertNotIn('ec-curve-name', strict_cfg.lower())

        with self.assertRaises(ValueError):
            tls_policy.render_turns(existing, 'invalid_mode')

    def test_configure_web_writes_apache_and_nginx_preread_with_rollback(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            apache_dir = root / 'apache'
            apache_dir.mkdir(mode=0o755)
            apache_main = root / 'apache2.conf'
            apache_main.write_text('IncludeOptional /etc/apache2/aipbx/*.conf\n')
            nginx_main = root / 'nginx.conf'
            nginx_main.write_text('events {}\n')
            nginx_stream = root / 'aipbx-stream.conf'
            nginx_stream.write_text('stream {\n    include /etc/nginx/aipbx-stream.d/*.conf;\n}\n')
            nginx_dir = root / 'aipbx-stream.d'

            with patch.object(tls_policy, 'which_bin', side_effect=lambda name, _fb=(): f'/usr/sbin/{name}'), \
                    patch.object(tls_policy.subprocess, 'run') as mock_run:
                res = tls_policy.configure_web(
                    'hybrid',
                    reload=False,
                    apache_dir=apache_dir,
                    apache_main_conf=apache_main,
                    nginx_main_conf=nginx_main,
                    nginx_stream_conf=nginx_stream,
                    nginx_stream_dir=nginx_dir,
                )

            self.assertEqual('hybrid', res['mode'])
            self.assertTrue(res['nginx_preread'])
            self.assertEqual('SSLProtocol -all +TLSv1.2 +TLSv1.3', (apache_dir / 'tls-policy.conf').read_text().splitlines()[1])
            self.assertEqual('preread_buffer_size 32k;', (nginx_dir / '10-tls-preread.conf').read_text().splitlines()[1])
            self.assertEqual([['/usr/sbin/apache2ctl', '-t'], ['/usr/sbin/nginx', '-t', '-q']],
                             [call.args[0] for call in mock_run.call_args_list])

            # If nginx -t fails, both nginx preread and apache drop-in revert cleanly.
            (apache_dir / 'tls-policy.conf').write_text('previous-apache\n')
            (nginx_dir / '10-tls-preread.conf').write_text('previous-nginx\n')
            with patch.object(tls_policy, 'which_bin', side_effect=lambda name, _fb=(): f'/usr/sbin/{name}'), \
                    patch.object(tls_policy.subprocess, 'run', side_effect=[None, subprocess.CalledProcessError(1, 'nginx')]):
                with self.assertRaises(RuntimeError):
                    tls_policy.configure_web(
                        'strict_tls13',
                        reload=False,
                        apache_dir=apache_dir,
                        apache_main_conf=apache_main,
                        nginx_main_conf=nginx_main,
                        nginx_stream_conf=nginx_stream,
                        nginx_stream_dir=nginx_dir,
                    )
            self.assertEqual('previous-apache\n', (apache_dir / 'tls-policy.conf').read_text())
            self.assertEqual('previous-nginx\n', (nginx_dir / '10-tls-preread.conf').read_text())

    def test_configure_turns_and_coturn_installer_invariants(self):
        with tempfile.TemporaryDirectory() as tmp:
            conf = Path(tmp) / 'turnserver.conf'
            conf.write_text('listening-port=3478\nec-curve-name=prime256v1\n')
            conf.chmod(0o640)
            res = tls_policy.configure_turns('tls13_only', reload=False, coturn_conf=conf, tls13_supported=True)
            self.assertTrue(res['applied'])
            text = conf.read_text()
            self.assertIn('no-tlsv1\n', text)
            self.assertIn('no-tlsv1_2\n', text)
            self.assertNotIn('ec-curve-name', text.lower())

            conf.write_text('listening-port=3478\nno-tlsv1\nno-tlsv1_1\n')
            with self.assertRaises(ValueError):
                tls_policy.configure_turns('tls13_only', reload=False, coturn_conf=conf, tls13_supported=False)
            self.assertNotIn('no-tlsv1_2', conf.read_text())

        installer_text = (ROOT / 'scripts/install/12-coturn.sh').read_text()
        self.assertIn('turns_tls_policy', installer_text)
        self.assertIn('sys_settings', installer_text)
        self.assertIn('no-tlsv1_2', installer_text)
        self.assertNotIn('pbx_settings', installer_text)
        for line in installer_text.splitlines():
            if not line.lstrip().startswith('#'):
                self.assertNotIn('ec-curve-name', line)

        webport_text = (ROOT / 'conf/sbin/aipbx-priv.d/webport.sh').read_text()
        self.assertIn('portal-port.conf', webport_text)
        self.assertNotIn('10-tls-preread.conf"', webport_text)

    def test_probe_target_validation_prevents_ssrf_and_parses_openssl(self):
        with tempfile.TemporaryDirectory() as tmp:
            env = Path(tmp) / 'ai-pbx.env'
            env.write_text('PORTAL_DOMAIN=pbx.example.test\n')
            host, port, sni, display = tls_policy.validate_probe_target('127.0.0.1', '443', env_file=env, allowed_ips={'127.0.0.1', '::1'})
            self.assertEqual(('127.0.0.1', 443, 'pbx.example.test', '127.0.0.1'), (host, port, sni, display))

            host2, _, sni2, display2 = tls_policy.validate_probe_target('pbx.example.test', 8443, env_file=env, allowed_ips={'127.0.0.1'})
            self.assertEqual(('127.0.0.1', 8443, 'pbx.example.test', 'pbx.example.test'), (host2, 8443, sni2, display2))

            for bad_host in ('169.254.169.254', '8.8.8.8', 'evil.attacker.example', '-oProxyCommand=id', ''):
                with self.subTest(host=bad_host), self.assertRaises(ValueError):
                    tls_policy.validate_probe_target(bad_host, 443, env_file=env, allowed_ips={'127.0.0.1'})

            for bad_port in ('0', '65536', '443;id', '-1'):
                with self.subTest(port=bad_port), self.assertRaises(ValueError):
                    tls_policy.validate_probe_target('127.0.0.1', bad_port, env_file=env, allowed_ips={'127.0.0.1'})

        parsed_pq = tls_policy.parse_probe_output(
            'New, TLSv1.3, Cipher is TLS_AES_256_GCM_SHA384\n'
            'Protocol: TLSv1.3\n'
            'Cipher: TLS_AES_256_GCM_SHA384\n'
            'Negotiated TLS1.3 group: X25519MLKEM768\n',
            '127.0.0.1',
            443,
        )
        self.assertTrue(parsed_pq['ok'])
        self.assertTrue(parsed_pq['pq_negotiated'])
        self.assertEqual('X25519MLKEM768', parsed_pq['group'])

        parsed_classical = tls_policy.parse_probe_output(
            'Protocol  : TLSv1.3\nCipher    : TLS_AES_256_GCM_SHA384\nNegotiated TLS1.3 group: <NULL>\nPeer Temp Key: X25519, 253 bits\n',
            '127.0.0.1',
            443,
        )
        self.assertTrue(parsed_classical['ok'])
        self.assertFalse(parsed_classical['pq_negotiated'])
        self.assertEqual('X25519', parsed_classical['group'])

        parsed_no_eof_banner = tls_policy.parse_probe_output(
            'Peer Temp Key: X25519, 253 bits\n'
            'New, TLSv1.3, Cipher is TLS_AES_256_GCM_SHA384\n'
            'Protocol: TLSv1.3\n'
            'DONE\n',
            '127.0.0.1',
            443,
        )
        self.assertTrue(parsed_no_eof_banner['ok'])
        self.assertEqual('TLS_AES_256_GCM_SHA384', parsed_no_eof_banner['cipher'])
        self.assertEqual('X25519', parsed_no_eof_banner['group'])

        with patch.object(tls_policy, 'which_bin', return_value='/usr/bin/openssl'), \
                patch.object(tls_policy, 'validate_probe_target', return_value=('127.0.0.1', 443, '', '127.0.0.1')), \
                patch.object(tls_policy.subprocess, 'run') as probe_run:
            probe_run.return_value = subprocess.CompletedProcess(
                ['openssl'], 0, 'Protocol: TLSv1.2\nCipher: ECDHE-RSA-AES256-GCM-SHA384\n', ''
            )
            turns_probe = tls_policy.probe_endpoint('127.0.0.1', 443, alpn='stun.turn')
        self.assertTrue(turns_probe['ok'])
        called_cmd = probe_run.call_args.args[0]
        self.assertNotIn('-ign_eof', called_cmd)
        self.assertEqual('', probe_run.call_args.kwargs.get('input'))

        # Classical fallback when OpenSSL lacks ML-KEM support
        with patch.object(tls_policy, 'which_bin', return_value='/usr/bin/openssl'), \
                patch.object(tls_policy, 'validate_probe_target', return_value=('127.0.0.1', 443, '', '127.0.0.1')), \
                patch.object(tls_policy, 'openssl_capabilities', return_value={'pq_kem_supported': False}), \
                patch.object(tls_policy.subprocess, 'run') as probe_run2:
            probe_run2.return_value = subprocess.CompletedProcess(
                ['openssl'], 0, 'Protocol: TLSv1.3\nCipher: TLS_AES_256_GCM_SHA384\n', ''
            )
            res2 = tls_policy.probe_endpoint('127.0.0.1', 443)
        self.assertTrue(res2['ok'])
        groups_idx = probe_run2.call_args.args[0].index('-groups')
        self.assertEqual(tls_policy.CLASSICAL_GROUPS, probe_run2.call_args.args[0][groups_idx + 1])


class BackupAgeDualKeyTest(unittest.TestCase):
    CLASSICAL_KEY = 'AGE-SECRET-KEY-1' + 'Q' * 58
    PQ_KEY = 'AGE-SECRET-KEY-PQ-1' + 'Q' * 120

    def test_identity_classification_accepts_classical_and_pq(self):
        self.assertEqual('x25519', backup_storage.classify_identity(self.CLASSICAL_KEY))
        self.assertEqual('pq', backup_storage.classify_identity(self.PQ_KEY))
        self.assertEqual('none', backup_storage.classify_identity('AGE-SECRET-KEY-1' + 'Q' * 57))
        self.assertEqual('none', backup_storage.classify_identity('AGE-SECRET-KEY-PQ-1invalid!'))
        self.assertEqual('none', backup_storage.classify_identity('AGE-SECRET-KEY-PQ-1' + 'Q' * 600))

        self.assertRegex(self.CLASSICAL_KEY, backup_storage.IDENTITY)
        self.assertRegex(self.PQ_KEY, backup_storage.IDENTITY)
        self.assertIsNone(backup_storage.IDENTITY.fullmatch('AGE-SECRET-KEY-1' + 'Q' * 57))

    def test_decrypt_reads_longer_pq_keys_from_stdin(self):
        with tempfile.TemporaryDirectory() as tmp:
            work = Path(tmp)
            fake_stdin = type('FakeStdin', (), {'buffer': io.BytesIO((self.PQ_KEY + '\n').encode())})()
            with patch.object(backup_storage, 'age_capability', return_value={'age_version': 'v1.3.0', 'pq_supported': True}), \
                    patch.object(backup_storage.sys, 'stdin', fake_stdin), \
                    patch.object(backup_storage, 'run', side_effect=[b'age1pq1recipient\n', b'']) as run_mock:
                backup_storage.decrypt(work / 'in.age', work / 'out.tar.gz', {}, work)
            identity_file = work / 'identity'
            self.assertEqual(self.PQ_KEY + '\n', identity_file.read_text())
            self.assertEqual('age', run_mock.call_args_list[1].args[0])

    def test_keygen_handles_classical_fallback_and_pq_runtime(self):
        with patch.object(backup_storage, 'age_capability', return_value={'age_version': 'v1.2.1', 'pq_supported': False}), \
                patch.object(backup_storage, 'run', return_value=(
                    f'# public key: age1classicalrecipient\n{self.CLASSICAL_KEY}\n'.encode()
                )):
            classical_res = backup_storage.keygen('auto')
            self.assertEqual('x25519', classical_res['key_type'])
            self.assertFalse(classical_res['pq_supported'])

        with patch.object(backup_storage, 'age_capability', return_value={'age_version': 'v1.2.1', 'pq_supported': False}):
            with self.assertRaises(backup_storage.BackupError):
                backup_storage.keygen('pq')

        with patch.object(backup_storage, 'age_capability', return_value={'age_version': 'v1.3.0', 'pq_supported': True}), \
                patch.object(backup_storage, 'run', return_value=(
                    f'# public key: age1pq1example\n{self.PQ_KEY}\n'.encode()
                )):
            pq_res = backup_storage.keygen('pq')
            self.assertEqual('pq', pq_res['key_type'])
            self.assertTrue(pq_res['pq_supported'])


class VpnPskAndRotateTest(unittest.TestCase):
    PUB_A = 'A' * 42 + 'A='
    PUB_B = 'B' * 42 + 'E='
    PSK_OLD = 'C' * 42 + 'I='
    PSK_NEW = 'D' * 42 + 'M='

    def test_wg_preshared_keys_parser(self):
        stdout = f'{self.PUB_A}\t{self.PSK_OLD}\n{self.PUB_B}\t(none)\n'
        done = subprocess.CompletedProcess(['wg', 'show', 'aipbxs0', 'preshared-keys'], 0, stdout, '')
        with patch.object(vpn_helper.subprocess, 'run', return_value=done):
            parsed = vpn_helper.wg_preshared_keys('aipbxs0')
        self.assertEqual({self.PUB_A: True, self.PUB_B: False}, parsed)

    def test_status_and_rotate_psk_update_conf_state_and_live_peer(self):
        with tempfile.TemporaryDirectory() as tmp:
            state_dir = Path(tmp)
            for sub in ('wg', 'ovpn', 'ovpn/ccd', 'run'):
                (state_dir / sub).mkdir(parents=True)
            (state_dir / 'wg' / 'server.key').write_text(self.PSK_OLD + '\n')
            state = {
                'server': {
                    'type': 'wg', 'port': 51820, 'proto': 'udp', 'net': '10.99.0.0/24',
                    'endpoint': 'vpn.example.test',
                    'peers': {
                        'wg': [{'id': 1, 'name': 'Laptop', 'ip': '10.99.0.2', 'public': self.PUB_A, 'psk': self.PSK_OLD}],
                        'ovpn': [],
                    },
                },
                'tunnels': [],
                'next_id': 2,
            }
            (state_dir / 'state.json').write_text(json.dumps(state))

            with patch.object(vpn_helper, 'STATE_DIR', str(state_dir)), \
                    patch.object(vpn_helper, 'is_active', return_value=True), \
                    patch.object(vpn_helper, 'wg_dump', return_value={}), \
                    patch.object(vpn_helper, 'wg_preshared_keys', return_value={self.PUB_A: True}), \
                    patch.object(vpn_helper, 'wg_server_keys', return_value=('srv_priv', self.PUB_B)), \
                    patch.object(vpn_helper, 'caps', return_value={'wg': True, 'ovpn': True}), \
                    patch.object(vpn_helper._ts, 'status', return_value={}), \
                    patch('sys.stdout', new_callable=io.StringIO) as out:
                vpn_helper.cmd_status([])
            status_payload = json.loads(out.getvalue())
            self.assertTrue(status_payload['server']['peers'][0]['has_psk'])
            self.assertNotIn('psk', status_payload['server']['peers'][0])

            run_calls = []

            def fake_run(args, input_text=None, check=True):
                run_calls.append((args, input_text))
                if args == ['wg', 'genpsk']:
                    return self.PSK_NEW
                if args == ['wg', 'pubkey']:
                    return self.PUB_B
                return ''

            with patch.object(vpn_helper, 'STATE_DIR', str(state_dir)), \
                    patch.object(vpn_helper, 'is_active', return_value=True), \
                    patch.object(vpn_helper, 'run', side_effect=fake_run), \
                    patch('sys.stdout', new_callable=io.StringIO) as rot_out:
                vpn_helper.cmd_peer_rotate_psk(['aipbxs0', self.PUB_A])

            rotated = json.loads(rot_out.getvalue())
            self.assertTrue(rotated['rotated'])
            self.assertTrue(rotated['has_psk'])
            new_state = json.loads((state_dir / 'state.json').read_text())
            self.assertEqual(self.PSK_NEW, new_state['server']['peers']['wg'][0]['psk'])
            self.assertIn(f'PresharedKey = {self.PSK_NEW}', (state_dir / 'run' / 'server.conf').read_text())
            self.assertIn((['wg', 'set', 'aipbxs0', 'peer', self.PUB_A, 'preshared-key', '/dev/stdin'], self.PSK_NEW + '\n'), run_calls)


if __name__ == '__main__':
    unittest.main()
