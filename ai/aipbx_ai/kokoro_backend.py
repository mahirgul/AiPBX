"""Kokoro-82M voices (engines/kokoro.py) as models of the local AI service.

Every catalogue entry is one voice of the Hugging Face repository
onnx-community/Kokoro-82M-v1.0-ONNX at a pinned revision. All voices run on
the same model file, so it is stored once:

    $AIPBX_AI_DATA/models/_shared/kokoro/<sha256>.onnx    the model (shared)
    $AIPBX_AI_DATA/models/<id>/voice.bin                  the voice pack
    $AIPBX_AI_DATA/models/<id>/tokenizer.json             the phoneme vocabulary
    $AIPBX_AI_DATA/models/<id>/model.ref                  SHA-256 of the model it uses
"""
import threading
from pathlib import Path

from . import hf
from .shared_voice_backend import SharedVoiceBackend

REPO_URL = "https://huggingface.co/onnx-community/Kokoro-82M-v1.0-ONNX/resolve/"
SHARED_DIR = Path("_shared") / "kokoro"
WARMUP_TEXT = "Hello."
VOICE_FILE, CONFIG_FILE, REF_FILE = "voice.bin", "tokenizer.json", "model.ref"

_shared_lock = threading.Lock()   # model.ref files and the shared model file
_engine_lock = threading.Lock()   # _engines
_engines = {}                     # model sha -> {"voice": KokoroVoice, "users": {model ids}, "lock": Lock}


class KokoroBackend(SharedVoiceBackend):
    """spec.source = {"revision": ..., "voice_name": "af_heart",
    "model"|"voice"|"config": {"path": <path in repo>, "sha256": ..., "bytes": ...}}."""

    SHARED_DIR = SHARED_DIR
    REF_FILE = REF_FILE
    WARMUP_TEXT = WARMUP_TEXT
    SHARED_LOCK = _shared_lock
    ENGINE_LOCK = _engine_lock
    ENGINES = _engines

    def _own_files(self):
        src = self.spec.source
        return {VOICE_FILE: src["voice"], CONFIG_FILE: src["config"]}

    def installed(self):
        return (
            all((self.dir / n).is_file() for n in self._own_files())
            and (self.dir / REF_FILE).is_file()
            and self.model_path.is_file()
        )

    def disk_bytes(self):
        """Own files, plus the shared model for the first installed voice using it."""
        total = sum(
            (self.dir / n).stat().st_size
            for n in (*self._own_files(), REF_FILE)
            if (self.dir / n).is_file()
        )
        if self.installed() and self.model_path.is_file():
            first = next(
                (u for u in self._users(self.model_sha) if (self.models_dir / u / VOICE_FILE).is_file()),
                None,
            )
            if first == self.spec.id:
                total += self.model_path.stat().st_size
        return total

    def _fetch(self, entry, target, progress, done, total, *, shared_commit=False):
        url = REPO_URL + self.spec.source["revision"] + "/" + entry["path"]
        raw_bytes = int(entry.get("bytes") or 0)
        max_bytes = max(64 * 1024, raw_bytes * 2) if raw_bytes > 0 else 512 * 1024 * 1024
        return self._fetch_checked(
            url=url,
            sha256=entry["sha256"],
            label=entry["path"].rsplit("/", 1)[-1],
            target=target,
            progress=progress,
            done=done,
            total=total,
            max_bytes=max_bytes,
            open_fn=hf.open_download,
            shared_commit=shared_commit,
        )

    def download(self, progress):
        src = self.spec.source
        total = max(1, sum(e["bytes"] for e in (src["model"], src["voice"], src["config"])))
        self._claim_shared_model()
        done = self._fetch(src["model"], self.model_path, progress, 0, total, shared_commit=True)
        for name, entry in self._own_files().items():
            done = self._fetch(entry, self.dir / name, progress, done, total)
        progress(100)

    def delete_files(self):
        self._delete_voice_and_unreferenced_shared(
            shared_paths=(self.model_path,),
            part_globs=(f"{self.model_sha}.onnx.*.part",),
        )

    def load(self):
        import numpy as np

        from .engines.kokoro import KokoroVoice
        from .engines.piper import espeak_available

        if not espeak_available():
            raise RuntimeError("espeak-ng is not installed (install the runtime again)")
        checks = [(self.model_path, self.model_sha)]
        checks += [(self.dir / n, e["sha256"]) for n, e in self._own_files().items()]
        self._verify_checksums(checks)
        name = self.spec.source["voice_name"]
        pack = str(self.dir / VOICE_FILE)
        with _engine_lock:
            shared = _engines.get(self.model_sha)
            if shared is None:
                voice = KokoroVoice(str(self.model_path), {name: pack}, str(self.dir / CONFIG_FILE))
                shared = _engines[self.model_sha] = {"voice": voice, "users": set(), "lock": threading.Lock()}
            else:
                with shared["lock"]:
                    shared["voice"].add_voice(name, pack)
            shared["users"].add(self.spec.id)
            self._np, self._voice, self._voice_lock = np, shared["voice"], shared["lock"]
        self._warmup_or_unload(name)

    def _on_voice_still_shared(self, shared):
        with shared["lock"]:
            shared["voice"].remove_voice(self.spec.source["voice_name"])
