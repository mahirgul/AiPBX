"""Chinese pinyin engine: syllable split, group padding, numbers and chunking.

The split/pad/number rules run everywhere; phonemize() needs pypinyin and the
say() wiring needs numpy, so those parts are skipped without them (the CI runner
has neither). The id map below is the real zh_CN pinyin inventory (chaowen).
"""
import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

from aipbx_ai.engines import pinyin, piper  # noqa: E402

HAVE_PYPINYIN = pinyin.available()
HAVE_NUMPY = piper.np is not None

# The zh_CN pinyin inventory: initials, finals, tones 1-5, zero initial Ø, pauses.
PINYIN_ID_MAP = {
    "_": [0], "^": [1], "$": [2], "Ø": [3],
    "b": [4], "p": [5], "m": [6], "f": [7], "d": [8], "t": [9], "n": [10], "l": [11],
    "g": [12], "k": [13], "h": [14], "j": [15], "q": [16], "x": [17], "zh": [18],
    "ch": [19], "sh": [20], "r": [21], "z": [22], "c": [23], "s": [24], "y": [25], "w": [26],
    "a": [27], "o": [28], "e": [29], "ai": [30], "ei": [31], "ao": [32], "ou": [33],
    "an": [34], "en": [35], "ang": [36], "eng": [37], "ong": [38], "i": [39], "ia": [40],
    "ie": [41], "iao": [42], "iu": [43], "ian": [44], "in": [45], "iang": [46], "ing": [47],
    "iong": [48], "u": [49], "ua": [50], "uo": [51], "uai": [52], "ui": [53], "uan": [54],
    "un": [55], "uang": [56], "ueng": [57], "v": [58], "ve": [59], "van": [60], "vn": [61],
    "er": [62], "ue": [63], "1": [64], "2": [65], "3": [66], "4": [67], "5": [68],
    "。": [69], ".": [69], "？": [70], "?": [70], "！": [71], "!": [71],
    "—": [72], "…": [72], "、": [72], "，": [72], ",": [72], "：": [72], ":": [72],
    "；": [72], ";": [72], " ": [72],
}


class SyllableSplitTest(unittest.TestCase):
    def test_initial_final_tone(self):
        cases = {
            "hang2": ["h", "ang", "2"], "ni3": ["n", "i", "3"], "hao3": ["h", "ao", "3"],
            "ai3": ["Ø", "ai", "3"], "an1": ["Ø", "an", "1"], "er2": ["Ø", "er", "2"],
            "yi1": ["y", "i", "1"], "wu3": ["w", "u", "3"], "zhong1": ["zh", "ong", "1"],
            "nv3": ["n", "v", "3"], "lve4": ["l", "ve", "4"],
        }
        for syl, want in cases.items():
            with self.subTest(syl=syl):
                self.assertEqual(pinyin._syllable_phonemes(syl), want)

    def test_u_family_after_j_q_x_y(self):
        # pypinyin writes ju/qu/xu/yu orthography; the voice wants the ü-family.
        cases = {
            "ju1": ["j", "v", "1"], "qu2": ["q", "v", "2"], "xu3": ["x", "v", "3"], "yu2": ["y", "v", "2"],
            "jue2": ["j", "ve", "2"], "xue2": ["x", "ve", "2"], "yue4": ["y", "ve", "4"],
            "juan3": ["j", "van", "3"], "quan2": ["q", "van", "2"], "yuan2": ["y", "van", "2"],
            "jun1": ["j", "vn", "1"], "qun2": ["q", "vn", "2"], "yun2": ["y", "vn", "2"],
            "qiong2": ["q", "iong", "2"],  # iong is its own final, not remapped
        }
        for syl, want in cases.items():
            with self.subTest(syl=syl):
                self.assertEqual(pinyin._syllable_phonemes(syl), want)

    def test_longest_initial_wins(self):
        self.assertEqual(pinyin._split_initial_final_tone("zhi1"), ("zh", "i", "1"))
        self.assertEqual(pinyin._split_initial_final_tone("chi2"), ("ch", "i", "2"))
        self.assertEqual(pinyin._split_initial_final_tone("shi3"), ("sh", "i", "3"))
        self.assertEqual(pinyin._split_initial_final_tone("zi1"), ("z", "i", "1"))

    def test_every_emitted_symbol_is_in_the_map(self):
        sylls = ["ba1", "pa2", "ma3", "fa4", "da1", "ta2", "na3", "la4", "ga1", "ka2",
                 "ha3", "ji4", "qi1", "xi2", "zhi3", "chi4", "shi1", "ri2", "zi3", "ci4",
                 "si1", "yi2", "wu3", "yu4", "jue2", "xue3", "juan4", "jun1", "qiong2",
                 "a1", "o2", "e3", "ai4", "ei1", "ao2", "ou3", "an4", "en1", "ang2",
                 "eng3", "ong4", "ia1", "ie2", "iao3", "iu4", "ian1", "in2", "iang3",
                 "ing4", "ua1", "uo2", "uai3", "ui4", "uan1", "un2", "uang3", "er4"]
        for syl in sylls:
            for ph in pinyin._syllable_phonemes(syl):
                self.assertIn(ph, PINYIN_ID_MAP, f"{syl} -> {ph}")


