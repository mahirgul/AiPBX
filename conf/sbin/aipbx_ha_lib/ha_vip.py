"""Keepalived VRRP Virtual IP management helpers for aipbx-ha."""
from __future__ import annotations

import json
from pathlib import Path
import secrets
import shutil
import sys
import time

from ha_sys import (
    _read_stdin_json,
    _run,
    _systemctl_available,
    _unit_is_active,
    acquire_lock,
    atomic_write_bytes,
    atomic_write_json,
    build_status,
    ensure_state_dirs,
    ha_log,
    read_json,
    save_status,
    write_job_state,
)
from validators import (
    HaError,
    HaPaths,
    KEEPALIVED_MANAGED_MARKER,
    render_keepalived_conf,
    validate_interface,
    validate_vip_cidr,
)


def _disable_vip_internal(paths: HaPaths) -> None:
    if _systemctl_available():
        _run(['systemctl', 'disable', '--now', 'keepalived.service'], check=False, timeout=30)
    if paths.keepalived_conf_path.is_file() and not paths.keepalived_conf_path.is_symlink():
        try:
            if KEEPALIVED_MANAGED_MARKER in paths.keepalived_conf_path.read_text(encoding='utf-8', errors='replace'):
                paths.keepalived_conf_path.unlink()
        except OSError:
            pass


def cmd_vip_configure(args: list[str], paths: HaPaths = HaPaths()) -> int:
    if any(a != '--stdin-json' for a in args):
        raise HaError('Usage: vip-configure [--stdin-json]')
    data = _read_stdin_json() if ('--stdin-json' in args or not sys.stdin.isatty()) else {}
    if not Path('/usr/sbin/keepalived').is_file() and shutil.which('keepalived') is None:
        raise HaError('keepalived is not installed (run: apt-get install -y keepalived)')

    ensure_state_dirs(paths)
    with acquire_lock(paths.lock_file):
        cfg = read_json(paths.config_path)
        old_vip = cfg.get('vip') if isinstance(cfg.get('vip'), dict) else {}
        auth_pass = str(data.get('auth_pass') or '').strip() or str(old_vip.get('auth_pass') or '').strip()
        if not auth_pass:
            alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789'
            auth_pass = ''.join(secrets.choice(alphabet) for _ in range(8))

        vrid_raw = data.get('virtual_router_id')
        if vrid_raw in (None, ''):
            vrid_raw = 51
        prio_raw = data.get('priority')
        if prio_raw in (None, ''):
            prio_raw = 150 if cfg.get('role') == 'primary' else 100

        vip_cfg = {
            'enabled': True,
            'interface': validate_interface(data.get('interface', '')),
            'vip_cidr': validate_vip_cidr(data.get('vip_cidr', '')),
            'virtual_router_id': vrid_raw,
            'priority': prio_raw,
            'unicast_peer': str(data.get('unicast_peer') or '').strip(),
            'auth_pass': auth_pass,
        }
        rendered = render_keepalived_conf(vip_cfg)
        vip_cfg['virtual_router_id'] = int(vip_cfg['virtual_router_id'])
        vip_cfg['priority'] = int(vip_cfg['priority'])
        if not Path(f'/sys/class/net/{vip_cfg["interface"]}').exists():
            raise HaError(f'Network interface does not exist: {vip_cfg["interface"]}')

        paths.keepalived_conf_path.parent.mkdir(mode=0o755, parents=True, exist_ok=True)
        atomic_write_bytes(paths.keepalived_conf_path, rendered.encode('utf-8'), mode=0o600)

        cfg['vip'] = vip_cfg
        atomic_write_json(paths.config_path, cfg, mode=0o600)
        if _systemctl_available():
            _run(['systemctl', 'enable', 'keepalived.service'], check=False, timeout=20)
            _run(['systemctl', 'restart', 'keepalived.service'], check=True, timeout=30)

        st = save_status(paths, build_status(paths, cfg=cfg))
        ha_log(f"Configured Keepalived VIP {vip_cfg['vip_cidr']} on {vip_cfg['interface']} (VRID {vip_cfg['virtual_router_id']})", paths)
        print(json.dumps(st, indent=2))
        return 0


