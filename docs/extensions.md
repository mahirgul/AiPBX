# Extensions

**PBX → Extensions** lists every extension with its state (*Registered*, *On a Call*,
*Unreachable*), its SIP password and its settings. A user and an extension are one record: a user
added under **System → Users** with an extension appears here. An extension can also be marked
**Device only (no portal user)** for a shared or unattended phone; it cannot sign in to the portal
or mobile app. Portal users may have no extension at all. Fax users are not listed here; they are on **Fax → Fax Units** (see
[Fax users](fax-users.md)).

Every change goes to Asterisk with **Apply** ([Portal basics](portal.md)). Each extension becomes
`/etc/asterisk/pbx/pjsip_ext_<number>.conf`.

## The table

- **Copy the SIP password** (the copy button beside the hidden password) puts it on the clipboard
  without showing it, for typing into a phone or softphone.
- **Phone keys** (⊞) opens the user's key layout for desk phones ([Desk phones](phones.md#key-layout)).
- **Remove** deletes the extension only; the user account stays.

## The form

The editor has five tabs: **Basic Settings**, **Call Routing & Forwarding**, **Groups & Pickup**,
**Voicemail** and **Advanced SIP & Media**. Save the form, then Apply the pending changes.

| Field | Meaning |
|-------|---------|
| Full name, Extension no | Required. The name is shown to the people this extension calls. |
| SIP password | For desk phones, softphones, the web phone and the apps. Separate from the portal password. |
| SIP authentication | *Enabled* (default) asks every phone for the password. *Disabled* lets a device in by its From header alone: only for devices on a trusted network that cannot authenticate. The web phone and the mobile app always use a password: left empty, a random one is set and handed to them. |
| Internal / External Call CID | The number sent on internal and outbound calls. Which one an outbound route uses is set on the route; a fixed caller ID on the route comes first. |
| Calling permission group, Outbound route group | Which numbers the extension may dial and which outbound routes it uses ([Outbound routes](outbound-routes.md)). |
| Boss - Secretary group | Puts the extension into a boss/secretary pair. The secretary filter applies to internal calls and to every call that reaches the boss from outside: an inbound route, an IVR key, a time condition or an announcement. |
| Voicemail | Box on or off, PIN (empty: the extension number), e-mail with or without the recording, and when calls go there: no answer, unreachable or always ([Voicemail](voicemail.md)). |
| Send the caller in a header | Sends the caller in P-Asserted-Identity. On by default; some desk phones (NEC DT700/DT800/DT900) show "asterisk" as the caller without it. A caller who hides their number stays hidden. Turn it off only for a phone that has trouble with it. |
| Active | Off: the extension cannot register or call, and the user cannot sign in. |
| Device only (no portal user) | For a lobby, door or meeting-room phone or a shared line. The extension registers as a SIP phone and is an extension everywhere (ring groups, queues, BLF keys, inbound routes, provisioning, call records), but it is no person: it cannot sign in to the portal or the mobile app by any way, is not listed under System Users and does not appear in chat. Off by default. An administrator's or your own account cannot be made device only. A [line key](phones.md#key-layout) of a desk phone can carry such an extension next to the user's own. |

### Follow Me

**Call Routing & Forwarding → Follow Me** rings up to five more numbers for the extension: a mobile, an
outside number or another extension. Users set their own on **My Phone**.

| Order | What rings |
| --- | --- |
| One after the other (default) | The extension for its *No answer timeout*, then each number for *Ring each number*, in the order written. When nobody answers, the extension's own no-answer handling follows (forward on no answer, voicemail) |
| All together | The extension and every number at once, for the *No answer timeout* |

An unreachable extension (no phone registered) goes straight to the numbers. Do not disturb and Always forward
come first; Forward on busy is unchanged.

With **The answerer presses 1** on (default), the person who picks up hears "press 1 to accept the call". Anything
else, such as a mobile's voicemail answering, hangs that number up and the call goes on. Outside numbers are
dialled with the extension's own calling permissions and outbound routes. A number that is itself an extension
with Follow Me does not start its own list (no loops).

### SIP settings

For the extension's desk phone or softphone only; the web phone and the mobile apps keep their own.
**Default** leaves the system's value, so leave a field on Default unless a phone needs otherwise.

