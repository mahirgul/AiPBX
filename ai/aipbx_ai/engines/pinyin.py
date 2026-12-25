"""Chinese (Mandarin) pinyin phonemization for Piper voices.

Piper voices with ``phoneme_type: "pinyin"`` (the zh_CN voices) were trained on
pinyin initials/finals plus a tone digit, not on espeak-ng IPA. This module turns
Chinese text into those phonemes with pypinyin (MIT, pure Python), following the
syllable split and the group-padding layout of piper1-gpl's ChinesePhonemizer
(Apache-2.0). It is self-contained: it does not import the espeak engine, and it
imports cleanly when pypinyin is absent (``available()`` is then False).

A syllable becomes three phonemes — initial, final, tone — and a PAD is inserted
after each whole syllable (or punctuation), NOT after every phoneme as the espeak
path does. A syllable with no consonant initial uses the zero-initial symbol "Ø".
"""
import re

try:  # the service and the tests start without it; phonemize() needs it
    from pypinyin import Style, pinyin as _pinyin
except ImportError:  # pragma: no cover
    Style = None
    _pinyin = None

BOS, EOS, PAD = "^", "$", "_"
ZERO_INITIAL = "Ø"
MAX_PHONEMES = 400

# Longest first so "zh"/"ch"/"sh" win over "z"/"c"/"s".
PINYIN_INITIALS = [
    "zh", "ch", "sh", "b", "p", "m", "f", "d", "t", "n", "l", "g", "k", "h",
    "j", "q", "x", "r", "z", "c", "s", "y", "w",
]

# A pad follows each of these: a tone ends a syllable group, punctuation/space a
# pause group. (Mirrors piper1-gpl GROUP_END_PHONEMES.)
GROUP_END_PHONEMES = frozenset("12345。？！.?!—…、，：；,:; ")

# Punctuation the voice id_map knows (full- and half-width share one id).
_PUNCT = set("。？！.?!—…、，：；,:;")
_SENTENCE_END = "。！？.!?"
_QUOTES = str.maketrans("", "", "“”\"‘’'")

# After j/q/x/y the u-family is really ü: pypinyin writes ju/qu/xu/yu, jue/que/
# xue/yue, juan/quan/xuan/yuan, jun/qun/xun/yun, but the voice id_map spells those
# v/ve/van/vn. n/l already come out as v (nv3, lve4).
_U_FAMILY = {"u": "v", "ue": "ve", "uan": "van", "un": "vn"}

_NUM = re.compile(r"\d+(?:\.\d+)?")
_PERCENT = re.compile(r"(\d+(?:\.\d+)?)\s*[%％]")
_TEMP = re.compile(r"(-?\d+(?:\.\d+)?)\s*(?:°\s*C|℃)")
_SYL = re.compile(r"^([a-züv:]+?)([1-5])$")
_SYL_SPLIT = re.compile(r"^([a-zv]+?)([1-5])$")


def available():
    """True when pypinyin can be used."""
    return _pinyin is not None


# ---- numbers (num2words has no Chinese; read them aloud ourselves) ---------

_DIG = "零一二三四五六七八九"
_SMALL = ["", "十", "百", "千"]
_BIG = ["", "万", "亿", "万亿"]


