<p align="center">
  <a href="https://aipbx.bid">
    <img src="docs/logo.png" alt="AI PBX Logo" width="120">
  </a>
</p>

<p align="center">
  <strong>Open-Source Enterprise IP PBX &amp; Unified Communications</strong><br>
  Asterisk 22 · PHP 8 · MariaDB · WebRTC · Team Chat · Android &amp; iOS Apps
</p>

<p align="center">
  📖 <a href="https://github.com/mahirgul/AiPBX/wiki"><strong>Wiki</strong></a> · 📄 <a href="docs/README.md"><strong>Docs</strong></a> · 🌐 <a href="https://aipbx.bid"><strong>Website: aipbx.bid</strong></a> · 🖥️ <a href="https://aipbx.bid/demo/"><strong>Live Demo</strong></a> · 📺 <a href="https://www.youtube.com/@aipbx"><strong>YouTube</strong></a> · 💬 <a href="https://www.reddit.com/r/AiPBX/"><strong>Reddit: r/AiPBX</strong></a>
</p>

<p align="center">
  <a href="https://github.com/mahirgul/AiPBX/releases/latest"><img src="https://img.shields.io/github/v/release/mahirgul/AiPBX?style=for-the-badge&logo=github&label=Release&color=2563EB&logoColor=white" alt="Latest release" height="30"></a>
  <a href="https://apps.apple.com/app/aipbx/id6852439546"><img src="https://img.shields.io/badge/App_Store-Download-0D96F6?style=for-the-badge&logo=apple&logoColor=white" alt="Download on the App Store" height="30"></a>
  <a href="https://play.google.com/store/apps/details?id=com.mhrgl.AiPBX"><img src="https://img.shields.io/badge/Google_Play-Download-01875F?style=for-the-badge&logo=googleplay&logoColor=white" alt="Get it on Google Play" height="30"></a>
  <a href="https://github.com/sponsors/mahirgul"><img src="https://img.shields.io/badge/Sponsor-on_GitHub-EA4AAA?style=for-the-badge&logo=githubsponsors&logoColor=white" alt="Sponsor on GitHub" height="30"></a>
  <a href="https://signup.upcloud.com/?promo=affiliate-aipbx250&amp;utm_source=aipbx&amp;utm_medium=affiliate&amp;utm_campaign=affiliate-aipbx250"><img src="https://img.shields.io/badge/UpCloud-%24250_credit-7B1FA2?style=for-the-badge&logo=upcloud&logoColor=white" alt="UpCloud: $250 credit" height="30"></a>
</p>

<p align="center">
  <a href="LICENSE"><img src="https://img.shields.io/badge/License-MIT-2563EB?style=flat-square" alt="MIT License"></a>
  <img src="https://img.shields.io/badge/Asterisk-22-F68F1E?style=flat-square&logo=asterisk&logoColor=white" alt="Asterisk 22">
  <img src="https://img.shields.io/badge/PHP-8.5-777BB4?style=flat-square&logo=php&logoColor=white" alt="PHP 8.5">
  <img src="https://img.shields.io/badge/Ubuntu-amd64_%7C_arm64-E95420?style=flat-square&logo=linux&logoColor=white" alt="Ubuntu, amd64 and arm64">
</p>

<p align="center">
  <a href="#-quick-start">🚀 Quick Start</a> •
  <a href="#-features">✨ Features</a> •
  <a href="#-mobile-apps">📱 Mobile Apps</a> •
  <a href="#-architecture">🏗️ Architecture</a> •
  <a href="docs/README.md">📚 Docs</a> •
  <a href="CHANGELOG.md">📋 Changelog</a> •
  <a href="docs/roadmap.md">🗺️ Roadmap</a> •
  <a href="#-sponsor--cloud-partners">💖 Sponsor</a>
</p>

---

## 💡 Why AiPBX?

**AiPBX** is a self-hosted enterprise phone system built on **native Asterisk 22** with built-in AI voice agents, call center, WebRTC, and unified communications — MIT licensed, with zero per-seat fees:

