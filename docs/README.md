<p align="center"><img src="logo.png" alt="AiPBX" width="96"></p>

# AiPBX Documentation

Administrator documentation for AiPBX on Ubuntu Server 26.04 LTS or later on amd64 and arm64. Start with the
[installation guide](../INSTALL.md), then use the pages below while configuring the system.

> 🖥️ **Live demo:** [aipbx.bid/demo](https://aipbx.bid/demo/) shows every page of the portal with made-up data, without installing anything.
>
> 📖 **GitHub Wiki:** These guides are automatically synced from `docs/` to the [AiPBX GitHub Wiki](https://github.com/mahirgul/AiPBX/wiki) via `scripts/sync_wiki.py`.

> 💡 **Quick Diagnosis:** When something does not work, start with the 🗺️ [system map](system-map.md) (where everything is) and 🛠️ [troubleshooting](troubleshooting.md) (symptom → fix).

## 🚀 Getting started

| Page | What it covers |
|------|----------------|
| 🚀 [Installation & updating](../INSTALL.md) | Requirements, one-line installer, certificates, ports, `aipbx-update` |
| 📦 [Incus or LXD container](incus-lxd.md) | Running the normal install in a system container, networking, snapshots |
| 📺 [Video: Installation](https://www.youtube.com/@aipbx) | Step-by-step setup on YouTube: [English](https://www.youtube.com/watch?v=lH1-k_z5jFE) · [Türkçe](https://www.youtube.com/watch?v=eDHHHW6ZcvQ) · [Deutsch](https://www.youtube.com/watch?v=1QuOM6Rtcbg) |
| 📺 [Video: Menu tour](https://www.youtube.com/@aipbx) | Every screen of the portal on YouTube: [English](https://www.youtube.com/watch?v=xU0BYN6AKE4) · [Türkçe](https://www.youtube.com/watch?v=Teol14NgXbY) · [Deutsch](https://www.youtube.com/watch?v=8whV_DY3ZqQ) |
| 🖥️ [Portal basics](portal.md) | Sidebar layout and appearance, customizable masonry card layouts (`Show card titles`), per-user `/my-phone?tab=appearance` & profile photo upload, logo subtitle tooltip, the *Apply* workflow, edit dialogs, ordering lists, copying records |
| 🎨 [Theme & slot layout architecture](theme-and-slot-architecture.md) | 16-slot CMS shell, Classic/Minimal presets, monochrome icons, per-user `/my-phone?tab=appearance` overrides, profile photo upload, and `theme.json` export/import |
| 💾 [Backups, recovery & rollback](backup-and-rollback.md) | Reproducible daily backups (`aipbx-backup`), disaster recovery restore commands, and zero-downtime automated upgrade rollback (`aipbx-update`) |
| 🧪 [Testing preview features (`next` / Nightly)](testing-next.md) | Opt-in Nightly (`next`) update channel in the portal & CLI, preview community plugins (`catalog-next`), and returning to Stable |
| 🔄 [High availability & standby](high-availability.md) | Managed Active/Standby (`aipbx-ha`) with forced-command SSH replication, fencing, watchdog & optional Keepalived VRRP VIP, plus Hypervisor HA and Warm-Standby |
| 🛠️ [CLI & Server commands](cli.md) | Terminal utilities (`aipbx-update`, `aipbx-backup`, `aipbx-restore`, `aipbx-selftest`, `aipbx-ha`, `aipbx-asterisk-plc`, `aipbx-codec-opus`, `aipbx-codec-g729`, `aipbx-plugin-unit`, `aipbx-cert`, SSO recovery) |
| 🏗️ [Architecture](../ARCHITECTURE.md) | Components, traffic flow, security model |

## 📞 Telephony

| Page | What it covers |
|------|----------------|
| 🌐 [Trunks](trunks.md) | Connection modes, inbound DID trimming, transit routing, outbound caller ID normalization, copy / rename / order |
| 🚫 [Blacklist & Spam blocker](blacklist.md) | Inbound spam blocking, AstDB sub-microsecond lookup, wildcards/patterns, drop/busy/congestion/announcement actions |
| 📤 [Outbound routes](outbound-routes.md) | Dial patterns, number manipulation, trunk failover, route groups, RFC 6442 / RFC 6443 Geolocation emergency headers |
| 🎛️ [Outbound and inbound call normalization](call-normalization.md) | Rules for dialled numbers per device (mobile, desk, web), rules for incoming numbers per trunk, ready-made rules per country, E.164, SIP headers |
| 📥 [Inbound routes (DIDs)](inbound-routes.md) | DID matching, destinations, fax DIDs |
| 🔔 [Ring groups](ring-groups.md) | Ring several numbers at once, in turn or at random; who to ring (every member, not on a call, only idle) |
| 🕘 [Time conditions and holidays](time-conditions.md) | Working hours, time groups, holiday calendars (typed in, `.ics` file or address) |
| 🅿️ [Call parking](parking.md) | Park a call in a numbered slot and pick it up from any phone; BLF on slots |
| 🏷️ [Call modifiers](call-modifiers.md) | Steps on a call's way: set the prompt language, prefix the caller name |
| ⚙️ [PBX Settings](pbx-settings.md) | Every tab of PBX → PBX Settings and where each is explained |
| 📟 [Extensions](extensions.md) | The extension form, copying a SIP password, per-extension SIP settings (transport, DTMF, SRTP, NAT, codecs), `AiPBX-open-opus` (`aipbx-codec-opus`), and G.729 |
| 🛣️ [Transports](transports.md) | Where Asterisk listens for SIP: ports, TCP and TLS, your own transports |
| 🎛️ [Advanced Configuration](advanced-config.md) | Your own Asterisk options, objects and file text that survive regeneration and updates, versions, generated files changed by hand |
| 📠 [Fax users and numbers](fax-users.md) | Fax Units, the number a fax goes out with, several and shared numbers, Fax Settings, who can delete |
| 📠 [Fax cover page](fax-cover-page.md) | One cover template for the organisation, logo, preview as a fax |
| 🔢 [How numbers change on a call](number-normalization.md) | The order of every number setting on routes, trunks and normalization pages, with a diagram |
| 🪪 [Caller ID](caller-id.md) | Which number and name a call shows, outgoing and incoming, with diagrams |
| 💻 [Custom Dialplan](custom-dialplan.md) | Custom Asterisk context injection, syntax validator, internal aggregator, recipe templates (Intercom, Spy, Paging, DISA) |
| ☎️ [Desk phones](phones.md) | Provisioning **255 models** across Yealink, Grandstream, Fanvil (53 models), Snom, Gigaset, Cisco SPA/MPP, Poly and NEC over HTTPS, multi-account DECT base stations, CSV import, waiting phones, network discovery, key layouts (BLF, speed dial, park), re-provision, regions, LDAP phonebook, SIP over TLS on port 443 |
| 📒 [Phonebook](phonebook.md) | Shared company contacts, VIP queue priority, LDAP phonebook, Active Directory and OpenLDAP contacts |
| 🔵 [Cisco 7841 / 7900 / 8800](cisco-callmanager.md) | Enterprise CallManager firmware, model-specific TFTP configuration and the usecallmanager.nz Asterisk patch |
| 🔵 [Cisco Multiplatform (MPP / 3PCC)](cisco-mpp.md) | 6800, 7800 and 8800 series with Cisco's firmware for third-party SIP: zero touch, keys, daylight saving, display languages |
| 🖧 [Network settings](network-settings.md) | The server's network cards, and moving every address after an IP change in one step |
| 🔐 [VPN server, client and Tailscale](vpn.md) | WireGuard, OpenVPN or Tailscale: let phones and laptops reach the PBX through a tunnel (including Yealink OpenVPN `.tar` packages with `vpn.cnf` + keys), and connect the PBX to another network by uploading a profile |
| 🛡️ [Reverse proxy setup](reverse-proxy.md) | Deploying behind Nginx, Caddy, Traefik, HAProxy, Apache; WebRTC WebSocket proxying, trusted proxies, and SIP/RTP bypass |
| 📡 [Network services](network-services.md) | DHCP (option 66/150/160) TFTP and read-only FTP for desk phones on a phone network or VLAN, leases, the options for your own DHCP server, an NTP server and phone logs (syslog) by IP or MAC |
| 🩺 [Health checks](health.md) | 3-tab `/health` dashboard (Checks, Alarms, Daily Summary), 29 automated checks, alarm e-mails, quiet hours, and `aipbx-selftest` |
| 🎙️ [Call recordings](recordings.md) | Where recordings live, automatic MP3 conversion, playback |
| 🎧 [Queues and the agent screen](queues.md) | Queue setup, static and dynamic agents, breaks, waiting calls and callbacks |
| ☎️ [Queue callbacks](queue-callbacks.md) | Press 1 while waiting, manual callbacks, agent-first automatic callbacks and retry behavior |
| 📊 [Reports](reports.md) | Call reports with trunks and direction, Queue Report Centre, PDF and Excel export |
| 🔊 [Sounds & languages](sounds.md) | Custom sounds, AI-generated announcements and hold music, the Turkish prompt packages (six formats), regenerating a prompt |
| 🌍 [Translating](translating.md) | Interface languages, adding or correcting a translation with `scripts/i18n.py`, mobile app texts, prompts in other languages |
| 📹 [Video calls](video-calls.md) | Video between the web phone, the Android app and desk video phones; the one video codec; bandwidth |
| 🗓️ [Video meetings](meetings.md) | Scheduled browser rooms, SFU/Follow-Talker, guest links, invitations, join windows and calendar downloads |
| 🎧 [WebRTC, NAT and TURN](webrtc-nat.md) | Browser and app audio across NAT, external IP, TURNS on 443, troubleshooting silent calls |
| 🗄️ [External databases](external-databases.md) | MySQL/PostgreSQL connections (read-only unless writing is allowed), encrypted credentials, saved queries for Dynamic Routing, the AI Agent and plugins |
| 🔀 [Dynamic Routing](dynamic-routing.md) | Route calls by a value from a database, an HTTP service, a template or an AGI script |
| 🖥️ [AGI scripts](agi-scripts.md) | Python, PHP or Bash AGI scripts written in the portal, run sandboxed |
| 🎚️ [PBX fine tuning & maintenance](pbx-tuning.md) | Jitter buffer, SIP protocol timers (T1, B, Max-Forwards), 10-minute SIP debug, safe night restart window, spoken status messages |
| 🐧 [Linux OS & kernel tuning](linux-tuning.md) | Network sysctl (RTP buffers, MPTCP disable), SIP ALG blacklist, real-time CPU scheduling, OOM protection, needrestart shielding |

## 🔐 Users and security

| Page | What it covers |
|------|----------------|
| 👥 [Users & roles](users-and-roles.md) | Adding users and invitations, the `admin` account, built-in roles, permissions, *My Phone* |
| 🛡️ [Security](security.md) | Firewall (common and per-card rules), `--secure` hardened installer, isolated `aipbx_chat` DB user, **Security → Sign-in**, fail2ban, `aipbx-priv` root helper, Apache sandbox |
| 🔒 [Privileged job state](root-state-paths.md) | Root-owned status, network rollback data and validated upload snapshots |
| 📜 [Privileged job logs](root-log-paths.md) | Root log ownership, portal read access and rotation |
| 🖧 [Network ports & firewall](network-ports.md) | Complete matrix of all TCP/UDP ports, public vs LAN scopes, NAT guidelines, UFW/firewalld/iptables recipes |
| 🛡️ [Threat model & attack surface](threat-model.md) | Security architecture, SIP exposure boundaries, WebRTC/TURNS credentials, recording retention, mobile push tokens, and AI least privilege guardrails |
| 🧪 [Security regression tests](security-regression-tests.md) | Automated security test suites covering privilege boundaries, SSRF/DNS pinning, TLS policy, plugin isolation, and chat DB isolation |
| ⚖️ [GDPR, KVKK & data privacy](privacy.md) | Optional regulatory presets (KVKK, GDPR, CCPA/FCC, HIPAA, PCI-DSS, LGPD), pre-call opt-in/opt-out, periodic beep, retention purge, SAR export, Right to Erasure, and Cloud AI lock |
| 📜 [Certificates](certificates.md) | One certificate for portal, TURNS and SIP-TLS; Let's Encrypt, upload, renewals, live TLS probe |
| 🔐 [Post-quantum & configurable TLS](post-quantum-cryptography.md) | Optional hybrid ML-KEM (`X25519MLKEM768`) TLS policy, Coturn TURNS policy, per-transport `tlsv1_3` SIP-TLS, PQ `age` backups, WireGuard PSK rotation, and `tls_pqc` checks |
| 🔎 [SIP-TLS live probe](sip-tls-probe.md) | Live SIP-TLS handshake, cipher, certificate chain, and protocol verification tool |
| 🔎 [WebSocket SIP probe](ws-sip-probe.md) | Live WSS `/ws` WebRTC SIP endpoint connectivity and upgrade diagnostics |
| 💡 [Busy lamps (BLF)](blf.md) | Desk phone keys for colleagues, do-not-disturb, forwarding and queue login; pickup; voicemail lamp |
| ✉️ [E-mail](mail.md) | Mail relay and e-mail templates (fax, voicemail, invitations, password e-mails) |
| 🗄️ [File storage](file-storage.md) | Chat attachments on the local disk or in an S3-compatible bucket (AWS S3, MinIO, Wasabi, Backblaze B2), moving existing files |
| 🔑 [REST API v1 & outbound webhooks](rest-api-v1.md) | Stateless `/api/v1/*` endpoints, OpenAPI 3.1 spec, Bearer API keys (`apbx_...`), scopes, IP allowlists, and HMAC-SHA256 signed webhooks |
| 🔗 [Connections (Odoo, ERPNext, CRM)](connections.md) | One outside system per connection: its own API key and signed webhook for the live call events, handed over once as a connection pack |
| 🤝 [CRM integrations](crm-integrations.md) | Odoo & ERPNext/Frappe connectors; HubSpot, Zoho, Pipedrive, Bitrix24 through n8n; a signed receiver of your own |
| ⏱️ [Scheduled tasks](scheduled-tasks.md) | Sandboxed background shell, PHP and Python scripts on a cron schedule (`aipbx-task`, systemd-run), run history, bell alarms |
| 🛠️ [Troubleshooting](troubleshooting.md) | The Troubleshooting menu (SIP traffic `.pcap`/calls/ladder/live, problem recording, registrations, call quality, phone logs), changes not applied, calls hung up, sounds not found |

## 🔌 Plugins

Optional integrations are enabled under **Integration → Plugin Catalog** (`/plugins`). Official
plugins ship in AiPBX's `plugins/` directory; community plugins are installed from the opt-in signed
catalog or as uploaded ZIPs. See each guide for its minimum version and installation method:

| Page | Plugin slug | What it covers |
|------|-------------|----------------|
| 🧩 [Plugin system & developer guide](plugin-development.md) | — | The 13 bundled official plugins (`plugins/`), `plg_*` database tables, per-plugin `lang/<code>.json` localization, enabling/disabling integrations, and building custom `.zip` plugins |
| 🛡️ [Containerless plugin isolation](plugin-isolation.md) | — | Opt-in `"service"` manifest, hardened `systemd` units (`DynamicUser=yes`), Unix-socket IPC, `public_http` & `public_ws` WebSocket proxy (`wss-voice-bridge`), `PluginSocketClient`, and Safe Mode |
| 🔑 [Corporate SSO: OpenID Connect, Microsoft & SAML 2.0 (Plugins)](sso.md) | `microsoft-auth`, `oidc-auth`, `saml-auth` | Enterprise Single Sign-On (SSO) with Microsoft Entra ID (Azure AD), Okta, Keycloak, Authentik, Google Workspace, and ADFS with JIT auto-provisioning |
| 🤖 [Auto dialer & AMD campaigns (Plugin)](auto-dialer.md) | `auto-dialer` | Automated outbound calling campaigns with Answering Machine Detection (`AMD`), queue free-agent pacing, voicemail drop, and CSV call results |
| 🪪 [Caller Name (CNAM) Lookup (Plugin)](cnam.md) | `cnam` | Inbound caller name lookup: local phonebook & extensions first, then BulkVS, Telnyx, Twilio, Vonage, OpenCNAM, SignalWire, NumVerify, AbstractAPI or Custom URL with 30-day cache |
| 💬 [SMS & MMS Messaging (Plugin)](sms.md) | `sms` | Two-way text and multimedia messaging via Twilio, Vonage, Plivo, Telnyx, Bandwidth, Sinch, VoIP.ms or BulkVS with multi-user team inboxes, contacts, and SSRF-shielded attachments |
| 🎙️ [AI Voicemail Transcription & Summary (Plugin)](ai-voicemail.md) | `ai-voicemail` | Automated Whisper audio transcription and LLM executive summaries, urgency classification, action-item extraction, and PCI-DSS PII masking |
| 🌐 [SIP Provider Templates (Plugin)](provider-templates.md) | `provider-templates` | 1-click SIP trunk creation from community carrier profiles (Twilio, Telnyx, A1, Drei, etc.) with pre-configured PJSIP NAT, timers, and codec flags |
| 🌐 [Website call widget (Plugin)](web-widgets.md) | `web-widgets` | "Call us" button for websites (WebRTC in the browser), call-back form, allowed websites and limits, WordPress plugin |
| ☁️ [Cloud AI services (Plugin)](cloud-ai.md) | `aicloud`, `ai-voicemail` | Accounts of cloud AI providers (Gemini/Gemma, OpenAI, Anthropic Claude, Azure, Deepgram, Groq, Qwen, Ollama, any OpenAI-compatible service, plus community provider plugins), cloud speech to text, language models, voicemail transcription |
| 🗣️ [Cloud TTS (Plugin)](cloud-tts.md) | `ai-tts` | Text to speech (Google, Amazon Polly, Azure, ElevenLabs, OpenAI) with PBX prompt templates, ElevenLabs Hold Music (MOH) generator, saving to Sounds/MOH |
| 🧠 [Local AI (Plugin)](local-ai.md) | `ailocal` | On-premise Local AI (`aipbx-ai` & `aipbx-tinyasr`): EMA Lightning, TinyVoca, Piper and Kokoro TTS voices, TinyASR 75-language local STT, plus Silero VAD and Smart Turn |
| 🤖 [AI Voice Agent & Settings](ai-settings.md) | Built-in `/ai-agent` | Cascade and Realtime voice agents, ARI and AudioSocket, external DB tools, DTMF and outbound IVR navigation |
| 🎙️ [AI Voice Apps](ai-apps.md) | Built-in `/ai-agent` | Building interactive AI voice apps, prompt flows, appointment booking, RAG Knowledge Base, and call-ending actions |
| 🔀 [AI Gateway](ai-gateway.md) | Built-in `/ai-gateway` | Unified AI provider routing, fallback policies, and latency/error handling across cloud and local models |
| [PBX MCP Server (pilot)](pbx-mcp.md) | `pbx-mcp` | Read system health, extension status, queue summaries and aggregate call statistics from an MCP client |
| 📡 [Signaling capture](signaling.md) | Troubleshooting → SIP capture settings | What `res_hep` sends to the local `aipbx-signaling` daemon, the `pbx_signaling_events` table, `.pcap` capture files, and retention (off by default) |
| 📮 [Voicemail](voicemail.md) | PBX settings → Voicemail | Mailboxes, listening (\*97/\*98, portal, apps, e-mail), message limits and PIN rules |
| 📈 [Call quality](call-quality.md) | Troubleshooting → Call quality | Packet loss in both directions and jitter per trunk and extension from RTCP; a health check alarms when audio is lost |

## 📱 Mobile apps

The 🤖 **Android** and 🍎 **iOS** apps ship from their own repositories with automated builds via
GitHub Actions:

- **Android:** [Google Play](https://play.google.com/store/apps/details?id=com.mhrgl.AiPBX) ·
  [AiPBX-Android Releases](https://github.com/mahirgul/AiPBX-Android/releases)
- **iOS:** [Apple App Store](https://apps.apple.com/app/aipbx/id6852439546) ·
  [AiPBX-ios Releases](https://github.com/mahirgul/AiPBX-ios/releases)

Users sign in with their portal username and password (plus 2FA when enabled), by scanning the QR
code on *My Phone*, with the link in their invitation e-mail, or via a one-time pairing token from
`POST /api/v1/extensions/{id}/pairing`.

## 🗺️ Roadmap, Standards & Specifications

| Page | What it covers |
|------|----------------|
| 🎨 [Portal UI Design Standard](UI_STANDARD.md) | Canonical layout, page header, `uiTabs`, CRUD table, `uiStatusToggleForm`, tooltip, and `UiConsistencyTest` rules |
| ✅ [Release & Stabilization Checklist](RELEASE_CHECKLIST.md) | Pre-release verification gates (`scripts/pre_release_check.sh`, `test_upgrade_path.sh`), weekly `next` → `main` cadence, and multi-repo sync rules |
| 🧹 [Code Simplification Tracker](code-simplification.md) | Ongoing modularization and technical-debt reduction milestones across PHP, Android, and iOS |
| 📜 [SDD Guide & Constitution](specs/README.md) | Specification-Driven Development (SDD) guide, core architectural rules (zero regressions, circuit breakers, pure generators), and living specifications index (Specs 001, 002, 003, 004) |
| 🗺️ [Roadmap](roadmap.md) | Planned work across future waves with detailed requirements and milestone criteria |
| 📦 [Roadmap Archive](roadmap-archive.md) | Historical record of completed waves and delivered milestones |

The [Roadmap](roadmap.md) distinguishes delivered features from proposals and larger future projects.
