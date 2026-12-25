"""Auto-failover watchdog, boot-guard, and state machine helpers for aipbx-ha."""
from __future__ import annotations

import json
import signal
import sys
import time

from ha_ssh import _ssh_call, update_authorized_keys
from ha_sys import (
    _active_asterisk_calls,
    _ping_host,
    _read_stdin_json,
    acquire_lock,
    apply_standby_fence,
    atomic_write_json,
    build_status,
    ensure_state_dirs,
    ha_log,
    install_watchdog_units,
    read_json,
    read_local_version,
    remove_ha_cron,
    save_status,
)
from validators import (
    DEFAULT_CHECK_INTERVAL_SEC,
    DEFAULT_FAILBACK_STABLE_SEC,
    DEFAULT_FAILOVER_TIMEOUT_SEC,
    HaError,
    HaPaths,
    validate_watchdog_config,
)


def cmd_watchdog_configure(args: list[str], paths: HaPaths = HaPaths(), run_systemctl: bool = True) -> int:
    if any(a != '--stdin-json' for a in args):
        raise HaError('Usage: watchdog-configure [--stdin-json]')
    data = _read_stdin_json() if ('--stdin-json' in args or not sys.stdin.isatty()) else {}

    ensure_state_dirs(paths)
    with acquire_lock(paths.lock_file):
        cfg = read_json(paths.config_path)
        role = cfg.get('role', 'standalone')
        if role not in ('primary', 'standby'):
            raise HaError('Initialize node as primary or standby before enabling automatic failover')

        wd = validate_watchdog_config(data, default_role=role)
        if wd['enabled']:
            if not cfg.get('peer_host') or not cfg.get('known_hosts'):
                raise HaError('Save peer host and pinned SSH known_hosts before enabling automatic failover')
            if not paths.key_path.is_file():
                raise HaError('Local HA SSH key is missing; initialize HA first')

        cfg['watchdog'] = wd
        atomic_write_json(paths.config_path, cfg, mode=0o600)

        prev = read_json(paths.status_path)
        prev_wd = prev.get('watchdog_state') if isinstance(prev.get('watchdog_state'), dict) else {}
        prev['watchdog_state'] = {
            **prev_wd,
            'phase': 'watching' if wd['enabled'] else 'disabled',
            'peer_down_sec': 0,
            'peer_stable_sec': 0,
            'waiting_idle': False,
            'last_event': f"Watchdog {'enabled' if wd['enabled'] else 'disabled'} ({wd['failover_timeout_sec']}s failover / {wd['failback_stable_sec']}s failback)",
            'last_event_at': int(time.time()),
        }
        install_watchdog_units(paths, enabled=wd['enabled'], run_systemctl=run_systemctl)
        st = save_status(paths, build_status(paths, cfg=cfg, prev_status=prev, include_systemctl=run_systemctl))
        ha_log(
            f"Configured HA watchdog (enabled={wd['enabled']}, preferred={wd['preferred_role']}, "
            f"interval={wd['check_interval_sec']}s, failover={wd['failover_timeout_sec']}s, "
            f"auto_failback={wd['auto_failback']}, failback={wd['failback_stable_sec']}s)",
            paths,
        )
        print(json.dumps(st, indent=2))
        return 0


def cmd_watchdog_disable(paths: HaPaths = HaPaths(), run_systemctl: bool = True) -> int:
    ensure_state_dirs(paths)
    with acquire_lock(paths.lock_file):
        cfg = read_json(paths.config_path)
        if isinstance(cfg.get('watchdog'), dict):
            cfg['watchdog']['enabled'] = False
            atomic_write_json(paths.config_path, cfg, mode=0o600)
        install_watchdog_units(paths, enabled=False, run_systemctl=run_systemctl)

        prev = read_json(paths.status_path)
        prev_wd = prev.get('watchdog_state') if isinstance(prev.get('watchdog_state'), dict) else {}
        prev['watchdog_state'] = {
            **prev_wd,
            'phase': 'disabled',
            'peer_down_sec': 0,
            'peer_stable_sec': 0,
            'waiting_idle': False,
            'last_event': 'Watchdog disabled',
            'last_event_at': int(time.time()),
        }
        st = save_status(paths, build_status(paths, cfg=cfg, prev_status=prev, include_systemctl=run_systemctl))
        ha_log('Disabled HA watchdog', paths)
        print(json.dumps(st, indent=2))
        return 0


