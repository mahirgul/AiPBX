"""Model registry and the state machine of every model.

A model is a ModelSpec (what the portal shows) plus a backend class that
knows how to download, load, run and delete it. Adding a model means adding
a ModelSpec to REGISTRY and, for a new kind of model, a backend class with
the same methods as ema.EmaLightningBackend:

    installed() -> bool          all files are on disk
    disk_bytes() -> int          bytes the model's files use
    download(progress)           fetch the files; progress(percent 0..100)
    load()                       load into memory (slow; runs in a thread)
    unload()                     drop it from memory
    delete_files()               remove the files from disk
    synthesize(text, speed, sample_rate, on_first_audio=None) -> bytes
                                 (kind "tts" only) 16-bit LE mono PCM

States: absent -> downloading -> loading -> ready. "installed" = files on
disk, not in memory (stopped); "error" keeps the last failure until the next
install. An administrator runs (load) and stops (unload) installed models;
the choice is kept in $AIPBX_AI_DATA/state.json, so a restart brings back the
models that were running. Downloads stop at the disk limit
(AIPBX_AI_DISK_LIMIT_MB, default 5120).
Each model runs one job at a time (its lock); at most MAX_WAITING requests
may wait for it, more get ServiceBusy (HTTP 503).
"""
import json
import logging
import os
import shutil
import threading
import time
from dataclasses import dataclass, field
from pathlib import Path

from . import sysinfo
from .ema import EmaLightningBackend
from .kokoro_backend import KokoroBackend
from .piper_backend import PiperBackend
from .tiny_voca_backend import TinyVocaBackend
from .tinyasr_backend import (
    TINYASR_HOMEPAGE,
    TINYASR_LICENSE_URL,
    TINYASR_REPO,
    TINYASR_REVISION,
    TinyAsrBackend,
)
from .onnx_models import SileroBackend, SmartTurnBackend

log = logging.getLogger("aipbx_ai.models")

MAX_WAITING = 4

ABSENT, DOWNLOADING, INSTALLED, LOADING, READY, ERROR = (
    "absent", "downloading", "installed", "loading", "ready", "error")


@dataclass(frozen=True)
class ModelSpec:
    id: str
    title: str
    kind: str              # "tts", "stt", "vad", or "turn"
    languages: tuple
    license: str
    license_url: str
    homepage: str
    download_mb: int
    backend: type
    engine: str = "ema"
    commercial: bool = True     # the licence allows commercial use
    # Our own measurement on a 2-core server (shown as the recommendation).
    measured: dict = field(default_factory=dict)
    note: str = ""              # licence or quality remark shown with the model
    gender: str = ""            # voice models: "female" / "male" / ""
    source: dict = field(default_factory=dict)   # backend-specific download details
    custom: bool = False        # added by the administrator (custom.py), not in REGISTRY


# Piper voices: rhasspy/piper-voices at a pinned revision. Licences differ per
# voice (MODEL_CARD); a voice fine-tuned from a research or non-commercial
# voice is marked commercial=False.
PIPER_REVISION = "c10ece1aade47bb51c153c893d14e5bf8e5b7117"
PIPER_LICENSE_URL = "https://huggingface.co/rhasspy/piper-voices/blob/c10ece1aade47bb51c153c893d14e5bf8e5b7117/"


def _piper(id, title, path, onnx_sha, json_sha, mb, languages, license, commercial, gender="", note="",
           measured=None, speaker=None):
    name = path.split("/")
    voice = f"{name[1]}-{name[2]}-{name[3]}"
    source = {"revision": PIPER_REVISION,
              "files": {f"{path}/{voice}.onnx": onnx_sha, f"{path}/{voice}.onnx.json": json_sha}}
    if speaker is not None:
        source["speaker"] = speaker
    return ModelSpec(id=id, title=title, kind="tts", languages=languages, license=license,
                     license_url=PIPER_LICENSE_URL + path + "/MODEL_CARD",
                     homepage="https://github.com/rhasspy/piper", download_mb=mb, backend=PiperBackend,
                     engine="piper", commercial=commercial, measured=measured or {}, note=note,
                     gender=gender, source=source)


# Optional call detectors: one pinned file each (SHA-256 checked before every load).
SILERO = {"repo": "onnx-community/silero-vad", "revision": "e71cae966052b992a7eca6b17738916ce0eca4ec",
          "files": {"model.onnx": {"path": "onnx/model.onnx", "bytes": 2243022,
                                   "sha256": "a4a068cd6cf1ea8355b84327595838ca748ec29a25bc91fc82e6c299ccdc5808"}}}
SMART_TURN = {"repo": "pipecat-ai/smart-turn-v3", "revision": "f766f81d3cfdf7737ac64aad813d91bbfd56bf93",
              "files": {"model.onnx": {"path": "smart-turn-v3.2-cpu.onnx", "bytes": 8679182,
                                       "sha256": "2bb026316b14a660486a75b1733cd3fbab8c2fd0314dc9af7be49f8cca967e4f"}}}


