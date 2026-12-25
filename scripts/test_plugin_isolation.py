#!/usr/bin/env python3
"""Unit tests for AiPBX per-plugin systemd + Unix-socket isolation helper (conf/sbin/aipbx-plugin-unit)."""

from __future__ import annotations

import importlib.machinery
import importlib.util
import json
import os
from pathlib import Path
import socket
import stat
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

HELPER_PATH = Path(__file__).resolve().parents[1] / 'conf/sbin/aipbx-plugin-unit'
loader = importlib.machinery.SourceFileLoader('aipbx_plugin_unit', str(HELPER_PATH))
spec = importlib.util.spec_from_loader('aipbx_plugin_unit', loader)
unit_mgr = importlib.util.module_from_spec(spec)
sys.modules[spec.name] = unit_mgr
loader.exec_module(unit_mgr)


def make_plugin(base_dir: Path, slug: str, manifest: dict, files: dict[str, str] | None = None) -> Path:
    pdir = base_dir / slug
    pdir.mkdir(parents=True, exist_ok=True)
    (pdir / 'plugin.json').write_text(json.dumps(manifest, indent=2), encoding='utf-8')
    for rel, content in (files or {}).items():
        fp = pdir / rel
        fp.parent.mkdir(parents=True, exist_ok=True)
        fp.write_text(content, encoding='utf-8')
    return pdir


