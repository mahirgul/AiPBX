"""Regression tests covering Domain C Voice Engine audit fixes (K2-K7, Y6-Y8, Y11-Y12, O3-O8, L2, L4)."""
from __future__ import annotations

import base64
import hashlib
import http.client
import json
import queue
import socket
import struct
import threading
import time
import unittest
from types import SimpleNamespace
from unittest.mock import MagicMock, Mock, patch

from aipbx_ai import (
    cloud_llm,
    cloud_stt,
    cloud_tts,
    conversation,
    deepgram_stream,
    langs,
    net,
    outbound_navigator,
    realtime,
    ws_reader,
)
from aipbx_ai.call_registry import CallRegistry
from aipbx_ai.call_session import CallSession
from aipbx_ai.calls import VoiceRequestsCall
from aipbx_ai.deepgram_stream import DeepgramStream
from aipbx_ai.outbound_navigator import OutboundNavigator, _clean_dtmf
from aipbx_ai.realtime import (
    MAX_TOOL_CALLS_PER_CALL,
    MAX_TOOL_CALLS_PER_TURN,
    RealtimeCall,
    _FRAME_BYTES,
)
from aipbx_ai.ws_reader import WS_GUID, LockedSocket, WebSocketReader


def _server_ws_frame(payload: bytes, opcode: int = 0x1) -> bytes:
    n = len(payload)
    hdr = bytearray([0x80 | opcode])
    if n < 126:
        hdr.append(n)
    else:
        hdr.append(126)
        hdr.extend(struct.pack("!H", n))
    return bytes(hdr) + payload


def _read_masked_frame(sock: socket.socket) -> tuple[int, bytes] | None:
    hdr = b""
    while len(hdr) < 2:
        chunk = sock.recv(2 - len(hdr))
        if not chunk:
            return None
        hdr += chunk
    opcode = hdr[0] & 0x0F
    length = hdr[1] & 0x7F
    if length == 126:
        length = struct.unpack("!H", sock.recv(2))[0]
    mask = sock.recv(4)
    data = bytearray()
    while len(data) < length:
        chunk = sock.recv(length - len(data))
        if not chunk:
            break
        data.extend(chunk)
    return opcode, bytes(b ^ mask[i & 3] for i, b in enumerate(data))


def _make_fake_call(**cfg_over):
    cfg = {
        "greeting": "Merhaba",
        "instructions": "Help callers.",
        "stt_lang": "tr",
        "intents": [{"id": "sales", "name": "Sales", "route_id": "route-sales"}],
        "realtime_cloud": {
            "provider": "openai",
            "api_key": "sk-test-key",
            "model": "gpt-realtime",
            "voice": "alloy",
            "lang": "tr",
        },
    }
    cfg.update(cfg_over)
    session = SimpleNamespace(
        app=1,
        uuid="call-uuid-1",
        caller="05320001122",
        caller_name="Ali",
        did="02120000000",
        verified_customer="",
        auth_ext="",
        caller_memory="",
        context="",
        intent="",
        route_id="",
        summary="",
        transcript="",
        result="",
        dtmf=[],
        notes=[],
        note=lambda text: session.notes.append(text),
    )
    call = SimpleNamespace(
        config=cfg,
        session=session,
        registry=SimpleNamespace(key="reg-fallback-key", results=Mock()),
        reader=SimpleNamespace(audio=queue.Queue()),
        _stop_pump=threading.Event(),
        _pump_thread=threading.Thread(target=lambda: None),
        sent_pcm=[],
        conn=None,
        matched=None,
        summary="",
        saved_result="",
        _gone=False,
    )
    call._pump_thread.start()
    call.gone = lambda: call._gone
    call._send_pcm = lambda frame: call.sent_pcm.append(frame)
    call.save = lambda res: setattr(call, "saved_result", res)
    return call


