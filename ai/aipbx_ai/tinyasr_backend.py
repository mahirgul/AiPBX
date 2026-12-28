"""TelegramMessenger/TinyASR local Speech-to-Text backend (Layer 3).

Runs the standalone GPL-3.0-or-later `aipbx-tinyasr` binary
(https://github.com/mahirgul/AiPBX-tinyasr, wrapping dkaraush/tinyasr) as a
strictly isolated child OS process communicating over stdin/stdout NDJSON —
keeping MIT-licensed AiPBX core cleanly separated from GPL-3.0 code (same
process-isolation boundary as `espeak-ng`).

Disk layout under `$AIPBX_AI_DATA/models/`:
    _shared/tinyasr/silero_vad.onnx    shared Silero VAD v5/v6 (MIT, SHA-256 checked)
    _shared/tinyasr/tinypar.tpar       shared TinyPar punctuation/paragraphing (GPL-3.0, SHA-256 checked)
    <spec.id>/model.tzf                uncompressed INT4 Zipformer2/Zapformer recognizer
    <spec.id>/model.sha256             verified raw SHA-256 of model.tzf
"""
import base64
import gzip
import hashlib
import json
import logging
import collections
import os
import select
import shutil
import subprocess
import threading
import time
from pathlib import Path

from . import hf

log = logging.getLogger("aipbx_ai.tinyasr")

TINYASR_REPO = "TelegramMessenger/TinyASR"
TINYASR_REVISION = "7a22af6ecb5b28aab96afb92be6b528b079a4d7d"
TINYASR_LICENSE_URL = f"https://huggingface.co/{TINYASR_REPO}/blob/{TINYASR_REVISION}/LICENSE"
TINYASR_HOMEPAGE = f"https://huggingface.co/{TINYASR_REPO}"

SHARED_VAD = {
    "path": "models/silero_vad.onnx.gz",
    "gz_bytes": 1936861,
    "gz_sha256": "4f4fd094f7d05a852d037c5c190c91fd2c0b87047f4f788da63ad7322e7fbc13",
    "raw_bytes": 2204103,
    "raw_sha256": "f6f4407b41e05e277e7f5cfd9b9ae957b1dfe763c6076a934734c0b448e09b31",
    "max_raw_bytes": 8 * 1024 * 1024,
}
SHARED_PARA = {
    "path": "models/tinypar.tpar.gz",
    "gz_bytes": 714826,
    "gz_sha256": "cc84c450dd4e4fd84932e09f1e4154cced22ce2026a2e949d26ceeca072a4d50",
    "raw_bytes": 809036,
    "raw_sha256": "0a1d94dd4580a67ba3a38946ff66681e2640bf02e411604410a12b6103896ac9",
    "max_raw_bytes": 4 * 1024 * 1024,
}

MAX_TZF_RAW_BYTES = 96 * 1024 * 1024
MAX_WAV_BYTES = 24 * 1024 * 1024
# One NDJSON reply line from the worker; anything longer is not a reply.
MAX_REPLY_BYTES = 4 * 1024 * 1024
# What is kept of the worker's stderr, for the error shown when it dies.
STDERR_TAIL_BYTES = 2048
SHARED_DIR = Path("_shared") / "tinyasr"

_shared_fs_lock = threading.Lock()
_worker_lock = threading.Lock()
_worker = None


def tinyasr_binary() -> str | None:
    """Path to the standalone `aipbx-tinyasr` executable, or None if not installed."""
    override = os.environ.get("AIPBX_TINYASR_BIN", "").strip()
    if override:
        return override if os.path.isfile(override) and os.access(override, os.X_OK) else None
    for cand in ("/usr/local/bin/aipbx-tinyasr", "/usr/bin/aipbx-tinyasr"):
        if os.path.isfile(cand) and os.access(cand, os.X_OK):
            return cand
    return shutil.which("aipbx-tinyasr")


def tinyasr_available() -> bool:
    return tinyasr_binary() is not None


def _sha256(path: Path) -> str:
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for block in iter(lambda: f.read(1 << 20), b""):
            h.update(block)
    return h.hexdigest()


