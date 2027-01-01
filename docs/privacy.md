# GDPR, KVKK & Global Data Privacy (`/privacy`)

**Security → GDPR & Data Privacy** (displayed as **KVKK ve Veri Gizliliği** when the portal language is set to Turkish) provides built-in, **100% optional** telecommunications privacy and compliance tools.

All rules are **Off by default** on fresh installations. Administrators can keep everything disabled, enable only specific features, or apply a pre-configured regulatory preset in one click.

---

## 1. Global Regulatory Presets

| Preset | Target Standard | Default Behaviour when Applied |
|--------|-----------------|--------------------------------|
| **Off / Custom** | Default (no rules enforced) | All disclosures, beeps, auto-purge, and AI locks disabled |
| **KVKK (TR — 6698)** | Turkey Law No. 6698 & BTK | Pre-call Opt-Out (`9`), 180d recordings, 730d CDR anonymization |
| **EU / UK GDPR** | EU 2016/679, UK GDPR & ePrivacy | Explicit Opt-In (`1`), 90d recordings, 365d CDR anonymization |
| **US CCPA / Two-Party & FCC** | CIPA, CCPA/CPRA, 47 CFR § 64.1200 | Explicit Opt-In (`1`) + 15s periodic recording beep (`MixMonitor B(15)`) |
| **HIPAA (Healthcare)** | Protected Health Information (PHI) | Disclosure notice, 15s beep, 90d retention, **Cloud AI Lock enabled** |
| **PCI-DSS v4.0** | Call center payment card safety | Pre-call Opt-Out (`9`), agent pause/resume, **Cloud AI Lock enabled** |
| **LGPD / PIPEDA / POPIA / PDPA** | Brazil, Canada, South Africa, Singapore, Australia | Explicit Opt-In (`1`) + 15s periodic beep, 180d recordings |

---

## 2. Pre-Call Disclosure, Consent & Periodic Beep

When enabled on inbound DID routes (`[sub-privacy-consent]` in `extensions_inbound.conf`):

- **Disclosure Announcement Only (`notice`):** Plays the selected announcement sound before routing the call.
- **Opt-Out Key (`optout`):** Plays the announcement and listens for the opt-out digit (default `9`). If pressed, Asterisk sets `__PRIVACY_NO_RECORD=1` across all child channels, skips `MixMonitor` in the DID route, Queue, and Ring Group, and tags `CDR(accountcode)=PRIVACY_OPTOUT`.
- **Explicit Consent Opt-In (`optin`):** Sets `__PRIVACY_NO_RECORD=1` by default and only enables recording (`__PRIVACY_NO_RECORD=0`) if the caller presses the consent key (default `1`).
- **FCC Periodic Recording Beep (`recording_beep_sec`):** Passes `,B(15)` (or `,B(30)`) to `MixMonitor` so a subtle periodic beep is played every N seconds while a call is being recorded. It applies to every recording: inbound routes, queues, ring groups and outbound calls.
- **Record outbound calls:** on by default. Switched off, calls that leave through a trunk are not recorded at all. An inbound call that is forwarded out keeps the caller's opt-out (`PRIVACY_NO_RECORD`), so it is not recorded either.

---

## 3. Data Retention & Automated Nightly Purge

When **Enable automated nightly data retention purge** is checked, `/etc/cron.d/aipbx` runs `php /usr/local/bin/privacy_purge.php` every night at 03:45 (or on demand via **Run Purge Policy Now**):

- Deletes call recording audio files (`/var/spool/asterisk/monitor/*`) older than N days, with their transcripts and summaries (`cdr_ai`)
- Deletes voicemail archives and AI transcripts older than N days, and the voicemail messages themselves (`INBOX`, `Old`, `Urgent` of every mailbox), whether they were listened to or not
- Deletes fax logs and spool files older than N days
- The local AI service keeps a short call log for troubleshooting (AI → AI Agent → *Recent AI calls*): caller number, how the call ended, timing, what the caller said and what went wrong, for the newest 300 calls and at most 7 days, in `/var/lib/aipbx-ai/call-log.jsonl`. It is independent of the retention setting; deleting the file clears it. Error texts have keys and tokens removed. Admin only.
- Deletes chat messages older than N days
- Anonymizes expired CDR rows across both `asteriskcdr` (Asterisk ODBC runtime) and `cdrs` (`src = 'REDACTED'`, `dst = 'REDACTED'`, `clid = 'REDACTED'`) so call volume statistics remain intact without retaining personal phone numbers (or deletes expired CDR rows if configured)

