# WebRTC, NAT and TURN

The browser phone and the mobile apps are WebRTC clients: signalling goes over a TLS WebSocket
(`wss://your-domain/ws`), audio over DTLS-SRTP negotiated with ICE. Almost every *"no audio"*,
*"only one side hears"* or *"calls start late"* report comes from NAT or a firewall. This page explains
what AiPBX does about it and what you need to configure.

## How a WebRTC call reaches Asterisk

![How a WebRTC call reaches Asterisk](img/webrtc-nat.svg)

ICE tries the candidates in order of preference: the direct path (client to Asterisk's address) and,
when that is blocked, the **TURN relay** on the same server. Clients are given two TURN addresses
and no public STUN server: **TURNS** (TURN over TLS, through the 443 edge) and plain **TURN over UDP
3478**. UDP is the faster relay where it is open; TURNS still works where a firewall with deep packet
inspection drops unencrypted STUN/TURN. A dead address must not slow the call down, so the clients
stop gathering candidates 300 ms after the first relay candidate (3 s at most). (The Android app
falls back to a public STUN server only when no TURN is configured.)

**Network change during a call.** When the network changes (Wi-Fi ↔ mobile data, a new address),
the Android app and the browser phone send a re-INVITE with an **ICE restart**: the call keeps going
and its audio moves to the new network. If the SIP connection is down at that moment, the restart
waits until it is back. The UDP port is `TURN_UDP_PORT` (default 3478) in `/etc/ai-pbx.env`.

TURN credentials are per user and valid for one hour (HMAC-SHA1 with coturn's `static-auth-secret`,
the *TURN REST API* scheme); no static TURN password is ever sent to a client. The browser phone
refreshes them every 30 minutes, so a call-centre tab that stays open all day keeps working.

## What to configure

### 1. External IP and local networks — *PBX Settings*

When the server sits behind NAT (a cloud VM with a private address, a server behind the office
router), set **External IP Address** and list your **Local Network & VPN Subnets** under
**System → PBX Settings**, then *Apply*. AiPBX writes:

- `external_media_address` / `external_signaling_address` and `local_net` on every PJSIP transport —
  desk phones and trunks outside the local networks are given the public address, phones inside keep
  the private one;
- an `[ice_host_candidates]` section in `rtp.conf` mapping the server's private address to the public
  one, with `include_local_address=yes` so clients on the LAN can still use the private address.

### 2. TURNS port — `/etc/ai-pbx.env`

| Setting | Clients are given | Needs open |
|---------|-------------------|-----------|
| `TURNS_PORT=443` (installer default) | `turns:your-domain:443?transport=tcp` | only 443/tcp (plus 3478/udp for the UDP relay) |
| `TURNS_PORT=5349` | `turns:your-domain:5349?transport=tcp` | 5349/tcp |

coturn listens on 5349; the nginx multiplexer on 443 passes TLS connections without ALPN (browsers,
the apps) or with `stun.turn` to it. Clients are given 443, so WebRTC audio works on networks that
allow nothing but 443 (hotels, hospitals, guest Wi-Fi, strict corporate networks). Change it in
`/etc/ai-pbx.env`; the portal reads the file on every request, and clients pick the new port up with
their next credential refresh or sign-in. Updates keep the value, except that the
old default 5349 is switched to 443 once.

coturn relays on the server's own address (`relay-ip` in `/etc/turnserver.conf`, set by the
installer). TURNS connections that arrive through the 443 edge come from `127.0.0.1`; without
`relay-ip` coturn opened the relay on loopback, where Asterisk's media never arrived.

coturn relays **only to this server**: `/etc/turnserver.conf` denies private, link-local and CGNAT
ranges (`denied-peer-ip`) and allows the server's own addresses (`allowed-peer-ip`, every address of
`hostname -I` at install time). Every AiPBX call goes through Asterisk, so the far end of a relay
is always this server; TURN credentials also go to anonymous visitors of websites with the call
widget, and without the rule a relay could reach other hosts of the network. Loopback is denied by
coturn itself. After the server gets a new IP address run `sudo bash /opt/aipbx/install.sh --upgrade`,
or calls that need TURN have no audio. Check it in `/var/log/turnserver/turnserver.log`: a refused
relay shows `peer IP … denied in the range`.

`/etc/turnserver.conf` contains the long-lived shared authentication key. It is
`root:turnserver 0640`; unrelated users must not be able to open it. Installer
temporary files start at 0600, and retained `.new`/`.before-readdress` files are
restricted too. An upgrade repairs old permissions without restarting coturn when
the configuration is unchanged. Address refreshes preserve the ownership and mode.
The portal still uses its runtime environment to issue short-lived credentials;
these file permissions do not separate all service secrets.

### 3. A trusted certificate

TURNS is TLS: browsers refuse a self-signed certificate or one for another name **without any visible
error**, and every call that needs the relay is silent. Check **Security → Certificates**; see
[Certificates](certificates.md).

Under **Security → Certificates → Post-Quantum TLS Policy**, administrators can set **Coturn TURNS TLS Policy** (`turns_tls_policy`) to `default` (TLS 1.2 + 1.3 compatibility) or `tls13_only`. `/etc/turnserver.conf` intentionally omits `ec-curve-name` so OpenSSL 3.5 negotiates post-quantum hybrid groups (`X25519MLKEM768`) natively on TLS 1.3; `/etc/nginx/aipbx-stream.d/10-tls-preread.conf` sets `preread_buffer_size 32k;` so large ML-KEM ClientHello packets do not overflow Nginx ALPN multiplexing. See [Post-Quantum Cryptography](post-quantum-cryptography.md).

