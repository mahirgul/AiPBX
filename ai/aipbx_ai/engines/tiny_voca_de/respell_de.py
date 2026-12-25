"""Words that eSpeak NG reads wrong in German, respelled so that it reads them right (front end ``de`` revision 2).

Everything here is a plain text rewrite before eSpeak, table-driven, so Python, Node and the browser can share it
(``tests/fixtures/respell-de.json`` holds the cases every port must pass). Two kinds:

1. Compounds whose second part begins with st or sp. eSpeak finds the boundary in "Haltestelle" but not in
   "Bahnsteig", "Hauptstadt" or "Viertelstunde" and says s-t instead of sch-t. Written with a hyphen
   ("Bahn-steig") it reads each part on its own and joins them without a pause; the second part's main stress is
   then lowered to a secondary one after eSpeak (``text.phonemize``), as in an ordinary compound.
2. English words in German speech (Denglisch). eSpeak reads "Meeting" as German "meh-ting" and "Update" as
   "up-da-te". Each English stem has a German spelling that eSpeak reads the way German speakers say the word
   ("Mieting", "Apdeht"), with the German endings and the ge- of participles kept ("gecancelt" -> "gekänselt").
   The model has only German sounds: English w is said as v, th as s, the a in "cat" as ä. An English s before a
   consonant ("Stream", "Sprint") is written in eSpeak's phoneme letters ("[[s_t_ɾ_ˈiː_m]]"), as German spelling
   would give sch. Besides the hand respellings below, ``denglisch_de.json`` gives about 600 more words as
   phonemes, made once from English eSpeak NG (British vowels, an r where American English has one after a long
   vowel, German final devoicing, the German "ö" with r for "work") and checked by hand against German homographs.
3. Sounds of a conversation that eSpeak spells out or shortens: "Hmm", "Mhm", "Pfff", "Psst", "haha", "hihi".
"""
import json
from pathlib import Path
import re

VERSION = 4

# --- 1. compounds ---------------------------------------------------------------------------------------------

# Second parts that begin with st/sp. Longest first; a part matches at the start of what is left of the word.
SECOND_PARTS = sorted("""
    stadt städt stätte station stationen stelle stellen stellung steig steige steigen stein steine straße straßen
    strecke strecken stück stücke stunde stunden stuhl stühle stoff stoffe strom ströme stamm stimme stimmen stimmt
    stimmung stand stände stall ställe stern sterne stich stiche stift stifte stock stöcke stopp start starts
    stil stile stiel stiefel stube stuben stufe stufen sturm stürme stütze steuer stecker stempel stellung stube
    straf strand strände strauß streik streit strich striche strumpf stab stäbe stahl stange stangen staub
    speicher speise speisen spiel spiele spielen spieler spitze spitzen spur spuren sport spange spalte
    sprache sprachen sprung sprünge spruch sprüche spritze spiegel spinne spende spenden spaß
    """.split(), key=len, reverse=True)

# Words that look like such a compound but are not: the st/sp belongs to the first part or the word is not split.
NOT_COMPOUNDS = set("""
    fenster schwester schwestern gestern ostern finster finsternis polster polstern muster monster kloster
    meister meisterin priester orchester register semester inserat transport transporte transportiert
    transportieren respekt prospekt aspekt inspektor inspektion perspektive spektakel kosten osten westen
    küste küsten liste listen kiste kisten weste westen geste gesten feste festen pflaster laster lastern
    hamster ministerium minister kanister zisterne cisterne laterne western ester hipster
    """.split())

# Pieces of words where a second part seems to start but does not (Fen-ster, Preis-tabelle, Bewertungs-portal).
NOT_INSIDE = ("fenster", "gestern", "finster", "flüster", "geister", "meister", "schwester", "polster", "muster",
              "monster", "kloster", "ostern", "sportal", "stabelle", "installier", "estern", "ister", "aster",
              "transport", "kristall")

_SECOND = "|".join(SECOND_PARTS)
# A first part of at least three letters (so "ge-", "be-", "ab-" stay with eSpeak, which knows those prefixes).
_COMPOUND = re.compile(r"\b([A-ZÄÖÜa-zäöüß][a-zäöüß]{2,}?)(" + _SECOND + r")([a-zäöüß]*)\b")
_SCH = re.compile(r"ʃ_?[tp]")


_MAX_COMPOUND_LOOKUPS = 64


