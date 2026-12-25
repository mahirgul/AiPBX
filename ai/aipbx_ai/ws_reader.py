"""Buffered server-side WebSocket reads and client frame builder shared by the WS clients."""

import base64
import hashlib
import os
import select
import socket
import ssl
import struct
import threading

WS_GUID = "258EAFA5-E914-47DA-95CA-C5AB0DC85B11"
_MAX_HEADER = 16 * 1024
_MAX_FRAME = 16 * 1024 * 1024
_MAX_CONTROL_FRAME = 125


def ws_frame(opcode: int, payload: bytes) -> bytes:
    """Build a masked client-to-server RFC 6455 WebSocket frame."""
    n = len(payload)
    header = bytearray([0x80 | (opcode & 0x0F)])
    if n < 126:
        header.append(0x80 | n)
    elif n < 65536:
        header.append(0x80 | 126)
        header.extend(struct.pack("!H", n))
    else:
        header.append(0x80 | 127)
        header.extend(struct.pack("!Q", n))
    mask = os.urandom(4)
    header.extend(mask)
    masked = bytes(b ^ mask[i & 3] for i, b in enumerate(payload))
    return bytes(header) + masked


class LockedSocket:
    """Serializes SSL/TCP recv, sendall, and close across threads safely.

    Uses an internal wake pipe and a polling refcount so close() wakes poll()
    immediately and defers the OS fd close until no thread is polling it
    (preventing Linux fd-reuse races on concurrent teardown).
    """

    def __init__(self, sock, write_timeout: float = 5.0) -> None:
        self._sock = sock
        self._lock = threading.Lock()
        self._closed = False
        self._sock_closed = False
        self._polling = 0
        self._write_timeout = float(write_timeout)
        r_fd, w_fd = os.pipe()
        os.set_blocking(r_fd, False)
        os.set_blocking(w_fd, False)
        self._wake_r: int | None = r_fd
        self._wake_w: int | None = w_fd

    def _finish_close_locked(self) -> None:
        if self._polling > 0:
            return
        if not self._sock_closed:
            self._sock_closed = True
            try:
                self._sock.close()
            except OSError:
                pass
        if self._wake_r is not None:
            try:
                os.close(self._wake_r)
            except OSError:
                pass
            self._wake_r = None
        if self._wake_w is not None:
            try:
                os.close(self._wake_w)
            except OSError:
                pass
            self._wake_w = None

    def recv(self, size: int) -> bytes:
        with self._lock:
            if self._closed:
                raise OSError("socket closed")
            timeout = self._sock.gettimeout()
            has_pending = isinstance(self._sock, ssl.SSLSocket) and self._sock.pending() > 0
            fd = None if has_pending else self._sock.fileno()
            wake_r = self._wake_r
            if not has_pending:
                if fd is None or fd < 0:
                    raise OSError("socket closed")
                self._polling += 1
        if not has_pending:
            try:
                poller = select.poll()
                poller.register(fd, select.POLLIN)
                if wake_r is not None:
                    poller.register(wake_r, select.POLLIN)
                timeout_ms = None if timeout is None else max(0, int(timeout * 1000))
                events = poller.poll(timeout_ms)
            finally:
                with self._lock:
                    self._polling -= 1
                    closed = self._closed
                    if closed:
                        self._finish_close_locked()
            if closed:
                raise OSError("socket closed")
            if not events:
                raise socket.timeout("timed out")
        with self._lock:
            if self._closed:
                raise OSError("socket closed")
            return self._sock.recv(size)

    def sendall(self, data: bytes, write_timeout: float | None = None) -> None:
        wt = self._write_timeout if write_timeout is None else float(write_timeout)
        with self._lock:
            if self._closed:
                raise OSError("socket closed")
            prev_timeout = self._sock.gettimeout()
            changed = prev_timeout is None or prev_timeout != wt
            if changed:
                self._sock.settimeout(wt)
            try:
                self._sock.sendall(data)
            finally:
                if changed and not self._closed:
                    try:
                        self._sock.settimeout(prev_timeout)
                    except OSError:
                        pass

    def settimeout(self, value: float | None) -> None:
        with self._lock:
            if not self._closed:
                self._sock.settimeout(value)

    def close(self) -> None:
        with self._lock:
            if self._closed:
                return
            self._closed = True
            if self._wake_w is not None:
                try:
                    os.write(self._wake_w, b"\x00")
                except OSError:
                    pass
            try:
                self._sock.shutdown(socket.SHUT_RDWR)
            except OSError:
                pass
            self._finish_close_locked()


