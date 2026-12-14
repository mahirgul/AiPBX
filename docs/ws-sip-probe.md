# Probing SIP over the WebSocket a browser phone uses

A browser softphone does not open a SIP socket. It opens a WebSocket to the
portal's `/ws` endpoint, carries a `REGISTER` in a text frame, answers the digest
challenge, and sends a bare CRLF every 25 seconds or so to keep an intermediate
proxy from closing an idle connection.

`scripts/ws_sip_probe.py` does the same from a shell, so the whole path can be
tested without a browser, a portal login or a microphone:

```
browser  ->  reverse proxy  ->  Apache  ->  Asterisk
```

It answers only one question — *does this WebSocket carry a registration?* — and
it answers it with a distinct exit code for each way the answer can be no.

## Running it

```bash
# local, plaintext WebSocket
python3 scripts/ws_sip_probe.py --url ws://127.0.0.1:8088/ws \
    --user 2001 --password-file ~/.ext.pass

# through the public name, then hold the socket open for 150 s
python3 scripts/ws_sip_probe.py --url wss://pbx.example.com/ws \
    --user 2001 --password-file ~/.ext.pass --hold 150
```

`--password-file` is worth preferring to `--password`: an argument is visible to
every user on the box through `ps`.

`--host` sets the SIP domain when it differs from the URL host (a proxy on
`pbx.example.com` forwarding to a registrar that knows itself as
`sip.example.com`).

## Exit codes

| Code | Meaning | Where to look |
|---:|---|---|
| 0 | Registered over the WebSocket, and stayed connected for `--hold` | — |
| 2 | TCP or TLS connection failed | listener, firewall, wrong port |
| 3 | TLS certificate rejected | chain, hostname, expiry (`--insecure` to isolate) |
| 4 | The HTTP upgrade was refused (not `101`) | proxy path, `Upgrade` handling, wrong endpoint |
| 5 | The registrar refused the registration | transport/domain mismatch, unknown extension |
| 6 | Credentials rejected | password, extension, ACL |
| 7 | The socket dropped while holding it open | idle timeout, proxy closing the connection |

Codes 2–4 mean the request never became SIP. Codes 5–6 mean Asterisk answered and
said no. Code 7 only appears with `--hold`, and is the one to trust when a phone
registers and then goes unreachable a minute later.

## What it proves, and what it does not

It proves the WebSocket path reaches the SIP endpoint, that the digest challenge
is answered in a form Asterisk accepts, and that the connection survives idle
time as configured by `--keepalive`.

It does **not** prove that audio flows, that SRTP is negotiated, or that the
portal's own JavaScript client works. Those are separate tests: registration is
signalling only.

## Traps

- **ALPN is part of the handshake.** The probe offers `http/1.1`. A front end
  that routes TLS by ALPN (one listener splitting the portal from the
  SIP-over-WSS endpoint) will send a client that offers nothing down the wrong
  branch and close it, which surfaces as exit 2 rather than as a certificate
  problem.
- **A `101` is not enough.** The `Sec-WebSocket-Accept` header must match the
  SHA-1 of the key you sent. A proxy that answers `101` itself and never
  forwards the upgrade passes a naive check and fails this one.
- **Via and Contact carry the WebSocket transport.** RFC 7118 registers over
  `WS`/`WSS`; a registrar that validates the transport can reject a message that
  arrives in a frame but advertises `TLS`.
- **Keepalive frames are `\r\n` text frames**, not WebSocket pings. A proxy that
  honours ping/pong but not the SIP keepalive will still drop you.
- **One probe is one registration.** Repeating it in a tight loop from one
  address can trip fail2ban, exactly as repeated password failures would.

## Tests

```bash
cd scripts && python3 -m unittest test_ws_sip_probe
```

The suite runs a fake registrar behind a real WebSocket handshake on loopback,
so the upgrade, the frame masking, the digest maths (including the RFC 2617
vector) and each exit code are covered without a PBX.
