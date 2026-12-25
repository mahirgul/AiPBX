"""Tests for scripts/ws_sip_probe.py.

A fake registrar sits behind a real WebSocket handshake on loopback, so the
upgrade, the client frame masking, the digest challenge, the keepalive and the
exit codes are all exercised without a browser, a PBX or a package.
"""

from __future__ import annotations

import base64
import contextlib
import hashlib
import io
import os
import re
import socket
import struct
import sys
import threading
import time
import unittest
from unittest import mock

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import ws_sip_probe as ws_probe  # noqa: E402

REALM = "asterisk"
NONCE = "dcd98b7102dd2f0e8b11d0f600bfb0c093"
USER = "2001"
# A fixture both sides agree on: not a credential, and written out rather than
# generated so a failing digest test is reproducible.
CREDENTIAL = "extension-fixture"


def _recv_exact(conn: socket.socket, count: int) -> bytes:
    data = b""
    while len(data) < count:
        chunk = conn.recv(count - len(data))
        if not chunk:
            raise ConnectionError("peer closed")
        data += chunk
    return data


def _read_frame(conn: socket.socket) -> tuple[int, bytes]:
    first, second = _recv_exact(conn, 2)
    opcode = first & 0x0F
    length = second & 0x7F
    if length == 126:
        length = struct.unpack(">H", _recv_exact(conn, 2))[0]
    elif length == 127:
        length = struct.unpack(">Q", _recv_exact(conn, 8))[0]
    mask = _recv_exact(conn, 4) if second & 0x80 else b"\x00" * 4
    payload = _recv_exact(conn, length) if length else b""
    return opcode, bytes(b ^ mask[i % 4] for i, b in enumerate(payload))


def _frame(text: str) -> bytes:
    payload = text.encode()
    length = len(payload)
    if length < 126:
        header = bytes([0x81, length])
    elif length < 65536:
        header = bytes([0x81, 126]) + struct.pack(">H", length)
    else:
        header = bytes([0x81, 127]) + struct.pack(">Q", length)
    return header + payload  # server frames are never masked


class FakeRegistrar:
    """One connection, one conversation. `mode` picks how hospitable it is."""

    def __init__(self, mode: str = "auth", qop: str = "auth", algorithm: str = "MD5",
                 password: str = CREDENTIAL):
        self.mode = mode
        self.qop = qop
        self.algorithm = algorithm
        self.password = password
        self.frames: list[str] = []
        self.error: Exception | None = None
        self.server = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
        self.server.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
        self.server.bind(("127.0.0.1", 0))
        self.server.listen(1)
        self.server.settimeout(5)
        self.port = self.server.getsockname()[1]
        self.thread = threading.Thread(target=self._serve, daemon=True)

    @property
    def url(self) -> str:
        return f"ws://127.0.0.1:{self.port}/ws"

    def __enter__(self) -> "FakeRegistrar":
        self.thread.start()
        return self

    def __exit__(self, *exc_info) -> None:
        self.server.close()
        self.thread.join(timeout=5)

    # -- server ------------------------------------------------------------
    def _serve(self) -> None:
        conn = None
        try:
            conn, _ = self.server.accept()
            conn.settimeout(5)
            head = b""
            while b"\r\n\r\n" not in head:
                chunk = conn.recv(4096)
                if not chunk:
                    return
                head += chunk
            text = head.split(b"\r\n\r\n", 1)[0].decode("latin-1")
            if self.mode == "refuse_upgrade":
                conn.sendall(b"HTTP/1.1 403 Forbidden\r\nServer: nginx\r\n\r\n")
                return
            key = re.search(r"Sec-WebSocket-Key:\s*(\S+)", text, re.I)
            accept = base64.b64encode(
                hashlib.sha1((key.group(1) + ws_probe.GUID).encode()).digest()).decode()
            conn.sendall((
                "HTTP/1.1 101 Switching Protocols\r\n"
                "Upgrade: websocket\r\n"
                "Connection: Upgrade\r\n"
                f"Sec-WebSocket-Accept: {accept}\r\n\r\n"
            ).encode())
            self._talk(conn)
        except Exception as exc:  # surfaced by the test, not swallowed
            self.error = exc
        finally:
            if conn is not None:
                try:
                    conn.close()
                except OSError:
                    pass

    def _talk(self, conn: socket.socket) -> None:
        for _ in range(8):
            opcode, payload = _read_frame(conn)
            if opcode == 0x8:
                return
            if opcode != 0x1:
                continue
            message = payload.decode("utf-8", "replace")
            self.frames.append(message)
            reply = self._answer(message)
            if reply:
                conn.sendall(_frame(reply))

    def _answer(self, message: str) -> str:
        if self.mode == "silent":
            return ""
        if self.mode == "open":
            return self._ok()
        if self.mode == "refuse_registration":
            return "SIP/2.0 403 Forbidden\r\nContent-Length: 0\r\n\r\n"
        if re.search(r"^(Proxy-)?Authorization:", message, re.I | re.M):
            return self._ok() if self._authorised(message) else \
                "SIP/2.0 403 Forbidden\r\nContent-Length: 0\r\n\r\n"
        qop = f';qop="{self.qop}"' if self.qop else ""
        return (
            "SIP/2.0 401 Unauthorized\r\n"
            f'WWW-Authenticate: Digest realm="{REALM}", nonce="{NONCE}"{qop}, '
            f"algorithm={self.algorithm}\r\n"
            "Content-Length: 0\r\n\r\n"
        )

    @staticmethod
    def _ok() -> str:
        return ("SIP/2.0 200 OK\r\n"
                f"To: <sip:{USER}@127.0.0.1>;tag=as1\r\n"
                "Content-Length: 0\r\n\r\n")

    def _authorised(self, message: str) -> bool:
        line = re.search(r"^(?:Proxy-)?Authorization:\s*(.+)$", message, re.I | re.M)
        if not line:
            return False
        params = {}
        for key, quoted, bare in re.findall(r'(\w+)\s*=\s*(?:"([^"]*)"|([^,\s]+))', line.group(1)):
            params[key.lower()] = quoted or bare
        uri = re.search(r"^REGISTER\s+(\S+)\s+SIP/2\.0", message, re.M).group(1)
        algo = params.get("algorithm", "MD5").upper().replace("-", "")
        hasher = hashlib.sha256 if algo == "SHA256" else hashlib.md5
        h = lambda s: hasher(s.encode()).hexdigest()  # noqa: E731
        ha1 = h(f'{params["username"]}:{params["realm"]}:{self.password}')
        ha2 = h(f'REGISTER:{uri}')
        if params.get("qop"):
            expected = h(f'{ha1}:{params["nonce"]}:{params["nc"]}:'
                         f'{params["cnonce"]}:{params["qop"]}:{ha2}')
        else:
            expected = h(f'{ha1}:{params["nonce"]}:{ha2}')
        return expected == params.get("response")


