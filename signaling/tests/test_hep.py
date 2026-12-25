"""Tests for the HEPv3 parser (aipbx_signaling.hep).

The fixtures are built here byte by byte as HEPv3 datagrams: a 6-byte header
("HEP3" + total length) and chunks with a 6-byte header (vendor, type,
length), the shape Asterisk's res_hep sends (checked against a live capture,
see test_live_asterisk_capture).

Runs with either runner: `python3 -m unittest discover signaling/tests`
or `pytest signaling/tests`.
"""

from __future__ import annotations

import gzip
import json
import os
import socket
import struct
import sys
import unittest

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from aipbx_signaling import hep  # noqa: E402

INVITE = (
    "INVITE sip:101@192.0.2.20:5060 SIP/2.0\r\n"
    "Via: SIP/2.0/UDP 192.0.2.10:5060;branch=z9hG4bK-1\r\n"
    "From: <sip:201@192.0.2.10>;tag=aa11\r\n"
    "To: <sip:101@192.0.2.20>\r\n"
    "Call-ID: 88cc0c5b-ef95-4d22-b8a9-b381b8dc152f\r\n"
    "CSeq: 1 INVITE\r\n"
    "Content-Length: 0\r\n\r\n"
)

OK_200 = (
    "SIP/2.0 200 OK\r\n"
    "Via: SIP/2.0/UDP 192.0.2.10:5060;branch=z9hG4bK-1\r\n"
    "From: <sip:201@192.0.2.10>;tag=aa11\r\n"
    "To: <sip:101@192.0.2.20>;tag=bb22\r\n"
    "Call-ID: 88cc0c5b-ef95-4d22-b8a9-b381b8dc152f\r\n"
    "CSeq: 1 INVITE\r\n\r\n"
)

OPTIONS = (
    "OPTIONS sip:101@192.0.2.20:51522 SIP/2.0\r\n"
    "From: <sip:101@192.0.2.10>;tag=cc33\r\n"
    "To: <sip:101@192.0.2.20>\r\n"
    "Call-ID: 43c45272-efc8-430a-ac74-cd669a5c3405\r\n"
    "CSeq: 102 OPTIONS\r\n\r\n"
)

#: What res_hep_rtcp actually sends: Asterisk's `rtcp_report` JSON, with one
#: report block. The shape is pinned by main/rtp_engine.c.
RTCP_REPORT = json.dumps({
    "ssrc": 4001170063,
    "type": 201,
    "report_count": 1,
    "sender_information": None,
    "report_blocks": [{
        "source_ssrc": 4001170063,
        "fraction_lost": 26,       # 8-bit fixed point: ~10 %
        "packets_lost": 143,
        "highest_seq_no": 9001,
        "ia_jitter": 96,           # timestamp units, not ms
        "lsr": "0",
        "dlsr": 0,
    }],
})


def tlv(tlv_type: int, value: bytes, vendor: int = 0) -> bytes:
    return struct.pack(">HHH", vendor, tlv_type, len(value) + 6) + value


def hep_packet(payload: bytes, *, family: int = 1, transport: int = 17,
               src: str = "192.0.2.10", sport: int = 5060,
               dst: str = "192.0.2.20", dport: int = 5060,
               ts: int = 1792181287, capture_id: int = 1234,
               call_id: str = "", gzip_payload: bool = False) -> bytes:
    """A HEPv3 datagram as res_hep builds it (`family` is the protocol type)."""
    body = b""
    body += tlv(hep.HEP_IP_FAMILY, bytes([2]))
    body += tlv(hep.HEP_IP_PROTO, bytes([transport]))
    body += tlv(hep.HEP_SRC_PORT, struct.pack(">H", sport))
    body += tlv(hep.HEP_DST_PORT, struct.pack(">H", dport))
    body += tlv(hep.HEP_TIMESTAMP, struct.pack(">I", ts))
    body += tlv(0x000A, struct.pack(">I", 0))
    body += tlv(hep.HEP_PROTOCOL_TYPE, bytes([family]))
    body += tlv(hep.HEP_CAPTURE_ID, struct.pack(">I", capture_id))
    body += tlv(hep.HEP_SRC_IP4, socket.inet_aton(src))
    body += tlv(hep.HEP_DST_IP4, socket.inet_aton(dst))
    body += tlv(hep.HEP_AUTH_KEY, b"aipbx")
    if call_id:
        body += tlv(hep.HEP_CALL_ID, call_id.encode())
    if gzip_payload:
        body += tlv(hep.HEP_PAYLOAD_GZ, gzip.compress(payload))
    else:
        body += tlv(hep.HEP_PAYLOAD, payload)
    return hep.HEP_MAGIC + struct.pack(">H", len(body) + 6) + body