def compounds(text, ipa):
    """Split the st/sp compounds that eSpeak reads with s: ``ipa(word)`` is eSpeak's IPA for one word.

    Only a word that eSpeak says without sch at the boundary is split, so words it already reads right
    ("verstanden", "Beispiel") keep eSpeak's stress and vowels."""
    seen = {}

    def split(m):
        word, first, second, rest = m[0], m[1], m[2], m[3]
        lower = word.lower()
        if lower in NOT_COMPOUNDS or any(piece in lower for piece in NOT_INSIDE):
            return word
        if word not in seen:
            if len(seen) >= _MAX_COMPOUND_LOOKUPS:
                return word
            seen[word] = ipa(word)
        expected = 1 + (lower[:2] in ("st", "sp"))
        if len(_SCH.findall(seen[word])) >= expected:
            return word
        return first + "-" + second + rest
    return _COMPOUND.sub(split, text)


# --- 2. Denglisch ---------------------------------------------------------------------------------------------

# English stem -> German spelling. The stem matches case-insensitively as a whole word or a hyphen/compound part,
# with German endings after it (see _ENDINGS) and ge- before it; the replacement keeps a leading capital.
DENGLISCH = {
    # work, tech
    "meeting": "mieting", "ticket": "tikket", "slide": "slaid", "bug": "bagg", "bugfix": "baggfix",
    "release": "rilies", "account": "äkaunt", "weekend": "wiekend", "chat": "tschätt", "workshop": "wörkschopp",
    "pitch": "pitsch", "sprint": "[[s_p_ɾ_ˈɪ_n_t]]", "deadline": "dedlain", "cancel": "känßel", "dashboard": "däschbohrd",
    "startup": "[[s_t_ˈɑː_ɾ_t_a_p]]", "standup": "[[s_t_ˈɛ_n_d_a_p]]", "onboarding": "onbohrding", "review": "riwju",
    "office": "offis", "remote": "rimoht", "workout": "wörkaut", "workflow": "wörkfloh", "headset": "hedset",
    "follow-up": "folloh-app", "followup": "folloh-app", "design": "disain", "designer": "disainer",
    "check-in": "tscheck-in", "checkin": "tscheck-in", "check": "tscheck", "button": "batten",
    "teamlead": "tiemlied", "team": "tiem", "go-live": "goh-laif", "feature": "fietscher",
    "marketing": "markketing", "layout": "lehaut", "highlight": "hailait", "offline": "offlain",
    "online": "onlain", "roadmap": "rohdmäpp", "fail": "fehl", "source": "ßohrs", "recruiter": "rikruhter",
    "event": "iwent", "developer": "diwelopper", "delivery": "diliweri", "brainstorming": "brehnßtohrming",
    "plugin": "plaggin", "mindset": "maindset", "upload": "applohd", "download": "daunlohd", "screen": "[[s_k_ɾ_ˈiː_n]]",
    "screenshot": "[[s_k_ɾ_ˈiː_n_ʃ_ɔ_t]]", "backend": "bäckend", "frontend": "frantend", "deploy": "diploi",
    "login": "loggin", "logout": "loggaut", "performance": "perfohrmens", "homepage": "hohmpehtsch",
    "cache": "käsch", "update": "apdeht", "commit": "[[k_ɔ_m_ˈɪ_t]]", "code": "kohd", "call": "kohl",
    "feedback": "fiedbäck", "request": "rikwest", "merge": "mörtsch", "debug": "dibagg", "track": "träck",
    "tracking": "träcking", "stream": "[[s_t_ɾ_ˈiː_m]]", "livestream": "laifßtriem", "streaming": "[[s_t_ɾ_ˈiː_m_ɪ_ŋ]]",
    "scroll": "[[s_k_ɾ_ˈɔ_l]]", "post": "pohst", "like": "laik", "google": "gugel", "googel": "gugel",
    "forward": "fohrwörd", "date": "deht", "manage": "mänätsch", "manager": "mänätscher",
    "management": "mänätschment", "branch": "bräntsch", "prompt": "prompt", "tool": "tuhl", "tab": "täbb",
    "router": "rauter", "benchmark": "bentschmark", "case": "kehs", "practice": "präktis", "planning": "plänning",
    "note": "noht", "font": "font", "store": "[[s_t_ˈoː_ɾ]]", "story": "[[s_t_ˈɔ_r_iː]]", "stories": "[[s_t_ˈɔ_r_iː_s]]", "user": "juhser",
    "app": "äpp", "laptop": "läpptopp", "email": "iemehl", "e-mail": "ie-mehl", "mail": "mehl",
    "server": "ßörwer", "cloud": "klaud", "website": "webbsait", "link": "link", "team-chat": "tiem-tschätt",
    "go": "goh", "down": "daun", "bluetooth": "bluhtuhs", "investor": "inwestor", "influencer": "influenser", "follower": "folloher", "gaming": "gehming",
    "game": "gehm", "changer": "tschehndscher", "smartphone": "[[s_m_ˈɑː_ɾ_t_f_oː_n]]", "playlist": "plehlist",
    "headphones": "hedfohns", "support": "ßapport", "service": "ßörwis", "boarding": "bohrding",
    # everyday
    "happy": "häppi", "gym": "dschimm", "chill": "tschill", "song": "ßong", "kick-off": "kick-off",
    "jogg": "dschogg", "hype": "haip", "coffee": "koffi", "nice": "nais", "feeling": "fieling",
    "burger": "börger", "comeback": "kammbäck", "food": "fuhd", "key": "kie", "easy": "iesi", "style": "[[s_t_ˈaɪ_l]]",
    "lifestyle": "laifßtail", "roadtrip": "rohdtripp", "brunch": "brantsch", "birthday": "börsdeh",
    "babysitter": "behbisitter", "babysitt": "behbisitt", "take-away": "tehk-eweh", "smoothie": "[[s_m_ˈuː_s_iː]]",
    "open": "ohpen", "make-up": "mehk-app", "cookie": "kukki", "cookies": "kukkis", "best": "best",
    "selfie": "ßelfi", "shopping": "schopping", "lounge": "launsch", "backpacking": "bäckpäcking",
    "backpack": "bäckpäck", "spa": "[[s_p_ˈɑː]]", "fair": "fähr", "wellness": "[[v_ˈɛ_l_n_ə_s]]", "gefixed": "gefixt", "timeout": "[[t_ˈaɪ_m_aʊ_t]]", "darknet": "[[d_ˈɑː_ɾ_k_n_ɛ_t]]", "flatrate": "[[f_l_ˈɛ_t_ɾ_eː_t]]", "fitness": "[[f_ˈɪ_t_n_ə_s]]",
    "jeans": "dschiens", "deal": "diel", "sale": "ßehl", "work-life-balance": "wörk-laif-bällens",
    "work": "wörk", "life": "laif", "balance": "bällens", "wow": "wau", "cool": "kuhl", "sorry": "ßorri",
    "okay": "ohkeh", "party": "pahrti", "job": "dschopp",
    "jobs": "dschopps", "fan": "fänn", "fans": "fänns", "star": "[[s_t_ˈɑː_ɾ]]", "stars": "[[s_t_ˈɑː_ɾ_s]]",
    "shop": "schopp", "show": "schoh", "shoppen": "schoppen", "home": "hohm", "releases": "riliesis",
    "practices": "präktisis", "lounges": "launschis", "interview": "interwju", "message": "messitsch",
    "night": "nait", "time": "taim", "coach": "kohtsch", "outfit": "autfit", "veggie": "wetschi", "save": "ßehw",
    "social": "ßohschel", # English words in English phrases ("Thank you", "Let's go", "on my way", "Use Case", "Open Source")
    "you": "juh", "to": "tuh", "my": "mai", "way": "weh", "enough": "inaff", "thank": "ßänk", "thanks": "ßänks",
    "let": "lett", "let's": "letts", "use": "juhs", "the": "de", "and": "änd", "of": "off", "for": "fohr",
    "course": "kohrs", "of-course": "off-kohrs", "yes": "jess", "no": "noh", "please": "plies", "on": "onn",
}
WORDS_FILE = Path(__file__).with_name("denglisch_de.json")
for _word, _said in json.loads(WORDS_FILE.read_text(encoding="utf-8")).items():
    DENGLISCH.setdefault(_word, "[[" + _said + "]]")        # the hand respellings above win
