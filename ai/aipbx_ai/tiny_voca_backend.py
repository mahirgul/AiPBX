"""tiny-voca-de v0.2.0 voices (engines/tiny_voca.py) as models of the local AI service.

Both German voices (`tiny-voca-de-f` -> `DE-F`, `tiny-voca-de-m` -> `DE-M`)
share the single 19.7 MB Apache-2.0 ONNX release from marselnenaj/tiny-voca-de:

    $AIPBX_AI_DATA/models/_shared/tiny-voca/<sha256>.onnx   shared ONNX model
    $AIPBX_AI_DATA/models/_shared/tiny-voca/<sha256>.json   shared metadata
    $AIPBX_AI_DATA/models/<id>/model.ref                    SHA-256 reference
"""
import threading
from pathlib import Path

from . import hf
from .shared_voice_backend import SharedVoiceBackend

RELEASE_URL = "https://github.com/marselnenaj/tiny-voca-de/releases/download/"
SHARED_DIR = Path("_shared") / "tiny-voca"
REF_FILE = "model.ref"
WARMUP_TEXT = "Hallo."

_shared_lock = threading.Lock()
_engine_lock = threading.Lock()
_engines = {}   # model sha -> {"voice": TinyVocaVoice, "users": set[str], "lock": Lock}


class TinyVocaBackend(SharedVoiceBackend):
    """spec.source = {"release": "v0.2.0", "voice_name": "DE-F"|"DE-M",
    "model"|"meta": {"file": <release asset>, "sha256": ..., "bytes": ...}}."""

    SHARED_DIR = SHARED_DIR
    REF_FILE = REF_FILE
    WARMUP_TEXT = WARMUP_TEXT
    SHARED_LOCK = _shared_lock
    ENGINE_LOCK = _engine_lock
    ENGINES = _engines

    @property
    def meta_sha(self):
        return self.spec.source["meta"]["sha256"]

    @property
    def meta_path(self):
        return self.shared_dir / f"{self.meta_sha}.json"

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
        url = RELEASE_URL + self.spec.source["release"] + "/" + entry["file"]
        return self._fetch_checked(
            url=url,
            sha256=entry["sha256"],
            label=entry["file"],
            target=target,
            progress=progress,
            done=done,
            total=total,
            max_bytes=int(entry.get("bytes") or 0),
            open_fn=hf.open_github_download,
            shared_commit=True,
        )

    def download(self, progress):
        src = self.spec.source
        total = max(1, src["model"]["bytes"] + src["meta"]["bytes"])
        self._claim_shared_model()
        done = self._fetch(src["model"], self.model_path, progress, 0, total)
        done = self._fetch(src["meta"], self.meta_path, progress, done, total)
        progress(100)

    def delete_files(self):
        self._delete_voice_and_unreferenced_shared(
            shared_paths=(self.model_path, self.meta_path),
            part_globs=(f"{self.model_sha}.*.part", f"{self.meta_sha}.*.part"),
        )

    def load(self):
        import numpy as np

        from .engines.piper import espeak_available
        from .engines.tiny_voca import TinyVocaVoice

        if not espeak_available():
            raise RuntimeError("espeak-ng is not installed (install the runtime again)")
        self._verify_checksums(((self.model_path, self.model_sha), (self.meta_path, self.meta_sha)))
        name = self.spec.source["voice_name"]
        with _engine_lock:
            shared = _engines.get(self.model_sha)
            if shared is None:
                voice = TinyVocaVoice(str(self.model_path), str(self.meta_path))
                shared = _engines[self.model_sha] = {"voice": voice, "users": set(), "lock": threading.Lock()}
            shared["users"].add(self.spec.id)
            self._np, self._voice, self._voice_lock = np, shared["voice"], shared["lock"]
        self._warmup_or_unload(name)
