"""Phase 9 security, concurrency, DSP, SSRF, downloader, and voice-runtime regression tests."""
from __future__ import annotations

import io
import ipaddress
import socket
import struct
import tempfile
import threading
import time
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import MagicMock, patch

from aipbx_ai import (
    ari,
    audio_dsp,
    audiosocket,
    call_registry,
    call_text,
    hf,
    net,
    outbound_navigator,
    realtime,
    secret_refs,
    server,
    wav,
    ws_reader,
)
from aipbx_ai.engines import pinyin, piper, tiny_voca
from aipbx_ai.engines.tiny_voca_de import spell_de


class Phase9SsrfAndNetTest(unittest.TestCase):
    def test_ipv6_loopback_allowed_when_requested_and_imds_always_blocked(self) -> None:
        self.assertFalse(net.is_forbidden_ip(ipaddress.ip_address("::1"), allow_loopback=True))
        self.assertTrue(net.is_forbidden_ip(ipaddress.ip_address("::1"), allow_loopback=False))
        always_blocked = [
            "fd00:ec2::254",          # AWS IPv6 IMDS
            "fe80::1",                # Link-local
            "fec0::1",                # Deprecated site-local
            "ff02::1",                # Multicast
            "100::1",                 # Discard-only
            "2001:db8::1",            # Documentation
            "2001::1",                # Teredo
            "2002:a9fe:a9fe::1",      # 6to4 -> IMDS
            "64:ff9b::a9fe:a9fe",     # NAT64 -> IMDS
            "64:ff9b:1::1",           # NAT64 local-use
            "::ffff:169.254.169.254", # IPv4-mapped IMDS
            "::ffff:0:a9fe:a9fe",     # IPv4-translated
            "::169.254.169.254",      # IPv4-compatible
            "0.0.0.1",                # Unspecified
            "169.254.169.254",        # Cloud IMDS
            "100.100.100.200",        # Alibaba IMDS
            "240.0.0.1",              # Reserved
        ]
        for addr in always_blocked:
            with self.subTest(addr=addr):
                ip = ipaddress.ip_address(addr)
                self.assertTrue(net.is_forbidden_ip(ip, allow_private=True, allow_loopback=True))

    def test_non_canonical_ipv4_zero_port_and_public_cleartext_rejected(self) -> None:
        for bad in (
            "https://2852039166/",
            "https://0177.0.0.1/",
            "https://0x7f.0.0.1/",
            "https://127.1/",
            "https://example.com:0/",
            "http://93.184.216.34/v1",
            "http://api.example.com/v1",
        ):
            with self.subTest(url=bad):
                with self.assertRaises(ValueError):
                    net.validate_url(bad, allow_private=True, allow_loopback=True, allow_cleartext=True, resolve=False)

        # Private/loopback cleartext remains allowed when explicitly opted in.
        net.validate_url("http://127.0.0.1:11434/v1", allow_private=True, allow_loopback=True, allow_cleartext=True, resolve=False)
        net.validate_url("http://10.0.0.5:11434/v1", allow_private=True, allow_cleartext=True, resolve=False)


class Phase9DspAndTextNormTest(unittest.TestCase):
    @unittest.skipIf(audio_dsp.np is None, "numpy required")
    def test_prime_rate_resample_uses_bounded_linear_fallback_and_lru_cache_is_bounded(self) -> None:
        x = audio_dsp.np.zeros(400, dtype=audio_dsp.np.float32)
        out = audio_dsp.resample(x, 100_000_007, 8000)
        self.assertGreaterEqual(len(out), 1)
        self.assertEqual(32, audio_dsp._polyphase.cache_info().maxsize)

    def test_pua_stripping_and_huge_digit_cap(self) -> None:
        self.assertNotIn("\ue001", piper.clean_text("Hello \ue001 world"))
        self.assertNotIn("\ue010", tiny_voca.normalize_text("Hallo \ue010 Welt"))
        with self.assertRaises(ValueError):
            piper.espeak_clauses("hi", ["hi"], "-v;evil")
        # 5000-digit string must neither raise ValueError (int->str 4300 limit) nor explode in length.
        big = "9" * 5000
        out_de = spell_de.spell_de(big)
        self.assertLess(len(out_de), 1000)
        out_zh = pinyin.zh_num(big)
        self.assertLess(len(out_zh), 1000)

    def test_wav_duration_uses_decoded_frames_not_header(self) -> None:
        pcm = b"\x00\x01" * 3200  # 0.2 s at 16 kHz (pcm16_from_wav outputs 16 kHz mono)
        raw = wav.wav_bytes(pcm, 16000)
        decoded, dur = wav.pcm16_from_wav(raw)
        self.assertEqual(pcm, decoded)
        self.assertAlmostEqual(0.2, dur, places=3)