# English words that are only respelled inside an English phrase, next to another English word ("Thank you",
# "Let's go", "on my way", "Use Case", "Open Source"), and never with a German ending.
_PHRASE_ONLY = {"you", "to", "my", "way", "the", "and", "of", "for", "no", "use", "let", "let's", "yes", "please",
                "enough", "thank", "thanks", "course", "go", "down", "best", "open", "fair", "deal", "show", "font",
                "prompt", "note", "on", "tool", "date", "spa", "star", "stars", "fan", "fans", "link", "case", "shop"}
# Respelled alone or with ge-/an ending only when not one of these German words.
_GERMAN_WORDS = {"daten", "posten", "postens", "noten", "start", "starts", "starten", "startet", "starte", "not",
                 "tot", "tote", "toten", "fort", "ofen", "links", "beste", "besten", "bester", "bestes", "linke",
                 "linken", "fans", "shows", "tools", "fairer", "faire", "fairen", "dealer", "noter", "gestartet",
                 "anderen", "ander", "andere", "mein", "use", "gebot", "geboten", "gelinkt", "post", "postens",
                 "branche", "branchen", "tablett", "tabletts", "tablette", "tabletten", "beate", "heroin",
                 "raps", "pythons", "eventuell", "eventuelle", "eventuellen", "eventueller", "eventuelles", "letter", "lettern", "rappe", "rappen"}
