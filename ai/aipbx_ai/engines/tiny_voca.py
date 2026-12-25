"""tiny-voca-de v0.2.0 German TTS on ONNX Runtime and numpy, without PyTorch.

Runs the standalone Apache-2.0 ONNX release of marselnenaj/tiny-voca-de
(derived from n4ze3m/tiny-voca): 19.7 MB, two German voices (`DE-F`, `DE-M`),
12 conversational styles (inline `[warm]`, `[begeistert]`, `[ernst]`, ...) and
curated vocalizations (`[lacht]`, `[puh]`, `[ähm]`), with an EU AI Act Art.
50(2) audio watermark built into the ONNX graph.

Phonemes come from the system `espeak-ng` binary run out-of-process
(`espeak-ng -q -b 1 --ipa --sep=_ -v de --stdin`), matching AiPBX's Piper and
Kokoro engines without linking GPL libraries or pulling in Node/PyTorch.

Portions derived from tiny-voca and tiny-voca-de remain licensed under the
Apache License, Version 2.0 (see ai/LICENSE-APACHE-2.0 and
ai/THIRD_PARTY_NOTICES.md).
"""
from __future__ import annotations

from dataclasses import dataclass
import functools
import json
from pathlib import Path
import re
import shutil
import subprocess
import threading
import time
import unicodedata

from ..device import onnx_providers
from .piper import check_request, clean_text, espeak_available, resample
from .tiny_voca_de import expressive_de, respell_de, spell_de

try:  # the service and unit tests start without them; TinyVocaVoice needs both
    import numpy as np
except ImportError:  # pragma: no cover
    np = None
try:
    import onnxruntime as ort
except ImportError:  # pragma: no cover
    ort = None

ESPEAK = "espeak-ng"
SEPARATOR = "_"
SAMPLE_RATE = 24000
PEAK = 0.95
SENTENCE_SILENCE = 0.16
LEAD_IN_KEEP_SECONDS = 0.10
LEAD_IN_FLOOR_DB = -45.0
LEAD_IN_FRAME_SECONDS = 0.005

PAD, BOS, EOS, SP, UNK = "<pad>", "<bos>", "<eos>", "<sp>", "<unk>"
SPECIALS = (PAD, BOS, EOS, SP, UNK)
PUNCTUATION = (",", ".", "?", "!", ";", ":", '"', "'", "(", ")", "—", "…")
_PUNCTUATION_CHARS = frozenset(PUNCTUATION)
STRESS_MARKS = {"ˈ": 1, "ˌ": 2}
ABBREVIATIONS = {"mr", "mrs", "ms", "dr", "prof", "st", "jr", "sr", "vs", "etc"}
_LANGUAGE_TAG = re.compile(r"\((?:_?[a-z0-9]_?){2,3}(?:-(?:_?[a-z0-9]_?)+)*\)")
_QUOTES = str.maketrans({
    "‘": "'", "’": "'", "‚": "'", "‛": "'", "`": "'", "´": "'",
    "“": '"', "”": '"', "„": '"', "‟": '"', "«": '"', "»": '"',
    "–": "—", "―": "—", "[": "(", "{": "(", "]": ")", "}": ")",
})

_INVENTORY_FILE = Path(__file__).resolve().parent / "tiny_voca_de" / "de_symbols.json"
_INVENTORY = json.loads(_INVENTORY_FILE.read_text(encoding="utf-8"))
CONSONANTS = tuple(_INVENTORY["consonants"])
VOWELS = tuple(_INVENTORY["vowels"])
PHONES = CONSONANTS + VOWELS
BASE_SYMBOLS = SPECIALS + PUNCTUATION + PHONES
PARALINGUISTICS = expressive_de.PARALINGUISTICS
PARALINGUISTIC_SET = expressive_de.PARALINGUISTIC_SET
SYMBOLS = BASE_SYMBOLS + PARALINGUISTICS
SYMBOL_TO_ID = {symbol: index for index, symbol in enumerate(SYMBOLS)}
PHONE_SET = frozenset(PHONES)
VOWEL_SET = frozenset(VOWELS)
FALLBACK = {key: tuple(value) for key, value in _INVENTORY["fallback"].items()}