def _gunzip_bounded(gz_path: Path, out_path: Path, max_bytes: int) -> str:
    """Safely decompress `gz_path` into fresh `out_path` with output size cap; returns raw SHA-256."""
    try:
        os.unlink(out_path)
    except FileNotFoundError:
        pass
    flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL
    if hasattr(os, "O_NOFOLLOW"):
        flags |= os.O_NOFOLLOW
    fd = os.open(os.fspath(out_path), flags, 0o600)
    h = hashlib.sha256()
    written = 0
    try:
        with gzip.open(gz_path, "rb") as src, os.fdopen(fd, "wb") as dst:
            while block := src.read(1 << 16):
                written += len(block)
                if written > max_bytes:
                    raise RuntimeError(f"decompressed model exceeds {max_bytes} byte limit")
                dst.write(block)
                h.update(block)
    except BaseException:
        try:
            os.unlink(out_path)
        except OSError:
            pass
        raise
    return h.hexdigest()


def _worker_timeout() -> float:
    """Seconds a single request (load, transcribe, unload) may take before the worker is killed."""
    raw = os.environ.get("AIPBX_TINYASR_TIMEOUT", "").strip()
    if raw.isdigit():
        return float(max(1, min(1800, int(raw))))
    return 120.0


class WorkerTimeout(RuntimeError):
    """The worker did not answer in time; it has been killed and is not retried."""