class RealtimeAuditFixesTest(unittest.TestCase):
    def test_k4_residual_buffer_no_mid_speech_zeros_and_3000_queue(self) -> None:
        rt = RealtimeCall(_make_fake_call())
        self.assertEqual(3000, rt._out_q.maxsize)

        # Feed two non-aligned chunks (200 bytes + 200 bytes = 400 bytes -> 1 full 320-byte frame + 80 bytes buffered).
        a = b"\x11\x22" * 100  # 200 bytes
        b = b"\x33\x44" * 100  # 200 bytes
        rt._enqueue_pcm(a)
        self.assertEqual(0, rt._out_q.qsize())
        rt._enqueue_pcm(b)
        self.assertEqual(1, rt._out_q.qsize())
        frame1 = rt._out_q.get_nowait()
        self.assertEqual(a + b[:120], frame1)
        self.assertNotIn(b"\x00\x00", frame1)  # zero silence was NOT injected mid-speech

        # Flush pads only the final 80-byte remainder at end-of-turn.
        rt._flush_playback()
        self.assertEqual(1, rt._out_q.qsize())
        frame2 = rt._out_q.get_nowait()
        self.assertEqual(_FRAME_BYTES, len(frame2))
        self.assertEqual(b[120:], frame2[:80])
        self.assertEqual(b"\x00" * 240, frame2[80:])

        # _clear_playback clears residual buffer too.
        rt._enqueue_pcm(b"\x55\x66" * 50)
        rt._clear_playback()
        rt._flush_playback()
        self.assertTrue(rt._out_q.empty())

    def test_k2_static_and_pbx_transfer_coexist_with_route_id_and_instruction(self) -> None:
        call = _make_fake_call(
            intents=[{"id": "sales", "name": "Sales", "route_id": "r-sales"}],
            pbx_tools=[{"name": "transfer_call", "description": "Transfer to ext"}],
            pbx_tools_key="",  # also tests O7 fallback to registry.key
        )
        rt = RealtimeCall(call)
        xfer = next(t for t in rt._build_tools() if t["name"] == "transfer_call")
        self.assertNotIn("enum", xfer["parameters"]["properties"]["target"])
        self.assertIn("sales: Sales", xfer["description"])
        self.assertIn("extension", xfer["description"].lower())

        # Static target routes through static intent without calling PBX tools.
        with patch("aipbx_ai.pbx_tools.PbxToolsClient.execute") as m_exec:
            ended, out = rt._execute_tool("transfer_call", {"target": "sales", "summary": "Needs sales"})
        self.assertTrue(ended)
        m_exec.assert_not_called()
        self.assertEqual("r-sales", call.matched["route_id"])
        self.assertIn("instruction", json.loads(out))

        # Discovered extension routes through PbxToolsClient with registry.key fallback, sets ext:<target> + instruction.
        call.matched = None
        call.session.intent = ""
        call.session.route_id = ""
        used_keys: list[str] = []

        def fake_exec(self_cli, name, args, caller=None):
            used_keys.append(self_cli.key)
            return {"ok": True, "text": "Transferring to 204", "action": {"type": "transfer", "target": "204"}}

        with patch("aipbx_ai.pbx_tools.PbxToolsClient.execute", new=fake_exec):
            ended2, out2 = rt._execute_tool("transfer_call", {"target": "204", "summary": "Wants ext 204"})
        self.assertTrue(ended2)
        self.assertEqual(["reg-fallback-key"], used_keys)
        self.assertEqual("ext:204", call.matched["route_id"])
        self.assertEqual("ext:204", call.session.route_id)
        parsed = json.loads(out2)
        self.assertEqual("transferring", parsed["status"])
        self.assertIn("instruction", parsed)

    def test_k3_caller_memory_and_handover_context_injected_into_instructions(self) -> None:
        call = _make_fake_call()
        call.session.caller_memory = "Prefers morning callbacks."
        call.session.context = "First assistant verified order #55."
        instr = RealtimeCall(call)._instructions()
        self.assertIn("Prefers morning callbacks.", instr)
        self.assertIn("First assistant verified order #55.", instr)
        self.assertLess(instr.index("Help callers."), instr.index("Prefers morning callbacks."))

    def test_k6_qwen_pcm16_voice_mapping_and_no_whisper_transcription(self) -> None:
        call = _make_fake_call(
            realtime_cloud={
                "provider": "qwen",
                "api_key": "q-key",
                "model": "qwen-omni-turbo-realtime",
                "voice": "alloy",
                "lang": "tr",
            }
        )
        rt = RealtimeCall(call)
        sent: list[dict] = []
        # 24 kHz PCM16: 480 samples -> 160 samples at 8 kHz = 320 bytes = 1 full frame
        pcm24 = struct.pack("<480h", *([1200] * 480))
        events = [
            {"type": "response.audio.delta", "item_id": "q1", "delta": base64.b64encode(pcm24).decode("ascii")},
            {"type": "response.done"},
            None,
        ]

        class _FakeWs:
            def send_json(self, obj):
                sent.append(obj)

            def recv_json(self):
                return events.pop(0) if events else None

        rt._run_openai_protocol(_FakeWs())
        sess = sent[0]["session"]
        self.assertEqual("Chelsie", sess["voice"])
        self.assertEqual("pcm16", sess["input_audio_format"])
        self.assertEqual("pcm16", sess["output_audio_format"])
        self.assertNotIn("input_audio_transcription", sess)
        self.assertEqual(1, rt._out_q.qsize())

        # Upstream for Qwen upsamples 8 kHz -> 16 kHz PCM16 (not G.711 ulaw).
        rt2 = RealtimeCall(call)
        rt2._upstream_ready.set()
        in_q: queue.Queue = queue.Queue()
        in_q.put(("audio", 0.0, struct.pack("<160h", *([500] * 160))))
        up_sent: list[dict] = []

        class _UpWs:
            def send_json(self, obj):
                up_sent.append(obj)
                rt2._stop.set()

        rt2._pump_upstream(_UpWs(), in_q)
        self.assertEqual("input_audio_buffer.append", up_sent[0]["type"])
        raw_up = base64.b64decode(up_sent[0]["audio"])
        # 160 samples @ 8 kHz -> 318 samples @ 16 kHz (Catmull-Rom holds last sample) = 636 bytes (not 160-byte ulaw!)
        self.assertGreater(len(raw_up), 500)

    def test_qwen_workspace_maas_url_and_openai_compat_pcm16(self) -> None:
        from aipbx_ai.realtime import _resolve_ws_endpoint, _uses_pcm16_audio

        # #255: Qwen derives workspace host from base_url and appends ?model= to ws_url override.
        ws_from_base, hdr = _resolve_ws_endpoint({
            "provider": "qwen",
            "api_key": "q-key",
            "base_url": "https://ws-abc123.cn-beijing.maas.aliyuncs.com/compatible-mode/v1",
            "model": "qwen3.8-omni-flash-realtime",
        })
        self.assertEqual(
            "wss://ws-abc123.cn-beijing.maas.aliyuncs.com/api-ws/v1/realtime?model=qwen3.8-omni-flash-realtime",
            ws_from_base,
        )
        self.assertEqual("Bearer q-key", hdr["Authorization"])

        ws_override, _ = _resolve_ws_endpoint({
            "provider": "qwen",
            "api_key": "q-key",
            "ws_url": "wss://ws-sg.ap-southeast-1.maas.aliyuncs.com/api-ws/v1/realtime",
            "model": "qwen-audio-3.0-realtime-plus",
        })
        self.assertEqual(
            "wss://ws-sg.ap-southeast-1.maas.aliyuncs.com/api-ws/v1/realtime?model=qwen-audio-3.0-realtime-plus",
            ws_override,
        )

        # #253: PCM16 detection for Qwen, explicit openai_compat audio_format, and *.aliyuncs.com endpoints.
        self.assertTrue(_uses_pcm16_audio({"provider": "qwen"}))
        self.assertFalse(_uses_pcm16_audio({"provider": "openai"}))
        self.assertFalse(_uses_pcm16_audio({"provider": "openai_compat", "ws_url": "wss://voice.example.com/v1/realtime"}))
        self.assertTrue(_uses_pcm16_audio({"provider": "openai_compat", "audio_format": "pcm16"}))
        self.assertTrue(_uses_pcm16_audio({
            "provider": "openai_compat",
            "ws_url": "wss://ws-123.cn-beijing.maas.aliyuncs.com/api-ws/v1/realtime",
        }))
        self.assertFalse(_uses_pcm16_audio({
            "provider": "openai_compat",
            "audio_format": "g711_ulaw",
            "ws_url": "wss://ws-123.cn-beijing.maas.aliyuncs.com/api-ws/v1/realtime",
        }))

        # openai_compat GA with PCM16 negotiates audio/pcm (16k in / 24k out) and downsamples 24k->8k.
        call = _make_fake_call(realtime_cloud={
            "provider": "openai_compat",
            "protocol": "openai_ga",
            "audio_format": "pcm16",
            "api_key": "k",
            "ws_url": "wss://ws-123.cn-beijing.maas.aliyuncs.com/api-ws/v1/realtime",
            "model": "qwen-audio-3.0-realtime-plus",
            "lang": "en",
        })
        rt = RealtimeCall(call)
        sent: list[dict] = []
        pcm24 = struct.pack("<480h", *([800] * 480))
        events = [
            {"type": "response.output_audio.delta", "item_id": "a1", "delta": base64.b64encode(pcm24).decode("ascii")},
            {"type": "response.done"},
            None,
        ]

        class _FakeWs:
            def send_json(self, obj):
                sent.append(obj)

            def recv_json(self):
                return events.pop(0) if events else None

        rt._run_openai_protocol(_FakeWs())
        audio_cfg = sent[0]["session"]["audio"]
        self.assertEqual({"type": "audio/pcm", "rate": 16000}, audio_cfg["input"]["format"])
        self.assertEqual({"type": "audio/pcm", "rate": 24000}, audio_cfg["output"]["format"])
        self.assertEqual(1, rt._out_q.qsize())

    def test_opening_response_create_empty_conversation_retries_once(self) -> None:
        from aipbx_ai.realtime import _needs_conversation_item

        self.assertTrue(_needs_conversation_item({
            "param": "response.create",
            "message": "Cannot create response: conversation has no messages or no user message.",
        }))
        self.assertFalse(_needs_conversation_item({"param": "session.update", "message": "no messages"}))
        self.assertFalse(_needs_conversation_item({"param": "response.create", "message": "rate limit"}))
        self.assertFalse(_needs_conversation_item("not-a-dict"))

        # Opening error triggers ONE conversation.item.create + ONE retry response.create;
        # a repeated error afterwards does not loop.
        call = _make_fake_call(realtime_cloud={"provider": "qwen", "api_key": "q-key", "model": "qwen-omni-turbo-realtime", "lang": "en"})
        rt = RealtimeCall(call)
        sent: list[dict] = []
        events = [
            {"type": "error", "error": {"param": "response.create", "message": "Cannot create response: conversation has no messages or no user message."}},
            {"type": "error", "error": {"param": "response.create", "message": "Cannot create response: conversation has no messages or no user message."}},
            {"type": "response.done"},
            None,
        ]

        class _FakeWs:
            def send_json(self, obj):
                sent.append(obj)

            def recv_json(self):
                return events.pop(0) if events else None

        rt._run_openai_protocol(_FakeWs())
        types = [m.get("type") for m in sent]
        self.assertEqual(["session.update", "response.create", "conversation.item.create", "response.create"], types)
        note_text = sent[2]["item"]["content"][0]["text"]
        self.assertIn("not the caller", note_text)
        self.assertIn("English", note_text)

        # Mid-call error after a response.* event must NOT trigger opening greeting retry.
        call2 = _make_fake_call(realtime_cloud={"provider": "qwen", "api_key": "q-key", "model": "qwen-omni-turbo-realtime", "lang": "en"})
        rt2 = RealtimeCall(call2)
        sent2: list[dict] = []
        events2 = [
            {"type": "response.created"},
            {"type": "response.done"},
            {"type": "error", "error": {"param": "response.create", "message": "Cannot create response: conversation has no messages or no user message."}},
            None,
        ]

        class _FakeWs2:
            def send_json(self, obj):
                sent2.append(obj)

            def recv_json(self):
                return events2.pop(0) if events2 else None

        rt2._run_openai_protocol(_FakeWs2())
        self.assertEqual(["session.update", "response.create"], [m.get("type") for m in sent2])

    def test_y6_barge_in_false_and_no_spurious_truncate_or_cancel_after_done(self) -> None:
        # 1) barge_in=False must not clear playback, truncate, or cancel on speech_started.
        call = _make_fake_call(barge_in=False)
        rt = RealtimeCall(call)
        sent: list[dict] = []
        audio_b64 = base64.b64encode(b"\x55" * 160).decode("ascii")
        events = [
            {"type": "response.created"},
            {"type": "response.output_audio.delta", "item_id": "it1", "delta": audio_b64},
            {"type": "input_audio_buffer.speech_started"},
            None,
        ]

        class _Ws:
            def send_json(self, obj):
                sent.append(obj)

            def recv_json(self):
                return events.pop(0) if events else None

        rt._run_openai_protocol(_Ws())
        types = [m.get("type") for m in sent]
        self.assertNotIn("conversation.item.truncate", types)
        self.assertNotIn("response.cancel", types)
        self.assertFalse(rt._out_q.empty())

        # 2) After response.done and drained queue, speech_started must not send truncate or cancel.
        call2 = _make_fake_call(barge_in=True)
        rt2 = RealtimeCall(call2)
        sent2: list[dict] = []
        events2 = [
            {"type": "response.created"},
            {"type": "response.done"},
            {"type": "input_audio_buffer.speech_started"},
            None,
        ]

        class _Ws2:
            def send_json(self, obj):
                sent2.append(obj)

            def recv_json(self):
                return events2.pop(0) if events2 else None

        rt2._run_openai_protocol(_Ws2())
        types2 = [m.get("type") for m in sent2]
        self.assertNotIn("conversation.item.truncate", types2)
        self.assertNotIn("response.cancel", types2)

        # 3) Unauthorized send_dtmf and collect_dtmf are rejected.
        rt3 = RealtimeCall(_make_fake_call(pbx_tools=[]))
        self.assertFalse(json.loads(rt3._execute_tool("collect_dtmf", {})[1])["ok"])
        self.assertFalse(json.loads(rt3._execute_tool("send_dtmf", {"digits": "123"})[1])["ok"])

    def test_y7_parallel_tool_calls_single_response_create_async_asr_and_tool_cap(self) -> None:
        # Parallel tool calls in one active response emit only ONE response.create on response.done.
        call = _make_fake_call(tools=[{"name": "order", "description": "Order lookup"}])
        call.resolve_lookup = lambda tool, query, source=None: f"{tool}:{query}"
        rt = RealtimeCall(call)
        sent: list[dict] = []
        events = [
            {"type": "response.created"},
            {"type": "response.function_call_arguments.done", "name": "lookup", "call_id": "c1",
             "arguments": json.dumps({"tool": "order", "query": "A1"})},
            {"type": "response.function_call_arguments.done", "name": "lookup", "call_id": "c2",
             "arguments": json.dumps({"tool": "order", "query": "A2"})},
            {"type": "response.done"},
            None,
        ]

        class _Ws:
            def send_json(self, obj):
                sent.append(obj)

            def recv_json(self):
                return events.pop(0) if events else None

        rt._run_openai_protocol(_Ws())
        # Initial response.create + ONE follow-up response.create after BOTH function_call_output items.
        types = [m.get("type") for m in sent]
        self.assertEqual(
            ["session.update", "response.create", "conversation.item.create", "conversation.item.create", "response.create"],
            types,
        )

        # Delayed ASR transcript arriving after assistant spoke must NOT clear _spoke_in_turn.
        rt2 = RealtimeCall(_make_fake_call())
        sent2: list[dict] = []
        audio_b64 = base64.b64encode(b"\x55" * 160).decode("ascii")
        events2 = [
            {"type": "response.created"},
            {"type": "response.output_audio.delta", "item_id": "i1", "delta": audio_b64},
            {"type": "conversation.item.input_audio_transcription.completed", "transcript": "Satışa bağla"},
            {"type": "response.function_call_arguments.done", "name": "transfer_call", "call_id": "c3",
             "arguments": json.dumps({"target": "sales", "summary": "Sales"})},
            {"type": "response.done"},
            None,
        ]

        class _Ws2:
            def send_json(self, obj):
                sent2.append(obj)

            def recv_json(self):
                return events2.pop(0) if events2 else None

        rt2._run_openai_protocol(_Ws2())
        fn_out = next(m["item"]["output"] for m in sent2 if m.get("type") == "conversation.item.create")
        self.assertNotIn("instruction", json.loads(fn_out))
        # No second response.create after transfer_call because assistant already spoke!
        self.assertEqual(1, sum(1 for m in sent2 if m.get("type") == "response.create"))

        # Tool call safety cap stops runaway loops.
        rt3 = RealtimeCall(_make_fake_call(tools=[{"name": "order", "description": "Order lookup"}]))
        rt3.call.resolve_lookup = lambda tool, query, source=None: "ok"
        for _ in range(MAX_TOOL_CALLS_PER_TURN):
            _, out = rt3._run_tool("lookup", {"tool": "order", "query": "x"})
            self.assertEqual("ok", out)
        _, capped = rt3._run_tool("lookup", {"tool": "order", "query": "x"})
        self.assertFalse(json.loads(capped)["ok"])
        self.assertIn("limit", json.loads(capped)["error"].lower())

        # Per-call cap stops across turns.
        rt4 = RealtimeCall(_make_fake_call(tools=[{"name": "order", "description": "Order lookup"}]))
        rt4.call.resolve_lookup = lambda tool, query, source=None: "ok"
        rt4._total_tool_calls = MAX_TOOL_CALLS_PER_CALL
        _, capped_call = rt4._run_tool("lookup", {"tool": "order", "query": "x"})
        self.assertFalse(json.loads(capped_call)["ok"])

        # collect_dtmf pauses upstream audio streaming.
        rt5 = RealtimeCall(_make_fake_call())
        rt5._upstream_ready.set()
        rt5._collect_dtmf_active.set()
        in_q: queue.Queue = queue.Queue()
        in_q.put(("audio", 0.0, struct.pack("<160h", *([800] * 160))))
        in_q.put(("dtmf", 0.0, "5"))
        up_sent: list[dict] = []

        class _UpWs:
            def send_json(self, obj):
                up_sent.append(obj)

        threading.Timer(0.12, rt5._stop.set).start()
        rt5._pump_upstream(_UpWs(), in_q)
        self.assertEqual([], up_sent)
        self.assertEqual("5", rt5._dtmf_q.get_nowait())

    def test_y8_o5_o8_l2_l4_misc_realtime_fixes(self) -> None:
        # Y8: openai_compat passes allow_private=True to RealtimeSocket even with ALLOW_PRIVATE_WS=False.
        call = _make_fake_call(realtime_cloud={
            "provider": "openai_compat",
            "base_url": "http://192.168.1.10:8000/v1",
            "model": "local-rt",
            "lang": "tr",
        })
        rt = RealtimeCall(call)
        seen_allow: list[bool | None] = []

        def fake_sock(url, headers, allow_private=None):
            seen_allow.append(allow_private)
            return SimpleNamespace(send_json=lambda _o: None, recv_json=lambda: None, close=lambda: None, close_code=1000, close_reason="")

        with patch("aipbx_ai.realtime.RealtimeSocket", side_effect=fake_sock):
            self.assertTrue(rt.run())
        self.assertEqual([True], seen_allow)

        # L2: Default Gemini voice is Kore; O5 omits languageCode on native-audio/3.x models, keeps on 2.0 legacy.
        call_g = _make_fake_call(realtime_cloud={"provider": "google_ai", "api_key": "k", "model": "gemini-2.5-flash-native-audio-preview", "voice": "", "lang": "tr"})
        sent_g: list[dict] = []

        class _GWs:
            def send_json(self, obj):
                sent_g.append(obj)

            def recv_json(self):
                return {"setupComplete": {}}

        rt_g = RealtimeCall(call_g)
        rt_g._stop.set()
        rt_g._run_gemini(_GWs())
        scfg = sent_g[0]["setup"]["generationConfig"]["speechConfig"]
        self.assertEqual("Kore", scfg["voiceConfig"]["prebuiltVoiceConfig"]["voiceName"])
        self.assertNotIn("languageCode", scfg)

        call_g20 = _make_fake_call(realtime_cloud={"provider": "google_ai", "api_key": "k", "model": "gemini-2.0-flash-live-001", "voice": "", "lang": "tr"})
        sent_g20: list[dict] = []

        class _GWs20:
            def send_json(self, obj):
                sent_g20.append(obj)

            def recv_json(self):
                return {"setupComplete": {}}

        rt_g20 = RealtimeCall(call_g20)
        rt_g20._stop.set()
        rt_g20._run_gemini(_GWs20())
        self.assertEqual("tr-TR", sent_g20[0]["setup"]["generationConfig"]["speechConfig"]["languageCode"])

        # L2: lookup schema requires ["tool", "query"] and guards when knowledge=False.
        call_l = _make_fake_call(knowledge=False, tools=[{"name": "order", "description": "Orders"}])
        call_l.resolve_lookup = lambda t, q, s=None: f"{t}:{q}"
        rt_l = RealtimeCall(call_l)
        lookup_schema = next(t for t in rt_l._build_tools() if t["name"] == "lookup")
        self.assertEqual(["tool", "query"], lookup_schema["parameters"]["required"])
        self.assertEqual("order:123", rt_l._execute_tool("lookup", {"query": "123"})[1])
        bad_lookup = rt_l._execute_tool("lookup", {"tool": "knowledge", "query": "123"})[1]
        self.assertFalse(json.loads(bad_lookup)["ok"])

        # L4: OpenAI error event recorded on session.note() and transcription includes 2-letter language.
        call_err = _make_fake_call()
        rt_err = RealtimeCall(call_err)
        sent_err: list[dict] = []
        ev_err = [{"type": "error", "error": {"code": "rate_limit", "message": "slow down"}}, None]

        class _ErrWs:
            def send_json(self, obj):
                sent_err.append(obj)

            def recv_json(self):
                return ev_err.pop(0) if ev_err else None

        rt_err._run_openai_protocol(_ErrWs())
        self.assertEqual("tr", sent_err[0]["session"]["audio"]["input"]["transcription"]["language"])
        self.assertTrue(any("rate_limit" in n for n in call_err.session.notes))

        # O8: Adaptive noise floor respects line_profile ("noisy" ignores 300 RMS hum, "faint" hears 180 RMS).
        rt_noisy = RealtimeCall(_make_fake_call(line_profile="noisy"))
        rt_noisy._nudges = 1
        rt_noisy._heard(struct.pack("<160h", *([300, -300] * 80)))
        self.assertEqual(0, rt_noisy._in_speech_frames)
        self.assertEqual(1, rt_noisy._nudges)

        rt_faint = RealtimeCall(_make_fake_call(line_profile="faint"))
        rt_faint._nudges = 1
        rt_faint._heard(struct.pack("<160h", *([180, -180] * 80)))
        self.assertEqual(1, rt_faint._in_speech_frames)
        self.assertEqual(0, rt_faint._nudges)