# One datagram of a live Asterisk 22 capture (res_hep_rtcp, a sender report
# between two LXD test hosts), byte for byte. Until 1.50.8 the parser lost the
# report itself, so no RTCP counter was ever stored.
LIVE_RTCP = bytes.fromhex(
    "4845503301d800000001000702000000020007110000000700082c8f0000000800082e4f"
    "00000009000a6adbb76f0000000a000a000d17460000000b0007050000000c000a000003"
    "e900000003000a0ada310100000004000a0ada31790000000e000b616970627800000011"
    "002a31373731623766352d616132312d343633622d396639372d62316563326436373137"
    "34620000000f01467b2273737263223a343030313737333033392c2274797065223a3230"
    "302c227265706f72745f636f756e74223a312c2273656e6465725f696e666f726d617469"
    "6f6e223a7b226e74705f74696d657374616d705f736563223a2231373932373834323339"
    "222c226e74705f74696d657374616d705f75736563223a22383536393930222c22727470"
    "5f74696d657374616d70223a34303030302c227061636b657473223a3235302c226f6374"
    "657473223a34303030307d2c227265706f72745f626c6f636b73223a5b7b22736f757263"
    "655f73737263223a323032313239373339372c226672616374696f6e5f6c6f7374223a30"
    "2c227061636b6574735f6c6f7374223a302c22686967686573745f7365715f6e6f223a36"
    "303636302c2269615f6a6974746572223a302c226c7372223a2230222c22646c7372223a"
    "307d5d7d"
)


