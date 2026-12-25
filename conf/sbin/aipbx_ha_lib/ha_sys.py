"""Low-level OS, filesystem, systemd, fencing, cron, and status helpers for aipbx-ha."""
from __future__ import annotations

import errno
import fcntl
import grp
import ipaddress
import json
import os
from pathlib import Path
import pwd
import re
import secrets
import shutil
import stat
import subprocess
import sys
import tempfile
import time

from validators import (
    BOOT_GUARD_UNIT_NAME,
    DEFAULT_CHECK_INTERVAL_SEC,
    DEFAULT_FAILBACK_STABLE_SEC,
    DEFAULT_FAILOVER_TIMEOUT_SEC,
    FENCED_GLOB_PATTERNS,
    FENCED_STATIC_UNITS,
    FENCE_DROPIN_NAME,
    HA_MANAGED_UNIT_MARKER,
    HaError,
    HaPaths,
    MAX_STDIN_JSON_BYTES,
    VERSION_PATH,
    WATCHDOG_UNIT_NAME,
    pubkey_fingerprint,
    render_boot_guard_unit,
    render_watchdog_unit,
    validate_ssh_pubkey,
)


def install_watchdog_units(paths: HaPaths, enabled: bool, run_systemctl: bool = True) -> None:
    """Install and enable/restart or disable the HA boot-guard and watchdog systemd units."""
    boot_unit = paths.systemd_dir / BOOT_GUARD_UNIT_NAME
    wd_unit = paths.systemd_dir / WATCHDOG_UNIT_NAME
    paths.systemd_dir.mkdir(mode=0o755, parents=True, exist_ok=True)
    atomic_write_bytes(boot_unit, render_boot_guard_unit().encode('utf-8'), mode=0o644)
    atomic_write_bytes(wd_unit, render_watchdog_unit().encode('utf-8'), mode=0o644)

    if run_systemctl and _systemctl_available():
        _run(['systemctl', 'daemon-reload'], check=False, timeout=30)
        if enabled:
            _run(['systemctl', 'enable', BOOT_GUARD_UNIT_NAME], check=False, timeout=20)
            _run(['systemctl', 'enable', WATCHDOG_UNIT_NAME], check=False, timeout=20)
            _run(['systemctl', 'reset-failed', WATCHDOG_UNIT_NAME], check=False, timeout=15)
            _run(['systemctl', 'restart', WATCHDOG_UNIT_NAME], check=True, timeout=30)
        else:
            _run(['systemctl', 'disable', '--now', WATCHDOG_UNIT_NAME], check=False, timeout=30)
            _run(['systemctl', 'disable', BOOT_GUARD_UNIT_NAME], check=False, timeout=20)


def remove_watchdog_units(paths: HaPaths, run_systemctl: bool = True) -> None:
    """Stop, disable, and remove managed HA watchdog and boot-guard systemd units."""
    if run_systemctl and _systemctl_available():
        _run(['systemctl', 'disable', '--now', WATCHDOG_UNIT_NAME], check=False, timeout=30)
        _run(['systemctl', 'disable', BOOT_GUARD_UNIT_NAME], check=False, timeout=20)
    for name in (WATCHDOG_UNIT_NAME, BOOT_GUARD_UNIT_NAME):
        unit_file = paths.systemd_dir / name
        if unit_file.is_file() and not unit_file.is_symlink():
            try:
                if HA_MANAGED_UNIT_MARKER in unit_file.read_text(encoding='utf-8', errors='replace'):
                    unit_file.unlink()
            except OSError:
                pass
    if run_systemctl and _systemctl_available():
        _run(['systemctl', 'daemon-reload'], check=False, timeout=30)


# ------------------------------------------------------------------ safe filesystem & logging


def _www_data_gid() -> int:
    if os.geteuid() != 0:
        return os.getegid()
    try:
        return grp.getgrnam('www-data').gr_gid
    except KeyError:
        return os.getegid()


def _asterisk_ids() -> tuple[int, int]:
    if os.geteuid() != 0:
        return os.geteuid(), os.getegid()
    try:
        return pwd.getpwnam('asterisk').pw_uid, grp.getgrnam('asterisk').gr_gid
    except KeyError:
        return os.geteuid(), os.getegid()


