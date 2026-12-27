"""Tests for TinyASR local STT backend, catalog, HTTP /v1/stt, and voice_requests integration."""
import base64
import gzip
import hashlib
import http.client
import io
import json
import os
import stat
import struct
import sys
import tempfile
import threading
import unittest
import wave
from pathlib import Path
from unittest import mock

from aipbx_ai import custom, models, server, tinyasr_backend, voice_requests


def _make_wav(frames=1600, rate=8000):
    buf = io.BytesIO()
    with wave.open(buf, "wb") as wf:
        wf.setnchannels(1)
        wf.setsampwidth(2)
        wf.setframerate(rate)
        wf.writeframes(struct.pack(f"<{frames}h", *([0] * frames)))
    return buf.getvalue()


def _write_fake_worker(path: Path) -> None:
    script = """#!%s
import json, sys
loaded = {}
for line in sys.stdin:
    line = line.strip()
    if not line:
        continue
    req = json.loads(line)
    cmd = req.get("cmd")
    if cmd == "health":
        resp = {"ok": True, "models": sorted(loaded), "rss_mb": 48.0}
    elif cmd == "load":
        loaded[req["model"]] = req["path"]
        resp = {"ok": True, "model": req["model"], "langs": ["tr", "az"], "load_ms": 12, "rss_mb": 56.0}
    elif cmd == "unload":
        loaded.pop(req["model"], None)
        resp = {"ok": True, "model": req["model"], "rss_mb": 8.0}
    elif cmd == "transcribe":
        mid = req["model"]
        if mid not in loaded:
            resp = {"ok": False, "error": "model not loaded"}
        else:
            phrases = req.get("phrases") or []
            suffix = (" [" + ",".join(phrases) + "]") if phrases else ""
            resp = {
                "ok": True,
                "text": "Merhaba dünya" + suffix,
                "language": req.get("lang") or "tr",
                "audio_seconds": 0.2,
                "elapsed_ms": 15,
                "realtime_factor": 13.3,
                "words_count": 2,
            }
    elif cmd == "shutdown":
        sys.stdout.write(json.dumps({"ok": True}) + "\\n")
        sys.stdout.flush()
        break
    else:
        resp = {"ok": False, "error": "unknown"}
    sys.stdout.write(json.dumps(resp, ensure_ascii=False) + "\\n")
    sys.stdout.flush()
""" % sys.executable
    path.write_text(script, encoding="utf-8")
    path.chmod(stat.S_IRWXU)