def cmd_boot_guard(
    paths: HaPaths = HaPaths(),
    run_systemctl: bool = True,
    max_attempts: int = 5,
    retry_delay: float = 2.0,
    *,
    ssh_call_fn=None,
    ping_fn=None,
) -> int:
    """Prevent split-brain on rebooted primary if peer already promoted or quorum+peer are unreachable."""
    call_ssh = ssh_call_fn if ssh_call_fn is not None else _ssh_call
    call_ping = ping_fn if ping_fn is not None else _ping_host
    try:
        cfg = read_json(paths.config_path)
        if cfg.get('role') != 'primary':
            return 0
        wd = cfg.get('watchdog') if isinstance(cfg.get('watchdog'), dict) else {}
        if not wd.get('enabled'):
            return 0
        if not (cfg.get('peer_host') and cfg.get('known_hosts') and paths.key_path.is_file()):
            return 0

        probe = None
        for attempt in range(max(1, max_attempts)):
            try:
                probe = call_ssh(
                    cfg, paths,
                    (json.dumps({'frame': 'PROBE_V1'}) + '\n').encode('utf-8'),
                    timeout=5, connect_timeout=2,
                )
                break
            except Exception:
                if attempt + 1 < max(1, max_attempts) and retry_delay > 0:
                    time.sleep(retry_delay)

        fence_reason = ''
        if probe and probe.get('role') == 'primary':
            fence_reason = 'Boot guard fenced rebooted node as standby (peer is active primary)'
        elif probe is None:
            quorum_host = str(wd.get('quorum_host') or '').strip()
            if quorum_host and not call_ping(quorum_host):
                fence_reason = f'Boot guard fenced rebooted node as standby (both peer and quorum {quorum_host} unreachable)'

        if not fence_reason:
            return 0

        with acquire_lock(paths.lock_file):
            cfg = read_json(paths.config_path)
            if cfg.get('role') != 'primary':
                return 0
            remove_ha_cron(paths)
            apply_standby_fence(paths, run_systemctl=run_systemctl, no_block=True)
            cfg['role'] = 'standby'
            cfg['promoted_at'] = 0
            atomic_write_json(paths.config_path, cfg, mode=0o600)
            if cfg.get('peer_host') and cfg.get('peer_pubkey'):
                update_authorized_keys(paths, cfg['peer_host'], cfg['peer_pubkey'])
            prev = read_json(paths.status_path)
            prev_wd = prev.get('watchdog_state') if isinstance(prev.get('watchdog_state'), dict) else {}
            if probe is not None:
                prev['peer_role'] = str(probe.get('role') or 'primary')
                prev['peer_reachable'] = True
            else:
                prev['peer_reachable'] = False
            prev['watchdog_state'] = {
                **prev_wd,
                'phase': 'watching',
                'peer_down_sec': 0,
                'peer_stable_sec': 0,
                'last_probe_ok': probe is not None,
                'last_probe_role': str(probe.get('role') or '') if probe else '',
                'last_event': fence_reason,
                'last_event_at': int(time.time()),
            }
            save_status(paths, build_status(paths, cfg=cfg, prev_status=prev, include_systemctl=run_systemctl))
            ha_log(fence_reason, paths)
    except Exception as exc:
        ha_log(f'Boot guard warning (non-fatal): {exc}', paths)
    return 0


