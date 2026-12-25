"""German text with every number, abbreviation and code in words, before the phonemizer sees it.

``spell_de`` is the second German normalizer. ``text_de.normalize_de`` (version 1, the one the v0.1 model was
trained with) leaves cardinal numbers, decimals and years to eSpeak NG, which reads "3. Ausfahrt" as "drei" and a
full stop, and a port without eSpeak loses the digits. This one writes everything out itself, so Python, Node and
the browser can give the same words from the same tables. ``tests/fixtures/spell-de.json`` holds the cases every
port must pass. It is not wired into ``phonemize`` yet: the normalizer is part of the front-end fingerprint, so it
comes in with the next model's front end.

Rules, in the order they run:

1. Abbreviations ("Dr.", "St.", "Ing.", "z. B.") and codes read letter by letter ("ÖBB", "AKH") or as words ("Hbf").
2. Dates ("3. Mai", "24.12.2026"), clock times ("14:30"), digit groups ("10.000").
3. Money with cents ("12,50 €" -> "zwölf Euro fünfzig"), decimals ("1,5" -> "eins Komma fünf").
4. Decades ("80er"), line and route names ("U6", "S45", "13A").
5. Ordinals: a number with a full stop before a capitalised word or a hyphen ("im 12. Bezirk",
   "10.-Oktober-Straße"). The ending follows the word before it (``ORDINAL_EN`` and ``ORDINAL_E``); without an
   article it follows the noun's gender where the noun is in ``GENDER``.
6. Ranges ("3-4" -> "drei bis vier"), negative numbers, units ("1,5 km"), symbols ("%", "€").
7. Every number left: leading zeros digit by digit ("007"), years 1100-1999 in hundreds ("1990"), "1" before a
   noun as "ein"/"eine", everything else as a cardinal up to 999 billion.
"""
import re

VERSION = 1   # raise with every change of a rule: it is part of the front-end fingerprint (revision 2)

ONES = ["null", "eins", "zwei", "drei", "vier", "fünf", "sechs", "sieben", "acht", "neun", "zehn",
        "elf", "zwölf", "dreizehn", "vierzehn", "fünfzehn", "sechzehn", "siebzehn", "achtzehn", "neunzehn"]
TENS = ["", "", "zwanzig", "dreißig", "vierzig", "fünfzig", "sechzig", "siebzig", "achtzig", "neunzig"]
LARGE = [(10 ** 9, "Milliarde", "Milliarden"), (10 ** 6, "Million", "Millionen")]

MONTHS = ["Januar", "Februar", "März", "April", "Mai", "Juni", "Juli", "August", "September", "Oktober", "November",
          "Dezember"]
MONTH_SHORT = {"Jan": 1, "Feb": 2, "Mär": 3, "Apr": 4, "Jun": 6, "Jul": 7, "Aug": 8, "Sep": 9, "Sept": 9, "Okt": 10,
               "Nov": 11, "Dez": 12, "Jänner": 1, "Jän": 1, **{name: i + 1 for i, name in enumerate(MONTHS)}}

# Longest first; matched case-sensitively, not inside a word.
ABBREVIATIONS = [
    ("z. B.", "zum Beispiel"), ("z.B.", "zum Beispiel"), ("d. h.", "das heißt"), ("d.h.", "das heißt"),
    ("u. a.", "unter anderem"), ("u.a.", "unter anderem"), ("v. a.", "vor allem"), ("v.a.", "vor allem"),
    ("o. Ä.", "oder Ähnliches"), ("o.Ä.", "oder Ähnliches"), ("u. U.", "unter Umständen"), ("u.U.", "unter Umständen"),
    ("bzw.", "beziehungsweise"), ("usw.", "und so weiter"), ("etc.", "et cetera"), ("ca.", "circa"),
    ("evtl.", "eventuell"), ("ggf.", "gegebenenfalls"), ("inkl.", "inklusive"), ("exkl.", "exklusive"),
    ("zzgl.", "zuzüglich"), ("vgl.", "vergleiche"), ("bspw.", "beispielsweise"), ("sog.", "sogenannte"),
    ("Nr.", "Nummer"), ("Str.", "Straße"), ("str.", "straße"), ("Tel.", "Telefon"), ("Pl.", "Platz"),
    ("Dr.", "Doktor"), ("Prof.", "Professor"), ("Ing.", "Ingenieur"), ("Mag.", "Magister"), ("Dipl.", "Diplom"),
    ("Hr.", "Herr"), ("Fr.", "Frau"), ("St.", "Sankt"), ("Bgm.", "Bürgermeister"), ("Hbf.", "Hauptbahnhof"),
    ("Bhf.", "Bahnhof"), ("Mio.", "Millionen"), ("Mrd.", "Milliarden"), ("Tsd.", "Tausend"), ("max.", "maximal"),
    ("min.", "minimal"), ("u.", "und"),
]
# Codes: as a word, or letter by letter (German letter names are what eSpeak says for a lone capital).
CODES = {"Hbf": "Hauptbahnhof", "Bhf": "Bahnhof", "ÖBB": "Ö B B", "AKH": "A K H", "ORF": "O R F", "SBB": "S B B",
         "DB": "D B", "ICE": "I C E", "WLAN": "W LAN", "PKW": "P K W", "Pkw": "P K W", "LKW": "L K W", "Lkw": "L K W",
         "USB": "U S B", "PDF": "P D F", "EU": "E U", "USA": "U S A", "ÖAMTC": "Ö A M T C", "ARBÖ": "A R B Ö"}

