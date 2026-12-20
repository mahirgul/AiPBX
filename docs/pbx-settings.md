# PBX Settings

**System → PBX Settings** (`/asterisk-settings`, administrators) holds the settings that apply to the
whole PBX, one tab per subject. Saving marks the change for **Apply** ([Portal basics](portal.md)),
unless a tab says otherwise.

| Tab | What it sets | More |
|-----|--------------|------|
| **PJSIP & Net** | Global SIP TLS method (`pjsip_tls_method`, defaulting to `tlsv1_2` for desk phone compatibility; optional `tlsv1_2,tlsv1_3` or `tlsv1_3`, overridable per custom transport) and SIP domain, audio codecs for web and for desk phones, SIP user agent, direct media, symmetric RTP, how often extensions are checked (qualify), ring timeouts for internal and outbound calls, and **Addresses the PBX uses**: *External IP Address*, *Public media address*, *Local Network & VPN Subnets* and, while it is set, *This server's address on the local network*. The ports of UDP, TCP and TLS are on [Transports](transports.md). | [WebRTC & NAT](webrtc-nat.md), [Network settings](network-settings.md), [Post-Quantum Cryptography](post-quantum-cryptography.md) |
| **RTP** | The audio and video port range (a change needs an Asterisk restart) and Strict RTP. | [Network ports](network-ports.md) |
| **T.38 Fax** | The UDPTL ports for fax media, checksums and error correction (FEC). | [Trunks](trunks.md) |
| **Video** | Video calls on or off, the codec, the largest resolution and frame rate. | [Video calls](video-calls.md) |
| **Language** | The system's default language, and **Time zone and tones**: one time zone for the server, the portal, call records and time conditions, and the ring and busy tones by country. | [Network settings](network-settings.md#time-zone-and-tones) |
| **AMD** | Answering machine detection, used by the auto dialer. | [Auto dialer](auto-dialer.md) |
| **Voicemail** | Message limits and PIN rules. | [Voicemail](voicemail.md#limits-and-pin-rules) |
| **Tuning & Ops** | Max-Forwards, Timer T1 / Timer B, adaptive jitter buffer, and the safe night maintenance restart window. | [PBX tuning](pbx-tuning.md) |

The web phone's ring and dial tones and **Spoken status instead of tones** are on **PBX → Sounds → Ringtone** (`/sounds?tab=ring`, see [PBX tuning](pbx-tuning.md#spoken-status-instead-of-tones)).

Signaling capture (SIP traffic files, call quality) moved to **Troubleshooting → SIP capture settings** ([Signaling](signaling.md)); Live Diagnostics (10-minute SIP debug & log rotation) moved to **Troubleshooting → Asterisk Logs** (`/asterisk-logs`) and Failed Registration Threshold / PJSIP ACL moved to **Security → Fail2ban** (`/fail2ban?tab=pjsip_acl`) in v1.84.0.

Settings an option list does not reach go into [Advanced Configuration](advanced-config.md).