# German sentence & clause splitting (from tiny-voca-de textsplit.py).
_SPACE = re.compile("[" + r"\s" + "\ufeff]+")
_SENTENCE_END = re.compile(r"""(?:(?<=[.!?…])|(?<=[.!?…]["')\]“»]))\s+(?=["'(\[„»]?[A-ZÄÖÜ0-9])""")
_NOT_AN_END_DE = re.compile(
    r"(?:(?:^|(?<=[\s(]))(?:ca|bzw|usw|vgl|ggf|evtl|inkl|exkl|zzgl|bspw|sog|nr|str|tel|abs|hr|fr|dr|prof|st|mio|mrd|jh|"
    r"jan|feb|mär|apr|jun|jul|aug|sep|sept|okt|nov|dez|[a-zäöü])|\d)\.$",
    re.IGNORECASE,
)
_CLAUSE_END = re.compile(r"(?<=[,;:—])\s+")
_TEXT_END = re.compile("[" + r"\s" + "\ufeff]+$")
_CLOSING = "\"'”’)]»"
_ANSWERS_DE = (
    r"(?i)^((?:mach(?:e)? ich|machen wir|wird gemacht|geht klar|alles klar|kein problem|erledigt|verstanden|"
    r"passt|stimmt|fertig|gerne?)),"
)
_REPLY_DE = re.compile(_ANSWERS_DE + r"\s+(?=(\w+)\W)")
_JOINING_DE = frozenset(
    "und oder aber sondern denn doch wenn sobald falls dass weil ob wie als bevor nachdem solange "
    "sofern obwohl damit bis wo was nur sowie".split()
)


class NothingToPronounce(ValueError):
    """The text contains no pronounceable words, numbers, or vocalizations."""


@dataclass(frozen=True)
class Phonemized:
    symbols: tuple
    ids: tuple
    stress: tuple
    unknown: tuple

    def __len__(self):
        return len(self.ids)


_PUA_RE = re.compile(r"[\ue000-\uf8ff]")
_MAX_ESPEAK_MANY_FALLBACK = 64
_MAX_ESPEAK_MANY_SECONDS = 30.0


def normalize_text(text):
    text = _PUA_RE.sub(" ", text)
    text = unicodedata.normalize("NFKC", text).translate(_QUOTES)
    text = re.sub(r"\.{3,}", "…", text)
    text = re.sub(r"-{2,}|\s-\s", "—", text)
    return re.sub(r"\s+", " ", text).strip()


def chunks(text):
    """Yield `(is_punctuation, piece)` keeping abbreviations and numbers intact."""
    start = 0
    for i, char in enumerate(text):
        if char not in _PUNCTUATION_CHARS:
            continue
        previous = text[i - 1] if i else ""
        following = text[i + 1] if i + 1 < len(text) else ""
        if char == "'" and previous.isalnum() and following.isalnum():
            continue
        if char in ".,:" and previous.isdigit() and following.isdigit():
            continue
        if char == ".":
            word = re.search(r"([A-Za-z]+)$", text[:i])
            if word and word[1].lower() in ABBREVIATIONS:
                continue
            if previous.isalpha() and following.isalpha():
                continue
        if text[start:i].strip():
            yield False, text[start:i].strip()
        yield True, char
        start = i + 1
    if text[start:].strip():
        yield False, text[start:].strip()


def _clean_espeak_ipa(raw):
    lines = [line.strip() for line in raw.splitlines() if line.strip()]
    return " ".join(lines).replace("??", "ʊɐ").replace("ʏ", "y")


def espeak_ipa(piece):
    """Run system `espeak-ng` out-of-process for one German text piece."""
    exe = shutil.which(ESPEAK)
    if exe is None:
        raise RuntimeError("espeak-ng is not installed (install the runtime again)")
    clean = " ".join(str(piece).split())
    if not clean:
        return ""
    res = subprocess.run(
        [exe, "-q", "-b", "1", "--ipa", "--sep=" + SEPARATOR, "-v", "de", "--stdin"],
        input=clean + "\n",
        text=True,
        encoding="utf-8",
        capture_output=True,
        check=True,
        timeout=30,
    )
    return _clean_espeak_ipa(res.stdout)


