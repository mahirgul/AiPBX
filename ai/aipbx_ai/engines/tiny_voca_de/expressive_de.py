"""Expressive German speech: 12 conversational styles and 14 human paralinguistic vocalizations.

Used by German front end revision 3 (``TINY_VOCA_DE_REVISION=3``) and by models whose configuration defines ``styles``.
Everything is table-driven and deterministic so checkpoints carry an exact fingerprint.
"""

import re

VERSION = 1

# 12 human conversational moods / delivery styles (index 0 is always "neutral").
STYLES = (
    "neutral",
    "warm",
    "happy",
    "excited",
    "amused",
    "empathetic",
    "sad",
    "surprised",
    "thinking",
    "serious",
    "whisper",
    "annoyed",
)

# 14 explicit human paralinguistic / non-speech vocalization tokens (appended to SYMBOLS in rev 3).
PARALINGUISTICS = (
    "<laugh>",
    "<chuckle>",
    "<giggle>",
    "<sigh>",
    "<relief>",
    "<gasp>",
    "<breath>",
    "<yawn>",
    "<clear_throat>",
    "<groan>",
    "<tsk>",
    "<hm>",
    "<uhm>",
    "<mhm>",
)

PARALINGUISTIC_SET = frozenset(PARALINGUISTICS)

# Curated subset of vocalizations enabled for natural-sounding inference (disabled tags are stripped cleanly
# rather than emitting noisy/metallic artifacts; the full 14-token table stays intact for checkpoint compatibility).
ENABLED_PARALINGUISTICS = (
    "<laugh>",
    "<relief>",
    "<uhm>",
)
ENABLED_PARALINGUISTIC_SET = frozenset(ENABLED_PARALINGUISTICS)

# Post-respell German pronunciation fixes for rev 3 (keeps rev 1/2/3 fingerprints byte-identical).
_PRONUNCIATION_FIXES = (
    (re.compile(r"\bclever\b", re.IGNORECASE), "[[k_l_ˈɛ_v_ɜ]]"),
    (re.compile(r"\bclevere\b", re.IGNORECASE), "[[k_l_ˈɛ_v_ə_r_ə]]"),
    (re.compile(r"\bcleverer\b", re.IGNORECASE), "[[k_l_ˈɛ_v_ə_r_ɜ]]"),
    (re.compile(r"\bcleveres\b", re.IGNORECASE), "[[k_l_ˈɛ_v_ə_r_ə_s]]"),
    (re.compile(r"\bcleveren\b", re.IGNORECASE), "[[k_l_ˈɛ_v_ə_r_ə_n]]"),
    (re.compile(r"\bcleverste\b", re.IGNORECASE), "[[k_l_ˈɛ_v_ɜ_s_t_ə]]"),
    # eSpeak-NG reads "-byte" as German "-büte"; fix byte & SI-prefixed byte units.
    (re.compile(r"\bbyte\b", re.IGNORECASE), "[[b_ˈaɪ_t]]"),
    (re.compile(r"\bbytes\b", re.IGNORECASE), "[[b_ˈaɪ_t_s]]"),
    (re.compile(r"\bkilobyte\b", re.IGNORECASE), "[[k_ˈiː_l_oː_b_ˌaɪ_t]]"),
    (re.compile(r"\bkilobytes\b", re.IGNORECASE), "[[k_ˈiː_l_oː_b_ˌaɪ_t_s]]"),
    (re.compile(r"\bmegabyte\b", re.IGNORECASE), "[[m_ˈeː_ɡ_a_b_ˌaɪ_t]]"),
    (re.compile(r"\bmegabytes\b", re.IGNORECASE), "[[m_ˈeː_ɡ_a_b_ˌaɪ_t_s]]"),
    (re.compile(r"\bgigabyte\b", re.IGNORECASE), "[[ɡ_ˈiː_ɡ_a_b_ˌaɪ_t]]"),
    (re.compile(r"\bgigabytes\b", re.IGNORECASE), "[[ɡ_ˈiː_ɡ_a_b_ˌaɪ_t_s]]"),
    (re.compile(r"\bterabyte\b", re.IGNORECASE), "[[t_ˈeː_ɾ_a_b_ˌaɪ_t]]"),
    (re.compile(r"\bterabytes\b", re.IGNORECASE), "[[t_ˈeː_ɾ_a_b_ˌaɪ_t_s]]"),
    # Give "offline"/"online" (already respelled to "offlain"/"onlain") clean secondary stress on -line.
    (re.compile(r"\bofflain\b", re.IGNORECASE), "[[ˈɔ_f_l_ˌaɪ_n]]"),
    (re.compile(r"\bonlain\b", re.IGNORECASE), "[[ˈɔ_n_l_ˌaɪ_n]]"),
    # Clause-final "damit" is always the pronominal adverb ("DA-mit"), never the conjunction ("da-MIT").
    (re.compile(r"\bdamit(?=\s*[?.!,;:]|\s*$)", re.IGNORECASE), "[[d_ˈɑː_m_ɪ_t]]"),
    # Tech & German initialisms: eSpeak smushes them ("CPU" -> "tsˌeːpˌeːˈuː", "API" -> "ɑpiː", "KI" -> "kiː");
    # spacing letters gives clean German letter names ("Zeh Peh Uh", "Ah Peh Ih", "Kah Ih").
    (re.compile(r"\bCPU\b"), "C P U"),
    (re.compile(r"\bCPUs\b"), "C P Us"),
    (re.compile(r"\bGPU\b"), "G P U"),
    (re.compile(r"\bGPUs\b"), "G P Us"),
    (re.compile(r"\bNPU\b"), "N P U"),
    (re.compile(r"\bAPI\b"), "A P I"),
    (re.compile(r"\bAPIs\b"), "A P Is"),
    (re.compile(r"\bTTS\b"), "T T S"),
    (re.compile(r"\bASR\b"), "A S R"),
    (re.compile(r"\bSTT\b"), "S T T"),
    (re.compile(r"\bLLM\b"), "L L M"),
    (re.compile(r"\bLLMs\b"), "L L Ms"),
    (re.compile(r"\bKI\b"), "K I"),
    (re.compile(r"\bAI\b"), "[[eː_ˈaɪ]]"),
    (re.compile(r"\bURL\b"), "U R L"),
    (re.compile(r"\bURLs\b"), "U R Ls"),
    (re.compile(r"\bSSD\b"), "S S D"),
    (re.compile(r"\bHDD\b"), "H D D"),
    (re.compile(r"\bSSH\b"), "S S H"),
    (re.compile(r"\bVPN\b"), "V P N"),
    (re.compile(r"\bSQL\b"), "S Q L"),
    (re.compile(r"\bSDK\b"), "S D K"),
    (re.compile(r"\bCLI\b"), "C L I"),
    (re.compile(r"\bHTML\b"), "H T M L"),
    (re.compile(r"\bCSS\b"), "C S S"),
    (re.compile(r"\bHTTP\b"), "H T T P"),
    (re.compile(r"\bHTTPS\b"), "H T T P S"),
    (re.compile(r"\bUI\b"), "U I"),
    (re.compile(r"\bUX\b"), "U X"),
    (re.compile(r"\bIP\b"), "I P"),
    (re.compile(r"\bIT\b"), "I T"),
    (re.compile(r"\bID\b"), "I D"),
    (re.compile(r"\bOS\b"), "O S"),
    (re.compile(r"\bQR\b"), "Q R"),
    (re.compile(r"\bVAD\b"), "V A D"),
    (re.compile(r"\bPCM\b"), "P C M"),
    (re.compile(r"\bRTF\b"), "R T F"),
    (re.compile(r"\bONNX\b", re.IGNORECASE), "[[ˈɔ_n_ɪ_k_s]]"),
    (re.compile(r"\bJSON\b"), "[[d_ʃ_ˈeː_s_ə_n]]"),
)


