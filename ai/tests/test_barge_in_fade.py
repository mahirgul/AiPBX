"""Barge-in 10 ms raised-cosine fade-out and prompt caching / voice pacing tests."""
import queue
import struct
import threading
import unittest
from types import SimpleNamespace

from aipbx_ai import call_media, cloud_llm, realtime


class BargeInFadeOutTest(unittest.TestCase):
    def test_fade_out_ramps_smoothly_to_zero_and_pads_frame(self):
        # Constant +10000 amplitude across a full 20 ms frame (160 samples).
        pcm = struct.pack("<160h", *([10000] * 160))
        out = call_media.fade_out_pcm16(pcm)
        self.assertEqual(len(out), call_media.FRAME_BYTES)
        samples = struct.unpack("<160h", out)
        # First sample starts near full amplitude, midpoint ~5000, sample 79 reaches 0, tail is silence.
        self.assertGreater(samples[0], 9900)
        self.assertLess(abs(samples[39] - 5000), 250)
        self.assertEqual(samples[79], 0)
        self.assertTrue(all(samples[i] >= samples[i + 1] for i in range(79)))
        self.assertEqual(samples[80:], (0,) * 80)

    def test_fade_out_handles_empty_and_short_pcm(self):
        self.assertEqual(call_media.fade_out_pcm16(b""), b"")
        short = struct.pack("<10h", *([8000] * 10))
        out = call_media.fade_out_pcm16(short)
        self.assertEqual(len(out), call_media.FRAME_BYTES)
        samples = struct.unpack("<160h", out)
        self.assertGreater(samples[0], 7000)
        self.assertEqual(samples[9], 0)
        self.assertEqual(samples[10:], (0,) * 150)

    def test_call_media_interrupt_current_queues_fade_tail(self):
        media = call_media.CallMedia()
        media._mu = threading.Lock()
        media._fade_tail = b""
        pcm = struct.pack("<320h", *([12000] * 320))
        cur = {"pcm": pcm, "pos": 320, "sent": threading.Event(), "started": None, "ends": None}
        media._current = cur
        media._interrupt_current(cur)
        self.assertIsNone(media._current)
        self.assertEqual(len(media._fade_tail), call_media.FRAME_BYTES)
        tail_samples = struct.unpack("<160h", media._fade_tail)
        self.assertGreater(tail_samples[0], 11000)
        self.assertEqual(tail_samples[79], 0)
        self.assertEqual(tail_samples[80:], (0,) * 80)

        # Interrupting before playback starts (pos == 0) does not inject audio.
        media._fade_tail = b""
        cur0 = {"pcm": pcm, "pos": 0, "sent": threading.Event(), "started": None, "ends": None}
        media._current = cur0
        media._interrupt_current(cur0)
        self.assertEqual(media._fade_tail, b"")

    def test_realtime_clear_playback_fade_vs_plain(self):
        rt = realtime.RealtimeCall.__new__(realtime.RealtimeCall)
        rt._out_rem_lock = threading.Lock()
        rt._out_rem = bytearray()
        rt._out_q = queue.Queue(maxsize=10)
        frame = struct.pack("<160h", *([9000] * 160))
        rt._out_q.put(frame)
        rt._out_q.put(frame)

        rt._clear_playback(fade=True)
        self.assertEqual(rt._out_q.qsize(), 1)
        faded = struct.unpack("<160h", rt._out_q.get_nowait())
        self.assertGreater(faded[0], 8500)
        self.assertEqual(faded[79], 0)
        self.assertEqual(faded[80:], (0,) * 80)

        # Plain clear (default) leaves queue completely empty.
        rt._out_q.put(frame)
        rt._clear_playback()
        self.assertTrue(rt._out_q.empty())

    def test_realtime_instructions_include_telephone_pacing_rules(self):
        call = SimpleNamespace(
            config={"instructions": "Be helpful.", "language": "en", "intents": []},
            session=SimpleNamespace(caller="1001", caller_name="", verified_customer="", did="5000", context="", caller_memory=""),
        )
        rt = realtime.RealtimeCall(call)
        instr = rt._instructions()
        self.assertIn("TELEPHONE PACING", instr)
        self.assertIn("ONE question at a time", instr)
        self.assertIn("without asking a new question", instr)


class CloudLlmPromptCachingTest(unittest.TestCase):
    def test_system_prompt_shapes_for_openai_claude_and_gemini(self):
        seen = []

        def fake_post(url, headers, body):
            seen.append((url, body))
            if "anthropic" in url:
                return {"content": [{"type": "text", "text": "ok"}]}
            if "generativelanguage" in url:
                return {"candidates": [{"content": {"parts": [{"text": "ok"}]}}]}
            return {"choices": [{"message": {"content": "ok"}}]}

        # OpenAI -> system + user messages
        cfg_oai = {"provider": "openai", "api_key": "sk-test-1234567890", "model": "gpt-4.1-mini"}
        self.assertEqual(cloud_llm.answer_text(cfg_oai, "user turn", post=fake_post, system="static rules"), "ok")
        self.assertEqual(
            seen[-1][1]["messages"],
            [{"role": "system", "content": "static rules"}, {"role": "user", "content": "user turn"}],
        )

        # Claude -> ephemeral cache_control on system block
        cfg_claude = {"provider": "claude", "api_key": "sk-ant-test1234567890", "model": "claude-haiku-4-5"}
        self.assertEqual(cloud_llm.answer_text(cfg_claude, "user turn", post=fake_post, system="static rules"), "ok")
        self.assertEqual(
            seen[-1][1]["system"],
            [{"type": "text", "text": "static rules", "cache_control": {"type": "ephemeral"}}],
        )

        # Gemini -> systemInstruction
        cfg_gem = {"provider": "google_ai", "api_key": "AIza-test-1234567890", "model": "gemini-2.5-flash"}
        self.assertEqual(cloud_llm.answer_text(cfg_gem, "user turn", post=fake_post, system="static rules"), "ok")
        self.assertEqual(seen[-1][1]["systemInstruction"], {"parts": [{"text": "static rules"}]})


if __name__ == "__main__":
    unittest.main()