# Kokoro-82M voices: onnx-community/Kokoro-82M-v1.0-ONNX at a pinned revision.
# Model and voices are Apache-2.0 (hexgrad/Kokoro-82M; only the Japanese and
# French voices were trained with CC BY audio, VOICES.md). Every voice uses the
# same model file, stored once (kokoro_backend.py), so download_mb is the size
# for the first Kokoro voice; further voices add about half a megabyte.
KOKORO_REVISION = "1939ad2a8e416c0acfeecc08a694d14ef25f2231"
# fp32: on a 2-core CPU the quantized exports are no faster and differ audibly
# from it (docs/local-ai.md); fp16 gives NaN on the CPU.
KOKORO_MODEL = {"path": "onnx/model.onnx",
                "sha256": "8fbea51ea711f2af382e88c833d9e288c6dc82ce5e98421ea61c058ce21a34cb", "bytes": 325532232}
KOKORO_CONFIG = {"path": "tokenizer.json",
                 "sha256": "77a02c8e164413299b4b4c403b14f8e0e1c1b727db4d46a09d6327b861060a34", "bytes": 3497}
KOKORO_LICENSE_URL = "https://huggingface.co/hexgrad/Kokoro-82M/blob/f3ff3571791e39611d31c381e3a41a3af07b4987/README.md"
KOKORO_SHARED_NOTE = ("Shares one model file and its memory with the other Kokoro voices. "
                      "Natural, but slow on a small server: fine for announcements, not for live calls.")