UNITS = {"km/h": "Kilometer pro Stunde", "km": "Kilometer", "m": "Meter", "cm": "Zentimeter", "mm": "Millimeter",
         "kg": "Kilogramm", "g": "Gramm", "l": "Liter", "ml": "Milliliter", "h": "Stunden", "min": "Minuten",
         "s": "Sekunden", "ms": "Millisekunden", "px": "Pixel", "MB": "Megabyte", "GB": "Gigabyte", "KB": "Kilobyte",
         "TB": "Terabyte", "kHz": "Kilohertz", "Hz": "Hertz", "kW": "Kilowatt", "W": "Watt", "°C": "Grad Celsius",
         "°": "Grad", "%": "Prozent", "€": "Euro", "$": "Dollar", "£": "Pfund"}
SINGULAR = {"Stunden": "Stunde", "Minuten": "Minute", "Sekunden": "Sekunde", "Millisekunden": "Millisekunde"}
SYMBOLS = {"&": " und ", "+": " plus ", "§": " Paragraf ", "#": " Nummer ", "@": " at ", "=": " gleich "}

# Gender of nouns that follow numbers and ordinals often (navigation, time, places); others count as masculine
# for "ein" and take "-e" as an ordinal without an article.
GENDER = {**dict.fromkeys(("Ausfahrt", "Straße", "Gasse", "Abzweigung", "Kreuzung", "Ampel", "Haltestelle", "Station",
                           "Spur", "Reihe", "Klasse", "Stunde", "Minute", "Sekunde", "Woche", "Etage", "Linie",
                           "Brücke", "Allee", "Zeile", "Seite", "Runde", "Stelle", "Person", "Nacht", "Tür",
                           "Million", "Milliarde", "Möglichkeit", "Frage"), "f"),
          **dict.fromkeys(("Bezirk", "Stock", "Platz", "Kreisverkehr", "Tag", "Ausgang", "Eingang", "Weg", "Ring",
                           "Gürtel", "Kilometer", "Meter", "Monat", "Versuch", "Euro", "Schritt", "Termin", "Punkt",
                           "Teil", "Bahnsteig", "Wagen"), "m"),
          **dict.fromkeys(("Stockwerk", "Mal", "Jahr", "Haus", "Gleis", "Kapitel", "Obergeschoss", "Untergeschoss",
                           "Tor", "Level", "Prozent", "Jahrhundert", "Viertel"), "n")}
STRONG = {"m": "er", "f": "e", "n": "es"}
# Word before an ordinal -> its ending. "der" is dative after a preposition ("in der 3. Gasse").
ORDINAL_EN = {"im", "am", "zum", "zur", "vom", "beim", "dem", "den", "des", "einem", "einen", "eines", "einer", "jedem",
              "jeden", "diesem", "diesen", "ihrem", "ihren", "seinem", "seinen", "unserem", "unseren"}
ORDINAL_E = {"die", "das", "ins", "ans", "aufs", "jede", "jedes", "diese", "dieses", "ihre", "seine", "unsere"}
# Capitalised words after "3." that start a new sentence rather than name a thing: "Ausfahrt 3. Dann rechts."
STARTERS = {"Der", "Die", "Das", "Den", "Dem", "Ein", "Eine", "Dann", "Danach", "Ich", "Du", "Er", "Sie", "Es", "Wir",
            "Ihr", "Und", "Aber", "Oder", "Also", "Jetzt", "Bitte", "Hier", "Dort", "Da", "Nun", "So", "Wenn", "Weil",
            "Nach", "Im", "Am", "In", "An", "Auf", "Bei", "Mit", "Von", "Zu", "Biegen", "Fahren", "Halten", "Nehmen",
            "Bleiben", "Gehen", "Weiter", "Links", "Rechts", "Geradeaus", "Achtung", "Sonst", "Noch", "Ja", "Nein"}
PREPOSITIONS = {"in", "an", "auf", "aus", "bei", "mit", "nach", "von", "zu", "vor", "hinter", "über", "unter",
                "neben", "zwischen", "wegen", "während", "trotz", "seit", "ab", "bis", "gegenüber"}