### 4. Firewall

| Port | Used for |
|------|----------|
| 443/tcp | portal, `/ws` signalling, chat; TURNS when `TURNS_PORT=443` |
| 3478/udp+tcp, 5349/udp+tcp | STUN/TURN and TURNS directly on coturn |
| 49152-65535/udp | coturn relay ports |
| 10000-20000/udp | Asterisk RTP (the default RTP range is 10000-12999) |
| 4100-4999/udp | Asterisk UDPTL (T.38 fax), only for trunks with T.38 on |

## Desk phones behind NAT

Endpoints for SIP devices are generated with `force_rport`, `rewrite_contact` and `rtp_symmetric`:
replies and audio go to the address and port packets really came from, not to the private address a
phone writes into its messages. `direct_media=no` keeps audio flowing through Asterisk, so two phones
behind two different NATs never need to reach each other, and `qualify` pings keep the router's NAT
entry open.

## One extension, several devices

A desk phone wants plain RTP; WebRTC needs DTLS-SRTP, ICE and AVPF. Every extension therefore has two
endpoints with separate AORs — `1000` for SIP devices and `1000-webrtc` for the browser and the apps —
and the dialplan rings both contact lists in parallel. Mobile AORs keep a single contact
(`max_contacts=1`, `remove_existing=yes`): when a phone moves from Wi-Fi to mobile data, the new
registration replaces the dead one at once.

## Why `stunaddr` is off

With `stunaddr` set in `rtp.conf`, Asterisk sent a STUN request for every RTP session; on ICE sockets
the answer never reached it, so each WebRTC call waited 3 × 3 seconds before the dialplan started
(users saw calls start 4-5 s late on the web, up to 30 s on mobile). The static `[ice_host_candidates]`
mapping gives Asterisk its public address without a network lookup, so `stunaddr` is off by default.
The `rtp_stunaddr_enabled` system setting turns it back on for setups that need it.

## Symmetric NAT, and where it does not work

Media never goes from one client to another. Every WebRTC endpoint has direct media off, so a call
is always client ↔ Asterisk, and Asterisk has a public address. A client behind symmetric NAT, or on
a network that lets only TCP 443 out, cannot reach Asterisk's RTP ports; its path is then
client → coturn (TLS on 443) → Asterisk, the `relay` pair in the troubleshooting below. Desk phones
do not use ICE: they are reached at the address their packets come from (symmetric RTP, rewritten
contact), see [Desk phones behind NAT](#desk-phones-behind-nat).

Port 443 is shared without decrypting anything: nginx reads only the server name and the ALPN of
the TLS hello and passes the connection on (web to Apache, TURN to coturn, SIP over TLS to
Asterisk). That has limits no setting removes:

| Network | What happens |
|---------|--------------|
| A proxy that decrypts and re-signs TLS (corporate "SSL inspection") | The portal may still open, with the proxy's certificate. TURN and SIP over TLS are not HTTP: the proxy drops them, so there is no media and desk phones on 443 do not register. Ask for the server to be exempted from inspection. |
| A firewall that allows 443 only for traffic that looks like a browser (ALPN `h2`/`http/1.1`) | Browsers send TURN over TLS without ALPN: the relay is blocked. Same request: exempt the server. |
| An explicit HTTP proxy (CONNECT) and no direct route | The browser reaches the portal through the proxy; WebRTC media does not use it unless the proxy allows CONNECT to the server on 443 for all traffic. |
| Only UDP blocked, TCP 443 open | Works: this is the case the relay on 443 is for. |

`tail /var/log/nginx/stream.log` shows whether the connection arrived at all and which backend got
it; a network of the first two kinds leaves no line for the TURN attempt.

## Troubleshooting

| Symptom | Check |
|---------|-------|
| Audio only on the server's LAN | *External IP Address* set and applied? `asterisk -rx "rtp show settings"`, `grep -A3 ice_host /etc/asterisk/rtp.conf` |
| No audio on strict networks | certificate trusted for the domain; `TURNS_PORT`; `relay-ip` in `/etc/turnserver.conf`; `tail /var/log/turnserver/turnserver.log` |
| Silent calls after hours on the web | browser console: TURN credential refresh errors; coturn log `401 Unauthorized` |
| Which backend got a 443 connection | `tail /var/log/nginx/stream.log` shows the ALPN and the backend for every connection |

`chrome://webrtc-internals` (or `about:webrtc` in Firefox) shows the candidates of a running call: a
selected pair of type `relay` means the call goes through coturn.

## Addresses behind NAT, and the NAT check

Set these under **PBX Settings → PJSIP & Net**:

- **External IP Address:** what phones and carriers outside see. It can be a host name, such as a dynamic DNS name. Asterisk looks up a name again every 5 minutes for SIP. The address in the browser's ICE candidates is looked up at Apply, so press Apply after the address changes.
- **Public media address (optional):** only if audio and video leave from a different address than signaling.
- **Local Network & VPN Subnets:** every network phones are on without NAT, separated by commas.

**Run the check** on *Network → Network settings* looks for the usual causes of no audio or one-way audio: a public address that is
missing, private or different from the one this server appears from, a server address outside the local networks, saved
addresses that were not applied, audio ports closed in the firewall, and calls in progress that receive nothing. It asks
Google's public STUN server which address this server appears from, and only when you press the button. It does not see
your router, so it lists the ports to forward there.