def watchdog_tick(
    cfg: dict,
    state: dict,
    now: int,
    *,
    probe_fn,
    ping_fn,
    active_calls_fn,
    promote_fn,
    demote_fn,
    sync_fn,
    remote_promote_fn,
    log_fn,
) -> str:
    """Execute one deterministic watchdog cycle (failover, split-brain guard, failback)."""
    role = str(cfg.get('role') or 'standalone')
    wd = cfg.get('watchdog') if isinstance(cfg.get('watchdog'), dict) else {}
    if role == 'standalone' or not wd.get('enabled'):
        state['phase'] = 'disabled'
        return 'disabled'

    cooldown_until = int(state.get('cooldown_until') or 0)
    if now < cooldown_until:
        state['phase'] = 'cooldown'
        return 'cooldown'

    try:
        probe = probe_fn()
        if not isinstance(probe, dict):
            probe = {'ok': False, 'error': 'Invalid probe response'}
    except Exception as exc:
        probe = {'ok': False, 'ssh_ok': False, 'error': str(exc) or type(exc).__name__}

    check_interval = max(2, int(wd.get('check_interval_sec') or DEFAULT_CHECK_INTERVAL_SEC))
    failover_timeout = max(check_interval, int(wd.get('failover_timeout_sec') or DEFAULT_FAILOVER_TIMEOUT_SEC))
    auto_failback = bool(wd.get('auto_failback', False))
    failback_stable = max(check_interval, int(wd.get('failback_stable_sec') or DEFAULT_FAILBACK_STABLE_SEC))
    failback_wait_idle = bool(wd.get('failback_wait_idle', True))
    preferred_role = str(wd.get('preferred_role') or role)
    quorum_host = str(wd.get('quorum_host') or '').strip()

    probe_ok = bool(probe.get('ok', False))
    peer_role = str(probe.get('role') or '')
    peer_fenced = bool(probe.get('standby_fenced', False))
    peer_asterisk = bool(probe.get('asterisk_active', probe_ok and peer_role == 'primary'))
    peer_promoted_at = int(probe.get('promoted_at') or 0)
    peer_version = str(probe.get('version') or '')

    state['last_probe_at'] = now
    state['last_probe_role'] = peer_role
    state['last_probe_error'] = '' if probe_ok else str(probe.get('error') or 'unreachable')[:300]
    if 'ping_ok' in probe and probe['ping_ok'] is not None:
        state['last_ping_ok'] = bool(probe['ping_ok'])
    else:
        state['last_ping_ok'] = probe_ok

    if role == 'standby':
        state['peer_stable_since'] = None
        state['peer_stable_sec'] = 0
        state['waiting_idle'] = False

        if probe_ok and peer_role == 'primary' and peer_asterisk:
            state['last_probe_ok'] = True
            state['peer_down_since'] = None
            state['peer_down_sec'] = 0
            state['quorum_ok'] = None
            state['phase'] = 'watching'
            return 'healthy'

        if quorum_host:
            q_ok = bool(ping_fn(quorum_host))
            state['quorum_ok'] = q_ok
            if not q_ok:
                state['last_probe_ok'] = False
                state['peer_down_since'] = None
                state['peer_down_sec'] = 0
                state['phase'] = 'quorum_blocked'
                log_fn(f'Standby watchdog suppressed failover: peer and quorum {quorum_host} both unreachable')
                return 'quorum_blocked'
        else:
            state['quorum_ok'] = None

        state['last_probe_ok'] = False
        if state.get('peer_down_since') is None:
            state['peer_down_since'] = now
        down_sec = max(0, now - int(state['peer_down_since']))
        state['peer_down_sec'] = down_sec
        state['phase'] = 'peer_down'

        if down_sec >= failover_timeout:
            use_switchover = bool(probe_ok and peer_role == 'primary' and not peer_asterisk)
            state['phase'] = 'promoting'
            log_fn(f'Auto-failover triggered after {down_sec}s peer outage (switchover={use_switchover})')
            try:
                promote_fn(switchover=use_switchover, force=False)
            except Exception as exc:
                err = str(exc) or type(exc).__name__
                log_fn(f'Auto-failover promote failed: {err}')
                state['last_probe_error'] = err[:300]
                state['peer_down_since'] = None
                state['peer_down_sec'] = 0
                state['cooldown_until'] = now + max(15, check_interval * 3)
                state['phase'] = 'watching'
                state['last_event'] = f'Auto-failover failed: {err[:180]}'
                state['last_event_at'] = now
                return 'promote_failed'
            state['peer_down_since'] = None
            state['peer_down_sec'] = 0
            state['peer_stable_since'] = None
            state['peer_stable_sec'] = 0
            state['cooldown_until'] = now + max(20, check_interval * 4)
            state['phase'] = 'watching'
            state['last_event'] = f'Auto-failover promoted node to primary after {down_sec}s outage'
            state['last_event_at'] = now
            return 'promoted'
        return 'counting_down'

    if role == 'primary':
        if probe_ok and peer_role == 'primary':
            local_promoted_at = int(cfg.get('promoted_at') or 0)
            peer_pref = str(probe.get('preferred_role') or '')
            local_pub = str(cfg.get('_local_pubkey') or '')
            peer_pub = str(cfg.get('peer_pubkey') or '')
            should_yield = peer_promoted_at > local_promoted_at
            if not should_yield and peer_promoted_at == local_promoted_at:
                if preferred_role == 'standby' and peer_pref == 'primary':
                    should_yield = True
                elif preferred_role == peer_pref and local_pub and peer_pub and local_pub < peer_pub:
                    should_yield = True
            if should_yield:
                state['last_probe_ok'] = True
                state['peer_down_since'] = None
                state['peer_down_sec'] = 0
                state['peer_stable_since'] = None
                state['peer_stable_sec'] = 0
                state['waiting_idle'] = False
                state['phase'] = 'self_fencing'
                log_fn(
                    f'Dual-primary split-brain detected (peer promoted_at={peer_promoted_at}, local={local_promoted_at}); self-fencing'
                )
                demote_fn()
                state['cooldown_until'] = now + max(20, check_interval * 4)
                state['phase'] = 'watching'
                state['last_event'] = 'Self-fenced as standby due to peer primary resolution'
                state['last_event_at'] = now
                return 'self_fenced_split_brain'

        if not probe_ok:
            state['last_probe_ok'] = False
            state['peer_stable_since'] = None
            state['peer_stable_sec'] = 0
            state['waiting_idle'] = False
            if quorum_host:
                q_ok = bool(ping_fn(quorum_host))
                state['quorum_ok'] = q_ok
                if not q_ok:
                    if state.get('peer_down_since') is None:
                        state['peer_down_since'] = now
                    down_sec = max(0, now - int(state['peer_down_since']))
                    state['peer_down_sec'] = down_sec
                    state['phase'] = 'peer_and_quorum_down'
                    if down_sec >= failover_timeout:
                        state['phase'] = 'self_fencing'
                        log_fn(f'Primary lost both peer and quorum {quorum_host} for {down_sec}s; self-fencing')
                        demote_fn()
                        state['peer_down_since'] = None
                        state['peer_down_sec'] = 0
                        state['cooldown_until'] = now + max(20, check_interval * 4)
                        state['phase'] = 'watching'
                        state['last_event'] = f'Self-fenced due to quorum isolation ({down_sec}s)'
                        state['last_event_at'] = now
                        return 'self_fenced_quorum'
                    return 'quorum_down_counting'
                state['peer_down_since'] = None
                state['peer_down_sec'] = 0
                state['phase'] = 'peer_unreachable'
                return 'peer_unreachable'
            state['quorum_ok'] = None
            state['peer_down_since'] = None
            state['peer_down_sec'] = 0
            state['phase'] = 'peer_unreachable'
            return 'peer_unreachable'

        state['last_probe_ok'] = True
        state['peer_down_since'] = None
        state['peer_down_sec'] = 0
        state['quorum_ok'] = None

        if preferred_role == 'standby' and auto_failback:
            if peer_role == 'standby' and peer_fenced:
                if state.get('peer_stable_since') is None:
                    state['peer_stable_since'] = now
                stable_sec = max(0, now - int(state['peer_stable_since']))
                state['peer_stable_sec'] = stable_sec
                state['phase'] = 'failback_counting'

                if stable_sec >= failback_stable:
                    if failback_wait_idle:
                        calls = max(0, int(active_calls_fn()))
                        state['active_calls'] = calls
                        if calls > 0:
                            state['waiting_idle'] = True
                            state['phase'] = 'waiting_idle'
                            return 'waiting_idle'
                        state['waiting_idle'] = False

                    local_ver = str(cfg.get('_local_version') or '').strip()
                    if local_ver and peer_version and local_ver != peer_version:
                        state['last_probe_error'] = f'Version mismatch ({local_ver} vs {peer_version})'
                        state['phase'] = 'watching'
                        log_fn(f'Auto-failback paused: version mismatch local={local_ver} peer={peer_version}')
                        return 'failback_blocked_version'

                    state['phase'] = 'failing_back'
                    log_fn(f'Auto-failback starting after {stable_sec}s continuous primary recovery')
                    try:
                        sync_fn()
                    except Exception as exc:
                        err = str(exc) or type(exc).__name__
                        log_fn(f'Auto-failback aborted before demote (reverse sync failed): {err}')
                        state['last_probe_error'] = err[:300]
                        state['peer_stable_since'] = None
                        state['peer_stable_sec'] = 0
                        state['phase'] = 'watching'
                        state['last_event'] = 'Auto-failback aborted: reverse sync failed'
                        state['last_event_at'] = now
                        return 'failback_sync_failed'

                    demote_fn()
                    try:
                        remote_promote_fn()
                    except Exception as exc:
                        err = str(exc) or type(exc).__name__
                        # Re-probe before rolling back: peer may have promoted before the SSH reply dropped.
                        peer_already_primary = False
                        try:
                            recheck = probe_fn()
                            if isinstance(recheck, dict) and recheck.get('ok') and recheck.get('role') == 'primary':
                                peer_already_primary = True
                        except Exception:
                            peer_already_primary = False
                        if peer_already_primary:
                            log_fn(f'Auto-failback PROMOTE_V1 error ({err}), but peer is now primary; keeping local standby')
                            state['peer_down_since'] = None
                            state['peer_down_sec'] = 0
                            state['peer_stable_since'] = None
                            state['peer_stable_sec'] = 0
                            state['cooldown_until'] = now + max(20, check_interval * 4)
                            state['phase'] = 'watching'
                            state['last_event'] = 'Auto-failback completed (peer verified primary after transient SSH error)'
                            state['last_event_at'] = now
                            return 'failed_back'
                        log_fn(f'Auto-failback PROMOTE_V1 failed after demote ({err}); rolling back local primary')
                        promote_fn(switchover=False, force=False, allow_readdress=False)
                        state['peer_stable_since'] = None
                        state['peer_stable_sec'] = 0
                        state['cooldown_until'] = now + max(20, check_interval * 4)
                        state['phase'] = 'watching'
                        state['last_event'] = f'Auto-failback rolled back: {err[:180]}'
                        state['last_event_at'] = now
                        return 'failback_rolled_back'

                    state['peer_down_since'] = None
                    state['peer_down_sec'] = 0
                    state['peer_stable_since'] = None
                    state['peer_stable_sec'] = 0
                    state['cooldown_until'] = now + max(20, check_interval * 4)
                    state['phase'] = 'watching'
                    state['last_event'] = f'Auto-failback completed; preferred primary restored after {stable_sec}s'
                    state['last_event_at'] = now
                    log_fn('Auto-failback completed successfully')
                    return 'failed_back'
                return 'failback_counting'

            state['peer_stable_since'] = None
            state['peer_stable_sec'] = 0
            state['waiting_idle'] = False
            state['phase'] = 'watching'
            return 'watching'

        state['peer_stable_since'] = None
        state['peer_stable_sec'] = 0
        state['waiting_idle'] = False
        state['phase'] = 'watching'
        return 'watching'

    state['phase'] = 'disabled'
    return 'disabled'


