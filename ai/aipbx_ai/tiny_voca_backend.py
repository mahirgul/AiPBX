"""tiny-voca-de v0.2.0 voices (engines/tiny_voca.py) as models of the local AI service.

Both German voices (`tiny-voca-de-f` -> `DE-F`, `tiny-voca-de-m` -> `DE-M`)
share the single 19.7 MB Apache-2.0 ONNX release from marselnenaj/tiny-voca-de:

    $AIPBX_AI_DATA/models/_shared/tiny-voca/<sha256>.onnx   shared ONNX model
    $AIPBX_AI_DATA/models/_shared/tiny-voca/<sha256>.json   shared metadata
    $AIPBX_AI_DATA/models/<id>/model.ref                    SHA-256 reference

The shared model files are verified by SHA-256 after download and before every
load, counted once in disk usage, shared in memory across running voices, and
deleted automatically when the last voice referencing them is removed.
"""
import gc
import hashlib
import os
import shutil
import threading
from pathlib import Path

from . import hf

RELEASE_URL = "https://github.com/marselnenaj/tiny-voca-de/releases/download/"
SHARED_DIR = Path("_shared") / "tiny-voca"
REF_FILE = "model.ref"
WARMUP_TEXT = "Hallo."

_shared_lock = threading.Lock()
_engine_lock = threading.Lock()
_engines = {}   # model sha -> {"voice": TinyVocaVoice, "users": set[str], "lock": Lock}


def _sha256(path):
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for block in iter(lambda: f.read(1 << 20), b""):
            h.update(block)
    return h.hexdigest()