class DeepgramStreamFixesTest(unittest.TestCase):
    def test_timeout_sends_keepalive_and_clean_close_preserves_finals(self) -> None:
        client_sock, server_sock = socket.socketpair()
        seen_keepalive = threading.Event()

        def serve():
            try:
                req = b""
                while b"\r\n\r\n" not in req:
                    req += server_sock.recv(4096)
                key = ""
                for line in req.decode("latin1").split("\r\n"):
                    if line.lower().startswith("sec-websocket-key:"):
                        key = line.split(":", 1)[1].strip()
                accept = base64.b64encode(hashlib.sha1((key + WS_GUID).encode()).digest()).decode()
                # Also deliver a frame right after 101 in the SAME send (tests WebSocketReader post-101 buffering!).
                first_msg = _server_ws_frame(json.dumps({
                    "type": "Results",
                    "is_final": True,
                    "channel": {"alternatives": [{"transcript": "merhaba"}]},
                }).encode())
                server_sock.sendall(
                    (
                        "HTTP/1.1 101 Switching Protocols\r\n"
                        "Upgrade: websocket\r\nConnection: Upgrade\r\n"
                        f"Sec-WebSocket-Accept: {accept}\r\n\r\n"
                    ).encode("ascii") + first_msg
                )
                while True:
                    res = _read_masked_frame(server_sock)
                    if res is None:
                        break
                    op, payload = res
                    if op == 0x1 and b"KeepAlive" in payload:
                        seen_keepalive.set()
                    elif op == 0x1 and b"CloseStream" in payload:
                        # Clean WS Close (opcode 0x8, code 1000) WITHOUT Metadata frame!
                        server_sock.sendall(_server_ws_frame(struct.pack("!H", 1000), opcode=0x8))
                        break
            finally:
                server_sock.close()

        t = threading.Thread(target=serve, daemon=True)
        t.start()

        class _FakeCtx:
            def wrap_socket(self, s, server_hostname=None):
                return s

        with patch("socket.create_connection", return_value=client_sock), \
             patch("ssl.create_default_context", return_value=_FakeCtx()), \
             patch.object(deepgram_stream, "_KEEPALIVE_INTERVAL", 0.1):
            dg = DeepgramStream("dg-key", lang="pt-pt", end_of_turn="smart")
            self.assertEqual("pt-PT", dg.lang)
            self.assertEqual(800, dg.endpointing_ms)
            dg.connect()
            self.assertTrue(seen_keepalive.wait(timeout=2.0), "KeepAlive was not sent on read timeout")
            self.assertFalse(dg.failed)
            transcript = dg.finish(timeout=2.0)

        t.join(timeout=2.0)
        self.assertEqual("merhaba", transcript)
        self.assertFalse(dg.failed)


