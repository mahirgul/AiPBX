"""Piper voices the administrator adds from the voice list (AI -> Local models).

Piper: the index voices.json of rhasspy/piper-voices lists every voice with its
files, sizes and MD5 sums. Adding a voice pins the repository's current
revision, takes the model's SHA-256 from the Hub (LFS) and checks the small
config against the index's MD5, so later downloads are verified like the
built-in voices. The licence line of the voice's MODEL_CARD is shown to the
administrator, who accepts it before the download.

An added model is described by $AIPBX_AI_DATA/models/<id>/manifest.json and
registered again on every start; removing the model deletes the folder.
"""
import hashlib
import json
import logging
import os
import re
import tempfile
import threading
import time
from dataclasses import asdict
from pathlib import Path

from . import hf
from .models import ModelSpec
from .piper_backend import PiperBackend

_CUSTOM_BACKENDS = {"piper": PiperBackend}

log = logging.getLogger("aipbx_ai.custom")

HUB = "https://huggingface.co"
PIPER_REPO = "rhasspy/piper-voices"
INDEX_MAX_AGE = 24 * 3600
_ID_OK = re.compile(r"^[a-z0-9][a-z0-9._-]{0,63}$")
_KEY_OK = re.compile(r"^[A-Za-z]{2,3}_[A-Za-z]{2}-[A-Za-z0-9_]+-(x_low|low|medium|high)$")
_VDIR_OK = re.compile(r"^[A-Za-z]{2,3}/[A-Za-z0-9_/-]{1,120}$")
_REV_OK = re.compile(r"^[0-9a-fA-F]{6,64}$")
_SHA_OK = re.compile(r"^[0-9a-f]{64}$")
FREE_LICENCES = ("cc0", "public domain", "cc-by 4.0", "cc by 4.0", "cc-by-4.0", "mit", "apache")
NONCOMMERCIAL = ("-nc", " nc", "noncommercial", "non-commercial", "by-nc")
# Piper voices whose phoneme_type is neither espeak nor pinyin (Japanese, Hebrew, Lithuanian, Thai):
# voices.json does not include phoneme_type, so keep known-unloadable voices out of the list,
# and also verify phoneme_type dynamically from <voice>.onnx.json in piper_spec() before download.
SUPPORTED_PIPER_PHONEME_TYPES = frozenset(("espeak", "pinyin"))
UNSUPPORTED_PIPER_KEYS = frozenset((
    "ja_JP-hi_fi_captain-medium",
    "ja_JP-kokoro-medium",
    "he_IL-saspeech-medium",
    "lt_LT-ingute-medium",
    "lt_LT-reginute1-medium",
    "th_TH-tsync2-medium",
))


class CatalogError(Exception):
    pass


def _atomic_write_bytes(path: Path, data: bytes) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    fd, tmp_name = tempfile.mkstemp(prefix=path.name + ".", suffix=".tmp", dir=str(path.parent))
    try:
        os.chmod(fd, 0o600)
        with os.fdopen(fd, "wb") as f:
            f.write(data)
        os.replace(tmp_name, path)
    except BaseException:
        try:
            os.unlink(tmp_name)
        except OSError:
            pass
        raise


