"""Stdlib-only Deepgram WebSocket streaming STT client for live AudioSocket calls.

Streams 8 kHz 16-bit LE mono PCM frames in real time while the caller speaks
so turn-taking latency after end-of-speech is ~50-150 ms instead of a full
HTTP upload round-trip. Any connection or protocol error fails cleanly so the
caller path falls back to REST STT / local STT.
"""
import base64
import json
import logging
import os
import struct
import threading
import time
import urllib.parse

from . import langs, net
from .ws_reader import LockedSocket, WS_GUID as _WS_GUID, WebSocketReader, ws_frame as _ws_frame

log = logging.getLogger("aipbx_ai.deepgram_stream")

_KEEPALIVE_INTERVAL = 4.0


def keyterms_for(model, terms):
    """The keyterm values to send: only Nova-3 and Flux models take them (older ones use "keywords")."""
    return list(terms)[:30] if str(model or "").startswith(("nova-3", "flux")) else []


class DeepgramStream:
    """Real-time Deepgram /v1/listen WebSocket session."""

    def __init__(self, api_key: str, lang: str = "tr", model: str = "nova-3",
                 sample_rate: int = 8000, connect_timeout: float = 2.0, keyterms=(),
                 endpointing_ms: int | None = None, end_of_turn: str = "fixed"):
        self.api_key = api_key.strip()
        if any(c in self.api_key for c in "\r\n\x00"):
            raise ValueError("Deepgram api_key contains invalid control characters")
        self.keyterms = list(keyterms or ())
        raw_lang = (lang or "tr").strip().replace("_", "-")
        low_lang = raw_lang.lower()
        if low_lang in langs.KNOWN and "-" in low_lang:
            self.lang = langs.KNOWN[low_lang][0]
        else:
            self.lang = low_lang.split("-", 1)[0] or "tr"
        self.model = model
        self.sample_rate = int(sample_rate)
        self.connect_timeout = connect_timeout
        if endpointing_ms is None:
            self.endpointing_ms = 800 if end_of_turn == "smart" else 300
        else:
            self.endpointing_ms = max(100, min(5000, int(endpointing_ms)))
        self.failed = False
        self._sock = None
        self._io: LockedSocket | None = None
        self._ws_reader: WebSocketReader | None = None
        self._send_lock = threading.Lock()
        self._state_lock = threading.Lock()
        self._finals: list[str] = []
        self._done = threading.Event()
        self._speech_final = threading.Event()
        self._completed = False
        self._closing = False
        self._last_sent = 0.0
        self._reader: threading.Thread | None = None

    def connect(self) -> None:
        qs = urllib.parse.urlencode({
            "model": self.model,
            "smart_format": "true",
            "language": self.lang,
            "encoding": "linear16",
            "sample_rate": str(self.sample_rate),
            "channels": "1",
            "interim_results": "true",
            "endpointing": str(self.endpointing_ms),
            "utterance_end_ms": "1000",
            "keyterm": keyterms_for(self.model, self.keyterms),
        }, doseq=True)
        ws_key = base64.b64encode(os.urandom(16)).decode("ascii")

        sock, _, _, _ = net.connect_pinned(
            "https://api.deepgram.com:443",
            schemes=("https",),
            allow_cleartext=False,
            allow_private=False,
            allow_loopback=False,
            timeout=self.connect_timeout,
        )

        req = (
            f"GET /v1/listen?{qs} HTTP/1.1\r\n"
            f"Host: api.deepgram.com\r\n"
            f"Upgrade: websocket\r\n"
            f"Connection: Upgrade\r\n"
            f"Sec-WebSocket-Key: {ws_key}\r\n"
            f"Sec-WebSocket-Version: 13\r\n"
            f"Authorization: Token {self.api_key}\r\n"
            f"User-Agent: aipbx-ai\r\n\r\n"
        ).encode("ascii")
        try:
            sock.settimeout(self.connect_timeout)
            sock.sendall(req)
            io_sock = LockedSocket(sock)
            reader = WebSocketReader(io_sock)
            reader.read_upgrade(ws_key)
            io_sock.settimeout(0.5)
        except BaseException:
            sock.close()
            raise
        self._sock = sock
        self._io = io_sock
        self._ws_reader = reader
        self._last_sent = time.monotonic()
        self._reader = threading.Thread(target=self._reader_loop, name="dg-ws-read", daemon=True)
        self._reader.start()

    def _reader_loop(self) -> None:
        try:
            while (reader := self._ws_reader) is not None:
                try:
                    opcode, payload = reader.read_frame()
                except TimeoutError:
                    if not self._closing and (time.monotonic() - self._last_sent) >= _KEEPALIVE_INTERVAL:
                        self._send_raw(_ws_frame(0x1, b'{"type":"KeepAlive"}'))
                    continue
                if opcode == 0x8:  # Close
                    close_code = struct.unpack("!H", payload[:2])[0] if len(payload) >= 2 else 1000
                    with self._state_lock:
                        has_finals = bool(self._finals)
                    if close_code in (1000, 1001) and has_finals:
                        self._completed = True
                    break
                if opcode == 0x9:  # Ping -> Pong
                    self._send_raw(_ws_frame(0xA, payload))
                    continue
                if opcode == 0xA:  # Pong
                    continue
                if opcode == 0x1:
                    self._handle_message(payload.decode("utf-8", errors="replace"))
                    if self._completed:
                        break
        except (ConnectionError, OSError, EOFError, ValueError):
            if not self._completed:
                self.failed = True
        finally:
            if not self._completed:
                self.failed = True
            self._done.set()

    def _handle_message(self, raw_text: str) -> None:
        try:
            msg = json.loads(raw_text)
        except json.JSONDecodeError:
            return
        if msg.get("type") == "Metadata":
            self._completed = True
            self._done.set()
            return
        if msg.get("type") == "UtteranceEnd":
            with self._state_lock:
                has_text = bool(self._finals)
            if has_text:
                self._speech_final.set()
            return
        if msg.get("type") != "Results":
            return
        if not msg.get("is_final"):
            return
        alts = (msg.get("channel") or {}).get("alternatives") or []
        if not alts:
            return
        transcript = (alts[0].get("transcript") or "").strip()
        if transcript:
            with self._state_lock:
                self._finals.append(transcript)
        if msg.get("speech_final"):
            with self._state_lock:
                has_text = bool(self._finals)
            if has_text:
                self._speech_final.set()

    def speech_final_ready(self) -> bool:
        """True once Deepgram finalized an utterance via speech_final or UtteranceEnd."""
        return not self.failed and self._speech_final.is_set()

    def current_transcript(self) -> str:
        with self._state_lock:
            return " ".join(self._finals).strip()

    def _send_raw(self, frame: bytes) -> None:
        with self._send_lock:
            io_sock = self._io
            if io_sock is None or self.failed:
                return
            try:
                io_sock.sendall(frame)
                self._last_sent = time.monotonic()
            except OSError:
                self.failed = True

    def send_audio(self, pcm: bytes) -> None:
        if pcm and not self.failed:
            self._send_raw(_ws_frame(0x2, pcm))

    def finish(self, timeout: float = 1.5) -> str:
        self._closing = True
        if self._io is not None and not self.failed:
            self._send_raw(_ws_frame(0x1, b'{"type":"CloseStream"}'))
            if not self._done.wait(timeout=timeout) or not self._completed:
                self.failed = True
        self.close()
        if self.failed or not self._completed:
            return ""
        with self._state_lock:
            return " ".join(self._finals).strip()

    def close(self) -> None:
        self._closing = True
        io_sock = self._io
        self._io = None
        self._sock = None
        self._ws_reader = None
        if io_sock is not None:
            io_sock.close()
        self._done.set()