def fix_german_pronunciation(text):
    """Fix known German eSpeak-NG vowel-length glitches (e.g. 'clever' -> short /ɛ/) without altering fingerprints."""
    for pat, repl in _PRONUNCIATION_FIXES:
        text = pat.sub(repl, text)
    return text

# Case-insensitive German and English aliases for inline style tags: [begeistert], [excited], (flüstert), etc.
STYLE_ALIASES = {
    "neutral": "neutral",
    "normal": "neutral",
    "warm": "warm",
    "freundlich": "warm",
    "herzlich": "warm",
    "happy": "happy",
    "fröhlich": "happy",
    "froehlich": "happy",
    "gut gelaunt": "happy",
    "excited": "excited",
    "begeistert": "excited",
    "aufgeregt": "excited",
    "enthusiastisch": "excited",
    "amused": "amused",
    "amüsiert": "amused",
    "amuesiert": "amused",
    "schmunzelnd": "amused",
    "ironisch": "amused",
    "empathetic": "empathetic",
    "mitfühlend": "empathetic",
    "mitfuehlend": "empathetic",
    "sanft": "empathetic",
    "einfühlsam": "empathetic",
    "tröstend": "empathetic",
    "sad": "sad",
    "traurig": "sad",
    "enttäuscht": "sad",
    "bedrückt": "sad",
    "surprised": "surprised",
    "überrascht": "surprised",
    "ueberrascht": "surprised",
    "erstaunt": "surprised",
    "thinking": "thinking",
    "nachdenklich": "thinking",
    "überlegend": "thinking",
    "zögernd": "thinking",
    "serious": "serious",
    "ernst": "serious",
    "ernsthaft": "serious",
    "bestimmt": "serious",
    "fokussiert": "serious",
    "whisper": "whisper",
    "flüstert": "whisper",
    "fluestert": "whisper",
    "flüsternd": "whisper",
    "leise": "whisper",
    "vertraulich": "whisper",
    "annoyed": "annoyed",
    "genervt": "annoyed",
    "ungeduldig": "annoyed",
    "gereizt": "annoyed",
}