class NumberTest(unittest.TestCase):
    def test_integers(self):
        cases = {0: "零", 1: "一", 10: "十", 15: "十五", 20: "二十", 77: "七十七",
                 100: "一百", 105: "一百零五", 110: "一百一十", 123: "一百二十三",
                 1000: "一千", 1001: "一千零一", 1010: "一千零一十", 10000: "一万",
                 10001: "一万零一", 100000: "十万", 100000000: "一亿", 100000001: "一亿零一",
                 12345678: "一千二百三十四万五千六百七十八"}
        for n, want in cases.items():
            with self.subTest(n=n):
                self.assertEqual(pinyin.zh_int(n), want)

    def test_decimals_and_negative(self):
        self.assertEqual(pinyin.zh_num("7.5"), "七点五")
        self.assertEqual(pinyin.zh_num("-7"), "负七")
        self.assertEqual(pinyin.zh_num("98.76"), "九十八点七六")

    def test_very_long_integers_fall_back_digit_by_digit(self):
        # 18-digit numbers (e.g. national ID / long tracking numbers) must not raise IndexError.
        self.assertEqual(pinyin.zh_int(110101199001011234), "一一零一零一一九九零零一零一一二三四")
        self.assertEqual(pinyin._numbers_to_words("号110101199001011234"), "号一一零一零一一九九零零一零一一二三四")

    def test_numbers_to_words(self):
        self.assertEqual(pinyin._numbers_to_words("77%"), "百分之七十七")
        self.assertEqual(pinyin._numbers_to_words("-7°C"), "零下七度")
        self.assertEqual(pinyin._numbers_to_words("7.5℃"), "七点五度")
        self.assertEqual(pinyin._numbers_to_words("分机1001"), "分机一千零一")


class GroupPadTest(unittest.TestCase):
    def test_pad_after_group_not_every_phoneme(self):
        # BOS, h ang 2 PAD, ai 3 PAD, EOS  (no pad after BOS, none inside a syllable)
        ids = pinyin.phonemes_to_ids(["h", "ang", "2", "ai", "3"], PINYIN_ID_MAP)
        self.assertEqual(ids, [1, 14, 36, 65, 0, 30, 66, 0, 2])

    def test_punctuation_and_space_are_group_ends(self):
        ids = pinyin.phonemes_to_ids(["h", "ang", "2", "，", " "], PINYIN_ID_MAP)
        self.assertEqual(ids, [1, 14, 36, 65, 0, 72, 0, 72, 0, 2])

    def test_missing_phoneme_skipped_and_counted(self):
        missing = {}
        ids = pinyin.phonemes_to_ids(["h", "ang", "ʁ", "2"], PINYIN_ID_MAP, missing)
        self.assertEqual(ids, [1, 14, 36, 65, 0, 2])
        self.assertEqual(missing, {"ʁ": 1})


class SplitLongTest(unittest.TestCase):
    def test_cuts_only_at_group_ends(self):
        ph = ["h", "ang", "2", "ai", "3", "h", "ao", "3", "ai", "3"]
        parts = pinyin.split_long(ph, limit=5)
        self.assertEqual(sum(map(len, parts)), len(ph))
        for part in parts[:-1]:
            self.assertIn(part[-1], pinyin.GROUP_END_PHONEMES)
        self.assertEqual([p for part in parts for p in part], ph)

    def test_short_input_untouched(self):
        ph = ["h", "ang", "2"]
        self.assertEqual(pinyin.split_long(ph), [ph])


@unittest.skipUnless(HAVE_PYPINYIN, "pypinyin is not installed")
class PhonemizeTest(unittest.TestCase):
    def test_simple(self):
        self.assertEqual(pinyin.phonemize("你好"), [["n", "i", "3", "h", "ao", "3"]])

    def test_full_width_sentence_split(self):
        got = pinyin.phonemize("你好。世界！")
        self.assertEqual(len(got), 2)
        self.assertEqual(got[0][-1], "。")
        self.assertEqual(got[1][-1], "！")

    def test_neutral_tone(self):
        self.assertEqual(pinyin.phonemize("桌子"), [["zh", "uo", "1", "z", "i", "5"]])

    def test_u_family(self):
        self.assertEqual(pinyin.phonemize("卷"), [["j", "van", "3"]])

    def test_number_expansion(self):
        got = pinyin.phonemize("77%")
        flat = [p for s in got for p in s]
        self.assertIn("b", flat)  # 百
        self.assertNotIn("7", flat)

    def test_comma_is_a_pause(self):
        got = pinyin.phonemize("你好，世界")
        self.assertIn("，", got[0])


@unittest.skipUnless(HAVE_NUMPY, "numpy is not installed")
class SayWiringTest(unittest.TestCase):
    def test_say_uses_pinyin_group_pad(self):
        np = piper.np
        v = piper.PiperVoice.__new__(piper.PiperVoice)
        v.phoneme_type = "pinyin"
        v.normalize_text = False
        v.num_speakers = 1
        v.length_scale = 1.0
        v.sample_rate = 22050
        v.id_map = PINYIN_ID_MAP
        v.missing = {}
        captured = []
        v.phonemize = lambda text: [["h", "ang", "2"]]
        v.speaker_id = lambda speaker: None
        v.synthesize_ids = lambda ids, ls, sid=None: captured.append(ids) or np.zeros(16, np.float32)
        v.say("你好", sample_rate=8000)
        self.assertEqual(captured, [[1, 14, 36, 65, 0, 2]])


if __name__ == "__main__":
    unittest.main()