def closed_port() -> int:
    sock = socket.socket()
    sock.bind(("127.0.0.1", 0))
    port = sock.getsockname()[1]
    sock.close()
    return port


def run_probe(url: str, *extra: str) -> tuple[int, str]:
    out = io.StringIO()
    with contextlib.redirect_stdout(out):
        code = ws_probe.main(["--url", url, "--user", USER, *extra])
    return code, out.getvalue()


class RegistrationTests(unittest.TestCase):
    def test_registers_when_the_challenge_offers_qop(self) -> None:
        with FakeRegistrar(qop="auth") as srv:
            code, out = run_probe(srv.url, "--password", CREDENTIAL)
        self.assertEqual(code, 0, out)
        self.assertIn("ok REGISTER accepted", out)
        self.assertIsNone(srv.error)

    def test_registers_when_the_challenge_omits_qop(self) -> None:
        with FakeRegistrar(qop="") as srv:
            code, out = run_probe(srv.url, "--password", CREDENTIAL)
        self.assertEqual(code, 0, out)

    def test_registers_against_a_sha256_challenge(self) -> None:
        with FakeRegistrar(algorithm="SHA-256") as srv:
            code, out = run_probe(srv.url, "--password", CREDENTIAL)
        self.assertEqual(code, 0, out)

    def test_open_registration_needs_no_credentials(self) -> None:
        with FakeRegistrar(mode="open") as srv:
            code, out = run_probe(srv.url)
        self.assertEqual(code, 0, out)
        self.assertIn("without a challenge", out)

    def test_wrong_password_is_reported_as_rejected(self) -> None:
        with FakeRegistrar() as srv:
            code, out = run_probe(srv.url, "--password", "wrong-" + os.urandom(4).hex())
        self.assertEqual(code, 6, out)
        self.assertIn("credentials rejected", out)

    def test_missing_password_stops_at_the_challenge(self) -> None:
        with FakeRegistrar() as srv:
            code, out = run_probe(srv.url)
        self.assertEqual(code, 6, out)
        self.assertIn("no password supplied", out)

    def test_refused_upgrade_is_code_4(self) -> None:
        with FakeRegistrar(mode="refuse_upgrade") as srv:
            code, out = run_probe(srv.url, "--password", CREDENTIAL)
        self.assertEqual(code, 4, out)
        self.assertIn("upgrade refused", out)

    def test_refusal_before_authentication_is_code_5(self) -> None:
        with FakeRegistrar(mode="refuse_registration") as srv:
            code, out = run_probe(srv.url, "--password", CREDENTIAL)
        self.assertEqual(code, 5, out)

    def test_silent_registrar_is_code_7(self) -> None:
        with FakeRegistrar(mode="silent") as srv:
            code, out = run_probe(srv.url, "--password", CREDENTIAL, "--timeout", "1")
        self.assertEqual(code, 7, out)

    def test_unreachable_port_is_code_2(self) -> None:
        code, out = run_probe(f"ws://127.0.0.1:{closed_port()}/ws")
        self.assertEqual(code, 2, out)

    def test_keepalive_reaches_the_server_as_a_crlf_frame(self) -> None:
        with FakeRegistrar() as srv:
            ws = ws_probe.WebSocket(srv.url, 5)
            code, _ = ws_probe.register(ws, USER, CREDENTIAL, "127.0.0.1", 5)
            self.assertEqual(code, 0)
            ws.keepalive()
            deadline = time.monotonic() + 2
            while time.monotonic() < deadline and "\r\n" not in srv.frames:
                time.sleep(0.02)
            ws.close()
        self.assertIn("\r\n", srv.frames)