def cmd_vip_disable(paths: HaPaths = HaPaths()) -> int:
    ensure_state_dirs(paths)
    with acquire_lock(paths.lock_file):
        cfg = read_json(paths.config_path)
        _disable_vip_internal(paths)
        if isinstance(cfg.get('vip'), dict):
            cfg['vip']['enabled'] = False
        atomic_write_json(paths.config_path, cfg, mode=0o600)
        st = save_status(paths, build_status(paths, cfg=cfg))
        ha_log('Disabled Keepalived VRRP VIP', paths)
        print(json.dumps(st, indent=2))
        return 0


def cmd_vrrp_check(paths: HaPaths = HaPaths()) -> int:
    cfg = read_json(paths.config_path)
    if cfg.get('role') == 'standby' or paths.fence_file.exists():
        return 1
    for unit in ('asterisk.service', 'mariadb.service', 'nginx.service', 'apache2.service'):
        if not _unit_is_active(unit):
            return 1
    return 0


def cmd_vrrp_notify(args: list[str], paths: HaPaths = HaPaths()) -> int:
    if len(args) != 1 or args[0] not in ('MASTER', 'BACKUP', 'FAULT'):
        raise HaError('Usage: vrrp-notify <MASTER|BACKUP|FAULT>')
    state = args[0]
    cfg = read_json(paths.config_path)
    prev = read_json(paths.status_path)
    vip_prev = prev.get('vip') if isinstance(prev.get('vip'), dict) else {}
    vip_prev['vrrp_state'] = state
    vip_prev['vrrp_updated_at'] = int(time.time())
    prev['vip'] = vip_prev
    save_status(paths, build_status(paths, cfg=cfg, prev_status=prev))
    ha_log(f'Keepalived VRRP transition -> {state}', paths)
    return 0


def cmd_install_keepalived(args: list[str], paths: HaPaths = HaPaths()) -> int:
    if args:
        raise HaError('Usage: install-keepalived')
    try:
        up_lock = acquire_lock(paths.update_lock, nonblocking=True)
    except BlockingIOError:
        raise HaError('Another OS or AiPBX update is already running') from None
    try:
        ha_lock = acquire_lock(paths.lock_file, nonblocking=True)
    except BlockingIOError:
        up_lock.close()
        raise HaError('Another HA operation is already running') from None

    write_job_state(paths, 'running', 'install-keepalived', 'Checking Keepalived package')
    try:
        with up_lock, ha_lock:
            already = Path('/usr/sbin/keepalived').is_file() or shutil.which('keepalived') is not None
            if not already:
                apt_env = {'DEBIAN_FRONTEND': 'noninteractive'}
                write_job_state(paths, 'running', 'install-keepalived', 'Updating apt package index')
                _run(['apt-get', 'update'], check=True, timeout=300, extra_env=apt_env)
                write_job_state(paths, 'running', 'install-keepalived', 'Installing keepalived package')
                _run(
                    [
                        'apt-get', '-y',
                        '-o', 'Dpkg::Options::=--force-confdef',
                        '-o', 'Dpkg::Options::=--force-confold',
                        'install', 'keepalived',
                    ],
                    check=True,
                    timeout=300,
                    extra_env=apt_env,
                )
            cfg = read_json(paths.config_path)
            vip_cfg = cfg.get('vip') if isinstance(cfg.get('vip'), dict) else {}
            if not vip_cfg.get('enabled') and _systemctl_available():
                _run(['systemctl', 'disable', '--now', 'keepalived.service'], check=False, timeout=20)
            st = save_status(paths, build_status(paths, cfg=cfg))
            write_job_state(paths, 'done', 'install-keepalived', 'Keepalived installed and ready')
            ha_log('Keepalived installed via HA workflow', paths)
            print(json.dumps({'ok': True, 'status': st}))
            return 0
    except Exception as exc:
        err = str(exc) or type(exc).__name__
        write_job_state(paths, 'failed', 'install-keepalived', err[:300])
        ha_log(f'Keepalived install failed: {err}', paths)
        raise
