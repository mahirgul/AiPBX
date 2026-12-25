"""Regression tests for Domain B audit fixes (K1, K2, K7, Y5, Y9, Y10, Y13, O1, O6, O7, O8, O9, L4)."""
from __future__ import annotations

import http.client
import http.server
import json
import os
import queue
import random
import socket
import struct
import tempfile
import threading
import time
import unittest
import uuid
from types import SimpleNamespace
from unittest.mock import MagicMock, Mock, patch

from aipbx_ai import (
    ari,
    audiosocket,
    call_media,
    call_registry,
    call_session,
    call_text,
    call_tools,
    call_turn,
    calls,
    credential_broker,
    gateway,
    pbx_tools,
    secret_refs,
    server,
    voice_requests,
)


def _pcm_frames(amplitude: int, count: int, seed: int = 1) -> bytes:
    rng = random.Random(seed)
    return b"".join(struct.pack("<h", rng.randint(-amplitude, amplitude)) for _ in range(160 * count))


class K1PbxToolsTest(unittest.TestCase):
    def test_header_auth_default_timeout_and_no_redirect(self) -> None:
        seen_paths: list[str] = []
        seen_methods: list[str] = []

        class RedirectHandler(http.server.BaseHTTPRequestHandler):
            def do_POST(self):
                seen_methods.append("POST")
                seen_paths.append(self.path)
                self.send_response(302)
                self.send_header("Location", f"http://127.0.0.1:{self.server.server_address[1]}/redirected")
                self.end_headers()

            def do_GET(self):
                seen_methods.append("GET")
                seen_paths.append(self.path)
                self.send_response(200)
                self.end_headers()
                self.wfile.write(b'{"ok":true,"text":"should never follow"}')

            def log_message(self, *args):
                pass

        srv = http.server.HTTPServer(("127.0.0.1", 0), RedirectHandler)
        t = threading.Thread(target=srv.serve_forever, daemon=True)
        t.start()
        try:
            port = srv.server_address[1]
            client = pbx_tools.PbxToolsClient(url=f"http://127.0.0.1:{port}/api/internal_ai_tools.php", key="mysecret")
            self.assertEqual(10.0, client.timeout)
            res = client.execute("find_person", {"query": "Ali"})
            self.assertFalse(res["ok"])
            self.assertEqual(["POST"], seen_methods)
            self.assertEqual(["/api/internal_ai_tools.php"], seen_paths)
        finally:
            srv.shutdown()
            srv.server_close()
            t.join(timeout=2.0)


class K2TransferRouteIdTest(unittest.TestCase):
    def test_pbx_tool_transfer_sets_ext_route_id_and_dialplan_result(self) -> None:
        reg = call_registry.CallRegistry(MagicMock(), "t" * 32)
        try:
            key = reg.key.decode("ascii")
            sess = call_session.CallSession(5, "ema", "100", "200", "u-1", kind=voice_requests.APP_TYPE)
            sess.config = {
                "conversation": True,
                "intents": [],
                "pbx_tools": [{"name": "transfer_call", "description": "Transfer", "parameters": {"type": "object", "properties": {}}}],
            }
            reg._reserve(sess, 4)
            vcall = calls.VoiceRequestsCall(reg, Mock(), sess, SimpleNamespace(gone=threading.Event()))
            with patch("aipbx_ai.pbx_tools.PbxToolsClient.execute", return_value={
                "ok": True,
                "kind": "action",
                "text": "Transferring to 1005.",
                "action": {"type": "transfer", "target": "1005"},
            }) as mock_exec:
                vcall.resolve_lookup("transfer_call", {"target": "1005"})
            # O7: live registry HMAC key used when pbx_tools_key is omitted from config
            self.assertEqual("1005", sess.intent)
            self.assertEqual("ext:1005", sess.route_id)
            self.assertEqual({"id": "1005", "name": "1005", "route_id": "ext:1005"}, vcall.matched)
            self.assertEqual("ext:1005", reg.result_for_dialplan(sess.uuid, key))

            vcall.save("matched")
            reg.finish(sess, "matched")
            self.assertEqual("ext:1005", reg.result_for_dialplan(sess.uuid, key))
        finally:
            reg.close()

    def test_pbx_tools_uses_live_registry_key_when_omitted_from_config(self) -> None:
        reg = call_registry.CallRegistry(MagicMock(), "live-secret-token")
        try:
            sess = call_session.CallSession(5, "ema", "100", "200", "u-2", kind=voice_requests.APP_TYPE)
            sess.config = {
                "conversation": True,
                "intents": [],
                "pbx_tools": [{"name": "find_person", "description": "Find", "parameters": {"type": "object", "properties": {}}}],
            }
            vcall = calls.VoiceRequestsCall(reg, Mock(), sess, SimpleNamespace(gone=threading.Event()))
            captured_keys: list[str] = []

            def fake_init(self_cli, url="http://127.0.0.1/api/internal_ai_tools.php", key="", timeout=10.0):
                captured_keys.append(key)
                self_cli.url, self_cli.key, self_cli.timeout = url, key, timeout

            with patch.object(pbx_tools.PbxToolsClient, "__init__", fake_init), \
                 patch.object(pbx_tools.PbxToolsClient, "execute", return_value={"ok": True, "text": "Found"}):
                vcall.resolve_lookup("find_person", {"query": "Ali"})
            self.assertEqual([reg.pbx_tools_key], captured_keys)
            self.assertNotEqual(reg.key.decode("ascii"), reg.pbx_tools_key)
        finally:
            reg.close()