def _www_data_ids() -> tuple[int, int]:
    if os.geteuid() != 0:
        return os.geteuid(), os.getegid()
    try:
        return pwd.getpwnam('www-data').pw_uid, grp.getgrnam('www-data').gr_gid
    except KeyError:
        return os.geteuid(), os.getegid()


def _clear_acl(fd: int, default: bool = False) -> None:
    names = ('system.posix_acl_access', 'system.posix_acl_default') if default else ('system.posix_acl_access',)
    for name in names:
        try:
            os.removexattr(fd, name)
        except OSError as err:
            if err.errno not in (errno.ENODATA, errno.ENOTSUP, errno.EINVAL):
                raise


def _secure_dir(path: Path, gid: int, mode: int) -> None:
    path.mkdir(mode=0o700, parents=True, exist_ok=True)
    fd = os.open(path, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        info = os.fstat(fd)
        if info.st_uid != os.geteuid() or info.st_mode & 0o022:
            raise HaError(f'Unsafe state directory ownership/permissions: {path}')
        os.fchmod(fd, 0o700)
        _clear_acl(fd)
        if os.geteuid() == 0:
            os.fchown(fd, 0, gid)
        os.fchmod(fd, mode)
    finally:
        os.close(fd)


def ensure_state_dirs(paths: HaPaths) -> None:
    www_gid = _www_data_gid()
    _secure_dir(paths.state_dir, www_gid, 0o750)
    _secure_dir(paths.private_dir, os.getegid(), 0o700)


def atomic_write_bytes(path: Path, data: bytes, mode: int = 0o600, uid: int | None = None, gid: int | None = None) -> None:
    path.parent.mkdir(mode=0o755, parents=True, exist_ok=True)
    if path.is_symlink():
        path.unlink()
    fd, tmp_name = tempfile.mkstemp(prefix=f'.{path.name}.', dir=path.parent)
    tmp_path = Path(tmp_name)
    try:
        with os.fdopen(fd, 'wb') as out:
            out.write(data)
            out.flush()
            os.fsync(out.fileno())
            if os.geteuid() == 0:
                os.fchown(out.fileno(), 0 if uid is None else uid, os.getegid() if gid is None else gid)
            os.fchmod(out.fileno(), mode)
        os.replace(tmp_path, path)
    finally:
        tmp_path.unlink(missing_ok=True)


def atomic_write_json(path: Path, payload: dict, mode: int = 0o600, gid: int | None = None) -> None:
    encoded = (json.dumps(payload, indent=2, sort_keys=True) + '\n').encode('utf-8')
    atomic_write_bytes(path, encoded, mode=mode, gid=gid)


def ensure_safe_log_file(log_path: Path) -> None:
    """Prepare /var/log/aipbx/ha.log safely without following symlinks (aipbx-log-init pattern)."""
    directory = log_path.parent
    directory.mkdir(mode=0o750, parents=True, exist_ok=True)
    www_gid = _www_data_gid()
    dir_fd = os.open(directory, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        if os.geteuid() == 0:
            os.fchown(dir_fd, 0, www_gid)
        os.fchmod(dir_fd, 0o750)
        _clear_acl(dir_fd, default=True)

        name = log_path.name
        try:
            st = os.stat(name, dir_fd=dir_fd, follow_symlinks=False)
        except FileNotFoundError:
            st = None

        if st is not None and stat.S_ISREG(st.st_mode) and st.st_nlink == 1 and st.st_uid == os.geteuid() and not (st.st_mode & 0o022):
            fd = os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=dir_fd)
            try:
                _clear_acl(fd)
                os.fchmod(fd, 0o600)
                if os.geteuid() == 0:
                    os.fchown(fd, 0, www_gid)
                os.fchmod(fd, 0o640)
            finally:
                os.close(fd)
            return

        tmp = f'.{name}.{secrets.token_hex(8)}'
        tfd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600, dir_fd=dir_fd)
        try:
            with os.fdopen(tfd, 'wb') as out:
                out.flush()
                os.fsync(out.fileno())
                if os.geteuid() == 0:
                    os.fchown(out.fileno(), 0, www_gid)
                os.fchmod(out.fileno(), 0o640)
            os.replace(tmp, name, src_dir_fd=dir_fd, dst_dir_fd=dir_fd)
        finally:
            try:
                os.unlink(tmp, dir_fd=dir_fd)
            except FileNotFoundError:
                pass
    finally:
        os.close(dir_fd)


