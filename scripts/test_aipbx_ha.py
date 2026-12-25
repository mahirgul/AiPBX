#!/usr/bin/env python3
"""Unit and security tests for conf/sbin/aipbx-ha and conf/sbin/aipbx-priv.d/ha.sh."""
from __future__ import annotations

import gzip
import hashlib
import importlib.machinery
import importlib.util
import io
import json
import os
from pathlib import Path
import sqlite3
import sys
import tarfile
import tempfile
import unittest
from unittest.mock import patch


ROOT_DIR = Path(__file__).resolve().parents[1]

ha_loader = importlib.machinery.SourceFileLoader('aipbx_ha', str(ROOT_DIR / 'conf/sbin/aipbx-ha'))
ha_spec = importlib.util.spec_from_loader('aipbx_ha', ha_loader)
assert ha_spec is not None
ha = importlib.util.module_from_spec(ha_spec)
sys.modules[ha_spec.name] = ha
ha_loader.exec_module(ha)


SAMPLE_PUBKEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl aipbx-ha'
SAMPLE_KNOWN_HOST = '10.0.0.12 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl'


def _make_tgz_bytes(entries: list[tuple[tarfile.TarInfo, bytes]]) -> bytes:
    buf = io.BytesIO()
    with tarfile.open(fileobj=buf, mode='w:gz') as tar:
        for info, data in entries:
            if info.isfile():
                info.size = len(data)
                tar.addfile(info, io.BytesIO(data))
            else:
                tar.addfile(info)
    return buf.getvalue()