class K7Y13AriHardeningTest(unittest.TestCase):
    def _make_client(self):
        class FakeClient:
            def __init__(self):
                self.calls = []
                self.fail_add_bridge = None
                self.fail_remove = False
                self.live_channels = []

            def list_channels(self):
                return list(self.live_channels)

            def answer(self, ch):
                self.calls.append(("answer", ch))

            def create_bridge(self, t="mixing"):
                self.calls.append(("create_bridge", t))
                return {"id": "br-1"}

            def add_channel(self, bid, ch):
                if bid == self.fail_add_bridge:
                    raise ari.AriError("bridge gone")
                self.calls.append(("add_channel", bid, ch))

            def remove_channel(self, bid, ch):
                self.calls.append(("remove_channel", bid, ch))
                if self.fail_remove:
                    raise ari.AriError("already gone")

            def destroy_bridge(self, bid):
                self.calls.append(("destroy_bridge", bid))

            def external_media(self, **kw):
                self.calls.append(("external_media", kw))
                return {"id": kw.get("channel_id") or "ext-1"}

            def continue_in_dialplan(self, ch, **kw):
                self.calls.append(("continue", ch))

            def hangup(self, ch, reason="normal"):
                self.calls.append(("hangup", ch))

            def originate(self, **kw):
                self.calls.append(("originate", kw))
                return {"id": kw.get("channel_id") or "orig-1"}

            def play(self, ch, media):
                self.calls.append(("play", ch, media))
                return {}

            def send_dtmf(self, ch, dtmf, between=100, duration=100):
                self.calls.append(("send_dtmf", ch, dtmf))

        return FakeClient()

    def test_late_external_media_stasis_start_never_attaches_caller(self) -> None:
        cli = self._make_client()
        mgr = ari.AriSessionManager(cli)
        uid = "11111111-2222-3333-4444-555555555555"
        mgr.handle_event({"type": "StasisStart", "args": ["7", uid], "channel": {"id": "PJSIP/100-1"}})
        ext_kw = [c[1] for c in cli.calls if c[0] == "external_media"][0]
        self.assertEqual("ext_media", ext_kw.get("app_args"))

        mgr.release_call(uid)
        before = len(cli.calls)
        # Late ExternalMedia StasisStart variants after _ext_channels was already cleaned up
        for ev in (
            {"type": "StasisStart", "args": ["ext_media"], "channel": {"id": uid}},
            {"type": "StasisStart", "args": [], "channel": {"id": uid}},
            {"type": "StasisStart", "args": ["7", uid], "channel": {"id": "ext-late", "name": "AudioSocket/127.0.0.1:8791-abc"}},
        ):
            mgr.handle_event(ev)
        self.assertEqual(before, len(cli.calls))

    def test_release_and_rebridge_cancel_pending_join_timers_and_rebridge_error_returns_false(self) -> None:
        cli = self._make_client()
        plain_add = cli.add_channel

        def not_in_stasis(bid, ch):
            if ch.startswith("u-"):
                raise ari.AriError('422: Channel not in Stasis application')
            plain_add(bid, ch)

        cli.add_channel = not_in_stasis
        mgr = ari.AriSessionManager(cli)
        mgr.handle_event({"type": "StasisStart", "args": ["1", "u-rel"], "channel": {"id": "c-1"}})
        t1 = mgr._pending_join["u-rel"][3]
        self.assertTrue(mgr.release_call("u-rel"))
        self.assertNotIn("u-rel", mgr._pending_join)
        self.assertTrue(t1.finished.is_set())

        mgr.handle_event({"type": "StasisStart", "args": ["1", "u-reb"], "channel": {"id": "c-2"}})
        t2 = mgr._pending_join["u-reb"][3]
        cli.fail_add_bridge = "br-target"
        self.assertFalse(mgr.rebridge_caller("u-reb", "br-target"))
        self.assertNotIn("u-reb", mgr._pending_join)
        self.assertTrue(t2.finished.is_set())

    def test_send_dtmf_unknown_call_returns_false_and_dtmf_length_capped(self) -> None:
        cli = self._make_client()
        mgr = ari.AriSessionManager(cli)
        self.assertFalse(mgr.send_dtmf_for_call("unknown-uuid", "123"))
        self.assertEqual([], [c for c in cli.calls if c[0] == "send_dtmf"])

        real_cli = ari.AriClient("http://127.0.0.1:8088/ari", "u", "p")
        with self.assertRaises(ari.AriError):
            real_cli.send_dtmf("ch-1", "w" * 33)

    def test_transfer_with_announce_handles_remove_error_and_destroys_transferred_bridge(self) -> None:
        cli = self._make_client()
        cli.fail_remove = True
        mgr = ari.AriSessionManager(cli)
        uid = "aaaaaaaa-1111-2222-3333-444444444444"
        mgr.handle_event({"type": "StasisStart", "args": ["1", uid], "channel": {"id": "caller-1"}})

        def answer():
            mgr.handle_event({"type": "StasisStart", "args": ["xfer", uid], "channel": {"id": "target-1"}})

        t = threading.Timer(0.03, answer)
        t.start()
        ok = mgr.transfer_with_announce(uid, "PJSIP/200", timeout=2)
        t.join()
        self.assertTrue(ok)
        # Pre-generated channel_id passed to originate
        orig_kw = [c[1] for c in cli.calls if c[0] == "originate"][0]
        self.assertTrue(orig_kw.get("channel_id", "").startswith("xfer-"))
        # Even though remove_channel raised AriError, ext channel was still hung up!
        self.assertIn(("hangup", uid), cli.calls)
        self.assertNotIn(("destroy_bridge", "br-1"), cli.calls)

        # When caller hangs up later, remaining target is hung up and transferred bridge is destroyed
        mgr.handle_event({"type": "ChannelDestroyed", "channel": {"id": "caller-1"}})
        self.assertIn(("hangup", "target-1"), cli.calls)
        self.assertIn(("destroy_bridge", "br-1"), cli.calls)

    def test_ari_runner_survives_generic_exception_and_uses_tls_for_https(self) -> None:
        cli = self._make_client()
        mgr = ari.AriSessionManager(cli)
        events_seen: list[str] = []

        def flaky_handle(ev):
            events_seen.append(ev["type"])
            if ev["type"] == "Boom":
                raise RuntimeError("unexpected callback crash")

        mgr.handle_event = flaky_handle
        runner = ari.AriRunner("http://127.0.0.1:8088/ari", "u", "p", mgr)
        frames = [
            (0x1, json.dumps({"type": "Boom"}).encode()),
            (0x1, json.dumps({"type": "AfterBoom"}).encode()),
            (0x8, b""),
        ]

        class FakeReader:
            def read_frame(self):
                if frames:
                    return frames.pop(0)
                runner._stop.set()
                return (0x8, b"")

        fake_sock = MagicMock()

        def fake_connect():
            runner._reader = FakeReader()
            if not frames:
                runner._stop.set()
            return fake_sock

        runner._connect_ws = fake_connect
        with patch("aipbx_ai.ari.log.exception"):
            runner._run()
        self.assertEqual(["Boom", "AfterBoom"], events_seen)

        # Verify HTTPS wraps TCP socket in TLS
        tls_runner = ari.AriRunner("https://ari.example.com:8089/ari", "u", "p", mgr)
        raw_sock = MagicMock()
        wrapped_sock = MagicMock()
        ctx = MagicMock()
        ctx.wrap_socket.return_value = wrapped_sock
        with patch("aipbx_ai.ari.socket.create_connection", return_value=raw_sock), \
             patch("aipbx_ai.ari.net.tls_context", return_value=ctx), \
             patch("aipbx_ai.ari.WebSocketReader") as mock_reader_cls:
            mock_reader_cls.return_value.read_upgrade.return_value = None
            sock = tls_runner._connect_ws()
        self.assertIs(sock, wrapped_sock)
        ctx.wrap_socket.assert_called_once_with(raw_sock, server_hostname="ari.example.com")


