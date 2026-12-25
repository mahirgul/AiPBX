"""tiny-voca-de v0.2.0 engine: German frontend, expressive tags, ONNX inputs,
and shared-model backend (download, SHA-256 verification, ref-counting, session sharing).
"""
import hashlib
import io
import json
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

from aipbx_ai import models, tiny_voca_backend  # noqa: E402
from aipbx_ai.engines import piper, tiny_voca  # noqa: E402
from aipbx_ai.engines.tiny_voca_de import expressive_de, respell_de, spell_de  # noqa: E402

HAVE_NUMPY = tiny_voca.np is not None


class GermanFrontendTest(unittest.TestCase):
    def test_spell_de_numbers_dates_times_money(self):
        self.assertEqual(spell_de.spell_de("14:30 Uhr"), "vierzehn Uhr dreißig")
        self.assertEqual(spell_de.spell_de("12,50 €"), "zwölf Euro fünfzig")
        self.assertIn("dritten Mai", spell_de.spell_de("am 3. Mai"))
        self.assertEqual(spell_de.spell_de("z. B. 1,5 km"), "zum Beispiel eins Komma fünf Kilometer")

    def test_denglisch_and_tech_pronunciation(self):
        out = respell_de.respell("Das Update zum Meeting und Feedback.", lambda _: "")
        self.assertIn("Apdeht", out)
        self.assertIn("Mieting", out)
        self.assertIn("Fiedbäck", out)
        fixed = expressive_de.fix_german_pronunciation("CPU API KI Megabyte clever")
        self.assertIn("C P U", fixed)
        self.assertIn("A P I", fixed)
        self.assertIn("K I", fixed)
        self.assertIn("[[m_ˈeː_ɡ_a_b_ˌaɪ_t]]", fixed)
        self.assertIn("[[k_l_ˈɛ_v_ɜ]]", fixed)

    def test_expressive_styles_and_paralinguistics(self):
        style, cleaned = expressive_de.extract_style("[begeistert] [lacht] Hallo Welt!")
        self.assertEqual(style, "excited")
        self.assertEqual(cleaned, "[lacht] Hallo Welt!")
        marked, paras = expressive_de.extract_paralinguistic_placeholders("[lacht] [seufzt] [puh] Fertig.")
        self.assertEqual(paras, ["<laugh>", "<relief>"])
        self.assertNotIn("[seufzt]", marked)  # disabled vocalizations stripped cleanly

    def test_sentences_and_german_short_replies(self):
        self.assertEqual(tiny_voca.sentences("Am 3. Mai um 10 Uhr. Dr. Müller kommt."), ["Am 3. Mai um 10 Uhr.", "Dr. Müller kommt."])
        self.assertEqual(tiny_voca.sentences("Mach ich, ich prüfe das sofort."), ["Mach ich.", "ich prüfe das sofort."])
        self.assertEqual(tiny_voca.sentences("Mach ich, sobald es fertig ist."), ["Mach ich, sobald es fertig ist."])
        self.assertEqual(tiny_voca.finished("Alles klar"), "Alles klar.")
        self.assertEqual(tiny_voca.finished("Alles klar?"), "Alles klar?")

    def test_tokenize_stress_and_fallback(self):
        words = tiny_voca.one_main_stress(tiny_voca.parse_espeak("h_ˈa_l_ˈoː t_ˈɛ_s_t"))
        self.assertEqual(words[0], [("h", 0), ("a", 1), ("l", 0), ("oː", 2)])
        ph = tiny_voca.tokenize([(False, words), (True, ".")])
        self.assertEqual(ph.symbols[0], tiny_voca.BOS)
        self.assertEqual(ph.symbols[-1], tiny_voca.EOS)
        self.assertIn(tiny_voca.SP, ph.symbols)
        self.assertEqual(ph.unknown, ())
        with self.assertRaises(tiny_voca.NothingToPronounce):
            tiny_voca.tokenize([(True, ".")])

    def test_symbol_inventory_matches_v020_size(self):
        self.assertEqual(len(tiny_voca.SYMBOLS), 76)
        self.assertEqual(tiny_voca.SYMBOLS[:5], ("<pad>", "<bos>", "<eos>", "<sp>", "<unk>"))
        self.assertEqual(tiny_voca.SYMBOLS[-1], "<mhm>")