class TinyVocaBackend:
    """spec.source = {"release": "v0.2.0", "voice_name": "DE-F"|"DE-M",
    "model"|"meta": {"file": <release asset>, "sha256": ..., "bytes": ...}}."""

    def __init__(self, spec, data_dir):
        self.spec = spec
        self.models_dir = Path(data_dir) / "models"
        self.dir = self.models_dir / spec.id
        self.shared_dir = self.models_dir / SHARED_DIR
        self._voice = None
        self._voice_lock = None
        self._np = None

    # ---- files -----------------------------------------------------------

    @property
    def model_sha(self):
        return self.spec.source["model"]["sha256"]

    @property
    def meta_sha(self):
        return self.spec.source["meta"]["sha256"]

    @property
    def model_path(self):
        return self.shared_dir / f"{self.model_sha}.onnx"

    @property
    def meta_path(self):
        return self.shared_dir / f"{self.meta_sha}.json"

    def _users(self, sha):
        users = []
        try:
            entries = list(self.models_dir.iterdir())
        except OSError:
            return users
        for d in entries:
            try:
                if d.name != SHARED_DIR.parts[0] and (d / REF_FILE).read_text().strip() == sha:
                    users.append(d.name)
            except OSError:
                continue
        return sorted(users)

    def installed(self):
        return (self.dir / REF_FILE).is_file() and self.model_path.is_file() and self.meta_path.is_file()

    def disk_bytes(self):
        total = (self.dir / REF_FILE).stat().st_size if (self.dir / REF_FILE).is_file() else 0
        if self.installed():
            first = next((u for u in self._users(self.model_sha)), None)
            if first == self.spec.id:
                for p in (self.model_path, self.meta_path):
                    if p.is_file():
                        total += p.stat().st_size
        return total

    def _fetch(self, entry, target, progress, done, total):
        if target.is_file() and _sha256(target) == entry["sha256"]:
            return done + target.stat().st_size
        part = target.with_name(f"{target.name}.{self.spec.id}.part")
        url = RELEASE_URL + self.spec.source["release"] + "/" + entry["file"]
        max_bytes = int(entry.get("bytes") or 0)
        try:
            def _step(n):
                nonlocal done
                done += n
                progress(min(99, 100 * done // total))

            with hf.open_github_download(url) as resp:
                hf.stream_to_file(resp, part, max_bytes=max_bytes, on_chunk=_step)
            got = _sha256(part)
            if got != entry["sha256"]:
                raise RuntimeError(f"{entry['file']}: checksum mismatch ({got[:12]}…), not loaded")
            with _shared_lock:
                if (self.dir / REF_FILE).is_file():
                    self.shared_dir.mkdir(parents=True, exist_ok=True)
                    os.replace(part, target)
        finally:
            part.unlink(missing_ok=True)
        return done

    def download(self, progress):
        src = self.spec.source
        self.dir.mkdir(parents=True, exist_ok=True)
        total = max(1, src["model"]["bytes"] + src["meta"]["bytes"])
        done = 0
        with _shared_lock:
            (self.dir / REF_FILE).write_text(self.model_sha + "\n")
            self.shared_dir.mkdir(parents=True, exist_ok=True)
        done = self._fetch(src["model"], self.model_path, progress, done, total)
        done = self._fetch(src["meta"], self.meta_path, progress, done, total)
        progress(100)

    def delete_files(self):
        self.unload()
        with _shared_lock:
            shutil.rmtree(self.dir, ignore_errors=True)
            if not self._users(self.model_sha):
                self.model_path.unlink(missing_ok=True)
                self.meta_path.unlink(missing_ok=True)
                for leftover in self.shared_dir.glob(f"{self.model_sha}.*.part"):
                    leftover.unlink(missing_ok=True)
                for leftover in self.shared_dir.glob(f"{self.meta_sha}.*.part"):
                    leftover.unlink(missing_ok=True)
                for d in (self.shared_dir, self.shared_dir.parent):
                    try:
                        d.rmdir()
                    except OSError:
                        pass

    # ---- memory ----------------------------------------------------------

    def load(self):
        import numpy as np

        from .engines.piper import espeak_available
        from .engines.tiny_voca import TinyVocaVoice

        if not espeak_available():
            raise RuntimeError("espeak-ng is not installed (install the runtime again)")
        for path, sha in ((self.model_path, self.model_sha), (self.meta_path, self.meta_sha)):
            if not path.is_file() or _sha256(path) != sha:
                raise RuntimeError(f"{path.name}: missing or checksum mismatch, download the model again")
        name = self.spec.source["voice_name"]
        with _engine_lock:
            shared = _engines.get(self.model_sha)
            if shared is None:
                voice = TinyVocaVoice(str(self.model_path), str(self.meta_path))
                shared = _engines[self.model_sha] = {"voice": voice, "users": set(), "lock": threading.Lock()}
            shared["users"].add(self.spec.id)
            self._np, self._voice, self._voice_lock = np, shared["voice"], shared["lock"]
        try:
            with self._voice_lock:
                self._voice.say(WARMUP_TEXT, sample_rate=8000, voice=name)
        except Exception:
            self.unload()
            raise

    def unload(self):
        if self._voice is None:
            return
        with _engine_lock:
            shared = _engines.get(self.model_sha)
            if shared is not None:
                shared["users"].discard(self.spec.id)
                if not shared["users"]:
                    del _engines[self.model_sha]
            self._voice = None
            self._voice_lock = None
        gc.collect()

    # ---- inference -------------------------------------------------------

    tts_options = True      # supports speed and sentence pause settings

    def synthesize(self, text, speed, sample_rate, on_first_audio=None, speaker=None, pause=1.0):
        voice, lock, np = self._voice, self._voice_lock, self._np
        if voice is None:
            raise RuntimeError("model not loaded")
        with lock if lock is not None else _engine_lock:
            audio = voice.say(
                text,
                speed=speed,
                sample_rate=sample_rate,
                on_first_audio=on_first_audio,
                voice=self.spec.source["voice_name"],
                pause=pause,
            )
        return (np.clip(audio, -1.0, 1.0) * 32767.0).round().astype("<i2").tobytes()
