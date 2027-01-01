# Security & Privacy Policy

## Supported Versions

Security updates are published as new releases on the `main` branch and can be applied on any installation via `sudo aipbx-update` or **System → System Update**.

| Version | Supported |
| ------- | --------- |
| [Latest stable release](https://github.com/mahirgul/AiPBX/releases/latest) | :white_check_mark: |
| Older releases | Upgrade via `sudo aipbx-update` |

---

## Reporting a Vulnerability

If you discover a security vulnerability in **AiPBX** (web portal, Asterisk dialplan generator, REST API v1, Go chat service, Python AI/signaling services, system helpers, or mobile applications):

1. **Please do not open a public GitHub issue** for unpatched vulnerabilities.
2. Report it privately via [GitHub Security Advisories](https://github.com/mahirgul/AiPBX/security/advisories/new) or contact the project lead directly via [mhrgl.com](https://mhrgl.com).
3. Include a clear description of the issue, affected component/file, and reproduction steps.

---

## Security Architecture Highlights

- **Zero Default Credentials:** `install.sh` generates cryptographically random secrets for MariaDB, AMI, TURN, JWT signing (`CHAT_JWT_SECRET`), and encryption (`settings.key`).
- **Least-Privilege Web Server Sandbox:** Apache runs as `www-data` inside an Ubuntu systemd sandbox (`ProtectSystem=full`, `InaccessiblePaths` hiding `/boot`, `/root`, `/etc/ssh`, `/etc/apt`, and `/etc/ai-pbx-migrator.env`) with `/etc` mounted read-only except explicit `ReadWritePaths` (`/etc/asterisk`, `/etc/postfix`, `/etc/fail2ban/jail.d`, `/etc/chrony/conf.d`, `/etc/nginx/aipbx-sip443`, `/etc/nginx/aipbx-stream.d`, `/etc/apache2/aipbx`) required for dialplan apply and `aipbx-priv`.
- **Single Argument-Validated Root Helper (`aipbx-priv`):** Privileged operations (firewalld, fail2ban, Postfix SASL, network services) go through `/usr/local/sbin/aipbx-priv` with strict regex validation — no arbitrary shell commands can be executed by the web portal.
- **RBAC Symmetric Circuit Breaker:** Security-critical modules (`advanced_config`, `roles`, `system_users`, `firewall`, `fail2ban`, `mail_settings`, `system_update`, `backup`, `high_availability`, `scheduled_tasks`, `certificates`, `privacy`, `plugins`, `api_keys`, `webhooks`, `connections`, `external_dbs`, `directory_sync`, `google_integration`, `phones`, `web_widgets`, `file_storage`, `ai_local`, `ai_cloud`, `builtin_ai_agent`, `ai_voicemail`, `ai_call_analysis`, `ai_knowledge`, `health`, `call_quality`, `custom_dialplan`, `custom_configs`, `troubleshooting`, `call_modifiers`, `parking`, `paging`, `voicemail_blast`) are hard-locked to the `admin` role in [`web/auth.php`](web/auth.php), regardless of database permission rows.
- **Scoped REST API v1 & SSRF-Protected Webhooks:** `/api/v1/*` tokens (`apbx_...`) store only SHA-256 hashes, enforce per-token scopes, CIDR allowlists, and rate limits, and redact secret columns (`sip_password`, `auth_password`, `voicemail_pin`). Outbound webhooks verify public IP resolution and pin DNS via `CURLOPT_RESOLVE`.
- **Optional Post-Quantum Cryptography & Configurable TLS:** Hybrid ML-KEM key exchange (`web_tls_policy`: `hybrid` [default `X25519MLKEM768`], `strict_tls13`, `classical`), configurable Coturn TURNS policy (`turns_tls_policy`), per-transport optional `tlsv1_3` SIP-TLS (`pbx_transports.tls_method`), PQ `ML-KEM-768 + X25519` `age` remote backup encryption (`age >= 1.3.0`), WireGuard 256-bit `PresharedKey` live rotation, and OpenVPN `tls-crypt` — verified via live handshake probes on `/certificates` and the daily `tls_pqc` health check ([Post-Quantum Cryptography](docs/post-quantum-cryptography.md)).
- **Containerless Per-Plugin Isolation & Safe Mode:** Opt-in per-plugin `systemd` service sandboxing (`DynamicUser=yes`, `ProtectSystem=strict`, `NoNewPrivileges=yes`, `PrivateNetwork=yes` by default, `LoadCredential=api_token`, `InaccessiblePaths`, zero plugin TCP/TLS listeners) communicating strictly over `/run/aipbx-plugins/<slug>/plugin.sock` (`0660 www-data:www-data`). Note that optional PHP UI/adapter files (`admin/*`, `user/*`, `public/handler.php`, `events/handler.php`, `sync/Sync.php`, `worker/tick.php`) still execute in-process as `www-data` when present in a plugin archive. Any plugin accumulating 5 consecutive runtime failures triggers Safe Mode, automatically disabling both its `sys_plugins` entry and its systemd unit ([Plugin Isolation](docs/plugin-isolation.md)).

---

## Optional Global Privacy & Telecom Compliance (`/privacy`)

Under **Security → GDPR & Data Privacy** (shown as **KVKK ve Veri Gizliliği** when the interface is in Turkish), administrators can optionally enable or disable individual privacy controls (all **Off by default**):

- **Jurisdiction Presets:** `Off / Custom`, `KVKK (TR — 6698)`, `EU / UK GDPR (2016/679)`, `US CCPA / Two-Party Consent & FCC`, `HIPAA (Healthcare PHI)`, `PCI-DSS v4.0 (Call Center)`, and `LGPD / PIPEDA / POPIA / PDPA`.
- **Pre-Call Disclosure & Consent (`[sub-privacy-consent]`):** Announcement-only, Opt-Out (`Press 9 for unrecorded call`), or Opt-In (`Press 1 to allow recording`), plus optional FCC periodic recording beep (`MixMonitor B(15)`).
- **Automated Data Retention Purge (`privacy_purge.php`):** Configurable retention windows for audio recordings, voicemails/AI transcripts, faxes, chat messages, and CDR PII anonymization (`REDACTED`).
- **Subject Access Request (SAR) & Right to Erasure:** One-click JSON data export or permanent erasure/anonymization with an immutable `PRIVACY_ERASURE` audit record.
- **Cross-Border Cloud AI Lock:** Blocks the built-in agent's cloud speech recognition, language model, cloud voice and Realtime connection. Local text-to-speech features remain available. Save and apply the change so new calls to an unavailable agent use its configured fallback destination. See [AI privacy controls](docs/privacy.md#5-live-agiai-pii-redaction--cross-border-cloud-ai-lock).