class TinyAsrBackendTests(unittest.TestCase):
    def setUp(self):
        tinyasr_backend.shutdown_worker()
        self.tmp = tempfile.TemporaryDirectory()
        self.root = Path(self.tmp.name)
        self.bin_path = self.root / "fake-tinyasr"
        _write_fake_worker(self.bin_path)

    def tearDown(self):
        tinyasr_backend.shutdown_worker()
        self.tmp.cleanup()

    def _make_spec_and_blobs(self):
        raw_vad = b"FAKE-SILERO-VAD-ONNX"
        gz_vad = gzip.compress(raw_vad)
        raw_para = b"FAKE-TINYPAR-TPAR"
        gz_para = gzip.compress(raw_para)
        raw_model = b"FAKE-TZF-TR-AZ-WEIGHTS"
        gz_model = gzip.compress(raw_model)

        blobs = {
            "models/silero_vad.onnx.gz": gz_vad,
            "models/tinypar.tpar.gz": gz_para,
            "models/tr-az.tzf.gz": gz_model,
        }
        spec = models.ModelSpec(
            id="tinyasr-tr-az",
            title="TinyASR Turkish / Azerbaijani",
            kind="stt",
            languages=("tr", "az"),
            license="GPL-3.0-or-later",
            license_url=tinyasr_backend.TINYASR_LICENSE_URL,
            homepage=tinyasr_backend.TINYASR_HOMEPAGE,
            download_mb=30,
            backend=tinyasr_backend.TinyAsrBackend,
            engine="tinyasr",
            commercial=True,
            source={
                "repo": tinyasr_backend.TINYASR_REPO,
                "revision": tinyasr_backend.TINYASR_REVISION,
                "model": {
                    "path": "models/tr-az.tzf.gz",
                    "gz_bytes": len(gz_model),
                    "gz_sha256": hashlib.sha256(gz_model).hexdigest(),
                    "raw_sha256": hashlib.sha256(raw_model).hexdigest(),
                },
            },
        )
        vad_meta = {
            "path": "models/silero_vad.onnx.gz",
            "gz_bytes": len(gz_vad),
            "gz_sha256": hashlib.sha256(gz_vad).hexdigest(),
            "raw_bytes": len(raw_vad),
            "raw_sha256": hashlib.sha256(raw_vad).hexdigest(),
            "max_raw_bytes": 1024 * 1024,
        }
        para_meta = {
            "path": "models/tinypar.tpar.gz",
            "gz_bytes": len(gz_para),
            "gz_sha256": hashlib.sha256(gz_para).hexdigest(),
            "raw_bytes": len(raw_para),
            "raw_sha256": hashlib.sha256(raw_para).hexdigest(),
            "max_raw_bytes": 1024 * 1024,
        }
        return spec, blobs, vad_meta, para_meta

    def test_download_load_transcribe_unload_delete(self):
        spec, blobs, vad_meta, para_meta = self._make_spec_and_blobs()

        def fake_open(url, timeout=60):
            for rel, data in blobs.items():
                if url.endswith("/" + rel):
                    return io.BytesIO(data)
            raise AssertionError(f"unexpected URL: {url}")

        with mock.patch.dict(os.environ, {"AIPBX_TINYASR_BIN": str(self.bin_path)}), \
             mock.patch.object(tinyasr_backend, "SHARED_VAD", vad_meta), \
             mock.patch.object(tinyasr_backend, "SHARED_PARA", para_meta), \
             mock.patch.object(tinyasr_backend.hf, "open_download", side_effect=fake_open):
            backend = tinyasr_backend.TinyAsrBackend(spec, self.root)
            self.assertFalse(backend.installed())
            seen = []
            backend.download(seen.append)
            self.assertEqual(seen[-1], 100)
            self.assertTrue(backend.installed())
            self.assertGreater(backend.disk_bytes(), 0)

            backend.load()
            self.assertEqual(backend.memory_mb, 56)
            res = backend.transcribe(_make_wav(), lang="tr", keyterms=("AiPBX",))
            self.assertEqual(res["text"], "Merhaba dünya [AiPBX]")
            self.assertEqual(res["language"], "tr")

            backend.unload()
            self.assertIsNone(tinyasr_backend._worker)

            backend.delete_files()
            self.assertFalse(backend.installed())
            self.assertFalse(backend.shared_dir.exists())

    def test_checksum_mismatch_rejected(self):
        spec, blobs, vad_meta, para_meta = self._make_spec_and_blobs()
        blobs["models/tr-az.tzf.gz"] = gzip.compress(b"TAMPERED")

        def fake_open(url, timeout=60):
            for rel, data in blobs.items():
                if url.endswith("/" + rel):
                    return io.BytesIO(data)
            raise AssertionError(url)

        with mock.patch.object(tinyasr_backend, "SHARED_VAD", vad_meta), \
             mock.patch.object(tinyasr_backend, "SHARED_PARA", para_meta), \
             mock.patch.object(tinyasr_backend.hf, "open_download", side_effect=fake_open):
            backend = tinyasr_backend.TinyAsrBackend(spec, self.root)
            with self.assertRaisesRegex(RuntimeError, "checksum mismatch"):
                backend.download(lambda _: None)
            self.assertFalse(backend.installed())

    def test_catalog_and_manifest_roundtrip(self):
        tree = [
            {
                "path": "models/pl-cs-sk.tzf.gz",
                "size": 31813763,
                "lfs": {"oid": "66ecf9a7b787e9dc77e8b1eb56357e38f309101ea8c531825b34961f8da891fd"},
            },
            {
                "path": "models/silero_vad.onnx.gz",
                "size": 1936861,
                "lfs": {"oid": "4f4fd094f7d05a852d037c5c190c91fd2c0b87047f4f788da63ad7322e7fbc13"},
            },
        ]
        cat = custom.Catalog(self.root, fetch=lambda url: json.dumps(tree).encode("utf-8"))
        items = cat.tinyasr_models()
        self.assertEqual(len(items), 1)
        self.assertEqual(items[0]["key"], "pl-cs-sk")
        self.assertEqual(items[0]["id"], "tinyasr-pl-cs-sk")
        self.assertIn("Polish", items[0]["title"])

        spec = cat.tinyasr_spec("pl-cs-sk")
        self.assertEqual(spec.kind, "stt")
        self.assertEqual(spec.engine, "tinyasr")
        self.assertEqual(spec.languages, ("pl", "cs", "sk"))
        cat.save(spec)
        reloaded = cat.load_saved()
        self.assertEqual(len(reloaded), 1)
        self.assertEqual(reloaded[0].id, "tinyasr-pl-cs-sk")
        self.assertIs(reloaded[0].backend, tinyasr_backend.TinyAsrBackend)