class Catalog:
    def __init__(self, data_dir, fetch=hf.default_fetch):
        self.data_dir = Path(data_dir)
        self.fetch = fetch
        self._mu = threading.Lock()
        self._index = None
        self._index_time = 0.0

    # ---- Piper index ---------------------------------------------------

    def _piper_index(self):
        with self._mu:
            cache = self.data_dir / "cache" / "piper-voices.json"
            now = time.time()
            if self._index is not None and now - self._index_time < INDEX_MAX_AGE:
                return self._index
            try:
                if cache.is_file() and now - cache.stat().st_mtime < INDEX_MAX_AGE:
                    self._index = json.loads(cache.read_text())
                    self._index_time = cache.stat().st_mtime
                    return self._index
            except (OSError, ValueError):
                pass
            try:
                raw = self.fetch(f"{HUB}/{PIPER_REPO}/resolve/main/voices.json")
                index = json.loads(raw)
            except Exception as e:  # noqa: BLE001
                raise CatalogError(f"the voice list could not be loaded: {e}") from None
            try:
                _atomic_write_bytes(cache, raw)
            except OSError:
                pass
            self._index, self._index_time = index, now
            return index

    def piper_voices(self, known=None):
        """Every voice of the index; `known` maps a model file path to the id of a
        model already registered (built-in or added), shown as such."""
        known = known or {}
        out = []
        for key, v in sorted(self._piper_index().items()):
            if not _KEY_OK.match(key):
                continue
            lang = v.get("language", {})
            size = sum(f.get("size_bytes", 0) for name, f in v.get("files", {}).items() if name.endswith(".onnx"))
            onnx = next((n for n in v.get("files", {}) if n.endswith(".onnx")), "")
            if key in UNSUPPORTED_PIPER_KEYS and onnx not in known:
                continue
            mid = known.get(onnx, model_id_for(key))
            out.append({
                "key": key, "id": mid, "name": v.get("name", ""), "quality": v.get("quality", ""),
                "language": lang.get("code", ""), "language_name": lang.get("name_english", ""),
                "country": lang.get("country_english", ""), "speakers": v.get("num_speakers", 1),
                "size_mb": round(size / (1024 * 1024)), "registered": onnx in known, "model_id": mid,
                "card_url": f"{HUB}/{PIPER_REPO}/blob/main/{_voice_dir(v)}/MODEL_CARD" if _voice_dir(v) else "",
            })
        return out

    def piper_spec(self, key):
        """A ModelSpec for one voice, with the revision and checksums pinned now."""
        if not isinstance(key, str) or not _KEY_OK.match(key):
            raise CatalogError("unknown voice")
        v = self._piper_index().get(key)
        if not v:
            raise CatalogError("unknown voice")
        vdir = _voice_dir(v)
        if not _VDIR_OK.match(vdir) or ".." in vdir:
            raise CatalogError("the voice path is invalid")
        onnx = f"{vdir}/{key}.onnx"
        cfg = f"{vdir}/{key}.onnx.json"
        files = v.get("files", {})
        if onnx not in files or cfg not in files:
            raise CatalogError("the voice has no model files")
        try:
            revision = str(json.loads(self.fetch(f"{HUB}/api/models/{PIPER_REPO}"))["sha"])
            if not _REV_OK.match(revision):
                raise CatalogError("invalid repository revision")
            tree = json.loads(self.fetch(f"{HUB}/api/models/{PIPER_REPO}/tree/{revision}/{vdir}"))
            onnx_sha = str(next(f["lfs"]["oid"] for f in tree if f.get("path") == onnx and f.get("lfs")))
            if not _SHA_OK.match(onnx_sha):
                raise CatalogError("invalid model checksum")
            cfg_raw = self.fetch(f"{HUB}/{PIPER_REPO}/resolve/{revision}/{cfg}")
            card = self.fetch(f"{HUB}/{PIPER_REPO}/resolve/{revision}/{vdir}/MODEL_CARD").decode("utf-8", "replace")
        except CatalogError:
            raise
        except Exception as e:  # noqa: BLE001
            raise CatalogError(f"the voice could not be looked up: {e}") from None
        if hashlib.md5(cfg_raw).hexdigest() != files[cfg].get("md5_digest"):  # noqa: S324 - the index's own sum
            raise CatalogError("the voice's configuration does not match the index")
        try:
            cfg_meta = json.loads(cfg_raw)
        except ValueError:
            raise CatalogError("the voice's configuration is not valid JSON") from None
        ptype = str(cfg_meta.get("phoneme_type") or "espeak")
        if ptype not in SUPPORTED_PIPER_PHONEME_TYPES:
            raise CatalogError(f"unsupported voice phoneme_type: {ptype}")
        licence = _licence_line(card)
        lang = v.get("language", {})
        code = lang.get("code", "").replace("_", "-")
        low = licence.lower()
        commercial = any(x in low for x in FREE_LICENCES) and not any(x in low for x in NONCOMMERCIAL)
        note = "Added from the Piper voice list. Licence from its model card: " + (licence or "not stated") + "."
        if "fine-tun" in card.lower():
            commercial = False
            note += " Fine-tuned from another voice: check that voice's licence too."
        return ModelSpec(
            id=model_id_for(key), title=f"Piper {v.get('name', key)} ({lang.get('name_english', code)}, {v.get('quality', '')})",
            kind="tts", languages=(code,), license=licence or "see model card",
            license_url=f"{HUB}/{PIPER_REPO}/blob/{revision}/{vdir}/MODEL_CARD",
            homepage="https://github.com/rhasspy/piper",
            download_mb=max(1, round(files[onnx].get("size_bytes", 0) / (1024 * 1024))),
            backend=PiperBackend, engine="piper", commercial=commercial, note=note,
            source={"revision": revision, "files": {onnx: onnx_sha, cfg: hashlib.sha256(cfg_raw).hexdigest()}},
            custom=True,
        )

    # ---- manifests -----------------------------------------------------

    def save(self, spec):
        folder = self.data_dir / "models" / spec.id
        folder.mkdir(parents=True, exist_ok=True)
        data = asdict(spec)
        data["backend"] = spec.engine
        data["languages"] = list(spec.languages)
        _atomic_write_bytes(folder / "manifest.json", json.dumps(data, ensure_ascii=False, indent=1).encode("utf-8"))

    def load_saved(self):
        specs = []
        for path in sorted((self.data_dir / "models").glob("*/manifest.json")):
            try:
                d = json.loads(path.read_text())
                engine = d.get("engine")
                backend = _CUSTOM_BACKENDS.get(engine)
                if backend is None or not _ID_OK.match(d.get("id", "")):
                    continue
                d["backend"] = backend
                d["languages"] = tuple(d.get("languages", ()))
                d["custom"] = True
                specs.append(ModelSpec(**{k: d[k] for k in ModelSpec.__dataclass_fields__ if k in d}))
            except (OSError, ValueError, TypeError, KeyError) as e:
                log.warning("skipping %s: %s", path, e)
        return specs


def model_id_for(key):
    mid = "piper-" + re.sub(r"[^a-z0-9.-]+", "-", key.lower()).strip("-")
    return mid[:64]


def _voice_dir(v):
    for name in v.get("files", {}):
        if name.endswith(".onnx"):
            return name.rsplit("/", 1)[0]
    return ""


def _licence_line(card):
    for line in card.splitlines():
        m = re.match(r"^\s*\*\s*License:\s*(.+)$", line, re.I)
        if m:
            return m.group(1).strip()[:200]
    return ""