class TestSip(unittest.TestCase):
    def test_invite(self):
        event = hep.parse_event(hep_packet(INVITE.encode()))
        self.assertIsNotNone(event)
        self.assertEqual("sip", event["proto"])
        self.assertEqual("INVITE", event["method"])
        self.assertEqual("88cc0c5b-ef95-4d22-b8a9-b381b8dc152f", event["call_id"])
        self.assertEqual("", event["status_code"])
        self.assertEqual("192.0.2.10:5060", event["src"])
        self.assertEqual("192.0.2.20:5060", event["dst"])
        self.assertEqual("udp", event["transport"])
        self.assertEqual(1792181287, event["ts"])
        self.assertEqual("1234", event["capture_id"])
        self.assertIn("<sip:201@192.0.2.10>", event["from_uri"])
        self.assertEqual("201", hep.caller_number(event["from_uri"]))

    def test_response(self):
        event = hep.parse_event(hep_packet(OK_200.encode()))
        self.assertEqual("RESPONSE", event["method"])
        self.assertEqual("200", event["status_code"])
        self.assertTrue(event["first_line"].startswith("SIP/2.0 200"))

    def test_options_keepalive(self):
        event = hep.parse_event(hep_packet(OPTIONS.encode()))
        self.assertEqual("OPTIONS", event["method"])
        self.assertEqual("101", hep.caller_number(event["from_uri"]))

    def test_tcp_transport_name(self):
        event = hep.parse_event(hep_packet(OPTIONS.encode(), transport=6))
        self.assertEqual("tcp", event["transport"])

    def test_vendor_chunks_are_skipped(self):
        packet = hep_packet(INVITE.encode())
        vendor = tlv(hep.HEP_PAYLOAD, b"not sip", vendor=0x0021)
        packet = hep.HEP_MAGIC + struct.pack(">H", len(packet) + len(vendor)) + vendor + packet[6:]
        self.assertEqual("INVITE", hep.parse_event(packet)["method"])

    def test_gzip_payload(self):
        event = hep.parse_event(hep_packet(INVITE.encode(), gzip_payload=True))
        self.assertEqual("INVITE", event["method"])

    def test_call_id_from_hep_tlv_when_header_is_missing(self):
        event = hep.parse_event(hep_packet(b"not sip at all", call_id="hep-tlv-call-id"))
        self.assertEqual("hep-tlv-call-id", event["call_id"])

    def test_ipv6_endpoints_are_bracketed(self):
        body = b""
        body += tlv(hep.HEP_IP_FAMILY, bytes([10]))
        body += tlv(hep.HEP_IP_PROTO, bytes([17]))
        body += tlv(hep.HEP_SRC_PORT, struct.pack(">H", 5060))
        body += tlv(hep.HEP_DST_PORT, struct.pack(">H", 5061))
        body += tlv(hep.HEP_TIMESTAMP, struct.pack(">I", 1792181287))
        body += tlv(hep.HEP_PROTOCOL_TYPE, bytes([1]))
        body += tlv(hep.HEP_SRC_IP6, socket.inet_pton(socket.AF_INET6, "2001:db8::1"))
        body += tlv(hep.HEP_DST_IP6, socket.inet_pton(socket.AF_INET6, "2001:db8::2"))
        body += tlv(hep.HEP_PAYLOAD, INVITE.encode())
        pkt = hep.HEP_MAGIC + struct.pack(">H", len(body) + 6) + body
        event = hep.parse_event(pkt)
        self.assertIsNotNone(event)
        self.assertEqual("[2001:db8::1]:5060", event["src"])
        self.assertEqual("[2001:db8::2]:5061", event["dst"])


class TestRtcp(unittest.TestCase):
    def test_rtcp_is_not_labelled_sip(self):
        """res_hep_rtcp datagrams arrive with family 1 (SIP) and an RTCP body.

        Classifying by content must still call it RTCP — trusting the family is
        exactly the bug that puts an RTCP report in the SIP stream.
        """
        event = hep.parse_event(hep_packet(RTCP_REPORT.encode(), family=1))
        self.assertEqual("rtcp", event["proto"])
        self.assertEqual("RTCP receiver-report", event["method"])

    def test_sender_report_type(self):
        event = hep.parse_event(hep_packet(
            json.dumps({"SSRC": 4001170051, "TYPE": 200}).encode(), family=1))
        self.assertEqual("rtcp", event["proto"])
        self.assertEqual("RTCP sender-report", event["method"])

    def test_report_metrics_are_kept_and_the_worst_block_wins(self):
        report = json.dumps({
            "ssrc": 11, "type": 201, "report_count": 2,
            "report_blocks": [
                {"source_ssrc": 21, "fraction_lost": 0, "packets_lost": 0,
                 "ia_jitter": 8},
                {"source_ssrc": 22, "fraction_lost": 64, "packets_lost": 900,
                 "ia_jitter": 240},
            ],
        })
        event = hep.parse_event(hep_packet(report.encode(), family=1))
        self.assertEqual("22", event["rtcp_ssrc"])
        self.assertEqual(64, event["rtcp_fraction_lost"])
        self.assertEqual(900, event["rtcp_lost"])
        self.assertEqual(240, event["rtcp_jitter"])

    def test_flat_legacy_report_still_carries_metrics(self):
        event = hep.parse_event(hep_packet(
            json.dumps({"SSRC": 7, "TYPE": 201, "lost": 3, "jitter": 12}).encode(),
            family=1))
        self.assertEqual(3, event["rtcp_lost"])
        self.assertEqual(12, event["rtcp_jitter"])
        self.assertIsNone(event["rtcp_fraction_lost"], "an absent counter stays absent")

    def test_counters_outside_the_column_range_are_dropped(self):
        event = hep.parse_event(hep_packet(
            json.dumps({"SSRC": 7, "TYPE": 201, "lost": -1,
                        "jitter": 2 ** 40, "fraction_lost": "inf"}).encode(),
            family=1))
        self.assertIsNone(event["rtcp_lost"])
        self.assertIsNone(event["rtcp_jitter"])
        self.assertIsNone(event["rtcp_fraction_lost"])

    def test_a_non_rtcp_event_has_no_quality_counters(self):
        event = hep.parse_event(hep_packet(INVITE.encode()))
        self.assertEqual("", event["rtcp_ssrc"])
        self.assertIsNone(event["rtcp_fraction_lost"])

    def test_unknown_rtcp_type_stays_rtcp(self):
        event = hep.parse_event(hep_packet(
            json.dumps({"SSRC": 1, "TYPE": 999}).encode(), family=1))
        self.assertEqual("rtcp", event["proto"])
        self.assertEqual("RTCP", event["method"])

    def test_rtcp_family_without_json_is_rtcp(self):
        event = hep.parse_event(hep_packet(RTCP_REPORT.encode(), family=5))
        self.assertEqual("rtcp", event["proto"])

    def test_rfc3611_xr_hint(self):
        event = hep.parse_event(hep_packet(b"\x80\x00\x00\x01", family=6))
        self.assertEqual("rtcp-xr", event["proto"])