_W = r"[\wÄÖÜäöüß]"
_NOT_IN_WORD_BEFORE, _NOT_IN_WORD_AFTER = rf"(?<!{_W})", rf"(?!{_W})"


def cardinal(n):
    """0 <= n < 10**12 -> German words, written as one word below a million ("dreihundertvierzig")."""
    if n < 0:
        return "minus " + cardinal(-n)
    for size, one, many in LARGE:
        if n >= size:
            count, rest = divmod(n, size)
            head = f"eine {one}" if count == 1 else f"{cardinal(count)} {many}"
            return head + (" " + cardinal(rest) if rest else "")
    if n < 20:
        return ONES[n]
    if n < 100:
        tens, ones = divmod(n, 10)
        return (("ein" if ones == 1 else ONES[ones]) + "und" if ones else "") + TENS[tens]
    if n < 1000:
        hundreds, rest = divmod(n, 100)
        return ("ein" if hundreds == 1 else ONES[hundreds]) + "hundert" + (cardinal(rest) if rest else "")
    thousands, rest = divmod(n, 1000)
    return ("ein" if thousands == 1 else cardinal(thousands)) + "tausend" + (cardinal(rest) if rest else "")


def ordinal(n, ending="e"):
    """Ordinal stem plus ending: ``ordinal(3, "en")`` -> "dritten". 1-19 are irregular, 20 and up take "st"."""
    if n == 0:
        return "nullt" + ending
    words = cardinal(n)
    if n % 100 and n % 100 < 20:
        for tail, stem in (("eins", "ers"), ("drei", "drit"), ("sieben", "sieb"), ("acht", "ach")):
            if words.endswith(tail) and not words.endswith("dreizehn"):
                return words[: -len(tail)] + stem + "t" + ending
        return words + "t" + ending
    if words.startswith("eine ") and words.endswith(("Million", "Milliarde")):
        words = words[5:].lower()
    return words.replace(" ", "") + "st" + ending


def year(n):
    """1100-1999 in hundreds ("neunzehnhundertneunzig"), other years as cardinals."""
    if 1100 <= n <= 1999:
        hundreds, rest = divmod(n, 100)
        return cardinal(hundreds) + "hundert" + (cardinal(rest) if rest else "")
    return cardinal(n)


MAX_SPELL_DIGITS = 15
MAX_SPOKEN_DIGITS = 32


def digits(text):
    return " ".join(ONES[int(d)] for d in text[:MAX_SPOKEN_DIGITS])


def _ending(before, noun):
    """Ordinal ending from the word in front ("im" -> "en") or, without an article, the noun's gender."""
    words = before.split()
    last = words[-1].lower() if words else ""
    if last in ORDINAL_EN:
        return "en"
    if last == "der":
        return "en" if len(words) > 1 and words[-2].lower() in PREPOSITIONS else "e"
    if last in ORDINAL_E:
        return "e"
    if last in {"ein", "kein", "mein", "dein", "sein", "ihr", "unser", "euer"}:
        return STRONG[GENDER.get(noun, "m")] if GENDER.get(noun) != "f" else "e"
    return STRONG.get(GENDER.get(noun), "e")


def _date_ending(before):
    """"am 3. Mai" -> "dritten", "der 3. Mai" -> "dritte", "bis 3. Mai" -> "dritten", "Wien, 3. Mai" -> "dritter"."""
    words = before.split()
    last = words[-1].lower().rstrip(",") if words else ""
    if last in PREPOSITIONS:
        return "en"
    return _ending(before, "Tag")


def _number(text, following=""):
    """One number as words, looking at the word after it for "ein"/"eine" and years."""
    if len(text) > MAX_SPELL_DIGITS:
        return digits(text)
    if len(text) > 1 and text.startswith("0"):
        return digits(text)
    n = int(text)
    if n >= 10 ** 12:
        return digits(text)
    noun = following.strip().split(" ")[0].rstrip(".,;:!?") if following.strip() else ""
    if n == 1 and noun[:1].isupper():
        return "eine" if GENDER.get(SINGULAR.get(noun, noun)) == "f" else "ein"
    if 1100 <= n <= 1999 and not (noun[:1].isupper() and noun in GENDER) and noun not in UNITS.values():
        return year(n)
    return cardinal(n)


def _sub(pattern, replace, text):
    return re.sub(pattern, replace, text)