def _worker_threads() -> int:
    raw = os.environ.get("AIPBX_TINYASR_THREADS", "").strip()
    if raw.isdigit():
        return max(1, min(16, int(raw)))
    cpus = os.cpu_count() or 2
    return max(1, min(4, max(2, cpus // 2)))


_WORKER_ENV_ALLOWLIST = (
    "PATH",
    "HOME",
    "TMPDIR",
    "LANG",
    "LC_ALL",
    "LD_LIBRARY_PATH",
    "OMP_NUM_THREADS",
    "OPENBLAS_NUM_THREADS",
    "MKL_NUM_THREADS",
    "ORT_LOGGING_LEVEL",
)


def _worker_env() -> dict[str, str]:
    """Minimal environment for the TinyASR worker so service secrets and CREDENTIALS_DIRECTORY are not inherited."""
    env = {k: os.environ[k] for k in _WORKER_ENV_ALLOWLIST if k in os.environ}
    env.setdefault("PATH", "/usr/local/bin:/usr/bin:/bin")
    env.setdefault("LC_ALL", "C.UTF-8")
    return env


class _TinyAsrWorker:
    """Single managed `aipbx-tinyasr worker` subprocess shared across loaded TinyASR models."""

    def __init__(self, binary: str, vad_path: Path, para_path: Path | None):
        self.binary = binary
        self.vad_path = vad_path
        self.para_path = para_path
        self._proc = None
        self._io_lock = threading.Lock()
        self._loaded: dict[str, Path] = {}
        self.last_rss_mb: int = 0
        self._rbuf = b""
        self._stderr_tail: collections.deque[bytes] = collections.deque()
        self._stderr_lock = threading.Lock()

    def _spawn(self) -> None:
        if self._proc is not None and self._proc.poll() is None:
            return
        cmd = [
            self.binary,
            "worker",
            "--vad",
            str(self.vad_path),
            "--threads",
            str(_worker_threads()),
        ]
        if self.para_path is not None and self.para_path.is_file():
            cmd.extend(["--para", str(self.para_path)])
        # Binary pipes read and written with deadlines: a worker that stops reading or answering
        # must not hold _io_lock (and every later STT turn, and "Stop model") for ever.
        self._proc = subprocess.Popen(
            cmd,
            stdin=subprocess.PIPE,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            bufsize=0,
            close_fds=True,
            env=_worker_env(),
        )
        self._rbuf = b""
        with self._stderr_lock:
            self._stderr_tail.clear()
        os.set_blocking(self._proc.stdin.fileno(), False)
        # stderr is drained all the time: left unread, a full pipe (64 KiB) stops the worker.
        threading.Thread(
            target=self._drain_stderr, args=(self._proc.stderr,), name="tinyasr-stderr", daemon=True
        ).start()
        # Re-hydrate any previously loaded models after an unexpected worker crash.
        for mid, mpath in list(self._loaded.items()):
            resp = self._send_raw({"cmd": "load", "model": mid, "path": str(mpath)})
            if not resp.get("ok"):
                log.warning("tinyasr worker failed to reload %s: %s", mid, resp.get("error"))
                self._loaded.pop(mid, None)

    def _drain_stderr(self, pipe) -> None:
        """Reads the worker's stderr until it closes, keeping only the last STDERR_TAIL_BYTES."""
        size = 0
        try:
            while True:
                chunk = pipe.read(8192)
                if not chunk:
                    return
                with self._stderr_lock:
                    self._stderr_tail.append(chunk)
                    size += len(chunk)
                    while size > STDERR_TAIL_BYTES and len(self._stderr_tail) > 1:
                        size -= len(self._stderr_tail.popleft())
        except (OSError, ValueError):
            return
        finally:
            try:
                pipe.close()
            except OSError:
                pass

    def _stderr_text(self) -> str:
        with self._stderr_lock:
            tail = b"".join(self._stderr_tail)[-STDERR_TAIL_BYTES:]
        return tail.decode("utf-8", "replace").strip()[-200:]

    def _write_all(self, proc, data: bytes, deadline: float) -> None:
        fd = proc.stdin.fileno()
        view = memoryview(data)
        while view:
            remaining = deadline - time.monotonic()
            if remaining <= 0:
                raise WorkerTimeout("tinyasr worker stopped reading its input")
            _, writable, _ = select.select([], [fd], [], remaining)
            if not writable:
                continue
            try:
                n = os.write(fd, view)
            except BlockingIOError:
                continue
            view = view[n:]

    def _read_line(self, proc, deadline: float) -> bytes:
        """One reply line (without the newline), or b"" when the worker closed its output."""
        fd = proc.stdout.fileno()
        while b"\n" not in self._rbuf:
            if len(self._rbuf) > MAX_REPLY_BYTES:
                raise RuntimeError("tinyasr worker reply is too long")
            remaining = deadline - time.monotonic()
            if remaining <= 0:
                raise WorkerTimeout("tinyasr worker did not answer in time")
            readable, _, _ = select.select([fd], [], [], remaining)
            if not readable:
                continue
            chunk = os.read(fd, 65536)
            if not chunk:
                return b""
            self._rbuf += chunk
        line, _, self._rbuf = self._rbuf.partition(b"\n")
        return line

    def _send_raw(self, payload: dict, timeout: float | None = None) -> dict:
        proc = self._proc
        if proc is None or proc.poll() is not None or proc.stdin is None or proc.stdout is None:
            raise RuntimeError("tinyasr worker process is not running")
        line = json.dumps(payload, ensure_ascii=False, separators=(",", ":")).encode("utf-8") + b"\n"
        deadline = time.monotonic() + (timeout if timeout is not None else _worker_timeout())
        try:
            self._write_all(proc, line, deadline)
            reply = self._read_line(proc, deadline)
        except WorkerTimeout:
            log.warning("tinyasr worker timed out on %s; killing it", payload.get("cmd"))
            self._kill_unlocked()
            raise
        except OSError as e:
            self._kill_unlocked()
            raise RuntimeError(f"tinyasr worker I/O error: {e}") from None
        except RuntimeError:
            self._kill_unlocked()
            raise
        if not reply:
            try:
                proc.wait(timeout=1)
            except subprocess.TimeoutExpired:
                pass
            stderr_msg = self._stderr_text()
            self._kill_unlocked()
            raise RuntimeError(f"tinyasr worker exited unexpectedly{': ' + stderr_msg if stderr_msg else ''}")
        try:
            data = json.loads(reply.decode("utf-8"))
        except ValueError:
            self._kill_unlocked()
            raise RuntimeError("tinyasr worker returned invalid JSON") from None
        if not isinstance(data, dict):
            raise RuntimeError("tinyasr worker returned unexpected response")
        return data

    def _kill_unlocked(self) -> None:
        proc = self._proc
        self._proc = None
        self._rbuf = b""
        if proc is None:
            return
        # stderr stays with its drain thread, which ends when the process is gone.
        for pipe in (proc.stdin, proc.stdout):
            if pipe is not None:
                try:
                    pipe.close()
                except OSError:
                    pass
        try:
            proc.terminate()
            proc.wait(timeout=3)
        except Exception:  # noqa: BLE001
            try:
                proc.kill()
                proc.wait(timeout=2)
            except Exception:  # noqa: BLE001
                pass

    def load_model(self, model_id: str, model_path: Path) -> int:
        with self._io_lock:
            self._spawn()
            before = self.last_rss_mb
            resp = self._send_raw({"cmd": "load", "model": model_id, "path": str(model_path)})
            if not resp.get("ok"):
                raise RuntimeError(str(resp.get("error") or "failed to load tinyasr model"))
            self._loaded[model_id] = model_path
            rss = int(round(float(resp.get("rss_mb") or 0)))
            self.last_rss_mb = rss
            return max(0, rss - before) if before > 0 else rss

    def unload_model(self, model_id: str) -> bool:
        """Unloads `model_id`; returns True if worker now has zero loaded models and shut down."""
        with self._io_lock:
            self._loaded.pop(model_id, None)
            if self._proc is None or self._proc.poll() is not None:
                self._proc = None
                self.last_rss_mb = 0
                return not self._loaded
            try:
                resp = self._send_raw({"cmd": "unload", "model": model_id})
                self.last_rss_mb = int(round(float(resp.get("rss_mb") or 0)))
            except RuntimeError:
                pass
            if not self._loaded:
                proc = self._proc
                try:
                    if proc is not None and proc.poll() is None:
                        self._send_raw({"cmd": "shutdown"}, timeout=5)
                        proc.wait(timeout=3)
                except Exception:  # noqa: BLE001
                    self._kill_unlocked()
                finally:
                    if proc is not None:
                        for pipe in (proc.stdin, proc.stdout):
                            if pipe is not None:
                                try:
                                    pipe.close()
                                except OSError:
                                    pass
                    self._proc = None
                    self.last_rss_mb = 0
                return True
            return False

    def transcribe(
        self,
        model_id: str,
        wav_bytes: bytes,
        lang: str = "",
        keyterms: tuple[str, ...] | list[str] = (),
        beam: int = 4,
    ) -> dict:
        if len(wav_bytes) > MAX_WAV_BYTES:
            raise ValueError(f"audio exceeds {MAX_WAV_BYTES} byte limit")
        payload = {
            "cmd": "transcribe",
            "model": model_id,
            "lang": str(lang or "").strip(),
            "beam": max(1, min(8, int(beam or 4))),
            "wav_b64": base64.b64encode(wav_bytes).decode("ascii"),
        }
        if keyterms:
            payload["phrases"] = [str(k).strip()[:64] for k in keyterms if str(k).strip()][:32]
        with self._io_lock:
            for attempt in range(2):
                self._spawn()
                try:
                    resp = self._send_raw(payload)
                    if not resp.get("ok"):
                        raise RuntimeError(str(resp.get("error") or "tinyasr transcription failed"))
                    return {
                        "text": str(resp.get("text") or ""),
                        "language": str(resp.get("language") or lang or ""),
                        "audio_seconds": float(resp.get("audio_seconds") or 0.0),
                        "elapsed_ms": int(resp.get("elapsed_ms") or 0),
                        "realtime_factor": float(resp.get("realtime_factor") or 0.0),
                        "words_count": int(resp.get("words_count") or 0),
                    }
                except WorkerTimeout:
                    raise
                except RuntimeError:
                    if attempt == 0 and model_id in self._loaded:
                        continue
                    raise


def shutdown_worker() -> None:
    """Shuts down any running global TinyASR worker (called on service exit or test teardown)."""
    global _worker
    with _worker_lock:
        w, _worker = _worker, None
    if w is not None:
        with w._io_lock:
            w._loaded.clear()
            w._kill_unlocked()


class TinyAsrBackend:
    """Backend for TelegramMessenger/TinyASR models (kind='stt').

    spec.source = {
        "repo": "TelegramMessenger/TinyASR",
        "revision": "<40-char commit>",
        "model": {
            "path": "models/tr-az.tzf.gz",
            "gz_bytes": 31313496,
            "gz_sha256": "...",
            "raw_sha256": "...",   # optional for dynamically added catalog models
        },
    }
    """

    def __init__(self, spec, data_dir):
        self.spec = spec
        self.models_dir = Path(data_dir) / "models"
        self.dir = self.models_dir / spec.id
        self.shared_dir = self.models_dir / SHARED_DIR
        self._loaded = False
        self.memory_mb = 0

    # ---- paths -----------------------------------------------------------

    @property
    def vad_path(self) -> Path:
        return self.shared_dir / "silero_vad.onnx"

    @property
    def para_path(self) -> Path:
        return self.shared_dir / "tinypar.tpar"

    @property
    def model_path(self) -> Path:
        return self.dir / "model.tzf"

    @property
    def sha_path(self) -> Path:
        return self.dir / "model.sha256"

    def _other_tinyasr_dirs(self) -> list[str]:
        users = []
        try:
            entries = list(self.models_dir.iterdir())
        except OSError:
            return users
        for d in entries:
            if d.name != SHARED_DIR.parts[0] and (d / "model.tzf").is_file():
                users.append(d.name)
        return sorted(users)

    def installed(self) -> bool:
        return (
            self.model_path.is_file()
            and self.sha_path.is_file()
            and self.vad_path.is_file()
            and self.para_path.is_file()
        )

    def disk_bytes(self) -> int:
        total = 0
        for p in (self.model_path, self.sha_path):
            if p.is_file():
                total += p.stat().st_size
        users = self._other_tinyasr_dirs()
        if users and users[0] == self.spec.id:
            for p in (self.vad_path, self.para_path):
                if p.is_file():
                    total += p.stat().st_size
        return total

    # ---- download --------------------------------------------------------

    def _download_gz_to(
        self,
        repo: str,
        revision: str,
        rel_path: str,
        gz_bytes: int,
        gz_sha256: str,
        target: Path,
        max_raw_bytes: int,
        expected_raw_sha: str,
        progress,
        state: dict,
    ) -> str:
        if expected_raw_sha and target.is_file() and _sha256(target) == expected_raw_sha:
            state["done"] += gz_bytes
            progress(min(99, 100 * state["done"] // state["total"]))
            return expected_raw_sha
        target.parent.mkdir(parents=True, exist_ok=True)
        gz_part = target.with_name(f"{target.name}.{self.spec.id}.gz.part")
        raw_part = target.with_name(f"{target.name}.{self.spec.id}.raw.part")
        url = f"{hf.HUB}/{repo}/resolve/{revision}/{rel_path}"
        max_gz = max(int(gz_bytes or 0) + 4096, 1024 * 1024)
        try:
            def _step(n):
                state["done"] += n
                progress(min(99, 100 * state["done"] // state["total"]))

            with hf.open_download(url) as resp:
                hf.stream_to_file(resp, gz_part, max_bytes=max_gz, on_chunk=_step)
            got_gz = _sha256(gz_part)
            if got_gz != gz_sha256:
                raise RuntimeError(f"{rel_path}: checksum mismatch ({got_gz[:12]}…), not loaded")
            raw_sha = _gunzip_bounded(gz_part, raw_part, max_raw_bytes)
            if expected_raw_sha and raw_sha != expected_raw_sha:
                raise RuntimeError(f"{target.name}: decompressed checksum mismatch ({raw_sha[:12]}…)")
            with _shared_fs_lock:
                os.replace(raw_part, target)
            return raw_sha
        finally:
            gz_part.unlink(missing_ok=True)
            raw_part.unlink(missing_ok=True)

    def download(self, progress) -> None:
        src = self.spec.source
        repo = src.get("repo", TINYASR_REPO)
        revision = src.get("revision", TINYASR_REVISION)
        model_info = src["model"]
        total = max(1, int(model_info.get("gz_bytes") or 1) + SHARED_VAD["gz_bytes"] + SHARED_PARA["gz_bytes"])
        state = {"done": 0, "total": total}
        self.dir.mkdir(parents=True, exist_ok=True)
        self.shared_dir.mkdir(parents=True, exist_ok=True)

        self._download_gz_to(
            TINYASR_REPO,
            TINYASR_REVISION,
            SHARED_VAD["path"],
            SHARED_VAD["gz_bytes"],
            SHARED_VAD["gz_sha256"],
            self.vad_path,
            SHARED_VAD["max_raw_bytes"],
            SHARED_VAD["raw_sha256"],
            progress,
            state,
        )
        self._download_gz_to(
            TINYASR_REPO,
            TINYASR_REVISION,
            SHARED_PARA["path"],
            SHARED_PARA["gz_bytes"],
            SHARED_PARA["gz_sha256"],
            self.para_path,
            SHARED_PARA["max_raw_bytes"],
            SHARED_PARA["raw_sha256"],
            progress,
            state,
        )
        raw_sha = self._download_gz_to(
            repo,
            revision,
            model_info["path"],
            int(model_info.get("gz_bytes") or 0),
            model_info["gz_sha256"],
            self.model_path,
            MAX_TZF_RAW_BYTES,
            str(model_info.get("raw_sha256") or ""),
            progress,
            state,
        )
        tmp_sha = self.sha_path.with_suffix(".sha256.tmp")
        tmp_sha.write_text(raw_sha + "\n", encoding="ascii")
        os.replace(tmp_sha, self.sha_path)
        progress(100)

    def delete_files(self) -> None:
        self.unload()
        with _shared_fs_lock:
            shutil.rmtree(self.dir, ignore_errors=True)
            if not self._other_tinyasr_dirs():
                shutil.rmtree(self.shared_dir, ignore_errors=True)
                try:
                    self.shared_dir.parent.rmdir()
                except OSError:
                    pass

    # ---- memory ----------------------------------------------------------

    def _verify_files(self) -> None:
        if not self.vad_path.is_file() or _sha256(self.vad_path) != SHARED_VAD["raw_sha256"]:
            raise RuntimeError("silero_vad.onnx: missing or checksum mismatch, download the model again")
        if not self.para_path.is_file() or _sha256(self.para_path) != SHARED_PARA["raw_sha256"]:
            raise RuntimeError("tinypar.tpar: missing or checksum mismatch, download the model again")
        if not self.model_path.is_file() or not self.sha_path.is_file():
            raise RuntimeError("model.tzf: missing, download the model again")
        expected_raw = str(self.spec.source.get("model", {}).get("raw_sha256") or "").strip()
        recorded = self.sha_path.read_text(encoding="ascii").strip()
        if expected_raw and recorded != expected_raw:
            raise RuntimeError("model.tzf: checksum record mismatch, download the model again")
        target_sha = expected_raw or recorded
        if len(target_sha) != 64 or _sha256(self.model_path) != target_sha:
            raise RuntimeError("model.tzf: checksum mismatch, download the model again")

    def _get_worker(self) -> _TinyAsrWorker:
        global _worker
        binary = tinyasr_binary()
        if not binary:
            raise RuntimeError("aipbx-tinyasr binary is not installed (run Install Runtime)")
        with _worker_lock:
            if _worker is None or _worker.binary != binary or _worker.vad_path != self.vad_path:
                if _worker is not None:
                    with _worker._io_lock:
                        _worker._loaded.clear()
                        _worker._kill_unlocked()
                _worker = _TinyAsrWorker(binary, self.vad_path, self.para_path)
            return _worker

    def load(self) -> None:
        self._verify_files()
        worker = self._get_worker()
        self.memory_mb = worker.load_model(self.spec.id, self.model_path)
        self._loaded = True

    def unload(self) -> None:
        global _worker
        if not self._loaded:
            return
        self._loaded = False
        self.memory_mb = 0
        with _worker_lock:
            w = _worker
        if w is not None:
            empty = w.unload_model(self.spec.id)
            if empty:
                with _worker_lock:
                    if _worker is w:
                        _worker = None

    # ---- inference -------------------------------------------------------

    def transcribe(
        self,
        wav_bytes: bytes,
        lang: str = "",
        keyterms: tuple[str, ...] | list[str] = (),
        beam: int = 4,
    ) -> dict:
        if not self._loaded:
            raise RuntimeError("model not loaded")
        with _worker_lock:
            w = _worker
        if w is None:
            raise RuntimeError("tinyasr worker not running")
        return w.transcribe(self.spec.id, wav_bytes, lang=lang, keyterms=keyterms, beam=beam)