def espeak_ipa_many(pieces):
    """Phonemize multiple German pieces with one `espeak-ng` call when lines align."""
    cleaned = [" ".join(str(p).split()) for p in pieces]
    if not cleaned:
        return []
    if len(cleaned) == 1:
        return [espeak_ipa(cleaned[0])]
    exe = shutil.which(ESPEAK)
    if exe is None:
        raise RuntimeError("espeak-ng is not installed (install the runtime again)")
    non_empty = [i for i, p in enumerate(cleaned) if p]
    if not non_empty:
        return [""] * len(cleaned)
    payload = "\n".join(cleaned[i] for i in non_empty) + "\n"
    res = subprocess.run(
        [exe, "-q", "-b", "1", "--ipa", "--sep=" + SEPARATOR, "-v", "de", "--stdin"],
        input=payload,
        text=True,
        encoding="utf-8",
        capture_output=True,
        check=True,
        timeout=30,
    )
    lines = [line.strip() for line in res.stdout.splitlines() if line.strip()]
    if len(lines) == len(non_empty):
        out = [""] * len(cleaned)
        for idx, line in zip(non_empty, lines):
            out[idx] = line.replace("??", "ʊɐ").replace("ʏ", "y")
        return out
    out = [""] * len(cleaned)
    deadline = time.monotonic() + _MAX_ESPEAK_MANY_SECONDS
    calls = 0
    for idx, piece in enumerate(cleaned):
        if not piece:
            continue
        if calls >= _MAX_ESPEAK_MANY_FALLBACK or time.monotonic() > deadline:
            break
        out[idx] = espeak_ipa(piece)
        calls += 1
    return out


@functools.lru_cache(maxsize=4096)
def _word_ipa(word):
    return espeak_ipa(word)


def parse_espeak(output):
    words = []
    for word in _LANGUAGE_TAG.sub("", output).split():
        units = []
        for unit in word.split(SEPARATOR):
            stress = 0
            for mark, level in STRESS_MARKS.items():
                if mark in unit:
                    stress = stress or level
                    unit = unit.replace(mark, "")
            unit = "".join(c for c in unit if unicodedata.category(c) != "Cf" and c not in "()")
            if unit:
                units.append((unit, stress))
        if units:
            words.append(units)
    return words


def one_main_stress(words):
    """Lower every main stress after the first in a word to secondary stress."""
    out = []
    for word in words:
        seen = False
        units = []
        for phone, level in word:
            if level == 1 and seen:
                level = 2
            seen = seen or level == 1
            units.append((phone, level))
        out.append(units)
    return out


def canonical(phone):
    """Map an eSpeak phoneme to German tiny-voca inventory phones, or None."""
    if phone in PHONE_SET:
        return (phone,)
    if phone in FALLBACK:
        return FALLBACK[phone]
    stripped = "".join(c for c in unicodedata.normalize("NFD", phone) if not unicodedata.combining(c))
    for candidate in (stripped, stripped.replace("ː", ""), stripped + "ː"):
        if candidate != phone and candidate in PHONE_SET:
            return (candidate,)
        if candidate != phone and candidate in FALLBACK:
            return FALLBACK[candidate]
    return None


def tokenize(pieces):
    """Build `(symbols, ids, stress, unknown)` from parsed punctuation/word/para pieces."""
    symbols, stress, unknown = [BOS], [0], []
    for kind, value in pieces:
        if kind == "para":
            symbols.append(value)
            stress.append(0)
            continue
        if kind:
            if symbols[-1] != value:
                symbols.append(value)
                stress.append(0)
            continue
        for word in value:
            if symbols[-1] in PHONE_SET or symbols[-1] == UNK:
                symbols.append(SP)
                stress.append(0)
            for phone, level in word:
                mapped = canonical(phone)
                if mapped is None:
                    unknown.append(phone)
                    mapped = (UNK,)
                carrier = next((i for i, item in enumerate(mapped) if item in VOWEL_SET), 0)
                for index, item in enumerate(mapped):
                    symbols.append(item)
                    stress.append(level if index == carrier else 0)
    symbols.append(EOS)
    stress.append(0)
    if not any(s in PHONE_SET or s == UNK or s in PARALINGUISTIC_SET for s in symbols):
        raise NothingToPronounce("the text has nothing to pronounce")
    return Phonemized(tuple(symbols), tuple(SYMBOL_TO_ID[s] for s in symbols), tuple(stress), tuple(unknown))