class OutboundNavigatorFixesTest(unittest.TestCase):
    def test_clean_dtmf_converts_commas_to_pause(self) -> None:
        self.assertEqual("1w234w#", _clean_dtmf("1,234,#"))

    def test_callback_destroyed_unblocks_immediately_and_eviction_skips_active(self) -> None:
        class _Cli:
            def __init__(self):
                self.calls = []
                self.orig_seq = 0
                self.add_attempts = 0

            def originate(self, **kw):
                self.orig_seq += 1
                self.calls.append(("originate", kw))
                return {"id": f"ch-{self.orig_seq}"}

            def create_bridge(self, bridge_type="mixing"):
                return {"id": "br-1"}

            def add_channel(self, bid, cid):
                self.calls.append(("add_channel", bid, cid))
                self.add_attempts += 1
                if self.add_attempts == 1:
                    raise RuntimeError("ARI POST /bridges/br-1/addChannel -> 422: Channel not in Stasis")

            def remove_channel(self, bid, cid):
                pass

            def destroy_bridge(self, bid):
                pass

            def external_media(self, **kw):
                return {"id": kw.get("channel_id")}

            def hangup(self, cid, reason="normal"):
                self.calls.append(("hangup", cid))

        mgr = SimpleNamespace(
            client=_Cli(),
            app_name="aipbx-ai",
            audiosocket_host="127.0.0.1",
            audiosocket_port=8791,
            register_ext_channel=lambda _c: None,
            unregister_ext_channel=lambda _c: None,
            rebridge_caller=lambda _u, _b: False,  # forces fallback to callback
            get_caller_channel_id=lambda _u: "caller-1",
        )
        reg = CallRegistry(MagicMock(), "a" * 32)
        nav = OutboundNavigator(mgr, reg)
        try:
            # Verify ChannelStateChange(Up) does NOT trigger prematurely before StasisStart,
            # and ChannelDestroyed on callback_originated_id unblocks bridge_ev immediately!
            res = nav.start_navigation("02125550000", "1001", caller_call_uuid="u1", mode="wait")
            jid = res["job_id"]
            nav.on_ari_event({"type": "ChannelStateChange", "channel": {"id": "ch-1", "state": "Up"}})
            time.sleep(0.05)
            self.assertEqual("dialing", nav.get_job(jid)["state"])

            nav.on_ari_event({"type": "StasisStart", "args": ["outbound_nav", jid], "channel": {"id": "out-1"}})
            deadline = time.monotonic() + 3.0
            while not any(c[0] == "originate" and "outbound_bridge" in c[1].get("app_args", "") for c in mgr.client.calls):
                if time.monotonic() > deadline:
                    self.fail("Expected fallback callback originate when rebridge_caller returns False")
                time.sleep(0.02)

            t0 = time.monotonic()
            nav.on_ari_event({"type": "ChannelDestroyed", "channel": {"id": "ch-2"}, "cause_txt": "Busy"})
            while nav.get_job(jid)["state"] != "failed":
                if time.monotonic() - t0 > 2.0:
                    self.fail("bridge_ev deadlocked instead of unblocking on callback ChannelDestroyed")
                time.sleep(0.02)
            self.assertLess(time.monotonic() - t0, 2.0)

            # Eviction skips active/bridged jobs and evicts finished ones.
            active_job = outbound_navigator.OutboundJob("100", "200")
            active_job.state = "bridged"
            finished_job = outbound_navigator.OutboundJob("101", "200")
            finished_job.state = "failed"
            finished_job.ended_ev.set()
            with nav._lock:
                nav._jobs.clear()
                nav._jobs[active_job.job_id] = active_job
                nav._jobs[finished_job.job_id] = finished_job
                for i in range(200):
                    j = outbound_navigator.OutboundJob(f"20{i}", "200")
                    j.state = "failed"
                    j.ended_ev.set()
                    nav._jobs[j.job_id] = j
            with patch.object(nav, "_run_job"):
                nav.start_navigation("02125550001", "1001")
            self.assertIn(active_job.job_id, nav._jobs)
            self.assertNotIn(finished_job.job_id, nav._jobs)
        finally:
            reg.close()

    def test_missing_stt_app_cfg_fails_cleanly_without_bridging(self) -> None:
        mgr = SimpleNamespace(
            client=SimpleNamespace(
                originate=lambda **kw: {"id": "orig-1"},
                create_bridge=lambda _t="mixing": {"id": "br-1"},
                add_channel=lambda _b, _c: None,
                remove_channel=lambda _b, _c: None,
                destroy_bridge=lambda _b: None,
                external_media=lambda **kw: {"id": kw.get("channel_id")},
                hangup=lambda _c, reason="normal": None,
            ),
            app_name="aipbx-ai",
            audiosocket_host="127.0.0.1",
            audiosocket_port=8791,
            register_ext_channel=lambda _c: None,
            unregister_ext_channel=lambda _c: None,
            rebridge_caller=Mock(return_value=True),
            get_caller_channel_id=lambda _u: "caller-1",
        )
        reg = CallRegistry(MagicMock(), "a" * 32)
        reg.apps.list = MagicMock(return_value=[])
        nav = OutboundNavigator(mgr, reg)
        try:
            res = nav.start_navigation("02125550000", "1001", goal="Reach billing", mode="callback")
            jid = res["job_id"]
            nav.on_ari_event({"type": "StasisStart", "args": ["outbound_nav", jid], "channel": {"id": "out-1"}})
            deadline = time.monotonic() + 3.0
            while nav.get_job(jid)["state"] != "failed":
                if time.monotonic() > deadline:
                    self.fail("Expected immediate failure when no STT config exists")
                time.sleep(0.02)
            self.assertIn("speech-to-text", nav.get_job(jid)["detail"].lower())
            mgr.rebridge_caller.assert_not_called()
        finally:
            reg.close()

    def test_originate_destroyed_race_and_unconnected_ivr_never_bridges(self) -> None:
        # 1) ChannelDestroyed arrives before originate() returns: job fails immediately without 38 s timeout.
        reg = CallRegistry(MagicMock(), "a" * 32)
        nav_holder: list[OutboundNavigator] = []

        def fast_fail_originate(**kw):
            nav_holder[0].on_ari_event({
                "type": "ChannelDestroyed",
                "channel": {"id": "race-ch-1"},
                "cause_txt": "No Route",
            })
            return {"id": "race-ch-1"}

        mgr = SimpleNamespace(
            client=SimpleNamespace(
                originate=fast_fail_originate,
                hangup=lambda _c, reason="normal": None,
            ),
            app_name="aipbx-ai",
            audiosocket_host="127.0.0.1",
            audiosocket_port=8791,
            register_ext_channel=lambda _c: None,
            unregister_ext_channel=lambda _c: None,
        )
        nav = OutboundNavigator(mgr, reg)
        nav_holder.append(nav)
        try:
            t0 = time.monotonic()
            res = nav.start_navigation("02125550000", "1001", mode="callback")
            jid = res["job_id"]
            while nav.get_job(jid)["state"] != "failed":
                if time.monotonic() - t0 > 2.0:
                    self.fail("originate/ChannelDestroyed race timed out")
                time.sleep(0.02)
            self.assertIn("No Route", nav.get_job(jid)["detail"])
        finally:
            reg.close()

        # 2) 6 IVR steps finishing without "connected" fails instead of bridging raw IVR, and drains stale queue items.
        reg2 = CallRegistry(MagicMock(), "a" * 32)
        reg2.apps.list = MagicMock(return_value=[{"id": 1}])
        reg2.apps.get = MagicMock(return_value=({"stt_model": "cloud:deepgram", "stt_cloud": {"provider": "deepgram", "api_key": "k"}, "mode": "cascade"}, 1))
        rebridge_mock = Mock(return_value=True)
        mgr2 = SimpleNamespace(
            client=SimpleNamespace(
                originate=lambda **kw: {"id": "orig-ivr"},
                create_bridge=lambda _t="mixing": {"id": "br-ivr"},
                add_channel=lambda _b, _c: None,
                remove_channel=lambda _b, _c: None,
                destroy_bridge=lambda _b: None,
                external_media=lambda **kw: {"id": kw.get("channel_id")},
                hangup=lambda _c, reason="normal": None,
                send_dtmf=lambda _c, _d: None,
            ),
            app_name="aipbx-ai",
            audiosocket_host="127.0.0.1",
            audiosocket_port=8791,
            register_ext_channel=lambda _c: None,
            unregister_ext_channel=lambda _c: None,
            rebridge_caller=rebridge_mock,
            get_caller_channel_id=lambda _u: "caller-1",
        )
        nav2 = OutboundNavigator(mgr2, reg2)
        seen_empty: list[bool] = []

        def fake_wait(q, _sec, _ev):
            seen_empty.append(q.empty())
            # Push a stale frame that must be drained at the start of the NEXT step!
            q.put(("audio", 0.0, b"\x01\x02" * 160))
            return b"\x00\x10" * 160

        try:
            with patch.object(nav2, "_wait_audio_turn", side_effect=fake_wait), \
                 patch.object(nav2, "_transcribe", side_effect=[f"Menu prompt number {i} please hold on" for i in range(1, 7)]), \
                 patch("aipbx_ai.outbound_navigator.decide_ivr_action", return_value={"action": "wait", "digits": ""}):
                res2 = nav2.start_navigation("02125550000", "1001", goal="Reach agent", caller_call_uuid="u1", mode="wait")
                jid2 = res2["job_id"]
                nav2.on_ari_event({"type": "StasisStart", "args": ["outbound_nav", jid2], "channel": {"id": "out-ivr"}})
                deadline = time.monotonic() + 4.0
                while nav2.get_job(jid2)["state"] != "failed":
                    if time.monotonic() > deadline:
                        self.fail("Expected failure after 6 unconnected IVR steps")
                    time.sleep(0.02)
            self.assertEqual([True] * 6, seen_empty)
            rebridge_mock.assert_not_called()
        finally:
            reg2.close()