class Y5O6CallTurnTest(unittest.TestCase):
    def _make_vcall(self, **cfg_over):
        sess = call_session.CallSession(1, "ema", "100", "200", "u-turn", kind=voice_requests.APP_TYPE)
        cfg = {
            "barge_in": True,
            "listen_seconds": 7,
            "silence_seconds": 4,
            "line_profile": "normal",
            "end_of_turn": "fixed",
            "threshold": 0.5,
            "conversation": False,
        }
        cfg.update(cfg_over)
        sess.config = cfg
        reg = SimpleNamespace(manager=None, apps=None)
        reader = SimpleNamespace(gone=threading.Event())
        vcall = calls.VoiceRequestsCall(reg, Mock(), sess, reader)
        return vcall

    def test_barge_in_triggers_on_exact_10_frames_even_when_start_clamped_at_zero(self) -> None:
        vcall = self._make_vcall(barge_in=True, listen_seconds=2)
        # 15 calibration quiet frames? No: speak immediately from frame 0 (start clamped to 0!)
        # 15 quiet frames first (indices 0..14) then 10 loud frames (indices 15..24):
        # first_loud = 15, start = max(0, 15 - 15) = 0, last_loud = 24 -> 24 - 15 == 9 == BARGE_FRAMES - 1!
        # Also test speaking at frame 2 (indices 2..11, 10 loud frames + 15 cal window).
        audio = _pcm_frames(40, 2) + _pcm_frames(9000, call_turn.BARGE_FRAMES) + _pcm_frames(40, 5)
        pcm_prompt = b"\x01\x00" * 8000  # 1s prompt

        def feeder():
            deadline = time.monotonic() + 2.0
            while vcall.session.listen_q is None and time.monotonic() < deadline:
                time.sleep(0.005)
            q = vcall.session.listen_q
            for i in range(0, len(audio), 320):
                q.put(("audio", time.monotonic(), audio[i:i + 320]))
                time.sleep(0.002)

        t = threading.Thread(target=feeder, daemon=True)
        t.start()
        played, pre = vcall.play_interruptible(pcm_prompt)
        t.join(timeout=2.0)
        self.assertTrue(played)
        self.assertIsNotNone(pre)
        _, listener, started, digits, _ = pre
        self.assertEqual([], digits)
        self.assertTrue(listener.heard)
        # started must be clamped to at least now - listen_seconds / 2
        self.assertGreaterEqual(started, time.monotonic() - vcall.config["listen_seconds"] / 2.0 - 0.5)

    def test_barge_in_resets_probe_on_finished_utterance_preventing_single_frame_false_trigger(self) -> None:
        vcall = self._make_vcall(barge_in=True, listen_seconds=7)
        # Patch BARGE_FRAMES to 15 while probe uses start_frames=10 via a custom Listener so a 10-frame
        # burst finishes ("speech") without triggering barge-in, then a single loud frame later must NOT trigger.
        orig_listener = call_turn.Listener

        def short_start_listener(*a, **k):
            k["start_frames"] = 3
            return orig_listener(*a, **k)

        # 15 quiet + 4 loud (sets start, < 10 BARGE_FRAMES) + 45 quiet (finishes utterance -> "speech") + 15 quiet + 1 loud
        audio = (
            _pcm_frames(40, 15)
            + _pcm_frames(9000, 4)
            + _pcm_frames(40, 45)
            + _pcm_frames(40, 15)
            + _pcm_frames(9000, 1)
        )
        pcm_prompt = b"\x01\x00" * 1600  # 0.2s prompt

        def feeder_and_end():
            deadline = time.monotonic() + 2.0
            while vcall.session.listen_q is None and time.monotonic() < deadline:
                time.sleep(0.005)
            q = vcall.session.listen_q
            for i in range(0, len(audio), 320):
                q.put(("audio", time.monotonic(), audio[i:i + 320]))
            time.sleep(0.05)
            with vcall._mu:
                if vcall._current is not None:
                    vcall._current["ends"] = time.monotonic() - 0.01

        t = threading.Thread(target=feeder_and_end, daemon=True)
        t.start()
        with patch.object(call_turn, "Listener", side_effect=short_start_listener):
            played, pre = vcall.play_interruptible(pcm_prompt)
        t.join(timeout=2.0)
        self.assertTrue(played)
        self.assertIsNone(pre)

    def test_o6_smart_end_of_turn_ignores_early_deepgram_speech_final(self) -> None:
        class FakeTurn:
            def complete(self, pcm):
                return 0.0  # caller not finished yet

        class FakeDg:
            def __init__(self, *a, **k):
                self.closed = False

            def connect(self):
                pass

            def send_audio(self, data):
                pass

            def speech_final_ready(self):
                return True  # Deepgram says speech_final immediately at 300ms

            def finish(self, timeout=1.5):
                return "merhaba"

            def close(self):
                self.closed = True

        # In smart mode, Deepgram speech_final_ready() must NOT end the turn with reason="speech_final"
        vcall_smart = self._make_vcall(
            end_of_turn="smart",
            listen_seconds=3,
            stt_cloud={"provider": "deepgram", "api_key": "dg-key"},
            intents=[],
        )
        vcall_smart.detectors = lambda: (None, FakeTurn())

        def feed_audio(vcall):
            deadline = time.monotonic() + 2.0
            while vcall.session.listen_q is None and time.monotonic() < deadline:
                time.sleep(0.005)
            q = vcall.session.listen_q
            # 15 quiet + 10 loud + 100 quiet (smart turn returns 0.0 until TURN_CAP_FRAMES=80 -> "speech")
            frames = _pcm_frames(40, 15) + _pcm_frames(9000, 10) + _pcm_frames(40, 90)
            for i in range(0, len(frames), 320):
                q.put(("audio", time.monotonic(), frames[i:i + 320]))

        t1 = threading.Thread(target=feed_audio, args=(vcall_smart,), daemon=True)
        t1.start()
        with patch("aipbx_ai.deepgram_stream.DeepgramStream", FakeDg):
            att_smart = vcall_smart.listen()
        t1.join(timeout=2.0)
        self.assertEqual("speech", att_smart["reason"])

        # In fixed mode, Deepgram speech_final_ready() DOES cut off early with reason="speech_final"
        vcall_fixed = self._make_vcall(
            end_of_turn="fixed",
            listen_seconds=3,
            stt_cloud={"provider": "deepgram", "api_key": "dg-key"},
            intents=[],
        )
        t2 = threading.Thread(target=feed_audio, args=(vcall_fixed,), daemon=True)
        t2.start()
        with patch("aipbx_ai.deepgram_stream.DeepgramStream", FakeDg):
            att_fixed = vcall_fixed.listen()
        t2.join(timeout=2.0)
        self.assertEqual("speech_final", att_fixed["reason"])