def _phonemize_de_pieces(text, ipa_many=None, word_ipa=None):
    """German rev-3 text normalization + Denglisch respelling + IPA pieces."""
    ipa_many = ipa_many or espeak_ipa_many
    word_ipa = word_ipa or _word_ipa
    given = []
    text = respell_de.respell(spell_de.spell_de(normalize_text(text)), word_ipa)
    text = expressive_de.fix_german_pronunciation(text)
    text = re.sub(r"\]\]-(?=[^\W\d_])", "]]\ue002", re.sub(r"(?<=[^\W\d_])-\[\[", "\ue002[[", text))
    text = re.sub(r"\[\[([^\]]*)\]\]", lambda m: given.append(m[1]) or f" \ue000{len(given) - 1}\ue001 ", text)
    parts = list(chunks(normalize_text(text)))
    segments = [
        [(seg.startswith("\ue000"), seg.strip()) for seg in re.split(r"(\ue000\d+\ue001)", piece) if seg.strip()]
        for punctuation, piece in parts
        if not punctuation
    ]
    ipas = iter(ipa_many([
        seg.strip("\ue002 ")
        for piece in segments
        for placeholder, seg in piece
        if not placeholder
    ]))

    def joined(piece):
        out = ""
        for i, (placeholder, seg) in enumerate(piece):
            ipa = given[int(seg[1:-1])] if placeholder else next(ipas)
            glue = seg.startswith("\ue002") or (i > 0 and piece[i - 1][1].endswith("\ue002"))
            out += ("_" if glue else " ") + ipa if out else ipa
        return out

    said = iter([joined(piece) for piece in segments])
    return [
        (True, piece) if punctuation else (False, one_main_stress(parse_espeak(next(said))))
        for punctuation, piece in parts
    ]


def phonemize_de(text, ipa_many=None, word_ipa=None):
    """German rev-3 phonemization returning `Phonemized` (ids, stress, symbols)."""
    if not isinstance(text, str) or not text.strip():
        raise ValueError("text must not be empty")
    text = _PUA_RE.sub(" ", text)
    _, cleaned = expressive_de.extract_style(text)
    marked, paras = expressive_de.extract_paralinguistic_placeholders(cleaned)
    if not paras:
        if not marked.strip():
            raise NothingToPronounce("the text has nothing to pronounce")
        return tokenize(_phonemize_de_pieces(marked, ipa_many=ipa_many, word_ipa=word_ipa))
    pieces = []
    for seg in re.split(r"(\ue003\d+\ue004)", marked):
        if not seg or not seg.strip():
            continue
        if seg.startswith("\ue003") and seg.endswith("\ue004"):
            pieces.append(("para", paras[int(seg[1:-1])]))
        else:
            pieces.extend(_phonemize_de_pieces(seg, ipa_many=ipa_many, word_ipa=word_ipa))
    return tokenize(pieces)


def _split_german_reply(part):
    found = _REPLY_DE.match(part)
    if found is None or found[2].lower() in _JOINING_DE:
        return [part]
    rest = part[found.end():]
    return [found[1] + ".", rest] if rest.strip() else [part]


def sentences(text):
    """Split German text into sentences without breaking after abbreviations or ordinals."""
    parts, current = [], ""
    for piece in _SENTENCE_END.split(_SPACE.sub(" ", text).strip()):
        current = f"{current} {piece}" if current else piece
        if not _NOT_AN_END_DE.search(current):
            parts.append(current)
            current = ""
    if current:
        parts.append(current)
    return [
        piece
        for part in parts
        if any(char.isalnum() for char in part)
        for piece in _split_german_reply(part)
    ]


def finished(text):
    """Append a full stop when `text` has no terminal punctuation mark."""
    body = _TEXT_END.sub("", text)
    if not body:
        return text
    last = _SPACE.split(body)[-1]
    if any(char.isalnum() for char in last):
        marked = last.rstrip(_CLOSING)[-1:] in tuple(".!?…,;:")
    else:
        marked = any(char in ".!?…" for char in last) or last in (",", ";", ":")
    return text if marked else body + "."


def shorter(text):
    """Cut a long sentence at clause punctuation, else split in half between words."""
    pieces = _CLAUSE_END.split(text)
    if len(pieces) > 1:
        return pieces
    words = text.split(" ")
    if len(words) < 2:
        return []
    half = (len(words) + 1) // 2
    return [" ".join(words[:half]), " ".join(words[half:])]


def trim_lead_in(wave, rate=SAMPLE_RATE):
    """Trim excessive initial silence before speech onset, preserving 100 ms lead-in."""
    if np is None:
        return wave
    x = np.asarray(wave, dtype=np.float32)
    frame = max(1, int(rate * LEAD_IN_FRAME_SECONDS))
    count = len(x) // frame
    if count == 0:
        return x
    rms = np.sqrt(np.mean(x[:count * frame].reshape(count, frame).astype(np.float64) ** 2, axis=1))
    loudest = float(rms.max())
    if loudest <= 0:
        return x
    first = int(np.argmax(rms > loudest * 10 ** (LEAD_IN_FLOOR_DB / 20)))
    cut = max(0, first * frame - int(rate * LEAD_IN_KEEP_SECONDS))
    return x[cut:]