def spell_de(text):
    """German text -> the same text with numbers, abbreviations and codes in words."""
    text = text.replace(" ", " ").replace(" ", " ")
    text = re.sub(r"(?<=[a-zäöüß])str\.", "straße", text)
    for short, long in ABBREVIATIONS:
        text = re.sub(_NOT_IN_WORD_BEFORE + r"(?<!\d)(?<!\d )" + re.escape(short) + _NOT_IN_WORD_AFTER,
                      lambda m, long=long: long + ("." if m.end() == len(m.string) and m[0].endswith(".") else ""), text)
    for code, said in sorted(CODES.items(), key=lambda kv: -len(kv[0])):
        text = re.sub(_NOT_IN_WORD_BEFORE + re.escape(code) + _NOT_IN_WORD_AFTER, said, text)

    # Dates and times.
    months = "|".join(sorted(map(re.escape, MONTH_SHORT), key=len, reverse=True))

    def month_date(m):
        before = m[1] or ""
        return before + ordinal(int(m[2]), _date_ending(before)) + " " + MONTHS[MONTH_SHORT[m[3]] - 1]
    text = _sub(rf"((?:^|\s)\S+\s)?(\d{{1,2}})\.\s?({months})\b", month_date, text)

    def numeric_date(m):
        day, month = int(m[2]), int(m[3])
        if not (1 <= day <= 31 and 1 <= month <= 12):
            return m[0]
        before = m[1] or ""
        said = before + ordinal(day, _date_ending(before)) + " " + MONTHS[month - 1]
        return said + (" " + year(int(m[4])) if m[4] else "")
    text = _sub(r"((?:^|\s)\S+\s)?\b(\d{1,2})\.(\d{1,2})\.(\d{4}|\d{2}(?!\d))?", numeric_date, text)

    def clock(m):
        hours, minutes = int(m[1]), int(m[2])
        if hours > 24 or minutes > 59:
            return m[0]
        return f"{cardinal(hours)} Uhr" + (f" {cardinal(minutes)}" if minutes else "")
    text = _sub(r"\b(\d{1,2}):(\d{2})(?:\s?Uhr\b)?", clock, text)
    text = _sub(r"\b(\d{1,3}(?:\.\d{3})+)(?![\d,])", lambda m: m[1].replace(".", ""), text)

    # Money with cents, decimals.
    def money(m):
        whole, cents, unit = m[1], m[2], UNITS[m[3]]
        said = _number(whole, unit) + " " + unit
        return said + (" " + cardinal(int(cents)) if cents.strip("0-") else "")
    text = _sub(r"\b(\d+),(\d{2}|-)\s?(€|\$|£)", money, text)
    units = "|".join(sorted(map(re.escape, UNITS), key=len, reverse=True))

    def unit(m):
        word = UNITS[m[2]]
        return m[1] + " " + (SINGULAR.get(word, word) if m[1] == "1" else word)
    text = _sub(rf"((?:\d+,)?\d+)\s?({units})(?![\wÄÖÜäöüß])", unit, text)
    text = _sub(r"\b(\d+),(\d+)\b", lambda m: (_number(m[1]) if len(m[1]) > MAX_SPELL_DIGITS else cardinal(int(m[1]))) + " Komma " + digits(m[2]), text)

    # Decades, line names, letter-number codes.
    def decade(m):
        if len(m[1]) > 4:
            return m[0]
        n = int(m[1])
        return (year(n) if n >= 100 else cardinal(n)) + "er" + (m[2].replace("-", " ") if m[2] else "")
    text = _sub(r"\b(\d+)er(-?Jahre\w*)?\b", decade, text)
    text = _sub(r"\b([A-ZÄÖÜ]{1,2})(\d{1,3})\b", lambda m: m[1] + " " + _number(m[2]), text)
    text = _sub(r"\b(\d{1,3})([A-Z])\b", lambda m: _number(m[1]) + " " + m[2], text)

    # Ordinals: before a capitalised word or a hyphen, numbers below 1000 (a year with a full stop ends a sentence).
    def ordinal_word(m):
        before, n, joint, noun = m[1] or "", int(m[2]), m[3], m[4]
        if noun in STARTERS and "-" not in joint:
            return m[0]
        if joint.strip(" ").startswith("-"):
            word = ordinal(n, "e")
            return before + word[:1].upper() + word[1:] + "-" + noun
        return before + ordinal(n, _ending(before, noun)) + " " + noun
    text = _sub(r"((?:^|[\s(])(?:[^\s\d]+\s){0,2})?\b(\d{1,3})\.(\s?-\s?|\s+)([A-ZÄÖÜ][\wäöüß]*)", ordinal_word, text)

    # Ranges, negative numbers, units, symbols.
    text = _sub(r"\b([1-9]\d*)\s?[-–]\s?(\d+)\b", lambda m: m[1] + " bis " + m[2], text)
    text = _sub(r"(^|[\s(])[-−](\d)", r"\1minus \2", text)
    for symbol, word in SYMBOLS.items():
        text = text.replace(symbol, word)

    text = _sub(r"\d+", lambda m: _number(m[0], text[m.end():m.end() + 40]), text)
    return re.sub(r"\s+", " ", text).strip()
