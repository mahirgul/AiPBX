# AiPBX — Changelog

Each release is published with `scripts/release.sh X.Y.Z`: the section below becomes
the git tag message and the GitHub Release notes, and installations show it as
"What's new" on the **System Update** page. To update an installation:
`sudo aipbx-update` (or portal → System → System Update).

---

> ℹ️ Releases prior to version 1.70.0 are preserved in git release tags and release history.

---

## 1.87.0

> 🌍 **Thank you to our community & contributors:** A huge release spanning **107 commits**, built alongside real-world hardware tests, security disclosures, plugin contributions, and bug reports from **@gao385573958**, **@phb911**, **@soymgomez**, **@etaboada**, **@topluses**, **@mr3at**, **@hackywacky2**, **@jperla**, **@quietvw**, and **[@warren3210](https://github.com/warren3210)**!

### Added

- **Stateless AiPBX Push Relay & Server-Side APNs Badges.** Added built-in stateless **AiPBX Push Relay** (`push.aipbx.bid`) support for zero-config iOS APNs & Android FCM push notifications (enabled by default on fresh installs), server-side unread badge computation (`aps.badge`), deep-linked external inbox push routing, device deduplication on reinstall, expired registration pruning, and one-click device removal.
- **Local Speech-to-Text (`TinyASR`) & Local AI Split.** Integrated on-premise local speech-to-text via the isolated GPL-3.0 `AiPBX-tinyasr` worker, renamed **Local TTS** to **Local AI**, and split TTS voices and STT/detector models into dedicated tabs.
- **Ubuntu 26.04 Ed25519-Signed Asterisk PLC Helper & Codec Recovery.** Integrated `aipbx-asterisk-plc` (installing Ed25519-signed `AiPBX-asterisk` `.deb` packages fixing Ubuntu 26.04's stock `2016_opus_plc.patch` bug), updated pinned `AiPBX-open-opus` and `AiPBX-g729` (`v2.0.3`) installers with stock `asterisk-dev` header compatibility (`ubuntu0~aipbx*`), and preserved `root:asterisk 0640` permissions on `cli_permissions.conf` across upgrades.
- **Qwen TTS Voices & Remote Voice Discovery (#330).** Merged community PR #330 adding Qwen DashScope TTS synthesis, remote voice list probing, and realtime voice handling with hardened JSON/frame/header validation.
- **Plugin SDK Expansion (Visual IVR, AI Providers, Operator & Chat).** Added first-class `destination` dialplan hooks (powering the new **Visual IVR Designer** community plugin), declarative zero-code `hooks.ai_provider` plugins (moving OpenAI-compatible routers like OpenRouter, NVIDIA, Mistral, Cohere, TrustedRouter, MartLLM, and AI API into community plugins), `pbx` sidebar grouping and `group_setting` overrides (#312), `PluginChat::notice` (`chat.notice` scope, #305), plugin-agnostic external mobile inbox API (`user/mobile_inbox.php`), chat message actions (#282), operator summary cards (#283) and call actions (#288), conditional settings (`show_when`, #281), and JSON CSRF admin actions.
- **Desk-Phone Provisioning (DECT Multi-Account, Cisco MPP & SPA500, LDAP).** Added multi-account provisioning for DECT base stations (tested on Yealink W70B/W90) and SIP phones (#324), full Cisco Multiplatform (MPP / 3PCC, #280) and Cisco SPA500 provisioning with DHCP bootstrap, locales, wallpapers (#289, #292, #307), per-phone extra settings & Display-always-on (#293), and AiPBX LDAP phonebook provisioning for Cisco & Yealink (#297).
- **Call Center, Queues, Holidays & Extension CSV Import/Export.** Added agent shift tracking and break-vs-working-time reporting (#301), direct-call blocking on break reasons & pause summaries (#300), configurable queue SLA thresholds, Music-on-Hold track manager, checkbox audio picker & queue timeout announcements (#319–#323, #326), Holiday Calendar make-up workday overrides in ICS import and Time Conditions (#327), and full Extension CSV export & validated import (#310).
- **WebPhone, Chat Audio & Release Channels.** Added quick-dial device selection (web phone, desk phone, or mobile app, #298), separate voice/video buttons in the header keypad drawer, address book caller/callee name display on outbound calls & quick dial (#294, #299), inline audio player for voice notes in portal chat, `ffmpeg` installation for outbound voice-note transcoding, opt-in **Nightly (`next`)** release channel across updater, portal, and `catalog-next`, plus optional Reboot Server & scheduled auto-reboot controls.

### Security

- **Dial Permission, Outbound Group, Fax Role & Admin Extension RBAC Hardening.** Gated `permission_group_id` assignment behind `dial_permissions` edit access (preserving existing groups for unprivileged editors and applying a new administrator-configurable default group on `/dial-permissions`, enforced across extensions, CSV import, and fax units); gated `outbound_group` behind `outbound_routes` edit access; restricted custom fax login role assignment and admin extension mutation/toggling/deletion to administrators; masked plaintext `sip_password` and `voicemail_pin` for read-only viewers and protected admin rows. *(Responsibly reported by [@warren3210](https://github.com/warren3210).)*
- **Comprehensive Platform Security Fixes.** Hardened portal CSP (`connect-src 'self'`), FastAGI peer verification (Asterisk-only), chat LDAP bind scoping, Go chat toolchain rebuild, per-phone URL MAC-lookup lockdown, non-canonical IPv4 (`0x7f000001` / octal) SSRF blocking across `OutboundUrlGuard` and `pbx-mcp` OAuth DNS pinning, catalog channel/expiry & self-update scope enforcement, fax page session-before-POST checks, video meeting host-PIN / management isolation, day/night feature-code role gating, root cron & untrusted backup symlink defenses, sign-in rate-limit key isolation, web-vs-mobile chat token separation, directory-sync source ownership isolation, voicemail directory permissions, `mpdf 8.4.0`, and Gitleaks CI secret scanning.

### Changed

- **Portal UI Consolidation & Architecture Refactor (Phases 1–3).** Consolidated tabbed views across Fax (unified Inbox/Sent/Send and Fax Settings Units/Cover/Email/Device with per-unit cover templates), Break Reports & Reasons, Call Center Reports & Logs, API/Webhooks/Connections, and Dynamic Routing under PBX; eliminated tab-switching FOUC flicker, shortened plugin menu badges to color-coded items, removed dead CSS/JS and unused i18n keys with 100% parity across all 24 languages, and refactored backend/AI/engine/chat helpers onto lower-triangular Axiomatic layers with atomic `fsutil` fsync.

### Fixed

- **WebPhone, CDR, Call Center, DND & Operations (#285–#333).** Fixed first-click WebRTC softphone "phantom ring" by unlocking audio silently (#332); added `last_error` migration and non-blocking `deferAfterError()` backoff for unwritable local CDR spool files (#333); fixed 64-byte Asterisk CLI permission truncation breaking agent `queue add member` (#328); evaluated DND live via `Custom:DND<ext>` without triggering pending-sync (#329); aligned `AsteriskAclService` expiry with the database clock; fixed Fax preview rendering, `nginx` `/run/aipbx-sip443` boot ordering (#286), disabled `ai-tts` gating (#285), Trunk transport port labels (#309), custom plugin `.install-<slug>.lock` permissions (#311), static queue member pause cleanup (#313), `GrandstreamSettingsTest` `tzdata 2026f` UTC compatibility (#331), Cisco SPA HTTP dictionary fetch (#291), hover-tooltip detection (#290), and `[cc-device]` mobile push gating.

*Companion releases shipping alongside `v1.87.0`: `AiPBX-plugins` (31 community plugins including **Visual IVR Designer**, **Helpdesk Bridge**, **Google Workspace**, **Call Mail Notification**, 7 declarative Cloud AI providers, Element-style inbox composer & normalized WhatsApp/Telegram/Messenger voice notes), `AiPBX-ios v1.87.0` (live on the Apple App Store), `AiPBX-Android v1.87.0`, `AiPBX-push-relay`, `AiPBX-tinyasr`, and `AiPBX-Odoo`.*

---

## 1.86.0

> 🌍 **A heartfelt thank you to our global community:** This has been one of the most productive weeks in AiPBX's history thanks to extraordinary international collaboration — **26 merged community pull requests**, real-world production testing across Europe and Asia, deep SIP/Asterisk/Exchange diagnostics, and upstream Ubuntu Launchpad bug reports. Thank you to **@soymgomez**, **@gao385573958**, **@phb911**, and **@kbekus** for helping make AiPBX stronger for everyone!

### Added

- **Tailscale VPN client & High Availability node checks (#256).** Added built-in Tailscale tailnet client integration keeping logs and updates local, HA warning when a node lacks the Tailscale package, and hardened install/cleanup plus trunk and self-IP guards.
- **Major desk-phone provisioning expansion (#258, #259, #260, #265, #266).** Added **26 Grandstream models** with expansion-module key writing and per-model account/language/time templates, **NEC DT900 series** (DT920/DT930) provisioning, **Yealink T21P** & older firmware names with automatic Daylight Saving Time configuration, and custom default/per-region SIP transport selection.
- **PBX call-flow controls & announcements (#238, #239, #240, #241, #242).** Added day-of-month and month rules to Time Groups (#238), configurable post-announcement destinations on Sounds (#239), agent-answer whisper announcements via member `Dial()` (#240, #241), and Ring Group member-state filtering (`every member`, `not on a call`, `idle`, #242).
- **AI voice, Qwen DashScope, OpenAI-compatible TTS & local models (#253, #254, #255, #268, #271, #272, #276).** Added **Qwen Speech-to-Text** via DashScope native ASR API (#268, #272) and Qwen Realtime `pcm16` + workspace MaaS domain support (#253–#255), **OpenAI-compatible TTS** (`openai_compat`) in portal TTS Studio & AI Apps (#276), **Chinese pinyin Piper voices** via `pypinyin` (#271), **tiny-voca-de v0.2.0** German local ONNX TTS, 10 ms barge-in fade-out, LLM prompt caching split, and MCP Tool Use Examples.
- **Enterprise SSO profile photo & extension sync (#233).** Added first-sign-in extension assignment from OIDC IdP claims (with nested claim path & concurrency guards) and automatic user profile photo sync from OIDC claims and SAML attributes.
- **Call Events & Ubuntu 26.04 Asterisk PLC advisory (#243, #244, #246, #277).** Added routed DID/number reporting and `agent_name` to call events, UDPTL port validation in the firewall matrix, and an automatic `HealthChecks` advisory + documentation (`docs/extensions.md`, `docs/recordings.md`) for Ubuntu 26.04's stock `asterisk` `2016_opus_plc.patch` bug (Debian `#1151451`, Ubuntu `LP#2053070` / `LP#2193661`).

### Security

- **12-phase full-stack security & architecture audit (`Phases 1–12`).** Completed a comprehensive end-to-end audit across OS privilege boundaries & installer (`aipbx-priv`, `aipbx-ha`, `aipbx-vpn`, `aipbx-restore`), MariaDB database isolation & 10 `SQL SECURITY INVOKER` views (`Phase2SchemaHardening`), portal auth/RBAC/MFA/SSO (`Phase3AuthSecurityHardening`), Asterisk 22/PJSIP/AGI/AMI/HEP & codec installers, phone provisioning, PBX routing/CC/CDR/fax/backup, REST API v1/webhooks, Go chat/S3/LDAP, local & cloud AI runtime (`Phase9AiJobBackoff`), plugin isolation/schema validator/`pbx-mcp`, zero-baseline PHPStan, and `DocsService` SVG sandbox isolation.

### Changed

- **PBX Settings, Reverse Proxy matrix & localized built-in labels (#237, #262, #263).** Consolidated **PBX Settings** and **Transports** under the PBX menu with a single-writer summary (#237), replaced the static Reverse Proxy firewall script generator with a live dynamic port/NAT matrix (#263), localized built-in feature code titles and pause reason names across all 24 languages without overwriting custom labels (#262), and added a clear personal-theme override notice with one-click reset on **Brand Settings → Theme & Layout**.
- **Codec delivery & G.729 v2.0.1 / Open-Source Opus hardening.** Pinned hardened `AiPBX-g729` (steady-tone & ABI upgrade/recovery) and `AiPBX-open-opus` installers with post-`apt` reconciliation and CLI-based Asterisk detection.

### Fixed

- **Live-LXD & production fixes.** Fixed `/chat/ws` browser WebSocket `CheckOrigin` rejections by proxying via `mod_proxy_http` (`upgrade=websocket`) with `X-Forwarded-Proto "https"` and local interface IP origin support; allowed Gravatar origins in Apache CSP (`img-src`) with `referrerpolicy="no-referrer"`; fixed `aipbx-cert` mode shadowing (`0750`), `aipbx-restore` stock Asterisk comment false-positives & MariaDB 11.8 CLI flags (`--database=` vs positional `--binary-mode --one-database`), CLI `seed_examples.php` missing `formatPhoneModes()`, and standalone `/meet/{token}` lobby `h()` crash.
- **Community-reported bugs & operations (#230–#232, #234–#236, #245, #247–#249, #261, #264, #267, #269, #270, #274).** Fixed `firewall-cmd` / `fail2ban-client` overview speed (#230, #231), inbound routes API `sort_order` (#232), status prompts & Spanish no-answer (#234), SIP Traffic Calls `INVITE` filtering (#235), dynamic NAT SIP port advice (#236), inbound trunk own-user DID routing (#245), installer `umask 022` (#247), webhook worker plugin reload (#248), orphan fax number cleanup (#249), Break Reasons HTTP 503 (`PBXHelper`, #261), softphone call control persistence during menu navigation (#264), NEC DT820/DT830 reboot loop, manual recording transcription language/retry/error link (#267), non-espeak Piper voice filtering (#269), `/ai-local` stale SPA poll timer (#270), and `TrunkService::parseSipHeaders()` character handling (#274).

*Community contributors thanked in this release: @soymgomez, @gao385573958, @phb911, and @kbekus — with companion community plugin updates (`exchange-ews-sync` v0.1.2 for Exchange 2013/2016/2019/SE & 20-plugin hardening) shipping alongside in `AiPBX-plugins`.*

---

## 1.85.0

### Added

- **Open-source Opus transcoder (`AiPBX-open-opus`).** Integrated `aipbx-codec-opus` into the installer and Asterisk setup to build and load the patched GPL-2.0 `codec_opus_open_source.so` (fixing Asterisk 18/20/22 `opus_attr` ABI mismatch, negative `opus_samples()`, zero `OPUS_GET_LAST_PACKET_DURATION`, and PLC/overflow guards). Wired SIP desk phones default to `g722,alaw,ulaw,g729` while WebRTC/mobile calls transcode cleanly with Opus.
- **Isolated plugin WebSocket proxy (`public_ws`) & per-plugin i18n.** Added `public_ws` reverse-proxy support in Apache/PluginManager for isolated systemd plugins (powering the new universal **WSS Voice Bridge** plugin for ESP32/Raspberry Pi/IoT voice clients over TLS 443) and a data-only `lang/<code>.json` localization system (`en`, `tr`, `de`) across all 14 bundled plugins.
- **CMS 16-slot theme shell, customizable masonry dashboards & profile avatars.** Added a 16-slot theme architecture with `theme.json` export/import, drag-and-drop customizable masonry layouts with optional short card titles on Dashboard, CC Board, and CC Agent, external favorites, and user profile photo upload/removal on **My Phone → Appearance**.
- **Tabbed UI overhaul across portal & community plugins.** Converted `/health`, `/help`, `/call-quality`, `/registrations`, `/file-storage`, `/reverse-proxy`, `/web-widgets`, `/audit-log`, and `/sign-in-settings` into unified `uiTabs()` tabbed layouts; upgraded `/plugins/<slug>` (`detail.php`) to embed `#pluginIsolationCard` into an **Isolation & Sandbox** tab and support `$pluginHideSettingsTab` for custom modal-based plugin workflows (such as the redesigned SMS **Add Provider** modal).
- **Per-user auto-answer, MCP call control, web widget office hours, diagnostic snapshots & GitHub Wiki sync.** Added per-user audio/video auto-answer with optional caller allowlist (#205), MCP call-control tools, Web Widget office-hours scheduling, Voice AI appointments, one-click retrospective diagnostic snapshots on `/problem-recording`, automated `docs/` → GitHub Wiki sync, and European Portuguese (`pt-PT`) AI STT/TTS support.
- **Installer `--secure` mode & release trust verification.** Added `--secure` installer mode keeping direct SIP 5060/5061 closed and bootstrap passwords out of stdout (#217, #218), opt-in SSH-signed release tag verification via `/etc/aipbx-release-signers` (#222), and SIP/TLS + SIP WebSocket diagnostic probe scripts (#206, #207).

### Security

- **Dedicated MariaDB runtime account for `aipbx-chat` & DNS pinning.** Isolated the Go chat service onto its own least-privilege `aipbx_chat` database user + `v_chat_settings` view (#225), pinned validated DNS via `CURLOPT_RESOLVE` for AI model discovery (#220), restricted `coturn` relay peers with DDNS resolution and `network-online.target` boot ordering (#221), hardened chat image MIME/extension checks (#223), and upgraded `setasign/fpdi` (`v2.6.8 → v2.6.11`, #216) and `cakephp/database` (`5.4.1 → 5.4.5`, GHSA-wx26-qj9p-3x29).

### Changed

- **Unified typography scaling, dark theme polish & UI consistency.** Migrated 340+ hardcoded CSS pixel font sizes to root `rem` so the user-badge font-size switcher scales globally across the portal; fixed dark-mode contrast, `<select>` options, active mail-template link visibility, sidebar edge toggle accent, brand subtitle tooltip, and SPA menu group persistence.
- **SIP Live capture & WebPhone UX.** Upgraded `/sip-live` to load tail packets with 100-row pagination and 5/10/20/60/120s auto-refresh intervals; polished WebPhone quick-dial autocomplete keyboard navigation, Windows default/communications audio device handling, mid-call mic switching, and optional always-visible header keypad.
- **24-language i18n cleanup & docs/diagrams refresh.** Removed 185 verified unused language keys (`4,440` dead entries) and obsolete "moved" page notices with 100.0% parity (`8,151/8,151`) across all 24 locales, refined Simplified Chinese (`zh`) telephony/SIP labels (#210), and refreshed `README.md`, 18 `docs/*.md` guides, and 6 architecture SVG diagrams.

### Fixed

- **Webhooks, CJK PDFs, exports, SSO & CI stability.** Included `did` in CDR webhook events (#226) and added webhook edit support (#227); fixed CJK PDF font rendering, SPA session-timeout redirects, localized durations/number separators (#208, #211, #212, #213), Advanced Config modal close (#215), `SsoOnlyService` CLI session regeneration guard, and browser password-manager autofill on sidebar search/quick-dial.

*Community contributors thanked in this release: @etaboada, @mattmattox, @gao385573958, and @shido6.*

---

## 1.84.0

### Security

- **Comprehensive STRIDE-A security hardening (`FIND-01`–`FIND-42`).** Hardened privilege-helper command/path validation (`aipbx-priv`, `aipbx-priv.d/*`, `aipbx-ha`, `aipbx-vpn`), nginx/WebSocket origin & header protections, 2FA/passkey/session/export-view isolation (`20261210100000_harden_two_factor_and_export_views.php`), Go chat & signaling authentication/rate-limiting, plugin sandbox/SSRF guards, and mobile/browser client transport & token storage across all five repositories.

### Fixed

- **Zero Asterisk `.invalid` DNS errors on WebRTC clients.** Added deterministic RFC 5737 `contact_uri` (`sip:<ext>@192.0.2.1;transport=ws`) across WebPhone, Meeting Room, Web Widget, Android, and iOS JsSIP clients, eliminating recurring `netsock2.c: getaddrinfo("*.invalid")` errors in `messages.log` (verified live with `DELTA=0` across 20 WebPhone call/transfer scenarios).
- **Sidebar toggle chevron state on SPA navigation.** Fixed `closeMobileSidebar()` in `nav.js` so desktop SPA route transitions preserve the real sidebar collapse state instead of flipping the toggle chevron.

### Changed

- **Portal UX simplification & consistency.**
  - Unified `/push-settings` FCM setup to a single JSON upload action that auto-extracts project/service fields.
  - Widened desktop edit modals (`min(860px, 92vw)` on `>= 992px`) with multi-column form grids (starting with `/system-users`).
  - Moved Live Diagnostics from `/asterisk-settings` to `/asterisk-logs` and PJSIP ACL / Protected Safelist to `/fail2ban?tab=pjsip_acl` without losing existing threshold settings.
  - Converted `/backup`, `/system-update`, and `/certificates` to tabbed layouts (`uiTabs()`) and aligned the footer license pill with the GitHub pill.
  - Upgraded QR codes (`QrCodeRenderer`) for QR Login, 2FA, and VPN to high-ECC (`H`) branded rounded styling with the AiPBX center mark.
- **First-wave monolith modularization & shared mobile SIP core.** Extracted `aipbx-priv.d/{update,ai}.sh`, `aipbx_ha_lib/validators.py`, `aipbx_vpn_lib/profiles.py`, `PluginServiceBridge`/`PluginKeyValueStore`/`PluginCatalogClient`, `header_phone_{transfer,devices,video}.js`, `chat_groups.js`, and Android `DialerChatGroupDialogs`/`DialerAgentPanel`; unified Android and iOS onto a byte-for-byte identical `aipbx-sip-core.js`.
- **Automated pre-release & populated upgrade-path gates.** Added `scripts/pre_release_check.sh`, `scripts/test_upgrade_path.sh` (verifying all 188 Phinx migrations on a populated legacy database), `AiPBX-plugins/scripts/tests/plugin-upgrade-paths.php` (including Auto Dialer 1.3.6 → 1.4.1 schema migration with live rows), `docs/RELEASE_CHECKLIST.md`, and `docs/code-simplification.md`.

---

## 1.83.0

### Added

- **Active/Standby High Availability (`aipbx-ha`, #203).** Added `/usr/local/sbin/aipbx-ha`, `/usr/local/sbin/aipbx-priv.d/ha.sh`, `/high-availability` (`HighAvailabilityController` / `HighAvailabilityService`, `/api/high_availability.php`), and the `high_availability` health check supporting zero-CLI 100% web pairing (`ensure-key`, `scan-host`, bidirectional Ed25519 keys, 1-click Keepalived install), configurable automatic failover (`aipbx-ha-watchdog.service`, default 20 s) and continuous-recovery automatic failback with reverse replication (`PROMOTE_V1`, default 60 s, optional idle-call & quorum checks), `aipbx-ha-boot-guard.service` split-brain prevention, deterministic standby fencing, and optional Keepalived VRRP Virtual IP (`nopreempt`).
- **Directory User Lifecycle Sync (`/directory-sync`).** Added Microsoft Entra ID Graph and LDAP/Active Directory synchronization (`DirectorySyncService`, `DirectorySyncController`, `web/bin/directory_sync.php`, `20261209100000_create_directory_sync_tables.php`) with group-to-role mapping, optional extension syncing, dry-run preview approval, and safe soft-deactivation.
- **Managed SFTP Archive & MSSQL External DB Isolation.** Added `SftpArchiveDriver` with pinned `known_hosts`, atomic `rclone` transfers, remote byte-size verification, and scheme-aware `sftp:` routing in `BucketFiles` for recordings, faxes, and aged voicemail; added `mssql` (`pdo_dblib` / FreeTDS `pdo_odbc`, `LOCK_TIMEOUT`, `Encrypt=Yes`) in `ExternalDbService` alongside per-source `extdb_<id>` phonebook sync isolation.
- **Scheduled Tasks Isolated Data Access.** Added read-only SQL views (`v_export_cdrs`, `v_export_queue_logs`, `v_export_extensions`, `v_export_faxes`, `v_export_voicemail`, `20261209101000_create_scheduled_task_export_views.php`), ephemeral per-run MariaDB credentials, and scoped loopback REST API tokens for sandboxed scheduled tasks (`ScheduledTaskRunner`, `ScheduledTaskService`).
- **PBX Operations & Failed-Registration PJSIP ACL.** Added **Paging & Intercom** (`/paging`, `*54`), **Voicemail Blast** (`/voicemail-blast`), **Day/Night manual override & BLF hints** (`TC<id>`, `*28<id>` via `LampService`), **Wake-Up Call** self-service (`*88` + interactive answer snooze via `web/bin/wakeup_dialplan.php`), encrypted **Outbound Route PIN codes** (`Authenticate()`), and Asterisk `res_pjsip_acl` automatic/manual IP blocking (`AsteriskAclService`, `SyncPjsipAcl`, `20261209102000_add_pbx_operations_features.php`).
- **One-Click Batch Community Plugin Updates.** Added `PluginManager::updateAllFromCatalog()` and an **Update All** action on `/plugins` (`PluginsController`) sharing locked, `requires_aipbx`-checked catalog batch updates with `updateInstalledCatalogPluginsCli()`.

### Changed

- **24-language complete portal translation parity.** Translated all 24 portal languages (`8,166 / 8,166` strings, `100%`) across HA auto-failover/failback, directory sync, SFTP archive, PBX operations, and batch plugin updates.
- **Portal UI Kit consolidation & smoke ratchets.** Migrated remaining modal footers to `uiModalFooter()`, converted `data_source_help.php` to `uiTableOpen()`, removed residual inline styles in `ui_helpers.php` and `security/index.php`, deduplicated page scripts onto global `escapeHtml()`, made `footer_notify.js` DOM-safe, and enforced `smoke.php` layout/theme/UI ratchets (`0`/`0c`/`0h`/`0k`/`0l`).

---

## 1.82.39

### Added

- **Opt-in scheduled automatic updates (#190).** Added `/usr/local/sbin/aipbx-auto-update`, `/usr/local/sbin/aipbx-system-state` policy/due/state actions, `/var/www/html/bin/plugin_catalog_update.php`, shared `/run/aipbx-update.lock` / `/run/aipbx-auto-update.lock` locking in `aipbx-priv` and `aipbx-log-init`, cron trigger in `/etc/cron.d/aipbx`, and the **Scheduled Automatic Updates** card on **System → System Update** (disabled by default) supporting OS packages (`apt`), AiPBX releases, and signed community catalog plugins with active-call skip/wait deferral and reboot-required detection.
- **Kernel-level private-IP egress restriction (`outbound_public`) & isolated Microsoft Teams plugin.** Added `service.network: "outbound_public"` to `aipbx-plugin-unit`, `check_plugins.py`, `PluginManager`, and `/plugins/<slug>` (blocking RFC1918, loopback, link-local, CGNAT, and ULA destinations while allowing `/etc/resolv.conf` DNS resolvers), and migrated the bundled `ms-teams` plugin (`1.3.0`) to an isolated `DynamicUser` Unix-socket service (`plugins/ms-teams/service/runner.php`).
- **One-click Firebase JSON import on System → Push Notifications.** Added `PushSettingsService::parseGoogleServicesJson()` and auto-detecting JSON file upload buttons on `/push-settings` for both Firebase Service Account JSON and Android `google-services.json` (preferring `com.mhrgl.AiPBX`, auto-filling `project_id`, `sender_id`, `app_id`, `api_key`, and `service_account`, and warning when Android FCM client credentials are incomplete).
- **High Availability & Standby deployment guide (#203).** Added `docs/high-availability.md` (registered in `DocsService` and `docs/README.md`) covering Hypervisor HA, Warm-Standby failover with `aipbx-backup` / `aipbx-restore`, standby service fencing, split-brain prevention, and the phased `aipbx-ha` roadmap.

### Changed

- **Complete 24-language portal translation parity (#186).** Brought all 24 portal languages (`7,669 / 7,669` keys, `100%`) into full parity including Simplified Chinese (`zh`) and all new scheduled-update, plugin-sandbox, and push-settings strings.

## 1.82.38

### Added

- **Optional Post-Quantum Cryptography (PQC) & TLS policy controls.** Added `PqcService`, `/usr/local/sbin/aipbx-tls-policy` (via `aipbx-priv tls-policy`), Apache TLS policy drop-in (`/etc/apache2/aipbx/tls-policy.conf`), and Nginx `stream` `preread_buffer_size 32k;` (`/etc/nginx/aipbx-stream.d/10-tls-preread.conf`) supporting `hybrid` (`X25519MLKEM768`, backwards-compatible with TLS 1.2/1.3), `strict_tls13`, and `classical` modes from **Security → Certificates** with live local handshake probing and daily `tls_pqc` health checks.
- **Capability-gated TURNS & optional per-transport SIP-TLS.** Preserves `no-tlsv1`/`no-tlsv1_1` without emitting legacy `ec-curve-name` in `/etc/turnserver.conf` (gating `tls13_only` cleanly when installed `coturn` caps at TLS 1.2), keeps `pjsip_tls_method` defaulting to `tlsv1_2` while bumping `transports_changed_at` on changes, and adds optional nullable `pbx_transports.tls_method` overrides for custom TLS transports.
- **Post-quantum backup recovery keys & WireGuard PSK controls.** Added runtime `age >= 1.3.0` `-pq` detection with X25519 fallback, dual `AGE-SECRET-KEY-1...` / `AGE-SECRET-KEY-PQ-1...` validation and `storage-keygen` generation on `/backup`, plus WireGuard `has_psk` / OpenVPN `tls_crypt` visibility and live `peer-rotate-psk` rotation on VPN pages.
- **Containerless per-plugin `systemd` & Unix-socket isolation.** Added `/usr/local/sbin/aipbx-plugin-unit`, `PluginSocketClient`, `plugin_service_runner.php`, `/api/plugin_service.php`, and optional `plugin.json` `"service"` manifest sandboxing (`DynamicUser=yes`, `ProtectSystem=strict`, `NoNewPrivileges=yes`, `InaccessiblePaths`, `LoadCredential=api_token`, `PrivateNetwork`/address filters, and `/run/aipbx-plugins/<slug>/plugin.sock`) with edge-only TLS termination and full backwards compatibility for existing PHP-hook plugins.
- **Documentation & showcase demo updates.** Added `docs/post-quantum-cryptography.md` and `docs/plugin-isolation.md` (registered in `DocsService` and `DOC_LINKS`), refreshed root and feature documentation for `v1.82.38`, and updated `scripts/showcase/` fixture seeding and static demo export helpers.

### Changed

- **CI workflow scoping.** Restricted `.github/workflows/install-test.yml` to `v*` release tags and `workflow_dispatch`, added `test_tls_policy.py` and `test_plugin_isolation.py` to `.github/workflows/web-ci.yml`, and updated `scripts/release.sh` to gate on `web-ci.yml`.

## 1.82.37

### Added

- **Always-on chat connection & `window.AiPBXChat` API (#199).** Added `chat_global.js` on all portal pages for chat-enabled extensions to maintain online presence outside `/chat`, keep unread counters synchronized across the sidebar (item, collapsed group, and Operations/Settings section toggle) and tab title, deliver toasts and desktop notifications, and expose a decoupled event/API bus (`window.AiPBXChat`) with newline-delimited WebSocket frame parsing, 401 token retry, and HTTP send/read fallbacks.
- **Operator panel mini chat & recent chats (#200).** Added a **Recent chats** list and inline colleague mini chat directly inside the Call Center Agent operator panel (`/cc-agent`) with unread dots, live presence updates, message deduplication, and in-place Call / Transfer / Consult actions across all 24 languages (`7,531 / 7,531`, 100%).

### Fixed

- **GitHub Actions `PR scope` workflow & Node 24 upgrade.** Configured a repository Actions policy allowing `pull_request_target` exclusively for `.github/workflows/pr-scope.yml` (resolving GitHub's Dec 2026 default public-repo `startup_failure`) and upgraded `actions/github-script` to `v9.0.0` (Node 24) in `pr-scope.yml` and `issue-thanks.yml`.

## 1.82.36

### Added

- **WebPhone attended transfer (`Consult`) (#192) & searchable target picker (#196).** Added consultation calls with automatic music-on-hold, 25 s ring timeout, automatic return to the caller on busy / no-answer / missing extensions, **Back to caller**, **Complete transfer** (`REFER` with `Replaces` + `Contact`), and a searchable extension/phonebook target modal (`/api/phonebook_search.php`, `phone_target_modal.php`) across all 24 languages (`7,522 / 7,522`, 100%).
- **Operator panel on `/cc-agent` (#195) & in-call controls on `/contacts` (#197).** Added a live search & favorite-presence operator panel for transferring, consulting, or calling colleagues directly from the Call Center Agent and Contacts views.

### Fixed

- **WebPhone Hold/Resume fast-click race (#191) & second-call busy handling (#193, #194).** Locked the Hold button until JsSIP's re-offer callback settles (with a 5 s safety timer) so fast clicks keep UI and SIP state synchronized, and refused incoming calls during an active call with `486 Busy Here` so the active call is preserved and busy forwarding rules run.
- **Extensions page live status after full reload (#198).** Added admin-only `/api/extensions_status.php` polling and `phone:registered` refresh in `extensions.js` so full page loads no longer leave the user's own WebPhone stuck on *Unreachable*.
- **Portal HTTPS port helper (#187) & shared System/OS update lock.** Fixed the `aipbx-priv.d/webport.sh` argument count check for custom HTTPS ports, enforced the shared `/run/aipbx-update.lock` across re-exec in `aipbx-update` and `aipbx-priv update apt-upgrade`, added `apt-upgrade` to `aipbx-log-init` with atomic status writes, and disabled the update button during OS upgrades.
- **Auto Dialer saved-query placeholders.** Allowed `:campaign` in saved read queries and `:attempts`, `:duration`, `:amd`, `:called_at`, `:campaign`, `:phone`, `:name` in saved write queries (`ExternalDbQueryService`), enabling Auto Dialer `1.4.1` migration & execution.

## 1.82.35

### Fixed

- **WebPhone blind transfer `Contact` header & `NOTIFY` sipfrag parsing (#189).** Added the session `Contact:` header to `session.refer()` in `header_phone.js` (so Asterisk `pjsip evsub` accepts `REFER` instead of returning `400 Missing Contact header`), trimmed `request.body` in `jssip.min.js` `ReferSubscriber.receiveNotify()` before parsing `Status_Line` (`\r\n` sipfrag bodies), and added a `failed` handler so `404` / failed `NOTIFY` responses surface cleanly while keeping the call.
- **Reverse proxy test & privilege isolation coverage.** Added `ReverseProxyTest::tearDown()` cleanup, portal HTTPS port privilege isolation tests, and spec notes (`docs/specs/003-reverse-proxy.md`).

## 1.82.34

### Added

- **Simplified Chinese (`zh` / 简体中文) portal language (#186).** Added full portal translation (`7,489 / 7,489` strings, `100%`) in `web/lang/zh.php` and registered `zh` in `UI_LANGUAGES` and `LANGUAGE_LABELS` (`web/config.php`).
- **Configurable portal HTTPS port & Reverse Proxy External Port support (#187).** Added `Portal HTTPS Port` (`aipbx-priv web-port` Nginx stream listener + firewall rule) while keeping `443` reserved for SIP-TLS/TURNS/ALPN, honored `proxy_external_port` in `ReverseProxyService::generateProxyConfig()` and `ForgotPasswordService::portalUrl()`, and added UI warnings when a configured port has no listener.
- **Separate WebPhone ringtone output device (#188).** Added a dedicated **Ringtone device** selector and test button in Phone Settings and My Phone (`localStorage: phone_ringer_device_id`) so incoming calls can ring on PC speakers while call audio stays on a headset.

### Fixed

- **WebPhone transfer to non-existent extension (#189).** Added `requestSucceeded` / `requestFailed` handlers to `session.refer()` in `header_phone.js` so SIP final errors (e.g. `404 Not Found`) keep the call with the user instead of unconditionally triggering the AMI fallback and dropping the caller.
- **Pre-upgrade reverse-proxy save compatibility.** Skipped calling `aipbx-priv web-port` when keeping default port `443` with no custom listener file.

## 1.82.33

### Added

- **OS package updates on System Update (`/system-update`).** Added an **OS Packages (`apt update & upgrade`)** button that runs non-interactive `apt-get update` and `apt-get upgrade` (`--force-confdef --force-confold`) in an isolated `systemd-run` unit (`aipbx-apt-upgrade.service`) via `aipbx-priv` with live progress and log streaming.

## 1.82.32

### Added

- **AI call statistics JSON export & diagnostic masking.** Added `/ai-agent?export=json` alongside CSV on **Built-in AI Agent** and recursive masking (`[REDACTED]`) for sensitive tool arguments, headers, Bearer tokens, and PII/PCI patterns in diagnostic & export outputs (`BuiltinAiAgentService::maskDiagnosticEntry()`).
- **Encrypted environment variables for Scheduled Tasks.** Added `SecretBox`-encrypted `env_vars` storage, masked UI editing (`********` preservation), and `0400` `EnvironmentFile` injection in `ScheduledTaskRunner`.
- **`target="_blank"` `rel="noopener"` convention check.** Extended `web/bin/smoke.php` (`0j`) to require `rel="noopener"` or `rel="noreferrer"` on new-tab links and updated all existing views.

### Changed

- **Consolidated roadmap.** Merged `IDEAS.md` open proposals into `docs/roadmap.md` and marked already-shipped items (`2.4` number normalization, portal Asterisk log viewer) as complete.

### Fixed

- **Contacts header alignment.** Prevented `.page-actions` from wrapping onto a second line below the star icon on `/contacts` at tablet/medium widths.

## 1.82.31

### Added

- **Admin Mobile QR tab in User Edit modal (`/system-users`).** Added a second `Mobile QR` tab inside the user edit dialog so administrators can generate and inspect a user's mobile pairing QR code and email it (with PNG attachment and 7-day pairing link when eligible) to either the logged-in admin or the user (`mobile_qr` mail template, translated across all 22 portal languages).
- **GitHub issue templates & community documentation.** Added structured YAML issue templates in `.github/ISSUE_TEMPLATE/` (including mandatory **Troubleshooting → Problem recording** logs on bug reports), `CODE_OF_CONDUCT.md`, and `ACCESSIBILITY.md`.

### Changed

- **Contacts page header cleanup.** Removed the redundant title from `/contacts` for a cleaner directory toolbar.

## 1.82.30

### Changed

- **Compact Contacts layout.** Merged the `/contacts` header and directory into a single card, removed redundant status count badges from the header, and placed the narrow search input and status filter pills directly in the header toolbar.

## 1.82.29

### Changed

- **Default landing pages.** Standard users now land on `/contacts` after sign-in, while administrators open on `/dashboard` by default.
- **Plugin saved queries (`PluginData`).** Exposed `savedQueries()`, `savedQuery()`, `runSavedQuery()` and `runSavedWrite()` so plugins (such as `auto-dialer`) can reuse queries from **Integration → Database Connections → Saved Queries**.
- **Complete AI Memory translations.** Translated all 3 `ai_call_analysis.memory_*` keys across all 22 portal languages (`7,456 / 7,456`, 100%).

### Fixed

- **Asterisk conference catch-all warning.** Replaced `exten => _.,1,...` in `app-confbridge-dispatch` (`SyncConferences.php`) with `_[0-9A-Za-z].` to eliminate `pbx_config.c: The use of '_.' for an extension is strongly discouraged` warnings.

## 1.82.28

### Added

- **Grandstream model expansion.** Added 34 more Grandstream models across GXP16xx/17xx/21xx, GRP26xx, WP8xx Wi-Fi, DP75x DECT, GAC2500, and GXV33xx (39 total).
- **Persistent Caller AI Memory (MariaDB Vector).** Opt-in per-caller cross-session memory (`ai_memories` table + `AiMemoryService`) using MariaDB `VEC_DISTANCE_COSINE` (with PHP cosine fallback), automatic post-call fact extraction in `CdrAiService`, voice AI prompt context injection via `ai_gateway_resolve.php`, and KVKK/GDPR retention controls under **AI → Call Analysis**.

## 1.82.27

### Added

- **Expanded Yealink, Snom & new Gigaset provisioning (#185).** Expanded Yealink to 44 models (T19/T2x/T3x/T4x/T5x/T7x, AX83H, W60B–W90B, CP9xx) and Snom to 29 models (D1xx/D3xx/D7xx/D8xx, M400–M900, C520/C620), updated `YealinkTemplate` (DST/NTP, BLF LEDs, NAT keepalive, RFC2833 DTMF, 22 UI languages) and `SnomTemplate` (D8xx web UI credentials), and added `GigasetTemplate` (`<mac>.xml` for N510/N670/N720/N870, Maxwell, C530 IP, DX800A) with `pjsip_notify.conf` resync/reboot entries.

## 1.82.26

### Added

- **Optional per-extension Call Screening (#183).** Added `call_screening_enabled` (default off) in My Phone and the mobile features API (`/api/mobile/features.php`); when enabled, callers record their name/reason before ringing and the callee can press `1` to accept, `2` to decline, or `3` to send to voicemail.

### Changed

- **Complete portal translations.** Completed all remaining missing translation keys across all 22 non-English languages (7,453 / 7,453 keys at 100%).

## 1.82.25

### Fixed

- **Passkey registration CSRF token.** Included `csrf_token` in `registerPasskey()` (`web/assets/js/security.js`) `register-verify` requests to `/api/passkey.php`.

## 1.82.24

### Changed

- **Portal footer button sizing.** Matched `.footer-stat-pill` and `.user-badge` in `.app-footer-bar` to the top bar's `36px` control height and `10px` radius on both desktop and mobile (`50px` bar height).

## 1.82.23

### Added

- **Browser / PWA Web Push (VAPID, RFC 8291 `aes128gcm`).** Added pure-PHP OpenSSL `WebPushCrypto` and `WebPushProvider` integrated into `PushService`, `web_push_subscriptions` migration, `/api/web_push.php`, Admin → Push settings toggle with automatic VAPID key generation, `sw.js` push/notificationclick handlers, `header_phone.js` auto-subscription, and `WebPushTest`.
- **Mobile Call Center Agent API (`/api/mobile/agent.php`).** Added Bearer-authenticated `GET`/`POST` endpoint for mobile agent status, queue login/logout, break pause/resume with reason icons, waiting caller counts, and dynamic queue toggles.
- **Complete Turkish portal translations.** Added the remaining 104 Turkish strings in `web/lang/tr.php` (bringing Turkish coverage to 100.0%) along with `push.web_*` keys.

### Fixed

- **Security & auth hardening.** Closed `cc.php` `requireRole()` view-only bypass on mutating call-center actions, enforced `SsoOnlyService::inRecovery()` in `roleMayUsePassword()`, preserved positive Passkey `signCount` high-water marks, serialized 2FA recovery code consumption with `SELECT ... FOR UPDATE`, and encrypted `mail_smtp_pass` with `SecretBox`.
- **Go chat, AI navigator, and signaling.** Fixed `GetUserByExt` transaction pool deadlock and `VARCHAR(255)` clipping in `chat/db.go`, trimmed whitespace in direct conversation creation, prevented `outbound_navigator.py` `wait`-mode hangup on pre-bridge failures and handled Asterisk 22 `422 not in Stasis` on `nav_uuid`, and guarded `hep.py` against non-ASCII Unicode digits.

## 1.82.22

### Added

- **Live Contacts & Favorites page (`/contacts`).** Added a card-grid directory showing real-time colleague availability (`available`, `busy`, `ringing`, `dnd`, `offline`), per-user favorite toggling backed by `sys_user_favorites` and `/api/contacts_presence.php`, quick audio/video call buttons, and direct `/chat?ext=` links.
- **Shared presence resolution.** Extracted `AsteriskHelper::resolveUserPresence()` for both `/contacts` and the browser extension directory, plus `ContactsFavoritesTest`.

## 1.82.21

### Fixed

- **PBX MCP extension status keys.** Restored the `desk`, `web`, and `mobile` device keys in the MCP `extension_status` tool response while keeping the shared `AsteriskHelper::endpointStatuses()` lookup.

## 1.82.20

### Changed

- **Backend consolidation & storage safety.** Consolidated DND writes in `MyPhoneRepository::setDnd()` with no-op detection on portal and mobile call settings, shared PJSIP endpoint status resolution (`AsteriskHelper::endpointStatuses()`), unified voicemail streaming (`VoicemailService::streamAudio()`), centralized queue partial edits (`QueueService::editPayload()`), shared bucket file removal (`BucketFiles::removeStoredFile()`), and moved fax deletion, retention pruning, and privacy erasure under `FaxStorage` with mutation locking.
- **Portal UI & validation.** Replaced fixed inline JavaScript styles with stylesheet classes, moved Queue and Time Conditions tabs onto `uiTabs()`, shared the `AbortController`-backed destination selector, and enforced JS inline-style rules in `smoke.php`.

### Fixed

- **Backup snapshot health.** Tracked restic snapshot status independently of local archives and off-server copies (`backup_snapshot` health check).

## 1.82.19

### Added

- **Durable recording deletion queues.** Failed object-storage recording deletions from CDR removal and privacy purge are queued in `cdr_recording_deletions` and `privacy_recording_removals` for retry instead of leaving orphaned bucket objects or hiding the record.
- **Additive plugin schema tracking & Microsoft identity binding.** Added `sys_plugin_schema_versions` (`PluginSchemaMigrations`) for checksum-verified additive plugin migrations, `sys_microsoft_identity` for tenant/app-scoped Microsoft OIDC binding, `ai_cloud_feature_usage` for per-feature Cloud AI metering, and `live_sip_deactivation` state tracking on ClientFence orders.
- **Code simplification guide.** Added `docs/code-simplification.md` and `ProviderAuditTest`.

### Changed

- **Backup, restore & upgrade verification.** Extracted shared `aipbx-runtime-health` checks for `aipbx-restore` and `aipbx-update`, separated scheduled vs. manual/safety backup status in Health Checks, and hardened rollback recovery.
- **Portal UI and AI HTTP reuse.** Consolidated view escaping and status badges, extended UI Kit checks to plugin views and JavaScript markup, and shared the no-redirect HTTP transport across cloud AI requests.
- **Voicemail AI & dialplan.** Keyed new Voicemail AI transcripts by mailbox and Asterisk message ID (`message_key`) while preserving legacy timestamp keys, and consolidated dialplan recording helpers (`DialplanRecording`).

### Fixed

- **Calls and recordings.** WebRTC retries an interrupted first connection, concurrent calls get separate recording paths, and an outbound route keeps its configured trunk boundaries. Trunk deletion lists the routes still using it.
- **SSO, MCP, Web Widgets & translations.** Hardened SAML, OIDC, Microsoft Auth, MS Teams, PBX MCP proposals, and Web Widget daily callback quota reservation; updated all 23 language catalogs.

## 1.82.18

### Fixed

- **Plugin workers after an update.** A plugin that gained a background worker, or was disabled and enabled again, could keep `worker_enabled = 0`, so its `worker/tick.php` never ran. Enabling or updating now refreshes the flag from the manifest, and a stale value no longer stops a declared worker.
- **Plugin catalog freshness.** The Plugins page now fetches the current community catalog on every visit instead of showing a list cached for up to an hour. If GitHub is unreachable, the last good list stays in use.

## 1.82.17

### Changed

- **Plugin management.** Settings, actions, and setup guides use the shared UI Kit. Microsoft Teams, PBX MCP, OIDC, and SAML use the standard portal tabs. Community plugins can place their settings and management screens in the same card.

### Fixed

- **CNAM, SMS/MMS, and Auto Dialer settings.** The plugin settings form is visible alongside the custom management screens again, including the CNAM provider selector and credentials.

## 1.82.16

### Changed

- **Plugin catalog layout.** The version and Community or Official badge appear below the plugin name. Integration icons use shared theme colors, and authorless custom packages omit the byline.
- **Community link.** The project README links to the AiPBX subreddit.

### Fixed

- **Realtime AI transfer closing line.** A transfer could leave the AI session before the model finished its spoken hand-over, cutting the sentence and its transcript mid-word. The session now keeps reading the response/turn and plays the queued audio before the call is transferred.

### Documentation

- **Backup recovery.** Corrected the 1.82.15 notes to distinguish the age X25519 private archive recovery key from the restic snapshot password.

## 1.82.15

### Added

- **Remote & encrypted backup storage (#182).** Added `aipbx-backup-storage` and extended `aipbx-backup`, `aipbx-restore`, `aipbx-priv`, `BackupService`, `BackupController`, and **System → Backup & Restore** with:
  - Configurable backup schedule (`daily`, `weekly`, `monthly`, or `disabled` with hour/minute selection) and count-based + day-based retention.
  - Optional client-side archive encryption with age. Keep the matching age X25519 private recovery key offline to restore `.tar.gz.age` archives, including on a fresh server.
  - Optional encrypted incremental snapshots with restic. They use a separate restic recovery password.
  - Off-site remote storage targets (`S3`, `SFTP`, `FTP/FTPS`, `NFS`), connection testing, remote backup listing, and one-click remote pull & restore (DR).
  - Structured `backup-status.json` reporting, admin health/notice alerts, and failed-backup notifications.

## 1.82.14

### Changed

- **Complete portal localization across all 22 languages.** Updated all 22 portal translation catalogs (`web/lang/*.php`: `az`, `bg`, `cs`, `da`, `de`, `el`, `es`, `fi`, `fr`, `hr`, `hu`, `it`, `nb`, `nl`, `pl`, `pt`, `ro`, `ru`, `sr`, `sv`, `tr`, `uk`) to full 7,298/7,298 string coverage matching English placeholders and HTML tags.

## 1.82.13

### Added

- **Opt-in desk phone registration health check (#180).** Added **Desk phone registrations** under **Admin → Health checks** (`HealthService` / `HealthChecks`), monitoring selected active SIP extensions' desk-phone contacts (`-sip`) while ignoring browser/mobile-only registrations.
- **SAML first-party continuation step (#175).** When browsers withhold the cross-site `SameSite=None` state cookie on the IdP POST to `/auth/saml/acs`, AiPBX serves a strict CSP continuation form backed by the `__Host-aipbx_saml_continue` (`SameSite=Lax`) cookie issued at sign-in start, with 512 KiB / base64 validation and early request-ID verification.

### Security

- **Fail2ban dynamic SIP port synchronization (#181).** Applying PJSIP transports now updates `/etc/fail2ban/jail.d/za-ai-pbx-sip-ports.local` via `aipbx-priv f2b sync-sip-ports` using configured UDP/TCP/TLS ports (plus active transitional listeners), with `0600` lockfile permissions and bounded `flock` / `fail2ban-client` timeouts; bracketed IPv6 transport binds (`bind=[addr]:port`) and kept `Header always set` for Apache `X-Frame-Options` and `Content-Security-Policy`.

### Changed

- **Turkish localization & streamlined README.** Added Turkish translations for the desk-phone health check and SAML continuation flow, removed the stale What's New block from `README.md`, and trimmed `README.md` for readability.

## 1.82.12

### Added

- **Browser phone companion endpoint (`/api/browser_phone.php`).** Supports signed-in web-phone directory presence (`available`, `busy`, `ringing`, `dnd`, `offline`), Do Not Disturb toggles with isolated dialplan reload, and two-party call parking (`AnnounceChannel` + slot readout) and transfer backed by a shared `AgentCallControl` service.
- **Regional date & time formatting (#179).** Added configurable display date format presets, safe custom token patterns, and 12h/24h time format under Language & Region, applied across portal views and XLSX exports; normalized `Etc/UTC` system timezone aliases to `UTC`.
- **ClientFence order deletion & key rotation.** Added `DELETE /api/v1/clientfence/{order_id}` with registration expiry checks, in-place ClientFence API key rotation with confirmation prompt, and legacy plugin setting cleanup when uninstalling providers.
- **Signed plugin catalog envelope.** Added support for atomic `catalog.signed.json` and content-addressed `<slug>-<sha256>.zip` downloads in `PluginManager`.

### Security

- **Rate limiting & audit attribution.** Split API/MCP rate-limit shards cleanly across `token-`, `peer-`, `oauth-`, and `client-` buckets with HMAC-keyed prefixes and corrupt-shard auto-recovery; preserved `AIPBX_AUDIT_ACTOR` on bearer-only endpoints (`clientfence:write`, `mcp:read`).
- **Reverse proxy, provisioning & auth hardening.** Enforced rightmost trusted-proxy `X-Forwarded-Proto` evaluation and ignored spoofable `X-Forwarded-SSL`, preserved HTTPS defaults for schemeless provisioning hosts, expanded HAProxy `/provision` log redaction, added `/etc/nginx/aipbx-stream.d/*.conf` drop-in support, enforced HTTPS on SAML SSO login with `FROM_UNIXTIME()` replay expiry, marked `chat_token` cookies `Secure`, and capped `cc_live` WebSockets at 8 per user.

### Changed

- **ClientFence live deactivation.** Suspending, cancelling, or deleting an order now removes the live PJSIP endpoint and ends active calls immediately.
- **Passive browser extension polling.** Background `/api/browser_notices.php` and `GET /api/browser_phone.php` requests no longer extend session idle/last-seen timestamps or trigger false multi-admin alerts.

### Fixed

- **Sound uploads (#176), HEP signaling capture (#177) & queue sync (#178).** Fixed `/var/lib/asterisk/sounds/custom` SGID `2775` permissions, loaded declined `res_hep_pjsip.so`/`res_hep_rtcp.so` modules on enable, and marked all destination domains pending sync when saving queues.
- **MCP plugin lifecycle & approvals.** Preserved manual MCP API keys when disabling or entering Safe Mode (deleting only worker tokens until uninstall), preserved `pending_sync_auto_apply` on manual proposal approvals, handled isolated sync lock errors cleanly, fixed table CLI failure detection, and registered new plugin hooks in `check_plugins.py`.
- **Browser notice range & AI voice silence.** Allowed 2–8 digit extensions in Go/PHP browser notices and fixed long faint utterance detection plus Gemini Live `outputTranscription` silence nudge accounting.

## 1.82.11

### Added

- **AiPBX Browser notifications.** Chrome and Edge receive incoming calls, missed calls and new voicemail through the PBX's existing HTTPS connection. Firefox checks for missed calls and voicemail once a minute. Notifications are opt-in, scoped to the signed-in user's extension, and open the relevant view in My Phone.
- **Local text-to-speech rate.** Adjust the speaking rate for the local voice and hear the result in preview.

### Changed

- **Agent status in the portal header.** The header refreshes through the Go event feed while connected and resumes PHP polling when the connection drops. Polling stops again after the live feed reconnects.

## 1.82.10

### Added

- **PBX MCP Server 0.2.0.** The bundled plugin has a settings screen with the server URL, a local HTTPS test, API key management and per-key tool permissions. New tools report device registrations, SIP trunk registrations and queue performance.
- **OAuth for remote MCP clients.** AiPBX can discover and verify access with a configured external OAuth provider. Dedicated scopes enable grouped call history and call recording search. Recording results link to the signed-in AiPBX player.
- **MCP change policy.** Administrators can disable writes, approve requests in the portal or allow automatic application. The first operation changes Do Not Disturb for a SIP extension. Automatic reload leaves unrelated pending changes in the Apply queue.

See the [PBX MCP setup guide](https://github.com/mahirgul/AiPBX/blob/v1.82.10/docs/pbx-mcp.md).

## 1.82.9

### Added

- **PBX MCP Server pilot.** The bundled plugin starts disabled. Enable it under **Integrations → Plugins** and connect a native MCP client over HTTPS with a dedicated `mcp:read` API key. The four tools return health checks, extension status, queue summaries and aggregate call statistics. See the [setup guide](https://github.com/mahirgul/AiPBX/blob/v1.82.9/docs/pbx-mcp.md).

## 1.82.8

### Security

- **Update checks use the installed restart checker.** Scheduled checks read release metadata and compare Git trees without executing scripts from the release. An approved update uses the selected commit for the restart decision and installation.
- **Phone provisioning requires HTTPS and an allowed source network.** Before upgrading, list your phone networks under **Provisioning → Regions**. Use a provisioning hostname that matches the TLS certificate. Enable legacy HTTP there for phones that require it on an isolated network. Apache access logs now redact provisioning URLs and referring URLs that contain them.

### Changed

- **ClientFence SIP orders.** The optional community plugin adds an AiPBX settings page for the reserved extension range, calling permissions and outbound route group. New orders require an active default-deny calling permission group. Existing orders can still be managed when the allocation settings are incomplete.
- **Supported fresh installs.** Use Ubuntu Server 26.04 LTS or later on amd64 or arm64. Debian 13 and its derivatives need a separate compatible Asterisk 22 package source.

## 1.82.7

### Changed

- **Live call-center screens.** Agent and supervisor screens refresh when Asterisk sends a call or queue event through the Go WebSocket service. Timers advance in the browser. If the live connection drops, the screens resume polling. Supervisor history queries run separately from most live refreshes. On the local demo, a test event reached the supervisor browser's refreshed API response in 39 ms.

### Fixed

- **PJSIP & Net saves in one step.** A single Save submits the transport settings and network addresses together. An invalid address leaves the transport settings untouched.

### Added

- **ClientFence SIP order API.** A dedicated scope provisions one extension per order and supports suspension, resumption, cancellation and a one-time mobile pairing QR. The [ClientFence adapter](https://github.com/mahirgul/AiPBX-ClientFence) is a pilot. Changes to running telephony use the existing Pending Changes Apply workflow.

## 1.82.6

### Changed

- **Automatic G.729 installation:** fresh installs and upgrades download and verify the signed module when it matches the installed Asterisk package. AiPBX loads it without an extra Asterisk restart. If a matching verified binary is unavailable, the installer reports that and continues.

- **Call-center screens ask the server less.** Every agent's screen asked Asterisk itself for the queues and the channels every 5 seconds (a new `asterisk -rx` process per request); now the first request in a 1.5-second window asks and the others read the answer, and a login, pause or other change throws the answer away so it shows at once. A screen in a hidden tab asks every 45 seconds instead of every 5 (it still keeps the session alive), after failed requests it waits longer each time, and the agents' screens no longer all ask in the same second. When the tab comes to the front it refreshes at once. On the demo, one poll tick of 50 agents started 2 Asterisk processes instead of one per request, and the median answer time went from 210–430 ms to 70–120 ms. The agent screen now refreshes queues, live calls and callbacks with one request. When the response would be identical, it returns HTTP 304 and the screen keeps the current view.

### Fixes

- **Update warning on servers without Node.js:** the page tests that run after an update counted `{` and `}` in the raw JavaScript files when `node` was missing, and reported "unbalanced braces" for files that are correct (a `'{'` inside a string). The update itself had worked, but the message said "the page tests found problems". Without `node` the JavaScript check is now skipped with a note; every release is still checked with `node --check` in CI.

## 1.82.5

### Added

- **ElevenLabs Hold Music (MOH) generator:** added a *Hold Music (MOH)* tab to AI → Cloud TTS (`/ai-tts?tab=music`) powered by the ElevenLabs Music API (`POST /v1/music`), featuring instrumental-only generation, 5 hold-music style presets, duration (`30–180 s`) and model (`music_v1` / `music_v2` / `music_v2_5`) selectors, MP3 playback/download, and one-click saving into any Asterisk MOH class (converted to 8 kHz 16-bit mono WAV and marked for MOH sync; requested in #171).
- **Asterisk / PBX prompt templates & Save-to-MOH:** added 8 ready-to-use PBX/IVR/queue/voicemail prompt templates in Cloud TTS Studio, Save-to-MOH support on any generated speech or music history entry, and AI Studio shortcuts on the Sounds & Announcements page (`/sounds`).

### Fixed & Improved

- **Translations:** added all 44 new UI keys across all 23 portal languages (`7211/7211` strings per language, 100% coverage in `scripts/i18n.py check --strict`).
- **CLI safety:** guarded `AiTtsService::scopedUserId()` with `function_exists('userEffectiveRole')` for standalone CLI and unit-test execution.

## 1.82.4

### Fixed & Improved

- **Accessibility:** added per-service descriptive `title` and `aria-label` attributes (`dashboard.restart_service`) on all dashboard service restart buttons, `aria-label` attributes across extension management icon controls (`extensions/index.php`) and shared `ui_helpers.php` action buttons (`uiHelpButton`, `uiDeleteForm`, `uiEditButton`), and `aria-hidden="true"` on decorative icons.
- **Toast layering over modals:** moved `#footer-toast-container` directly onto `<body>` so footer notifications (`z-index: 1200`) always render above open modal overlays (`z-index: 1150`) instead of being trapped inside `.app-footer-bar`'s stacking context, and added themed `.toast-info` / `.toast-warning` styles.
- **Translations:** completed all missing UI strings across all 22 non-English language files (`7167/7167` strings per language, 100% coverage in `scripts/i18n.py check --strict`).
- **Static showcase demo:** added localized (`en`/`tr`/`de`) read-only toast feedback when visitors attempt write/save/sync/download actions in the static demo (`scripts/showcase/showcase.js`), and cleared runtime `/api/sound_play.php` and `/sw.js` references during static export (`scripts/showcase/export.mjs`) to eliminate browser console and CSP errors.

## 1.82.3

### Added

- **REST API:** `POST /api/v1/extensions/{id}/pairing` (scope `users:write`) gives a billing or provisioning system a one-time mobile sign-in link and QR for an extension it has just created (suggested in #167). It never returns a password and refuses administrators, managers and accounts with two-factor. See `docs/rest-api-v1.md`.
- **AI Agent call recording:** per-agent *Record calls handled by this agent* option under *Advanced* (works for both Realtime and Cascade agents), plus `MixMonitor` recording in `[aipbx-ai-app-<id>]` honoring caller `AIPBX_REC_POLICY=always` while respecting privacy opt-out and existing recordings.
- **CDR visibility for AI Agents:** internal destination numbers (`SyncInternalNumbers`) now record the dialed number in `CDR(did)` when empty, and CDR reports / Call Journey / search / PDF & XLSX exports recognize AI Agent (`Stasis` / `AudioSocket`) sessions by agent title and number.

### Changed

- **Gemini Live** defaults to `gemini-3.8-live` again (1.82.2 had the older `gemini-3.1-flash-live-preview`).
- **Top bar:** every control (menu button, quick-dial field, phone status, break, apply, bell, meeting and hang-up buttons) is now 36 px high with the same corner radius, on the desktop as well as on a phone (they had different heights and shapes).
- **One provider list:** the addresses, default models and rules that say which providers take an address of their own, may be on the local network or need no key are in `ai/aipbx_ai/providers.json`, read by both the AI service and the portal (they used to be kept twice and had drifted: the default model of a local NIM container differed).
- **Internal structure** (no change in behaviour): `CloudAiService` is split into an account store, a catalogue, a provider client, a usage meter and an address guard; `calls.py` into media, turn, tools, session, registry and AudioSocket parts; the Asterisk sync modules no longer include the orchestrator that calls them; the chat service reads users through the view `v_chat_users`; the larger subcommands of `aipbx-priv` are handlers in `/usr/local/lib/aipbx-priv`. Tests keep these layers one-way.

### Fixes

- **Apply order:** pending changes are applied in the order the generated files need one another (for example the numbers' contexts before the general dialplan that includes them, and the PJSIP options after the extensions and trunks they are checked against), not alphabetically.
- **Gemini Live & Realtime voice agents:** send `speechConfig.languageCode` with strict language-lock instructions to prevent unwanted language switching on 8 kHz phone audio; capture streaming input/output transcriptions into call history and `ai_requests`; add stateful 8→16 kHz Catmull-Rom upsampling, 5-tap LPF 24→8 kHz downsampling, tuned VAD (`prefixPaddingMs: 300`, `silenceDurationMs >= 700`), opening stale-frame draining, thread-safe TLS socket locking, close-reason/error logging, and `secret_ref` credential resolution for Realtime accounts.
- **Graceful transfer & goodbye handovers:** wait for a closing handover/goodbye sentence (skipping stale tool-call completion frames and avoiding duplicate announcements when the model already spoke in the same turn) and drain queued playback audio before tearing down `Stasis`, add polite default rules for unavailable departments or empty lookups, and provide explicit local date/time/timezone context (`never UTC`).
- **Built-in AI Agent & call logs:** preserve saved database queries (`db_lookups`) in `BuiltinAiAgentService::toolsFromConfig()`, resolve built-in transfer names in `ai_request.php`, load *Recent AI calls* when switching tabs on `/ai-agent`, log caller hangup calls into `ai_requests` via `exten => h,1` (with bounded 404 retry in `ai_request.php`), and prevent ARI `AudioSocket/` external media channels from overwriting the caller or appearing as ghost legs in grouped CDRs.

## 1.82.2

### New

- **AI agent tools live in the instructions.** Everything an agent can do is written in curly brackets in its instructions, and the form's buttons only insert them: `{transfer, sales, group:2}`, `{greeting, 1, tr, Merhaba}`, `{knowledge, Price list}`, `{db, order_status}`, `{http, orders, https://…}`, `{pbx, find_person}`, `{waiting, …}`, `{language, tr}`, `{barge_in, on}`, `{announcements, on}`, `{email, calls@example.com}`. A live list under the text shows every tool found and the line and reason of a wrong one; the server checks them again on save and on Apply. A *PBX tool → all* option inserts the recommended set at once.
- **AI Agent page:** three tabs (setup wizard, agents with their editor, recent AI calls) and the editor in five closed cards (agent, how it talks, instructions and tools, fallback, advanced) of which one is open at a time. **Realtime / Cascade** switch (only that mode's fields are shown, no automatic switch), an optional destination for calls the AI cannot answer (same selector as an inbound route), instructions up to 60,000 characters with a token counter.
- **The call's language:** the agent speaks the language of the call (`CHANNEL(language)`, set by the inbound route or the IVR) and greets, listens and answers in it; the agent's own `{language}` is used when the call has none. Greetings have an order number (the lowest is used, randomly among equals; a greeting with `{caller_name}` is skipped when the name is unknown). The portal admin's language no longer decides it. A built-in table of 84 languages replaces the AI languages list.
- **Safer transfers:** a destination an agent transfers to cannot be deleted while the agent uses it; if one disappears anyway, only that transfer is left out at Apply and the agent list shows *Target missing*.
- **No default model.** Every AI feature (agent, voicemail, call analysis, PBX Assistant, reminders, TTS Studio) picks its own account; unselected means off.
- **Cloud AI:** a page of accounts only. One account is one provider with one set of settings; the rarely changed ones (model, temperature, max tokens, and for Realtime the voice, speech detection, noise reduction) are under *Advanced*, *Copy* makes a second account for a second model or voice. Model selectors are dropdowns pre-populated with common models that refresh from the provider when an API key is entered, and the provider list is sorted by name.
- **Voicemail AI is one page:** the community plugin page of the same name is gone (an upgrade keeps the plugin enabled as the bundled one and removes the community copy); the page has two tabs, *Settings* (with the language of the summary) and *History*: one table of jobs (queued, running, failed, with the reason) and finished transcripts and summaries, one row per voicemail.
- **Knowledge base:** optional; one text and a required description per base; an agent can use several bases through one `knowledge` tool.
- **Faster, clearer conversations** (ideas from LiveKit Agents): the end-of-turn wait is learned from each caller's pauses (0.5–1.4 s instead of a fixed 0.8 s); Deepgram (Nova-3) gets the names of the transfer targets and knowledge bases as key terms; markdown, list marks and emoji are removed before an answer is spoken; a lookup without a waiting phrase plays a quiet typing sound. The AI call log shows each conversation's turns with the time of speech recognition, model, voice and the caller's wait for the first sound.
- **Outbound navigation** (`dial_and_navigate`): an answering machine or an unreachable-number announcement ends the attempt instead of connecting the requester; a menu that repeats itself makes it try another key, and it stops after the fourth time.
- **Anthropic Claude accounts** work with the current models: no temperature is sent (they refuse it), room is left for their thinking and the lowest effort is asked for; the default model is `claude-haiku-5-5`.
- **Local TTS** (was Local AI): one table of voices (EMA, the whole Piper catalogue, Kokoro) and the Silero VAD / Smart Turn detectors.

### Removed

- Local speech to text (Whisper, Vosk), local language models and Ollama, the sentence-meaning model, the Hugging Face browser, the default-model and per-language layers, the AI languages list, the separate `/ai-wizard` page.
- **Upgrade resets AI settings** (no data migration): AI agents keep their number and destination but need their settings again, knowledge-base tool files and default bindings are removed, old model files are deleted. PBX data is untouched.

### Fixes

- **Security & permissions:** validate Cloud AI custom endpoints against private/link-local addresses (SSRF protection), enforce edit permissions (`ai_cloud`, `ai_call_analysis`) across endpoints and controllers, scope AI job cancellation to the active feature, and preserve collection roles/filenames on edits.
- **Sync & reliability:** prevent `SyncAiApps` crashes when an AI account has been disabled or removed, restrict Deepgram `stt_keyterms` forwarding to Deepgram streams, trigger `ai_apps` sync on every Cloud AI account change, and harden community `ai-voicemail` retirement while preserving local-TTS `announcement` models.
- **AI call pipeline & gateway:** restore the OpenAI-compatible `embed` gateway operation and stdlib WAV fallback without NumPy, support named cloud accounts (`cloud:<name>`) in voice requests, validate Ollama/NVIDIA NIM local endpoints cleanly, handle `collect_dtmf` without playing the thinking sound, avoid stripping ordinal numbers in `speakable()`, and complete missing Turkish UI translations.

## 1.82.1

### Fixes

- **Mobile portal:** align the top-bar controls and use consistent button sizes while keeping the quick dial field usable on narrow screens.
- **Sidebar:** restore the previous Font Awesome icons for menu groups and pages.

## 1.82.0

### New

- **AI setup wizard:** *AI Apps → AI setup wizard* lists the steps an AI agent needs (plugins, speech recognition and language model, voice, knowledge base, agent, phone number, test call) as a checklist. Each step is ticked from the system's real state, so a setting made on its own page ticks it too; the next step is open and the plugins can be turned on there. The pages a step opens show a bar with the progress and a way back to the wizard.
- **AI Agent advanced settings:** phone line profile (normal, noisy line, quiet callers), how often to ask again when nothing is understood, the silence before asking, the longest answer, how easily the caller can interrupt, and the memory of a local model.
- **Smarter silence:** when the caller is silent, too quiet or not understood, the agent is told why and asks again in its own words (shorter, or whether the caller can hear it); Realtime models do the same after a silence. The fixed *say it again* sentence stays the fallback. Built-in agents used to give up at the first silence; they now ask twice by default.
- **Optional call detectors:** two small models, installed with one click on *Local AI → Hugging Face* (3 and 9 MB, nothing is added to the installation): *Silero VAD* tells a voice from line noise, *Smart Turn* decides from the sound whether the caller has finished (0.4 s for a finished sentence, up to 1.6 s for an unfinished one, instead of a fixed 0.8 s). An agent chooses them under *Advanced settings*; the default is the standard detection and every decision is in the AI call log. See [Local AI models](docs/local-ai.md).
- **Goodbye ends the call:** a short goodbye or thank you from the caller (*thanks, goodbye*, or *no, thank you* after *anything else?*) and a goodbye from the agent itself end the call, also when a small model would carry on. English, Turkish and German; a longer sentence, or thanks for the answer to a question, still goes to the model.
- **Barge-in:** a cough or a *mm-hm* no longer stops a prompt; the caller has to talk for a quarter of a second.
- **Documentation:** every help box links to its page of the documentation (Help on this server for administrators). New diagrams show [caller ID](docs/caller-id.md) for outgoing and incoming calls, a call of the [built-in AI agent](docs/ai-apps.md#how-a-call-goes) and the legacy PBX Assistant (`docs/assistant.md`, later retired).
- **Call reports:** each row of the AI call log downloads as a file with the call's settings, timings, notes and what was said, without any key, for a support request.
- **AI Agent calls:** the agent list shows the last 30 days (calls, handed over, finished, not understood, hung up, turns), and the last 90 days download as CSV. An e-mail address per agent receives every call's conversation and summary with the caller's last recording.
- **Local AI voices:** each voice has folded *Voice settings*: speed, speaker (voices with several speakers) and the pause between sentences. They apply to every call and test.
- **Local AI GPU:** the models use an NVIDIA GPU when the server has one and the CPU otherwise, and fall back to the CPU if the GPU does not work. The runtime installation adds the GPU packages only when `nvidia-smi` lists a GPU. See [Local AI models](docs/local-ai.md).
- **AI call log:** *AI Agent* shows the newest AI calls (7 days): how each ended, how long the audio took to prepare and to play, whether it was sent late (choppy speech), what the caller said and what went wrong, such as a language model error. The AI service keeps it in `call-log.jsonl`; see [Privacy](docs/privacy.md).
- **AI Agent form:** the drop-down choices are together, the check boxes below them, and the tools (PBX tools, saved queries) are in a folded *Advanced settings* section with every tool except dialling out to any number selected for a new agent. A note explains that speech to text, language model and text to speech are the backup when a Realtime account is chosen.
- **Voice cache:** *Clear voice cache* on the AI Agent page makes the AI service forget the prompts and phrases it has spoken, for a voice or text that came out wrong. Saving a voice's settings clears it by itself.
- **AI Agent instructions:** a variable chip inserts at the cursor (at the end when the text was never clicked) and the text scrolls to it; a chip can also be dragged into the text.
- **Local AI runtime:** downloading or starting a model installs the runtime first by itself and then continues. The installer prepares the Python environment, so the runtime never touches the system Python.

### Removed

- **External AI agents (SIP)**: unused since 1.81, when they left the menu.

### Fixes

- **AI calls through ARI:** after an upgrade Asterisk now loads the ARI user, so AI applications answer (before, calls ended without audio and Asterisk logged `Stasis app 'aipbx-ai' doesn't exist`). A media channel that is not yet in the Stasis application joins the call when it arrives, without holding up the other calls. An upgrade sends the AI applications to the updated AI service, so new settings apply without saving each agent again.
- **Portal:** the Cloud AI account dialog is no longer covered by the *Active consumers* strip. The Try result is titled *Answer* instead of showing `%s · %s ms`. User roles use the standard badge styles.

## 1.81.0

### New

- **Queues and contacts:** automatic callbacks call an available agent before calling the customer. Queue managers can configure pause reasons. Mark a contact as VIP to give incoming calls from their numbers priority in the queue.
- **AI calls:** support for ARI media bridging and OpenAI Realtime or Gemini Live where configured. The PBX assistant adds phone tools and scheduled reminders.
- **CRM and routing:** ERPNext connection type, address book synchronisation from an external database, and more Dynamic Routing and saved-query options.
- **Portal:** choose a single sidebar or the default Operations and Settings sections under Brand & Appearance. Routes and VPN settings have shared tabs.
- **Phones:** Cisco CP-7841 provisioning, with model and firmware selection. [#168](https://github.com/mahirgul/AiPBX/issues/168)

### Fixes

- **WebRTC:** ICE server configuration refreshes for subsequent calls and accepts TURN over TLS.
- **Caller ID:** a blank internal caller ID uses the extension number. A blank external caller ID allows the trunk default. Dynamic Routing keeps the spacing around a caller name prefix and omits the separator when the name is empty.
- **Install and upgrade:** improve package-lock handling and the installation summary.

## 1.80.1

### 🐛 Fixes

- **External databases:** PostgreSQL connections work. The installer did not install PHP's PostgreSQL driver, so every PostgreSQL connection failed with "could not find driver".
- **Queues:** the after-call survey stores the caller's number with the score, so a privacy request or the retention job can clear it.
- **AGI scripts:** the `aipbx-agi` service logs a script's real exit code. Before, every call logged "exited with -1" and real script errors were hidden.
- **Asterisk commands:** a command the Asterisk CLI refuses for the portal ("You don't have permissions to run …") counts as failed instead of done.
- **Plugins:** Auto Dialer 1.3.1 dials again (campaign calls start through AMI; before, numbers stayed in "dialing" and then failed without a call) and reports the agent's extension. Auto Dialer and Caller Name (CNAM) no longer log `ERROR func_curl.c: Unrecognized option: httpauth` on every call. Update them under **Settings → Plugins**.

### ⚙️ Upgrade

Run the update as usual (`sudo aipbx-update`). It installs the `php-pgsql` package and reloads the dialplan; Asterisk is not restarted.

## 1.80.0

A large release: the CRM layer (address book, live call events, Connections, Odoo), modular AI, and many PBX features.

### ✨ New

- **CRM and integrations:**
  - **Address book** with up to 12 labelled numbers per contact, caller names in call reports, "save to address book", and optional saving of unknown callers ([docs/phonebook.md](docs/phonebook.md)).
  - **Caller name:** the address book name is set on inbound calls before they ring, so desk phones show it. The web phone shows a caller card.
  - **Live call events** (`call.ringing`, `call.offered`, `call.answered`, `call.completed`), `recording.ready` and `call.ai_completed` for webhooks, from the new `aipbx-call-events` service.
  - **REST API:** `/api/v1/contacts` (with lookup and `external_id`), `/api/v1/recordings/{id}`, a CDR cursor (`after_id`), and repeat-safe originate (`client_request_id`) ([docs/rest-api-v1.md](docs/rest-api-v1.md)).
  - **Integration → Connections:** one outside system per connection, with its own API key and signed webhook, handed over as a one-time pack ([docs/connections.md](docs/connections.md)).
  - **Odoo connector:** a separate LGPL-3 module for Odoo 17/18/19 (repository `AiPBX-Odoo`). n8n recipes for HubSpot, Zoho, Pipedrive and Bitrix24 ([docs/crm-integrations.md](docs/crm-integrations.md)).
- **AI:**
  - Modular AI with local and cloud settings, the PBX assistant (`ai-assistant` 2.0.0) and its knowledge base.
  - A default AI agent and a pre-queue AI hand-over that gives the agent a summary.
  - Several accounts per cloud provider.
  - **AI Agent** (AI → AI Agent): a built-in voice agent with your knowledge collection. It can transfer calls and look up data over HTTP or in an external database, and the caller can interrupt it ([docs/ai-apps.md](docs/ai-apps.md#built-in-ai-agent)).
  - A durable AI job queue with retries, now used by voicemail and call analysis.
  - ([docs/ai-settings.md](docs/ai-settings.md); legacy `docs/assistant.md` later retired)
- **PBX:**
  - **Holiday calendars:** typed in, imported from an `.ics` file, or read daily from an `.ics` address; time groups pick them ([docs/time-conditions.md](docs/time-conditions.md)).
  - **Follow Me:** up to 5 numbers per extension, one after the other or all together. "Press 1 to accept" keeps a mobile's voicemail from taking the call ([docs/extensions.md](docs/extensions.md#follow-me)).
  - **Trunk monthly minutes / cost limit:** a warning, then refusing or only warning; emergency routes are never refused ([docs/trunks.md](docs/trunks.md#monthly-minutes-and-cost)).
  - **Queues:** several periodic announcements (in turn or random), skill levels, and an after-call 1–5 survey ([docs/queues.md](docs/queues.md)).
  - **Call parking** with numbered slots ([docs/parking.md](docs/parking.md)) and **call modifiers** (set language, caller name prefix) ([docs/call-modifiers.md](docs/call-modifiers.md)).
  - **Custom configs:** your own `*_custom.conf` per Asterisk file, reloaded at once ([docs/advanced-config.md](docs/advanced-config.md#custom-configuration-files)).
  - Per-extension prompt language and recording policy, queue recording from the answer or from entering the queue, and a time zone per time condition.
  - **Apply changes at once**, an option on Pending Changes.
  - **Dynamic Routing** (the former IVR data steps): route a call by a value from a database, an HTTP service, a template or an AGI script, with rules (exact, prefix, range), a caller name from the answer, and "dial the value as an extension" ([docs/dynamic-routing.md](docs/dynamic-routing.md)).
  - **AGI scripts:** write Python, PHP or Bash AGI scripts in the portal, with versions and a test; they run sandboxed through the new `aipbx-agi` service ([docs/agi-scripts.md](docs/agi-scripts.md)).
  - **External databases:** an optional **Allow writing** per connection (otherwise read-only), and saved queries that Dynamic Routing and the AI Agent can share ([docs/external-databases.md](docs/external-databases.md)). Plugins can use the connections through `PluginData` ([docs/plugin-development.md](docs/plugin-development.md)).
- **Users:** extra roles next to the main one; a welcome card by role.
- **System:**
  - Unattended installation and several domain names on Certificates.
  - **Troubleshooting:** problem recording (with an optional RTP capture) and an Asterisk log viewer ([docs/troubleshooting.md](docs/troubleshooting.md)).
  - The release script requires green CI.

### 🐛 Fixes

- **API:** originate refuses an unknown or inactive extension (no calls between two outside numbers). An invalid IP allowlist entry no longer allows everyone.
- **Problem recording:** masks secrets in every file, and works again when run twice and with the RTP capture.
- **AI jobs:** a cancelled or taken-over job cannot be completed by its old worker. The cloud quota no longer counts a reservation twice. A Deepgram stream that ends early falls back to full-audio transcription.
- **Webhooks:** a queued delivery is claimed first, so two workers never send it twice.
- **Apply:** a change edited while Apply runs stays pending. Configurations written as several files (queues, widgets, AI agents, parking) roll back together.
- **Trunks:** the minutes of a deleted trunk still count for its month.
- **Knowledge base:** re-indexing swaps the model and the chunks together; a document switched off and on keeps its chunks.
- **Chat:** messages are no longer listed twice; presence changes are sent in order; read errors are reported.
- **Install:** the combined DTLS certificate file with its key is created readable by its owner only.

### ⚙️ Upgrade

Run the update as usual (`sudo aipbx-update`); the database migrations and the installer steps run by themselves. The update:
- adds the `aipbx-call-events` service and the AI job worker cron;
- adds the `aipbx-agi` service (FastAGI on 127.0.0.1 only);
- loads Asterisk's `res_parking` module (parking stays off until switched on);
- adds the `*_custom.conf` includes to the Asterisk files.

## 1.79.5

### ✨ New

- **OpenAI-compatible TTS (`AI → Cloud services`, `cloud_tts.py`, `CloudAiService`, `AiAppService`):** adds `tts` capability (`tts_model`, `tts_voice`, optional API key) to the `openai_compat` provider so both OpenAI-compatible cloud TTS endpoints and self-hosted remote GPU TTS servers (e.g. Kokoro-FastAPI, XTTS, Fish Speech, `nefes-0.5`) can be used directly via `/v1/audio/speech` with automatic WAV/PCM resampling to 8 kHz AudioSocket PCM.
- **Deepgram WebSocket streaming STT (`deepgram_stream.py`, `calls.py`):** streams live 8 kHz PCM frames over `wss://api.deepgram.com/v1/listen` while the caller speaks for `cloud:deepgram` voice-request apps, cutting post-speech turn-taking latency; falls back seamlessly to REST/local STT on connection or stream errors.

## 1.79.4

### ✨ New

- **External AI voice agents (`AI → External agents`, `pbx_ai_agents`, `AiAgentService`, `SyncAiAgents`):** route calls from IVRs, inbound routes, queues, and other destinations to an external SIP voice agent (`sip:user@host:port`), with concurrency limit, maximum call duration, caller headers (`X-AiPBX-*`), fallback destination, and `REFER` hand-over restricted to the agent's configured hand-over destination.
- **Conversation mode, barge-in & assistant hand-over (`AI → Applications`, `conversation.py`, `voice_requests.py`):**
  - **Conversation mode:** multi-turn dialogue powered by the configured cloud language model following company instructions, calling up to 5 configured HTTP lookups mid-call, and finishing by transferring to a configured request or destination or hanging up politely ([docs/ai-apps.md](docs/ai-apps.md)).
  - **Barge-in:** per-application setting (off by default) allowing callers to interrupt the greeting and retry prompt after `0.2 s` of speech or a DTMF key, capturing the spoken request from the first syllable.
  - **Assistant-to-assistant hand-over:** when a conversation transfers a call, it writes a one-sentence summary that leads the request log and e-mail and seeds the next AI application's conversation context.
- **Automated call quality review & supervisor board (`CDR Reports`, `Call Center → Board`, `CdrAiService`, `bin/cdr_qa.php`):** scores transcribed calls (`0–100`, caller mood, resolved status, one-sentence reason) against administrator criteria in `AI → Cloud services`, displays scores and badges in CDR reports and the audio player, supports optional automatic daily review (`qa_auto`, `qa_daily_max`), and adds per-agent quality metrics (reviewed calls, average score, % resolved, unhappy callers) to the Call Center board ([docs/recordings.md](docs/recordings.md)).
- **Outbound AI campaigns (`auto-dialer` plugin `1.2.0`):** when an Auto Dialer campaign targets an AI application or external AI agent, the dialplan presents the dialed party as the caller and records what the AI understood (`AI:<request>`) as the number's campaign result ([docs/auto-dialer.md](docs/auto-dialer.md)).

### 🐛 Fixes

- **Unified destination deletion check (`DestinationRegistry::usedBy`):** queues, ring groups, IVRs, time conditions, conferences, announcements, hang-up actions, outbound routes, AI applications, and external AI agents all check every routing table before deletion.

## 1.79.3

### 🐛 Fixes

- **Preserve `/var/lib/aipbx/sip-capture` and `/var/lib/aipbx/diag` ownership on upgrades (`scripts/install/08-webservers.sh`):** restores `asterisk:asterisk` ownership recursively on `/var/lib/aipbx/sip-capture` and `root:www-data` ownership on `/var/lib/aipbx/diag` after `04-directories.sh` runs `chown -R www-data:www-data /var/lib/aipbx` during `aipbx-update`.

## 1.79.2

### 🐛 Fixes

- **Masked SIP `.pcap` slice in diagnostic bundles (`conf/sbin/aipbx-diag`):** when SIP capture files are enabled, `aipbx-diag` now slices matching packets from the recording window (`±60 s`, up to `50 MB`), masks credentials, digest responses, and 7+ digit phone numbers inside UDP SIP payloads, recalculates IPv4/IPv6 and UDP lengths, and embeds `sip.pcap` into the ZIP archive (`scripts/test_aipbx_diag.py`).
- **SIP capture file start/end timestamps (`SipCaptureService`):** reads the first packet's UTC timestamp from `.pcap` files instead of relying solely on the server-local filename timestamp, and sorts capture files by filename.
- **Unified SIP capture settings location (`Troubleshooting → SIP capture settings`):** removed the duplicate Signaling tab from `PBX settings` (`/asterisk-settings`), updated links on `Reports → Call quality` (`/call-quality`) to point to `/sip-capture-settings`, and synced `docs/signaling.md`, `docs/call-quality.md`, `docs/README.md`, and all 23 translations.
- **CDR AI transcription audit & recording retention purge (`cdr_ai.php`, `CdrAiService`, `PrivacyDataSubjectHelper`):** logs an audit entry when a recorded call is transcribed, deletes `cdr_ai` transcripts alongside expired call recordings during retention purge, and removes redundant runtime `ensureTable()` DDL.
- **AI voice-agent roadmap (`docs/roadmap.md`):** recorded completed Phase 1 (`v1.79.0` / `v1.79.1`) items and planned Phase 2 & Phase 3 milestones.

## 1.79.1

### 🐛 Fixes

- **SPA script execution ordering (`web/assets/js/spa_router.js`):** `executePageScripts()` now awaits preceding external `<script src>` loads before running subsequent inline `<script>` blocks, preventing `ReferenceError` races (such as `/ai-apps` calling `destinations_helper.js` helpers before the script finishes loading).
- **AI Applications page initialization & form controls (`AI → Applications`):** moved `AI_DEST_MODULES`, `AI_T`, and `aiIntentSeq` declarations before `aiAppEdit()`, defaulted null/empty `model_id` values to `engine:tr`, guarded `bindDestinationSelector` / `loadDestinationOptions` calls, and deferred destination selector binding cleanly until `destinations_helper.js` loads so **New** and **Edit** buttons work reliably on both initial load and SPA navigation.
- **Cloud TTS titles & attribute escaping (`AI → Applications`):** displayed configured cloud TTS provider titles (`cloud:<id>`) in the applications table, safely handled null `model_id` values, and escaped edit button `onclick` JSON payloads with `JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP`.
- **Showcase seed (`scripts/showcase/seed.php`):** added explicit `model_id` (`engine:en`) values to the three seeded `pbx_ai_apps` rows (`7501`, `7502`, `7503`).

## 1.79.0

### ✨ New

- **Cloud TTS & automatic local fallback for AI Applications** (`AI → Applications`): `voice_requests` and `speech_routing` applications can now speak using configured cloud TTS providers (**OpenAI**, **Microsoft Azure AI Speech**, **ElevenLabs**, **Google Cloud Text-to-Speech**) or follow `AI → Cloud services`, and automatically fall back to an installed local Piper/Vosk model if a cloud TTS/STT provider fails or exceeds its monthly limit.
- **Monthly cloud AI quota limits & auto fallback** (`AI → Cloud services`): configure per-provider monthly caps for speech-to-text minutes, text-to-speech characters, and LLM tokens with warning (`>=80%`) and exceeded (`100%`) badges; when reached, cloud requests stop and configured engines fall back to local models.
- **Call recording transcription, summary & search** (`CDR Reports` / audio player): transcribe and summarize recorded calls on demand inside the WaveSurfer audio player (`/api/cdr_ai.php`, `CdrAiService`), display AI summaries in the CDR table, and search call records by spoken transcript or summary text.

### 🐛 Fixes

- **AI stability & security hardening:** fixed local Whisper/Vosk model handling and catalog cleanup, SSRF and URL validation for cloud LLM/STT providers, improved intent matching normalization, hardened AI Assistant plan/destination validation, and resolved community plugin handler/console checks.

## 1.78.0

### ✨ New

- **Troubleshooting menu:** a new top-level menu that brings diagnostic tools together — **SIP traffic**, **Problem recording**, **Registrations**, **Call quality** and **Phone logs**. See [Troubleshooting](docs/troubleshooting.md).
- **SIP traffic** (`Troubleshooting → SIP traffic`): `aipbx-signaling` can write rotating `.pcap` capture files (1–10 days, configurable size limit) in `/var/lib/aipbx/sip-capture`. Browse the Call-ID dialogs of a capture file, open any call as an interactive SVG call-flow ladder diagram with full SIP packet text, or watch SIP packets live in the browser (**Live SIP**). See [Signaling capture](docs/signaling.md).
- **Problem recording** (`Troubleshooting → Problem recording` and `Health checks`): start a recording window (5–60 minutes), repeat the problem, stop, and download one masked `.zip` (`aipbx-diag`) with the Asterisk log, SIP messages, call records, queue events and PBX state.
- **Registrations** (`Troubleshooting → Registrations`): a dedicated page listing all desk phones, browsers, mobile apps and SIP trunks with their registration status, IP address, user agent and round-trip time (RTT).

### 🐛 Fixes

- **Roles list:** removed the duplicate `#` column and shortened the description so the role type badge is no longer cut under the actions; **Fax Settings** is listed under **Fax** in the roles matrix to match the menu.
- **Audit log filter:** records written without an explicit area (`users`, `roles`, `firewall`, `fail2ban`, `system`, `fax`, `reports`) get their area from their type so the area filter finds older and newer records alike.
- **Complete translations across all 22 languages:** 100% coverage (6,385/6,385 strings) across all supported portal languages.

## 1.77.2

### ✨ New

- **Yealink VPN package (#158):** with the OpenVPN server, every device has a **Yealink** button that gives the `.tar` Yealink phones load (`vpn.cnf` and `keys/`). Upload it on the phone under Network → Advanced → VPN. The phone's OpenVPN must know `tls-crypt` (2.4 or newer). See [VPN](docs/vpn.md).
- **Company logo in the mobile app:** the logo (and the dark-theme logo) and the main colour from the Appearance page are shown on the app's sign-in screen and header (Android 1.77.2). The launcher icon stays AiPBX.
- **Security → Sign-in:** the sign-in check (sum or Cloudflare Turnstile), sign-in alerts and "sign in only through the identity provider" moved here from the Appearance page.

### 🐛 Fixes

- **Hold music uploads (#164):** uploading music on hold, and creating a new MOH class, failed with "Error while uploading the MOH file!": the portal could not write into the MOH folders. The update makes them `asterisk:asterisk 2775`; a folder that still cannot be written is named in the error.
- **Fax Settings** (fax header, retries, fax mail) are in the Fax menu instead of System.
- The Phonebook page checks the LDAP ports only when the LDAP phonebook is on (no PHP warning in the log).

## 1.77.1

### ✨ New

- **Phonebook** (Provisioning → Phonebook): company contacts everyone can reach (suppliers, customers, branches), added by hand or from a CSV file.
- **LDAP phonebook for desk phones:** Yealink, Grandstream, Fanvil, Snom, Htek and other phones can search the extensions and the contacts by name and show the caller's name. Off until turned on on the Phonebook page; read-only, with a password the page makes; ports 389 (StartTLS) and 636 (LDAPS), which the firewall keeps closed until you open them for the phones' network. See [Phonebook](docs/phonebook.md).
- **Contacts from Active Directory / OpenLDAP:** the new community plugin `ldap-sync` reads your company directory into the phonebook at an interval.

### 🐛 Fixes

- Fax extensions are no longer listed among the contacts (mobile apps, My Phone).

## 1.77.0

### ✨ New

- **Group calls from the chat:** a group chat has a voice call and a video call button. Pressing one opens a conference for that group and posts a card to the chat; the other members join from the card. Only members of the group are let in (checked by the PBX for every caller), the room closes when the last one leaves and the chat then shows how long the call took. Video shows whoever is speaking. Works in the web chat with the web phone and in the Android app (`chat_calls` in `features.php` advertises server support).
- Group calls stay out of the call history (My Phone, the mobile apps): their room is no number to call back.

## 1.76.0

Fixes from a review of the whole code base. **Read before updating:** dial permission rules are enforced for the first time (until now only a group's default action applied), calls are answered when they enter a queue, and invitation or password-reset links sent before the update stop working.

- **Calls and registrations dropped without an answer:** every dialplan reload (each Apply) left one more internal subscription behind in Asterisk, caused by the unused sample `users.conf`. They piled up until Asterisk restarted, and then a phone's REGISTER or INVITE could get no reply at all ("stasis/pool-control ... reached 500 scheduled tasks" in the log). The update moves the unused file aside (`users.conf.aipbx-unused`); a `users.conf` with users of its own is kept.
- **Dial permission groups:** the rules of a group never matched, and patterns with `+` or `*` broke the check. A dialled number with characters other than digits, `*`, `#` and `+` is refused before the permission check; a call transferred from the Agent Screen now follows the agent's own permission group and outbound routes.
- **Names in the dialplan:** names and titles (extension, route, queue, IVR, DID, fax header and station ID) are written to the dialplan as letters, digits, space and `. _ + -` only; the blacklist patterns are filtered the same way.
- **Queues and ring groups:** a caller waiting in a queue hears the music and announcements (the call is answered on entry); a member's own voicemail no longer takes a queue or ring-group call. In the call list and on the dashboard a queue call counts as answered only when an agent took it, and its talk time leaves the wait out.
- **Boss–secretary filter** also applies when a DID, IVR key, time condition or announcement leads to the boss's extension.
- **Trunks:** a registering trunk whose user name differs from its name can register from any address; a `;` in a SIP password or in the outbound proxy (`;lr`, `;transport=tls`) is kept; a new trunk name needs a letter (a number-only name clashed with an extension).
- **Outbound recording** honours the caller's privacy opt-out and the recording beep setting, and can be switched off: Privacy → **Record outbound calls** (on by default, as before).
- **Accounts:** a role change takes effect at once in open sessions, the REST API session fallback follows password changes too, reset tokens are stored hashed and no longer returned by the API, the e-mailed mobile sign-in link is not offered to accounts with two-factor or single sign-on only, and the 8-character password rule applies on every path.
- **REST API v1** no longer returns conference PINs or a phone's (encrypted) admin password.
- **Extensions without a password** (desk phone without digest auth): their web and mobile accounts could end up with the guessable password `Pass<extension>!` (after the extension's number was changed). They now get a random password, which the web phone and the mobile app also receive.
- **Mobile app sessions:** turning on two-factor authentication ends the account's other sessions, the app's included; a password handed out by the administrator must be changed on the web before the app signs in with it.
- **Sender addresses** in the mail and fax settings must be valid e-mail addresses.
- **Registering trunks with a From domain** register to the trunk's port (a carrier on 5080 was registered to on 5060).
- **Files and PINs:** generated Asterisk files are written 0640; a new night-protection PIN needs 6 digits; a mailbox without a PIN gets a random one instead of the extension number.
- **Privacy:** retention and erasure also remove messages from the voicemail spool; a number shorter than 10 digits matches exactly (as a fragment it matched, and erased, other people's records).
- **Queue log:** the agent's name in the call steps is escaped.
- **Web server:** the server-side folders (`templates`, `config`, `lang`, `docs`, `etc`) and `.md` files are no longer served.
- **Backups:** every update starts with a full backup that is listed on the Backup page (`…-before-update`) and can be restored from there; if it fails, the update does not start. An uploaded dump with triggers, routines or events can be restored; `aipbx-update` prunes only its own backup folders. (The update to this release still runs with the previous updater; the backup is taken from the next update on.)
- A second queue with an existing name gets a clear message instead of a database error.
- **Sound and music-on-hold uploads** ([#164](https://github.com/mahirgul/AiPBX/issues/164)): PHP's upload limit was 2 MB, so a few minutes of music (or a larger plugin package) was refused and the page showed nothing. Uploads may now be up to 64 MB, and a refused file says why. Uploaded WAV, MP3 and other formats are converted for Asterisk as before.

## 1.75.0

- **Callback confirmation:** choose a separate confirmation announcement per queue. It plays after a callback request is saved, then the call ends; failed requests never play the success announcement.
- **Manual queue callbacks:** optionally let callers press 1 while waiting to leave a request using their caller number. Assigned agents see a shared list on the Agent Screen and click Call to ring their own phone first. A completed answered call with any queue agent removes pending requests for the same number, including when the caller rings again; an unanswered call leaves the request pending. Configure a periodic announcement explaining the option. This does not preserve a virtual queue position or call anyone automatically.
- **Complete translations across all 22 languages:** 100% coverage (6219/6219 strings) across all supported portal languages with strict placeholder and markup validation.

## 1.74.0

- **Device-only extensions:** an extension can be a phone without a person (Extensions → **Device only (no portal user)**, off by default) for a lobby, door or meeting-room phone or a shared line. It registers as a SIP phone and is an extension everywhere, but it cannot sign in to the portal or the mobile app by any way, is not listed under System Users and does not appear in chat. An administrator's or your own account cannot be made device only.
- **Users without an extension:** the extension is optional on System Users. Such a user has the portal, but no phone and no chat.
- **A second number on a desk phone:** a **Line** key may carry a device-only extension. The phone registers it as one more account next to the user's own line; calls to it ring on that key and the key calls out from it. Yealink, Snom and Grandstream (accounts 2 to 4, from the vendor's P-value list, not yet confirmed on a phone). Only device-only extensions can be put on a key. The web phone and the mobile app stay on the user's own number.
- **Signed plugin catalog:** the community catalog is used only with a valid Ed25519 signature of the list (`catalog.json.sig`), and a list older than the one in use is refused. Until now the SHA-256 of a package was only as trustworthy as the unsigned list naming it. A refused list is written to the audit log; the last good one stays in use.
- **Docs:** what the WebRTC media path does behind symmetric NAT and on networks that inspect or restrict TLS ([WebRTC & NAT](docs/webrtc-nat.md)); carrier registration and caller reputation for SMS and the Auto Dialer.

## 1.73.5

Fixes for 1.73.0–1.73.4. Updating from 1.72.x is recommended to go straight to this release.

- **Phones can be re-provisioned and restarted again:** since 1.73.0 the portal was no longer allowed to send the SIP NOTIFY for "Resync" and "Reboot" on the Phones page.
- **API v1 click-to-call works again:** `POST /api/v1/calls` was refused by Asterisk since 1.73.0.
- **The portal's Asterisk command list is enforced as intended:** Asterisk matches each allowed command anywhere in what is typed, so 1.73.0's list let a forbidden command through when it contained an allowed phrase. Every entry is now matched from start to end, and a test checks that each command the portal sends is on the list.
- **Plugins with tables no longer turn themselves off:** since 1.73.1 a plugin with a `schema.sql` and a background worker (Auto Dialer) failed on every worker tick, was switched off after five errors and lost its API token, typically right after an update. Existing tables are now recognised without needing extra rights. If Auto Dialer is off after 1.73.1–1.73.4, enable it again under Plugins.
- **Calls without a DID can be routed:** new trunk field **Number for calls without a DID** (Trunks → Inbound call & DID normalization). Before it, AiPBX looks for the dialled number in the `To`, `P-Called-Party-ID` (also `tel:`) and `Diversion` headers and follows the first one with an inbound route, evaluated as-is, after the trunk's DID trim, and after inbound DID normalization rules. A header number without a route is not followed, so a carrier header cannot send a call out through transit routing. 1.73.0–1.73.4 read only `To` and dropped calls whose To header held letters or an unknown number. See [Trunks](docs/trunks.md#calls-without-a-did).
- **Behaviour change kept from 1.73.0, now stated:** when outbound routes exist but all are disabled, outbound calls are off. The first trunk is no longer used as a fallback.
- **Restore:** database migration credentials in an uploaded backup are ignored; the settings key keeps its owner after a restore.
- **Installer:** the progress bar counts the steps in `scripts/install/`, with safe fallback when run through piped curl under `set -euo pipefail`.
- Plugin schema changes and `/etc/asterisk` writes go through the shared privilege helper.

## 1.73.4

- **Robust runtime database credential preservation in restore:** Replaced fragile post-extract shell sed substitution in `aipbx-restore` with pure-Python literal merger `preserve_runtime_db()` using safe atomic replacement via `tempfile.NamedTemporaryFile` (mode 0640 `root:asterisk`), ensuring passwords with special characters (`&`, `/`, `\`, `$`, quotes) are perfectly preserved during untrusted backup restoration. Added regression test coverage.
- **UI style lint fix:** Removed undefined CSS helper class `u-d-block` from Asterisk settings TLS verification hint element, passing all smoke test conventions.

## 1.73.3

- **Harden database user validation & prevent account hijacking from untrusted archives:** Prevented untrusted backup restores in `aipbx-restore` from altering the host system's database runtime credentials (`DB_USER` and `DB_PASS`). Enforced strict reserved-account rejections (`root`, `admin`, `mysql`, `mariadb.sys`, `debian-sys-maint`, `asterisk_odbc`, `asterisk`) in both `aipbx-restore` and the MariaDB installer step (`06-mariadb.sh`).
- **Enforce strict atomic file writing contracts in FileHelper:** Removed non-atomic in-place truncation and flock fallbacks in `FileHelper::writeFile`. When writing to protected `/etc/asterisk` configuration files, `FileHelper` delegates exclusively to `aipbx-priv asterisk-conf write` and fails cleanly without modifying or truncating the target file if the broker fails. Added `FileHelperAtomicTest`.
- **Localization completeness:** Added missing English and Turkish dictionary translations for SIP TLS verification (`asterisk_settings.field_tls_verify_server`, `asterisk_settings.tls_verify_server_help`, `transports.field_verify_server`).

## 1.73.2

- **DDL privilege broker Apache sandbox escape:** Updated `aipbx-priv plugin-schema` to execute transiently via `systemd-run` in system root mount namespace, ensuring Apache's `InaccessiblePaths=-/etc/ai-pbx-migrator.env` sandbox restriction does not block the root privilege broker from accessing migrator credentials during web plugin installations and updates. Added error propagation on plugin schema drop.
- **Atomic configuration write broker for `/etc/asterisk`:** Added `aipbx-priv asterisk-conf write` privilege helper and fallback locking in `FileHelper::writeFile`, allowing unprivileged web processes to safely update `/etc/asterisk/rtp.conf`, `udptl.conf`, and `voicemail.conf` without relaxing directory permissions on `/etc/asterisk` (`0755 root:asterisk`).
- **Restore archive & MariaDB user sanitization:** Hardened `aipbx-restore` to explicitly ignore untrusted `/etc/ai-pbx-migrator.env` archives and strictly validate database user identifiers against `^[A-Za-z0-9_]{1,32}$`.
- **Asterisk CLI permission expansion:** Permitted required operational commands for `www-data` in `cli_permissions.conf` including `moh reload`, `voicemail reload`, `devstate change`, `pjsip set logger`, `module reload`, and `database deltree`.
- **Umask hardening on credentials creation:** Wrapped `/etc/ai-pbx-migrator.env` and `/etc/ai-pbx.env` creation in subshells with `umask 077` to prevent any temporary world-readable permissions during initial file generation.
- **Nginx Stream directive fix & CI workflow paths:** Corrected invalid Nginx stream directive from `ssl_preread_timeout` to `preread_timeout 5s`, surfaced `nginx -t` validation errors during installation, and included `scripts/install/**` in GitHub Actions install test trigger paths.
- **End-to-end SIP TLS server certificate verification:** Added `pjsip_tls_verify_server` setting and `pbx_transports.verify_server` column migration with web UI controls for both standard and custom TLS SIP transports.

## 1.73.1

- **Privileged plugin schema execution via privilege broker:** Fixed an issue in web portal plugin installations and updates where unprivileged web processes (`www-data`) failed to execute plugin `schema.sql` statements due to runtime database DDL restrictions. Unprivileged callers now transparently delegate DDL schema application and table drop operations to `sudo aipbx-priv plugin-schema`, ensuring seamless catalog updates without compromising database privilege isolation.

## 1.73.0

- **Modular installer architecture (`scripts/install/`):** Refactored the monolithic `install.sh` (2,800+ lines) into 15 focused, self-contained step scripts under `scripts/install/` while maintaining full backward-compatibility with remote piped execution (`curl -fsSL ... | sudo bash`) and the `install.sh --upgrade` workflow.
- **Database privilege separation (DDL vs DML):** Separated migrator credentials into `/etc/ai-pbx-migrator.env` (0600 root:root). Hardened runtime portal database access (`/etc/ai-pbx.env`) to DML privileges only (SELECT, INSERT, UPDATE, DELETE). Added `aipbx-priv plugin-schema` broker command and `web/bin/plugin_schema.php` CLI helper for isolated plugin schema migrations.
- **Asterisk CLI whitelisting & socket protection:** Hardened `/etc/asterisk` permissions to `0755 root:asterisk` and installed `/etc/asterisk/cli_permissions.conf` (0640 root:asterisk) with `default_perm = deny`, allowing only whitelisted non-destructive operational commands for `www-data` while blocking `core stop`, `module load`, and shell execution.
- **Edge 443 multiplexer & service sandboxing:** Enforced rate and connection limits (`limit_conn` and `ssl_preread_timeout`) on Nginx Stream 443, configured systemd service sandboxes (`InaccessiblePaths` and `UMask=0027`), secured Composer cache and umask permissions, and enforced TLS certificate verification on SIP trunks.
- **Root log and state isolation:** Added dedicated `aipbx-log-init`, `aipbx-proxy-https`, and `aipbx-system-state` privilege broker commands ensuring all root log and state files cannot be manipulated or hijacked by lower-privileged services.

## 1.72.12

- **Inbound caller name (CNAM) dialplan integration (#159):** Added native `sub-cnam-lookup` hook into inbound trunk dialplans with dynamic `DIALPLAN_EXISTS` evaluation, sub-2s timeout fail-open execution, and caller ID name propagation before call distribution.
- **AI Voicemail transcription lifecycle synchronization:** Subscribed the AI Voicemail plugin to `voicemail.transcribed` instead of preliminary metadata events, guaranteeing completed Whisper speech-to-text transcripts and LLM summaries are reliably captured and displayed.
- **Plugin development security framework & guidelines:** Documented comprehensive security standards (`docs/plugin-development.md`) covering loopback remote address enforcement, private lookup tokens, outbound SSRF prevention on media/webhooks, DNS rebinding mitigations, and database concurrency controls.
- **Caller Name (CNAM) community plugin release (v1.0.0):** Published the official community CNAM plugin in the plugin catalog supporting BulkVS, OpenCNAM, Custom HTTP endpoints, and local extension/phonebook matching with a 30-day query cache to minimize provider lookup costs.

## 1.72.11

- **Security hardening across authentication and credential boundaries:** Fixed a chat authentication token expiry bug where expired tokens were accepted while cached in memory, enforced persistent-only encryption keys in SecretBox to prevent credential loss across service restarts, and closed an outbound dialplan leakage loophole when all configured outbound routes are disabled.
- **Security regression test suites:** Added comprehensive automated regression tests covering token revocation, non-canonical user identifier reuse, secret box key permissions (0600), dialplan isolation, and partial upload cleanup on connection drops.
- **Server CLI and administration guide:** Added dedicated documentation (`docs/cli.md`) covering all native command-line utilities (`aipbx-update`, `aipbx-backup`, `aipbx-restore`, `aipbx-selftest`, `aipbx-cert`, and SSO recovery).
- **BulkVS SMS/MMS provider support:** Added BulkVS to the official community SMS/MMS plugin (v1.2.0) in the plugin catalog with support for outbound messaging and inbound JSON webhooks.

## 1.72.10

- **Cloud STT validation scoping:** Restricted `base_url` and `model` configuration payload attributes strictly to the `openai_compat` provider in Cloud Speech-to-Text services, preserving clean payload schemas for standard providers and ensuring complete test suite compliance.

## 1.72.9

- **Unified tabbed extension modal:** Reorganized the extension edit and create dialog into a modern 5-tab interface (`Basic Settings`, `Call Routing & Forwarding`, `Groups & Pickup`, `Voicemail`, and `Advanced SIP & Media`), adopting the standard portal modal tabs pattern matching trunks and queues.
- **Advanced SIP and RTP media controls for extensions:** Extensions can now configure individual RTP and media parameters directly from the portal, including `direct_media`, `ice_support` (WebRTC / NAT traversal), `media_address` (custom RTP endpoint IP), `media_encryption` (None, SRTP, DTLS), `media_encryption_optimistic`, custom RTP timeout / keepalive intervals, and customized codec priority lists.
- **Queue recording one-way audio stream fix:** Resolved an audio collision in queue recordings where the agent voice stream was silenced while MixMonitor was active, caused by redundant `monitor-format` definitions in Asterisk queue configurations.
- **Registration trunk DID recovery from SIP To header:** Inbound calls arriving on registration trunks via default `s` extension (common with providers like VoIP.ms and Twilio) now parse the original dialed DID from the SIP `To:` header URI, accurately routing calls to configured DID destinations instead of fallback catch-all rules.
- **Early 180 Ringing for queues and ring groups:** Added early `Ringing()` signalling before entering Queues and Ring Groups so external SIP carriers receive timely 180 Ringing indications, avoiding carrier premature dropouts before agents answer.
- **Configurable registration contact user on trunks:** Outbound SIP trunk registrations can now specify an explicit `contact_user` parameter for carriers that require a fixed contact user in REGISTER headers.
- **NAT and audio troubleshooting handbook:** Added comprehensive NAT troubleshooting documentation covering one-way audio diagnostics, RTP symmetric media requirements, and STUN/ICE recommendations.

## 1.72.8

- **Queue supervisor and agent pause consistency:** Agent statuses are now tracked per queue in `/cc-supervisor`, preventing status contamination across queues. Dynamically joining a queue preserves an agent's active pause, and logging out of a single queue does not clear pause state while the agent remains logged into other queues.
- **2FA and forced password reset flow:** Signing in with two-factor authentication now enforces the required password change when `must_reset_password` is set, redirecting directly to the reset screen.
- **Web widgets and external numbers:** Fixed an issue where the destination number of a widget was overwritten by an absent field in the V1 API.
- **Cloud STT and OpenAI-compatible endpoint:** Added `openai_compat` provider support with custom `base_url` and `model` configuration for cloud speech-to-text.
- **Cloud TTS test with unsaved credentials:** The Test button on AI TTS settings now validates against the credentials entered in the form before saving.
- **S3 recordings and voicemails:** Playback on the MyPhone portal and CDR reports now correctly detects recordings stored in S3 buckets.
- **Privacy (KVKK / GDPR) media cleanup:** Data erasure and retention policies now purge faxes (via FaxStorage), call recordings in S3, and archived voicemails.
- **Voicemail inbox count synchronization:** Deleting or marking messages as heard immediately updates the inbox unread counter.
- **Network policy routing rules:** `aipbx-netcfg` now flushes interface-specific ip rules before re-applying, and preserves them during configuration backup and restore.
- **Resent fax files preservation:** `fax_cleanup.sh` avoids removing documents that are still referenced by pending or active resent faxes.
- **PJSIP trunk configuration cleanup:** Prevented duplicate `100rel` entries on endpoints and orphaned T.38 fields.
- **IVR data step DTMF timeout handling:** Dialplan routes empty inputs to the timeout destination, and the service records a timeout status.
- **SPA navigation stability:** Script declarations on MyPhone, Call Center board, conferences, and AI apps now prevent re-declaration errors during dynamic page transitions.

## 1.72.7

- **The update's page test no longer fails on /plugins with the community catalog on.** Creating the catalog's folder warned when it already existed (1.72.5, 1.72.6); the folder is now made only when missing. The page test refuses `@mkdir()` without an `is_dir()` check, as `@` does not hide the warning from it.

## 1.72.6

- **Administrators and queue managers can be queue agents too** (#160). An administrator or a queue manager with an extension now appears on the Agents list of a queue like an agent or a normal user, and gets the Agent Screen once added to one.
- **Certificate region names are checked in DNS and removed when their region is gone.** When the portal's name was in `/etc/hosts` as `127.0.1.1`, `getent` stopped there and the DNS check for region names did not run; DNS is queried directly now, and a region name that was removed is no longer kept when a new one is added.
- **Applying a moved server address on Pending Changes finishes in one click.** Moving the address left the extensions' identify lists waiting for a second Apply; they are written in the same Apply now.
- **The plugin catalog remembers an unreachable GitHub on a fresh server too.** Its folder is made before the empty cache file is written, so `/plugins` does not wait 8 seconds on every visit before the first plugin is installed.

## 1.72.5

- **The one-line install works again** (`curl ... | sudo bash`). 1.72.4's step counter read the script's own file name, which a piped script does not have, and the installer stopped on its first lines. The installer test now runs the start of install.sh from a pipe.
- **Renew now adds new region names to the certificate.** A renewal kept the names the certificate already had, so a SIP name given to a phone region later never arrived; Renew now on the Certificates page makes the certificate again with it, the way it was made (Apache, webroot or Cloudflare DNS). A region name is compared with the portal's name in DNS, not with a loopback line in /etc/hosts.
- **A changed server address also reaches the phones' identify lists** on Apply, and turning on SIP on 443 for a region that already had a name now says to renew the certificate.
- **The last copy buttons work over plain HTTP:** a new user's password, a new API key, the reverse proxy snippets and the meeting link.
- **Safer plugin packages:** files beside the plugin's folder in a zip are left out, a zip with too many entries is refused before it is read, a download stops at its size limit while it arrives, an update puts the old version back if the new one cannot take its place, and a catalog download must hold the version the catalog lists. The catalog list is written whole or not at all.
- **Smaller fixes:** a first nginx list that nginx refuses is emptied instead of left in place, the region form tells an IP address from a name as the server does, and `aipbx-cert` refuses an IPv6 address as the portal's name for Let's Encrypt.

## 1.72.4

- **Turning off SIP over TLS on 443 no longer strands a region's phones.** Their port stayed 443, which only reaches Asterisk while the option is on; it is cleared now and the phones take their transport's port.
- **HTTPS on a region's SIP name reaches the portal.** A browser or a phone fetching its file over HTTPS from the same name was handed to Asterisk; only SIP connections go there now.
- **A region name without DNS no longer costs the portal its certificate.** A region's SIP name joins the Let's Encrypt certificate only once it points where the portal's name points (and at most 98 of them); until then it is left out with a note in the log.
- **Moving to a new server address also moves the public media address.** The preview listed it, but it was not saved.
- **The general SIP server name of desk phones is accepted by Asterisk** like each region's name; changing it waits on Apply.
- **Copy buttons work on a portal opened over plain HTTP** (by IP address on the local network), where the browser has no clipboard access: the text is copied the old way, or you are told to copy it by hand.
- **The Plugins page waits at most 8 seconds for the catalog** once an hour, and no longer on every visit when GitHub cannot be reached. Catalog entries without a version are left out, and a download must hold the plugin asked for.
- **`scripts/check_plugins.py` knows `user_page` and `requires_aipbx`,** so plugins that use them pass.
- **Network settings says where the addresses went:** the PBX's addresses are on PBX Settings → PJSIP & Net and the desk phones' on Provisioning → Regions, with links.
- **Renaming your own account shows at once,** not after the next sign-in. A plugin's user page has its title in your language, and a script posting to it gets JSON back on an error too.
- **Discarding a second address move no longer brings back the first.**
- **Tidier underneath:** 192 texts no code used are gone from all 23 languages; every copy button goes through one helper; pages use only defined styles; the page test also checks the layout's header and footer; the installer counts its own steps; GitHub Actions are pinned to commits; PHPStan 2.3 and PHPUnit 13.4.

## 1.72.3

- **The guides match the portal again.** Addresses that moved to PBX Settings → PJSIP & Net and Provisioning → Regions, the firewall's common and per-card rules, Fax Mail settings, the number a fax goes out with, the fax tone times and how an update checks itself and rolls back are described as they are now, and menu paths that changed are corrected. New guides: Extensions (with each extension's SIP settings) and PBX Settings (every tab); adding users and the `admin` account are explained.
- **Help texts point to the right page.** Five texts (TFTP, phone logs, transports) still sent you to the provisioning or network settings for the allowed networks and the public address; they name Provisioning → Regions and PBX Settings now.
- **Every language is complete again.** The texts added since 1.71.0 (SIP over TLS on 443, the plugin catalog, copying a SIP password, deleting the admin account) were English in the other 22 languages.

## 1.72.2

- **The update's page test no longer fails on /plugins.** With the community catalog on, PHP 8.5 warned that `curl_close()` is deprecated, and the test after the update reported it as an error (the update itself had gone through). The call did nothing since PHP 8.0 and is gone everywhere (webhooks, captcha, AI services, the IVR data step); the page test now refuses it in the code.
- **A tidier installer.** The AiPBX logo at the start, a box with the server and folders, a progress bar with the step number (3/13), ✔ ⚠ ℹ ✖ marks in their colours, and the result in boxes with how long it took. Colours only on a terminal (not in a log file or with NO_COLOR), plain ASCII without a UTF-8 locale; the messages' words are unchanged.

## 1.72.1

- **The installer's admin account can be renamed and deleted** (#156), like any other administrator: the user name is no longer locked, and Delete shows on every account but your own. The last active administrator still cannot be deleted.
- **A fax goes out with the fax account's own number** (#157). The External Call CID of a fax extension was ignored when the trunk had its own outbound number, as a fax sent from the portal did not carry it to the route; it now beats the trunk's number as on a phone call.
- **The menu button sits by the menu and the portal opens with the menu open.** A closed menu is remembered for the browser session only (it was kept for a year, so every page opened closed with the arrow pointing right), and the button moved from 32 to 12 pixels off the menu's edge.

## 1.72.0

- **Community plugins from the catalog, without a .zip** (#152). A switch on Integrations → Plugins lists the community plugins of github.com/mahirgul/aipbx-plugins there; Install and, when a newer version is out, Update fetch the plugin, check it against the catalog's SHA-256 and install it like an upload. Off by default, as it installs code from the internet.
- **A plugin can name the AiPBX it needs.** `"requires_aipbx": "1.71.0"` in plugin.json: an older AiPBX refuses it with that message instead of failing later.

## 1.71.1

- **SIP over TLS on port 443 works when set in the portal.** Saving a region wrote nginx's lists from inside Apache's sandbox, where /etc/nginx is read-only, and the failure went unnoticed: the phones' connections still went to the TURN server. The lists now live in /etc/nginx/aipbx-sip443/, the one folder there the portal may write, a failed write shows an error, and the update writes them again from the regions already saved.
- **Copy a SIP password from the Extensions table** without showing it.

## 1.71.0

- **SIP over TLS on port 443 for a phone region**, for networks that let TLS out only on 443. Its phones get TLS and port 443, and nginx on 443 hands them to Asterisk by the region's own SIP server name (sip1.example.com, sip2.example.com beside the portal's name), so browsers keep TURN on 443; a region without a name of its own lists its phones' addresses instead. Let's Encrypt puts the regions' names on the one certificate.
- **Plugins can give users a page.** A plugin's `user_page` is opened at /apps/<plugin> by the signed-in users it chooses, with its own line in the menu; until now plugin pages were for administrators only. The SMS/MMS plugin (#152) uses it.
- **A region's own SIP server name is accepted by Asterisk.** Phones that used a name other than the server's own were not recognised; the regions' names now join the names an extension answers to (on Apply).

## 1.70.0

- **One look across the portal.** Tabs join the page below them on every screen, and My Phone's are real tabs now. Row buttons are one size, and Save sits at the end of a form on the right, as in a window.
- **Things that had no style now have one.** Message boxes, muted text, spacing and form columns were used on many pages with no rule behind them. Custom Dialplan, Security and Teams windows use the same window as the rest.
- **Dark theme.** Pages that used undefined colours fell back to light boxes; they follow the theme now.
- **Every page title looks the same.** A blue bar on the card's edge, a soft icon tile and the same size, on all pages. On pages with tabs, one card now holds the title, the tabs and the content.
- **Help works one way.** Every page opens its explanation with the "?" button; none stays open, and intro text moved into it.
- **Buttons have one size per place:** titles 32, forms and windows 36, table rows 28. In a title only help, refresh, back and full screen are icons; all others have text.
- **Inside the pages:** about 830 inline styles became shared classes on one scale of sizes, so small differences in spacing and text are gone. Columns stack on a phone.
- **For developers:** `uiPageHeader()` and `uiHelpBoxOpen()` draw titles and help, the page test refuses own versions, and `components.css` is split into `assets/css/ui/`.
- **`/ui-kit`** shows the shared parts on one page for administrators, and the page test refuses the old markup.
- **Phone addresses with the regions.** The general addresses desk phones are given (SIP server, proxy, files, syslog, NTP) and the allowed networks moved from Network settings to Provisioning → Regions, above the regions that start from them; a region's own value still wins. Network settings keeps only the server's own addresses.
- **Fixes found in review.** The 403, blocked and database-down pages asked for a stylesheet that no longer exists; they load the shared ones now. My Phone closed one block too many, which pushed its QR window and the footer out of the page. IVR data steps show their three branches side by side again. Status badges on My Phone, Security, Privacy and Chat stand by the title, and the help button sits with the actions.
- **Safer underneath.** symfony/config and symfony/filesystem 8.1.11 (two advisories; Phinx uses them during updates). The page test now checks that every view closes its blocks, that every u-* class exists, that badges stay by the title and that every /assets/ file named exists; CI also checks dependency advisories and JavaScript syntax.
- **PBX addresses on PBX Settings → PJSIP.** The server's address, the public and media addresses and the local networks moved there from Network settings, next to the other PJSIP settings; Save puts them on Apply as before.
- **A changed server address waits on Apply.** When the server's IP changed outside the portal (a new DHCP lease, a cloned VM), the move of everything that still holds the old address is put on the Apply page by itself, naming what it changes; Apply does it, or Discard keeps the old address. The "Apply the new address" form is gone. The move also failed on a database error after a network card's address was confirmed; it works again.
- **Firewall: common rules and an off switch.** A Common tab holds the rules every network card uses (virtual interfaces with rules of their own, such as a VPN, keep only those); adding, removing or turning one off there applies to all cards, and a card button closes a common rule on that card only. A card's own tab shows only what differs on it: its own rules and the common ones closed there. Every rule can be turned off and on again without deleting it (a custom rule can only be removed). The add form sits in the tab it applies to.
- **Sounds, My Phone and Privacy like the other tabbed pages.** One card holds the page title, the tabs and their content, as on Time Plan; Sounds had its tabs above the title, and My Phone and Privacy had them outside the title card. On Inbound and Outbound Normalization the filter tabs and their table share one card, and Inbound keeps its country presets in the title card like Outbound.
- **One table for every page.** The 101 tables of the portal come from one helper (uiTableOpen/uiTableClose): the same frame, font and borders everywhere, and a column only some users see is one line. The page writes only its rows; the page test refuses a hand-written table.
- **Inbound normalization can be turned off.** Like Outbound, a switch on the Inbound Normalization page stops every rule at once and keeps them; Apply puts it into the dialplan. Both pages draw the switch from one shared row.
- **My Phone and Chat use the shared tabs.** My Phone's tabs switch through the shared tab code (it remembers the tab in the address and for the next visit as before); Chat's Chats / Directory selector is the shared tab row. Their own tab code and styles are gone.
- **Fax detection listens 10 seconds by default** on a voice route that also takes faxes (was 5): some fax machines start their tone late and the call went on to the voice destination first (#153). Routes keep the time already set on them.
- **Trunks listen for a fax tone 10 seconds (was 30)** (#153). Later the call is in a ring group, queue or IVR, where Asterisk has nowhere to send a fax and the caller's fax machine rang people's phones. Trunks on the old default move to 10 with the update and wait on Apply.
- **Send Fax tells who has no fax number** (#154). A user with no fax number saw their phone extension as the sender and got "Sender extension is required" on Send; the page now says an administrator can give them one under Fax Units, and Send is off.

---

### Archive & Previous Series
- Earlier release histories (1.0 – 1.61) are preserved in [GitHub Releases](https://github.com/mahirgul/AiPBX/releases) and git release tags.