class WebSocketReader:
    def __init__(self, sock):
        self.sock = sock
        self.buffer = bytearray()
        self._frag_opcode = None
        self._frag_chunks = bytearray()

    def _fill(self, size):
        while len(self.buffer) < size:
            data = self.sock.recv(min(65536, size - len(self.buffer)))
            if not data:
                raise ConnectionError("WebSocket closed")
            self.buffer.extend(data)

    def read_upgrade(self, key):
        while (end := self.buffer.find(b"\r\n\r\n")) < 0:
            if len(self.buffer) >= _MAX_HEADER:
                raise ConnectionError("WebSocket upgrade headers too large")
            data = self.sock.recv(min(4096, _MAX_HEADER - len(self.buffer)))
            if not data:
                raise ConnectionError("WebSocket closed during upgrade")
            self.buffer.extend(data)
        lines = bytes(self.buffer[:end]).split(b"\r\n")
        del self.buffer[:end + 4]
        status = lines[0].split()
        headers = {}
        for line in lines[1:]:
            name, sep, value = line.partition(b":")
            if sep:
                headers[name.strip().lower()] = value.strip()
        expected = base64.b64encode(hashlib.sha1((key + WS_GUID).encode("ascii")).digest())
        if len(status) < 2 or status[1] != b"101" or headers.get(b"sec-websocket-accept") != expected:
            raise ConnectionError("WebSocket upgrade rejected")

    def _read_one_frame(self):
        # Keep the whole frame buffered until complete, including across read timeouts.
        self._fill(2)
        fin = bool(self.buffer[0] & 0x80)
        opcode = self.buffer[0] & 0x0F
        masked = bool(self.buffer[1] & 0x80)
        length = self.buffer[1] & 0x7F
        # RFC 6455 §5.5: control frames MUST NOT be fragmented and MUST have payload <= 125 bytes.
        if opcode >= 0x8 and (not fin or length > _MAX_CONTROL_FRAME):
            raise ConnectionError("Invalid WebSocket control frame")
        offset = 2
        if length >= 126:
            offset += 2 if length == 126 else 8
            self._fill(offset)
            length = int.from_bytes(self.buffer[2:offset], "big")
        if length > _MAX_FRAME:
            raise ConnectionError("WebSocket frame too large")
        end = offset + (4 if masked else 0) + length
        self._fill(end)
        if masked:
            mask = self.buffer[offset:offset + 4]
            offset += 4
            payload = bytes(b ^ mask[i & 3] for i, b in enumerate(self.buffer[offset:end]))
        else:
            payload = bytes(self.buffer[offset:end])
        del self.buffer[:end]
        return fin, opcode, payload

    def read_frame(self):
        while True:
            fin, opcode, payload = self._read_one_frame()
            if opcode >= 0x8:
                return opcode, payload
            if opcode != 0x0:
                if fin:
                    self._frag_opcode = None
                    self._frag_chunks.clear()
                    return opcode, payload
                self._frag_opcode = opcode
                self._frag_chunks = bytearray(payload)
                continue
            if self._frag_opcode is None:
                raise ConnectionError("Unexpected WebSocket continuation frame")
            if len(self._frag_chunks) + len(payload) > _MAX_FRAME:
                self._frag_opcode = None
                self._frag_chunks.clear()
                raise ConnectionError("WebSocket frame too large")
            self._frag_chunks.extend(payload)
            if fin:
                full_opcode = self._frag_opcode
                full_payload = bytes(self._frag_chunks)
                self._frag_opcode = None
                self._frag_chunks.clear()
                return full_opcode, full_payload
