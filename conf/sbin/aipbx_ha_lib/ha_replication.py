"""AstDB, MariaDB dump/restore, and config archive replication helpers for aipbx-ha."""
from __future__ import annotations

import grp
import gzip
import hashlib
import json
import os
from pathlib import Path
import pwd
import re
import signal
import sqlite3
import stat
import subprocess
import tarfile
import tempfile

from ha_sys import (
    _asterisk_ids,
    _run,
    _unit_is_active,
    _www_data_ids,
    atomic_write_bytes,
    read_env_value,
)
from validators import (
    HA_ALLOWED_FILES,
    HaError,
    HaPaths,
    MAX_DB_BYTES,
    RE_DB_NAME,
    RE_DB_USER,
    RESERVED_DB_USERS,
    SKIP_ON_RECEIVE_ASTERISK,
    _clean_tar_path,
    _tar_root_of,
    filter_astdb_entries,
    merge_runtime_env,
    validate_tar_members,
)


def _sha256_file(path: Path) -> str:
    h = hashlib.sha256()
    with path.open('rb') as f:
        while True:
            chunk = f.read(1024 * 1024)
            if not chunk:
                break
            h.update(chunk)
    return h.hexdigest()


def _export_astdb_json(astdb_path: Path) -> bytes:
    if not astdb_path.is_file():
        return b'{}'
    src = sqlite3.connect(f'file:{astdb_path}?mode=ro', uri=True, timeout=10)
    mem = sqlite3.connect(':memory:')
    try:
        src.backup(mem)
        rows = mem.execute('SELECT key, value FROM astdb').fetchall()
    except sqlite3.Error:
        rows = []
    finally:
        mem.close()
        src.close()
    filtered = filter_astdb_entries({str(k): str(v) for k, v in rows})
    return json.dumps(filtered, ensure_ascii=False, sort_keys=True).encode('utf-8')


def _import_astdb_json(astdb_path: Path, raw_json: bytes, check_asterisk: bool = True) -> None:
    if check_asterisk and _unit_is_active('asterisk.service'):
        raise HaError('Refused to write AstDB while asterisk.service is active')
    data = json.loads(raw_json.decode('utf-8'))
    if not isinstance(data, dict):
        raise HaError('Invalid AstDB JSON payload')
    filtered = filter_astdb_entries({str(k): str(v) for k, v in data.items()})

    astdb_path.parent.mkdir(mode=0o755, parents=True, exist_ok=True)
    ast_uid, ast_gid = _asterisk_ids()
    fd, tmp_name = tempfile.mkstemp(prefix='.astdb-ha-', dir=astdb_path.parent)
    os.close(fd)
    tmp_path = Path(tmp_name)
    try:
        conn = sqlite3.connect(str(tmp_path), timeout=10)
        try:
            conn.execute('CREATE TABLE astdb (key VARCHAR(256), value VARCHAR(256), PRIMARY KEY(key))')
            conn.executemany(
                'INSERT INTO astdb (key, value) VALUES (?, ?)',
                [(str(k)[:256], str(v)[:256]) for k, v in filtered.items()],
            )
            conn.commit()
        finally:
            conn.close()
        if os.geteuid() == 0:
            os.chown(tmp_path, ast_uid, ast_gid)
        os.chmod(tmp_path, 0o660)
        for suffix in ('-wal', '-shm', '-journal'):
            Path(str(astdb_path) + suffix).unlink(missing_ok=True)
        os.replace(tmp_path, astdb_path)
    finally:
        tmp_path.unlink(missing_ok=True)