_ENDINGS = ("", "s", "e", "en", "n", "t", "d", "et", "st", "est", "te", "ten", "er", "ers", "ern", "in", "innen",
            "ing", "ings", "es", "em", "ed", "tes", "tem", "ter", "erin", "erinnen")
# For the stems given as phonemes ("[[s_t_ɾ_ˈiː_m]]": an English s before a consonant, which German spelling cannot
# give): ge- and the endings as phonemes too. These words do not go to eSpeak; the front end puts the phonemes in
# as they are (eSpeak's own output format: units joined by "_", stress marks before the vowel).
_ENDING_PHONEMES = {"": "", "s": "s", "e": "ə", "en": "ə_n", "n": "n", "t": "t", "d": "t", "et": "ə_t", "st": "s_t",
                    "est": "ə_s_t", "te": "t_ə", "ten": "t_ə_n", "er": "ɜ", "ers": "ɜ_s", "ern": "ɜ_n", "in": "ə_r_ɪ_n",
                    "innen": "ə_r_ɪ_n_ə_n", "ing": "ɪ_ŋ", "ings": "ɪ_ŋ_s", "es": "ə_s", "em": "ə_m",
                    "tes": "t_ə_s", "tem": "t_ə_m", "ter": "t_ɜ", "erin": "ə_r_ɪ_n", "erinnen": "ə_r_ɪ_n_ə_n"}
_PARTICIPLE_ONLY = ("tes", "tem", "ter")    # "gelaunchtes Feature": only after ge-, "Starter" stays as it is
_WORD = re.compile(r"[A-Za-zÄÖÜäöüß']+(?:-[A-Za-zÄÖÜäöüß']+)*")
_STEMS = sorted((s for s in DENGLISCH if not s.endswith("-")), key=len, reverse=True)
_STEM_RE = re.compile(r"(?i)^(ge)?(" + "|".join(map(re.escape, _STEMS)) + r")(" + "|".join(e for e in _ENDINGS if e) + r")?$")
# "upgedatet", "downgeloadet": English verbs with a particle take ge- in the middle.
# Participles of stems ending in a silent e, written without it ("gestylt", "gefakt"); only with ge-, as "Fakt"
# alone is German.
_SILENT_E = {s[:-1]: s for s in _STEMS if s.endswith("e") and len(s) > 3}
_SILENT_E_RE = re.compile(r"(?i)^ge(" + "|".join(map(re.escape, sorted(_SILENT_E, key=len, reverse=True))) + r")(t|st|te|ten)$")
# A doubled last consonant before a German ending ("bloggen", "committet", "shoppst").
_DOUBLED_RE = re.compile(r"(?i)^(ge)?(" + "|".join(map(re.escape, _STEMS)) + r")([bdgkmnpt])(en|et|est|t|st|te|ten|er|ern|e)$")
# Closed compounds with an English first part and a German rest ("Teamkalender", "Fitnessstudio", "Spamfilter"):
# only these first parts, which start no German word of four letters or more after them.
_HEADS = ("streaming", "cocktail", "fitness", "wellness", "online", "server", "stream", "screen", "cloud", "party",
          "baby", "spam", "team", "chat")
_COMPOUND_RE = re.compile(r"(?i)^(" + "|".join(_HEADS) + r")([a-zäöüß]{4,})$")
_PARTICLE_RE = re.compile(r"(?i)^(up|down|ein|aus|an|ab)ge(" + "|".join(map(re.escape, _STEMS)) + r")(t|et|d)$")