@unittest.skipUnless(piper.espeak_available(), "espeak-ng not installed")
class EspeakGermanRoundTripTest(unittest.TestCase):
    def test_real_espeak_german_phonemization(self):
        ph = tiny_voca.phonemize_de("[warm] [puh] Das Update kommt um 14:30 Uhr, CPU und API laufen!")
        self.assertIn("<relief>", ph.symbols)
        self.assertGreater(len(ph.ids), 20)
        self.assertEqual(len(ph.ids), len(ph.stress))
        self.assertEqual(ph.unknown, ())


@unittest.skipUnless(HAVE_NUMPY, "numpy not installed")
class SynthesisTest(unittest.TestCase):
    def _write_meta(self, path):
        path.write_text(json.dumps({
            "sample_rate": 24000,
            "voices": ["DE-F", "DE-M"],
            "symbols": list(tiny_voca.SYMBOLS),
            "max_tokens": 512,
            "styles": list(expressive_de.STYLES),
        }), encoding="utf-8")

    def test_onnx_inputs_styles_voices_and_resample(self):
        np = tiny_voca.np
        seen = []

        class FakeSession:
            def run(self, outputs, feed):
                seen.append({k: (v.dtype, v.shape, v.tolist()) for k, v in feed.items()})
                # 250 ms of silence followed by 250 ms tone -> lead-in trimmer keeps 100 ms
                wave = np.concatenate([np.zeros(6000, dtype=np.float32), np.full(6000, 0.5, dtype=np.float32)])
                return [wave[None, :]]

        with tempfile.TemporaryDirectory() as tmp:
            meta = Path(tmp) / "tiny-voca-de.json"
            self._write_meta(meta)
            voice = tiny_voca.TinyVocaVoice(
                Path(tmp) / "fake.onnx",
                meta,
                session=FakeSession(),
                ipa_many=lambda pieces: ["h_ˈa_l_oː" for _ in pieces],
                word_ipa=lambda _: "h_ˈa_l_oː",
            )
            first_called = []
            out = voice.say(
                "[warm] Hallo Welt!",
                speed=1.1,
                sample_rate=8000,
                on_first_audio=lambda: first_called.append(True),
                voice="DE-M",
            )
            self.assertEqual(first_called, [True])
            self.assertEqual(len(seen), 1)
            feed = seen[0]
            self.assertEqual(feed["voice"][2], [1])  # DE-M
            self.assertEqual(feed["style"][2], [1])  # warm
            self.assertEqual(feed["tokens"][0], np.int64)
            self.assertEqual(feed["stress"][0], np.int64)
            self.assertAlmostEqual(feed["speed"][2][0], 1.1, places=5)
            # 24 kHz trimmed (6000->2400 lead-in + 6000 tone = 8400 samples) resampled 1/3 -> ~2800 samples at 8 kHz
            self.assertGreater(len(out), 2500)
            self.assertLess(len(out), 3200)


class TinyVocaBackendTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        tiny_voca_backend._engines.clear()
        self.model_bytes = b"fake-onnx-weights-tiny-voca-de"
        self.meta_bytes = json.dumps({
            "sample_rate": 24000,
            "voices": ["DE-F", "DE-M"],
            "symbols": list(tiny_voca.SYMBOLS),
            "max_tokens": 512,
            "styles": list(expressive_de.STYLES),
        }).encode("utf-8")
        self.model_sha = hashlib.sha256(self.model_bytes).hexdigest()
        self.meta_sha = hashlib.sha256(self.meta_bytes).hexdigest()

    def _spec(self, sid, voice):
        return models.ModelSpec(
            id=sid,
            title=sid,
            kind="tts",
            languages=("de-DE",),
            license="Apache-2.0",
            license_url="https://example.invalid/LICENSE",
            homepage="https://example.invalid",
            download_mb=20,
            backend=tiny_voca_backend.TinyVocaBackend,
            engine="tiny-voca",
            commercial=True,
            source={
                "release": "v0.2.0",
                "voice_name": voice,
                "model": {"file": "tiny-voca-de.onnx", "sha256": self.model_sha, "bytes": len(self.model_bytes)},
                "meta": {"file": "tiny-voca-de.json", "sha256": self.meta_sha, "bytes": len(self.meta_bytes)},
            },
        )

    def _fake_urlopen(self, url, timeout=60):
        full_url = url.full_url if hasattr(url, "full_url") else str(url)
        if full_url.endswith("tiny-voca-de.onnx"):
            return io.BytesIO(self.model_bytes)
        if full_url.endswith("tiny-voca-de.json"):
            return io.BytesIO(self.meta_bytes)
        raise AssertionError(f"unexpected URL {full_url}")

    def test_shared_download_disk_accounting_and_cleanup(self):
        bf = tiny_voca_backend.TinyVocaBackend(self._spec("tiny-voca-de-f", "DE-F"), self.tmp.name)
        bm = tiny_voca_backend.TinyVocaBackend(self._spec("tiny-voca-de-m", "DE-M"), self.tmp.name)
        urls = []

        def fake_open(url, timeout=60):
            urls.append(str(url))
            return self._fake_urlopen(url, timeout=timeout)

        with patch("aipbx_ai.hf.open_github_download", side_effect=fake_open):
            bf.download(lambda _: None)
            bm.download(lambda _: None)
        # Second voice reuses shared ONNX and metadata without re-downloading.
        self.assertEqual(len(urls), 2)
        self.assertTrue(bf.installed() and bm.installed())
        shared_size = len(self.model_bytes) + len(self.meta_bytes)
        self.assertGreater(bf.disk_bytes(), shared_size)
        self.assertLess(bm.disk_bytes(), shared_size)

        # Removing first voice keeps shared files; removing second deletes them.
        bf.delete_files()
        self.assertTrue(bm.model_path.is_file())
        bm.delete_files()
        self.assertFalse(bm.model_path.is_file())
        self.assertFalse(bm.meta_path.is_file())

    def test_tampered_file_is_refused(self):
        bf = tiny_voca_backend.TinyVocaBackend(self._spec("tiny-voca-de-f", "DE-F"), self.tmp.name)
        with patch("aipbx_ai.hf.open_github_download", side_effect=self._fake_urlopen):
            bf.download(lambda _: None)
        bf.model_path.write_bytes(b"corrupted")
        with patch("aipbx_ai.engines.piper.espeak_available", return_value=True):
            with self.assertRaisesRegex(RuntimeError, "checksum mismatch"):
                bf.load()

    @unittest.skipUnless(HAVE_NUMPY, "numpy not installed")
    def test_running_voices_share_one_session(self):
        np = tiny_voca.np
        bf = tiny_voca_backend.TinyVocaBackend(self._spec("tiny-voca-de-f", "DE-F"), self.tmp.name)
        bm = tiny_voca_backend.TinyVocaBackend(self._spec("tiny-voca-de-m", "DE-M"), self.tmp.name)
        with patch("aipbx_ai.hf.open_github_download", side_effect=self._fake_urlopen):
            bf.download(lambda _: None)
            bm.download(lambda _: None)
        created = []

        class StubVoice:
            def __init__(self, m, j):
                created.append((m, j))

            def say(self, text, **kw):
                return np.zeros(800, dtype=np.float32)

        with patch("aipbx_ai.engines.piper.espeak_available", return_value=True), \
                patch("aipbx_ai.engines.tiny_voca.TinyVocaVoice", side_effect=StubVoice):
            bf.load()
            bm.load()
            self.assertEqual(len(created), 1)
            pcm = bm.synthesize("Hallo.", 1.0, 8000)
            self.assertEqual(len(pcm), 1600)
            bf.unload()
            self.assertIn(self.model_sha, tiny_voca_backend._engines)
            bm.unload()
            self.assertNotIn(self.model_sha, tiny_voca_backend._engines)


class CatalogueTest(unittest.TestCase):
    def test_tiny_voca_entries_in_registry(self):
        by_id = {s.id: s for s in models.REGISTRY}
        for mid, voice, gender in (("tiny-voca-de-f", "DE-F", "female"), ("tiny-voca-de-m", "DE-M", "male")):
            spec = by_id[mid]
            self.assertEqual(spec.engine, "tiny-voca")
            self.assertEqual(spec.license, "Apache-2.0")
            self.assertTrue(spec.commercial)
            self.assertEqual(spec.languages, ("de-DE",))
            self.assertEqual(spec.gender, gender)
            self.assertEqual(spec.source["voice_name"], voice)
            self.assertEqual(len(spec.source["model"]["sha256"]), 64)
            self.assertEqual(len(spec.source["meta"]["sha256"]), 64)


if __name__ == "__main__":
    unittest.main()