def _dump_mariadb_gz(db_name: str, out_gz: Path) -> None:
    if not RE_DB_NAME.fullmatch(db_name):
        raise HaError(f'Invalid DB_NAME: {db_name}')
    env = {'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'HOME': '/root', 'LC_ALL': 'C'}
    proc = subprocess.Popen(
        [
            'mysqldump', '--single-transaction', '--routines', '--triggers',
            '--events', '--hex-blob', '--databases', db_name,
        ],
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
        env=env,
        start_new_session=True,
    )
    tail = b''
    try:
        assert proc.stdout is not None
        with gzip.open(out_gz, 'wb') as gz:
            while True:
                chunk = proc.stdout.read(1024 * 1024)
                if not chunk:
                    break
                gz.write(chunk)
                tail = (tail + chunk)[-4096:]
        _, err_bytes = proc.communicate(timeout=3600)
    except BaseException:
        try:
            os.killpg(proc.pid, signal.SIGKILL)
        except ProcessLookupError:
            pass
        proc.wait()
        raise
    if proc.returncode != 0 or b'Dump completed' not in tail:
        err = err_bytes.decode('utf-8', errors='replace').strip()[:300]
        raise HaError(f'mysqldump failed: {err or "incomplete dump"}')


def _validate_dump_gz(dump_gz: Path) -> None:
    size = 0
    tail = b''
    try:
        with gzip.open(dump_gz, 'rb') as f:
            while True:
                block = f.read(1024 * 1024)
                if not block:
                    break
                size += len(block)
                if size > MAX_DB_BYTES:
                    raise HaError('Database dump exceeds maximum allowed size')
                tail = (tail + block)[-4096:]
    except (OSError, EOFError) as exc:
        raise HaError(f'Corrupt database dump: {exc}') from exc
    if b'Dump completed' not in tail:
        raise HaError('Database dump is incomplete')


def _strip_sql_definers(line: bytes) -> bytes:
    if re.match(rb'^/\*!50013 DEFINER=.* SQL SECURITY (?:DEFINER|INVOKER) \*/\r?\n?\Z', line):
        return b''
    line = re.sub(rb'/\*!50(?:017|020|117) DEFINER=[^*]*\*/ ?', b'', line)
    line = re.sub(rb'^CREATE DEFINER=`[^`]*`@`[^`]*` ', b'CREATE ', line)
    return line


def _restore_mariadb_gz(paths: HaPaths, dump_gz: Path) -> None:
    db_name = read_env_value(paths.env_file, 'DB_NAME', 'asterisk')
    if not RE_DB_NAME.fullmatch(db_name):
        db_name = 'asterisk'

    user = read_env_value(paths.migrator_env_file, 'MIGRATOR_DB_USER')
    password = read_env_value(paths.migrator_env_file, 'MIGRATOR_DB_PASS')
    if not user or not password:
        raise HaError('Migrator database credentials missing in /etc/ai-pbx-migrator.env')
    if not RE_DB_USER.fullmatch(user) or user.lower() in RESERVED_DB_USERS:
        raise HaError('Invalid or reserved migrator database user')

    _run(
        [
            'mysql', '-e',
            f'DROP DATABASE IF EXISTS `{db_name}`; CREATE DATABASE `{db_name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
        ],
        check=True,
        timeout=120,
    )

    cnf_fd, cnf_name = tempfile.mkstemp(prefix='.ha-mycnf-', dir=paths.private_dir)
    os.close(cnf_fd)
    cnf_path = Path(cnf_name)
    try:
        esc_user = user.replace('\\', '\\\\').replace('"', '\\"')
        esc_pass = password.replace('\\', '\\\\').replace('"', '\\"')
        atomic_write_bytes(cnf_path, f'[client]\nuser="{esc_user}"\npassword="{esc_pass}"\n'.encode('utf-8'), mode=0o600)

        env = {'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'HOME': '/root', 'LC_ALL': 'C'}
        proc = subprocess.Popen(
            ['mysql', f'--defaults-extra-file={cnf_path}', '--binary-mode', '--one-database', db_name],
            stdin=subprocess.PIPE,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            env=env,
            start_new_session=True,
        )
        try:
            assert proc.stdin is not None
            with gzip.open(dump_gz, 'rb') as gz:
                for line in gz:
                    cleaned = _strip_sql_definers(line)
                    if cleaned:
                        proc.stdin.write(cleaned)
            proc.stdin.flush()
            proc.stdin.close()
            _, err_bytes = proc.communicate(timeout=3600)
        except BaseException:
            try:
                os.killpg(proc.pid, signal.SIGKILL)
            except ProcessLookupError:
                pass
            proc.wait()
            raise
        if proc.returncode != 0:
            err = err_bytes.decode('utf-8', errors='replace').strip()[:400]
            raise HaError(f'Database restore failed: {err or f"exit {proc.returncode}"}')
    finally:
        cnf_path.unlink(missing_ok=True)

    check = _run(['mysql', '-N', db_name, '-e', 'SELECT COUNT(*) FROM sys_users'], check=True, timeout=30)
    count_str = check.stdout.decode('utf-8', errors='replace').strip()
    if not re.fullmatch(r'[1-9][0-9]*', count_str):
        raise HaError('Restored database failed sys_users verification')


def _build_config_tar(paths: HaPaths, out_tgz: Path, sync_media: bool) -> dict[str, str]:
    """Package allowed AiPBX files and directories into config.tgz."""
    rel_sources: list[tuple[Path, str]] = [
        (paths.env_file, 'etc/ai-pbx.env'),
        (paths.settings_key_path, 'var/lib/aipbx/settings.key'),
        (Path('/etc/asterisk'), 'etc/asterisk'),
        (Path('/etc/letsencrypt'), 'etc/letsencrypt'),
        (Path('/etc/ssl/aipbx'), 'etc/ssl/aipbx'),
        (Path('/etc/aipbx'), 'etc/aipbx'),
        (Path('/var/lib/aipbx/plugins'), 'var/lib/aipbx/plugins'),
        (Path('/var/lib/aipbx-vpn'), 'var/lib/aipbx-vpn'),
        (paths.brand_dir.resolve() if paths.brand_dir.exists() else paths.brand_dir, 'var/www/html/assets/images/brand'),
        (Path('/var/lib/asterisk/sounds/custom'), 'var/lib/asterisk/sounds/custom'),
        (Path('/var/lib/asterisk/moh/custom'), 'var/lib/asterisk/moh/custom'),
    ]
    if sync_media:
        rel_sources.extend([
            (Path('/var/spool/asterisk/monitor'), 'var/spool/asterisk/monitor'),
            (Path('/var/spool/asterisk/voicemail'), 'var/spool/asterisk/voicemail'),
            (Path('/var/www/faxes'), 'var/www/faxes'),
            (Path('/var/lib/aipbx/chat_files'), 'var/lib/aipbx/chat_files'),
            (Path('/var/lib/aipbx/tts'), 'var/lib/aipbx/tts'),
        ])

    def _tar_filter(info: tarfile.TarInfo) -> tarfile.TarInfo | None:
        arc = _clean_tar_path(info.name)
        if arc in SKIP_ON_RECEIVE_ASTERISK or arc == 'etc/ai-pbx-migrator.env':
            return None
        if arc == 'var/lib/aipbx-vpn/run' or arc.startswith('var/lib/aipbx-vpn/run/'):
            return None
        if (
            arc == 'etc/letsencrypt/renewal-hooks'
            or arc.startswith('etc/letsencrypt/renewal-hooks/')
            or arc == 'etc/letsencrypt/cli.ini'
            or arc.startswith('etc/letsencrypt/cli.ini/')
        ):
            return None
        return info

    manifest: dict[str, str] = {}
    with tarfile.open(out_tgz, 'w:gz') as tar:
        for src_path, arc_prefix in rel_sources:
            if not src_path.exists():
                continue
            tar.add(str(src_path), arcname=arc_prefix, recursive=True, filter=_tar_filter)
            if src_path.is_file():
                manifest[arc_prefix] = _sha256_file(src_path)
    return manifest


def _extract_tar_member(tar: tarfile.TarFile, member: tarfile.TarInfo, dest_path: Path) -> None:
    if dest_path.parent.is_symlink():
        raise HaError(f'Refused extracting over symlink parent: {dest_path.parent}')
    dest_path.parent.mkdir(mode=0o755, parents=True, exist_ok=True)
    if member.isdir():
        if dest_path.is_symlink():
            raise HaError(f'Refused extracting directory over symlink: {dest_path}')
        dest_path.mkdir(mode=member.mode & 0o777 or 0o755, parents=True, exist_ok=True)
        return
    if member.issym():
        if dest_path.exists() or dest_path.is_symlink():
            dest_path.unlink()
        os.symlink(member.linkname, dest_path)
        return
    if member.isfile():
        src = tar.extractfile(member)
        if src is None:
            return
        data = src.read()
        uid = None
        gid = None
        if os.geteuid() == 0:
            try:
                uid = pwd.getpwnam(member.uname).pw_uid if member.uname else member.uid
            except KeyError:
                uid = member.uid
            try:
                gid = grp.getgrnam(member.gname).gr_gid if member.gname else member.gid
            except KeyError:
                gid = member.gid
        atomic_write_bytes(dest_path, data, mode=(member.mode & 0o777) or 0o644, uid=uid, gid=gid)


def _extract_config_tar(paths: HaPaths, tar_path: Path, *, path_cls=Path) -> None:
    root_fs = path_cls('/')
    brand_real = paths.brand_dir.resolve() if paths.brand_dir.exists() else paths.brand_dir
    brand_base = path_cls(os.path.realpath(brand_real))
    with tarfile.open(tar_path, 'r:gz') as tar:
        validated = validate_tar_members(tar)
        for member, path in validated:
            if path in SKIP_ON_RECEIVE_ASTERISK or path == 'etc/ai-pbx-migrator.env':
                continue
            if path == 'etc/ai-pbx.env':
                if not member.isfile():
                    continue
                extracted = tar.extractfile(member)
                primary_env = extracted.read().decode('utf-8', 'strict') if extracted else ''
                current_env = paths.env_file.read_text(encoding='utf-8') if paths.env_file.is_file() else ''
                merged = merge_runtime_env(current_env, primary_env)
                _, ast_gid = _asterisk_ids()
                atomic_write_bytes(paths.env_file, merged.encode('utf-8'), mode=0o640, gid=ast_gid)
                continue

            if path == 'var/www/html/assets/images/brand' or path.startswith('var/www/html/assets/images/brand/'):
                rel = path[len('var/www/html/assets/images/brand'):].lstrip('/')
                dest = brand_real / rel if rel else brand_real
                dest_parent_real = path_cls(os.path.realpath(dest.parent))
                if not rel and member.isdir():
                    if dest_parent_real != brand_base.parent:
                        raise HaError(f'Refused path escaping brand directory: {path}')
                elif not (dest_parent_real == brand_base or str(dest_parent_real).startswith(str(brand_base) + os.sep)):
                    raise HaError(f'Refused path escaping brand directory: {path}')
                _extract_tar_member(tar, member, dest)
                if os.geteuid() == 0 and os.path.lexists(dest) and not dest.is_symlink():
                    w_uid, w_gid = _www_data_ids()
                    os.lchown(dest, w_uid, w_gid)
                continue

            if path == 'var/lib/aipbx/settings.key':
                if not member.isfile():
                    continue
                _extract_tar_member(tar, member, paths.settings_key_path)
                if paths.settings_key_path.is_file() and not paths.settings_key_path.is_symlink():
                    w_uid, w_gid = _www_data_ids()
                    if os.geteuid() == 0:
                        os.lchown(paths.settings_key_path, w_uid, w_gid)
                    os.chmod(paths.settings_key_path, 0o600)
                continue

            if member.isdir() and _tar_root_of(path) is None:
                continue

            dest = root_fs / path
            parent_real = path_cls(os.path.realpath(dest.parent))
            root = _tar_root_of(path)
            if root is not None:
                if path == root and member.isdir():
                    expected_parent = path_cls(os.path.realpath((root_fs / root).parent))
                    if parent_real != expected_parent:
                        raise HaError(f'Refused path escaping root: {path}')
                else:
                    allowed = path_cls(os.path.realpath(root_fs / path_cls(root).parent if root in HA_ALLOWED_FILES else root_fs / root))
                    if not (parent_real == allowed or str(parent_real).startswith(str(allowed) + os.sep)):
                        raise HaError(f'Refused path escaping root: {path}')

            cur = root_fs
            for part in path.split('/')[:-1]:
                cur = cur / part
                if cur.is_symlink():
                    raise HaError(f'Refused symlink ancestor in extraction path: {cur}')

            _extract_tar_member(tar, member, dest)
            if member.isfile() and path.startswith('etc/letsencrypt/'):
                try:
                    st = dest.lstat()
                    if not stat.S_ISLNK(st.st_mode) and stat.S_ISREG(st.st_mode):
                        os.chmod(dest, stat.S_IMODE(st.st_mode) & ~0o111)
                except OSError:
                    pass