def _keep_case(old, new):
    if not old[:1].isupper() or new[:1] in "ß[":
        return new
    return new[:1].upper() + new[1:]


def _english_neighbour(words, i):
    for j in (i - 1, i + 1):
        if 0 <= j < len(words) and words[j].lower() in DENGLISCH and words[j].lower() not in _GERMAN_WORDS:
            return True
    return False


_DEVOICED = {"b": "p", "d": "t", "ɡ": "k", "z": "s", "v": "f"}
_VOICELESS = {"p", "t", "k", "f", "s", "ʃ", "ç", "x", "h", "ts", "pf"}


def _devoice(units):
    """German final devoicing: b d g z v at the end of the word or before a voiceless consonant ("Cloud", "Headset"),
    except the d of a dsch inside a word ("Jogging"); then one sound for a doubled voiceless consonant."""
    out = list(units)
    for i in range(len(out) - 1, -1, -1):
        core = out[i].lstrip("ˈˌ")
        after = out[i + 1].lstrip("ˈˌ") if i + 1 < len(out) else None
        if core == "d" and after == "ʃ" and i + 2 < len(out):
            continue
        if core in _DEVOICED and (after is None or after in _VOICELESS):
            out[i] = out[i][:len(out[i]) - len(core)] + _DEVOICED[core]
    return [u for i, u in enumerate(out) if i == 0 or not (u.lstrip("ˈˌ") == out[i - 1].lstrip("ˈˌ") and u in _VOICELESS)]


def _phonemes(said, stem, ending, ge, english_past=False):
    """A stem given as phonemes with ge- and a German ending, also as phonemes."""
    units = said[2:-2].split("_")
    last = units[-1].lstrip("ˈˌ")
    if stem.endswith("e") and not english_past and (ending == "n" or ending in ("t", "st", "te", "ten") and last in ("t", "d")):
        ending = "e" + ending        # "faken", "skatet": the German e the spelling dropped
    tail = [u for u in _ENDING_PHONEMES[ending].split("_") if u]
    if ending[:1] == stem[-1:] and ending[:1] not in "aeiou" and len(ending) > 1:   # "committen": one t
        tail = tail[1:]
    if last == "ɜ" and tail[:1] == ["ə"]:                    # an -er stem: "Gamerin", "refactoren"
        if tail[1:2] == ["r"]:
            units = units[:-1]
        else:
            tail = tail[1:]
    return "[[" + "_".join(_devoice((["ɡ", "ə"] if ge else []) + units + tail)) + "]]"


def _denglisch_part(part, english_context):
    lower = part.lower()
    d = _DOUBLED_RE.match(part)
    if d and d[3].lower() == d[2][-1:].lower() and not _STEM_RE.match(part) and lower not in _GERMAN_WORDS:
        part = part[:d.start(3)] + part[d.end(3):]            # spelling only: "bloggen" is said like "blogen"
    c = _COMPOUND_RE.match(part)
    if c and lower not in DENGLISCH and lower not in _GERMAN_WORDS and not _STEM_RE.match(part):
        head = DENGLISCH[c[1].lower()]
        head = head if head.startswith("[[") else _keep_case(part, head)
        return head + "-" + _denglisch_part(c[2], False)       # one word again in text.phonemize (no pause)
    m = _PARTICLE_RE.match(part)
    if m:
        particle = {"up": "app", "down": "daun"}.get(m[1].lower(), m[1].lower())
        stem, said = m[2].lower(), DENGLISCH[m[2].lower()]
        if said.startswith("[["):
            return _keep_case(part, particle) + "-" + _phonemes(said, stem, m[3].lower(), True)
        ending = "et" if stem.endswith("e") and not said.endswith("e") else m[3].lower()
        return _keep_case(part, particle + "-ge" + said + ending)   # the hyphen keeps eSpeak's short ge-
    m = _STEM_RE.match(part)
    if not m:
        e = _SILENT_E_RE.match(part)
        if not e or part.lower() in _GERMAN_WORDS:
            return part
        stem, ending = _SILENT_E[e[1].lower()], e[2].lower()
        said = DENGLISCH[stem]
        if said.startswith("[["):
            return _phonemes(said, stem, ending, True, True)
        return _keep_case(part, "ge" + said + ending)
    ge, stem, ending = m[1] or "", m[2].lower(), (m[3] or "").lower()
    if part.lower() in _GERMAN_WORDS:
        return part
    if stem in _PHRASE_ONLY and (ge or ending or not english_context):
        return part
    if ge and not ending or ending in _PARTICIPLE_ONLY and not ge:   # "Gebug", "genice": not a participle
        return part
    said = DENGLISCH[stem]
    english_past = ending in ("d", "ed")
    if english_past:                 # "geliked", "gelaunched": the English past tense, said with t, after t or d with
        ending = "et" if re.search(r"[td]\]*$", said) else "t"      # a German e ("geupdated", "gepostet")
    if said.startswith("[["):
        return _phonemes(said, stem, ending, bool(ge), english_past)
    if stem.endswith("e") and not said.endswith("e") and ending in ("n", "t", "st", "te", "ten") and not english_past:
        ending = "e" + ending        # "updaten" -> "apdehten", "gedatet" -> "gedehtet"
    return _keep_case(part, re.sub(r"(.)\1\1", r"\1\1", ge.lower() + said + ending))   # "kommitt" + "ten"


