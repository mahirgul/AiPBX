"""Catalogue search: Piper voices from the index, pinned and checked when added."""
import hashlib
import json
import os
import sys
import tempfile
import unittest

sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))

from aipbx_ai import custom  # noqa: E402

CFG = b'{"audio": {"sample_rate": 22050}}'
KEY = "tr_TR-dfki-medium"
VDIR = "tr/tr_TR/dfki/medium"
INDEX = {
    KEY: {"key": KEY, "name": "dfki", "quality": "medium", "num_speakers": 1,
          "language": {"code": "tr_TR", "name_english": "Turkish", "country_english": "Türkiye"},
          "files": {f"{VDIR}/{KEY}.onnx": {"size_bytes": 63 * 1024 * 1024, "md5_digest": "x"},
                    f"{VDIR}/{KEY}.onnx.json": {"size_bytes": len(CFG), "md5_digest": hashlib.md5(CFG).hexdigest()},
                    f"{VDIR}/MODEL_CARD": {"size_bytes": 10, "md5_digest": "y"}}},
    "de_DE-bad key!": {"files": {}},
}


def fake_hub(card="* License: CC0\n", cfg=CFG):
    def fetch(url, timeout=30):
        if url.endswith("/voices.json"):
            return json.dumps(INDEX).encode()
        if url.endswith("/api/models/rhasspy/piper-voices"):
            return json.dumps({"sha": "abc123"}).encode()
        if "/tree/abc123/" in url:
            return json.dumps([{"path": f"{VDIR}/{KEY}.onnx", "lfs": {"oid": "f" * 64}},
                               {"path": f"{VDIR}/{KEY}.onnx.json"}]).encode()
        if url.endswith(".onnx.json"):
            return cfg
        if url.endswith("/MODEL_CARD"):
            return card.encode()
        raise AssertionError(url)
    return fetch


class CatalogTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()

    def tearDown(self):
        self.tmp.cleanup()

    def test_list_skips_bad_keys_and_marks_known(self):
        cat = custom.Catalog(self.tmp.name, fetch=fake_hub())
        voices = cat.piper_voices()
        self.assertEqual([v["key"] for v in voices], [KEY])
        self.assertEqual((voices[0]["size_mb"], voices[0]["registered"], voices[0]["model_id"]), (63, False, "piper-tr-tr-dfki-medium"))
        known = {f"{VDIR}/{KEY}.onnx": "piper-tr"}
        self.assertEqual(cat.piper_voices(known)[0]["model_id"], "piper-tr")
        self.assertTrue(cat.piper_voices(known)[0]["registered"])

    def test_spec_is_pinned_and_licence_read(self):
        spec = custom.Catalog(self.tmp.name, fetch=fake_hub()).piper_spec(KEY)
        self.assertEqual(spec.source["revision"], "abc123")
        self.assertEqual(spec.source["files"][f"{VDIR}/{KEY}.onnx"], "f" * 64)
        self.assertEqual(spec.source["files"][f"{VDIR}/{KEY}.onnx.json"], hashlib.sha256(CFG).hexdigest())
        self.assertEqual((spec.license, spec.commercial, spec.custom, spec.languages), ("CC0", True, True, ("tr-TR",)))

    def test_noncommercial_and_finetuned_are_flagged(self):
        nc = custom.Catalog(self.tmp.name, fetch=fake_hub("* License: CC BY-NC-SA 4.0\n")).piper_spec(KEY)
        self.assertFalse(nc.commercial)
        ft = custom.Catalog(self.tmp.name, fetch=fake_hub("* License: CC0\nFine-tuned from lessac\n")).piper_spec(KEY)
        self.assertFalse(ft.commercial)
        self.assertIn("Fine-tuned", ft.note)

    def test_changed_config_is_refused(self):
        with self.assertRaisesRegex(custom.CatalogError, "does not match"):
            custom.Catalog(self.tmp.name, fetch=fake_hub(cfg=b"{}")).piper_spec(KEY)

    def test_unknown_or_odd_key(self):
        cat = custom.Catalog(self.tmp.name, fetch=fake_hub())
        for key in ("xx_XX-none-low", "../../etc", 42):
            with self.assertRaises(custom.CatalogError):
                cat.piper_spec(key)

    def test_manifest_round_trip(self):
        cat = custom.Catalog(self.tmp.name, fetch=fake_hub())
        spec = cat.piper_spec(KEY)
        cat.save(spec)
        (back,) = custom.Catalog(self.tmp.name).load_saved()
        self.assertEqual(back.id, spec.id)
        self.assertEqual(back.source, spec.source)
        self.assertTrue(back.custom)
        self.assertIs(back.backend, custom.PiperBackend)

    def test_unsupported_piper_voices_are_filtered_and_rejected(self):
        idx = dict(INDEX)
        jp_key = "ja_JP-kokoro-medium"
        jp_dir = "ja/ja_JP/kokoro/medium"
        jp_cfg = b'{"audio": {"sample_rate": 22050}, "phoneme_type": "japanese"}'
        idx[jp_key] = {
            "key": jp_key, "name": "kokoro", "quality": "medium", "num_speakers": 1,
            "language": {"code": "ja_JP", "name_english": "Japanese", "country_english": "Japan"},
            "files": {
                f"{jp_dir}/{jp_key}.onnx": {"size_bytes": 63 * 1024 * 1024, "md5_digest": "x"},
                f"{jp_dir}/{jp_key}.onnx.json": {"size_bytes": len(jp_cfg), "md5_digest": hashlib.md5(jp_cfg).hexdigest()},
                f"{jp_dir}/MODEL_CARD": {"size_bytes": 10, "md5_digest": "y"},
            },
        }
        zh_key = "zh_CN-chaowen-medium"
        zh_dir = "zh/zh_CN/chaowen/medium"
        zh_cfg = b'{"audio": {"sample_rate": 22050}, "phoneme_type": "pinyin"}'
        idx[zh_key] = {
            "key": zh_key, "name": "chaowen", "quality": "medium", "num_speakers": 1,
            "language": {"code": "zh_CN", "name_english": "Chinese", "country_english": "China"},
            "files": {
                f"{zh_dir}/{zh_key}.onnx": {"size_bytes": 63 * 1024 * 1024, "md5_digest": "x"},
                f"{zh_dir}/{zh_key}.onnx.json": {"size_bytes": len(zh_cfg), "md5_digest": hashlib.md5(zh_cfg).hexdigest()},
                f"{zh_dir}/MODEL_CARD": {"size_bytes": 10, "md5_digest": "y"},
            },
        }

        def fetch(url, timeout=30):
            if url.endswith("/voices.json"):
                return json.dumps(idx).encode()
            if url.endswith("/api/models/rhasspy/piper-voices"):
                return json.dumps({"sha": "abc123"}).encode()
            if f"/tree/abc123/{jp_dir}" in url:
                return json.dumps([{"path": f"{jp_dir}/{jp_key}.onnx", "lfs": {"oid": "a" * 64}}]).encode()
            if f"/tree/abc123/{zh_dir}" in url:
                return json.dumps([{"path": f"{zh_dir}/{zh_key}.onnx", "lfs": {"oid": "b" * 64}}]).encode()
            if url.endswith(f"{jp_key}.onnx.json"):
                return jp_cfg
            if url.endswith(f"{zh_key}.onnx.json"):
                return zh_cfg
            if url.endswith("/MODEL_CARD"):
                return b"* License: CC0\n"
            raise AssertionError(url)

        cat = custom.Catalog(self.tmp.name, fetch=fetch)
        keys = [v["key"] for v in cat.piper_voices()]
        self.assertIn(zh_key, keys)
        self.assertNotIn(jp_key, keys)
        with self.assertRaisesRegex(custom.CatalogError, "unsupported voice phoneme_type: japanese"):
            cat.piper_spec(jp_key)
        spec = cat.piper_spec(zh_key)
        self.assertEqual(spec.id, "piper-zh-cn-chaowen-medium")


if __name__ == "__main__":
    unittest.main()
