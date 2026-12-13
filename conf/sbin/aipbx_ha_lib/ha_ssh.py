"""Pinned SSH transport, key management, and host keyscan helpers for aipbx-ha."""
from __future__ import annotations

import hashlib
import json
import os
from pathlib import Path
import shutil
import signal
import subprocess
import sys
import tempfile

from ha_sys import (
    _read_stdin_json,
    _run,
    atomic_write_bytes,
    build_status,
    ensure_state_dirs,
    save_status,
)
from validators import (
    AUTHORIZED_KEYS_MARKER,
    HaError,
    HaPaths,
    parse_keyscan_output,
    pubkey_fingerprint,
    render_authorized_keys_line,
    validate_ip_or_host,
    validate_known_hosts,
    validate_port,
    validate_ssh_pubkey,
)


def ensure_ssh_keypair(paths: HaPaths) -> str:
    """Generate Ed25519 HA SSH keypair if absent and return public key line."""
    ensure_state_dirs(paths)
    pub_path = Path(str(paths.key_path) + '.pub')
    if not paths.key_path.is_file() or not pub_path.is_file():
        paths.key_path.unlink(missing_ok=True)
        pub_path.unlink(missing_ok=True)
        _run(
            ['ssh-keygen', '-t', 'ed25519', '-N', '', '-C', 'aipbx-ha', '-f', str(paths.key_path)],
            check=True,
            timeout=20,
        )
    if os.geteuid() == 0:
        os.chown(paths.key_path, 0, 0)
        os.chown(pub_path, 0, 0)
    os.chmod(paths.key_path, 0o600)
    os.chmod(pub_path, 0o644)
    return validate_ssh_pubkey(pub_path.read_text(encoding='utf-8').rstrip('\r\n'))


def update_authorized_keys(paths: HaPaths, peer_host: str | None, peer_pubkey: str | None) -> None:
    """Write or remove the managed aipbx-ha forced-command entry in authorized_keys."""
    ssh_dir = paths.authorized_keys_path.parent
    ssh_dir.mkdir(mode=0o700, parents=True, exist_ok=True)
    os.chmod(ssh_dir, 0o700)

    existing_lines: list[str] = []
    if paths.authorized_keys_path.is_file() and not paths.authorized_keys_path.is_symlink():
        existing_lines = paths.authorized_keys_path.read_text(encoding='utf-8', errors='replace').splitlines()

    kept: list[str] = []
    for line in existing_lines:
        stripped = line.strip()
        if not stripped:
            continue
        if AUTHORIZED_KEYS_MARKER in stripped or 'command="/usr/local/sbin/aipbx-ha receive"' in stripped:
            continue
        kept.append(stripped)

    if peer_host and peer_pubkey:
        managed = render_authorized_keys_line(peer_host, peer_pubkey)
        kept.append(f'{managed} {AUTHORIZED_KEYS_MARKER}')

    content = ('\n'.join(kept) + '\n') if kept else ''
    atomic_write_bytes(paths.authorized_keys_path, content.encode('utf-8'), mode=0o600)


def _ssh_call(cfg: dict, paths: HaPaths, payload: bytes, timeout: int = 3600, connect_timeout: int = 10) -> dict:
    """Call forced-command `aipbx-ha receive` on the peer over pinned SSH."""
    peer_host = validate_ip_or_host(cfg.get('peer_host', ''))
    ssh_port = validate_port(cfg.get('ssh_port', 22))
    known_hosts = validate_known_hosts(cfg.get('known_hosts', ''))
    if not paths.key_path.is_file():
        raise HaError('Local HA SSH private key is missing')

    conn_timeout = max(1, int(connect_timeout))
    ensure_state_dirs(paths)
    with tempfile.TemporaryDirectory(prefix='ha-ssh.', dir=paths.private_dir) as tmp:
        work = Path(tmp)
        kh_file = work / 'known_hosts'
        atomic_write_bytes(kh_file, known_hosts.encode('utf-8'), mode=0o600)

        ssh_cfg_lines = [
            'Host aipbx-ha-peer',
            f'    Hostname {peer_host}',
            f'    Port {ssh_port}',
            '    User root',
            f'    IdentityFile {paths.key_path}',
            '    IdentitiesOnly yes',
            '    IdentityAgent none',
            '    BatchMode yes',
            '    StrictHostKeyChecking yes',
            f'    UserKnownHostsFile {kh_file}',
            '    GlobalKnownHostsFile /dev/null',
            f'    ConnectTimeout {conn_timeout}',
            '    ServerAliveInterval 15',
            '    ServerAliveCountMax 3',
        ]
        ssh_cfg = work / 'ssh_config'
        atomic_write_bytes(ssh_cfg, ('\n'.join(ssh_cfg_lines) + '\n').encode('utf-8'), mode=0o600)

        res = _run(
            ['/usr/bin/ssh', '-F', str(ssh_cfg), 'aipbx-ha-peer', 'receive'],
            input_bytes=payload,
            check=False,
            timeout=timeout,
        )
        stdout = res.stdout.decode('utf-8', errors='replace').strip()
        stderr = res.stderr.decode('utf-8', errors='replace').strip()
        parsed = None
        for line in reversed(stdout.splitlines()):
            try:
                obj = json.loads(line)
                if isinstance(obj, dict):
                    parsed = obj
                    break
            except ValueError:
                continue
        if res.returncode != 0:
            msg = (parsed or {}).get('error') or stderr or stdout or f'SSH exited with {res.returncode}'
            raise HaError(msg[:400])
        if not parsed or not parsed.get('ok'):
            msg = (parsed or {}).get('error') or stderr or 'Peer rejected HA request'
            raise HaError(msg[:400])
        return parsed