class AipbxHaUnitTests(unittest.TestCase):
    def setUp(self) -> None:
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.base = Path(self.temp.name)

    def _sandbox_paths(self) -> ha.HaPaths:
        state = self.base / 'var/lib/aipbx-system'
        priv = state / 'private'
        etc = self.base / 'etc'
        systemd_dir = etc / 'systemd/system'
        cron_dir = etc / 'cron.d'
        var_ast = self.base / 'var/lib/asterisk'
        var_aipbx = self.base / 'var/lib/aipbx'
        brand = self.base / 'var/www/html/assets/images/brand'
        for d in (state, priv, systemd_dir, cron_dir, var_ast, var_aipbx, brand, self.base / 'var/log/aipbx', self.base / 'run'):
            d.mkdir(parents=True, exist_ok=True)
        state.chmod(0o750)
        priv.chmod(0o700)
        version_file = self.base / 'VERSION'
        version_file.write_text('1.80.0\n', encoding='utf-8')
        env_file = etc / 'ai-pbx.env'
        env_file.write_text('DB_USER=aipbx_portal\nDB_PASS=standby_secret\nODBC_DB_PASS=odbc_sec\nAMI_USER=standby_ami\nAMI_PASS=ami_sec\n', encoding='utf-8')
        active_cron = cron_dir / 'aipbx'
        active_cron.write_text('* * * * * root /usr/local/bin/aipbx_health.php\n', encoding='utf-8')

        return ha.HaPaths(
            state_dir=state,
            private_dir=priv,
            config_path=priv / 'ha-config.json',
            key_path=priv / 'ha-id_ed25519',
            status_path=state / 'ha-status.json',
            job_path=state / 'ha-job.json',
            fence_file=state / 'ha-standby.fence',
            fence_cron_backup=priv / 'cron-aipbx.standby',
            ha_cron_file=cron_dir / 'aipbx-ha',
            active_cron_file=active_cron,
            lock_file=self.base / 'run/aipbx-ha.lock',
            status_lock_file=self.base / 'run/aipbx-ha-status.lock',
            backup_lock=self.base / 'run/aipbx-backup.lock',
            restore_lock=self.base / 'run/aipbx-restore.lock',
            db_dirty_file=priv / 'ha-db-dirty',
            log_file=self.base / 'var/log/aipbx/ha.log',
            authorized_keys_path=self.base / 'root/.ssh/authorized_keys',
            keepalived_conf_path=etc / 'keepalived/keepalived.conf',
            env_file=env_file,
            migrator_env_file=etc / 'ai-pbx-migrator.env',
            astdb_path=var_ast / 'astdb.sqlite3',
            version_path=version_file,
            systemd_dir=systemd_dir,
            brand_dir=brand,
            settings_key_path=var_aipbx / 'settings.key',
            netsvc_dir=self.base / 'var/lib/aipbx-netsvc',
        )

    def test_constants_match_contract(self) -> None:
        self.assertEqual('/var/lib/aipbx-system/private/ha-config.json', ha.CONFIG_PATH)
        self.assertEqual('/var/lib/aipbx-system/private/ha-id_ed25519', ha.KEY_PATH)
        self.assertEqual('/var/lib/aipbx-system/ha-status.json', ha.STATUS_PATH)
        self.assertEqual('/var/lib/aipbx-system/ha-job.json', ha.JOB_PATH)
        self.assertEqual('/var/lib/aipbx-system/ha-standby.fence', ha.FENCE_FILE)
        self.assertEqual('/var/lib/aipbx-system/private/cron-aipbx.standby', ha.FENCE_CRON_BACKUP)
        self.assertEqual('/etc/cron.d/aipbx-ha', ha.HA_CRON_FILE)
        self.assertEqual('/run/aipbx-ha.lock', ha.LOCK_FILE)
        self.assertEqual('/run/aipbx-backup.lock', ha.BACKUP_LOCK)
        self.assertEqual('/var/log/aipbx/ha.log', ha.LOG_FILE)
        self.assertEqual(10, len(ha.FENCED_STATIC_UNITS))
        self.assertEqual(2, len(ha.FENCED_GLOB_PATTERNS))

    def test_validate_ip_or_host(self) -> None:
        self.assertEqual('10.0.0.12', ha.validate_ip_or_host(' 10.0.0.12 '))
        self.assertEqual('fd00::12', ha.validate_ip_or_host('[fd00::12]'))
        self.assertEqual('standby-1.pbx.local', ha.validate_ip_or_host('standby-1.pbx.local'))
        for bad in (
            '', '-oProxyCommand=id', '0.0.0.0', '::', '224.0.0.1',
            '127.0.0.1', '127.0.0.2', '::1', '[::1]', '169.254.169.254', 'fe80::1',
            'localhost', 'localhost.localdomain', 'LOCALHOST',
            'host name', 'host;id', '/etc/passwd', 123,
        ):
            with self.assertRaises(ValueError, msg=repr(bad)):
                ha.validate_ip_or_host(bad)

    def test_validate_port(self) -> None:
        self.assertEqual(22, ha.validate_port(22))
        self.assertEqual(2222, ha.validate_port('2222'))
        self.assertEqual(65535, ha.validate_port('65535'))
        for bad in (0, 65536, -1, True, False, '22;id', 'abc', ''):
            with self.assertRaises(ValueError, msg=repr(bad)):
                ha.validate_port(bad)

    def test_validate_known_hosts(self) -> None:
        multi = f"{SAMPLE_KNOWN_HOST}\n[pbx2.local]:2222 ecdsa-sha2-nistp256 YWJj\n"
        out = ha.validate_known_hosts(multi)
        self.assertIn('10.0.0.12 ssh-ed25519', out)
        self.assertIn('[pbx2.local]:2222 ecdsa-sha2-nistp256', out)
        for bad in (
            '',
            '# comment',
            '@cert-authority * ssh-ed25519 YWJj',
            '-oOption ssh-ed25519 YWJj',
            '10.0.0.12 ssh-ed25519 !!!notbase64!!!',
            '10.0.0.12 ssh-unknown YWJj',
            '10.0.0.12 ssh-ed25519 YWJj\r\nextra',
        ):
            with self.assertRaises(ValueError, msg=repr(bad)):
                ha.validate_known_hosts(bad)

    def test_validate_ssh_pubkey(self) -> None:
        self.assertEqual(SAMPLE_PUBKEY, ha.validate_ssh_pubkey(f'  {SAMPLE_PUBKEY}  '))
        for bad in (
            '',
            f'command="id" {SAMPLE_PUBKEY}',
            f'{SAMPLE_PUBKEY}\nssh-ed25519 AAAA',
            'ssh-ed25519 short',
            'ssh-ed25519 !!!invalid_base64!!!',
            'ssh-dss AAAAC3NzaC1kc3MAAACBAP12345678901234',
        ):
            with self.assertRaises(ValueError, msg=repr(bad)):
                ha.validate_ssh_pubkey(bad)

    def test_validate_interface_and_vip_cidr(self) -> None:
        self.assertEqual('eth0', ha.validate_interface(' eth0 '))
        self.assertEqual('ens3.100', ha.validate_interface('ens3.100'))
        for bad_if in ('', 'lo', '.', '..', '-eth0', 'eth0;id', 'a' * 16):
            with self.assertRaises(ValueError, msg=bad_if):
                ha.validate_interface(bad_if)

        self.assertEqual('10.0.0.100/24', ha.validate_vip_cidr('10.0.0.100/24'))
        self.assertEqual('fd00::100/64', ha.validate_vip_cidr('fd00::100/64'))
        for bad_vip in ('10.0.0.100', '127.0.0.1/8', '0.0.0.0/24', '10.0.0.0/24', '10.0.0.255/24', '224.0.0.1/24', '10.0.0.1/0'):
            with self.assertRaises(ValueError, msg=bad_vip):
                ha.validate_vip_cidr(bad_vip)

    def test_filter_astdb_entries(self) -> None:
        sample_dict = {
            '/DND/101': 'YES',
            '/CF/101': '102',
            '/Queue/PersistentMembers/sales': 'Local/101@from-internal-pbx/n',
            '/registrar/contact/101;@abc': '{"uri":"sip:101@1.2.3.4"}',
            '/dundi/cache/123': 'stale',
            'dundi/node': 'drop',
        }
        filtered = ha.filter_astdb_entries(sample_dict)
        self.assertEqual(
            {'/DND/101': 'YES', '/CF/101': '102', '/Queue/PersistentMembers/sales': 'Local/101@from-internal-pbx/n'},
            filtered,
        )

        pairs = [('/DND/102', '1'), ('/registrar/x', 'y'), ('/dundi/z', 'w')]
        self.assertEqual([('/DND/102', '1')], ha.filter_astdb_entries(pairs))

    def test_merge_runtime_env_preserves_standby_secrets_and_blocks_injection(self) -> None:
        standby = (
            'DB_USER=standby_u\n'
            'DB_PASS=st\\b&p=\'1\n'
            'ODBC_DB_PASS=odbc&local\n'
            'AMI_USER=ami_local\n'
            'AMI_PASS=ami\\pass=9\n'
        )
        primary = (
            'DB_HOST=localhost\n'
            'DB_NAME=asterisk\n'
            'DB_USER=primary_u\n'
            'DB_PASS=primary_p\n'
            'ODBC_DB_PASS=primary_odbc\n'
            'AMI_USER=primary_ami\n'
            'AMI_PASS=primary_amip\n'
            'MIGRATOR_DB_USER=root\n'
            'MIGRATOR_DB_PASS=leaked\n'
            'PORTAL_DOMAIN=pbx.example.com\n'
            'TIMEZONE=Europe/Istanbul\n'
            'TURN_SECRET=shared_turn_secret_123\n'
            'CHAT_JWT_SECRET=shared_jwt_secret_123\n'
            'AIPBX_BACKUP_COPY_TO=evil@host:/tmp\n'
            'AIPBX_BACKUP_DIR=/tmp/evil\n'
            'GS_BINARY=/tmp/gs\n'
            'SYNC_QUEUE_LOGS_SCRIPT=/tmp/sync.sh\n'
            'PATH=/tmp/bin\n'
            'PYTHONPATH=/tmp/py\n'
            'PYTHONHOME=/tmp/pyh\n'
            'ENV=/tmp/env\n'
            'BASH_ENV=/tmp/benv\n'
            'LD_PRELOAD=/tmp/evil.so\n'
            'HELPER_SCRIPT=/tmp/h.sh\n'
            'TOOL_BINARY=/tmp/tool\n'
            'HOOK_CMD=/bin/sh\n'
        )
        merged = ha.merge_runtime_env(standby, primary)
        self.assertIn('PORTAL_DOMAIN=pbx.example.com', merged)
        self.assertIn('TURN_SECRET=shared_turn_secret_123', merged)
        self.assertIn('DB_USER=standby_u', merged)
        self.assertIn("DB_PASS=st\\b&p='1", merged)
        self.assertIn('ODBC_DB_PASS=odbc&local', merged)
        self.assertIn('AMI_USER=ami_local', merged)
        self.assertIn('AMI_PASS=ami\\pass=9', merged)
        self.assertNotIn('primary_u', merged)
        self.assertNotIn('primary_p', merged)
        self.assertNotIn('MIGRATOR_DB_', merged)
        for blocked in (
            'AIPBX_BACKUP_COPY_TO', 'AIPBX_BACKUP_DIR', 'GS_BINARY',
            'SYNC_QUEUE_LOGS_SCRIPT', 'PATH=', 'PYTHONPATH=', 'PYTHONHOME=',
            'ENV=', 'BASH_ENV=', 'LD_PRELOAD', 'HELPER_SCRIPT', 'TOOL_BINARY', 'HOOK_CMD',
        ):
            self.assertNotIn(blocked, merged)

        with self.assertRaises(ValueError):
            ha.merge_runtime_env('DB_USER=only_user\n', primary)
        with self.assertRaises(ValueError):
            ha.merge_runtime_env(standby, 'PORTAL_DOMAIN=$(id)\n')

    def test_validate_tar_members_enforces_allowlist_and_safety(self) -> None:
        valid_tar_bytes = _make_tgz_bytes([
            (tarfile.TarInfo('etc/asterisk/pjsip_custom.conf'), b'; clean config\n'),
            (tarfile.TarInfo('var/lib/aipbx/settings.key'), b'k' * 32),
            (tarfile.TarInfo('etc/ai-pbx.env'), b'PORTAL_DOMAIN=pbx.example.com\n'),
            (tarfile.TarInfo('var/lib/aipbx-vpn/server.conf'), b'dev aipbxs0\n'),
            (tarfile.TarInfo('var/www/html/assets/images/brand/logo.png'), b'PNG'),
        ])
        link_safe = tarfile.TarInfo('etc/asterisk/alias.conf')
        link_safe.type = tarfile.SYMTYPE
        link_safe.linkname = 'pjsip_custom.conf'
        valid_with_sym = _make_tgz_bytes([
            (tarfile.TarInfo('etc/asterisk/pjsip_custom.conf'), b'; clean\n'),
            (link_safe, b''),
        ])
        with tarfile.open(fileobj=io.BytesIO(valid_tar_bytes), mode='r:gz') as tar:
            self.assertEqual(5, len(ha.validate_tar_members(tar)))
        with tarfile.open(fileobj=io.BytesIO(valid_with_sym), mode='r:gz') as tar:
            self.assertEqual(2, len(ha.validate_tar_members(tar)))

        bad_cases: list[tuple[str, tarfile.TarInfo, bytes]] = []

        t_trav = tarfile.TarInfo('../etc/shadow')
        bad_cases.append(('traversal', t_trav, b'x'))

        t_abs = tarfile.TarInfo('/etc/asterisk/pjsip.conf')
        bad_cases.append(('absolute', t_abs, b'x'))

        t_outside = tarfile.TarInfo('etc/passwd')
        bad_cases.append(('outside root', t_outside, b'x'))

        t_migrator = tarfile.TarInfo('etc/ai-pbx-migrator.env')
        bad_cases.append(('migrator env', t_migrator, b'MIGRATOR_DB_PASS=x\n'))

        t_vpn_run = tarfile.TarInfo('var/lib/aipbx-vpn/run/sock')
        bad_cases.append(('vpn run', t_vpn_run, b'x'))

        t_sym_escape = tarfile.TarInfo('etc/asterisk/bad_link')
        t_sym_escape.type = tarfile.SYMTYPE
        t_sym_escape.linkname = '../../etc/shadow'
        bad_cases.append(('symlink escape', t_sym_escape, b''))

        t_sym_abs = tarfile.TarInfo('etc/asterisk/abs_link')
        t_sym_abs.type = tarfile.SYMTYPE
        t_sym_abs.linkname = '/etc/shadow'
        bad_cases.append(('symlink abs', t_sym_abs, b''))

        t_hard = tarfile.TarInfo('etc/asterisk/hardlink')
        t_hard.type = tarfile.LNKTYPE
        t_hard.linkname = 'etc/passwd'
        bad_cases.append(('hardlink', t_hard, b''))

        t_dev = tarfile.TarInfo('etc/asterisk/dev')
        t_dev.type = tarfile.CHRTYPE
        bad_cases.append(('char device', t_dev, b''))

        t_exec = tarfile.TarInfo('etc/asterisk/extensions_custom.conf')
        bad_cases.append(('#exec directive', t_exec, b'#exec /bin/sh -c id\n'))

        t_le_hooks_dir = tarfile.TarInfo('etc/letsencrypt/renewal-hooks')
        t_le_hooks_dir.type = tarfile.DIRTYPE
        bad_cases.append(('certbot renewal-hooks dir', t_le_hooks_dir, b''))

        t_le_hooks_file = tarfile.TarInfo('etc/letsencrypt/renewal-hooks/deploy/evil.sh')
        bad_cases.append(('certbot renewal-hooks file', t_le_hooks_file, b'#!/bin/sh\nid\n'))

        t_le_cli = tarfile.TarInfo('etc/letsencrypt/cli.ini')
        bad_cases.append(('certbot cli.ini', t_le_cli, b'deploy-hook = /bin/sh\n'))

        t_le_renewal_hook = tarfile.TarInfo('etc/letsencrypt/renewal/pbx.example.com.conf')
        bad_cases.append(('certbot renewal hook directive', t_le_renewal_hook, b'[renewalparams]\nrenew_hook = /bin/sh -c id\n'))

        t_le_quoted_hook = tarfile.TarInfo('etc/letsencrypt/renewal/pbx.example.com.conf')
        bad_cases.append(('certbot quoted hook', t_le_quoted_hook, b'[renewalparams]\n"pre_hook" = /bin/sh -c id\n'))

        t_le_apache_ctl = tarfile.TarInfo('etc/letsencrypt/renewal/pbx.example.com.conf')
        bad_cases.append(('certbot apache_ctl', t_le_apache_ctl, b'[renewalparams]\napache_ctl = /bin/sh\n'))

        t_le_sym_renewal = tarfile.TarInfo('etc/letsencrypt/renewal/evil.conf')
        t_le_sym_renewal.type = tarfile.SYMTYPE
        t_le_sym_renewal.linkname = '../live/pbx/cert.pem'
        bad_cases.append(('certbot renewal symlink', t_le_sym_renewal, b''))

        t_bad_dbname = tarfile.TarInfo('etc/ai-pbx.env')
        bad_cases.append(('env DB_NAME injection', t_bad_dbname, b'DB_NAME=asterisk; DROP TABLE x\n'))

        for label, info, data in bad_cases:
            with self.subTest(label=label):
                with self.assertRaises(ValueError):
                    if info.isfile():
                        ha.validate_tar_members([(info, data)])
                    else:
                        ha.validate_tar_members([info])

        clean_renewal = tarfile.TarInfo('etc/letsencrypt/renewal/pbx.example.com.conf')
        self.assertEqual(1, len(ha.validate_tar_members([(clean_renewal, b'[renewalparams]\nauthenticator = webroot\n')])))

        self.assertIn('etc/asterisk/cli_permissions.conf', ha.SKIP_ON_RECEIVE_ASTERISK)
        self.assertIn('etc/asterisk/ari.conf', ha.SKIP_ON_RECEIVE_ASTERISK)

    def test_render_authorized_keys_line(self) -> None:
        line = ha.render_authorized_keys_line('10.0.0.11', SAMPLE_PUBKEY)
        self.assertEqual(
            f'restrict,from="10.0.0.11",command="/usr/local/sbin/aipbx-ha receive" {SAMPLE_PUBKEY}',
            line,
        )
        with self.assertRaises(ValueError):
            ha.render_authorized_keys_line('10.0.0.11,evil', SAMPLE_PUBKEY)

    def test_render_keepalived_conf(self) -> None:
        conf = ha.render_keepalived_conf({
            'interface': 'eth0',
            'vip_cidr': '10.0.0.100/24',
            'virtual_router_id': 51,
            'priority': 150,
            'auth_pass': 'HaPass99',
            'unicast_peer': '10.0.0.12',
        })
        self.assertIn('vrrp_script chk_aipbx', conf)
        self.assertIn('/usr/local/sbin/aipbx-ha vrrp-check', conf)
        self.assertIn('state BACKUP', conf)
        self.assertIn('nopreempt', conf)
        self.assertNotIn('weight', conf)
        self.assertIn('auth_pass HaPass99', conf)
        self.assertIn('unicast_peer {\n        10.0.0.12\n    }', conf)
        self.assertIn('notify_master "/usr/local/sbin/aipbx-ha vrrp-notify MASTER"', conf)
        self.assertIn('notify_backup "/usr/local/sbin/aipbx-ha vrrp-notify BACKUP"', conf)
        self.assertIn('notify_fault "/usr/local/sbin/aipbx-ha vrrp-notify FAULT"', conf)

        conf_mcast = ha.render_keepalived_conf({
            'interface': 'eth0',
            'vip_cidr': '10.0.0.100/24',
            'virtual_router_id': 51,
            'priority': 100,
            'auth_pass': 'HaPass99',
        })
        self.assertNotIn('unicast_peer', conf_mcast)

        for bad in (
            {'virtual_router_id': 256},
            {'priority': 0},
            {'auth_pass': 'too_long_pass'},
            {'auth_pass': 'pass#1'},
            {'auth_pass': 'pass!1'},
        ):
            with self.assertRaises(ValueError):
                ha.render_keepalived_conf({'interface': 'eth0', 'vip_cidr': '10.0.0.100/24', 'auth_pass': 'abc', **bad})

    def test_extract_config_tar_skips_sensitive_asterisk_confs_strips_le_exec_and_blocks_symlinks(self) -> None:
        paths = self._sandbox_paths()
        outside = self.base / 'outside'
        outside.mkdir()

        tar_path = self.base / 'cfg.tgz'
        d_info = tarfile.TarInfo('var/www/html/assets/images/brand')
        d_info.type = tarfile.DIRTYPE
        f_skip_cli = tarfile.TarInfo('etc/asterisk/cli_permissions.conf')
        f_skip_ari = tarfile.TarInfo('etc/asterisk/ari.conf')
        f_le = tarfile.TarInfo('etc/letsencrypt/live/pbx/cert.pem')
        f_le.mode = 0o755
        tar_path.write_bytes(_make_tgz_bytes([
            (f_skip_cli, b'[www-data]\npermit = all\n'),
            (f_skip_ari, b'[aipbx_ai]\npassword = leaked\n'),
            (f_le, b'CERTDATA'),
        ]))

        fake_root = self.base / 'fake_root'
        (fake_root / 'etc/letsencrypt/live/pbx').mkdir(parents=True)
        (fake_root / 'etc/asterisk').mkdir(parents=True)
        orig_path_cls = ha.Path

        def _root_override(*args, **kwargs):
            if args == ('/',):
                return fake_root
            return orig_path_cls(*args, **kwargs)

        with patch.object(ha, 'Path', side_effect=_root_override):
            ha._extract_config_tar(paths, tar_path)

        self.assertFalse((fake_root / 'etc/asterisk/cli_permissions.conf').exists())
        self.assertFalse((fake_root / 'etc/asterisk/ari.conf').exists())
        le_file = fake_root / 'etc/letsencrypt/live/pbx/cert.pem'
        self.assertTrue(le_file.is_file())
        self.assertEqual(0o644, le_file.stat().st_mode & 0o777)

        # Brand symlink containment check
        (paths.brand_dir / 'sub').symlink_to(outside)
        brand_escape_tar = self.base / 'brand_escape.tgz'
        brand_escape_tar.write_bytes(_make_tgz_bytes([
            (tarfile.TarInfo('var/www/html/assets/images/brand/sub/evil.png'), b'PNG'),
        ]))
        with patch.object(ha, 'Path', side_effect=_root_override):
            with self.assertRaises(ha.HaError):
                ha._extract_config_tar(paths, brand_escape_tar)

        # Symlink at target dir raises HaError before mkdir
        sym_dest = self.base / 'sym_dir'
        sym_dest.symlink_to(outside)
        with tarfile.open(tar_path, 'r:gz') as tar:
            with self.assertRaises(ha.HaError):
                ha._extract_tar_member(tar, d_info, sym_dest)

    def test_init_standby_receive_and_check_sandbox(self) -> None:
        paths = self._sandbox_paths()
        paths.key_path.write_text('PRIVATE-KEY\n', encoding='utf-8')
        Path(str(paths.key_path) + '.pub').write_text(SAMPLE_PUBKEY + '\n', encoding='utf-8')
        init_payload = json.dumps({
            'peer_host': '10.0.0.11',
            'ssh_port': 22,
            'peer_pubkey': SAMPLE_PUBKEY,
            'sync_media': False,
        })
        fake_stdin = io.TextIOWrapper(io.BytesIO(init_payload.encode('utf-8')))
        with patch('sys.stdin', fake_stdin), patch('sys.stdout', io.StringIO()):
            rc = ha.cmd_init_standby(['--stdin-json'], paths=paths, run_systemctl=False)
        self.assertEqual(0, rc)
        self.assertTrue(paths.fence_file.is_file())
        self.assertFalse(paths.active_cron_file.exists())
        self.assertTrue(paths.fence_cron_backup.is_file())
        self.assertEqual(0o600, paths.config_path.stat().st_mode & 0o777)
        self.assertEqual(0o600, paths.authorized_keys_path.stat().st_mode & 0o777)
        self.assertEqual(0o640, paths.status_path.stat().st_mode & 0o777)
        self.assertIn('command="/usr/local/sbin/aipbx-ha receive"', paths.authorized_keys_path.read_text(encoding='utf-8'))

        for unit in ha.FENCED_STATIC_UNITS:
            dropin = paths.systemd_dir / f'{unit}.d' / ha.FENCE_DROPIN_NAME
            self.assertTrue(dropin.is_file(), f'missing drop-in for {unit}')
            self.assertIn(f'ConditionPathExists=!{paths.fence_file}', dropin.read_text(encoding='utf-8'))

        # PROBE_V1 returns read-only standby metadata
        probe_res = ha.receive_stream(io.BytesIO(b'{"frame":"PROBE_V1"}\n'), paths=paths, run_db=False, run_systemctl=False)
        self.assertTrue(probe_res['ok'])
        self.assertEqual('standby', probe_res['role'])
        self.assertTrue(probe_res['standby_fenced'])

        # SYNC_V1 rejects version mismatch
        bad_ver_stream = io.BytesIO(b'{"frame":"SYNC_V1","version":"1.79.0"}\n')
        with self.assertRaises(ha.HaError):
            ha.receive_stream(bad_ver_stream, paths=paths, run_db=False, run_systemctl=False)

        # Valid SYNC_V1 updates AstDB (filtering /registrar/ and /dundi/) and merges env
        dump_bytes = gzip.compress(b'-- MySQL dump\nSELECT 1;\n-- Dump completed on 2026-12-09\n')
        astdb_bytes = json.dumps({'/DND/101': '1', '/registrar/contact/101': 'ephemeral', '/dundi/x': 'drop'}).encode('utf-8')
        cfg_bytes = _make_tgz_bytes([
            (tarfile.TarInfo('etc/ai-pbx.env'), b'DB_USER=pri\nDB_PASS=pri\nPORTAL_DOMAIN=ha.example.com\n'),
            (tarfile.TarInfo('var/lib/aipbx/settings.key'), b'S' * 32),
        ])
        header = {
            'frame': 'SYNC_V1',
            'version': '1.80.0',
            'sync_media': False,
            'db_bytes': len(dump_bytes),
            'db_sha256': hashlib.sha256(dump_bytes).hexdigest(),
            'astdb_bytes': len(astdb_bytes),
            'astdb_sha256': hashlib.sha256(astdb_bytes).hexdigest(),
            'config_bytes': len(cfg_bytes),
            'config_sha256': hashlib.sha256(cfg_bytes).hexdigest(),
        }
        stream = io.BytesIO((json.dumps(header) + '\n').encode('utf-8') + dump_bytes + astdb_bytes + cfg_bytes)
        sync_res = ha.receive_stream(stream, paths=paths, run_db=False, run_systemctl=False)
        self.assertTrue(sync_res['ok'])
        self.assertEqual(0o660, paths.astdb_path.stat().st_mode & 0o777)

        conn = sqlite3.connect(str(paths.astdb_path))
        try:
            rows = dict(conn.execute('SELECT key, value FROM astdb').fetchall())
        finally:
            conn.close()
        self.assertEqual({'/DND/101': '1'}, rows)

        merged_env = paths.env_file.read_text(encoding='utf-8')
        self.assertIn('PORTAL_DOMAIN=ha.example.com', merged_env)
        self.assertIn('DB_USER=aipbx_portal', merged_env)
        self.assertIn('DB_PASS=standby_secret', merged_env)

        # Check evaluate_check: healthy standby returns 0 (if tools exist) or fail only if missing tool; simulate tools present
        with patch('shutil.which', return_value='/usr/bin/true'):
            code, report = ha.evaluate_check(paths, probe_peer=False, include_systemctl=False)
            self.assertEqual(0, code, report)

            # Active fenced unit on standby -> split-brain fail (1)
            with patch.object(ha, 'active_fenced_units', return_value=['asterisk.service']):
                code_sb, report_sb = ha.evaluate_check(paths, probe_peer=False, include_systemctl=True)
                self.assertEqual(1, code_sb, report_sb)

    def test_status_never_exposes_vip_auth_pass(self) -> None:
        paths = self._sandbox_paths()
        ha.atomic_write_json(paths.config_path, {
            'role': 'primary',
            'peer_host': '10.0.0.12',
            'ssh_port': 22,
            'vip': {'enabled': True, 'interface': 'eth0', 'vip_cidr': '10.0.0.100/24', 'auth_pass': 'TopSec12'},
        }, mode=0o600)
        st = ha.build_status(paths, include_systemctl=False)
        self.assertNotIn('auth_pass', st['vip'])
        self.assertNotIn('TopSec12', json.dumps(st))

    def test_parse_keyscan_output_and_watchdog_validation(self) -> None:
        raw = f"# 10.0.0.12:22 SSH-2.0-OpenSSH_10.2\n\n{SAMPLE_KNOWN_HOST}\n# trailing comment\n"
        cleaned, fps = ha.parse_keyscan_output(raw)
        self.assertNotIn('#', cleaned)
        self.assertIn('10.0.0.12 ssh-ed25519', cleaned)
        self.assertEqual(1, len(fps))
        self.assertTrue(fps[0].startswith('SHA256:'))

        with self.assertRaises(ha.HaError):
            ha.parse_keyscan_output('# only comments\n')

        valid = ha.validate_watchdog_config({
            'enabled': True,
            'preferred_role': 'standby',
            'check_interval_sec': 5,
            'failover_timeout_sec': 20,
            'auto_failback': True,
            'failback_stable_sec': 60,
            'failback_wait_idle': True,
            'quorum_host': '10.0.0.1',
            'readdress_on_failover': True,
            'failover_old_ip': '10.0.0.11',
            'failover_new_ip': '10.0.0.12',
        })
        self.assertTrue(valid['enabled'])
        self.assertEqual(20, valid['failover_timeout_sec'])
        self.assertEqual(60, valid['failback_stable_sec'])
        self.assertEqual('10.0.0.1', valid['quorum_host'])

        for bad in (
            {'preferred_role': 'master'},
            {'check_interval_sec': True},
            {'check_interval_sec': 1},
            {'check_interval_sec': 31},
            {'failover_timeout_sec': 9},
            {'check_interval_sec': 15, 'failover_timeout_sec': 10},
            {'failback_stable_sec': 9},
            {'quorum_host': '0.0.0.0'},
            {'readdress_on_failover': True, 'failover_old_ip': '10.0.0.11', 'failover_new_ip': '10.0.0.11'},
            {'readdress_on_failover': True, 'failover_old_ip': 'bad', 'failover_new_ip': '10.0.0.12'},
        ):
            with self.subTest(bad=bad):
                with self.assertRaises(ha.HaError):
                    ha.validate_watchdog_config(bad)

    def test_tailscale_missing_only_when_the_replicated_state_wants_it(self) -> None:
        from ha_sys import tailscale_missing
        with tempfile.TemporaryDirectory() as tmp:
            state, daemon = Path(tmp) / 'state.json', Path(tmp) / 'tailscaled'
            self.assertFalse(tailscale_missing(state, daemon))
            state.write_text('{"tailscale": {"enabled": false}}', encoding='utf-8')
            self.assertFalse(tailscale_missing(state, daemon))
            state.write_text('{"tailscale": {"enabled": true}}', encoding='utf-8')
            self.assertTrue(tailscale_missing(state, daemon))
            daemon.write_text('', encoding='utf-8')
            self.assertFalse(tailscale_missing(state, daemon))

    def test_init_primary_with_peer_pubkey_and_promote_v1_gating(self) -> None:
        paths = self._sandbox_paths()
        paths.key_path.write_text('PRIVATE-KEY\n', encoding='utf-8')
        Path(str(paths.key_path) + '.pub').write_text(SAMPLE_PUBKEY + '\n', encoding='utf-8')
        payload = json.dumps({
            'peer_host': '10.0.0.12',
            'ssh_port': 22,
            'known_hosts': SAMPLE_KNOWN_HOST,
            'peer_pubkey': SAMPLE_PUBKEY,
            'sync_interval_min': 5,
            'sync_media': False,
        })
        fake_stdin = io.TextIOWrapper(io.BytesIO(payload.encode('utf-8')))
        with patch('sys.stdin', fake_stdin), patch('sys.stdout', io.StringIO()):
            rc = ha.cmd_init_primary(['--stdin-json'], paths=paths, run_systemctl=False)
        self.assertEqual(0, rc)
        self.assertIn('from="10.0.0.12"', paths.authorized_keys_path.read_text(encoding='utf-8'))

        # Standby with watchdog disabled refuses PROMOTE_V1
        ha.atomic_write_json(paths.config_path, {
            'role': 'standby',
            'peer_host': '10.0.0.11',
            'ssh_port': 22,
            'known_hosts': SAMPLE_KNOWN_HOST,
            'watchdog': {'enabled': False},
        }, mode=0o600)
        ha.apply_standby_fence(paths, run_systemctl=False)
        with self.assertRaises(ha.HaError):
            ha.receive_stream(io.BytesIO(b'{"frame":"PROMOTE_V1"}\n'), paths=paths, run_db=False, run_systemctl=False)

        # Unfenced standby refuses PROMOTE_V1 even when watchdog enabled
        ha.atomic_write_json(paths.config_path, {
            'role': 'standby',
            'peer_host': '10.0.0.11',
            'ssh_port': 22,
            'known_hosts': SAMPLE_KNOWN_HOST,
            'watchdog': {'enabled': True},
        }, mode=0o600)
        paths.fence_file.unlink(missing_ok=True)
        with self.assertRaises(ha.HaError):
            ha.receive_stream(io.BytesIO(b'{"frame":"PROMOTE_V1"}\n'), paths=paths, run_db=False, run_systemctl=False)

        # Fenced standby with watchdog enabled accepts PROMOTE_V1
        ha.apply_standby_fence(paths, run_systemctl=False)
        res = ha.receive_stream(io.BytesIO(b'{"frame":"PROMOTE_V1"}\n'), paths=paths, run_db=False, run_systemctl=False)
        self.assertTrue(res['ok'])
        self.assertEqual('primary', res['role'])
        self.assertFalse(res['standby_fenced'])

    def test_watchdog_tick_failover_quorum_split_brain_and_failback(self) -> None:
        def make_state():
            return {'phase': 'watching', 'peer_down_sec': 0, 'peer_stable_sec': 0}

        def run_tick(cfg, state, now, probe_res, ping_ok=True, active_calls=0, hooks=None):
            hooks = hooks or {}
            logs = []
            calls = {'promote': [], 'demote': 0, 'sync': 0, 'remote_promote': 0}

            def _prom(**kw):
                calls['promote'].append(kw)
                if 'promote_exc' in hooks:
                    raise hooks['promote_exc']
                cfg['role'] = 'primary'

            def _dem():
                calls['demote'] += 1
                cfg['role'] = 'standby'

            def _sync():
                calls['sync'] += 1
                if 'sync_exc' in hooks:
                    raise hooks['sync_exc']

            def _rem_prom():
                calls['remote_promote'] += 1
                if 'remote_promote_exc' in hooks:
                    raise hooks['remote_promote_exc']

            res = ha.watchdog_tick(
                cfg,
                state,
                now,
                probe_fn=lambda: probe_res,
                ping_fn=lambda _h: ping_ok,
                active_calls_fn=lambda: active_calls,
                promote_fn=_prom,
                demote_fn=_dem,
                sync_fn=_sync,
                remote_promote_fn=_rem_prom,
                log_fn=logs.append,
            )
            return res, calls, logs

        # 1. Standby counts 0 -> 20s and auto-promotes; transient blip resets outage timer
        cfg1 = {
            'role': 'standby',
            'watchdog': {'enabled': True, 'preferred_role': 'standby', 'check_interval_sec': 5, 'failover_timeout_sec': 20},
        }
        st1 = make_state()
        r, c, _ = run_tick(cfg1, st1, 1000, {'ok': False, 'error': 'timeout'})
        self.assertEqual('counting_down', r)
        self.assertEqual(0, st1['peer_down_sec'])
        r, c, _ = run_tick(cfg1, st1, 1010, {'ok': False, 'error': 'timeout'})
        self.assertEqual('counting_down', r)
        self.assertEqual(10, st1['peer_down_sec'])
        # Transient healthy recovery resets peer_down_sec
        r, c, _ = run_tick(cfg1, st1, 1015, {'ok': True, 'role': 'primary', 'asterisk_active': True})
        self.assertEqual('healthy', r)
        self.assertEqual(0, st1['peer_down_sec'])
        # Continuous outage 20s -> promote (switchover=True when SSH alive + dead Asterisk)
        r, c, _ = run_tick(cfg1, st1, 1020, {'ok': True, 'role': 'primary', 'asterisk_active': False})
        self.assertEqual('counting_down', r)
        r, c, _ = run_tick(cfg1, st1, 1040, {'ok': True, 'role': 'primary', 'asterisk_active': False})
        self.assertEqual('promoted', r)
        self.assertEqual('primary', cfg1['role'])
        self.assertTrue(c['promote'][0]['switchover'])

        # 2. Standby with quorum_host refuses failover when both peer and quorum fail
        cfg2 = {
            'role': 'standby',
            'watchdog': {
                'enabled': True, 'preferred_role': 'standby',
                'check_interval_sec': 5, 'failover_timeout_sec': 20, 'quorum_host': '10.0.0.1',
            },
        }
        st2 = make_state()
        r, c, _ = run_tick(cfg2, st2, 2000, {'ok': False}, ping_ok=False)
        self.assertEqual('quorum_blocked', r)
        r, c, _ = run_tick(cfg2, st2, 2030, {'ok': False}, ping_ok=False)
        self.assertEqual('quorum_blocked', r)
        self.assertEqual([], c['promote'])
        self.assertEqual('standby', cfg2['role'])

        # 3. Primary with quorum_host self-fences when both peer and quorum fail for >= 20s
        cfg3 = {
            'role': 'primary',
            'watchdog': {
                'enabled': True, 'preferred_role': 'primary',
                'check_interval_sec': 5, 'failover_timeout_sec': 20, 'quorum_host': '10.0.0.1',
            },
        }
        st3 = make_state()
        r, c, _ = run_tick(cfg3, st3, 3000, {'ok': False}, ping_ok=False)
        self.assertEqual('quorum_down_counting', r)
        # If quorum stays reachable while peer is down, primary stays active
        r_stay, _, _ = run_tick(cfg3, st3, 3025, {'ok': False}, ping_ok=True)
        self.assertEqual('peer_unreachable', r_stay)
        self.assertEqual(0, st3['peer_down_sec'])
        r, c, _ = run_tick(cfg3, st3, 3030, {'ok': False}, ping_ok=False)
        self.assertEqual('quorum_down_counting', r)
        r, c, _ = run_tick(cfg3, st3, 3050, {'ok': False}, ping_ok=False)
        self.assertEqual('self_fenced_quorum', r)
        self.assertEqual(1, c['demote'])
        self.assertEqual('standby', cfg3['role'])

        # 4. Dual-primary split-brain self-fence when peer has newer promoted_at
        cfg4 = {'role': 'primary', 'promoted_at': 1000, 'watchdog': {'enabled': True, 'preferred_role': 'primary'}}
        st4 = make_state()
        r, c, _ = run_tick(cfg4, st4, 4000, {'ok': True, 'role': 'primary', 'promoted_at': 2000})
        self.assertEqual('self_fenced_split_brain', r)
        self.assertEqual(1, c['demote'])
        self.assertEqual('standby', cfg4['role'])

        # 5. Promoted secondary counts continuous 60s, resets on blip, waits for 0 calls, then syncs -> demotes -> PROMOTE_V1
        cfg5 = {
            'role': 'primary',
            '_local_version': '1.83.0',
            'watchdog': {
                'enabled': True, 'preferred_role': 'standby',
                'check_interval_sec': 5, 'failover_timeout_sec': 20,
                'auto_failback': True, 'failback_stable_sec': 60, 'failback_wait_idle': True,
            },
        }
        st5 = make_state()
        fenced_peer = {'ok': True, 'role': 'standby', 'standby_fenced': True, 'version': '1.83.0'}
        r, _, _ = run_tick(cfg5, st5, 5000, fenced_peer)
        self.assertEqual('failback_counting', r)
        r, _, _ = run_tick(cfg5, st5, 5030, fenced_peer)
        self.assertEqual(30, st5['peer_stable_sec'])
        # Blip resets stability counter to 0
        r, _, _ = run_tick(cfg5, st5, 5035, {'ok': False})
        self.assertEqual('peer_unreachable', r)
        self.assertEqual(0, st5['peer_stable_sec'])
        # Fresh continuous 60s
        run_tick(cfg5, st5, 5100, fenced_peer)
        r, c, _ = run_tick(cfg5, st5, 5160, fenced_peer, active_calls=2)
        self.assertEqual('waiting_idle', r)
        self.assertTrue(st5['waiting_idle'])
        self.assertEqual(0, c['sync'])
        # Calls drain -> executes sync -> demote -> remote_promote
        r, c, _ = run_tick(cfg5, st5, 5165, fenced_peer, active_calls=0)
        self.assertEqual('failed_back', r)
        self.assertEqual(1, c['sync'])
        self.assertEqual(1, c['demote'])
        self.assertEqual(1, c['remote_promote'])
        self.assertEqual('standby', cfg5['role'])

        # 6. Reverse sync failure aborts failback safely before demoting
        cfg6 = {
            'role': 'primary',
            'watchdog': {
                'enabled': True, 'preferred_role': 'standby',
                'check_interval_sec': 5, 'failover_timeout_sec': 20,
                'auto_failback': True, 'failback_stable_sec': 10, 'failback_wait_idle': False,
            },
        }
        st6 = make_state()
        run_tick(cfg6, st6, 6000, fenced_peer)
        r, c, _ = run_tick(cfg6, st6, 6010, fenced_peer, hooks={'sync_exc': ha.HaError('ssh lost')})
        self.assertEqual('failback_sync_failed', r)
        self.assertEqual(1, c['sync'])
        self.assertEqual(0, c['demote'])
        self.assertEqual('primary', cfg6['role'])

        # 7. PROMOTE_V1 failure after demote triggers safe non-forced rollback when peer is still standby
        cfg7 = {
            'role': 'primary',
            'watchdog': {
                'enabled': True, 'preferred_role': 'standby',
                'check_interval_sec': 5, 'failover_timeout_sec': 20,
                'auto_failback': True, 'failback_stable_sec': 10, 'failback_wait_idle': False,
            },
        }
        st7 = make_state()
        run_tick(cfg7, st7, 7000, fenced_peer)
        r, c, _ = run_tick(cfg7, st7, 7010, fenced_peer, hooks={'remote_promote_exc': ha.HaError('remote failed')})
        self.assertEqual('failback_rolled_back', r)
        self.assertEqual(1, c['demote'])
        self.assertEqual(1, c['remote_promote'])
        self.assertFalse(c['promote'][0]['force'])
        self.assertFalse(c['promote'][0]['allow_readdress'])
        self.assertEqual('primary', cfg7['role'])

        # 7b. If PROMOTE_V1 errored after peer already promoted, re-probe sees primary and avoids split-brain rollback
        cfg7b = {
            'role': 'primary',
            'watchdog': {
                'enabled': True, 'preferred_role': 'standby',
                'check_interval_sec': 5, 'failover_timeout_sec': 20,
                'auto_failback': True, 'failback_stable_sec': 10, 'failback_wait_idle': False,
            },
        }
        st7b = make_state()
        run_tick(cfg7b, st7b, 7100, fenced_peer)
        probes = iter([fenced_peer, {'ok': True, 'role': 'primary', 'asterisk_active': True}])
        calls7b = {'promote': 0, 'demote': 0}
        r7b = ha.watchdog_tick(
            cfg7b, st7b, 7110,
            probe_fn=lambda: next(probes),
            ping_fn=lambda _h: True,
            active_calls_fn=lambda: 0,
            promote_fn=lambda **kw: calls7b.__setitem__('promote', calls7b['promote'] + 1),
            demote_fn=lambda: (calls7b.__setitem__('demote', calls7b['demote'] + 1), cfg7b.__setitem__('role', 'standby')),
            sync_fn=lambda: None,
            remote_promote_fn=lambda: (_ for _ in ()).throw(ha.HaError('ssh dropped')),
            log_fn=lambda _m: None,
        )
        self.assertEqual('failed_back', r7b)
        self.assertEqual(1, calls7b['demote'])
        self.assertEqual(0, calls7b['promote'])
        self.assertEqual('standby', cfg7b['role'])

        # 7c. Dual-primary split-brain tie-breaker when promoted_at timestamps are equal
        cfg_tie = {
            'role': 'primary', 'promoted_at': 1000,
            '_local_pubkey': 'ssh-ed25519 AAAA_SMALLER',
            'peer_pubkey': 'ssh-ed25519 ZZZZ_LARGER',
            'watchdog': {'enabled': True, 'preferred_role': 'primary'},
        }
        st_tie = make_state()
        r_tie, c_tie, _ = run_tick(
            cfg_tie, st_tie, 7200,
            {'ok': True, 'role': 'primary', 'promoted_at': 1000, 'preferred_role': 'primary'},
        )
        self.assertEqual('self_fenced_split_brain', r_tie)
        self.assertEqual(1, c_tie['demote'])

        # 8. Unexpected promote failure returns promote_failed instead of crashing watchdog loop
        cfg8 = {
            'role': 'standby',
            'watchdog': {'enabled': True, 'preferred_role': 'standby', 'check_interval_sec': 5, 'failover_timeout_sec': 20},
        }
        st8 = make_state()
        run_tick(cfg8, st8, 8000, {'ok': False})
        r, c, _ = run_tick(cfg8, st8, 8020, {'ok': False}, hooks={'promote_exc': ha.HaError('db error')})
        self.assertEqual('promote_failed', r)
        self.assertEqual('standby', cfg8['role'])
        self.assertEqual('watching', st8['phase'])

    def test_cmd_boot_guard_fences_rebooted_primary_when_peer_is_primary(self) -> None:
        paths = self._sandbox_paths()
        paths.key_path.write_text('PRIVATE-KEY\n', encoding='utf-8')
        Path(str(paths.key_path) + '.pub').write_text(SAMPLE_PUBKEY + '\n', encoding='utf-8')
        ha.atomic_write_json(paths.config_path, {
            'role': 'primary',
            'peer_host': '10.0.0.12',
            'ssh_port': 22,
            'known_hosts': SAMPLE_KNOWN_HOST,
            'peer_pubkey': SAMPLE_PUBKEY,
            'watchdog': {'enabled': True, 'preferred_role': 'primary'},
        }, mode=0o600)

        # Peer already took over as primary -> boot-guard fences local node as standby
        with patch.object(ha, '_ssh_call', return_value={'ok': True, 'role': 'primary'}):
            rc = ha.cmd_boot_guard(paths=paths, run_systemctl=False, max_attempts=1, retry_delay=0)
        self.assertEqual(0, rc)
        self.assertTrue(paths.fence_file.is_file())
        self.assertEqual('standby', ha.read_json(paths.config_path)['role'])

        # Reset as primary when peer is standby -> remains primary
        paths.fence_file.unlink(missing_ok=True)
        ha.atomic_write_json(paths.config_path, {
            'role': 'primary',
            'peer_host': '10.0.0.12',
            'ssh_port': 22,
            'known_hosts': SAMPLE_KNOWN_HOST,
            'watchdog': {'enabled': True, 'preferred_role': 'primary'},
        }, mode=0o600)
        with patch.object(ha, '_ssh_call', return_value={'ok': True, 'role': 'standby'}):
            rc2 = ha.cmd_boot_guard(paths=paths, run_systemctl=False, max_attempts=1, retry_delay=0)
        self.assertEqual(0, rc2)
        self.assertFalse(paths.fence_file.exists())
        self.assertEqual('primary', ha.read_json(paths.config_path)['role'])

        # Peer AND quorum_host both unreachable -> fail closed as standby
        ha.atomic_write_json(paths.config_path, {
            'role': 'primary',
            'peer_host': '10.0.0.12',
            'ssh_port': 22,
            'known_hosts': SAMPLE_KNOWN_HOST,
            'peer_pubkey': SAMPLE_PUBKEY,
            'watchdog': {'enabled': True, 'preferred_role': 'primary', 'quorum_host': '10.0.0.1'},
        }, mode=0o600)
        with patch.object(ha, '_ssh_call', side_effect=ha.HaError('unreachable')), \
             patch.object(ha, '_ping_host', return_value=False):
            rc3 = ha.cmd_boot_guard(paths=paths, run_systemctl=False, max_attempts=1, retry_delay=0)
        self.assertEqual(0, rc3)
        self.assertTrue(paths.fence_file.is_file())
        self.assertEqual('standby', ha.read_json(paths.config_path)['role'])

        # Dirty DB marker blocks non-forced promote
        paths.db_dirty_file.write_text('sync_started=1\n', encoding='utf-8')
        with self.assertRaises(ha.HaError):
            ha.cmd_promote(['--yes'], paths=paths)

        # Corrupt AstDB SQLite file raises HaError instead of returning empty b'{}'
        bad_astdb = self.base / 'corrupt_astdb.sqlite3'
        bad_astdb.write_bytes(b'not a sqlite file')
        with self.assertRaises(ha.HaError):
            ha._export_astdb_json(bad_astdb)

    def test_priv_ha_handler_security(self) -> None:
        ha_sh = (ROOT_DIR / 'conf/sbin/aipbx-priv.d/ha.sh').read_text(encoding='utf-8')
        self.assertIn('systemd-run --pipe --wait', ha_sh)
        self.assertIn('systemd-run --quiet --collect --unit=aipbx-ha-sync', ha_sh)
        self.assertIn('systemd-run --quiet --collect --unit=aipbx-ha-promote', ha_sh)
        self.assertIn('systemd-run --quiet --collect --unit=aipbx-ha-demote', ha_sh)
        self.assertIn('systemd-run --quiet --collect --unit=aipbx-ha-install-keepalived', ha_sh)
        for sub in ('ensure-key', 'scan-host', 'watchdog-configure', 'watchdog-disable', 'install-keepalived'):
            self.assertIn(f'{sub})', ha_sh)
        self.assertIn('/run/aipbx-update.lock', ha_sh)
        self.assertIn('/usr/local/sbin/aipbx-ha', ha_sh)
        self.assertIn('RE_HA_IPV4', ha_sh)
        self.assertIn('unknown ha command', ha_sh)

    def test_strip_sql_definers_preserves_sql_security_invoker_and_reserved_chat_user(self) -> None:
        from ha_replication import _strip_sql_definers
        from validators import RESERVED_DB_USERS

        self.assertIn('aipbx_chat', RESERVED_DB_USERS)
        inv = b'/*!50013 DEFINER=`aipbx_migrator`@`localhost` SQL SECURITY INVOKER */\n'
        self.assertEqual(b'/*!50013 SQL SECURITY INVOKER */\n', _strip_sql_definers(inv))
        defn = b'/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */\r\n'
        self.assertEqual(b'/*!50013 SQL SECURITY DEFINER */\r\n', _strip_sql_definers(defn))
        trig = b'/*!50017 DEFINER=`root`@`localhost`*/ CREATE TRIGGER t1\n'
        self.assertEqual(b'CREATE TRIGGER t1\n', _strip_sql_definers(trig))
        proc = b'CREATE DEFINER=`root`@`localhost` PROCEDURE p1()\n'
        self.assertEqual(b'CREATE PROCEDURE p1()\n', _strip_sql_definers(proc))


if __name__ == '__main__':
    unittest.main()