class TestLiveCapture(unittest.TestCase):
    def test_live_asterisk_capture(self):
        event = hep.parse_event(LIVE_RTCP)
        self.assertEqual("rtcp", event["proto"])
        self.assertEqual("udp", event["transport"])
        self.assertEqual("10.218.49.1:11407", event["src"])
        self.assertEqual("10.218.49.121:11855", event["dst"])
        self.assertTrue(event["call_id"].startswith("1771b7f5-"))
        self.assertEqual(0, event["rtcp_fraction_lost"])
        self.assertIsNotNone(event["rtcp_jitter"])


class TestRobustness(unittest.TestCase):
    def test_payload_running_past_the_datagram_is_refused(self):
        packet = hep_packet(INVITE.encode())
        # the last chunk says it is longer than what arrived
        broken = packet[:-5]
        event = hep.parse_event(broken)
        self.assertNotEqual("INVITE", (event or {}).get("method"))

    def test_not_a_hep_packet(self):
        self.assertIsNone(hep.parse_event(b""))
        self.assertIsNone(hep.parse_event(b"HEP3"))
        self.assertIsNone(hep.parse_event(b"\x00" * 32))
        self.assertIsNone(hep.parse_event(b"SIP/2.0 200 OK\r\n\r\n"))

    def test_truncated_datagram_keeps_earlier_tlvs(self):
        packet = hep_packet(INVITE.encode())
        event = hep.parse_event(packet[:len(packet) - 40])
        # The SIP payload is gone, so nothing is stored that pretends to be a
        # SIP message: no method is invented from the surviving TLVs.
        self.assertNotEqual("INVITE", (event or {}).get("method"))

    def test_tlv_length_below_header_is_refused(self):
        body = hep.HEP_MAGIC + struct.pack(">H", 12) + struct.pack(">HHH", 0, 0x0001, 2)
        self.assertIsNone(hep.parse_event(body))
        self.assertEqual([], list(hep.iter_tlvs(body)))

    def test_no_payload_is_not_stored_unless_it_names_a_call(self):
        # Nothing but transport and addresses: no signaling, no row.
        self.assertIsNone(hep.parse_event(hep_packet(b"")))
        # A datagram that still carries the Call-ID is kept, so a call is
        # never lost from the ladder just because the body was dropped.
        event = hep.parse_event(hep_packet(b"", call_id="keep-me"))
        self.assertIsNotNone(event)
        self.assertEqual("keep-me", event["call_id"])

    def test_line_is_bounded(self):
        # A valid message with absurdly long headers: the stored line and the
        # stored address must both be cut, so one message cannot bloat a row.
        long_uri = "9" * 900
        message = ("OPTIONS sip:101@192.0.2.20 SIP/2.0\r\n"
                   "From: <sip:%s@192.0.2.10>;tag=aa\r\n"
                   "To: <sip:101@192.0.2.20>\r\n"
                   "Call-ID: bound-check\r\n"
                   "CSeq: 1 OPTIONS\r\n\r\n") % long_uri
        event = hep.parse_event(hep_packet(message.encode()))
        self.assertIsNotNone(event)
        self.assertLessEqual(len(event["line"]), hep.MAX_LINE)
        self.assertLessEqual(len(event["from_uri"]), 255)
        self.assertEqual("bound-check", event["call_id"])