- **Native Asterisk 22 + PJSIP** — extensions, trunks, IVR, time conditions, ring groups, conferences, BLF, parking, T.38/G.711 fax, and automated installers for open-source [AiPBX-open-opus](https://github.com/mahirgul/AiPBX-open-opus) and [AiPBX-g729](https://github.com/mahirgul/AiPBX-g729) codec modules.
- **Built-in AI** — Cascade (Deepgram streaming STT → LLM → TTS) and Realtime voice agents (ARI/AudioSocket, including European Portuguese `pt-PT`), appointment booking with clash checks, Knowledge Base RAG, local CPU TTS (EMA, Piper, Kokoro), voicemail summaries, call scoring, and a natural-language Dialplan Assistant.
- **Call Center & Reports** — live queues, customizable 4-column KPI & masonry layouts with toggleable short card titles (`/dashboard`, `/cc-agent`, `/cc-board`), breaks, callbacks, listen/whisper/barge, call journey timelines, and PDF/XLSX exports.
- **Unified Communications** — in-browser WebRTC softphone (with optional always-on header keypad, attended transfer consultation & searchable target picker), per-user Theme/Layout & profile photo upload in `/my-phone`, SFU video meetings with guest links, always-on Go WebSocket chat with group voice/video calls and message deletion (`#15`), live Contacts & internal/external Favorites, website call widget + WordPress plugin (`#14`), browser extension ([AiPBX-browser](https://github.com/mahirgul/AiPBX-browser)), and native Android & iOS apps.
- **Single-Port Multiplexing** — Nginx ALPN/SNI on port `443` (or a custom HTTPS port) serves HTTPS, WebRTC (`WSS`), `TURNS`, and `SIP-TLS` cleanly behind strict firewalls, with Nginx `preread_buffer_size 32k;` supporting hybrid post-quantum key shares.
- **Enterprise Auth & Integrations** — Google, Microsoft Entra ID, OIDC, SAML 2.0, LDAP, REST API v1 (OpenAPI 3.1), signed webhooks (with edit UI and CDR DID fields), Odoo, ERPNext/Frappe, and community plugins including **CardDAV** (`carddav-sync`), **Exchange On-Premises EWS** (`exchange-ews-sync`), and **WSS Voice Bridge** (`wss-voice-bridge`).

---

## 🚀 Quick Start

> 🖥️ **Live Demo:** [aipbx.bid/demo](https://aipbx.bid/demo/) (English, Türkçe, Deutsch — nothing to install).

```bash
# 1. Standard install on Ubuntu Server 26.04 LTS+ (x86_64 or arm64)
curl -fsSL https://aipbx.bid/i | sudo bash

# Optional hardened install (keeps SIP 5060/5061 closed and hides credentials from stdout)
curl -fsSL https://aipbx.bid/i | sudo bash -s -- --secure

# 2. View generated admin credentials (root:root 600)
sudo cat /root/aipbx-credentials.txt
```

Alternative direct GitHub script:

```bash
curl -fsSL https://raw.githubusercontent.com/mahirgul/AiPBX/main/install.sh | sudo bash
```

Requirements: **Ubuntu Server 26.04 LTS+** (64-bit `amd64`/`arm64`) · `2 GB RAM` · `10 GB disk` · `root` access.  
Developers: set `AIPBX_REF=main` to install from `main`, or `AIPBX_FQDN=pbx.example.com` for your domain. See [INSTALL.md](INSTALL.md) for ports, updates, and LXD containers.

### 🔄 Updating

```bash
sudo aipbx-update --check   # compare installed vs. latest release
sudo aipbx-update           # backup, migrate, update & auto-rollback on error
```

Updates can also be triggered from **System → System Update** in the portal.

### 📺 Video Guides

| Installation (EN / TR / DE) | Menu Tour (EN / TR / DE) |
|:---:|:---:|
| [![Install AiPBX (English)](https://img.youtube.com/vi/lH1-k_z5jFE/mqdefault.jpg)](https://www.youtube.com/watch?v=lH1-k_z5jFE) | [![AiPBX Menu Tour (English)](https://img.youtube.com/vi/xU0BYN6AKE4/mqdefault.jpg)](https://www.youtube.com/watch?v=xU0BYN6AKE4) |
| [English](https://www.youtube.com/watch?v=lH1-k_z5jFE) · [Türkçe](https://www.youtube.com/watch?v=eDHHHW6ZcvQ) · [Deutsch](https://www.youtube.com/watch?v=1QuOM6Rtcbg) | [English](https://www.youtube.com/watch?v=xU0BYN6AKE4) · [Türkçe](https://www.youtube.com/watch?v=Teol14NgXbY) · [Deutsch](https://www.youtube.com/watch?v=8whV_DY3ZqQ) |

---

## ✨ Features

- **PBX & Routing:** PJSIP multi-endpoint extensions (desk phone + browser + mobile), call barring, voicemail (`*97`/`*98`), boss–secretary groups, number normalization, external DB/HTTP IVR lookups, night dialing protection, and atomic config apply with rollback.
- **Desk Phone Provisioning:** Auto-discovery (`aipbx-phone-discovery`), zero-touch extension pool, and provisioning for Yealink, Fanvil, Grandstream, Snom, Gigaset, and Cisco (including SCCP-to-SIP & CallManager XML), phonebook/LDAP, and Yealink OpenVPN packages.
- **Diagnostics & Health:** Live `.pcap` SIP capture + interactive ladder diagrams (`aipbx-signaling`), `/sip-live` tail viewer with 100-row pagination and `5–120s` refresh intervals, one-click masked diagnostic bundle (`aipbx-diag`), RTCP call quality, 3-tab `/health` dashboard (Checks, Alarms, Daily Summary) with 29 automated checks (including post-quantum TLS `tls_pqc`, encrypted remote backups, and opt-in desk-phone registration checks), and failed-registration alarms.
- **Privacy & Compliance (`/privacy`):** Opt-in presets for KVKK, GDPR, HIPAA, PCI-DSS, FCC/CCPA; pre-call DTMF opt-in/opt-out, periodic recording beep, PII redaction, retention purge, SAR export / erasure, and Cloud AI lock. See [docs/privacy.md](docs/privacy.md).
- **Security & Optional PQC:** TOTP 2FA, WebAuthn Passkeys, SSO (Google, Microsoft, OIDC, SAML 2.0), RBAC, Fail2ban (following custom SIP ports), Let's Encrypt certificates, hardened `--secure` installer mode, dedicated least-privilege `aipbx_chat` MariaDB user, DNS-pinned outbound HTTP (`CURLOPT_RESOLVE`), coturn peer restrictions/quotas with DDNS NAT sync, configurable Post-Quantum Cryptography (`X25519MLKEM768` hybrid TLS, PQ `age` offsite backups, WireGuard PSK rotation, per-transport `tlsv1_3` SIP-TLS), containerless per-plugin `systemd` + Unix-socket isolation, `SecretBox` encryption at rest, systemd Apache sandboxing, and `aipbx-priv` least-privilege helper. See [docs/post-quantum-cryptography.md](docs/post-quantum-cryptography.md) and [docs/plugin-isolation.md](docs/plugin-isolation.md).
- **24 Languages:** Full portal parity across 24 languages (`8,218` keys), data-only per-plugin `lang/{en,tr,de}.json` localization across all 13 bundled plugins, and complete Turkish Asterisk prompt packs (`asterisk-core-sounds-tr`).

---

## 📱 Mobile Apps

<p align="center">
  <a href="https://apps.apple.com/app/aipbx/id6852439546" target="_blank" rel="noopener">
    <img src="https://img.shields.io/badge/Download_on_the-App_Store-000000?style=for-the-badge&logo=apple&logoColor=white" alt="Download on the App Store" height="40">
  </a>
  <a href="https://play.google.com/store/apps/details?id=com.mhrgl.AiPBX" target="_blank" rel="noopener">
    <img src="https://img.shields.io/badge/Get_it_on-Google_Play-01875F?style=for-the-badge&logo=googleplay&logoColor=white" alt="Get it on Google Play" height="40">
  </a>
</p>

- **Android** ([AiPBX-Android](https://github.com/mahirgul/AiPBX-Android) · [Google Play](https://play.google.com/store/apps/details?id=com.mhrgl.AiPBX)) — Kotlin, WebRTC, push wake-up, chat, directory, call history, DND/forwarding *(official store app free; source-available — rebranding/white-label requires a modest commercial license supporting AiPBX development)*.
- **iOS** ([AiPBX-ios](https://github.com/mahirgul/AiPBX-ios) · [App Store](https://apps.apple.com/app/aipbx/id6852439546)) — SwiftUI, CallKit, PushKit VoIP, in-process JavaScriptCore + native WebRTC, chat, directory *(official store app free; source-available — rebranding/white-label requires a modest commercial license supporting AiPBX development)*.

<p align="center">
  <img src="docs/img/app_dialer.jpg" width="17%" alt="Dialer">
  <img src="docs/img/app_chat.jpg" width="17%" alt="Chat">
  <img src="docs/img/app_contacts.jpg" width="17%" alt="Contacts">
  <img src="docs/img/app_history.jpg" width="17%" alt="History">
  <img src="docs/img/app_login.jpg" width="17%" alt="Setup">
</p>

---

## 🏗️ Architecture

![AiPBX architecture](docs/img/system-map.svg)

| Layer | Technology |
|-------|-----------|
| ☎️ **PBX** | Asterisk 22 (PJSIP, `res_fax`, `app_confbridge`, AMD, AMI, ODBC) |
| 🌐 **Web & API** | PHP 8 MVC portal, REST API v1 (OpenAPI 3.1), Webhooks |
| 🗄️ **Database** | MariaDB + Phinx migrations (`plg_*` isolated plugin tables) |
| 🛡️ **Edge** | Nginx stream on `443` / custom HTTPS port (ALPN/SNI + PROXY + PQC preread) → Apache, coturn, Asterisk SIP-TLS |
| 💬 **Chat & AI** | Go WebSocket (`aipbx-chat`), Python AI voice (`aipbx-ai`), HEPv3 capture (`aipbx-signaling`) |
| 🔌 **Plugins** | 13 official bundled plugins (in-process PHP or containerless `systemd` + Unix-socket sandbox) + signed [Community Catalog](https://github.com/mahirgul/aipbx-plugins) |

See [ARCHITECTURE.md](ARCHITECTURE.md) and [docs/README.md](docs/README.md) for full details.

---

## 🤝 Contributing & Quality

Contributions are welcome — see [CONTRIBUTING.md](CONTRIBUTING.md). AiPBX is built with specification-driven engineering backed by PHPStan (`0` errors), `2,500+` PHPUnit tests, Python/Go test suites (including TLS policy and plugin isolation verification), local LXD full-stack tests, and `web/bin/lint_lang.php` across all 24 languages.

---

## ⚖️ Disclaimer / Sorumluluk Reddi

> **Independent project:** Personal open-source project developed in spare time, unaffiliated with any employer. Provided **"AS IS"** under the [MIT License](LICENSE) without warranty. Call recording, AI transcription/LLM processing, automated dialing, emergency calling (`112`/`911`), and SIP trunk security/toll-fraud controls are the **sole responsibility of the system administrator**.

---

## 💖 Sponsor & Cloud Partners

If AiPBX helps you or your company, consider sponsoring development or deploying on UpCloud with **$250 free credit** (promo code: `affiliate-aipbx250`):

<p align="center">
  <a href="https://github.com/sponsors/mahirgul">
    <img src="https://img.shields.io/badge/Sponsor%20on%20GitHub-%E2%9D%A4-ea4aaa?style=for-the-badge&logo=githubsponsors&logoColor=white" alt="Sponsor on GitHub">
  </a>
  <a href="https://signup.upcloud.com/?promo=affiliate-aipbx250&amp;utm_source=aipbx&amp;utm_medium=affiliate&amp;utm_campaign=affiliate-aipbx250">
    <img src="https://img.shields.io/badge/UpCloud-%24250_Free_Credit-7B1FA2?style=for-the-badge&logo=upcloud&logoColor=white" alt="Claim $250 UpCloud Free Credit">
  </a>
</p>

---

## 👤 Author & License

**Mahir Gül** · [mhrgl.com](https://mhrgl.com) · [LinkedIn](https://www.linkedin.com/in/mhrgl/) · [@mahirgul](https://github.com/mahirgul) · Licensed under [MIT](LICENSE).