| Setting | Values | Note |
|---------|--------|------|
| Transport | UDP, TCP, TLS | Default follows the transport the phone registered on, which suits nearly every phone. A chosen one must match the phone, or calls do not reach it. See [Transports](transports.md). |
| DTMF mode | RFC 4733, Inband, SIP INFO, Auto | How key presses are sent. |
| Media encryption | Off, SRTP (SDES), DTLS-SRTP | Choose the method the device supports; DTLS-SRTP is normally used for WebRTC-capable devices. |
| Optimistic media encryption, ICE | Yes / No | Device-specific negotiation/NAT behavior. Leave Default unless the device requires an override. |
| Media address | address | Advertised media address override for this endpoint. Check the server NAT configuration before setting it. |
| Force rport, Rewrite contact, Symmetric RTP | Yes / No | NAT options, for a phone behind a router that rewrites its addresses. |
| Direct media | Yes / No | Lets audio flow between two phones directly, past the PBX. |
| Codecs, in order | g722, alaw, ulaw, g729 (opus optional) | Comma separated. Empty: the system list (`g722,alaw,ulaw,g729` for wired SIP desk phones; WebRTC/mobile clients prefer `opus`). |
| Devices at once | a number | How many devices may register with this extension at the same time. |
| Check interval (seconds) | a number | How often Asterisk checks the phone. 0: never. Empty: the system value. |
| RTP timeout, RTP keepalive | seconds | Timeout controls how long missing RTP is tolerated; keepalive sends periodic RTP to maintain NAT state. Empty inherits the system value. |
| Prompt language | a language | The language of the prompts this extension hears. |

### Opus (`AiPBX-open-opus`)

