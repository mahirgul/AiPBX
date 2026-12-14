# SIP/TLS probe

`scripts/sip_tls_probe.py` registers an extension over SIP/TLS the way a phone
does, and reports the step that failed instead of "TLS is broken". It does the
TLS handshake, the unauthenticated `REGISTER`, the digest challenge and the
authenticated `REGISTER` itself, so its answer covers the same path a phone
takes: the listener, the certificate, the name in the certificate, the
transport's domain, and the extension's credentials.

Use it before changing a phone, when a desk phone says only *registration
failed*, or after a certificate renewal.

## Running it

On the PBX or on any machine that can reach it:

```bash
python3 scripts/sip_tls_probe.py --host sip.example.com --user 1001 \
    --password-file /etc/aipbx/probe.pass
```

- `--host` is the name the phone is configured with, not the container's
  address: a certificate is checked against the name, so probing `127.0.0.1`
  proves the transport and the credentials, never the certificate.
- `--password-file` keeps the extension password out of the shell history and
  out of `ps`. `--password` exists for a one-off.
- `--insecure` turns off certificate trust and the name check. It is for a lab
  box with the self-signed `aipbx.local` certificate, and it says so in the
  output: what it proves then is the transport, the challenge and the
  credentials.
- `--trace` prints the raw SIP messages, including the digest fields. Treat
  that output as a secret.
- Only the standard library is used, so it runs on the PBX without installing
  anything.

## Exit codes

| code | meaning | what it leaves out |
|---|---|---|
| 0 | registered over TLS; the contact is bound for as long as the registrar said | — |
| 2 | TLS handshake failed | no listener on that port, wrong port, firewall, TLS version mismatch |
| 3 | certificate is not trusted for this name | the phone will refuse it too: wrong name, self-signed, incomplete chain, expired |
| 4 | TLS fine, no SIP answer | something accepts the connection and never speaks SIP: a proxy, a load balancer, the wrong service on 5061 |
| 5 | registrar refused before authentication (403, 404, ...) | the transport does not accept this domain, or the extension is not on this PBX |
| 6 | challenge answered, credentials rejected | wrong password, or the extension is disabled |

A `200` to the first, unauthenticated `REGISTER` is reported as well: it means
the transport accepts registrations without a challenge, which is worth
knowing on a PBX that faces the internet.

## When it fails

Work down the codes; each one rules out everything below it.

- **2** — `openssl s_client -connect host:5061 -servername host` separates a
  port that is closed from a TLS version the client and the server do not
  share. Nothing about SIP matters until this passes.
- **3** — the output lists the names the certificate carries. Compare them with
  `--host`: a wildcard covers one label only, and a name that matches the
  certificate but not the phone's configured server name still fails on the
  phone. The Certificates page shows the same certificate and where it came
  from.
- **4** — the connection was accepted and the `REGISTER` sent, but no reply
  arrived. A reverse proxy or a tunnel in front of 5061 answers the handshake
  and cannot forward SIP; SIP/TLS needs a plain path to the PBX.
- **5** — check that the transport's domain matches the name (Transports,
  *PBX Settings → PJSIP & Net*) and that the extension exists and is not
  disabled.
- **6** — the challenge arrived, so the transport, the name and the certificate
  are all fine. Re-set the extension's SIP password and try again.

## Traps

- **fail2ban.** A few failed authentications from the same address are enough
  to ban it, and a banned address looks exactly like a closed port (the packet
  is rejected before SIP). If the host probes the PBX from a fixed address, put
  that address in the jail's `ignoreip`; otherwise unban it before probing
  again.
- **SRTP is a separate setting.** A registration over TLS says nothing about
  media encryption: that is `media_encryption` per extension or trunk, and a
  phone can register over TLS and still send unencrypted audio.
- **A registration is not a call.** The probe proves signalling and
  credentials; codec negotiation, NAT and media still have to be tested with a
  real call.

## Tests

```bash
cd scripts && python3 -m unittest test_sip_tls_probe -v
```

The tests run a small registrar over a real TLS socket and check the digest
math with and without `qop`, the challenge parsing, the name matching and every
exit code, so no PBX and no certificate are needed.
