# Roadmap

Active and upcoming work for AiPBX. Live sprint/board tracking lives on the
[AiPBX Roadmap GitHub Project](https://github.com/users/mahirgul/projects/1);
[issues](https://github.com/mahirgul/AiPBX/issues) hold the discussion of each item.
Historical wave design notes (Waves 1–3, items #1–#15, early model measurements) are archived in
[roadmap-archive.md](roadmap-archive.md).

## Active & Upcoming Work

### Security & Enterprise
- **PBX MCP server (`pbx-mcp`):** Validate the [OAuth connection and approval workflow](pbx-mcp.md) with hosted MCP clients, evaluate additional configuration proposals, and consider scoped privilege separation if remote MCP exposure expands.
- **Isolated plugin UI decoupling:** Separate custom `admin/page.php` UI fragments of isolated plugins more cleanly from the main PHP process ([Plugin Isolation](plugin-isolation.md)).
- **SSO / Keycloak verification:** Verify Red Hat SSO / Keycloak against the existing OIDC and SAML plugins ([SSO & Directory Sync](sso.md)).

### Platform & Operations
- **Multi-tenant hosting in Incus/LXD containers:** Remove remaining hardcoded port `5060` assumptions (`QrLoginService`, `FirewallService`, `install.sh`, My Phone text, NEC template), add a per-customer provisioning script with port blocks, and build the host-level super-admin page ([Incus/LXD guide](incus-lxd.md)).
- **Per-domain Apply of pending changes (`#120`):** Allow applying pending changes for a single domain instead of all domains at once.
- **Remote archive destinations (additional providers):** Managed SFTP is shipped ([File storage](file-storage.md)); Google Cloud Storage, SharePoint, and FTPS remain open candidates.

### Voice AI & Telephony
- **Turkish call evaluation baseline:** Run the [Turkish call evaluation](ai-apps.md#turkish-call-evaluation) on the demo with Cascade and Realtime agents and record baseline destination accuracy, barge-in handling, and response latency.
- **Outbound appointment confirmation calls:** Extend the shipped `pbx_appointments` / `AppointmentService` tools with automated outbound confirmation calls.
- **Trunk monthly limits & queue log extras:** Monthly minutes/cost limits per trunk, custom lines in queue log, and shared contacts in mobile apps.
- **Remote TTS server (`nefes-0.5`):** Optional remote GPU TTS engine for announcements.
- **Visual IVR editor (`#16`):** Interactive editing on top of the existing read-only IVR Call Flow tree.

### Code Maintenance & Simplification
- Follow the [code simplification plan](code-simplification.md) and **Boy Scout Rule** (incremental decomposition when touching large files — no big-bang rewrites).
- Audit remaining Community plugin views in [AiPBX-plugins](https://github.com/mahirgul/aipbx-plugins/blob/main/ROADMAP.md) against `/ui-kit` and `scripts/check_plugins.py`, and keep `AiPBX-Android` / `AiPBX-ios` `aipbx-sip-core.js` byte-for-byte synced.

## Proposals & Research
- **Unify OpenStage / OpenScape provisioning:** Pilot via the community WPI plugin.
- **ClientFence SIP order API (`#167`):** Evaluate automatic per-order Apply without disturbing unrelated pending changes and account-preserving key rotation.
- **Optional QUIC gateway integration:** Revisit once the gateway passes two-way Asterisk calls and Android pilot testing.
- **PBX as a mail server:** Better suited as an optional community plugin due to port 25 / IP reputation surface.

## Engineering Policy
- **Stabilization cadence:** After major feature waves, prioritize stability, upgrade-path safety (`scripts/test_upgrade_path.sh`), and UI simplification.
- **Pre-release gate:** Always run `bash scripts/pre_release_check.sh` and follow [RELEASE_CHECKLIST.md](RELEASE_CHECKLIST.md) before tagging.

## Recently Delivered (Summary)

| Area | Highlights & Guide |
| --- | --- |
| **Portal UX & Dashboards** | Unified `aipbx-ui-standard`, customizable masonry multi-column layouts (`CardGridLayout`) for `/cc-agent`, `/cc-board`, and `/dashboard`, icon-only tooltip headers, external favorite numbers across `/cc-agent` & `/contacts`, and theme slot framing ([Portal](portal.md)) |
| **Security & Isolation** | Per-plugin `systemd` + Unix socket isolation (`DynamicUser=yes`, `outbound_public`), native Asterisk PJSIP ACL (`res_pjsip_acl`), optional Post-Quantum Cryptography (`X25519MLKEM768`, `age`), scheduled-task DB views, and STRIDE-A hardening ([Plugin Isolation](plugin-isolation.md), [PQC](post-quantum-cryptography.md), [Security](security.md)) |
| **High Availability & Network** | Active/Standby HA (`aipbx-ha`, VRRP VIP), rollback-guarded IP/gateway/DNS changes (`aipbx-netcfg`) with live countdown & `aipbx-readdress`, reverse proxy & Cloudflare DNS-01 ([HA](high-availability.md), [Network settings](network-settings.md)) |
| **Voice AI & Appointments** | Multi-turn dialogue + tool calling, Deepgram streaming STT (`speech_final` / `UtteranceEnd`), barge-in, multi-assistant hand-over, `pbx_appointments` clash-guarded booking tools, Auto-QA, and searchable CDR transcripts ([AI Apps](ai-apps.md)) |
| **Chat, Video & Web Widget** | Group voice/video calls from chat (web, Android, iOS) with participant limits, message/attachment deletion with audit log (`#15`), website call widget with office hours & WordPress plugin v1.3.0 (`#14`), ConfBridge SFU video meetings ([Web widgets](web-widgets.md), [Video calls](video-calls.md)) |
| **Enterprise & PBX Operations** | Entra ID & LDAP Directory Sync, MSSQL external DBs, Managed SFTP archive, Paging/Intercom, Voicemail Blast, Day/Night BLF, Queue Priorities, Outbound PINs, Wake-up calls, auto-updates (`#190`), and large-file modularization ([Directory Sync](sso.md), [Code simplification](code-simplification.md)) |