def _save_watchdog_status(paths: HaPaths, mem_state: dict) -> None:
    cfg = read_json(paths.config_path)
    prev = read_json(paths.status_path)
    prev_wd = prev.get('watchdog_state') if isinstance(prev.get('watchdog_state'), dict) else {}
    wd_public = {
        'phase': str(mem_state.get('phase') or 'watching'),
        'peer_down_sec': max(0, int(mem_state.get('peer_down_sec') or 0)),
        'peer_stable_sec': max(0, int(mem_state.get('peer_stable_sec') or 0)),
        'last_probe_ok': mem_state.get('last_probe_ok'),
        'last_ping_ok': mem_state.get('last_ping_ok'),
        'last_probe_at': int(mem_state.get('last_probe_at') or 0),
        'last_probe_role': str(mem_state.get('last_probe_role') or ''),
        'last_probe_error': str(mem_state.get('last_probe_error') or ''),
        'quorum_ok': mem_state.get('quorum_ok'),
        'waiting_idle': bool(mem_state.get('waiting_idle', False)),
        'active_calls': max(0, int(mem_state.get('active_calls') or 0)),
        'last_event': str(mem_state.get('last_event') or prev_wd.get('last_event') or ''),
        'last_event_at': int(mem_state.get('last_event_at') or prev_wd.get('last_event_at') or 0),
    }
    prev['watchdog_state'] = wd_public
    if mem_state.get('last_probe_ok') is not None:
        prev['peer_reachable'] = bool(mem_state['last_probe_ok'])
    if mem_state.get('last_probe_role'):
        prev['peer_role'] = str(mem_state['last_probe_role'])
    save_status(paths, build_status(paths, cfg=cfg, prev_status=prev))