def denglisch(text):
    words = [m[0] for m in _WORD.finditer(text)]
    out, last, index = [], 0, 0
    for m in _WORD.finditer(text):
        word = m[0]
        lower = word.lower()
        plural = lower not in DENGLISCH and lower[:-1] in DENGLISCH and lower.endswith("s")
        if "-" in lower and (lower in DENGLISCH or plural):   # "Kick-off", "Work-Life-Balance", "Follow-ups" as a whole
            said = DENGLISCH[lower[:-1]] if plural else DENGLISCH[lower]
            if plural:
                said = said[:-2] + "_s]]" if said.startswith("[[") else said + "s"
            new = "[[" + "_".join(_devoice(said[2:-2].split("_"))) + "]]" if said.startswith("[[") else _keep_case(word, said)
        else:
            parts = word.split("-")
            english = _english_neighbour(words, index)
            new = "-".join(_denglisch_part(p, english or len(parts) > 1) for p in parts)
        out.append(text[last:m.start()] + new)
        last = m.end()
        index += 1
    return "".join(out) + text[last:]


# --- 3. sounds: humming, laughing, sighing -------------------------------------------------------------------

# eSpeak spells "Hmm", "Mhm", "Pfff" and "Psst" letter by letter and drops the second h of "haha". Whole words,
# any case; a run of the same letter counts as one ("Hmmm", "Pffff").
INTERJECTIONS = [
    (r"h+m+", "[[h_m]]"), (r"m+h+m+", "[[m_h_m]]"), (r"p+f+", "[[p_f]]"), (r"p+s+t+", "[[p_s_t]]"), (r"p+s+", "[[p_s]]"),
    (r"(?:ha){2,}h?", None), (r"(?:hi){2,}h?", None), (r"(?:he){2,}h?", None), (r"(?:ho){2,}h?", None),
    (r"juhu", "Ju-hu"), (r"aha", "A-ha"), (r"oha", "O-ha"), (r"ups", "Upps"), (r"hey", "Hej"),
]
_LAUGH = {"ha": "Ha", "hi": "Hie", "he": "He", "ho": "Ho"}
_INTERJECTION_RE = [(re.compile(r"(?i)(?<![\wÄÖÜäöüß-])" + pattern + r"(?![\wÄÖÜäöüß-])"), said)
                    for pattern, said in INTERJECTIONS]


def sounds(text):
    def laugh(m):
        word = m[0].lower().rstrip("h")
        return "-".join([_LAUGH[word[:2]]] * (len(word) // 2))
    for pattern, said in _INTERJECTION_RE:
        text = pattern.sub(laugh if said is None else said, text)
    return text


def respell(text, ipa):
    """Text as eSpeak should read it: sounds and English words in German spelling, then st/sp compounds split.
    ``ipa(word)`` is eSpeak's IPA for one word (``text_de.espeak_ipa``)."""
    text = denglisch(sounds(text))
    # Phonemes joined by a hyphen are one word ("Fake-News"). A hyphen between phonemes and a spelled word stays
    # ("[[s_ˈɔ_f_t_v_ɛː_ɾ]]-Problem"): the front end joins the two into one word, as eSpeak does with a hyphen.
    return compounds(re.sub(r"\]\]-\[\[", "_", text), ipa)