class TinyVocaVoice:
    """One shared tiny-voca-de ONNX Runtime session serving `DE-F` and `DE-M`."""

    def __init__(self, model_path, meta_path, session=None, ipa_many=None, word_ipa=None):
        if np is None or (session is None and ort is None):
            raise RuntimeError("tiny-voca needs numpy and onnxruntime")
        meta = json.loads(Path(meta_path).read_text(encoding="utf-8"))
        meta_symbols = tuple(meta.get("symbols") or ())
        if meta_symbols and meta_symbols != SYMBOLS:
            raise ValueError("tiny-voca metadata symbol table does not match German rev-3 inventory")
        self.meta = meta
        self.voices = list(meta.get("voices") or ["DE-F", "DE-M"])
        self.styles = list(meta.get("styles") or [])
        self.sample_rate = int(meta.get("sample_rate") or SAMPLE_RATE)
        self.limit = max(32, int(meta.get("max_tokens") or 512) - 12)
        self._lock = threading.Lock()
        self._ipa_many = ipa_many
        self._word_ipa = word_ipa
        if session is None:
            opts = ort.SessionOptions()
            opts.log_severity_level = 3
            session = ort.InferenceSession(str(model_path), sess_options=opts, providers=onnx_providers())
        self.session = session

    def _run(self, phones, voice_idx, speed, style_idx):
        one = lambda value: np.array([value], dtype=np.float32)
        feed = {
            "tokens": np.array([phones.ids], dtype=np.int64),
            "stress": np.array([phones.stress], dtype=np.int64),
            "voice": np.array([voice_idx], dtype=np.int64),
            "speed": one(speed),
            "pitch_shift": one(0.0),
            "pitch_range": one(1.0),
        }
        if self.styles:
            feed["style"] = np.array([style_idx], dtype=np.int64)
        audio = self.session.run(["audio"], feed)[0][0]
        if not np.isfinite(audio).all():
            raise RuntimeError("tiny-voca produced non-finite audio")
        return np.asarray(audio, dtype=np.float32)

    def say(self, text, speed=1.0, sample_rate=SAMPLE_RATE, on_first_audio=None,
            voice="DE-F", style=None, pause=1.0):
        """Synthesize German speech -> 1-D float32 array in [-1, 1] at `sample_rate`."""
        speed = check_request(text, speed, sample_rate)
        if voice not in self.voices:
            raise ValueError(f"unknown tiny-voca voice {voice!r}; expected one of {', '.join(self.voices)}")
        voice_idx = self.voices.index(voice)
        default_style = style or (self.styles[0] if self.styles else "neutral")
        if self.styles:
            default_style = expressive_de.resolve_style(default_style, self.styles)

        cleaned = clean_text(text)
        waves = []
        gap = np.zeros(max(0, int(self.sample_rate * SENTENCE_SILENCE * max(0.0, float(pause)))), dtype=np.float32)
        first_emitted = False

        def synth_piece(piece, piece_style):
            nonlocal first_emitted
            style_idx = 0
            if self.styles:
                piece_style, piece = expressive_de.extract_style(piece, default=piece_style, available=self.styles)
                if not piece:
                    return
                style_idx = self.styles.index(expressive_de.resolve_style(piece_style, self.styles))
            try:
                phones = phonemize_de(piece, ipa_many=self._ipa_many, word_ipa=self._word_ipa)
            except NothingToPronounce:
                return
            if len(phones) <= self.limit:
                try:
                    with self._lock:
                        wave = self._run(phones, voice_idx, speed, style_idx)
                    if not first_emitted:
                        wave = trim_lead_in(wave, self.sample_rate)
                        first_emitted = True
                        if on_first_audio is not None:
                            on_first_audio()
                    waves.append(wave)
                    return
                except Exception:
                    if not shorter(piece):
                        raise
            parts = shorter(piece)
            if not parts:
                raise ValueError(f"one word is too long to speak: {piece[:40]!r}")
            for sub in parts:
                synth_piece(sub, piece_style)

        sent_list = sentences(finished(cleaned))
        for idx, sent in enumerate(sent_list):
            before = len(waves)
            synth_piece(sent, default_style)
            if idx + 1 < len(sent_list) and len(waves) > before and len(gap):
                waves.append(gap)

        if not waves:
            return np.zeros(0, dtype=np.float32)
        audio = np.concatenate(waves)
        peak = float(np.max(np.abs(audio))) if audio.size else 0.0
        if peak > PEAK:
            audio = audio * (PEAK / peak)
        return resample(audio, self.sample_rate, sample_rate)