class DigestTests(unittest.TestCase):
    def test_matches_the_rfc_2617_vector(self) -> None:
        challenge = {"realm": "testrealm@host.com", "nonce": NONCE, "qop": "auth"}
        with mock.patch.object(ws_probe.uuid, "uuid4") as fake:
            fake.return_value.hex = "0a4f113b"
            response, nc, cnonce, qop, algo = ws_probe.digest_response(
                "GET", "/dir/index.html", "Mufasa", "Circle Of Life", challenge)
        self.assertEqual(response, "6629fae49393a05397450978507c4ef1")
        self.assertEqual((nc, cnonce, qop, algo), ("00000001", "0a4f113b", "auth", "MD5"))

    def test_without_qop_uses_the_short_form(self) -> None:
        challenge = {"realm": "asterisk", "nonce": NONCE}
        response, _, _, qop, algo = ws_probe.digest_response(
            "REGISTER", "sip:example.com", "2001", CREDENTIAL, challenge)
        self.assertEqual(qop, "")
        self.assertEqual(algo, "MD5")
        self.assertEqual(len(response), 32)

    def test_sha256_is_chosen_from_the_challenge(self) -> None:
        _, _, _, _, algo = ws_probe.digest_response(
            "REGISTER", "sip:example.com", "2001", CREDENTIAL,
            {"realm": "asterisk", "nonce": NONCE, "algorithm": "SHA-256"})
        self.assertEqual(algo, "SHA-256")
        _, _, _, _, algo512 = ws_probe.digest_response(
            "REGISTER", "sip:example.com", "2001", CREDENTIAL,
            {"realm": "asterisk", "nonce": NONCE, "algorithm": "SHA-512-256"})
        self.assertEqual(algo512, "SHA-512-256")
        with self.assertRaises(ws_probe.WsError):
            ws_probe.digest_response(
                "REGISTER", "sip:example.com", "2001", CREDENTIAL,
                {"realm": "asterisk", "nonce": NONCE, "algorithm": "BOGUS"})


class MessageTests(unittest.TestCase):
    def test_status_is_parsed(self) -> None:
        self.assertEqual(ws_probe.status_of("SIP/2.0 200 OK\r\n\r\n"), (200, "OK"))

    def test_a_non_sip_message_is_a_failure(self) -> None:
        with self.assertRaises(ws_probe.WsError):
            ws_probe.status_of("HTTP/1.1 200 OK\r\n\r\n")

    def test_challenge_parameters_are_read_with_and_without_quotes(self) -> None:
        message = ('SIP/2.0 401 Unauthorized\r\n'
                   'WWW-Authenticate: Digest realm="asterisk", nonce="abc", '
                   'qop="auth,auth-int", stale=false\r\n\r\n')
        params = ws_probe.parse_auth_challenge(message, "WWW-Authenticate")
        self.assertEqual(params["realm"], "asterisk")
        self.assertEqual(params["qop"], "auth,auth-int")
        self.assertEqual(params["stale"], "false")

    def test_register_advertises_the_websocket_transport(self) -> None:
        message = ws_probe.build_register("example.com", "2001", "example.com",
                                          "abc123@ws", 1, "z9hG4bK1")
        self.assertIn("Via: SIP/2.0/WSS example.com;branch=z9hG4bK1", message)
        self.assertIn("transport=ws", message)
        self.assertNotIn("TLS", message)


if __name__ == "__main__":
    unittest.main()