def _ssh_stream_sync(cfg: dict, paths: HaPaths, header: dict, files: list[Path], timeout: int = 3600) -> dict:
    """Stream SYNC_V1 header + binary files over pinned SSH without buffering whole payload in RAM."""
    peer_host = validate_ip_or_host(cfg.get('peer_host', ''))
    ssh_port = validate_port(cfg.get('ssh_port', 22))
    known_hosts = validate_known_hosts(cfg.get('known_hosts', ''))
    if not paths.key_path.is_file():
        raise HaError('Local HA SSH private key is missing')

    ensure_state_dirs(paths)
    with tempfile.TemporaryDirectory(prefix='ha-ssh.', dir=paths.private_dir) as tmp:
        work = Path(tmp)
        kh_file = work / 'known_hosts'
        atomic_write_bytes(kh_file, known_hosts.encode('utf-8'), mode=0o600)
        ssh_cfg_lines = [
            'Host aipbx-ha-peer',
            f'    Hostname {peer_host}',
            f'    Port {ssh_port}',
            '    User root',
            f'    IdentityFile {paths.key_path}',
            '    IdentitiesOnly yes',
            '    IdentityAgent none',
            '    BatchMode yes',
            '    StrictHostKeyChecking yes',
            f'    UserKnownHostsFile {kh_file}',
            '    GlobalKnownHostsFile /dev/null',
            '    ConnectTimeout 10',
            '    ServerAliveInterval 15',
            '    ServerAliveCountMax 3',
        ]
        ssh_cfg = work / 'ssh_config'
        atomic_write_bytes(ssh_cfg, ('\n'.join(ssh_cfg_lines) + '\n').encode('utf-8'), mode=0o600)

        env = {'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'HOME': '/root', 'LC_ALL': 'C'}
        proc = subprocess.Popen(
            ['/usr/bin/ssh', '-F', str(ssh_cfg), 'aipbx-ha-peer', 'receive'],
            stdin=subprocess.PIPE,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            env=env,
            start_new_session=True,
        )
        try:
            assert proc.stdin is not None
            proc.stdin.write((json.dumps(header, separators=(',', ':')) + '\n').encode('utf-8'))
            for file_path in files:
                with file_path.open('rb') as src:
                    while True:
                        chunk = src.read(1024 * 1024)
                        if not chunk:
                            break
                        proc.stdin.write(chunk)
            proc.stdin.flush()
            proc.stdin.close()
            out_bytes, err_bytes = proc.communicate(timeout=timeout)
        except BaseException:
            try:
                os.killpg(proc.pid, signal.SIGKILL)
            except ProcessLookupError:
                pass
            proc.wait()
            raise

        stdout = out_bytes.decode('utf-8', errors='replace').strip()
        stderr = err_bytes.decode('utf-8', errors='replace').strip()
        parsed = None
        for line in reversed(stdout.splitlines()):
            try:
                obj = json.loads(line)
                if isinstance(obj, dict):
                    parsed = obj
                    break
            except ValueError:
                continue
        if proc.returncode != 0 or not parsed or not parsed.get('ok'):
            msg = (parsed or {}).get('error') or stderr or stdout or f'SSH sync failed (exit {proc.returncode})'
            raise HaError(msg[:400])
        return parsed


def _read_stream_exact(stream, total_bytes: int, dest_path: Path) -> str:
    h = hashlib.sha256()
    remaining = total_bytes
    with dest_path.open('wb') as out:
        while remaining > 0:
            chunk = stream.read(min(1024 * 1024, remaining))
            if not chunk:
                raise HaError('Unexpected EOF in HA replication stream')
            out.write(chunk)
            h.update(chunk)
            remaining -= len(chunk)
    return h.hexdigest()


def cmd_ensure_key(args: list[str], paths: HaPaths = HaPaths()) -> int:
    if any(a != '--json' for a in args):
        raise HaError('Usage: ensure-key [--json]')
    pubkey = ensure_ssh_keypair(paths)
    st = save_status(paths, build_status(paths))
    print(json.dumps({
        'ok': True,
        'pubkey': pubkey,
        'pubkey_fingerprint': pubkey_fingerprint(pubkey),
        'status': st,
    }, indent=2))
    return 0


def cmd_scan_host(args: list[str], paths: HaPaths = HaPaths()) -> int:
    if any(a != '--stdin-json' for a in args):
        raise HaError('Usage: scan-host [--stdin-json]')
    data = _read_stdin_json() if ('--stdin-json' in args or not sys.stdin.isatty()) else {}
    peer_host = validate_ip_or_host(data.get('peer_host', ''))
    ssh_port = validate_port(data.get('ssh_port', 22))
    keyscan_bin = shutil.which('ssh-keyscan') or '/usr/bin/ssh-keyscan'
    res = _run([keyscan_bin, '-T', '5', '-p', str(ssh_port), '-t', 'ed25519', peer_host], check=False, timeout=15)
    raw = res.stdout.decode('utf-8', errors='replace')
    try:
        cleaned, fps = parse_keyscan_output(raw)
    except HaError:
        res2 = _run([keyscan_bin, '-T', '5', '-p', str(ssh_port), '-t', 'ed25519,ecdsa,rsa', peer_host], check=False, timeout=15)
        raw2 = res2.stdout.decode('utf-8', errors='replace')
        cleaned, fps = parse_keyscan_output(raw2)
    print(json.dumps({
        'ok': True,
        'known_hosts': cleaned.rstrip('\n'),
        'fingerprints': fps,
    }, indent=2))
    return 0