class Y10LookupUrlInterpolationTest(unittest.TestCase):
    def test_query_and_path_placeholders_with_safe_encoding(self) -> None:
        # Query placeholder with special chars (must be safely encoded, not inject params)
        u1 = call_text.lookup_url("https://crm.example.com/api?no={order_no}&phone={caller}", "+90555", "200", 7, query="A&evil=1")
        self.assertIn("no=A%26evil%3D1", u1)
        self.assertIn("phone=%2B90555", u1)
        self.assertNotIn("&q=", u1)

        # JSON dict query maps keys to matching placeholders
        u2 = call_text.lookup_url(
            "https://crm.example.com/orders/{order_no}?zip={zip}",
            "100", "200", 7,
            query=json.dumps({"order_no": "ORD/42", "zip": "34000"}),
        )
        self.assertIn("/orders/ORD%2F42?", u2)
        self.assertIn("zip=34000", u2)
        self.assertNotIn("&q=", u2)

        # Plain URL without custom placeholders preserves &q= suffix
        u3 = call_text.lookup_url("https://crm.example.com/room", "101", "", 9, query="12")
        self.assertTrue(u3.endswith("&q=12"))


class Y13LookupCancellationAndBrokerPoolTest(unittest.TestCase):
    def test_lookup_exits_on_hangup_and_cancelled_lookup_does_not_mutate_state(self) -> None:
        sess = call_session.CallSession(1, "ema", "100", "200", "u-cancel", kind=voice_requests.APP_TYPE)
        sess.config = {
            "waiting_phrases": [],
            "intents": [],
            "pbx_tools": [{"name": "transfer_call", "description": "Transfer", "parameters": {"type": "object", "properties": {}}}],
            "pbx_tools_key": "k",
        }
        reader = SimpleNamespace(gone=threading.Event())
        reg = SimpleNamespace(apps=SimpleNamespace(cached=lambda *a: b""), key=b"k")
        vcall = calls.VoiceRequestsCall(reg, Mock(), sess, reader)
        vcall.play_interruptible = lambda pcm, stop_when=None: (True, None)

        release_bg = threading.Event()
        bg_finished = threading.Event()

        def slow_execute(*a, **k):
            release_bg.wait(2.0)
            try:
                return {"ok": True, "text": "Transferring", "action": {"type": "transfer", "target": "7891"}}
            finally:
                bg_finished.set()

        def hangup_soon():
            time.sleep(0.08)
            reader.gone.set()

        t = threading.Thread(target=hangup_soon, daemon=True)
        t.start()
        t0 = time.monotonic()
        with patch.object(call_tools, "LOOKUP_PROMPT_DELAY", 0.02), \
             patch("aipbx_ai.pbx_tools.PbxToolsClient.execute", side_effect=slow_execute):
            with self.assertRaises(call_tools.LookupInterrupted):
                vcall.lookup("transfer_call", {"target": "7891"})
        elapsed = time.monotonic() - t0
        t.join(timeout=2.0)
        self.assertLess(elapsed, 1.0)  # exited immediately on hangup instead of hanging 2s

        # Let background thread finish now and verify cancelled lookup did NOT mutate session/call state!
        release_bg.set()
        self.assertTrue(bg_finished.wait(2.0))
        time.sleep(0.05)
        self.assertIsNone(vcall.matched)
        self.assertIsNone(sess.intent)
        self.assertIsNone(sess.route_id)

    def test_credential_broker_separate_pools_prevent_deadlock(self) -> None:
        self.assertIs(credential_broker._slots_for(b'{"knowledge_app": 1, "query": "x"}\n'), credential_broker.LOOKUP_SLOTS)
        self.assertIs(credential_broker._slots_for(b'{"db_app": 1}\n'), credential_broker.LOOKUP_SLOTS)
        self.assertIs(credential_broker._slots_for(b'{"request_id": "abc", "payload_hash": "def"}\n'), credential_broker.CRED_SLOTS)
        self.assertIs(credential_broker._slots_for(b'{"secret_ref": "app:1:llm:openai"}\n'), credential_broker.CRED_SLOTS)
        self.assertIsNone(credential_broker._slots_for(b'not-json\n'))

        # Saturate all 8 LOOKUP_SLOTS; CRED_SLOTS must still acquire freely!
        for _ in range(8):
            self.assertTrue(credential_broker.LOOKUP_SLOTS.acquire(blocking=False))
        try:
            self.assertFalse(credential_broker.LOOKUP_SLOTS.acquire(blocking=False))
            self.assertTrue(credential_broker.CRED_SLOTS.acquire(blocking=False))
            credential_broker.CRED_SLOTS.release()
        finally:
            for _ in range(8):
                credential_broker.LOOKUP_SLOTS.release()


