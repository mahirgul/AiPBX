"""The audio of a call as AudioSocket carries it: the message framing, the 20 ms pacing, and playing a prepared
sound in real time. The lowest layer of a call: it knows nothing of listening or of what is said.
"""
import math
import struct
import threading
import time


SAMPLE_RATE = 8000


FRAME_BYTES = 320            # 20 ms of 8 kHz 16-bit mono


FADE_OUT_SAMPLES = 80        # 10 ms raised-cosine barge-in fade-out at 8 kHz


FRAME_SECONDS = 0.02


LEAD_SECONDS = 0.06          # how far ahead of real time we may send


TAIL_SECONDS = 0.2           # after the last frame, before "terminate"


SILENCE_FRAME = b"\x00" * FRAME_BYTES


KIND_HANGUP, KIND_UUID, KIND_DTMF, KIND_AUDIO, KIND_ERROR = 0x00, 0x01, 0x03, 0x10, 0xFF


AUDIO_RATES = {0x10: 8000, 0x11: 12000, 0x12: 16000, 0x13: 24000, 0x14: 32000,
               0x15: 44100, 0x16: 48000, 0x17: 96000, 0x18: 192000}


def message(kind, payload=b""):
    return struct.pack(">BH", kind, len(payload)) + payload


def fade_out_pcm16(pcm, fade_samples=FADE_OUT_SAMPLES, frame_bytes=FRAME_BYTES):
    """Apply a click-free 10 ms raised-cosine fade-out to `pcm` and pad to one frame."""
    if not pcm:
        return b""
    avail = len(pcm) // 2
    n = min(avail, max(0, int(fade_samples)))
    if n <= 0:
        return b""
    samples = struct.unpack(f"<{n}h", pcm[:n * 2])
    faded = [
        int(round(s * 0.5 * (1.0 + math.cos(math.pi * (i + 1) / n))))
        for i, s in enumerate(samples)
    ]
    out = struct.pack(f"<{n}h", *faded)
    if len(out) < frame_bytes:
        out += b"\x00" * (frame_bytes - len(out))
    return out[:frame_bytes]


class CallMedia:
    """CallMedia (a part of VoiceRequestsCall; its methods use the call's own attributes)."""

    def _pump(self):
        """Sends a 20 ms frame every 20 ms: the current prompt, or silence.

        Asterisk's AudioSocket() hangs up after 2 s without a message from us,
        so we never pause, not even while listening or transcribing."""
        t0 = time.monotonic()
        i = 0
        try:
            while not self._stop_pump.is_set():
                now = time.monotonic()
                wait = t0 + i * FRAME_SECONDS - LEAD_SECONDS - now
                self.session.late(-wait - LEAD_SECONDS)
                if wait < -LEAD_SECONDS:
                    self.session.resyncs += 1
                    t0 = now - i * FRAME_SECONDS
                    wait = 0.0
                if wait > 0 and (self._stop_pump.wait(wait) or self.reader.gone.is_set()):
                    return
                if self.reader.gone.is_set():
                    return
                with self._mu:
                    cur = self._current
                    if cur is not None:
                        chunk = cur["pcm"][cur["pos"]:cur["pos"] + FRAME_BYTES]
                        if len(chunk) < FRAME_BYTES:
                            chunk += b"\x00" * (FRAME_BYTES - len(chunk))
                        if cur["pos"] == 0:
                            cur["started"] = time.monotonic()
                        cur["pos"] += FRAME_BYTES
                        if cur["pos"] >= len(cur["pcm"]):
                            cur["ends"] = t0 + (i + 1) * FRAME_SECONDS     # heard to the end then
                            self._current = None
                            cur["sent"].set()
                    else:
                        tail = getattr(self, "_fade_tail", b"")
                        if tail:
                            chunk = tail
                            self._fade_tail = b""
                        else:
                            chunk = SILENCE_FRAME
                self.conn.sendall(message(KIND_AUDIO, chunk))
                if cur is not None:
                    self.session.sent_bytes += len(chunk)
                i += 1
        except OSError:
            self._broken.set()

    def _interrupt_current(self, cur):
        """Stop an active prompt and queue one 10 ms raised-cosine fade-out frame."""
        with self._mu:
            if self._current is cur:
                pos = cur["pos"]
                pcm = cur["pcm"]
                if 0 < pos < len(pcm):
                    self._fade_tail = fade_out_pcm16(pcm[pos:pos + FRAME_BYTES])
                self._current = None

    def _send_pcm(self, frame):
        self.conn.sendall(message(KIND_AUDIO, frame))
        self.session.sent_bytes += len(frame)

    def gone(self):
        # DONE: the sweeper ended the call (max call time); the turn stops and the socket closes.
        reader = getattr(self, "reader", None)
        broken = getattr(self, "_broken", None)
        return bool(
            (reader is not None and reader.gone.is_set())
            or (broken is not None and broken.is_set())
            or getattr(self.session, "closed", False)
        )

    def play(self, pcm, mark_reply=False, stop_when=None):
        """Plays PCM in real time; True when it has played out, False when the peer is gone."""
        if not pcm:
            return not self.gone()
        cur = {"pcm": pcm, "pos": 0, "sent": threading.Event(), "started": None, "ends": None}
        with self._mu:
            self._fade_tail = b""
            self._current = cur
        while not cur["sent"].wait(0.05):
            if self.gone():
                return False
            if stop_when is not None and stop_when.is_set():
                self._interrupt_current(cur)
                return not self.gone()
        if mark_reply:
            self.reply_started = cur["started"]
        # Wait until the caller has heard the end (the pump sends 60 ms ahead).
        while time.monotonic() < cur["ends"]:
            if self.gone():
                return False
            if stop_when is not None and stop_when.is_set():
                self._interrupt_current(cur)
                return not self.gone()
            if self.reader.gone.wait(min(0.05, max(0.0, cur["ends"] - time.monotonic()))):
                return False
        return not self.gone()
