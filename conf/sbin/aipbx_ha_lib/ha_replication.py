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
import secrets
import shutil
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
    except sqlite3.Error as exc:
        raise HaError(f'Failed to export AstDB: {exc}') from exc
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
                'INSERT OR REPLACE INTO astdb (key, value) VALUES (?, ?)',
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
    with tempfile.TemporaryFile() as err_tmp:
        proc = subprocess.Popen(
            [
                'mysqldump', '--single-transaction', '--routines', '--triggers',
                '--events', '--hex-blob', '--databases', '--', db_name,
            ],
            stdout=subprocess.PIPE,
            stderr=err_tmp,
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
            proc.stdout.close()
            proc.wait(timeout=3600)
        except BaseException:
            try:
                os.killpg(proc.pid, signal.SIGKILL)
            except ProcessLookupError:
                pass
            proc.wait()
            raise
        if proc.returncode != 0 or b'Dump completed' not in tail:
            err_tmp.seek(0)
            err = err_tmp.read(1024).decode('utf-8', errors='replace').strip()[:300]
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
    m = re.match(rb'^(/\*!50013 )DEFINER=[^*]* (SQL SECURITY (?:DEFINER|INVOKER) \*/)(\r?\n?)\Z', line)
    if m:
        return m.group(1) + m.group(2) + m.group(3)
    line = re.sub(rb'/\*!50(?:017|020|117) DEFINER=[^*]*\*/ ?', b'', line)
    line = re.sub(rb'^CREATE DEFINER=`[^`]*`@`[^`]*` ', b'CREATE ', line)
    return line


def _stream_sql_into_mysql(db_name: str, dump_gz: Path, cnf_path: Path | None) -> None:
    env = {'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'HOME': '/root', 'LC_ALL': 'C'}
    cmd = ['mysql']
    if cnf_path is not None:
        cmd.append(f'--defaults-extra-file={cnf_path}')
    cmd.extend(['--binary-mode', '--one-database', '--', db_name])
    with tempfile.TemporaryFile() as err_tmp:
        proc = subprocess.Popen(
            cmd,
            stdin=subprocess.PIPE,
            stdout=subprocess.DEVNULL,
            stderr=err_tmp,
            env=env,
            start_new_session=True,
        )
        try:
            assert proc.stdin is not None
            with gzip.open(dump_gz, 'rb') as gz:
                for line in gz:
                    cleaned = _strip_sql_definers(line) if cnf_path is not None else line
                    if cleaned:
                        proc.stdin.write(cleaned)
            proc.stdin.flush()
            proc.stdin.close()
            proc.wait(timeout=3600)
        except BaseException:
            try:
                os.killpg(proc.pid, signal.SIGKILL)
            except ProcessLookupError:
                pass
            proc.wait()
            raise
        if proc.returncode != 0:
            err_tmp.seek(0)
            err = err_tmp.read(1024).decode('utf-8', errors='replace').strip()[:400]
            raise HaError(f'Database restore failed: {err or f"exit {proc.returncode}"}')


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

    # Save a local safety snapshot before dropping standby DB so an interrupted sync can recover.
    safety_gz = paths.private_dir / '.ha-pre-sync-db.sql.gz'
    has_safety = False
    try:
        pre_check = _run(['mysql', '-N', '--', db_name, '-e', 'SELECT COUNT(*) FROM sys_users'], check=False, timeout=20)
        if pre_check.returncode == 0 and re.fullmatch(r'[1-9][0-9]*', pre_check.stdout.decode('utf-8', errors='replace').strip()):
            _dump_mariadb_gz(db_name, safety_gz)
            has_safety = True
    except Exception:
        safety_gz.unlink(missing_ok=True)
        has_safety = False

    atomic_write_bytes(paths.db_dirty_file, f'sync_started={os.getpid()}\n'.encode('utf-8'), mode=0o600)

    cnf_fd, cnf_name = tempfile.mkstemp(prefix='.ha-mycnf-', dir=paths.private_dir)
    os.close(cnf_fd)
    cnf_path = Path(cnf_name)
    try:
        _run(
            [
                'mysql', '-e',
                f'DROP DATABASE IF EXISTS `{db_name}`; CREATE DATABASE `{db_name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
            ],
            check=True,
            timeout=120,
        )

        esc_user = user.replace('\\', '\\\\').replace('"', '\\"')
        esc_pass = password.replace('\\', '\\\\').replace('"', '\\"')
        atomic_write_bytes(cnf_path, f'[client]\nuser="{esc_user}"\npassword="{esc_pass}"\n'.encode('utf-8'), mode=0o600)

        _stream_sql_into_mysql(db_name, dump_gz, cnf_path)

        check = _run(['mysql', '-N', '--', db_name, '-e', 'SELECT COUNT(*) FROM sys_users'], check=True, timeout=30)
        count_str = check.stdout.decode('utf-8', errors='replace').strip()
        if not re.fullmatch(r'[1-9][0-9]*', count_str):
            raise HaError('Restored database failed sys_users verification')

        reapply_script = Path('/var/www/html/bin/reapply_security_views.php')
        if reapply_script.is_file():
            env = {
                'PATH': '/usr/sbin:/usr/bin:/sbin:/bin',
                'HOME': '/root',
                'LC_ALL': 'C',
                'AIPBX_ENV_FILE': str(paths.env_file),
                'AIPBX_MIGRATOR_ENV_FILE': str(paths.migrator_env_file),
            }
            res = subprocess.run(
                ['php', str(reapply_script)],
                capture_output=True,
                env=env,
                timeout=60,
                check=False,
            )
            if res.returncode != 0:
                err = (res.stderr or res.stdout or b'').decode('utf-8', errors='replace').strip()[:300]
                raise HaError(f'Failed to reapply canonical security views: {err or f"exit {res.returncode}"}')

        paths.db_dirty_file.unlink(missing_ok=True)
    except BaseException:
        if has_safety and safety_gz.is_file():
            try:
                _run(
                    [
                        'mysql', '-e',
                        f'DROP DATABASE IF EXISTS `{db_name}`; CREATE DATABASE `{db_name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
                    ],
                    check=True,
                    timeout=120,
                )
                _stream_sql_into_mysql(db_name, safety_gz, None)
                paths.db_dirty_file.unlink(missing_ok=True)
            except Exception:
                pass
        raise
    finally:
        cnf_path.unlink(missing_ok=True)
        safety_gz.unlink(missing_ok=True)


def _build_config_tar(paths: HaPaths, out_tgz: Path, sync_media: bool) -> dict[str, str]:
    """Package allowed AiPBX files and directories into config.tgz."""
    rel_sources: list[tuple[Path, str]] = [
        (paths.env_file, 'etc/ai-pbx.env'),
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
    # Canonical /etc/aipbx/settings.key is already packaged via /etc/aipbx above;
    # handle custom test overrides or pre-migration hosts safely without following symlinks.
    if paths.settings_key_path != Path('/etc/aipbx/settings.key') and paths.settings_key_path.is_file() and not paths.settings_key_path.is_symlink():
        rel_sources.append((paths.settings_key_path, 'etc/aipbx/settings.key'))
    elif not paths.settings_key_path.exists() and paths.legacy_settings_key_path.is_file() and not paths.legacy_settings_key_path.is_symlink():
        rel_sources.append((paths.legacy_settings_key_path, 'var/lib/aipbx/settings.key'))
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


def _ha_member_policy(path: str, member_mode: int) -> tuple[int, int, int, int]:
    """Deterministic (uid, gid, file_mode, dir_mode) per HA root; never trusts untrusted tar uid/gid."""
    ast_uid, ast_gid = _asterisk_ids()
    www_uid, www_gid = _www_data_ids()
    root = _tar_root_of(path)
    safe_mode = member_mode & 0o755
    if path == 'var/lib/aipbx/settings.key':
        return www_uid, www_gid, 0o600, 0o750
    if root == 'etc/asterisk':
        if path == 'etc/asterisk/keys' or path.startswith('etc/asterisk/keys/'):
            return 0, ast_gid, 0o640, 0o750
        return ast_uid, ast_gid, 0o640, 0o750
    if root == 'etc/letsencrypt':
        base = os.path.basename(path)
        if 'privkey' in base or path.startswith('etc/letsencrypt/accounts/'):
            fmode = 0o600
        else:
            fmode = (safe_mode & 0o644) or 0o644
        return 0, 0, fmode, 0o755
    if root == 'etc/ssl/aipbx':
        return 0, 0, (0o600 if path.endswith('.key') else 0o644), 0o755
    if root == 'etc/aipbx':
        return 0, www_gid, 0o640, 0o750
    if root == 'var/lib/aipbx/plugins':
        return 0, www_gid, ((safe_mode & 0o750) or 0o640), 0o750
    if root == 'var/lib/aipbx-vpn':
        return 0, 0, 0o600, 0o700
    if root == 'var/www/html/assets/images/brand':
        return www_uid, www_gid, 0o644, 0o755
    if root in (
        'var/lib/asterisk/sounds/custom',
        'var/lib/asterisk/moh/custom',
        'var/spool/asterisk/monitor',
        'var/spool/asterisk/voicemail',
    ):
        return ast_uid, ast_gid, 0o640, 0o750
    if root in ('var/www/faxes', 'var/lib/aipbx/chat_files', 'var/lib/aipbx/tts'):
        return www_uid, www_gid, 0o640, 0o750
    return 0, 0, 0o640, 0o750


def _extract_tar_member(
    tar: tarfile.TarFile,
    member: tarfile.TarInfo,
    dest_path: Path,
    *,
    uid: int | None = None,
    gid: int | None = None,
    file_mode: int | None = None,
    dir_mode: int | None = None,
) -> None:
    if dest_path.parent.is_symlink():
        raise HaError(f'Refused extracting over symlink parent: {dest_path.parent}')
    dmode = dir_mode if dir_mode is not None else ((member.mode & 0o755) or 0o755)
    fmode = file_mode if file_mode is not None else ((member.mode & 0o644) or 0o640)
    dest_path.parent.mkdir(mode=dmode, parents=True, exist_ok=True)
    parent_fd = os.open(dest_path.parent, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    leaf = dest_path.name
    try:
        if member.isdir():
            try:
                st = os.stat(leaf, dir_fd=parent_fd, follow_symlinks=False)
                if stat.S_ISLNK(st.st_mode) or not stat.S_ISDIR(st.st_mode):
                    raise HaError(f'Refused extracting directory over symlink: {dest_path}')
            except FileNotFoundError:
                os.mkdir(leaf, dmode, dir_fd=parent_fd)
            dfd = os.open(leaf, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=parent_fd)
            try:
                if os.geteuid() == 0 and (uid is not None or gid is not None):
                    os.fchown(dfd, 0 if uid is None else uid, os.getegid() if gid is None else gid)
                os.fchmod(dfd, dmode)
            finally:
                os.close(dfd)
            return
        if member.issym():
            try:
                st = os.stat(leaf, dir_fd=parent_fd, follow_symlinks=False)
                if stat.S_ISDIR(st.st_mode):
                    raise HaError(f'Refused replacing directory with symlink: {dest_path}')
                os.unlink(leaf, dir_fd=parent_fd)
            except FileNotFoundError:
                pass
            os.symlink(member.linkname, leaf, dir_fd=parent_fd)
            return
        if member.isfile():
            try:
                st = os.stat(leaf, dir_fd=parent_fd, follow_symlinks=False)
                if stat.S_ISLNK(st.st_mode) or stat.S_ISDIR(st.st_mode):
                    raise HaError(f'Refused extracting file over symlink or directory: {dest_path}')
            except FileNotFoundError:
                pass
            src = tar.extractfile(member)
            if src is None:
                return
            tmp = f'.{leaf}.{secrets.token_hex(8)}'
            tfd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600, dir_fd=parent_fd)
            try:
                with src, os.fdopen(tfd, 'wb') as out:
                    shutil.copyfileobj(src, out, 1024 * 1024)
                    out.flush()
                    os.fsync(out.fileno())
                    if os.geteuid() == 0:
                        os.fchown(out.fileno(), 0 if uid is None else uid, os.getegid() if gid is None else gid)
                    os.fchmod(out.fileno(), fmode)
                os.replace(tmp, leaf, src_dir_fd=parent_fd, dst_dir_fd=parent_fd)
            finally:
                try:
                    os.unlink(tmp, dir_fd=parent_fd)
                except FileNotFoundError:
                    pass
    finally:
        os.close(parent_fd)


def _extract_config_tar(paths: HaPaths, tar_path: Path, *, path_cls=Path) -> None:
    root_fs = path_cls('/')
    brand_real = paths.brand_dir.resolve() if paths.brand_dir.exists() else paths.brand_dir
    brand_base = path_cls(os.path.realpath(brand_real))
    with tarfile.open(tar_path, 'r:gz') as tar:
        validated = validate_tar_members(tar)
        has_canonical_key = any(p == 'etc/aipbx/settings.key' and m.isfile() for m, p in validated)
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

            uid, gid, fmode, dmode = _ha_member_policy(path, member.mode)

            if path == 'var/www/html/assets/images/brand' or path.startswith('var/www/html/assets/images/brand/'):
                rel = path[len('var/www/html/assets/images/brand'):].lstrip('/')
                dest = brand_real / rel if rel else brand_real
                dest_parent_real = path_cls(os.path.realpath(dest.parent))
                if not rel and member.isdir():
                    if dest_parent_real != brand_base.parent:
                        raise HaError(f'Refused path escaping brand directory: {path}')
                elif not (dest_parent_real == brand_base or str(dest_parent_real).startswith(str(brand_base) + os.sep)):
                    raise HaError(f'Refused path escaping brand directory: {path}')
                _extract_tar_member(tar, member, dest, uid=uid, gid=gid, file_mode=fmode, dir_mode=dmode)
                continue

            if path == 'etc/aipbx/settings.key':
                if not member.isfile():
                    continue
                _, www_gid = _www_data_ids()
                _extract_tar_member(tar, member, paths.settings_key_path, uid=0, gid=www_gid, file_mode=0o640, dir_mode=0o750)
                continue

            if path == 'var/lib/aipbx/settings.key':
                if not member.isfile() or has_canonical_key:
                    continue
                _, www_gid = _www_data_ids()
                _extract_tar_member(tar, member, paths.settings_key_path, uid=0, gid=www_gid, file_mode=0o640, dir_mode=0o750)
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

            _extract_tar_member(tar, member, dest, uid=uid, gid=gid, file_mode=fmode, dir_mode=dmode)
