"""Shared ONNX voice backend base (Layer 2: Kokoro-82M and tiny-voca-de).

Handles reference-counted `model.ref` tracking across sibling voices that share
large ONNX weights under `models/_shared/<family>/`, SHA-256 verified downloads,
in-memory session pooling, warm-up rollback, and 16-bit PCM synthesis.
"""
import gc
import os
import shutil
from pathlib import Path

from . import hf
from .fsutil import sha256_file


class SharedVoiceBackend:
    SHARED_DIR = Path("_shared")
    REF_FILE = "model.ref"
    WARMUP_TEXT = "Hello."
    SHARED_LOCK = None
    ENGINE_LOCK = None
    ENGINES = None

    tts_options = True

    def __init__(self, spec, data_dir):
        self.spec = spec
        self.models_dir = Path(data_dir) / "models"
        self.dir = self.models_dir / spec.id
        self.shared_dir = self.models_dir / self.SHARED_DIR
        self._voice = None
        self._voice_lock = None
        self._np = None

    @property
    def model_sha(self):
        return self.spec.source["model"]["sha256"]

    @property
    def model_path(self):
        return self.shared_dir / f"{self.model_sha}.onnx"

    def _users(self, sha):
        """Sorted voice IDs whose `model.ref` points to `sha`."""
        users = []
        try:
            entries = list(self.models_dir.iterdir())
        except OSError:
            return users
        shared_root = self.SHARED_DIR.parts[0]
        for d in entries:
            try:
                if d.name != shared_root and (d / self.REF_FILE).read_text().strip() == sha:
                    users.append(d.name)
            except OSError:
                continue
        return sorted(users)

    def _claim_shared_model(self):
        self.dir.mkdir(parents=True, exist_ok=True)
        with self.SHARED_LOCK:
            (self.dir / self.REF_FILE).write_text(self.model_sha + "\n")
            self.shared_dir.mkdir(parents=True, exist_ok=True)

    def _fetch_checked(
        self,
        *,
        url,
        sha256,
        label,
        target,
        progress,
        done,
        total,
        max_bytes,
        open_fn,
        shared_commit=False,
    ):
        if target.is_file() and sha256_file(target) == sha256:
            return done + target.stat().st_size
        part = target.with_name(f"{target.name}.{self.spec.id}.part")
        try:
            def _step(n):
                nonlocal done
                done += n
                progress(min(99, 100 * done // total))

            with open_fn(url) as resp:
                hf.stream_to_file(resp, part, max_bytes=max_bytes, on_chunk=_step)
            got = sha256_file(part)
            if got != sha256:
                raise RuntimeError(f"{label}: checksum mismatch ({got[:12]}…), not loaded")
            if shared_commit:
                with self.SHARED_LOCK:
                    if (self.dir / self.REF_FILE).is_file():
                        self.shared_dir.mkdir(parents=True, exist_ok=True)
                        os.replace(part, target)
            else:
                os.replace(part, target)
        finally:
            part.unlink(missing_ok=True)
        return done

    def _delete_voice_and_unreferenced_shared(self, shared_paths, part_globs):
        self.unload()
        with self.SHARED_LOCK:
            shutil.rmtree(self.dir, ignore_errors=True)
            if not self._users(self.model_sha):
                for p in shared_paths:
                    p.unlink(missing_ok=True)
                for pat in part_globs:
                    for leftover in self.shared_dir.glob(pat):
                        leftover.unlink(missing_ok=True)
                for d in (self.shared_dir, self.shared_dir.parent):
                    try:
                        d.rmdir()
                    except OSError:
                        pass

    @staticmethod
    def _verify_checksums(checks):
        for path, sha in checks:
            if not path.is_file() or sha256_file(path) != sha:
                raise RuntimeError(f"{path.name}: missing or checksum mismatch, download the model again")

    def _warmup_or_unload(self, voice_name):
        try:
            with self._voice_lock:
                self._voice.say(self.WARMUP_TEXT, sample_rate=8000, voice=voice_name)
        except Exception:
            self.unload()
            raise

    def _on_voice_still_shared(self, shared):
        """Hook when other voices still use the shared engine during unload()."""

    def unload(self):
        if self._voice is None:
            return
        with self.ENGINE_LOCK:
            shared = self.ENGINES.get(self.model_sha)
            if shared is not None:
                shared["users"].discard(self.spec.id)
                if shared["users"]:
                    self._on_voice_still_shared(shared)
                else:
                    del self.ENGINES[self.model_sha]
            self._voice = None
            self._voice_lock = None
        gc.collect()

    def synthesize(self, text, speed, sample_rate, on_first_audio=None, speaker=None, pause=1.0):
        voice, lock, np = self._voice, self._voice_lock, self._np
        if voice is None:
            raise RuntimeError("model not loaded")
        with lock if lock is not None else self.ENGINE_LOCK:
            audio = voice.say(
                text,
                speed=speed,
                sample_rate=sample_rate,
                on_first_audio=on_first_audio,
                voice=self.spec.source["voice_name"],
                pause=pause,
            )
        return (np.clip(audio, -1.0, 1.0) * 32767.0).round().astype("<i2").tobytes()
