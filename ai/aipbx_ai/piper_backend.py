"""Piper voices (engines/piper.py) as models of the local AI service.

Each catalogue entry names one voice of the Hugging Face repository
rhasspy/piper-voices at a pinned revision, with the SHA-256 of its two files
(`<voice>.onnx` and `<voice>.onnx.json`). They are downloaded into
$AIPBX_AI_DATA/models/<id>/ as voice.onnx and voice.onnx.json and checked
before every load. Phonemes come from the espeak-ng program (apt package,
installed with the runtime); Chinese "pinyin" voices use pypinyin instead
(a pip package in requirements.txt).
"""
import gc
import hashlib
import json
import os
import re
import shutil
from pathlib import Path

from . import hf

REPO_URL = "https://huggingface.co/rhasspy/piper-voices/resolve/"
WARMUP_TEXT = "Hallo."
LOCAL_NAMES = {".onnx": "voice.onnx", ".onnx.json": "voice.onnx.json"}
_REPO_RE = re.compile(r"^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$")
_REV_RE = re.compile(r"^[0-9a-fA-F]{6,64}$")
_SHA_RE = re.compile(r"^[0-9a-f]{64}$")
_REMOTE_RE = re.compile(r"^[A-Za-z0-9_./-]+$")


def _sha256(path):
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for block in iter(lambda: f.read(1 << 20), b""):
            h.update(block)
    return h.hexdigest()


def _local_name(remote):
    return LOCAL_NAMES[".onnx.json"] if remote.endswith(".onnx.json") else LOCAL_NAMES[".onnx"]


class PiperBackend:
    """spec.source = {"revision": ..., "files": {"<path in repo>": "<sha256>", ...}, "speaker": optional}."""

    def __init__(self, spec, data_dir):
        self.spec = spec
        self.dir = Path(data_dir) / "models" / spec.id
        self._voice = None
        self._np = None

    def _files(self):
        return {_local_name(remote): (remote, sha) for remote, sha in self.spec.source["files"].items()}

    def installed(self):
        return all((self.dir / name).is_file() for name in self._files())

    def disk_bytes(self):
        return sum((self.dir / n).stat().st_size for n in self._files() if (self.dir / n).is_file())

    def download(self, progress):
        self.dir.mkdir(parents=True, exist_ok=True)
        total = max(1, self.spec.download_mb * 1024 * 1024)
        max_file_bytes = max(32 * 1024 * 1024, self.spec.download_mb * 2 * 1024 * 1024)
        done = 0
        repo = str(self.spec.source.get("repo", "rhasspy/piper-voices"))
        revision = str(self.spec.source.get("revision", ""))
        if not _REPO_RE.match(repo) or ".." in repo or not _REV_RE.match(revision):
            raise RuntimeError("invalid Piper model source metadata")
        base = f"https://huggingface.co/{repo}/resolve/{revision}/"
        for name, (remote, sha) in self._files().items():
            if not _REMOTE_RE.match(remote) or ".." in remote or remote.startswith("/") or not _SHA_RE.match(str(sha)):
                raise RuntimeError("invalid Piper file metadata")
            target = self.dir / name
            if target.is_file() and _sha256(target) == sha:
                done += target.stat().st_size
                continue
            part = self.dir / (name + ".part")
            try:
                def _step(n):
                    nonlocal done
                    done += n
                    progress(min(99, 100 * done // total))

                with hf.open_download(base + remote) as resp:
                    hf.stream_to_file(resp, part, max_bytes=max_file_bytes, on_chunk=_step)
                got = _sha256(part)
                if got != sha:
                    raise RuntimeError(f"{remote.rsplit('/', 1)[-1]}: checksum mismatch ({got[:12]}…), not loaded")
                os.replace(part, target)
            except BaseException:
                part.unlink(missing_ok=True)
                raise
        progress(100)

    def delete_files(self):
        self.unload()
        shutil.rmtree(self.dir, ignore_errors=True)

    def load(self):
        import numpy as np

        from .engines.piper import PiperVoice, espeak_available

        with open(self.dir / "voice.onnx.json", encoding="utf-8") as f:
            phoneme_type = json.load(f).get("phoneme_type", "espeak")
        if phoneme_type != "pinyin" and not espeak_available():
            raise RuntimeError("espeak-ng is not installed (install the runtime again)")
        for name, (_remote, sha) in self._files().items():
            if _sha256(self.dir / name) != sha:
                raise RuntimeError(f"{name}: checksum mismatch, download the model again")
        voice = PiperVoice(str(self.dir / "voice.onnx"), str(self.dir / "voice.onnx.json"))
        warmup = "你好。" if phoneme_type == "pinyin" else WARMUP_TEXT
        voice.say(warmup, sample_rate=8000, speaker=self.spec.source.get("speaker"))
        self._np, self._voice = np, voice

    def unload(self):
        if self._voice is not None:
            self._voice = None
            gc.collect()

    tts_options = True      # takes the voice settings: speaker and pause

    def speakers(self):
        """[{"id": number or name, "name": label}] of a voice with several speakers, else []."""
        v = self._voice
        if v is None or v.num_speakers <= 1:
            return []
        if v.speaker_id_map:
            return [{"id": k, "name": k} for k in v.speaker_id_map]
        return [{"id": i, "name": str(i)} for i in range(v.num_speakers)]

    def synthesize(self, text, speed, sample_rate, on_first_audio=None, speaker=None, pause=1.0):
        voice, np = self._voice, self._np
        if voice is None:
            raise RuntimeError("model not loaded")
        if speaker is None:
            speaker = self.spec.source.get("speaker")
        try:
            voice.speaker_id(speaker)
        except (ValueError, KeyError):
            speaker = self.spec.source.get("speaker")   # a saved speaker this voice does not have
        audio = voice.say(text, speed=speed, sample_rate=sample_rate, on_first_audio=on_first_audio,
                          speaker=speaker, pause=pause)
        return (np.clip(audio, -1.0, 1.0) * 32767.0).round().astype("<i2").tobytes()