class TestClassify(unittest.TestCase):
    def test_unknown_payload_uses_family_hint(self):
        self.assertEqual(("mgcp", None), hep.classify(b"\x01\x02", 7))

    def test_unknown_family_is_not_sip(self):
        proto, summary = hep.classify(b"\xff\xfe\xfd", 0)
        self.assertNotEqual("sip", proto)
        self.assertIsNone(summary)

    def test_empty_payload(self):
        self.assertEqual(("sip", None), hep.classify(b"", 1))

    def test_sip_by_content_even_with_wrong_family(self):
        proto, summary = hep.classify(INVITE.encode(), 5)
        self.assertEqual("sip", proto)
        self.assertEqual("INVITE", summary["method"])

    def test_auth_key_verification_and_short_tlvs(self):
        self.assertEqual(0, hep._u16(b"\x01"))
        self.assertEqual(0, hep._u32(b"\x01\x02\x03"))
        self.assertEqual(5060, hep._u16(struct.pack(">H", 5060)))

        pkt = hep_packet(INVITE.encode())
        # Default empty auth_key remains permissive when no shared secret is configured.
        self.assertIsNotNone(hep.parse_event(pkt))
        # Matching auth_key accepts; wrong auth_key rejects.
        self.assertIsNotNone(hep.parse_event(pkt, auth_key="aipbx"))
        self.assertIsNone(hep.parse_event(pkt, auth_key="wrong-key"))

    def test_pep690_oversized_rtcp_type_does_not_raise(self):
        payload = json.dumps({"ssrc": 1, "type": "9" * 5000}).encode()
        event = hep.parse_event(hep_packet(payload, family=1))
        self.assertIsNotNone(event)
        self.assertEqual("rtcp", event["proto"])
        self.assertEqual("RTCP", event["method"])

    def test_trailing_junk_past_hep_total_len_is_ignored(self):
        pkt = hep_packet(INVITE.encode())
        # Append a fake TLV after declared total_len
        spoof_tlv = tlv(hep.HEP_CALL_ID, b"spoofed-trailing-call-id")
        event = hep.parse_event(pkt + spoof_tlv)
        self.assertIsNotNone(event)
        self.assertEqual("88cc0c5b-ef95-4d22-b8a9-b381b8dc152f", event["call_id"])

    def test_sip_body_cannot_spoof_headers_and_compact_headers_work(self):
        msg = (
            "INVITE sip:101@192.0.2.20 SIP/2.0\r\n"
            "f: <sip:201@192.0.2.10>;tag=a1\r\n"
            "t: <sip:101@192.0.2.20>\r\n"
            "i: real-compact-id\r\n"
            "\r\n"
            "v=0\r\n"
            "From: <sip:999@evil.invalid>\r\n"
            "Call-ID: spoofed-body-id\r\n"
        )
        event = hep.parse_event(hep_packet(msg.encode()))
        self.assertIsNotNone(event)
        self.assertEqual("real-compact-id", event["call_id"])
        self.assertIn("201@192.0.2.10", event["from_uri"])


if __name__ == "__main__":
    unittest.main()
