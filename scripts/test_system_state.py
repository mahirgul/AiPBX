#!/usr/bin/env python3
from datetime import datetime
import importlib.machinery
import importlib.util
import json
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

loader = importlib.machinery.SourceFileLoader('system_state', str(Path(__file__).resolve().parents[1] / 'conf/sbin/aipbx-system-state'))
spec = importlib.util.spec_from_loader('system_state', loader)
state = importlib.util.module_from_spec(spec)
loader.exec_module(state)


storage_loader = importlib.machinery.SourceFileLoader(
    'backup_storage', str(Path(__file__).resolve().parents[1] / 'conf/sbin/aipbx-backup-storage'))
storage_spec = importlib.util.spec_from_loader('backup_storage', storage_loader)
storage = importlib.util.module_from_spec(storage_spec)
storage_loader.exec_module(storage)


class SystemStateTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.base = Path(self.temp.name)
        self.legacy = self.base / 'portal'
        self.legacy.mkdir()
        self.root = self.base / 'system'

    def prepare(self):
        state.prepare(self.root, self.legacy, os.getgid(), self.base / 'lock')

    def test_remote_storage_paths_and_transport_options_are_bounded(self):
        with tempfile.TemporaryDirectory() as work:
            folder = Path(work)
            nfs = {'type': 'nfs', 'host': 'nas.example.net', 'export': '/archive', 'path': 'pbx/backups'}
            cfg = storage.validate(nfs, {}, folder)
            self.assertEqual('pbx/backups', cfg['path'])
            for change in ({'path': '../data'}, {'path': '/absolute'}, {'host': '-o'},
                           {'export': '/backup/../../outside'}, {'remote_keep': '366'}):
                with self.assertRaises(storage.BackupError):
                    storage.validate(nfs | change, {}, folder)
            with patch.object(storage, 'run') as command, patch.object(storage, 'PRIVATE', self.base):
                with storage.backend(cfg, folder) as (config, base):
                    self.assertEqual(folder / 'rclone.conf', config)
                    mountpoint = command.call_args.args[1][-1]
                    self.assertEqual(str(mountpoint / 'pbx/backups'), base)
                    self.assertIn('nosuid,nodev,noexec,nosymfollow', command.call_args.args[1][3])
                self.assertEqual('umount', command.call_args.args[0])
                self.assertFalse(mountpoint.exists())
            self.assertEqual('aipbx:archives/x', storage.location('aipbx:', 'archives/x'))
            self.assertEqual('aipbx:bucket/pbx/archives', storage.location('aipbx:bucket/pbx', 'archives'))

    def test_failed_nfs_unmount_does_not_remove_remote_files(self):
        work = self.base / 'workspace'
        work.mkdir()
        remote = None

        def command(operation, arguments, **options):
            nonlocal remote
            if operation == 'mount':
                remote = arguments[-1] / 'remote-backup'
                remote.write_text('leave this intact')
            else:
                raise storage.BackupError('umount failed')

        cfg = storage.validate({'type': 'nfs', 'host': 'nas.example.net', 'export': '/archive'}, {}, work)
        with patch.object(storage, 'run', command), patch.object(storage, 'PRIVATE', self.base):
            with self.assertRaises(storage.BackupError), storage.backend(cfg, work):
                pass
        self.assertEqual('leave this intact', remote.read_text())
        self.assertNotEqual(work, remote.parent.parent)

    def test_storage_validates_recovery_and_sftp_fields(self):
        valid = {'type': 'sftp', 'host': 'new.example', 'user': 'backup', 'secret': 'private',
                 'port': '2222', 'known_hosts': '[new.example]:2222 ssh-ed25519 YWJj'}
        cfg = storage.validate(valid, {}, self.base)
        self.assertEqual('2222', cfg['port'])
        self.assertEqual('private', storage.validate(valid | {'secret': ''}, cfg, self.base)['secret'])
        for change in ({'known_hosts': ''}, {'port': '65536'}, {'secret': 'one\ntwo'},
                       {'type': 'ftp'}, {'mode': 'restic', 'restic_password': 'short'}):
            with self.assertRaises(storage.BackupError):
                storage.validate(valid | change, {}, self.base)
        for value in ('aipbx-20261202-0230.tar.gz', 'aipbx-20261202-0230-a.tar.gz.age'):
            self.assertRegex(value, storage.ARCHIVE)
        for value in ('aipbx-20261202-0230.tar.gz.age.partial', '../aipbx-20261202-0230.tar.gz.age'):
            self.assertIsNone(storage.ARCHIVE.fullmatch(value))

    def test_ftps_transfer_requires_tls_and_passes_credentials_on_stdin(self):
        cfg = {'type': 'ftps', 'host': 'ftp.example', 'port': '21', 'user': 'backup', 'secret': 'secret-test'}
        archive = self.base / 'test.age'
        with patch.object(storage, 'run') as command:
            storage.transfer(cfg, None, archive, 'aipbx:archive/test.age', upload=True)
            operation, args = command.call_args.args
            self.assertEqual('curl', operation)
            self.assertEqual('--disable', args[0])
            self.assertIn('--ssl-reqd', args)
            self.assertNotIn(cfg['secret'], ' '.join(map(str, args)))
            self.assertIn(b'secret-test', command.call_args.kwargs['data'])

    def test_encrypted_destination_refuses_to_send_plaintext(self):
        with patch.object(storage, 'run') as command:
            with self.assertRaises(storage.BackupError):
                storage.push_archive({'encrypted': True}, self.base, 'aipbx-20261202-0230', self.base)
            command.assert_not_called()

    def test_backup_policy_validates_and_selects_schedule(self):
        self.prepare()
        sunday = datetime(2026, 12, 6, 2, 30)
        self.assertTrue(state.backup_due(sunday, self.root))
        self.assertFalse(state.backup_due(sunday.replace(minute=31), self.root))
        path = self.root / state.BACKUP_POLICY
        for frequency, date, other in [
            ('weekly', sunday, sunday.replace(day=7)),
            ('monthly', sunday, sunday.replace(day=13)),
        ]:
            args = [frequency, '02', '30', '0', '6', '14', '4']
            path.write_text(json.dumps(state.backup_policy(args)))
            self.assertTrue(state.backup_due(date, self.root))
            self.assertFalse(state.backup_due(other, self.root))
        args[0] = 'disabled'
        path.write_text(json.dumps(state.backup_policy(args)))
        self.assertFalse(state.backup_due(sunday, self.root))
        for index, value in [(0, 'hourly'), (1, '24'), (2, '0;'), (3, '7'), (4, '29'), (5, '0'), (6, '366')]:
            invalid = args.copy()
            invalid[index] = value
            with self.assertRaises(ValueError):
                state.backup_policy(invalid)

    def test_legacy_keep_command_updates_the_active_policy(self):
        self.prepare()
        state.update_backup_policy({'days': 21}, os.getgid(), self.root)
        self.assertEqual('21\n', (self.root / 'backup-keep-days').read_text())
        path = self.root / state.BACKUP_POLICY
        policy = state.backup_policy(['weekly', '02', '30', '0', '6', '21', '4'])
        state.update_backup_policy(policy, os.getgid(), self.root)
        state.update_backup_policy({'days': 28}, os.getgid(), self.root)
        policy['days'] = 28
        self.assertEqual(policy, json.loads(path.read_text()))

    def test_backup_clock_change_runs_the_missing_slot_once(self):
        self.prepare()
        spring = datetime(2026, 3, 29, 3, 0)
        self.assertTrue(state.backup_due(spring, self.root, spring.replace(hour=1, minute=59)))
        self.assertFalse(state.backup_due(spring.replace(minute=1), self.root, spring))
        autumn = datetime(2026, 10, 25, 2, 30)
        self.assertTrue(state.backup_due(autumn, self.root))
        self.assertFalse(state.backup_due(autumn.replace(fold=1), self.root))

    def test_backup_pruning_preserves_safety_current_and_incomplete_directories(self):
        self.prepare()
        directory = self.base / 'backups'
        directory.mkdir()
        (self.root / state.BACKUP_POLICY).write_text(json.dumps({'days': 14, 'count': 2}))
        now = 1765000000

        def backup(name, age, complete=True):
            path = directory / name
            path.mkdir()
            (path / 'db.sql.gz').touch()
            if complete:
                (path / 'config.tgz').touch()
            os.utime(path, (now - age, now - age))
            return path

        current = backup('aipbx-20261206-0230', 0)
        newest = backup('aipbx-20261205-0230', 86400)
        excess = backup('aipbx-20261204-0230', 2 * 86400)
        old = backup('aipbx-20261106-0230', 30 * 86400)
        safety = backup('aipbx-20261102-0240-a-before-restore', 34 * 86400)
        incomplete = backup('aipbx-20261102-0230', 34 * 86400, False)
        state.backup_prune(directory, current.name, '', self.root, now)
        self.assertEqual(set(directory.iterdir()), {current, newest, safety, incomplete})
        self.assertFalse(excess.exists())
        self.assertFalse(old.exists())

    def test_backup_status_keeps_last_success_on_a_failed_run(self):
        self.prepare()
        name = 'aipbx-20261206-0230'
        state.backup_status(['success', '1765000000', name, '123', ''], self.root, os.getgid())
        path = self.root / 'backup-status.json'
        previous = json.loads(path.read_text())
        state.backup_status(['running', '1765000001', '', '0', ''], self.root, os.getgid())
        self.assertEqual('running', json.loads(path.read_text())['state'])
        state.backup_status(['failed', '1765000001', name, '125', 'copy'], self.root, os.getgid())
        failed = json.loads(path.read_text())
        self.assertEqual('failed', failed['state'])
        self.assertEqual('copy', failed['error'])
        self.assertEqual(125, failed['bytes'])
        self.assertEqual(previous['finished_at'], failed['last_success_at'])
        self.assertEqual(0o640, path.stat().st_mode & 0o777)
        with self.assertRaises(ValueError):
            state.backup_status(['failed', '1765000001', name, '0', 'raw logs'], self.root, os.getgid())

    def test_backup_snapshot_status_is_independent_of_the_archive_result(self):
        self.prepare()
        name = 'aipbx-20261206-0230'
        state.backup_status(['success', '1765000000', name, '123', '', 'success', 's3', 'scheduled', '1'],
                            self.root, os.getgid())
        path = self.root / 'backup-status.json'
        with patch.object(state.time, 'time', return_value=1765000100):
            state.backup_snapshot(['ok'], self.root, os.getgid())
        data = json.loads(path.read_text())
        self.assertEqual('ok', data['snapshot_status'])
        self.assertEqual(1765000100, data['last_snapshot_ok'])
        self.assertEqual('success', data['state'])
        self.assertEqual('success', data['scheduled_state'], 'a snapshot does not rewrite the archive result')

        with patch.object(state.time, 'time', return_value=1765000200):
            state.backup_snapshot(['failed'], self.root, os.getgid())
        data = json.loads(path.read_text())
        self.assertEqual('failed', data['snapshot_status'])
        self.assertEqual(1765000100, data['last_snapshot_ok'], 'a failure keeps the last successful time')
        self.assertEqual('success', data['state'], 'the local archive stays successful')

        # A later archive/failed status keeps the snapshot fields.
        state.backup_status(['failed', '1765000001', name, '125', 'copy'], self.root, os.getgid())
        data = json.loads(path.read_text())
        self.assertEqual('failed', data['snapshot_status'])
        self.assertEqual('failed', data['state'])
        with self.assertRaises(ValueError):
            state.backup_snapshot(['maybe'], self.root, os.getgid())

    def test_safety_and_manual_backups_do_not_refresh_the_scheduled_check(self):
        self.prepare()
        status = self.root / 'backup-status.json'
        name = 'aipbx-20261206-0230'
        with patch.object(state.time, 'time', side_effect=[1000, 2000, 3000, 4000]):
            state.backup_status(['success', '900', name, '100', '', 'success', 'ssh', 'scheduled', '1'], self.root, os.getgid())
            state.backup_status(['success', '1900', name + '-before-update', '100', '', 'none', 'none', 'safety', '1'], self.root, os.getgid())
            state.backup_status(['success', '2900', name, '100', '', 'none', 'none', 'manual', '1'], self.root, os.getgid())
            self.assertEqual(1000, json.loads(status.read_text())['last_scheduled_at'])
            state.backup_status(['failed', '3900', name, '100', 'copy', 'failed', 'ssh', 'scheduled', '1'], self.root, os.getgid())
        health = json.loads(status.read_text())
        self.assertEqual('success', health['scheduled_state'])
        self.assertEqual(4000, health['last_scheduled_at'])
        self.assertEqual(3000, health['last_manual_at'])
        self.assertEqual(2000, health['last_safety_at'])
        self.assertEqual(1000, health['last_remote_at'])
        self.assertEqual('failed', health['remote_outcome'])

    def test_retention_and_catalog_migrate_once_but_job_states_do_not(self):
        (self.legacy / 'backup-keep-days').write_text('21\n')
        (self.legacy / 'update-status.json').write_text('{"state":"running","waiting_calls":999}')
        (self.legacy / 'sound-packs').mkdir()
        key = 'core-tr-wav'
        (self.legacy / 'sound-packs.json').write_text(json.dumps({key: {'version': '1.2', 'path': '/evil', 'files': 1}}))
        (self.legacy / 'sound-packs' / (key + '.list')).write_text('digits/1.wav\n')
        self.prepare()
        self.assertEqual('21\n', (self.root / 'backup-keep-days').read_text())
        self.assertFalse((self.root / 'update-status.json').exists())
        catalog = json.loads((self.root / 'sound-packs.json').read_text())
        self.assertEqual('/var/lib/asterisk/sounds/tr', catalog[key]['path'])
        self.assertEqual('digits/1.wav\n', (self.root / 'sound-packs' / (key + '.list')).read_text())
        (self.legacy / 'backup-keep-days').write_text('99\n')
        self.prepare()
        self.assertEqual('21\n', (self.root / 'backup-keep-days').read_text())
        self.assertEqual(0o750, self.root.stat().st_mode & 0o777)
        self.assertEqual(0o700, (self.root / 'private').stat().st_mode & 0o777)

    def test_legacy_symlink_is_not_read_or_chmodded(self):
        canary = self.base / 'canary'
        canary.write_text('private')
        canary.chmod(0o600)
        (self.legacy / 'backup-keep-days').symlink_to(canary)
        with self.assertRaises(OSError): self.prepare()
        self.assertEqual('private', canary.read_text())
        self.assertEqual(0o600, canary.stat().st_mode & 0o777)
        self.assertFalse((self.root / '.initialized').exists())

    def test_manifest_traversal_is_rejected_before_commit(self):
        (self.legacy / 'sound-packs').mkdir()
        (self.legacy / 'sound-packs.json').write_text('{"core-en-wav":{"version":"current"}}')
        (self.legacy / 'sound-packs/core-en-wav.list').write_text('../../etc/shadow\n')
        with self.assertRaises(ValueError): self.prepare()
        self.assertFalse((self.root / '.initialized').exists())
        self.assertFalse((self.root / 'sound-packs.json').exists())

    def test_pending_network_change_must_finish_before_migration(self):
        (self.legacy / 'netcfg').mkdir()
        (self.legacy / 'netcfg/state.json').write_text('{"state":"pending"}')
        with self.assertRaises(state.Refused): self.prepare()
        self.assertFalse((self.root / '.initialized').exists())

    def test_portal_fd_rejects_parent_symlink_and_hardlink(self):
        outside = self.base / 'outside'
        outside.mkdir()
        (outside / 'input').write_text('private')
        (self.legacy / 'stage').symlink_to(outside, target_is_directory=True)
        with self.assertRaises(OSError): state.open_portal(('stage', 'input'), 1024, self.legacy, {os.getuid()})
        os.link(outside / 'input', self.legacy / 'input')
        with self.assertRaises(ValueError): state.open_portal(('input',), 1024, self.legacy, {os.getuid()})

    def test_open_fd_pins_original_despite_portal_rename(self):
        path = self.legacy / 'input'
        path.write_bytes(b'validated original')
        fd = state.open_portal(('input',), 1024, self.legacy, {os.getuid()})
        path.rename(self.legacy / 'old')
        path.symlink_to('/etc/passwd')
        with os.fdopen(fd, 'rb') as stream: self.assertEqual(b'validated original', stream.read())

    def test_snapshot_limits_and_fifo_do_not_block(self):
        (self.legacy / 'input').write_bytes(b'x' * 65)
        with self.assertRaises(ValueError): state.open_portal(('input',), 64, self.legacy, {os.getuid()})
        os.mkfifo(self.legacy / 'fifo')
        with self.assertRaises(ValueError): state.open_portal(('fifo',), 64, self.legacy, {os.getuid()})

    def test_state_directory_symlink_and_writable_namespace_are_rejected(self):
        self.root.symlink_to(self.legacy, target_is_directory=True)
        with self.assertRaises(OSError): self.prepare()
        self.root.unlink()
        self.root.mkdir()
        self.root.chmod(0o777)
        with self.assertRaises(ValueError): self.prepare()

    def test_update_policy_validates_and_checks_due_schedule(self):
        self.prepare()
        sunday = datetime(2026, 12, 6, 3, 30)
        # Opt-in disabled by default when policy file is absent.
        self.assertFalse(state.update_due(sunday, self.root))

        policy = state.update_policy(['weekly', '03', '30', '0', '6', '1', '0', '1', 'skip', '1'])
        state.save_update_policy(policy, os.getgid(), self.root)
        self.assertTrue(state.update_due(sunday, self.root))
        self.assertFalse(state.update_due(sunday.replace(minute=31), self.root))
        self.assertFalse(state.update_due(sunday.replace(day=7), self.root))

        # Enabled schedule still skips if no targets are selected.
        no_targets = state.update_policy(['daily', '03', '30', '0', '1', '0', '0', '0', 'wait', '0'])
        state.save_update_policy(no_targets, os.getgid(), self.root)
        self.assertFalse(state.update_due(sunday, self.root))

        # Monthly schedule & DST spring-forward / autumn fold safety.
        monthly = state.update_policy(['monthly', '02', '30', '0', '25', '1', '1', '0', 'wait', '1'])
        self.assertEqual(1, monthly['update_aipbx'])
        state.save_update_policy(monthly, os.getgid(), self.root)
        autumn = datetime(2026, 10, 25, 2, 30)
        self.assertTrue(state.update_due(autumn, self.root))
        self.assertFalse(state.update_due(autumn.replace(fold=1), self.root))

        daily = state.update_policy(['daily', '02', '30', '0', '1', '1', '0', '0', 'skip', '1'])
        state.save_update_policy(daily, os.getgid(), self.root)
        spring = datetime(2026, 3, 29, 3, 0)
        self.assertTrue(state.update_due(spring, self.root, spring.replace(hour=1, minute=59)))

        valid = ['daily', '03', '30', '0', '1', '1', '0', '1', 'skip', '1']
        for idx, bad in [(0, 'hourly'), (1, '24'), (2, '60'), (3, '7'), (4, '29'), (5, '2'), (8, 'force'), (9, 'x')]:
            invalid = valid.copy()
            invalid[idx] = bad
            with self.assertRaises(ValueError):
                state.update_policy(invalid)

    def test_update_channel_validates_and_persists_atomically(self):
        self.prepare()
        state.save_update_channel('next', os.getgid(), self.root)
        path = self.root / state.UPDATE_CHANNEL
        self.assertEqual('next\n', path.read_text())
        self.assertEqual(0o640, path.stat().st_mode & 0o777)

        state.save_update_channel('stable', os.getgid(), self.root)
        self.assertEqual('stable\n', path.read_text())

        for bad in ('', 'main', 'nightly', '../next', 'next;id', 'STABLE'):
            with self.assertRaises(ValueError):
                state.update_channel(bad)

    def test_reboot_policy_schedule_disarm_and_status(self):
        self.prepare()
        sunday = datetime(2026, 12, 6, 4, 0)
        # Opt-in disabled by default even when reboot_required=True.
        self.assertFalse(state.reboot_due(sunday, self.root, reboot_required=True))

        # Weekly schedule: never fires unless reboot_required=True.
        weekly = state.reboot_policy(['weekly', '04', '00', '0', 'wait'])
        state.save_reboot_policy(weekly, os.getgid(), self.root)
        self.assertFalse(state.reboot_due(sunday, self.root, reboot_required=False))
        self.assertTrue(state.reboot_due(sunday, self.root, reboot_required=True))
        self.assertFalse(state.reboot_due(sunday.replace(day=7), self.root, reboot_required=True))

        # One-shot schedule fires at chosen hour:minute and disarms cleanly preserving time.
        once = state.reboot_policy(['once', '03', '45', '2', 'skip'])
        state.save_reboot_policy(once, os.getgid(), self.root)
        self.assertTrue(state.reboot_due(datetime(2026, 12, 7, 3, 45), self.root, reboot_required=True))
        state.disarm_reboot_policy(os.getgid(), self.root)
        disarmed = json.loads((self.root / state.REBOOT_POLICY).read_text())
        self.assertEqual('disabled', disarmed['mode'])
        self.assertEqual(3, disarmed['hour'])
        self.assertEqual(45, disarmed['minute'])

        # Status sanitization and validation.
        state.save_reboot_status(['waiting', 'Waiting\nfor calls', 'scheduled'], os.getgid(), self.root)
        st = json.loads((self.root / state.REBOOT_STATUS).read_text())
        self.assertEqual('waiting', st['state'])
        self.assertEqual('Waiting for calls', st['step'])
        self.assertEqual('scheduled', st['triggered_by'])
        with self.assertRaises(ValueError):
            state.save_reboot_status(['bogus', 'msg', 'manual'], os.getgid(), self.root)

        valid = ['daily', '04', '00', '0', 'skip']
        for idx, bad in [(0, 'monthly'), (1, '24'), (2, '60'), (3, '7'), (4, 'force')]:
            invalid = valid.copy()
            invalid[idx] = bad
            with self.assertRaises(ValueError):
                state.reboot_policy(invalid)


if __name__ == '__main__': unittest.main()