class FakeSttBackend:
    def __init__(self, spec, data_dir):
        self.spec = spec
        self._installed = True
        self._loaded = False
        self.memory_mb = 64

    def installed(self):
        return self._installed

    def disk_bytes(self):
        return 32 * 1024 * 1024 if self._installed else 0

    def download(self, progress):
        progress(100)
        self._installed = True

    def load(self):
        self._loaded = True

    def unload(self):
        self._loaded = False

    def delete_files(self):
        self._installed = False
        self._loaded = False

    def transcribe(self, wav_bytes, lang="", keyterms=(), beam=4):
        return {
            "text": f"local:{lang or 'tr'}:{len(wav_bytes)}",
            "language": lang or "tr",
            "audio_seconds": 0.2,
            "elapsed_ms": 12,
            "realtime_factor": 16.6,
            "words_count": 1,
        }


class TinyAsrServerAndVoiceRequestsTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.token = "a" * 40
        self.spec = next(s for s in models.REGISTRY if s.id == "tinyasr-tr-az")
        self.tts_spec = next(s for s in models.REGISTRY if s.id == "ema-lightning")
        self.manager = models.ModelManager(
            (self.spec, self.tts_spec),
            self.tmp.name,
            backend_factory=lambda s: FakeSttBackend(s, self.tmp.name),
        )
        self.manager._entries[self.spec.id].state = models.READY
        self.manager._entries[self.spec.id].backend.load()
        self.srv = server.AiServer(("127.0.0.1", 0), self.token, self.manager, catalog=custom.Catalog(self.tmp.name))
        self.port = self.srv.server_address[1]
        self.t = threading.Thread(target=self.srv.serve_forever, daemon=True)
        self.t.start()

    def tearDown(self):
        self.srv.shutdown()
        self.srv.server_close()
        self.tmp.cleanup()

    def _req(self, method, path, body=None, content_type="application/json"):
        headers = {"Authorization": f"Bearer {self.token}"}
        data = None
        if body is not None:
            headers["Content-Type"] = content_type
            data = body if isinstance(body, bytes) else json.dumps(body).encode("utf-8")
        conn = http.client.HTTPConnection("127.0.0.1", self.port, timeout=5)
        try:
            conn.request(method, path, body=data, headers=headers)
            resp = conn.getresponse()
            return resp.status, json.loads(resp.read().decode("utf-8"))
        finally:
            conn.close()

    def test_stt_endpoint_json_and_raw_wav(self):
        wav = _make_wav()
        st, body = self._req("POST", "/v1/stt", {
            "model": "tinyasr-tr-az",
            "lang": "tr",
            "audio_b64": base64.b64encode(wav).decode("ascii"),
            "keyterms": ["AiPBX"],
        })
        self.assertEqual(st, 200)
        self.assertEqual(body["text"], f"local:tr:{len(wav)}")

        st2, body2 = self._req("POST", "/v1/stt?model=tinyasr-tr-az&lang=az", body=wav, content_type="audio/wav")
        self.assertEqual(st2, 200)
        self.assertEqual(body2["text"], f"local:az:{len(wav)}")

    def test_stt_benchmark_endpoint(self):
        st, body = self._req("POST", "/v1/models/tinyasr-tr-az/benchmark", {})
        self.assertEqual(st, 200)
        self.assertGreater(body["audio_seconds"], 0)
        self.assertIn("realtime_factor", body)

    def test_voice_requests_accepts_local_stt_without_stt_cloud(self):
        cfg = voice_requests.validate_config({
            "type": "voice_requests",
            "tts_model": "ema-lightning",
            "stt_model": "tinyasr-tr-az",
            "greeting": "Merhaba",
            "intents": [{"id": "sales", "name": "Sales", "keywords": ["satis"]}],
        }, self.manager)
        self.assertEqual(cfg["stt_model"], "tinyasr-tr-az")
        self.assertNotIn("stt_cloud", cfg)


if __name__ == "__main__":
    unittest.main()