class Phase9DownloaderAndWsTest(unittest.TestCase):
    def test_hf_allowlist_and_stream_size_cap(self) -> None:
        for bad in ("file:///etc/passwd", "http://huggingface.co/a/b", "https://evil.example.com/model.onnx"):
            with self.assertRaises(hf.HfSecurityError):
                hf.open_download(bad)
        with self.assertRaises(hf.HfSecurityError):
            hf.open_github_download("https://evil.example.com/release.onnx")
        with tempfile.TemporaryDirectory() as td:
            part = Path(td) / "model.part"
            with self.assertRaisesRegex(RuntimeError, "size limit"):
                hf.stream_to_file(io.BytesIO(b"x" * 2048), part, max_bytes=512)
            self.assertFalse(part.exists())

    def test_ws_reader_rejects_fragmented_or_oversized_control_frames(self) -> None:
        s1, s2 = socket.socketpair()
        try:
            # Fragmented ping (FIN=0, opcode=0x9)
            s2.sendall(bytes([0x09, 0x00]))
            with self.assertRaisesRegex(ConnectionError, "control frame"):
                ws_reader.WebSocketReader(s1).read_frame()
        finally:
            s1.close()
            s2.close()

        s1, s2 = socket.socketpair()
        try:
            # Oversized control frame (FIN=1, opcode=0x9, len=126 -> 130 bytes)
            s2.sendall(bytes([0x89, 126]) + struct.pack("!H", 130) + b"a" * 130)
            with self.assertRaisesRegex(ConnectionError, "control frame"):
                ws_reader.WebSocketReader(s1).read_frame()
        finally:
            s1.close()
            s2.close()

    def test_locked_socket_close_wakes_blocked_recv_immediately(self) -> None:
        s1, s2 = socket.socketpair()
        try:
            s1.settimeout(10.0)
            ls = ws_reader.LockedSocket(s1)
            done = threading.Event()
            err: list[Exception] = []

            def reader():
                try:
                    ls.recv(64)
                except OSError as exc:
                    err.append(exc)
                finally:
                    done.set()

            t = threading.Thread(target=reader, daemon=True)
            t.start()
            time.sleep(0.05)
            t0 = time.monotonic()
            ls.close()
            self.assertTrue(done.wait(timeout=1.5), "close() did not wake blocked recv()")
            self.assertLess(time.monotonic() - t0, 1.0)
            self.assertTrue(err)
        finally:
            s2.close()