def cmd_watchdog(
    paths: HaPaths = HaPaths(),
    *,
    promote_fn=None,
    demote_fn=None,
    sync_locked_fn=None,
    ssh_call_fn=None,
) -> int:
    """Continuous background HA watchdog loop managed by aipbx-ha-watchdog.service."""
    if promote_fn is None or demote_fn is None or sync_locked_fn is None:
        raise HaError('Watchdog requires promote_fn, demote_fn, and sync_locked_fn callbacks')
    call_ssh = ssh_call_fn if ssh_call_fn is not None else _ssh_call

    stop_flag = {'stop': False}

    def _handle_sig(_signum, _frame):
        stop_flag['stop'] = True

    signal.signal(signal.SIGTERM, _handle_sig)
    signal.signal(signal.SIGINT, _handle_sig)

    mem_state: dict = {
        'phase': 'watching',
        'peer_down_since': None,
        'peer_down_sec': 0,
        'peer_stable_since': None,
        'peer_stable_sec': 0,
        'cooldown_until': 0,
        'last_probe_ok': None,
        'last_ping_ok': None,
        'last_probe_at': 0,
        'last_probe_role': '',
        'last_probe_error': '',
        'quorum_ok': None,
        'waiting_idle': False,
        'active_calls': 0,
        'last_event': '',
        'last_event_at': 0,
    }
    ha_log('HA watchdog daemon started', paths)

    while not stop_flag['stop']:
        cfg = read_json(paths.config_path)
        role = cfg.get('role', 'standalone')
        wd = cfg.get('watchdog') if isinstance(cfg.get('watchdog'), dict) else {}
        interval = max(2, min(30, int(wd.get('check_interval_sec') or DEFAULT_CHECK_INTERVAL_SEC)))

        if role == 'standalone' or not wd.get('enabled'):
            mem_state['phase'] = 'disabled'
            _save_watchdog_status(paths, mem_state)
            break

        # Skip ticks while a manual/scheduled sync or promote/demote job holds lock_file
        lock_busy = False
        try:
            probe_lock = acquire_lock(paths.lock_file, nonblocking=True)
            probe_lock.close()
        except BlockingIOError:
            lock_busy = True
        except Exception:
            lock_busy = False

        if lock_busy:
            mem_state['phase'] = 'paused_ha_op'
            _save_watchdog_status(paths, mem_state)
            time.sleep(interval)
            continue

        cfg_eval = dict(cfg)
        cfg_eval['_local_version'] = read_local_version(paths)
        from ha_sys import read_local_pubkey
        cfg_eval['_local_pubkey'] = read_local_pubkey(paths)
        peer_host = str(cfg.get('peer_host') or '')

        def _probe():
            try:
                res = call_ssh(
                    cfg, paths,
                    (json.dumps({'frame': 'PROBE_V1'}) + '\n').encode('utf-8'),
                    timeout=5, connect_timeout=3,
                )
                return {**res, 'ok': True, 'ssh_ok': True, 'ping_ok': True}
            except Exception as exc:
                ping_ok = _ping_host(peer_host) if peer_host else False
                return {
                    'ok': False,
                    'ssh_ok': False,
                    'ping_ok': ping_ok,
                    'error': str(exc) or type(exc).__name__,
                }

        def _promote(*, switchover: bool = False, force: bool = False, allow_readdress: bool = True):
            args_list = ['--yes']
            if switchover:
                args_list.append('--switchover')
            elif force:
                args_list.append('--force')
            if allow_readdress and wd.get('readdress_on_failover') and wd.get('failover_old_ip') and wd.get('failover_new_ip'):
                args_list.extend(['--readdress', str(wd['failover_old_ip']), str(wd['failover_new_ip'])])
            promote_fn(args_list, paths=paths)

        def _demote():
            demote_fn(['--yes'], paths=paths)

        def _reverse_sync():
            latest_cfg = read_json(paths.config_path)
            latest_prev = read_json(paths.status_path)
            ha_l = acquire_lock(paths.lock_file)
            try:
                bk_l = acquire_lock(paths.backup_lock)
                try:
                    rs_l = acquire_lock(paths.restore_lock)
                except BaseException:
                    bk_l.close()
                    raise
            except BaseException:
                ha_l.close()
                raise
            try:
                sync_locked_fn(latest_cfg, paths, latest_prev, ha_l, bk_l, write_job=True)
            finally:
                rs_l.close()

        def _remote_promote():
            call_ssh(
                cfg, paths,
                (json.dumps({'frame': 'PROMOTE_V1'}) + '\n').encode('utf-8'),
                timeout=180, connect_timeout=5,
            )

        watchdog_tick(
            cfg_eval,
            mem_state,
            int(time.time()),
            probe_fn=_probe,
            ping_fn=_ping_host,
            active_calls_fn=_active_asterisk_calls,
            promote_fn=_promote,
            demote_fn=_demote,
            sync_fn=_reverse_sync,
            remote_promote_fn=_remote_promote,
            log_fn=lambda msg: ha_log(msg, paths),
        )
        _save_watchdog_status(paths, mem_state)

        for _ in range(interval):
            if stop_flag['stop']:
                break
            time.sleep(1)

    ha_log('HA watchdog daemon stopped', paths)
    return 0