def _kokoro(id, title, voice, voice_sha, languages, gender, grade, measured=None):
    source = {"revision": KOKORO_REVISION, "voice_name": voice, "model": KOKORO_MODEL,
              "config": KOKORO_CONFIG, "voice": {"path": f"voices/{voice}.bin", "sha256": voice_sha, "bytes": 522240}}
    mb = -(-(KOKORO_MODEL["bytes"] + 522240 + KOKORO_CONFIG["bytes"]) // (1024 * 1024))
    return ModelSpec(id=id, title=title, kind="tts", languages=languages, license="Apache-2.0",
                     license_url=KOKORO_LICENSE_URL,
                     homepage="https://huggingface.co/hexgrad/Kokoro-82M", download_mb=mb, backend=KokoroBackend,
                     engine="kokoro", commercial=True, measured=measured or {},
                     note=f"Voice grade {grade} (VOICES.md). {KOKORO_SHARED_NOTE}", gender=gender, source=source)


# tiny-voca-de v0.2.0: 19.7 MB Apache-2.0 German ONNX TTS (marselnenaj/tiny-voca-de,
# derived from n4ze3m/tiny-voca). Both DE-F and DE-M share one model file and session
# (tiny_voca_backend.py), include 10 inline conversational emotions ([warm], [ernst], ...),
# 3 vocalizations ([lacht], [puh], [ähm]), and an EU AI Act Art. 50(2) audio watermark.
TINY_VOCA_DE_RELEASE = "v0.2.0"
TINY_VOCA_DE_MODEL = {
    "file": "tiny-voca-de.onnx",
    "sha256": "6cf45a6f7add6724c74e95f1fe7d1fd4980a0cd4ee13277006d27ea53293fd7d",
    "bytes": 19656654,
}
TINY_VOCA_DE_META = {
    "file": "tiny-voca-de.json",
    "sha256": "fedd2fc9f426306291bbed055a269d82cf8f75a760de42603c7174909e5e4d59",
    "bytes": 1314,
}
TINY_VOCA_DE_LICENSE_URL = "https://github.com/marselnenaj/tiny-voca-de/blob/v0.2.0/LICENSE"
TINY_VOCA_DE_NOTE = (
    "Ultra-fast 19.7 MB German conversational voice (Apache-2.0, shared ONNX for DE-F & DE-M, "
    "no neural vocoder). Supports inline emotion tags ([warm], [ernst], [begeistert], ...) and "
    "includes an EU AI Act Art. 50(2) audio watermark."
)


def _tiny_voca_de(id, title, voice, gender):
    source = {
        "release": TINY_VOCA_DE_RELEASE,
        "voice_name": voice,
        "model": TINY_VOCA_DE_MODEL,
        "meta": TINY_VOCA_DE_META,
    }
    mb = -(-(TINY_VOCA_DE_MODEL["bytes"] + TINY_VOCA_DE_META["bytes"]) // (1024 * 1024))
    return ModelSpec(
        id=id,
        title=title,
        kind="tts",
        languages=("de-DE",),
        license="Apache-2.0",
        license_url=TINY_VOCA_DE_LICENSE_URL,
        homepage="https://github.com/marselnenaj/tiny-voca-de",
        download_mb=mb,
        backend=TinyVocaBackend,
        engine="tiny-voca",
        commercial=True,
        measured={"realtime_factor": 119, "memory_mb": 60, "load_s": 0.4},
        note=TINY_VOCA_DE_NOTE,
        gender=gender,
        source=source,
    )


TINYASR_NOTE = (
    "On-device INT4 speech-to-text with punctuation and VAD (runs in isolated aipbx-tinyasr process, GPL-3.0-or-later). "
    "Audio never leaves the PBX and works with Cross-Border Cloud AI Lock enabled."
)


def _tinyasr(bundle, title, languages, gz_bytes, gz_sha256, raw_sha256, measured=None):
    mb = max(1, -(-gz_bytes // (1024 * 1024)))
    return ModelSpec(
        id=f"tinyasr-{bundle}",
        title=title,
        kind="stt",
        languages=languages,
        license="GPL-3.0-or-later",
        license_url=TINYASR_LICENSE_URL,
        homepage=TINYASR_HOMEPAGE,
        download_mb=mb,
        backend=TinyAsrBackend,
        engine="tinyasr",
        commercial=True,
        measured=measured or {"realtime_factor": 25.0, "memory_mb": 74, "load_s": 0.2},
        note=TINYASR_NOTE,
        source={
            "repo": TINYASR_REPO,
            "revision": TINYASR_REVISION,
            "model": {
                "path": f"models/{bundle}.tzf.gz",
                "gz_bytes": gz_bytes,
                "gz_sha256": gz_sha256,
                "raw_sha256": raw_sha256,
            },
        },
    )


REGISTRY = (
    ModelSpec(
        id="ema-lightning",
        title="EMA Lightning",
        kind="tts",
        languages=("tr",),
        license="Apache-2.0",
        license_url="https://github.com/mahirgul/AiPBX/releases/tag/models-ema-lightning-1",
        homepage="https://github.com/canberk7/ema-lightning",
        download_mb=34,
        backend=EmaLightningBackend,
        engine="ema",
        measured={"realtime_factor": 11, "memory_mb": 250, "load_s": 1.3},
        gender="female",
    ),
    _tiny_voca_de("tiny-voca-de-f", "TinyVoca Female (German)", "DE-F", "female"),
    _tiny_voca_de("tiny-voca-de-m", "TinyVoca Male (German)", "DE-M", "male"),
    _piper("piper-de-mls", "Piper MLS (German)", "de/de_DE/mls/medium",
           "69cd1d2aa5a35839a518966fcc4924b5f93e5f8c948ed0752b1a616ad53f65bf",
           "b0af1c89ddfdc72d32e015729b0e89b99eec13c2c8caa1db7488d98e9e570b40", 77, ("de-DE",),
           "CC-BY-4.0", True, note="Trained from scratch on Multilingual LibriSpeech (CC BY 4.0: name the source). 236 speakers.",
           measured={"realtime_factor": 13, "memory_mb": 146, "load_s": 2.0}),
    _piper("piper-de-thorsten", "Piper Thorsten (German)", "de/de_DE/thorsten/medium",
           "7e64762d8e5118bb578f2eea6207e1a35a8e0c30595010b666f983fc87bb7819",
           "974adee790533adb273a1ac88f49027d2a1b8f0f2cf4905954a4791e79264e85", 63, ("de-DE",),
           "CC0 data, model unclear", False, gender="male",
           note="Fine-tuned from the lessac voice, whose data allows research use only.",
           measured={"realtime_factor": 13.5, "memory_mb": 170, "load_s": 2.0}),
    _piper("piper-de-kerstin", "Piper Kerstin (German)", "de/de_DE/kerstin/low",
           "d352a7641892cebf2903859af94e9ba81a141110215fe3943bcda7f7da401b7a",
           "56e708556b7b9b7a53c4f8957e021421e69f11a600962bba554cffbe72cf2d47", 63, ("de-DE",),
           "CC0 data, model unclear", False, gender="female",
           note="Fine-tuned from the ryan voice (CC BY-NC-SA: no commercial use).",
           measured={"realtime_factor": 16.5, "memory_mb": 166, "load_s": 2.0}),
    _piper("piper-en-cori", "Piper Cori (English, UK)", "en/en_GB/cori/high",
           "470b4dd634c98f8a4850d7626ffc3dfc90774628eeef6605a6dd8f88f30a5903",
           "9e7fb5b5671612c22f3c81cbe46c1ae87b031a4632bcb509e499dad6f1e2adec", 115, ("en-GB",),
           "Public domain", True, gender="female",
           note="Slow on a small server (high quality): fine for announcements, not for live calls.",
           measured={"realtime_factor": 2.1, "memory_mb": 228, "load_s": 2.5}),
    # memory_mb: the shared model; further running Kokoro voices add almost nothing.
    _kokoro("kokoro-en-heart", "Kokoro Heart (English, US)", "af_heart",
            "d583ccff3cdca2f7fae535cb998ac07e9fcb90f09737b9a41fa2734ec44a8f0b", ("en-US",), "female", "A",
            measured={"realtime_factor": 1.7, "memory_mb": 460, "load_s": 1.6}),
    _kokoro("kokoro-en-michael", "Kokoro Michael (English, US)", "am_michael",
            "1d1f21dd8da39c30705cd4c75d039d265e9bc4a2a93ed09bc9e1b1225eb95ba1", ("en-US",), "male", "C+",
            measured={"realtime_factor": 1.75, "memory_mb": 460, "load_s": 1.6}),
    _kokoro("kokoro-en-emma", "Kokoro Emma (English, UK)", "bf_emma",
            "669fe0647f9dd04fcab92f1439a40eeb4c8b4ab1f82e4996fe3d918ce4a63b73", ("en-GB",), "female", "B-",
            measured={"realtime_factor": 1.65, "memory_mb": 460, "load_s": 1.6}),
    _kokoro("kokoro-en-george", "Kokoro George (English, UK)", "bm_george",
            "c4b235a4c1f2cd3b939fed08b899ce9385638b763f7b73a59616c4fc9bd6c9bc", ("en-GB",), "male", "C",
            measured={"realtime_factor": 1.65, "memory_mb": 460, "load_s": 1.6}),
    # Optional detectors of the call path (onnx_models.py), pinned and checked like every model.
    ModelSpec(id="silero-vad", title="Speech detection: Silero VAD", kind="vad", languages=(), license="MIT",
              license_url=f"https://huggingface.co/onnx-community/silero-vad/blob/{SILERO['revision']}/LICENSE",
              homepage="https://github.com/snakers4/silero-vad", download_mb=3, backend=SileroBackend,
              engine="silero", measured={"ms_per_window": 0.08, "memory_mb": 20, "load_s": 0.1},
              note="Tells a voice from line noise, so noise does not start a turn or stop a prompt. "
                   "Optional: choose it in an agent's advanced settings.",
              source={"repo": SILERO["repo"], "revision": SILERO["revision"], "files": SILERO["files"]}),
    ModelSpec(id="smart-turn-v3", title="End of turn: Smart Turn v3", kind="turn", languages=(), license="BSD-2-Clause",
              license_url=f"https://huggingface.co/{SMART_TURN['repo']}/blob/{SMART_TURN['revision']}/README.md",
              homepage="https://github.com/pipecat-ai/smart-turn", download_mb=9, backend=SmartTurnBackend,
              engine="smart-turn", measured={"ms_per_check": 100, "memory_mb": 60, "load_s": 0.3},
              note="Decides from the sound whether the caller has finished, so a pause to think does not cut "
                   "them off and a finished sentence does not wait a full 800 ms. Trained on 16 kHz speech; "
                   "how well it does on your lines is yours to try (it is off until an agent selects it).",
              source={"repo": SMART_TURN["repo"], "revision": SMART_TURN["revision"], "files": SMART_TURN["files"]}),
    # Local Speech-to-Text (TinyASR, isolated GPL-3.0-or-later worker; 33 more bundles via /v1/catalog/tinyasr).
    _tinyasr("tr-az", "TinyASR Turkish / Azerbaijani", ("tr", "az"), 31313496,
             "8c24de3262e4615cb0734a32be7ebf9e48eaddf60d9a9bfd4f95d16bb0691a78",
             "7026d94521e77c9a85daa14a24a5b255cb27fce9455de2bb4d1c92a3ff2cd3e6",
             measured={"realtime_factor": 24.5, "memory_mb": 72, "load_s": 0.2}),
    _tinyasr("en-es-it-pt", "TinyASR English / Spanish / Italian / Portuguese", ("en", "es", "it", "pt"), 32201841,
             "7f2dcfcf16abd076769291aff538afa48ae08697c1ec69b90c7b9896f28b2e20",
             "93d31b5893148bc52012611ad0075fd84d1b51eee5b32bac8fca39fa1c8afdf3",
             measured={"realtime_factor": 29.9, "memory_mb": 75, "load_s": 0.2}),
    _tinyasr("fr-de", "TinyASR German / French", ("de", "fr"), 32274593,
             "bad824503ae2250abab9004e36e863746e540209e01200a2294314e185a6b226",
             "18d414e8063fc51930fde88790432d1072043f8a23962c494371471d3cdbb4dc",
             measured={"realtime_factor": 26.0, "memory_mb": 74, "load_s": 0.2}),
    _tinyasr("en-ru-uk", "TinyASR English / Russian / Ukrainian", ("en", "ru", "uk"), 33400935,
             "5215d4e6c90b9c119f1267862d83833ba5b6ea9c28c5df4ebefe4265e26f2f53",
             "78ab8bfdf294829dcc804ec9403283bb9ce4e69483ea59812c49ea5934b7ee69",
             measured={"realtime_factor": 26.0, "memory_mb": 76, "load_s": 0.2}),
    _tinyasr("ar", "TinyASR Arabic", ("ar",), 31288180,
             "ab77dcb6a17fd2b4b0d0ecf1534f6b1147ab28dbabcd6e5a4c4340bdd5eeb4e3",
             "9d7104277ee5cb5e6e2b66ad135ea1eea841ea43b1eb4108227e1ad47bcfaf41",
             measured={"realtime_factor": 25.0, "memory_mb": 72, "load_s": 0.2}),
)


# Silence between sentences, relative to the voice's own length.
PAUSE_SCALE = {"short": 0.5, "normal": 1.0, "long": 2.0}


class UnknownModel(Exception):
    pass


class NotReady(Exception):
    pass


class ModelBusy(Exception):
    """The model is downloading or loading; it cannot be removed now."""


class ServiceBusy(Exception):
    """Too many requests are waiting for this model."""


class WrongKind(Exception):
    pass


class DiskLimit(Exception):
    """Downloading the model would exceed the disk limit for models."""


class Cancelled(Exception):
    """The administrator cancelled the download."""


class _Entry:
    def __init__(self, spec, backend):
        self.spec = spec
        self.backend = backend
        self.state = None        # None: derived from the disk (absent/installed)
        self.unloading = False
        self.progress = 0
        self.error = None
        self.cancel = False      # set by cancel(): the next progress report stops the download
        self.job_lock = threading.Lock()   # one synthesis/benchmark at a time
        self.pending = 0                   # running + waiting jobs
        self.memory_mb = 0                 # growth of the process when it was loaded


class ModelManager:
    def __init__(self, specs, data_dir, backend_factory=None, disk_limit_mb=None):
        make = backend_factory or (lambda spec: spec.backend(spec, data_dir))
        self._make = make
        self._mu = threading.Lock()
        self._cond = threading.Condition(self._mu)
        self._stopped_mu = threading.Lock()   # _set_stopped runs with and without _mu
        self._load_mu = threading.Lock()      # serialize backend.load() to avoid startup RSS spikes/skew
        self._entries = {s.id: _Entry(s, make(s)) for s in specs}
        self._state_file = Path(data_dir) / "state.json"
        self._stopped = self._read_stopped()
        self._tts_file = Path(data_dir) / "tts-settings.json"
        self._tts_mu = threading.Lock()
        self._tts = self._read_tts()
        if disk_limit_mb is None:
            disk_limit_mb = int(os.environ.get("AIPBX_AI_DISK_LIMIT_MB", "5120") or 5120)
        self.disk_limit_mb = disk_limit_mb

    # ---- run/stop choice (survives restarts) -----------------------------

    def _read_stopped(self):
        try:
            data = json.loads(self._state_file.read_text())
            return set(x for x in data.get("stopped", []) if isinstance(x, str))
        except (OSError, ValueError, AttributeError):
            return set()

    def _write_stopped(self):
        try:
            tmp = self._state_file.with_suffix(".tmp")
            tmp.write_text(json.dumps({"stopped": sorted(self._stopped)}))
            os.replace(tmp, self._state_file)
        except OSError:
            log.warning("could not save %s", self._state_file)

    def _set_stopped(self, model_id, stopped):
        with self._stopped_mu:
            changed = (model_id in self._stopped) != stopped
            if stopped:
                self._stopped.add(model_id)
            else:
                self._stopped.discard(model_id)
            if changed:
                self._write_stopped()

    # ---- voice settings (speed, speaker, pause): one small file for all voices

    def _read_tts(self):
        try:
            data = json.loads(self._tts_file.read_text())
            return data if isinstance(data, dict) else {}
        except (OSError, ValueError):
            return {}

    def tts_settings(self, model_id):
        s = self._tts.get(model_id) if isinstance(self._tts.get(model_id), dict) else {}
        speed = s.get("speed", 1.0)
        pause = s.get("pause", "normal")
        return {"speed": float(speed) if isinstance(speed, (int, float)) and not isinstance(speed, bool) else 1.0,
                "speaker": s.get("speaker") if isinstance(s.get("speaker"), (int, str)) else None,
                "pause": pause if pause in PAUSE_SCALE else "normal"}

    def set_tts_settings(self, model_id, speed, speaker, pause):
        entry = self._entry(model_id)
        if entry.spec.kind != "tts":
            raise WrongKind(model_id)
        if isinstance(speed, bool) or not isinstance(speed, (int, float)) or not 0.5 <= speed <= 2.0:
            raise ValueError("speed must be a number from 0.5 to 2.0")
        if pause not in PAUSE_SCALE:
            raise ValueError("pause must be short, normal or long")
        if speaker is not None and (isinstance(speaker, bool) or not isinstance(speaker, (int, str))):
            raise ValueError("speaker must be a number or a name")
        with self._tts_mu:
            self._tts[model_id] = {"speed": round(float(speed), 2), "speaker": speaker, "pause": pause}
            try:
                tmp = self._tts_file.with_suffix(".tmp")
                tmp.write_text(json.dumps(self._tts))
                os.replace(tmp, self._tts_file)
            except OSError:
                log.warning("could not save %s", self._tts_file)
        return self.tts_settings(model_id)

    # ---- queries ---------------------------------------------------------

    def _entry(self, model_id):
        entry = self._entries.get(model_id) if isinstance(model_id, str) else None
        if entry is None:
            raise UnknownModel(model_id)
        return entry

    def _state(self, entry):
        """Caller holds self._mu."""
        if entry.state is not None:
            return entry.state
        return INSTALLED if entry.backend.installed() else ABSENT

    def state(self, model_id):
        entry = self._entry(model_id)
        with self._mu:
            return self._state(entry)

    def describe(self, model_id):
        entry = self._entry(model_id)
        spec = entry.spec
        with self._mu:
            state = self._state(entry)
            progress = entry.progress
            error = entry.error
        if state in (INSTALLED, LOADING, READY):
            progress = 100
        elif state == ABSENT:
            progress = 0
        try:
            disk_mb = round(entry.backend.disk_bytes() / (1024 * 1024))
        except OSError:
            disk_mb = 0
        extra = {}
        if spec.kind == "tts":
            extra["tts"] = self.tts_settings(spec.id)
            speakers = getattr(entry.backend, "speakers", None)
            extra["speakers"] = speakers() if speakers and state == READY else []
            extra["tts_options"] = bool(getattr(entry.backend, "tts_options", False))
        return {
            **extra,
            "id": spec.id, "title": spec.title, "kind": spec.kind,
            "languages": list(spec.languages), "license": spec.license,
            "license_url": spec.license_url, "homepage": spec.homepage,
            "download_mb": spec.download_mb, "state": state,
            "progress": int(progress), "disk_mb": disk_mb,
            "error": error if state == ERROR else None,
            "engine": spec.engine, "commercial": spec.commercial, "measured": dict(spec.measured),
            "memory_mb": entry.memory_mb if state == READY else 0,
            "note": spec.note, "gender": spec.gender, "custom": spec.custom,
        }

    def _snapshot(self):
        """The entries now: add()/remove() change the dict under _mu, and
        iterating it meanwhile raised "dictionary changed size"."""
        with self._mu:
            return list(self._entries.values())

    def describe_all(self):
        out = []
        for entry in self._snapshot():
            try:
                out.append(self.describe(entry.spec.id))
            except UnknownModel:    # removed meanwhile
                pass
        return out

    def files_present(self, model_id):
        return self._entry(model_id).backend.installed()

    def disk(self):
        used = 0
        for entry in self._snapshot():
            try:
                used += entry.backend.disk_bytes()
            except OSError:
                pass
        return {"used_mb": round(used / (1024 * 1024)), "limit_mb": self.disk_limit_mb}

    def _reserved_disk_mb(self):
        """Caller holds self._mu. Disk used on disk plus in-flight DOWNLOADING models."""
        used = 0
        downloading_mb = 0
        for entry in self._entries.values():
            try:
                b = entry.backend.disk_bytes()
            except OSError:
                b = 0
            if entry.state == DOWNLOADING:
                downloading_mb += max(round(b / (1024 * 1024)), entry.spec.download_mb)
            else:
                used += b
        return round(used / (1024 * 1024)) + downloading_mb

    def _check_download_space(self, spec):
        reserved = self._reserved_disk_mb()
        if reserved + spec.download_mb > self.disk_limit_mb:
            raise DiskLimit(spec.id)
        path = self._state_file.parent
        while not path.exists():
            path = path.parent
        disk = shutil.disk_usage(path)
        already_on_disk = sum(self._disk_bytes(entry) for entry in self._entries.values())
        promised = max(0, reserved * 1024**2 - already_on_disk)
        if disk.free < promised + spec.download_mb * 1024**2:
            raise DiskLimit(spec.id)

    @staticmethod
    def _disk_bytes(entry):
        try:
            return entry.backend.disk_bytes()
        except OSError:
            return 0

    # ---- lifecycle -------------------------------------------------------

    def start(self):
        """Loads every installed model in the background (service start).

        A model whose earlier format is still on disk (its licence accepted
        then) is downloaded again in the current format.
        """
        for entry in self._snapshot():
            pending = getattr(entry.backend, "migration_pending", None)
            if pending is not None and pending():
                log.info("%s: earlier model format found, downloading the current one", entry.spec.id)
                self.install(entry.spec.id)
                continue
            with self._mu:
                if self._state(entry) != INSTALLED or entry.spec.id in self._stopped:
                    continue
                entry.state, entry.error = LOADING, None
            self._spawn(entry, download=False)

    def install(self, model_id):
        """Starts download + load; idempotent. Returns the state after the call."""
        entry = self._entry(model_id)
        with self._cond:
            while entry.unloading:
                self._cond.wait()
            if model_id not in self._entries:
                raise UnknownModel(model_id)
            state = self._state(entry)
            if state in (DOWNLOADING, LOADING, READY):
                return state
            download = not entry.backend.installed()
            if download:
                self._check_download_space(entry.spec)
            entry.state = DOWNLOADING if download else LOADING
            entry.progress, entry.error, entry.cancel = 0, None, False
            state = entry.state
        self._set_stopped(model_id, False)
        self._spawn(entry, download)
        return state

    def stop(self, model_id):
        """Unloads a running model (files stay); it stays stopped after restarts."""
        entry = self._entry(model_id)
        with self._cond:
            state = self._state(entry)
            if state in (DOWNLOADING, LOADING) or entry.unloading:
                raise ModelBusy(model_id)
            if state == READY:
                entry.unloading = True   # no new jobs while it unloads
        self._set_stopped(model_id, True)
        if state != READY:
            return state
        try:
            with entry.job_lock:     # a running synthesis finishes first
                entry.backend.unload()
        finally:
            with self._cond:
                entry.state, entry.memory_mb, entry.unloading = None, 0, False
                self._cond.notify_all()
                state = self._state(entry)
        return state

    def cancel(self, model_id):
        """Stops a running download; its partial files are deleted. Returns the state."""
        entry = self._entry(model_id)
        with self._mu:
            if self._state(entry) != DOWNLOADING:
                raise ModelBusy(model_id)
            entry.cancel = True
        return DOWNLOADING

    def add(self, spec, *, persist=None):
        """Registers a model. With persist, reserves and starts its installation."""
        with self._mu:
            if spec.id in self._entries:
                raise ValueError(f"model {spec.id} exists")
            entry = _Entry(spec, self._make(spec))
            if persist is not None:
                download = not entry.backend.installed()
                if download:
                    self._check_download_space(spec)
                # A rejected installation must not publish a catalogue manifest.
                persist(spec)
                state = entry.state = DOWNLOADING if download else LOADING
            self._entries[spec.id] = entry
        if persist is not None:
            self._set_stopped(spec.id, False)
            self._spawn(entry, download)
            return state

    def has(self, model_id):
        with self._mu:
            return model_id in self._entries

    def source_files(self, model_id):
        """Paths of the model's files in its source repository (to spot duplicates)."""
        src = self._entry(model_id).spec.source or {}
        files = list(src.get("files", {}))
        model_entry = src.get("model")
        if isinstance(model_entry, dict) and isinstance(model_entry.get("path"), str):
            files.append(model_entry["path"])
        return files

    def remove(self, model_id):
        entry = self._entry(model_id)
        with self._cond:
            if self._state(entry) in (DOWNLOADING, LOADING) or entry.unloading:
                raise ModelBusy(model_id)
            entry.unloading = True  # blocks a parallel install/remove meanwhile
        try:
            with entry.job_lock:    # a running job finishes before its files go
                try:
                    entry.backend.unload()
                except (OSError, RuntimeError):
                    log.exception("%s: unload failed during remove", model_id)
                try:
                    entry.backend.delete_files()
                except (OSError, RuntimeError):
                    log.exception("%s: files not deleted during remove", model_id)
        finally:
            with self._cond:
                entry.state, entry.progress, entry.error, entry.memory_mb, entry.unloading = None, 0, None, 0, False
                if entry.spec.custom:       # its manifest went with its folder
                    del self._entries[model_id]
                self._cond.notify_all()
            self._set_stopped(model_id, False)
        return ABSENT if entry.spec.custom else self.state(model_id)

    def _spawn(self, entry, download):
        threading.Thread(target=self._install_job, args=(entry, download),
                         name=f"install-{entry.spec.id}", daemon=True).start()

    def _install_job(self, entry, download):
        spec_id = entry.spec.id
        try:
            if download:
                log.info("%s: downloading", spec_id)

                def progress(pct):
                    with self._mu:
                        if entry.cancel:
                            raise Cancelled(spec_id)
                        entry.progress = max(0, min(100, int(pct)))
                entry.backend.download(progress)
                with self._mu:
                    if entry.cancel:
                        raise Cancelled(spec_id)
                    entry.state, entry.progress = LOADING, 100
            log.info("%s: loading", spec_id)
            started = time.monotonic()
            with self._load_mu:
                before = sysinfo.rss_mb()
                entry.backend.load()
                with self._mu:
                    entry.state = READY
                    delta = max(0, sysinfo.rss_mb() - before)
                    child_mb = int(getattr(entry.backend, "memory_mb", 0) or 0)
                    entry.memory_mb = max(delta, child_mb)
            log.info("%s: ready in %.1f s", spec_id, time.monotonic() - started)
        except Cancelled:
            log.info("%s: download cancelled", spec_id)
            try:
                entry.backend.delete_files()
            except (OSError, RuntimeError):
                log.exception("%s: partial files not deleted", spec_id)
            with self._mu:
                entry.state, entry.progress, entry.error = None, 0, None
                if entry.spec.custom:       # its manifest went with its folder
                    self._entries.pop(spec_id, None)
        except Exception as e:  # noqa: BLE001 - any failure becomes the "error" state
            log.exception("%s: install/load failed", spec_id)
            try:
                entry.backend.unload()
            except Exception:  # noqa: BLE001
                pass
            with self._mu:
                was_downloading = entry.state == DOWNLOADING
            if was_downloading:
                try:
                    entry.backend.delete_files()
                except (OSError, RuntimeError):
                    log.exception("%s: partial files not deleted", spec_id)
            with self._mu:
                entry.state, entry.error = ERROR, _short(e)
                if was_downloading and entry.spec.custom:
                    # delete_files() removed manifest.json; evict the entry so a
                    # future retry re-persists manifest.json cleanly.
                    self._entries.pop(spec_id, None)

    # ---- jobs ------------------------------------------------------------

    def _run_job(self, model_id, kind, fn):
        entry = self._entry(model_id)
        if kind and entry.spec.kind != kind:
            raise WrongKind(model_id)
        with self._mu:
            if self._state(entry) != READY or entry.unloading:
                raise NotReady(model_id)
            if entry.pending > MAX_WAITING:   # one running + MAX_WAITING waiting
                raise ServiceBusy(model_id)
            entry.pending += 1
        try:
            with entry.job_lock:
                with self._mu:
                    if self._state(entry) != READY or entry.unloading:
                        raise NotReady(model_id)
                return fn(entry.backend)
        finally:
            with self._mu:
                entry.pending -= 1

    def ready_backend(self, kind):
        """The loaded backend of a ready model of this kind, or None. For the detectors of the call path,
        which run beside the job queue (a call must never wait behind a synthesis)."""
        for entry in self._snapshot():
            if entry.spec.kind == kind:
                with self._mu:
                    if self._state(entry) == READY and not entry.unloading:
                        return entry.backend
        return None

    def synthesize(self, model_id, text, speed, sample_rate):
        """The request's speed times the voice's own speed; the voice's speaker and pause apply."""
        cfg = self.tts_settings(model_id)
        speed = max(0.5, min(2.0, speed * cfg["speed"]))
        def job(backend):
            if getattr(backend, "tts_options", False):
                return backend.synthesize(text, speed, sample_rate, speaker=cfg["speaker"], pause=PAUSE_SCALE[cfg["pause"]])
            return backend.synthesize(text, speed, sample_rate)
        return self._run_job(model_id, "tts", job)

    def transcribe(self, model_id, wav_bytes, lang="", keyterms=(), beam=4):
        """Transcribe WAV audio with a ready local STT model."""
        def job(backend):
            return backend.transcribe(wav_bytes, lang=lang, keyterms=keyterms, beam=beam)
        return self._run_job(model_id, "stt", job)

    def benchmark(self, model_id, text, sample_rate):
        """Speed test: the seconds of audio made/processed per second of work."""
        entry = self._entry(model_id)
        if entry.spec.kind == "stt":
            return self._benchmark_stt(model_id, entry.spec.languages, text, sample_rate)
        def job(backend):
            first = []
            start = time.perf_counter()
            pcm = backend.synthesize(
                text, 1.0, sample_rate,
                on_first_audio=lambda: first.append(time.perf_counter()))
            seconds = time.perf_counter() - start
            audio_seconds = len(pcm) / 2 / sample_rate
            first_ms = int(round(((first[0] if first else start + seconds) - start) * 1000))
            return {
                "audio_seconds": round(audio_seconds, 3),
                "first_audio_ms": first_ms,
                "seconds": round(seconds, 3),
                "realtime_factor": round(audio_seconds / seconds, 2) if seconds > 0 else 0.0,
            }
        return self._run_job(model_id, "tts", job)

    def _benchmark_stt(self, model_id, languages, text, sample_rate):
        import io
        import math
        import struct
        import wave

        lang = str(languages[0]) if languages else "en"
        wav_data = None
        # Prefer synthesising a real speech sample if a matching local TTS voice is already running.
        for candidate in self._snapshot():
            if candidate.spec.kind != "tts":
                continue
            c_langs = {str(x).split("-")[0].lower() for x in (candidate.spec.languages or ())}
            if lang.split("-")[0].lower() not in c_langs:
                continue
            try:
                pcm = self.synthesize(candidate.spec.id, text, 1.0, sample_rate)
                buf = io.BytesIO()
                with wave.open(buf, "wb") as wf:
                    wf.setnchannels(1)
                    wf.setsampwidth(2)
                    wf.setframerate(sample_rate)
                    wf.writeframes(pcm)
                wav_data = buf.getvalue()
                break
            except Exception:  # noqa: BLE001
                continue
        if wav_data is None:
            # Deterministic 4.0 s speech-band synthetic WAV so STT benchmark works with zero TTS loaded.
            n_frames = sample_rate * 4
            pcm = bytearray(n_frames * 2)
            for i in range(n_frames):
                t = i / sample_rate
                env = 0.5 * (1.0 - math.cos(2.0 * math.pi * (t % 1.0))) if (t % 1.0) < 0.7 else 0.0
                sig = 0.35 * math.sin(2.0 * math.pi * 220.0 * t) + 0.25 * math.sin(2.0 * math.pi * 660.0 * t)
                struct.pack_into("<h", pcm, i * 2, int(max(-1.0, min(1.0, env * sig)) * 28000))
            buf = io.BytesIO()
            with wave.open(buf, "wb") as wf:
                wf.setnchannels(1)
                wf.setsampwidth(2)
                wf.setframerate(sample_rate)
                wf.writeframes(bytes(pcm))
            wav_data = buf.getvalue()

        def job(backend):
            start = time.perf_counter()
            res = backend.transcribe(wav_data, lang=lang)
            seconds = time.perf_counter() - start
            audio_seconds = float(res.get("audio_seconds") or 4.0)
            return {
                "audio_seconds": round(audio_seconds, 3),
                "first_audio_ms": int(res.get("elapsed_ms") or round(seconds * 1000)),
                "seconds": round(seconds, 3),
                "realtime_factor": round(audio_seconds / seconds, 2) if seconds > 0 else 0.0,
                "text": str(res.get("text") or ""),
            }
        return self._run_job(model_id, "stt", job)


def _short(error):
    text = f"{type(error).__name__}: {error}".strip()
    return text if len(text) <= 300 else text[:297] + "..."