class O1O7O8O9ConfigSweepServerTest(unittest.TestCase):
    def _base_cfg(self, **over):
        cfg = {
            "type": "voice_requests",
            "tts_model": "cloud:openai",
            "tts_cloud": {"provider": "openai", "api_key": "sk-test-123456"},
            "stt_model": "cloud:openai",
            "stt_cloud": {"provider": "openai", "api_key": "sk-test-123456"},
            "greeting": "Hello",
            "intents": [{"id": "sales", "name": "Sales", "keywords": ["sales"]}],
        }
        cfg.update(over)
        return cfg

    def test_o1_timezone_validation_and_o7_pbx_tools_key_stripped_on_disk(self) -> None:
        cfg_ok = voice_requests.validate_config(self._base_cfg(timezone="Europe/Istanbul"))
        self.assertEqual("Europe/Istanbul", cfg_ok["timezone"])

        for bad_tz in ("", "   ", "Invalid/Zone_XYZ", 123):
            cfg_bad = voice_requests.validate_config(self._base_cfg(timezone=bad_tz))
            self.assertNotIn("timezone", cfg_bad)

        with tempfile.TemporaryDirectory() as tmp:
            store = voice_requests.AppStore(manager=None, data_dir=tmp)
            store.put(7, self._base_cfg(
                pbx_tools=[{"name": "find_person", "description": "Find", "parameters": {"type": "object", "properties": {}}}],
                pbx_tools_key="super-secret-hmac-key",
            ))
            with open(os.path.join(tmp, "apps", "7.json"), encoding="utf-8") as fh:
                raw_on_disk = fh.read()
            self.assertNotIn("pbx_tools_key", raw_on_disk)
            self.assertNotIn("super-secret-hmac-key", raw_on_disk)

    def test_o7_sweep_saves_timeout_before_on_finish_and_save_hangup_does_not_overwrite(self) -> None:
        reg = call_registry.CallRegistry(MagicMock(), "t" * 32, max_call_seconds=5.0)
        try:
            sess = call_session.CallSession(5, "ema", "100", "200", "u-to", kind=voice_requests.APP_TYPE)
            sess.config = {"conversation": True, "intents": []}
            reg._reserve(sess, 4)
            reg.claim(sess.uuid)
            sess.connected = time.monotonic() - 10.0

            result_seen_in_on_finish = []
            reg.on_finish = lambda call_uuid: result_seen_in_on_finish.append(reg.results.get(call_uuid))

            reg.sweep()
            self.assertEqual(1, len(result_seen_in_on_finish))
            self.assertIsNotNone(result_seen_in_on_finish[0])
            self.assertEqual("timeout", result_seen_in_on_finish[0]["result"])
            self.assertTrue(sess.timed_out)

            # Exiting call thread calling save("hangup") must NOT overwrite "timeout"
            vcall = calls.VoiceRequestsCall(reg, Mock(), sess, SimpleNamespace(gone=threading.Event()))
            returned = vcall.save("hangup")
            self.assertEqual("timeout", returned)
            self.assertEqual("timeout", reg.results.get(sess.uuid)["result"])
        finally:
            reg.close()

    def test_o8_stale_matched_cleared_before_not_understood(self) -> None:
        reg = call_registry.CallRegistry(MagicMock(), "t" * 32)
        try:
            sess = call_session.CallSession(5, "ema", "100", "200", "u-o8", kind=voice_requests.APP_TYPE)
            sess.config = {
                "conversation": True,
                "builtin_agent": True,
                "max_turns": 1,
                "retries": 0,
                "intents": [],
                "llm_cloud": {"provider": "openai", "api_key": "sk-test-123456"},
            }
            vcall = calls.VoiceRequestsCall(reg, Mock(), sess, SimpleNamespace(gone=threading.Event()))
            # Simulate a stale match left when builtin_agent breaks out (e.g., TTS failure) to not_understood
            vcall.matched = {"id": "7891", "name": "7891", "route_id": "ext:7891"}
            sess.intent = "7891"
            sess.route_id = "ext:7891"
            vcall.opening_audio = lambda cfg: b""
            vcall.play_interruptible = lambda pcm, stop_when=None: (True, None)
            vcall.listen = lambda pre=None: {"reason": "speech", "transcript": "hi", "dtmf": "", "speech_seconds": 0.5, "score": 0.0}
            vcall.speak = lambda text, **kw: b""  # TTS failure triggers break -> fallthrough to not_understood
            vcall.prompt = lambda key: b""
            vcall._finish = lambda pcm, res: vcall.save(res)

            with patch("aipbx_ai.conversation.next_step", return_value={"action": "reply", "say": "Transferring...", "intent": None, "summary": ""}):
                res = vcall._converse()
            self.assertEqual("not_understood", res)
            self.assertIsNone(vcall.matched)
            self.assertEqual("none", reg.result_for_dialplan(sess.uuid, reg.key.decode("ascii")))
        finally:
            reg.close()

    def test_server_health_embed_key_redaction_gateway_headers_and_dtmf_404(self) -> None:
        self.assertEqual("/v1/calls/abc?key=***&x=1", server._redact_key("/v1/calls/abc?key=secret99&x=1"))

        mgr = MagicMock()
        mgr.describe_all.return_value = []
        mgr.disk.return_value = {"used_mb": 0, "limit_mb": 100}
        srv = server.AiServer(("127.0.0.1", 0), "a" * 32, mgr)
        port = srv.server_address[1]
        t = threading.Thread(target=srv.serve_forever, daemon=True)
        t.start()
        try:
            def req(method, path, body=None, headers=None):
                conn = http.client.HTTPConnection("127.0.0.1", port, timeout=5)
                h = {"Authorization": "Bearer " + "a" * 32}
                if headers:
                    h.update(headers)
                conn.request(method, path, body=body, headers=h)
                resp = conn.getresponse()
                raw = resp.read()
                conn.close()
                return resp.status, json.loads(raw)

            st, health = req("GET", "/v1/health")
            self.assertEqual(200, st)
            self.assertIn("embed", health["gateway"]["operations"])

            # Transfer-Encoding rejected on /v1/gateway/execute
            st_chunked, _ = req("POST", "/v1/gateway/execute", body=b"{}", headers={"Transfer-Encoding": "chunked"})
            self.assertEqual(400, st_chunked)

            # Content-Length with surrounding whitespace accepted on /v1/gateway/execute
            raw_sock = socket.create_connection(("127.0.0.1", port), timeout=5)
            try:
                http_req = (
                    b"POST /v1/gateway/execute HTTP/1.1\r\n"
                    b"Host: 127.0.0.1\r\n"
                    + f"Authorization: Bearer {'a' * 32}\r\n".encode()
                    + b"Content-Length:  2 \r\n\r\n{}"
                )
                raw_sock.sendall(http_req)
                resp_bytes = raw_sock.recv(4096)
                self.assertIn(b"200 OK", resp_bytes)
            finally:
                raw_sock.close()

            # DTMF returns 404 when unknown call_uuid and 400 when > 32 digits
            ari_mock = Mock()
            ari_mock.send_dtmf_for_call.return_value = False
            srv.calls.ari_manager = ari_mock
            st_404, _ = req("POST", "/v1/ari/dtmf", body=json.dumps({"call_uuid": "missing", "digits": "123"}).encode())
            self.assertEqual(404, st_404)
            st_400, _ = req("POST", "/v1/ari/dtmf", body=json.dumps({"call_uuid": "missing", "digits": "1" * 33}).encode())
            self.assertEqual(400, st_400)
        finally:
            srv.calls.close()
            srv.shutdown()
            srv.server_close()
            t.join(timeout=2.0)


