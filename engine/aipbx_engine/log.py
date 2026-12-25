"""The engine's own log file and state file.

Both live in ``/var/lib/aipbx/engine`` (``0600``, owned by the user the timer
runs as) and both are optional: if the directory cannot be created — a test run,
a read-only box — the engine still works, it just has nowhere to write notes.
The log is truncated to ``config.LOG_MAX_BYTES`` when it grows past it, keeping
the newer half, so a long-running installation needs no logrotate rule of its
own. The portal never writes here; ``web/bin/aipbx_phone_discovery.php``
(``status``) reads the tail to show the last run on the Phones page.
"""

from __future__ import annotations

import json
import os
import re
import secrets
import stat
import time

from . import config

_CTRL_RE = re.compile(r"[\x00-\x1f\x7f]+")


def _open_state_dir(create: bool = False) -> int | None:
    """Opens the state directory with O_NOFOLLOW; returns a dir_fd or None."""
    directory = config.state_dir()
    if create:
        if os.path.islink(directory):
            return None
        try:
            os.makedirs(directory, mode=0o750, exist_ok=True)
        except OSError:
            return None
    flags = os.O_RDONLY | getattr(os, "O_DIRECTORY", 0) | getattr(os, "O_NOFOLLOW", 0)
    try:
        dfd = os.open(directory, flags)
    except OSError:
        return None
    try:
        st = os.fstat(dfd)
        if not stat.S_ISDIR(st.st_mode):
            os.close(dfd)
            return None
    except OSError:
        os.close(dfd)
        return None
    return dfd


def _ensure_dir() -> bool:
    dfd = _open_state_dir(create=True)
    if dfd is None:
        return False
    os.close(dfd)
    return True


def _read_in_dir(dfd: int, name: str) -> str:
    flags = os.O_RDONLY | getattr(os, "O_NOFOLLOW", 0)
    try:
        fd = os.open(name, flags, dir_fd=dfd)
    except OSError:
        return ""
    try:
        st = os.fstat(fd)
        if not stat.S_ISREG(st.st_mode):
            return ""
        with os.fdopen(fd, "r", encoding="utf-8", errors="replace") as handle:
            fd = -1
            return handle.read()
    except OSError:
        return ""
    finally:
        if fd >= 0:
            os.close(fd)


def _write_atomic(dfd: int, name: str, text: str) -> bool:
    """Writes text atomically via O_CREAT|O_EXCL|O_NOFOLLOW mode 0600 temp file."""
    tmp = f".{name}.{secrets.token_hex(6)}.tmp"
    flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL | getattr(os, "O_NOFOLLOW", 0)
    fd = -1
    try:
        fd = os.open(tmp, flags, 0o600, dir_fd=dfd)
        with os.fdopen(fd, "w", encoding="utf-8") as handle:
            fd = -1
            handle.write(text)
            handle.flush()
            os.fsync(handle.fileno())
        os.chmod(tmp, 0o600, dir_fd=dfd)
        os.replace(tmp, name, src_dir_fd=dfd, dst_dir_fd=dfd)
        return True
    except OSError:
        if fd >= 0:
            os.close(fd)
        try:
            os.unlink(tmp, dir_fd=dfd)
        except OSError:
            pass
        return False


def append(line: str, when: float | None = None) -> str:
    """Adds one timestamped, single-line sanitized entry and returns it."""
    stamp = time.strftime("%Y-%m-%d %H:%M:%S", time.localtime(when if when is not None else time.time()))
    safe_line = _CTRL_RE.sub(" ", str(line)).strip()
    entry = f"{stamp} {safe_line}\n"
    dfd = _open_state_dir(create=True)
    if dfd is None:
        return entry.rstrip("\n")
    try:
        try:
            st = os.stat("engine.log", dir_fd=dfd, follow_symlinks=False)
            oversized = stat.S_ISREG(st.st_mode) and st.st_size > config.LOG_MAX_BYTES
        except OSError:
            oversized = False
        if oversized:
            previous = _read_in_dir(dfd, "engine.log")
            half = previous[len(previous) // 2:]
            nl = half.find("\n")
            kept = half[nl + 1:] if nl >= 0 else half
            _write_atomic(dfd, "engine.log", kept)
        flags = os.O_WRONLY | os.O_CREAT | os.O_APPEND | getattr(os, "O_NOFOLLOW", 0)
        fd = -1
        try:
            fd = os.open("engine.log", flags, 0o600, dir_fd=dfd)
            st = os.fstat(fd)
            if stat.S_ISREG(st.st_mode):
                os.fchmod(fd, 0o600)
                with os.fdopen(fd, "a", encoding="utf-8") as handle:
                    fd = -1
                    handle.write(entry)
        except OSError:
            pass
        finally:
            if fd >= 0:
                os.close(fd)
    finally:
        os.close(dfd)
    return entry.rstrip("\n")


def tail(lines: int = 20) -> list[str]:
    """The last lines of the log, newest last (read-only; never mutates disk)."""
    dfd = _open_state_dir(create=False)
    if dfd is None:
        return []
    try:
        text = _read_in_dir(dfd, "engine.log")
    finally:
        os.close(dfd)
    return [line for line in text.splitlines() if line.strip()][-max(1, lines):]


def state() -> dict:
    """The last run's counters, or {} when the engine has not run yet (read-only)."""
    dfd = _open_state_dir(create=False)
    if dfd is None:
        return {}
    try:
        raw = _read_in_dir(dfd, "state.json")
    finally:
        os.close(dfd)
    if not raw:
        return {}
    try:
        data = json.loads(raw)
        return data if isinstance(data, dict) else {}
    except ValueError:
        return {}


def save_state(data: dict) -> None:
    dfd = _open_state_dir(create=True)
    if dfd is None:
        return
    try:
        _write_atomic(dfd, "state.json", json.dumps(data, indent=2, sort_keys=True))
    finally:
        os.close(dfd)