class PluginIsolationUnitTest(unittest.TestCase):
    def _make_paths(self, root: Path) -> unit_mgr.PluginUnitPaths:
        return unit_mgr.PluginUnitPaths(
            custom_plugins_dir=root / 'custom_plugins',
            official_plugins_dir=root / 'official_plugins',
            web_dir=root / 'web',
            systemd_dir=root / 'systemd',
            apache_plugins_dir=root / 'apache' / 'plugins',
            secrets_dir=root / 'secrets' / 'plugins',
            code_dir=root / 'code',
            runtime_dir=root / 'run' / 'aipbx-plugins',
            state_dir=root / 'var-lib' / 'aipbx-plugins',
            private_state_dir=root / 'var-lib-private' / 'aipbx-plugins',
            resolv_conf_path=root / 'resolv.conf',
        )

    def test_slug_validation_strict(self):
        for ok in ('a', 'ab', 'my-plugin-1', 'a' * 48):
            self.assertEqual(ok, unit_mgr.validate_slug(ok))
        for bad in ('', 'MyPlugin', '-lead', 'bad_slug', '../evil', 'a' * 49, 'slug\n', 'a/b', 'a;id'):
            with self.subTest(bad=bad), self.assertRaises(ValueError):
                unit_mgr.validate_slug(bad)

    def test_manifest_rejects_tcp_tls_and_path_traversal(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            for forbidden in ('listen', 'port', 'ports', 'tls', 'ssl', 'https', 'listen_port'):
                pdir = make_plugin(
                    root,
                    'bad-net',
                    {'slug': 'bad-net', 'service': {'runtime': 'php', 'entry': 'svc.php', forbidden: 8080}},
                    {'svc.php': '<?php return [];'},
                )
                with self.assertRaises(ValueError):
                    unit_mgr.parse_and_validate_manifest(pdir, 'bad-net')

            for bad_entry in ('../evil.php', '/etc/passwd', 'a/../../b.php', 'missing.php'):
                pdir = make_plugin(
                    root,
                    'bad-entry',
                    {'slug': 'bad-entry', 'service': {'runtime': 'php', 'entry': bad_entry}},
                    {'svc.php': '<?php return [];'},
                )
                with self.assertRaises(ValueError):
                    unit_mgr.parse_and_validate_manifest(pdir, 'bad-entry')

    def test_sync_creates_hardened_unit_and_token_without_overwriting_token(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            paths = self._make_paths(root)
            (paths.web_dir / 'bin').mkdir(parents=True)
            (paths.web_dir / 'bin' / 'plugin_service_runner.php').write_text('<?php // runner', encoding='utf-8')
            make_plugin(
                paths.custom_plugins_dir,
                'crm-bridge',
                {
                    'slug': 'crm-bridge',
                    'name': 'CRM Bridge',
                    'version': '1.0.0',
                    'service': {
                        'runtime': 'php',
                        'entry': 'service.php',
                        'memory_max': '128M',
                        'cpu_quota': '35%',
                        'hooks': ['onCallEnded'],
                    },
                },
                {'service.php': '<?php return [];'},
            )

            cfg = unit_mgr.sync_plugin('crm-bridge', paths=paths, run_systemctl=False, reload_apache=False)
            self.assertEqual('none', cfg['network'])

            token_file = paths.secrets_dir / 'crm-bridge' / 'api_token'
            self.assertTrue(token_file.is_file())
            self.assertEqual(0o640, token_file.stat().st_mode & 0o777)
            self.assertEqual(0o750, token_file.parent.stat().st_mode & 0o777)
            first_token = token_file.read_text(encoding='utf-8')
            self.assertEqual(64, len(first_token))

            # Second sync preserves existing token
            unit_mgr.sync_plugin('crm-bridge', paths=paths, run_systemctl=False, reload_apache=False)
            self.assertEqual(first_token, token_file.read_text(encoding='utf-8'))

            unit_file = paths.systemd_dir / 'aipbx-plugin-crm-bridge.service'
            self.assertTrue(unit_file.is_file())
            unit_text = unit_file.read_text(encoding='utf-8')

            for expected in (
                'DynamicUser=yes',
                'ProtectSystem=strict',
                'ProtectHome=yes',
                'PrivateTmp=yes',
                'NoNewPrivileges=yes',
                'ProtectKernelTunables=yes',
                'ProtectKernelModules=yes',
                'ProtectControlGroups=yes',
                'ProtectClock=yes',
                'ProtectHostname=yes',
                'LockPersonality=yes',
                'RestrictSUIDSGID=yes',
                'RestrictRealtime=yes',
                'CapabilityBoundingSet=',
                'SystemCallFilter=@system-service',
                'SystemCallArchitectures=native',
                'RuntimeDirectory=aipbx-plugins/crm-bridge',
                'RuntimeDirectoryMode=0750',
                'StateDirectory=aipbx-plugins/crm-bridge',
                'StateDirectoryMode=0750',
                'MemoryMax=128M',
                'CPUQuota=35%',
                'PrivateNetwork=yes',
                'RestrictAddressFamilies=AF_UNIX',
                f'LoadCredential=api_token:{token_file}',
                '/etc/aipbx',
                '/etc/asterisk',
                '/var/lib/aipbx',
                '/root',
                '/home',
                'AIPBX_PLUGIN_SLUG=crm-bridge',
                'plugin_service_runner.php --plugin=crm-bridge --entry=',
                'UMask=0007',
                'ExecStartPost=+/usr/local/sbin/aipbx-plugin-unit fix-socket crm-bridge',
                '-/var/lib/aipbx-system',
                '-/var/lib/aipbx-vpn',
                '-/var/backups',
            ):
                self.assertIn(expected, unit_text, f'Missing unit directive: {expected}')

            # No Apache proxy conf when public_http is false
            apache_conf = paths.apache_plugins_dir / 'crm-bridge.conf'
            self.assertFalse(apache_conf.exists())

    def test_network_modes_and_runtimes_render_correctly(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            paths = self._make_paths(root)

            # Loopback + python
            make_plugin(
                paths.custom_plugins_dir,
                'py-loop',
                {'slug': 'py-loop', 'service': {'runtime': 'python', 'entry': 'srv.py', 'network': 'loopback'}},
                {'srv.py': 'print("hi")\n'},
            )
            unit_mgr.sync_plugin('py-loop', paths=paths, run_systemctl=False, reload_apache=False)
            py_unit = (paths.systemd_dir / 'aipbx-plugin-py-loop.service').read_text(encoding='utf-8')
            self.assertIn('RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6', py_unit)
            self.assertIn('IPAddressDeny=any', py_unit)
            self.assertIn('IPAddressAllow=localhost', py_unit)
            self.assertNotIn('PrivateNetwork=yes', py_unit)
            self.assertIn('ExecStart=/usr/bin/python3 -u ', py_unit)

            # Outbound + binary
            make_plugin(
                paths.custom_plugins_dir,
                'bin-out',
                {'slug': 'bin-out', 'service': {'runtime': 'binary', 'entry': 'bin/worker', 'network': 'outbound'}},
                {'bin/worker': '#!/bin/sh\necho ok\n'},
            )
            unit_mgr.sync_plugin('bin-out', paths=paths, run_systemctl=False, reload_apache=False)
            bin_unit = (paths.systemd_dir / 'aipbx-plugin-bin-out.service').read_text(encoding='utf-8')
            self.assertIn('RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6', bin_unit)
            self.assertNotIn('IPAddressDeny=any', bin_unit)
            self.assertNotIn('PrivateNetwork=yes', bin_unit)
            staged_bin = paths.code_dir / 'bin-out' / 'bin' / 'worker'
            self.assertTrue(staged_bin.is_file())
            self.assertTrue(bool(staged_bin.stat().st_mode & 0o100))

            # Outbound public + private DNS resolver allowlist (excluding 127.0.0.1 / ::1)
            paths.resolv_conf_path.write_text(
                '# comment\n'
                'nameserver 127.0.0.1\n'
                'nameserver ::1\n'
                'nameserver 10.218.49.1\n'
                'nameserver fd00::53\n'
                'nameserver 1.1.1.1\n',
                encoding='utf-8',
            )
            make_plugin(
                paths.custom_plugins_dir,
                'cloud-pub',
                {'slug': 'cloud-pub', 'service': {'runtime': 'php', 'entry': 'svc.php', 'network': 'outbound_public'}},
                {'svc.php': '<?php return [];'},
            )
            unit_mgr.sync_plugin('cloud-pub', paths=paths, run_systemctl=False, reload_apache=False)
            pub_unit = (paths.systemd_dir / 'aipbx-plugin-cloud-pub.service').read_text(encoding='utf-8')
            self.assertIn('RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6', pub_unit)
            self.assertIn(f'IPAddressDeny={unit_mgr.OUTBOUND_PUBLIC_DENY}', pub_unit)
            self.assertNotIn('IPAddressDeny=localhost', pub_unit)
            self.assertIn('IPAddressAllow=127.0.0.53/32 127.0.0.54/32 10.218.49.1/32 fd00::53/128', pub_unit)
            self.assertNotIn('127.0.0.1/32', pub_unit)
            self.assertNotIn('::1/128 10.', pub_unit.split('IPAddressAllow=')[1])
            self.assertNotIn('1.1.1.1/32', pub_unit)

    def test_public_http_writes_apache_proxy_and_rolls_back_on_configtest_error(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            paths = self._make_paths(root)
            make_plugin(
                paths.custom_plugins_dir,
                'pub-api',
                {
                    'slug': 'pub-api',
                    'service': {'runtime': 'php', 'entry': 'api.php', 'public_http': True},
                },
                {'api.php': '<?php return [];'},
            )

            unit_mgr.sync_plugin('pub-api', paths=paths, run_systemctl=False, reload_apache=False)
            conf_file = paths.apache_plugins_dir / 'pub-api.conf'
            self.assertTrue(conf_file.is_file())
            self.assertEqual(0o640, conf_file.stat().st_mode & 0o777)
            conf_text = conf_file.read_text(encoding='utf-8')
            token = (paths.secrets_dir / 'pub-api' / 'api_token').read_text(encoding='utf-8')
            self.assertIn('<LocationMatch "(?i)^/api/plugins/pub-api/(?:hook|healthz)(?:/|$)">', conf_text)
            self.assertIn('Require all denied', conf_text)
            self.assertIn('<Location /api/plugins/pub-api/>', conf_text)
            self.assertIn(
                'RequestHeader edit* Connection "(?i)(?:^|,\\s*)x-aipbx-[a-z0-9-]+(?=\\s*,|$)" ""',
                conf_text,
            )
            self.assertIn('RequestHeader unset Cookie', conf_text)
            self.assertIn('Header always unset Set-Cookie', conf_text)
            self.assertIn('Header always set Content-Security-Policy "default-src \'none\'; sandbox"', conf_text)
            self.assertIn('Header always set X-Content-Type-Options "nosniff"', conf_text)
            self.assertIn(f'RequestHeader set X-AiPBX-Plugin-Token "{token}"', conf_text)
            self.assertIn('RequestHeader set X-AiPBX-Public-Proxy "1"', conf_text)
            self.assertIn('ProxyPassMatch "(?i)^/api/plugins/pub-api/(?:hook|healthz)(?:/|$)" !', conf_text)
            self.assertIn('ProxyPass /api/plugins/pub-api/hook/ !', conf_text)
            self.assertIn('ProxyPass /api/plugins/pub-api/hook !', conf_text)
            self.assertIn('ProxyPass /api/plugins/pub-api/healthz !', conf_text)
            self.assertIn('ProxyPass /api/plugins/pub-api/ unix:', conf_text)
            self.assertIn('|http://localhost/', conf_text)
            self.assertIn('ProxyPassReverse /api/plugins/pub-api/ unix:', conf_text)
            self.assertLess(
                conf_text.index('ProxyPassMatch "(?i)^/api/plugins/pub-api/(?:hook|healthz)(?:/|$)" !'),
                conf_text.index('ProxyPass /api/plugins/pub-api/ unix:'),
            )
            self.assertLess(
                conf_text.index('ProxyPass /api/plugins/pub-api/hook/ !'),
                conf_text.index('ProxyPass /api/plugins/pub-api/ unix:'),
            )
            self.assertLess(
                conf_text.index('ProxyPass /api/plugins/pub-api/hook !'),
                conf_text.index('ProxyPass /api/plugins/pub-api/ unix:'),
            )
            self.assertLess(
                conf_text.index('ProxyPass /api/plugins/pub-api/healthz !'),
                conf_text.index('ProxyPass /api/plugins/pub-api/ unix:'),
            )
            self.assertIn('0.0.0.0/8', unit_mgr.OUTBOUND_PUBLIC_DENY)
            self.assertIn('::/128', unit_mgr.OUTBOUND_PUBLIC_DENY)
            self.assertIn('::ffff:0:0/96', unit_mgr.OUTBOUND_PUBLIC_DENY)

            # Rollback test when apache2ctl configtest fails
            previous = b'# previous conf\n'
            conf_file.write_bytes(previous)
            with patch.object(unit_mgr, '_run_cmd', side_effect=subprocess.CalledProcessError(1, 'apache2ctl')):
                with self.assertRaises(RuntimeError):
                    unit_mgr.apply_apache_proxy('pub-api', True, token, paths, reload_apache=True)
            self.assertEqual(previous, conf_file.read_bytes())

            # Remove cleans everything
            unit_mgr.remove_plugin('pub-api', paths=paths, run_systemctl=False, reload_apache=False)
            self.assertFalse(conf_file.exists())
            self.assertFalse((paths.systemd_dir / 'aipbx-plugin-pub-api.service').exists())
            self.assertFalse((paths.code_dir / 'pub-api').exists())

    def test_public_ws_writes_websocket_apache_proxy(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            paths = self._make_paths(root)
            make_plugin(
                paths.custom_plugins_dir,
                'ws-bridge',
                {
                    'slug': 'ws-bridge',
                    'service': {'runtime': 'python', 'entry': 'bridge.py', 'network': 'loopback', 'public_ws': True},
                },
                {'bridge.py': 'print("ok")\n'},
            )

            unit_mgr.sync_plugin('ws-bridge', paths=paths, run_systemctl=False, reload_apache=False)
            conf_file = paths.apache_plugins_dir / 'ws-bridge.conf'
            self.assertTrue(conf_file.is_file())
            conf_text = conf_file.read_text(encoding='utf-8')
            self.assertIn('<LocationMatch "(?i)^/api/plugins/ws-bridge/(?:hook|healthz)(?:/|$)">', conf_text)
            self.assertIn('RequestHeader unset Cookie', conf_text)
            self.assertIn('Header always unset Set-Cookie', conf_text)
            self.assertIn('Header always set Content-Security-Policy "default-src \'none\'; sandbox"', conf_text)
            self.assertIn('<LocationMatch "^/api/plugins/ws-bridge/ws(?:/|$)">', conf_text)
            self.assertIn('Require expr "%{HTTP:Upgrade} =~ /^websocket$/i"', conf_text)
            self.assertIn(
                'RequestHeader edit* Connection "(?i)(?:^|,\\s*)x-aipbx-[a-z0-9-]+(?=\\s*,|$)" ""',
                conf_text,
            )
            self.assertIn('upgrade=websocket timeout=3600 keepalive=On', conf_text)
            self.assertIn('ProxyPassMatch "^/api/plugins/ws-bridge(/ws)$" unix:', conf_text)
            self.assertIn('|http://localhost$1 upgrade=websocket', conf_text)
            self.assertIn('ProxyPassReverse /api/plugins/ws-bridge/ws unix:', conf_text)
            self.assertNotIn('<Location /api/plugins/ws-bridge/ws>', conf_text)
            self.assertNotIn('ProxyPass /api/plugins/ws-bridge/ws unix:', conf_text)
            self.assertNotIn('ProxyPass /api/plugins/ws-bridge/ unix:', conf_text)
            self.assertFalse((paths.secrets_dir / 'pub-api').exists())

            # Combined public_http + public_ws: /ws stays anchored before /, without websocket-only Require expr
            combined = unit_mgr.render_apache_conf(
                'ws-bridge', 'a' * 64, paths, public_http=True, public_ws=True
            )
            self.assertNotIn('Require expr "%{HTTP:Upgrade} =~ /^websocket$/i"', combined)
            self.assertLess(
                combined.index('ProxyPassMatch "(?i)^/api/plugins/ws-bridge/(?:hook|healthz)(?:/|$)" !'),
                combined.index('ProxyPassMatch "^/api/plugins/ws-bridge(/ws)$" unix:'),
            )
            self.assertLess(
                combined.index('ProxyPassMatch "^/api/plugins/ws-bridge(/ws)$" unix:'),
                combined.index('ProxyPass /api/plugins/ws-bridge/ unix:'),
            )

    def test_symlink_inside_plugin_or_manifest_is_rejected(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            paths = self._make_paths(root)
            canary = root / 'canary.txt'
            canary.write_text('secret', encoding='utf-8')
            pdir = make_plugin(
                paths.custom_plugins_dir,
                'sym-plugin',
                {'slug': 'sym-plugin', 'service': {'runtime': 'php', 'entry': 'service.php'}},
                {'service.php': '<?php return [];'},
            )
            (pdir / 'leak.txt').symlink_to(canary)
            with self.assertRaises(ValueError):
                unit_mgr.sync_plugin('sym-plugin', paths=paths, run_systemctl=False, reload_apache=False)
            (pdir / 'leak.txt').unlink()
            os.link(canary, pdir / 'hardleak.txt')
            with self.assertRaises(ValueError):
                unit_mgr.sync_plugin('sym-plugin', paths=paths, run_systemctl=False, reload_apache=False)

    def test_status_parsing_returns_expected_json_shape(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            paths = self._make_paths(root)
            (paths.systemd_dir).mkdir(parents=True)
            (paths.systemd_dir / 'aipbx-plugin-demo.service').write_text('[Unit]\n', encoding='utf-8')
            sample = (
                'LoadState=loaded\n'
                'ActiveState=active\n'
                'SubState=running\n'
                'UnitFileState=enabled\n'
                'MainPID=4321\n'
                'MemoryCurrent=1048576\n'
            )
            st = unit_mgr.parse_systemctl_show('demo', sample, paths=paths)
            self.assertEqual('demo', st['slug'])
            self.assertEqual('aipbx-plugin-demo.service', st['unit'])
            self.assertTrue(st['unit_installed'])
            self.assertTrue(st['enabled'])
            self.assertEqual('active', st['active_state'])
            self.assertEqual('running', st['sub_state'])
            self.assertEqual(4321, st['main_pid'])
            self.assertEqual(1048576, st['memory_current'])
            self.assertFalse(st['socket_exists'])

    def test_fix_socket_secures_real_socket_and_refuses_symlinks_and_regular_files(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            paths = self._make_paths(root)
            sock_dir = paths.runtime_dir / 'demo'
            sock_dir.mkdir(parents=True)
            paths.runtime_dir.chmod(0o755)
            sock_dir.chmod(0o755)

            # Refuses symlink at socket path
            target = root / 'outside.txt'
            target.write_text('keep', encoding='utf-8')
            target.chmod(0o644)
            sock_path = sock_dir / 'plugin.sock'
            sock_path.symlink_to(target)
            with self.assertRaises(ValueError):
                unit_mgr.fix_socket(
                    'demo', paths=paths, www_uid=os.geteuid(), www_gid=os.getegid(), attempts=2, poll_interval=0.01
                )
            self.assertEqual(0o644, stat.S_IMODE(target.stat().st_mode))
            sock_path.unlink()

            # Refuses regular file at socket path
            sock_path.write_text('not-a-socket', encoding='utf-8')
            with self.assertRaises(ValueError):
                unit_mgr.fix_socket(
                    'demo', paths=paths, www_uid=os.geteuid(), www_gid=os.getegid(), attempts=2, poll_interval=0.01
                )
            sock_path.unlink()

            # Succeeds on real Unix domain socket
            srv = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
            try:
                srv.bind(str(sock_path))
                sock_path.chmod(0o600)
                unit_mgr.fix_socket(
                    'demo', paths=paths, www_uid=os.geteuid(), www_gid=os.getegid(), attempts=2, poll_interval=0.01
                )
                self.assertEqual(0o711, stat.S_IMODE(paths.runtime_dir.stat().st_mode))
                self.assertEqual(0o750, stat.S_IMODE(sock_dir.stat().st_mode))
                self.assertEqual(0o660, stat.S_IMODE(sock_path.lstat().st_mode))
                self.assertTrue(stat.S_ISSOCK(sock_path.lstat().st_mode))
            finally:
                srv.close()

            # Refuses symlink at sock_dir
            sym_dir = paths.runtime_dir / 'symdir'
            sym_dir.symlink_to(root)
            with self.assertRaises(OSError):
                unit_mgr.fix_socket(
                    'symdir', paths=paths, www_uid=os.geteuid(), www_gid=os.getegid(), attempts=2, poll_interval=0.01
                )


if __name__ == '__main__':
    unittest.main(verbosity=2)