def ha_log(message: str, paths: HaPaths) -> None:
    line = f"{time.strftime('%Y-%m-%d %H:%M:%S')} {message}\n"
    try:
        ensure_safe_log_file(paths.log_file)
        fd = os.open(paths.log_file, os.O_WRONLY | os.O_APPEND | os.O_NOFOLLOW, 0o640)
        with os.fdopen(fd, 'a', encoding='utf-8') as f:
            f.write(line)
    except OSError:
        pass


def read_json(path: Path, default=None):
    try:
        data = json.loads(path.read_text(encoding='utf-8'))
        return data if isinstance(data, dict) else (default if default is not None else {})
    except (FileNotFoundError, ValueError, OSError):
        return {} if default is None else default


def read_env_value(env_path: Path, key: str, default: str = '') -> str:
    try:
        lines = env_path.read_text(encoding='utf-8', errors='replace').splitlines()
    except OSError:
        return default
    found = default
    for raw in lines:
        s = raw.strip()
        if not s or s.startswith('#') or '=' not in s:
            continue
        k, _, v = s.partition('=')
        if k.strip() == key:
            v = v.strip()
            if len(v) >= 2 and v[0] == v[-1] and v[0] in ('"', "'"):
                v = v[1:-1]
            found = v
    return found


def read_local_version(paths: HaPaths) -> str:
    candidates = [paths.version_path]
    if paths.version_path == Path(VERSION_PATH):
        env_dir = os.environ.get('AIPBX_INSTALL_DIR', '').strip()
        if env_dir:
            candidates.insert(0, Path(env_dir) / 'VERSION')
        html = Path('/var/www/html')
        if html.exists():
            candidates.append(html.resolve().parent / 'VERSION')
    for candidate in candidates:
        try:
            return candidate.read_text(encoding='utf-8').strip()
        except OSError:
            continue
    return ''


def _resolve_install_dir() -> Path:
    env_dir = os.environ.get('AIPBX_INSTALL_DIR', '').strip()
    if env_dir:
        return Path(env_dir)
    html = Path('/var/www/html')
    if html.exists():
        return html.resolve().parent
    return Path('/opt/aipbx')