# Case-insensitive German and English aliases for paralinguistic tokens: [lacht], (seufzt), <laugh>, etc.
PARALINGUISTIC_ALIASES = {
    # Laughter family
    "laugh": "<laugh>",
    "laughs": "<laugh>",
    "lacht": "<laugh>",
    "lachen": "<laugh>",
    "lachend": "<laugh>",
    "chuckle": "<chuckle>",
    "chuckles": "<chuckle>",
    "kichert": "<chuckle>",
    "schmunzelt": "<chuckle>",
    "giggle": "<giggle>",
    "giggles": "<giggle>",
    "auflacht": "<giggle>",
    "kichernd": "<giggle>",
    # Breath & sighs
    "sigh": "<sigh>",
    "sighs": "<sigh>",
    "seufzt": "<sigh>",
    "seufzer": "<sigh>",
    "seufzend": "<sigh>",
    "relief": "<relief>",
    "puh": "<relief>",
    "erleichtert": "<relief>",
    "atmet aus": "<relief>",
    "gasp": "<gasp>",
    "gasps": "<gasp>",
    "keucht": "<gasp>",
    "erschrickt": "<gasp>",
    "schnappt nach luft": "<gasp>",
    "breath": "<breath>",
    "inhale": "<breath>",
    "atmet": "<breath>",
    "atmet ein": "<breath>",
    "hol luft": "<breath>",
    # Physical / reflexive human vocalizations
    "yawn": "<yawn>",
    "yawns": "<yawn>",
    "gähnt": "<yawn>",
    "gaehnt": "<yawn>",
    "clear_throat": "<clear_throat>",
    "clear throat": "<clear_throat>",
    "clears throat": "<clear_throat>",
    "räuspert sich": "<clear_throat>",
    "raeuspert sich": "<clear_throat>",
    "räuspern": "<clear_throat>",
    "groan": "<groan>",
    "groans": "<groan>",
    "stöhnt": "<groan>",
    "stoehnt": "<groan>",
    "ächzt": "<groan>",
    "tsk": "<tsk>",
    "tztz": "<tsk>",
    "tsktsk": "<tsk>",
    "tut": "<tsk>",
    "schnalzt": "<tsk>",
    "zunge schnalzen": "<tsk>",
    # Conversational fillers & backchannels
    "hm": "<hm>",
    "hmm": "<hm>",
    "hmmm": "<hm>",
    "uhm": "<uhm>",
    "um": "<uhm>",
    "äh": "<uhm>",
    "ähm": "<uhm>",
    "aehm": "<uhm>",
    "öhm": "<uhm>",
    "mhm": "<mhm>",
    "mmh": "<mhm>",
    "mhmm": "<mhm>",
}

_TAG_RE = re.compile(r"(<([A-Za-z_]+)>|\[([^\[\]]{1,32})\]|\(([^()]{1,32})\))")


def resolve_style(name, available=STYLES):
    """Map a style name or German/English alias to its canonical name in ``available``."""
    if not name:
        return available[0] if available else "neutral"
    key = name.strip().lower()
    canonical = STYLE_ALIASES.get(key, key)
    if canonical not in available:
        raise ValueError(f"unknown style {name!r}; expected one of {', '.join(available)}")
    return canonical


def extract_style(text, default="neutral", available=STYLES):
    """Strip inline style tags (e.g. ``[begeistert]``, ``[whisper]``) from ``text``.

    Returns ``(style, cleaned_text)``. Paralinguistic tags like ``[lacht]`` are left intact.
    """
    style = default
    if not available:
        return style, text

    def _replace(match):
        nonlocal style
        raw = (match.group(2) or match.group(3) or match.group(4) or "").strip().lower()
        # Paralinguistic tags are NOT style tags.
        if raw in PARALINGUISTIC_ALIASES:
            return match.group(0)
        mapped = STYLE_ALIASES.get(raw)
        if mapped and mapped in available:
            style = mapped
            return " "
        return match.group(0)

    cleaned = _TAG_RE.sub(_replace, text)
    cleaned = re.sub(r"\s+", " ", cleaned).strip()
    return style, cleaned


def extract_paralinguistic_placeholders(text, enabled=ENABLED_PARALINGUISTIC_SET):
    """Replace enabled paralinguistic tags (``[lacht]``, ``[puh]``, ``<laugh>``, ...) with placeholders
    ``\\ue003<index>\\ue004`` so text normalizers and eSpeak never mangle them. Disabled tags are stripped
    cleanly so they are neither spoken as words nor rendered as artifacts.

    Returns ``(text_with_placeholders, tokens_list)``.
    """
    found = []

    def _replace(match):
        raw = (match.group(2) or match.group(3) or match.group(4) or "").strip().lower()
        token = PARALINGUISTIC_ALIASES.get(raw)
        if token is None:
            return match.group(0)
        if enabled is not None and token not in enabled:
            return " "
        idx = len(found)
        found.append(token)
        return f" \ue003{idx}\ue004 "

    replaced = _TAG_RE.sub(_replace, text)
    return replaced, found