---

## 4. Subject Access Request (SAR) & Right to Erasure

Searching a phone number or extension lists all matching CDRs (across `asteriskcdr` and `cdrs`), audio recordings, voicemails, faxes, and SIP signaling rows.

**How a number matches.** A full number (10 digits or more) matches by its last ten digits, so `0532…`, `+90532…` and `90532…` are one person. A shorter number (an extension, a short code) matches only exactly. Before 1.76.0 it matched as a fragment anywhere, and an erasure for `212` removed other people's records too. The erasure also removes the person's voicemail messages from the spool (their own mailbox and the messages they left).


- **Export SAR Data Package (JSON):** Downloads a structured JSON archive for KVKK Art. 11 / GDPR Art. 15 & 20 requests and logs `PRIVACY_SAR_EXPORT` in the Audit Log.
- **Execute Right to Erasure:** Permanently deletes matching audio recordings (and their transcripts), voicemails, faxes, and signaling events, anonymizes matching CDR entries as `REDACTED`, and records an immutable `PRIVACY_ERASURE` certificate in the Audit Log.

---

## 5. Live AGI/AI PII Redaction & Cross-Border Cloud AI Lock

- **Live Transcript PII / Payment Card Masking:** When PCI-DSS pause/resume or a strict privacy preset (`pci_dss`, `gdpr`, `kvkk`, `hipaa`) is active, `PrivacyService::redactTranscriptPii()` automatically masks Luhn-validated payment card numbers (13–19 digits → `[REDACTED-CARD]`), CVV/CVC sequences (`[REDACTED-CVV]`), and 11-digit National IDs (`[REDACTED-ID]`) in live AGI voice transcripts and voicemail transcriptions before database storage or external LLM synthesis.
- **Cross-Border Cloud AI Lock:** Enable **Lock outbound Cloud AI services**, save, then select **Apply** to update the AI call configuration. For new calls, the built-in agent's cloud STT, LLM and TTS are unavailable, and Realtime cannot connect. The call goes to the target selected under **If the AI cannot answer**. Plan for that target before enabling the lock.
- **Local processing:** Local TTS voices (EMA Lightning, TinyVoca, Piper, Kokoro), local STT (**TinyASR** via isolated `aipbx-tinyasr`), and optional Silero VAD / Smart Turn detectors keep running entirely on-premise even when the Cloud AI lock is active. Language models (LLM) require either a self-hosted local OpenAI-compatible server (e.g., Ollama) or Cloud AI when unlocked.
- **Speech data:** A Cascade agent using Deepgram can send its transfer target and knowledge base names as recognition hints with the audio. The cloud lock disables this request for new calls after Apply. This setting governs the application's AI provider selection. Firewall rules control general network egress.

---

## 6. Mobile Push Relay Opt-In & Payload Privacy Mode (`/push-settings`)

- **Opt-in by default on fresh installations:** New AiPBX installations start with external mobile push notifications **disabled** (`push_enabled = 0`, `push_provider = none`, `push_apns_mode = none`), so no call, chat, or voicemail metadata is sent to `push.aipbx.bid`, Google FCM, Apple APNs, or browser Web Push endpoints without explicit administrator consent. Existing upgraded installations keep their saved push configuration intact.
- **Explicit one-click opt-in or self-hosted/direct keys:** On **Admin → Mobile Notifications (`/push-settings`)**, administrators can opt in to the open-source, stateless **AiPBX Push Relay** (`push.aipbx.bid`), point to their own self-hosted `AiPBX-push-relay` instance, configure direct Firebase (FCM HTTP v1) / Apple APNs (`.p8`) keys, or keep push disabled (Layer 0 persistent WSS only).
- **Payload Privacy Mode (`push_privacy_mode`):** Available for all push transports (Relay, Direct FCM, Direct APNs, and Web Push). When enabled, `PushPayloadSanitizer` enforces an allowlist on every outbound notification before it leaves the PBX:
  - **Incoming calls:** Sends only a generic wake-up signal (`action: incoming_call`, `timestamp`, optional `video`) — caller ID and caller name are omitted and delivered directly from your PBX over encrypted SIP/WSS once the app wakes.
  - **Internal & external chats:** Strips sender names, extension numbers, group titles, customer phone numbers/thread IDs, and message previews; sends only a generic `"AiPBX — New message"` alert with the unread badge count.
  - **Voicemails:** Strips caller number, duration, and AI transcription/summary text; sends only a generic `"AiPBX — New voicemail"` alert with unread count.