def acquire_lock(lock_path: Path, nonblocking: bool = False):
    lock_path.parent.mkdir(mode=0o755, parents=True, exist_ok=True)
    fd = os.open(lock_path, os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    stream = os.fdopen(fd, 'rb')
    try:
        info = os.fstat(stream.fileno())
        if not stat.S_ISREG(info.st_mode) or info.st_uid != os.geteuid() or info.st_nlink != 1:
            raise HaError(f'Unsafe lock file: {lock_path}')
        os.fchmod(stream.fileno(), 0o600)
        flags = fcntl.LOCK_EX | (fcntl.LOCK_NB if nonblocking else 0)
        fcntl.flock(stream, flags)
        return stream
    except BaseException:
        stream.close()
        raise


def _read_stdin_json(limit: int = MAX_STDIN_JSON_BYTES) -> dict:
    raw = sys.stdin.buffer.read(limit + 1)
    if len(raw) > limit:
        raise HaError('Input JSON payload is too large')
    if not raw.strip():
        return {}
    try:
        data = json.loads(raw.decode('utf-8'))
    except (UnicodeDecodeError, json.JSONDecodeError) as exc:
        raise HaError('Invalid JSON payload on stdin') from exc
    if not isinstance(data, dict):
        raise HaError('Expected JSON object on stdin')
    return data


def _run(
    args: list[str],
    *,
    input_bytes: bytes | None = None,
    check: bool = False,
    timeout: int = 120,
    extra_env: dict[str, str] | None = None,
) -> subprocess.CompletedProcess:
    env = {'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'HOME': '/root', 'LC_ALL': 'C'}
    if extra_env:
        env.update(extra_env)
    res = subprocess.run(args, input=input_bytes, capture_output=True, timeout=timeout, env=env)
    if check and res.returncode != 0:
        err = (res.stderr or res.stdout).decode('utf-8', errors='replace').strip()[:400]
        raise HaError(f"{args[0]} failed: {err or f'exit {res.returncode}'}")
    return res


def _systemctl_available() -> bool:
    return shutil.which('systemctl') is not None and Path('/run/systemd/system').is_dir()


def _unit_is_active(unit: str) -> bool:
    if not _systemctl_available():
        return False
    res = subprocess.run(['systemctl', 'is-active', '--quiet', unit], capture_output=True, timeout=10)
    return res.returncode == 0


def _discover_fenced_units(paths: HaPaths, include_systemctl: bool = True) -> list[str]:
    units: list[str] = list(FENCED_STATIC_UNITS)
    seen = set(units)

    if paths.systemd_dir.is_dir():
        for pattern in FENCED_GLOB_PATTERNS:
            for p in sorted(paths.systemd_dir.glob(pattern)):
                if p.name not in seen:
                    units.append(p.name)
                    seen.add(p.name)
        wants_dir = paths.systemd_dir / 'multi-user.target.wants'
        if wants_dir.is_dir():
            for p in sorted(wants_dir.glob('aipbx-vpn@*.service')):
                if p.name not in seen:
                    units.append(p.name)
                    seen.add(p.name)

    if include_systemctl and _systemctl_available():
        for pattern in FENCED_GLOB_PATTERNS:
            res = subprocess.run(
                ['systemctl', 'list-units', '--all', '--no-legend', '--plain', pattern],
                capture_output=True, text=True, timeout=10,
            )
            if res.returncode == 0:
                for line in res.stdout.splitlines():
                    parts = line.split()
                    if parts and parts[0].endswith('.service') and parts[0] not in seen:
                        units.append(parts[0])
                        seen.add(parts[0])
    return units


def active_fenced_units(paths: HaPaths) -> list[str]:
    if not _systemctl_available():
        return []
    active: list[str] = []
    for unit in _discover_fenced_units(paths, include_systemctl=True):
        if _unit_is_active(unit):
            active.append(unit)
    return active


def _dropin_units(paths: HaPaths) -> list[str]:
    units: list[str] = list(FENCED_STATIC_UNITS) + ['aipbx-vpn@.service']
    seen = set(units)
    for u in _discover_fenced_units(paths, include_systemctl=False):
        if u not in seen:
            units.append(u)
            seen.add(u)
    return units


def apply_standby_fence(paths: HaPaths, run_systemctl: bool = True, no_block: bool = False) -> None:
    """Create standby fence, systemd drop-ins, stop/disable active units, and fence active cron."""
    ensure_state_dirs(paths)
    fence_content = f"standby_fenced_at={int(time.time())}\n".encode('utf-8')
    atomic_write_bytes(paths.fence_file, fence_content, mode=0o644, gid=_www_data_gid())

    dropin_body = f"# Managed by aipbx-ha\n[Unit]\nConditionPathExists=!{paths.fence_file}\n".encode('utf-8')
    for unit in _dropin_units(paths):
        drop_dir = paths.systemd_dir / f'{unit}.d'
        drop_dir.mkdir(mode=0o755, parents=True, exist_ok=True)
        atomic_write_bytes(drop_dir / FENCE_DROPIN_NAME, dropin_body, mode=0o644)

    if paths.active_cron_file.exists() and not paths.active_cron_file.is_symlink():
        cron_bytes = paths.active_cron_file.read_bytes()
        atomic_write_bytes(paths.fence_cron_backup, cron_bytes, mode=0o600)
        paths.active_cron_file.unlink()

    if run_systemctl and _systemctl_available():
        _run(['systemctl', 'daemon-reload'], check=False, timeout=30)
        stop_cmd = ['systemctl', 'stop', '--no-block'] if no_block else ['systemctl', 'stop']
        for unit in _discover_fenced_units(paths, include_systemctl=True):
            _run([*stop_cmd, unit], check=False, timeout=60)
            _run(['systemctl', 'disable', unit], check=False, timeout=30)


def remove_standby_fence(paths: HaPaths, start_units: bool = True, run_systemctl: bool = True) -> None:
    """Remove standby fence, systemd drop-ins, restore active cron, and optionally start services."""
    if paths.systemd_dir.is_dir():
        for drop_dir in sorted(paths.systemd_dir.glob('*.service.d')):
            dropin = drop_dir / FENCE_DROPIN_NAME
            if dropin.exists() or dropin.is_symlink():
                dropin.unlink()
            try:
                if not any(drop_dir.iterdir()):
                    drop_dir.rmdir()
            except OSError:
                pass

    paths.fence_file.unlink(missing_ok=True)

    if paths.fence_cron_backup.is_file() and not paths.fence_cron_backup.is_symlink():
        cron_bytes = paths.fence_cron_backup.read_bytes()
        atomic_write_bytes(paths.active_cron_file, cron_bytes, mode=0o644)
        paths.fence_cron_backup.unlink()

    if run_systemctl and _systemctl_available():
        _run(['systemctl', 'daemon-reload'], check=False, timeout=30)
        for unit in FENCED_STATIC_UNITS:
            _run(['systemctl', 'unmask', unit], check=False, timeout=20)
        if start_units:
            _start_active_node_services(paths)


def _start_active_node_services(paths: HaPaths) -> None:
    """Start and enable active-only services after promote or disable."""
    if not _systemctl_available():
        return
    always_units = ['mariadb.service', 'asterisk.service', 'aipbx-webhook-worker.service', 'aipbx-call-events.service', 'aipbx-agi.service']
    for unit in always_units:
        _run(['systemctl', 'enable', unit], check=False, timeout=20)
        _run(['systemctl', 'start', unit], check=True, timeout=60)

    for opt_unit in ('aipbx-chat.service', 'aipbx-signaling.service', 'aipbx-mdns.service'):
        if (paths.systemd_dir / opt_unit).is_file() or Path(f'/lib/systemd/system/{opt_unit}').is_file():
            _run(['systemctl', 'enable', opt_unit], check=False, timeout=20)
            _run(['systemctl', 'start', opt_unit], check=False, timeout=30)

    cond_map = (
        ('aipbx-dnsmasq.service', paths.netsvc_dir / 'dnsmasq.conf'),
        ('aipbx-vsftpd.service', paths.netsvc_dir / 'vsftpd.conf'),
        ('aipbx-syslog.service', paths.netsvc_dir / 'syslog.conf'),
    )
    for unit, marker in cond_map:
        if marker.is_file():
            _run(['systemctl', 'enable', unit], check=False, timeout=20)
            _run(['systemctl', 'start', unit], check=False, timeout=30)

    if Path('/usr/local/sbin/aipbx-vpn').is_file():
        _run(['/usr/local/sbin/aipbx-vpn', 'reapply'], check=False, timeout=60)

    if Path('/usr/local/sbin/aipbx-plugin-unit').is_file() and Path('/var/www/html/src/core/PluginManager.php').is_file():
        res = _run([
            'runuser', '-u', 'www-data', '--', '/usr/bin/php', '-r',
            "require '/var/www/html/config.php'; "
            "require_once '/var/www/html/src/core/PluginManager.php'; "
            "foreach (PluginManager::allPlugins() as $p) { "
            "if (!empty($p['enabled']) && !empty($p['is_isolated'])) { echo $p['slug'], PHP_EOL; } }",
        ], check=False, timeout=30, extra_env={'AIPBX_NO_SESSION': '1'})
        for slug in res.stdout.decode('utf-8', errors='replace').splitlines():
            slug = slug.strip()
            if re.fullmatch(r'[a-z0-9][a-z0-9-]{0,47}', slug):
                _run(['/usr/local/sbin/aipbx-plugin-unit', 'enable', slug], check=False, timeout=60)

    if _unit_is_active('coturn.service') or Path('/etc/turnserver.conf').is_file():
        _run(['systemctl', 'try-restart', 'coturn.service'], check=False, timeout=30)


def read_local_pubkey(paths: HaPaths) -> str:
    pub_path = Path(str(paths.key_path) + '.pub')
    if not pub_path.is_file():
        return ''
    try:
        return validate_ssh_pubkey(pub_path.read_text(encoding='utf-8').rstrip('\r\n'))
    except HaError:
        return ''


def install_ha_cron(paths: HaPaths) -> None:
    cron_text = (
        '# Managed by aipbx-ha\n'
        '* * * * * root /usr/local/sbin/aipbx-ha sync --scheduled >/dev/null 2>&1\n'
    )
    atomic_write_bytes(paths.ha_cron_file, cron_text.encode('utf-8'), mode=0o644)


def remove_ha_cron(paths: HaPaths) -> None:
    paths.ha_cron_file.unlink(missing_ok=True)


def write_job_state(paths: HaPaths, state: str, op: str, step: str) -> None:
    ensure_state_dirs(paths)
    payload = {
        'state': state,
        'op': op,
        'step': step,
        'updated_at': time.strftime('%Y-%m-%dT%H:%M:%S%z'),
    }
    atomic_write_json(paths.job_path, payload, mode=0o640, gid=_www_data_gid())


def _ping_host(host: str) -> bool:
    if not host:
        return False
    ping_bin = shutil.which('ping') or '/bin/ping'
    args = [ping_bin, '-c', '1', '-W', '2']
    try:
        ip = ipaddress.ip_address(host)
        if ip.version == 6:
            args.append('-6')
    except ValueError:
        pass
    args.append(host)
    try:
        res = _run(args, check=False, timeout=5)
        return res.returncode == 0
    except Exception:
        return False


def _active_asterisk_calls() -> int:
    ast_bin = shutil.which('asterisk') or '/usr/sbin/asterisk'
    try:
        res = _run([ast_bin, '-rx', 'core show channels count'], check=False, timeout=5)
    except Exception:
        return 0
    if res.returncode != 0:
        return 0
    out = res.stdout.decode('utf-8', errors='replace')
    m = re.search(r'(\d+)\s+active\s+calls?\b', out, re.IGNORECASE)
    if m:
        return int(m.group(1))
    m2 = re.search(r'(\d+)\s+active\s+channels?\b', out, re.IGNORECASE)
    if m2:
        return int(m2.group(1))
    return 0


def tailscale_missing(state_path: Path = Path('/var/lib/aipbx-vpn/state.json'),
                      daemon: Path = Path('/usr/sbin/tailscaled')) -> bool:
    """The replicated VPN state wants Tailscale, but this node has no package to run it with."""
    ts = read_json(state_path).get('tailscale')
    return isinstance(ts, dict) and bool(ts.get('enabled')) and not daemon.is_file()


def build_status(
    paths: HaPaths,
    cfg: dict | None = None,
    prev_status: dict | None = None,
    include_systemctl: bool = True,
    *,
    active_fenced_units_fn=None,
) -> dict:
    """Build sanitized, non-secret status dictionary matching portal & CLI contract."""
    cfg = cfg if cfg is not None else read_json(paths.config_path)
    prev = prev_status if prev_status is not None else read_json(paths.status_path)
    job = read_json(paths.job_path, {'state': 'idle', 'op': '', 'step': '', 'updated_at': ''})

    role = cfg.get('role', 'standalone')
    if role not in ('standalone', 'primary', 'standby'):
        role = 'standalone'

    pubkey = read_local_pubkey(paths)
    last_sync_at = int(prev.get('last_sync_at') or 0)
    now = int(time.time())
    lag_sec = max(0, now - last_sync_at) if last_sync_at > 0 else None

    vip_cfg = cfg.get('vip') if isinstance(cfg.get('vip'), dict) else {}
    prev_vip = prev.get('vip') if isinstance(prev.get('vip'), dict) else {}
    vip_public = {
        'enabled': bool(vip_cfg.get('enabled', False)),
        'interface': str(vip_cfg.get('interface', '')),
        'vip_cidr': str(vip_cfg.get('vip_cidr', '')),
        'virtual_router_id': int(vip_cfg.get('virtual_router_id') or 51),
        'priority': int(vip_cfg.get('priority') or (150 if role == 'primary' else 100)),
        'unicast_peer': str(vip_cfg.get('unicast_peer', '')),
        'vrrp_state': str(prev_vip.get('vrrp_state', '')),
        'vrrp_updated_at': int(prev_vip.get('vrrp_updated_at') or 0),
    }

    keepalived_installed = (
        Path('/usr/sbin/keepalived').is_file()
        or shutil.which('keepalived') is not None
    )

    fenced_fn = active_fenced_units_fn if active_fenced_units_fn is not None else active_fenced_units
    fenced_active = fenced_fn(paths) if include_systemctl else []

    wd_cfg = cfg.get('watchdog') if isinstance(cfg.get('watchdog'), dict) else {}
    pref_default = role if role in ('primary', 'standby') else 'primary'
    pref_role = str(wd_cfg.get('preferred_role') or pref_default)
    if pref_role not in ('primary', 'standby'):
        pref_role = pref_default
    watchdog_public = {
        'enabled': bool(wd_cfg.get('enabled', False)),
        'preferred_role': pref_role,
        'check_interval_sec': int(wd_cfg.get('check_interval_sec') or DEFAULT_CHECK_INTERVAL_SEC),
        'failover_timeout_sec': int(wd_cfg.get('failover_timeout_sec') or DEFAULT_FAILOVER_TIMEOUT_SEC),
        'auto_failback': bool(wd_cfg.get('auto_failback', False)),
        'failback_stable_sec': int(wd_cfg.get('failback_stable_sec') or DEFAULT_FAILBACK_STABLE_SEC),
        'failback_wait_idle': bool(wd_cfg.get('failback_wait_idle', True)),
        'quorum_host': str(wd_cfg.get('quorum_host', '')),
        'readdress_on_failover': bool(wd_cfg.get('readdress_on_failover', False)),
        'failover_old_ip': str(wd_cfg.get('failover_old_ip', '')),
        'failover_new_ip': str(wd_cfg.get('failover_new_ip', '')),
        'service_active': _unit_is_active(WATCHDOG_UNIT_NAME) if include_systemctl else False,
    }

    prev_wd = prev.get('watchdog_state') if isinstance(prev.get('watchdog_state'), dict) else {}
    watchdog_state = {
        'phase': str(prev_wd.get('phase') or ('watching' if watchdog_public['enabled'] else 'disabled')),
        'peer_down_sec': max(0, int(prev_wd.get('peer_down_sec') or 0)),
        'peer_stable_sec': max(0, int(prev_wd.get('peer_stable_sec') or 0)),
        'last_probe_ok': prev_wd['last_probe_ok'] if isinstance(prev_wd.get('last_probe_ok'), bool) else None,
        'last_ping_ok': prev_wd['last_ping_ok'] if isinstance(prev_wd.get('last_ping_ok'), bool) else None,
        'last_probe_at': int(prev_wd.get('last_probe_at') or 0),
        'last_probe_role': str(prev_wd.get('last_probe_role') or ''),
        'last_probe_error': str(prev_wd.get('last_probe_error') or ''),
        'quorum_ok': prev_wd['quorum_ok'] if isinstance(prev_wd.get('quorum_ok'), bool) else None,
        'waiting_idle': bool(prev_wd.get('waiting_idle', False)),
        'active_calls': max(0, int(prev_wd.get('active_calls') or 0)),
        'last_event': str(prev_wd.get('last_event') or ''),
        'last_event_at': int(prev_wd.get('last_event_at') or 0),
    }

    status = {
        'role': role,
        'peer_host': str(cfg.get('peer_host', '')),
        'ssh_port': int(cfg.get('ssh_port') or 22),
        'has_peer_pubkey': bool(cfg.get('peer_pubkey')),
        'has_known_hosts': bool(cfg.get('known_hosts')),
        'promoted_at': int(cfg.get('promoted_at') or 0),
        'pubkey': pubkey,
        'pubkey_fingerprint': pubkey_fingerprint(pubkey),
        'sync_interval_min': int(cfg.get('sync_interval_min') or 5),
        'sync_media': bool(cfg.get('sync_media', False)),
        'last_sync_at': last_sync_at,
        'last_sync_attempt_at': int(prev.get('last_sync_attempt_at') or 0),
        'last_sync_status': str(prev.get('last_sync_status', '')),
        'last_sync_lag_sec': lag_sec,
        'last_sync_bytes': int(prev.get('last_sync_bytes') or 0),
        'last_sync_duration_ms': int(prev.get('last_sync_duration_ms') or 0),
        'last_sync_error': str(prev.get('last_sync_error', '')),
        'version': read_local_version(paths),
        'peer_version': str(prev.get('peer_version', '')),
        'peer_role': str(prev.get('peer_role', '')),
        'standby_fenced': paths.fence_file.exists(),
        'fenced_units_active': fenced_active,
        'vip': vip_public,
        'keepalived_installed': keepalived_installed,
        'tailscale_missing': tailscale_missing(),
        'watchdog': watchdog_public,
        'watchdog_state': watchdog_state,
        'job': job,
    }
    if 'peer_reachable' in prev:
        status['peer_reachable'] = bool(prev['peer_reachable'])
    return status


def save_status(paths: HaPaths, status: dict) -> dict:
    ensure_state_dirs(paths)
    lock_target = paths.state_dir / '.ha-status.lock' if paths.status_lock_file == Path('/run/aipbx-ha-status.lock') and os.geteuid() != 0 else paths.status_lock_file
    with acquire_lock(lock_target):
        atomic_write_json(paths.status_path, status, mode=0o640, gid=_www_data_gid())
    return status