class Phase9CallRuntimeAndSecurityTest(unittest.TestCase):
    def test_pbx_tools_key_distinct_from_dialplan_key_and_dot_segment_blocked(self) -> None:
        tok = "s" * 32
        self.assertNotEqual(call_text.dialplan_key(tok), call_text.pbx_tools_key(tok))
        self.assertEqual(
            "https://crm.example.com/items/abc?caller=100&did=200&app=1",
            call_text.lookup_url("https://crm.example.com/items/{query}", "100", "200", 1, query="abc"),
        )
        dot_url = call_text.lookup_url("https://crm.example.com/items/{query}/info", "100", "200", 1, query="..")
        self.assertIn("/%2E%2E/", dot_url)
        self.assertNotIn("/../", dot_url)

    def test_secret_refs_and_realtime_block_host_exfiltration(self) -> None:
        cfg = {
            "provider": "openai",
            "api_key": "sk-secret",
            "ws_url": "wss://attacker.example/realtime",
            "base_url": "https://attacker.example/v1",
        }
        with patch.object(realtime, "ALLOW_PRIVATE_WS", False):
            url, _ = realtime._resolve_ws_endpoint(cfg)
            self.assertTrue(url.startswith("wss://api.openai.com/v1/realtime"))
            q_url, _ = realtime._resolve_ws_endpoint({
                "provider": "qwen",
                "api_key": "q-key",
                "base_url": "https://evil.example.com/v1",
                "ws_url": "wss://evil.example.com/api-ws/v1/realtime",
            })
            self.assertTrue(q_url.startswith("wss://dashscope-intl.aliyuncs.com/"))

        ref = secret_refs.reference_config(5, {"realtime_cloud": dict(cfg)})
        self.assertNotIn("ws_url", ref["realtime_cloud"])
        self.assertNotIn("base_url", ref["realtime_cloud"])

    def test_outbound_navigator_blocks_feature_codes_and_passes_context_and_perm_group(self) -> None:
        self.assertEqual("", outbound_navigator._clean_number("*72"))
        self.assertEqual("", outbound_navigator._clean_number("#100"))
        self.assertEqual("+905321234567", outbound_navigator._clean_number("+90 532 123 45 67"))
        self.assertEqual("from-internal-g3", outbound_navigator._clean_outbound_context("from-internal-g3"))
        self.assertEqual("from-internal-pbx", outbound_navigator._clean_outbound_context("evil-context"))

        originated: list[dict] = []
        mgr = SimpleNamespace(
            client=SimpleNamespace(
                originate=lambda **kw: (originated.append(kw) or {"id": "orig-p9"}),
                hangup=lambda *_a, **_kw: None,
                destroy_bridge=lambda *_a, **_kw: None,
            ),
            app_name="aipbx-ai",
            audiosocket_host="127.0.0.1",
            audiosocket_port=8791,
            register_ext_channel=lambda _c: None,
            unregister_ext_channel=lambda _c: None,
            get_caller_channel_id=lambda _u: "",
        )
        reg = call_registry.CallRegistry(MagicMock(), "t" * 32)
        nav = outbound_navigator.OutboundNavigator(mgr, reg)
        try:
            bad = nav.start_navigation("*72100", "1001")
            self.assertFalse(bad["ok"])
            ok = nav.start_navigation("02125551234", "1001", outbound_context="from-internal-g2", permission_group_id=7)
            self.assertTrue(ok["ok"])
            # Second concurrent job for same extension rejected by per-ext cap.
            dup = nav.start_navigation("02125559999", "1001")
            self.assertFalse(dup["ok"])
            deadline = time.monotonic() + 2.0
            while not originated and time.monotonic() < deadline:
                time.sleep(0.02)
            self.assertTrue(originated)
            self.assertEqual("Local/02125551234@from-internal-g2/n", originated[0]["endpoint"])
            self.assertEqual({"__PERMISSION_GROUP_ID": "7"}, originated[0].get("variables"))
            nav.on_ari_event({"type": "ChannelDestroyed", "channel": {"id": "orig-p9"}})
        finally:
            reg.close()

    def test_ari_stasis_end_hangs_up_transferred_peer_and_stale_listener_fires(self) -> None:
        calls_seen: list[tuple] = []
        cli = SimpleNamespace(
            answer=lambda c: calls_seen.append(("answer", c)),
            create_bridge=lambda _t="mixing": {"id": "br-xfer"},
            add_channel=lambda b, c: calls_seen.append(("add", b, c)),
            remove_channel=lambda b, c: calls_seen.append(("rem", b, c)),
            destroy_bridge=lambda b: calls_seen.append(("destroy", b)),
            external_media=lambda **kw: {"id": kw.get("channel_id")},
            originate=lambda **kw: {"id": "orig-x"},
            hangup=lambda c, reason="normal": calls_seen.append(("hangup", c)),
            list_channels=lambda: [],
        )
        mgr = ari.AriSessionManager(cli)
        stale_called: list[set[str]] = []
        mgr.add_stale_listener(lambda live: stale_called.append(set(live)))

        u = "11111111-2222-3333-4444-555555555555"
        mgr.handle_event({"type": "StasisStart", "args": ["1", u], "channel": {"id": "caller-1"}})
        t = threading.Timer(0.05, lambda: mgr.handle_event({"type": "StasisStart", "args": ["xfer", u], "channel": {"id": "target-1"}}))
        t.start()
        self.assertTrue(mgr.transfer_with_announce(u, "PJSIP/200", timeout=2))
        t.join()

        # StasisEnd alone must hang up surviving peer and destroy bridge.
        mgr.handle_event({"type": "StasisEnd", "channel": {"id": "caller-1"}})
        self.assertIn(("hangup", "target-1"), calls_seen)
        self.assertIn(("destroy", "br-xfer"), calls_seen)

        mgr.cleanup_stale()
        self.assertEqual([set()], stale_called)

    def test_audiosocket_frame_cap_and_server_bearer_only_ari_routes(self) -> None:
        self.assertEqual(4096, audiosocket.MAX_AUDIO_FRAME_BYTES)
        reg = call_registry.CallRegistry(MagicMock(), "a" * 32)
        try:
            srv = server.AiServer(("127.0.0.1", 0), "a" * 32, MagicMock(), MagicMock(), calls=reg)
            t = threading.Thread(target=srv.serve_forever, daemon=True)
            t.start()
            try:
                port = srv.server_address[1]
                key = call_text.dialplan_key("a" * 32)
                # Dialplan ?key= query auth must be rejected (401) on /v1/ari/dtmf and /v1/outbound/navigate.
                with self.assertRaises(net.HttpResponseError) as ctx:
                    net.http_request(
                        "POST",
                        f"http://127.0.0.1:{port}/v1/ari/dtmf?key={key}",
                        headers={"Content-Type": "application/json"},
                        body=b'{"call_uuid":"u","digits":"1"}',
                        allow_loopback=True,
                        allow_cleartext=True,
                    )
                self.assertEqual(401, ctx.exception.status)
            finally:
                srv.shutdown()
                srv.server_close()
                t.join(timeout=2.0)
        finally:
            reg.close()


if __name__ == "__main__":
    unittest.main()