class LangsCloudAndNetFixesTest(unittest.TestCase):
    def test_y11_langs_iso639_channel_and_stt_provider_languages(self) -> None:
        self.assertEqual("pt", langs.iso639("pt-pt"))
        self.assertEqual("pt", langs.iso639("pt_PT"))
        self.assertEqual("fil", langs.iso639("fil-PH"))
        self.assertEqual("pt-pt", langs.channel("pt_PT"))
        self.assertEqual("pt", langs.channel("pt_BR"))
        self.assertEqual("de-at", langs.channel("de_AT", known={"de-at"}))
        self.assertEqual("pt-PT", langs.locale("pt-pt"))

        seen: list[tuple] = []

        def fake_req(url, headers, body):
            seen.append((url, headers, body))
            return {"text": "olá", "results": {"channels": [{"alternatives": [{"transcript": "olá"}]}]}}

        wav = b"RIFF0000WAVEfmt "
        cloud_stt.transcribe({"provider": "openai", "api_key": "sk-test-123456", "lang": "pt-pt"}, wav, request=fake_req)
        self.assertIn(b'name="language"\r\n\r\npt\r\n', seen[-1][2])
        cloud_stt.transcribe({"provider": "elevenlabs", "api_key": "el-test-123456", "lang": "pt-pt"}, wav, request=fake_req)
        self.assertIn(b'name="language_code"\r\n\r\npt\r\n', seen[-1][2])
        cloud_stt.transcribe({"provider": "deepgram", "api_key": "dg-test-123456", "lang": "pt-pt"}, wav, request=fake_req)
        self.assertIn("language=pt-PT", seen[-1][0])

    def test_y12_http_exception_missing_secret_keys_and_gemini_thoughts(self) -> None:
        with patch("aipbx_ai.net.http_request", side_effect=http.client.RemoteDisconnected("bye")):
            with self.assertRaises(cloud_llm.CloudLlmError):
                cloud_llm._post("https://api.openai.com/v1/chat/completions", {}, {})
            with self.assertRaises(cloud_stt.CloudSttError):
                cloud_stt._request("https://api.openai.com/v1/audio/transcriptions", {}, b"")
            with self.assertRaises(cloud_tts.CloudTtsError):
                cloud_tts._http_post("https://api.openai.com/v1/audio/speech", {}, b"")

        # SSRF/invalid URL in cloud_tts raises CloudTtsError (inside try:), not raw ValueError.
        with self.assertRaises(cloud_tts.CloudTtsError):
            cloud_tts._http_post("http://127.0.0.1/ssrf", {}, b"", allow_private=False)

        # Missing resolved secret_ref keys raise CloudSttError / CloudTtsError instead of KeyError.
        with patch("aipbx_ai.secret_refs.resolve", return_value={"provider": "azure"}):
            with self.assertRaises(cloud_stt.CloudSttError):
                cloud_stt.transcribe({"provider": "azure", "secret_ref": "app:1:stt:azure"}, b"RIFF")
            with self.assertRaises(cloud_tts.CloudTtsError):
                cloud_tts.synthesize({"provider": "azure", "secret_ref": "app:1:tts:azure"}, "hi")

        # Gemini thought parts are skipped in both cloud_llm and cloud_stt.
        thought_resp = {
            "candidates": [{
                "content": {
                    "parts": [
                        {"thought": True, "text": "Let me think..."},
                        {"text": '{"intent": "destek", "confidence": 0.9}'},
                    ]
                }
            }]
        }
        res = cloud_llm.classify(
            {"provider": "google_ai", "api_key": "AIza-test-123456", "model": "gemini-2.5-flash"},
            "arıza var",
            [{"id": "destek", "name": "Destek"}],
            post=lambda u, h, b: thought_resp,
        )
        self.assertEqual("destek", res["intent"])

        stt_resp = {
            "candidates": [{
                "content": {
                    "parts": [
                        {"thought": True, "text": "analyzing audio"},
                        {"text": "merhaba dünya"},
                    ]
                }
            }]
        }
        self.assertEqual(
            "merhaba dünya",
            cloud_stt.transcribe({"provider": "google_ai", "api_key": "AIza-test-123456", "lang": "tr"}, b"RIFF",
                                 request=lambda u, h, b: stt_resp),
        )

    def test_o3_conversation_pbx_tools_large_json_params_and_balanced_extraction(self) -> None:
        cfg = {
            "intents": [{"id": "sales", "name": "Sales"}],
            "tools": [],
            "pbx_tools": [{"name": "send_note", "description": "Send note"}],
        }
        long_text = "A" * 600
        step = conversation.parse_step(
            'Sure! Note {ignore me} here is the call: '
            + json.dumps({"action": "lookup", "tool": "send_note", "params": {"body": long_text}})
            + ' and trailing {"extra": true}',
            cfg,
        )
        self.assertEqual("send_note", step["tool"])
        self.assertEqual({"body": long_text}, json.loads(step["query"]))

    def test_o4_and_l4_net_host_header_and_ws_reader_fragment_reset(self) -> None:
        # net.http_request sends Host: example.com (not example.com:443) for HTTPS.
        c_sock, s_sock = socket.socketpair()
        captured = bytearray()

        def serve():
            try:
                while b"\r\n\r\n" not in captured:
                    chunk = s_sock.recv(4096)
                    if not chunk:
                        break
                    captured.extend(chunk)
                s_sock.sendall(b"HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok")
            finally:
                s_sock.close()

        t = threading.Thread(target=serve, daemon=True)
        t.start()
        parts = net.urllib.parse.urlsplit("https://example.com/v1/test")
        with patch("aipbx_ai.net.connect_pinned", return_value=(c_sock, parts, 443, time.monotonic() + 5.0)):
            out = net.http_request("GET", "https://example.com/v1/test")
        t.join(timeout=2.0)
        self.assertEqual(b"ok", out)
        req_text = captured.decode("latin1")
        self.assertIn("Host: example.com\r\n", req_text)
        self.assertNotIn("Host: example.com:443", req_text)

        # ws_reader clears _frag_opcode when a new complete data frame interrupts an incomplete fragment.
        sock = Mock()
        sock.recv.side_effect = [
            b"\x01\x03abc",  # FIN=0, opcode=1 ("abc")
            b"\x81\x02ok",   # FIN=1, opcode=1 ("ok") -> resets fragment state
            b"\x80\x02zz",   # FIN=1, opcode=0 (orphan continuation) -> must raise ConnectionError!
        ]
        reader = WebSocketReader(sock)
        self.assertEqual((1, b"ok"), reader.read_frame())
        self.assertIsNone(reader._frag_opcode)
        with self.assertRaises(ConnectionError):
            reader.read_frame()

        # LockedSocket works with poll() and serializes close safely.
        s1, s2 = socket.socketpair()
        try:
            ls = LockedSocket(s1)
            ls.settimeout(0.05)
            with self.assertRaises(socket.timeout):
                ls.recv(16)
            s2.sendall(b"hi")
            self.assertEqual(b"hi", ls.recv(16))
            ls.close()
            with self.assertRaises(OSError):
                ls.recv(16)
        finally:
            s2.close()


if __name__ == "__main__":
    unittest.main()