def _section(sec):
    out, zero = "", False
    for i in range(3, -1, -1):
        d = (sec // (10 ** i)) % 10
        if d == 0:
            if out:
                zero = True
        else:
            if zero:
                out += "零"
                zero = False
            out += _DIG[d] + _SMALL[i]
    return out


def zh_int(n):
    """Cardinal Chinese for an integer (0 -> 零, 10 -> 十, 10001 -> 一万零一).

    Numbers of 17+ digits (e.g. 18-digit IDs or long account numbers) exceed _BIG
    and are read digit-by-digit instead of raising IndexError.
    """
    if n == 0:
        return "零"
    if n < 0:
        return "负" + zh_int(-n)
    if n >= 10 ** (4 * len(_BIG)):
        return "".join(_DIG[int(d)] for d in str(n))
    secs = []
    while n > 0:
        secs.append(n % 10000)
        n //= 10000
    out, zero_pending = "", False
    for idx in range(len(secs) - 1, -1, -1):
        sec = secs[idx]
        if sec == 0:
            if out:
                zero_pending = True
            continue
        if out and (zero_pending or sec < 1000):
            out += "零"
        out += _section(sec) + _BIG[idx]
        zero_pending = False
    if out.startswith("一十"):
        out = out[1:]
    return out


_MAX_ZH_DIGITS = 16
_MAX_ZH_SPOKEN_DIGITS = 32


def zh_num(s):
    """Read a decimal string aloud: 7.5 -> 七点五, -7 -> 负七."""
    if s.startswith("-"):
        return "负" + zh_num(s[1:])
    if "." in s:
        a, b = s.split(".", 1)
        head = "".join(_DIG[int(d)] for d in a[:_MAX_ZH_SPOKEN_DIGITS]) if len(a) > _MAX_ZH_DIGITS else zh_int(int(a))
        return head + "点" + "".join(_DIG[int(d)] for d in b[:_MAX_ZH_SPOKEN_DIGITS])
    if len(s) > _MAX_ZH_DIGITS:
        return "".join(_DIG[int(d)] for d in s[:_MAX_ZH_SPOKEN_DIGITS])
    return zh_int(int(s))


def _numbers_to_words(text):
    def temp(m):
        words = zh_num(m.group(1))
        if words.startswith("负"):
            words = "零下" + words[1:]
        return words + "度"

    text = _TEMP.sub(temp, text)
    text = _PERCENT.sub(lambda m: "百分之" + zh_num(m.group(1)), text)
    return _NUM.sub(lambda m: zh_num(m.group(0)), text)


# ---- syllable -> initial / final / tone ------------------------------------

def _normalize_syllable(syl):
    m = _SYL.match(syl)
    if not m:
        return syl
    base, tone = m.groups()
    base = base.replace("u:", "v").replace("ü", "v")
    ini = ""
    for cand in PINYIN_INITIALS:
        if base.startswith(cand):
            ini = cand
            break
    fin = base[len(ini):]
    if ini in ("j", "q", "x", "y") and fin in _U_FAMILY:
        fin = _U_FAMILY[fin]
    return ini + fin + tone


def _split_initial_final_tone(syl):
    """'hang2' -> ('h','ang','2'); 'ai3' -> ('','ai','3')."""
    m = _SYL_SPLIT.match(syl)
    if not m:
        return "", "", None
    base, tone = m.groups()
    ini = ""
    for cand in PINYIN_INITIALS:
        if base.startswith(cand):
            ini = cand
            break
    fin = base[len(ini):] if ini else base
    return ini, fin, tone


def _syllable_phonemes(syl):
    ini, fin, tone = _split_initial_final_tone(_normalize_syllable(syl))
    if not fin:
        return [syl] if syl else []
    return [ini or ZERO_INITIAL, fin, tone]


def _is_cjk(ch):
    o = ord(ch)
    return 0x4E00 <= o <= 0x9FFF or 0x3400 <= o <= 0x4DBF


def _split_sentences(text):
    sents, cur = [], ""
    for ch in text:
        cur += ch
        if ch in _SENTENCE_END:
            sents.append(cur)
            cur = ""
    if cur.strip():
        sents.append(cur)
    return sents


def _sentence_phonemes(sent):
    out, i, n = [], 0, len(sent)
    while i < n:
        ch = sent[i]
        if _is_cjk(ch):
            j = i
            while j < n and _is_cjk(sent[j]):
                j += 1
            run = sent[i:j]
            # Phonemize the whole run so pypinyin's phrase dictionary can pick
            # the right reading of a polyphone; one syllable per character.
            sylls = _pinyin(run, style=Style.TONE3, neutral_tone_with_five=True, heteronym=False)
            if len(sylls) == len(run):
                for syl in sylls:
                    out.extend(_syllable_phonemes(syl[0]))
            else:  # pragma: no cover - defensive per-character fallback
                for c in run:
                    out.extend(_syllable_phonemes(_pinyin(c, style=Style.TONE3, neutral_tone_with_five=True)[0][0]))
            i = j
        elif ch.isspace():
            out.append(" ")
            i += 1
        elif ch in _PUNCT:
            out.append(ch)
            i += 1
        else:
            i += 1  # Latin letters / symbols the voice cannot speak
    return out


def phonemize(text):
    """Phonemes per sentence (lists of initial/final/tone and pause tokens)."""
    if _pinyin is None:
        raise RuntimeError("pypinyin is not installed (install the runtime again)")
    text = _numbers_to_words(text.translate(_QUOTES))
    sentences = []
    for sent in _split_sentences(text):
        ph = _sentence_phonemes(sent)
        if any(p.strip() for p in ph):
            sentences.append(ph)
    return sentences


# ---- ids and chunking (group padding, unlike the espeak path) --------------

def phonemes_to_ids(phonemes, id_map, missing=None):
    """BOS, then each phoneme's id(s) with a PAD only after a group end, then EOS."""
    ids = list(id_map[BOS])
    for ph in phonemes:
        mapped = id_map.get(ph)
        if mapped is None:
            if missing is not None:
                missing[ph] = missing.get(ph, 0) + 1
            continue
        ids.extend(mapped)
        if ph in GROUP_END_PHONEMES:
            ids.extend(id_map[PAD])
    ids.extend(id_map[EOS])
    return ids


def split_long(phonemes, limit=MAX_PHONEMES):
    """Cut only at a group end (never inside a syllable); Chinese has no word spaces."""
    parts, rest = [], list(phonemes)
    while len(rest) > limit:
        window = rest[:limit]
        cut = 0
        for i in range(len(window) - 1, 0, -1):  # prefer a punctuation pause
            if window[i] in GROUP_END_PHONEMES and window[i] not in "12345":
                cut = i + 1
                break
        if not cut:
            for i in range(len(window) - 1, 0, -1):  # else any syllable end
                if window[i] in GROUP_END_PHONEMES:
                    cut = i + 1
                    break
        if not cut:
            cut = limit
        parts.append(rest[:cut])
        rest = rest[cut:]
    if rest:
        parts.append(rest)
    return parts