AiPBX integrates the patched open-source Opus transcoder from [AiPBX-open-opus](https://github.com/mahirgul/AiPBX-open-opus) (GPL-2.0, derived from `traud/asterisk-opus`), fixing Asterisk 18/20/22 `opus_attr` ABI mismatches, negative `opus_samples()` returns, and PLC fallback on corrupted/DTX frames. On the server, as root:

```bash
sudo aipbx-codec-opus install   # build and load patched codec_opus_open_source.so
sudo aipbx-codec-opus status    # installed / stock
sudo aipbx-codec-opus remove    # restore stock codec_opus_open_source.so and reload
```

Wired SIP desk phones default to `g722, alaw, ulaw, g729` for maximum interoperability across desk phone firmware, while WebRTC browser and mobile clients continue using Opus seamlessly (and Opus can be added to any extension's codec list when needed).

#### Intermittent one-way audio on transcoded calls (Ubuntu 26.04 stock Asterisk)

Ubuntu 26.04's distribution `asterisk` package (`1:22.5.2~dfsg+~cs6.15.60671435-1`) carries an older Debian patch (`2016_opus_plc.patch`, tracked as [Debian bug #1151451](https://bugs.debian.org/cgi-bin/bugreport.cgi?bug=1151451), [Launchpad #2053070](https://bugs.launchpad.net/ubuntu/+source/asterisk/+bug/2053070), and Ubuntu SRU [Launchpad #2193661](https://bugs.launchpad.net/ubuntu/+source/asterisk/+bug/2193661)) inside Asterisk's core translation layer (`main/translate.c`). Because this older patch applies PLC sequence-gap tracking unconditionally on every `ast_translate()` path without guarding `native_plc` or capping `PLC_MAX_SEQNO_GAP`, it causes two related symptoms inside `/usr/sbin/asterisk` itself (not in `AiPBX-open-opus`):

1. **One-way live audio on transcoded calls:** when a G.711 SIP trunk switches RTP streams (a new SSRC whose sequence numbers start below the previous stream, common between `183` early media and `200 OK`), Asterisk silently drops subsequent frames on **any** transcoded call (Opus or G.722 ↔ G.711).
2. **Intermittent one-sided MixMonitor call recordings (even on `alaw ↔ alaw` calls):** `MixMonitor` hooks into the channel and invokes `ast_translate()` (`alaw → slin`) to mix audio to disk. When Asterisk's adaptive `JITTERBUFFER` emits a synthetic `seqno == 0` frame (or a trunk switches SSRC), `translate.c` can get stuck dropping that leg's translated frames into the recording file even though live audio between endpoints continues normally.

**Automated AiPBX fix (recommended until Ubuntu ships the SRU):**
- AiPBX provides a minimal, Ed25519-signed single-patch rebuild of Ubuntu 26.04's stock `asterisk` package ([AiPBX-asterisk](https://github.com/mahirgul/AiPBX-asterisk), version `1:22.5.2~dfsg+~cs6.15.60671435-1ubuntu0~aipbx1`) that replaces only `debian/patches/2016_opus_plc.patch` with Debian `1:24.0.0`'s fixed version (`native_plc` guard + `PLC_MAX_SEQNO_GAP 50`). Because `-1ubuntu0~aipbx1` strictly sorts below `-1ubuntu0.1`, standard `apt upgrade` automatically replaces it as soon as Ubuntu publishes an official SRU or security update (no `apt-mark hold`).
- Fresh installs and Asterisk-restarting upgrades apply it automatically, or run on the server as root:
  ```bash
  sudo aipbx-asterisk-plc status
  sudo aipbx-asterisk-plc install   # add --allow-calls if upgrading during live traffic
  sudo aipbx-asterisk-plc revert    # optional: revert to stock Ubuntu package
  ```

**Manual workarounds (if keeping stock Ubuntu `-1`):**
- **Live audio:** in **System → PBX Settings**, select only the G.711 codec used by your SIP trunk (`aLaw` or `uLaw`) under **Audio Codecs** (for WebRTC / mobile clients) **and** under **Desk Phone / Classic SIP Codecs** (for G.722 desk phones), then press **Apply** (and re-provision desk phones if needed). Calls through the trunk then stay on G.711 end to end without transcoding.
- **MixMonitor recordings:** under **PBX → PBX Settings → Tuning & Ops**, switching **Jitter Buffer Mode** to **Disabled (Off)** eliminates synthetic `seqno == 0` frames from Asterisk's adaptive jitter buffer (removing the primary trigger on non-transcoded `alaw ↔ alaw` calls, though a remote trunk SSRC reset can still hit `translate.c` until the patched `asterisk` package is installed). **System → Health checks** automatically shows an informational advisory on the **Asterisk** check while the affected stock Ubuntu `-1` package version is installed.

### G.729

![AiPBX checks for a compatible signed G.729 package, loads it in Asterisk, and continues with a warning if it is unavailable](img/g729-install.svg)

AiPBX installs or upgrades the matching signed G.729 module during installation and upgrade,
tracking the installed Asterisk package version and module generation under `/var/lib/aipbx-system/codec-g729-version`
so legacy or ABI-mismatched binaries are replaced automatically. If the package is unavailable or
fails verification, the rest of the installation continues. G.729 is used for calls when it is
allowed in Asterisk Settings or the extension codec list. On the server, as root:

```
aipbx-codec-g729 install    # downloads the signed prebuilt codec_g729.so (or builds locally), verifies it, loads it
aipbx-codec-g729 upgrade    # upgrades an outdated or Asterisk-ABI-mismatched module safely (also supports --force)
aipbx-codec-g729 status     # installed / outdated / not installed
aipbx-codec-g729 remove
```

[AiPBX-g729](https://github.com/mahirgul/AiPBX-g729) builds the hardened GPL-3.0-or-later module
for Ubuntu 26.04 on amd64 and arm64 with statically bundled Bcg729 1.1.2 (no external
`libbcg729-0` runtime package required). The helper verifies the Ed25519 signature, SHA-256
checksums, and minimum hardened module generation before replacing and loading the binary, and
installs `LICENSE` and `NOTICE` under `/usr/local/share/doc/aipbx-codec-g729/`. If there is no
matching prebuilt file for your Asterisk version, manual `aipbx-codec-g729 install` (or `upgrade`)
builds the same self-contained module locally using `asterisk-dev`, `gcc`, `make`, `libc6-dev`,
and `git`. The automatic step uses signed prebuilt packages. If you remove the module, the next
AiPBX upgrade will try to install it again.

With bundled Bcg729 (`-O3 -flto`), budget roughly ~250–350 concurrent transcoded calls per modern
CPU core. Calls that use G.729 on both sides pass the encoded audio through without transcoding.

For anything not listed, use [Advanced Configuration](advanced-config.md), which can also apply a
setting to all extensions at once.