class L4AudioSocketMediaSessionTest(unittest.TestCase):
    def test_play_checks_session_closed_and_pads_short_final_chunk(self) -> None:
        reg = call_registry.CallRegistry(MagicMock(), "t" * 32)
        try:
            sess = call_session.CallSession(1, "ema", "100", "200", "u-pad")
            sess.pcm = b"\x01\x02" * 100  # 200 bytes (< 320 FRAME_BYTES)
            sent_packets: list[bytes] = []

            class FakeConn:
                def sendall(self, data):
                    sent_packets.append(data)

            reader = SimpleNamespace(gone=threading.Event(), reason="")
            asrv = object.__new__(audiosocket.AudioSocketServer)
            res = asrv._play(FakeConn(), sess, reader)
            self.assertEqual("played", res)
            # First packet is audio: 3-byte header + 320-byte zero-padded payload
            kind, length = struct.unpack_from(">BH", sent_packets[0])
            self.assertEqual(call_media.KIND_AUDIO, kind)
            self.assertEqual(call_media.FRAME_BYTES, length)
            self.assertEqual(sess.pcm + b"\x00" * 120, sent_packets[0][3:])

            # Closed session exits _play immediately without sending frames
            sent_packets.clear()
            sess.state = call_session.DONE
            sess.result = "timeout"
            res2 = asrv._play(FakeConn(), sess, reader)
            self.assertEqual("timeout", res2)
            self.assertEqual([], sent_packets)
        finally:
            reg.close()

    def test_call_media_pump_zero_pads_short_final_chunk(self) -> None:
        sess = call_session.CallSession(1, "ema", "100", "200", "u-pump", kind=voice_requests.APP_TYPE)
        sess.config = {}
        sent_packets: list[bytes] = []

        class FakeConn:
            def sendall(self, data):
                sent_packets.append(data)

        vcall = calls.VoiceRequestsCall(SimpleNamespace(), FakeConn(), sess, SimpleNamespace(gone=threading.Event()))
        vcall._pump_thread.start()
        try:
            short_pcm = b"\x05\x00" * 50  # 100 bytes (< 320)
            self.assertTrue(vcall.play(short_pcm))
        finally:
            vcall._stop_pump.set()
            vcall._pump_thread.join(timeout=2.0)
        audio_payloads = [p[3:] for p in sent_packets if p[0] == call_media.KIND_AUDIO]
        self.assertTrue(all(len(p) == call_media.FRAME_BYTES for p in audio_payloads))
        self.assertIn(short_pcm + b"\x00" * 220, audio_payloads)

    def test_read_uuid_updates_remaining_timeout_per_iteration(self) -> None:
        timeouts: list[float] = []
        uid_bytes = uuid.uuid4().bytes
        wire = struct.pack(">BH", call_media.KIND_UUID, 16) + uid_bytes
        chunks = [wire[:5], wire[5:12], wire[12:]]

        class FakeConn:
            def settimeout(self, t):
                timeouts.append(t)

            def recv(self, n):
                time.sleep(0.03)
                return chunks.pop(0) if chunks else b""

        with patch.object(audiosocket, "UUID_WAIT", 1.0):
            got_uid, rest = audiosocket.AudioSocketServer._read_uuid(FakeConn())
        self.assertEqual(str(uuid.UUID(bytes=uid_bytes)), got_uid)
        self.assertEqual(b"", rest)
        self.assertEqual(3, len(timeouts))
        self.assertGreater(timeouts[0], timeouts[-1])

    def test_call_session_downsamples_16khz_slin16_to_8khz(self) -> None:
        sess = call_session.CallSession(1, "ema", "100", "200", "u-16k")
        q: queue.Queue = queue.Queue()
        sess.listen_q = q
        # 4 samples at 16 kHz: (100, 300), (-200, -400) -> averaged 8 kHz samples: (200, -300)
        pcm16k = struct.pack("<4h", 100, 300, -200, -400)
        sess.audio_in(0x12, pcm16k)
        self.assertEqual(1, sess.inbound_frames)
        self.assertEqual(8, sess.inbound_bytes)
        self.assertEqual(16000, sess.inbound_rate)
        kind, _ts, pcm8k = q.get_nowait()
        self.assertEqual("audio", kind)
        self.assertEqual(struct.pack("<2h", 200, -300), pcm8k)

        # Unsupported rate (e.g. 0x16 = 48 kHz) warns once and doesn't crash
        with patch("aipbx_ai.call_session.log.warning") as mock_warn:
            sess.audio_in(0x16, b"\x00" * 16)
            sess.audio_in(0x16, b"\x00" * 16)
        self.assertEqual(1, mock_warn.call_count)


if __name__ == "__main__":
    unittest.main()
