# AI PBX — System Architecture & Design Specification

**AI PBX** is an open-source, enterprise-grade IP PBX and Unified Communications platform integrating:
- **Asterisk 22** as the real-time VoIP & WebRTC telephony engine
- **Nginx / Apache 2.4** as the high-concurrency ingress, TLS termination, and WebSocket multiplexing layer
- **PHP 8.5 MVC** as the strictly layered, secure administration and self-service management portal
- **Go** as the lightweight, high-performance instant messaging WebSocket service
- **Mobile Clients (Android Kotlin / iOS SwiftUI & CallKit)** with WebRTC calling and push wakeup
- **Python AI Service (`aipbx-ai`) & Local STT Worker (`aipbx-tinyasr`)** for Local AI (EMA Lightning, TinyVoca, Piper, Kokoro TTS; isolated GPL-3.0 TinyASR 75-language local STT; Silero VAD / Smart Turn detection) and Realtime / Cascade AI Voice Agents
- **coturn** for enterprise-grade STUN/TURN NAT traversal

---

## 1. High-Level System Architecture

```
┌─────────────────────────────────────────────────────────────────────────────────────────┐
│                                      CLIENT LAYER                                       │
│   ┌───────────────────────────────┐               ┌─────────────────────────────────┐   │
│   │  Mobile Apps (Android & iOS)  │               │      Web Browser Client         │   │
│   │    (Kotlin / Swift + WebRTC)  │               │   (WebRTC Softphone + Portal)   │   │
│   └───────────────┬───────────────┘               └────────────────┬────────────────┘   │
└───────────────────┼────────────────────────────────────────────────┼────────────────────┘
                    │ HTTPS / WSS / TURNS                            │ HTTPS / WSS / TURNS
                    ▼                                                ▼
┌─────────────────────────────────────────────────────────────────────────────────────────┐
│                   EDGE INGRESS: NGINX PORT 443 ALPN MULTIPLEXER                         │
│   Nginx TCP Stream module with ssl_preread on (Non-decrypting transparent proxy)       │
│   Evaluates ClientHello Application-Layer Protocol Negotiation (ALPN):                  │
│                                                                                         │
│   ├── [ ALPN Present ] (http/1.1, h2 from Web Browsers, Mobile Apps, REST API)          │
│   │     └──► Streamed directly to Apache 2.4 (127.0.0.1:8443)                           │
│   │                                                                                     │
│   ├── [ ALPN Empty / None ] (WebRTC TURNS media relay behind restrictive firewalls)     │
│   │     └──► coturn TURNS via a PROXY-stripping relay (127.0.0.1:15349 ──► 5349)        │
│   │                                                                                     │
│   └── [ SNI = a phone region's name, or no ALPN from its addresses ] (desk phones)      │
│         └──► Asterisk SIP-TLS via a relay socket (/run/aipbx-sip443.sock ──► 5061)      │
└───────────────────────────────────┬────────────────────────────────┬────────────────────┘
                                    │                                │
                     [ ALPN Present ]                                [ No ALPN ]
                                    ▼                                │
┌───────────────────────────────────────────────────────┐            │
│          APPLICATION & WEBSOCKET PROXY TIER           │            │
│  Apache 2.4 (127.0.0.1:8443 with TLS Termination)     │            │
│   ├── /                 ──► PHP 8 MVC Web Portal      │            │
│   ├── /ws               ──► Asterisk WebRTC (8088/ws) │            │
│   └── /chat/ws          ──► Go Messaging (8086/ws)    │            │
│                                                       │            │
│  Port 80: HTTP Redirect & Certbot ACME HTTP-01 Pass   │            │
└──────────┬────────────────────────┬───────────────────┘            │
           │                        │                                │
           ▼                        ▼                                ▼
┌─────────────────────┐  ┌─────────────────────┐          ┌─────────────────────┐
│     PHP 8 MVC       │  │     Asterisk 22     │          │       coturn        │
│     Web Portal      │  │     VoIP Engine     │          │     TURN / STUN     │
│     (Runtime)       │  │  (PJSIP/WebRTC/ARI) │          │     (Port 5349)     │
└──────────┬──────────┘  └──────────┬──────────┘          └─────────────────────┘
           │                        │
           │    AMI (Port 5038)     │
           ├────────────────────────┘
           │
           ▼
┌─────────────────────────────────────────────────────────────────────────────────────────┐
│                                       DATA LAYER                                        │
│  MariaDB 11 (utf8mb4_unicode_ci)                                                        │
│   ├── aipbx_portal   (Runtime DML: SELECT, INSERT, UPDATE, DELETE)                      │
│   └── aipbx_migrator (Phinx DDL: Database Schema Migrations)                            │
└─────────────────────────────────────────────────────────────────────────────────────────┘
```

---

## 2. Ingress & Reverse Proxy Tier (Nginx ALPN Multiplexer + Apache Backend)

The system deploys **Nginx at the edge on Port 443** (or a custom portal HTTPS port managed via `/etc/nginx/aipbx-stream.d/portal-port.conf`) paired with **Apache 2.4 on Port 8443** (and Port 80 for HTTP/ACME verification).

### 2.1 The Core Challenge: Sharing Port 443 between Web & WebRTC TURNS
In enterprise, hospital, and university environments, corporate firewalls strictly block all outbound UDP traffic as well as non-standard TCP ports, permitting only **Port 80** and **Port 443**.
- WebRTC clients inside these restrictive networks cannot establish peer-to-peer audio or reach standard STUN/TURN ports (`3478`, `5349`).
- Therefore, the TURN server (**coturn**) **MUST be reachable over TLS on Port 443 (TURNS)** to relay audio packets through corporate firewalls.
- Simultaneously, the HTTPS Web Portal, Asterisk WebRTC SIP WebSocket (`/ws`), and Go Chat WebSocket (`/chat/ws`) **must ALSO be accessible on Port 443** (or the custom configured portal HTTPS port).

### 2.2 The Solution: Nginx TCP Stream with ALPN Pre-Read (`ssl_preread on`)
Nginx is deployed as a transparent L4 TCP stream router on Port 443 (with configurable listeners via `/etc/nginx/aipbx-stream.d/portal-port.conf` and `preread_buffer_size 32k;` in `/etc/nginx/aipbx-stream.d/10-tls-preread.conf` so large post-quantum hybrid `ClientHello` packets parse cleanly):
1. When an incoming TLS connection arrives on port 443, Nginx parses the initial TLS `ClientHello` packet using `ssl_preread on;` **without decrypting or terminating TLS**.
2. **ALPN Inspection**:
   - **Web Browsers & Mobile HTTPS/WSS Clients** always advertise ALPN protocols (e.g. `http/1.1` or `h2`). Nginx matches this and forwards the raw TLS stream to **Apache 2.4 on `127.0.0.1:8443`**.
   - **WebRTC TURNS Clients** (browsers, the apps) send no ALPN (`""`); RFC 7443 TURN clients announce `stun.turn`. Both go to **coturn** through a local relay on `127.0.0.1:15349` that strips the PROXY protocol header coturn cannot parse.
3. **No Decryption at the Edge**: Nginx never decrypts TLS. Apache and coturn terminate it with the same certificate (`/etc/ssl/aipbx/active.*`, copied to coturn and Asterisk by `aipbx-cert`; see [docs/certificates.md](docs/certificates.md)).
4. **Real Client Address**: Nginx sends a PROXY protocol header (`proxy_protocol on`); Apache reads it with `RemoteIPProxyProtocol On`, so login throttling, fail2ban and audit logs see the client, not `127.0.0.1`.

```nginx
# /etc/nginx/aipbx-stream.conf (written by install.sh)
stream {
    map $ssl_preread_alpn_protocols $aipbx_backend {
        default      127.0.0.1:8443;    # Web portal, WebRTC /ws, chat /chat/ws (Apache)
        ""           127.0.0.1:15349;   # TURNS from browsers and the apps (no ALPN)
        ~stun\.turn  127.0.0.1:15349;   # RFC 7443 TURN clients
    }

    server {
        listen 443;
        listen [::]:443;
        ssl_preread on;
        proxy_pass $aipbx_backend;
        proxy_protocol on;
        proxy_timeout 3600s;
        proxy_connect_timeout 5s;
    }

    server {                            # coturn cannot read the PROXY header
        listen 127.0.0.1:15349 proxy_protocol;
        proxy_pass 127.0.0.1:5349;
        proxy_timeout 3600s;
    }
}
```

### 2.3 Port 80 and Let's Encrypt ACME HTTP-01 Challenge Handling
Apache listens on Port 80 (`*:80`):
- All general web traffic is permanently 301-redirected to `https://%{HTTP_HOST}%{REQUEST_URI}`.
- Crucially, `/.well-known/acme-challenge/` requests from Certbot / Let's Encrypt are **exempted from HTTPS redirect**:
  ```apache
  RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/
  RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [END,NE,R=permanent]
  ```
  *Rationale:* Let's Encrypt's automated validation bot does not send ALPN. If port 80 redirected ACME challenges to port 443, Nginx would misroute the validation traffic to coturn, causing SSL certificate renewals to fail. Serving ACME HTTP-01 directly over port 80 guarantees automated, uninterrupted certificate renewals.

### 2.4 Apache 2.4 Application & WebSocket Proxy Layer (127.0.0.1:8443)
Apache terminates TLS and acts as the internal application multiplexer:
- **Web Portal**: Executes PHP 8 via `libapache2-mod-php` or PHP-FPM.
- **Asterisk WebRTC SIP (`/ws`)**: Proxied via `mod_proxy_wstunnel` to `ws://127.0.0.1:8088/ws` with `timeout=3600`.
- **Go Chat Hub (`/chat/ws`)**: Proxied via `mod_proxy_wstunnel` to `ws://127.0.0.1:8086/ws` with `timeout=3600 keepalive=On`.

---

## 3. VoIP & Telephony Engine (Asterisk 22)

### 3.1 PJSIP Architecture
- Modular configuration managed under `/etc/asterisk/pbx/`:
  - `endpoints.conf`: Dynamic SIP extensions and WebRTC endpoints.
  - `transports.conf`: UDP (5060), TCP (5060), and WebSocket (`transport-ws` on 8088).
  - `aors.conf`: Address-of-Record definitions with multi-device registration support.
  - `auths.conf`: User authentication credentials.

### 3.2 Dual-Endpoint Extension Model
Each PBX user is allocated a twin-endpoint structure:
1. **Physical Desk Phone (`{ext}-sip`)**: Standard SIP over UDP/TCP port 5060.
2. **WebRTC & Mobile Client (`{ext}-webrtc`)**: WebRTC with DTLS-SRTP, ICE, and Opus audio over WSS `/ws`.

Both endpoints share the same user extension number via Asterisk ring groups or simultaneous dialing (`PJSIP/1001-sip&PJSIP/1001-webrtc`).

### 3.3 Media & Audio Pipelines
- **Codecs**: Opus (48kHz WebRTC HD voice), G.722 (wideband), G.711 A-law/U-law (PSTN compatibility).
- **Faxing**: SpanDSP integration (`res_fax_spandsp`) with T.38 gateway and fallback to inband G.711 audio faxing.
- **RTP Port Allocation**: Dedicated UDP range `10000-20000` with strict symmetrical RTP (`rtp_symmetric=yes`) to ensure two-way audio through corporate firewalls.

### 3.4 In-Band Disconnect Supervision
Legacy and analog trunks frequently fail to issue out-of-band signaling (e.g. SIP BYE / ISDN release) when remote callers hang up. To prevent channels from lingering indefinitely in IVR or queue loops:
- Wrapper dialplan context `[from-trunk-kapanma-tonu]` activates Asterisk cadence-based busy tone detection:
  ```ini
  same => n,Set(TONE_DETECT(0,,bg(kapanma-tonu,s,1))=)
  ```
- Upon detecting regular busy cadence, execution branches immediately to `[kapanma-tonu]`, issuing a clean `Hangup()` and releasing all allocated bridges.

### 3.5 Dynamic Star Code Execution Engine
Asterisk feature codes (*81 queue login, *80 queue logout, *60 DND, *72 forward) interface directly with the database and live channels without requiring full dialplan regenerations:
- `System(/usr/local/bin/feature_code_action.php ...)` asynchronously applies state changes to live Asterisk queues (`QueueHelper::setMembership`) and MariaDB.
- Provides immediate audio verification (`queue-agentlogin-success` / double confirmation beeps).
- Queue transfers implement bridge-traversal caller preservation (`findCallerChannelForAgent`), ensuring attended transfers redirect the caller channel rather than dropping the caller when separating the agent leg.

---

## 4. Web Management Portal (PHP 8 MVC)

### 4.1 Architectural Pattern
- **Strict Layered MVC**:
  - `Controllers`: HTTP request handling, input sanitization, and view rendering.
  - `Services`: Business logic (Asterisk config generator, CDR billing calculators, Brand management).
  - `Repositories`: Clean database abstraction using PDO with prepared statements.
  - `Models / Entities`: Domain representations.

### 4.2 Asterisk Synchronization & Rollback
- Changes made in the portal are saved to the database and listed as pending (`sys_pending_sync`, grouped by domain: extensions, trunks, inbound/outbound dialplan, queues, …).
- **Apply** runs the generator of each pending domain (`web/src/sync/`), writes the `.conf` files under `/etc/asterisk/pbx/` atomically and reloads the matching Asterisk modules.
- If a file cannot be written or Asterisk reports a reload failure, the previous working file is restored and reloaded; the domain stays pending and the error is recorded in the audit log.
- **Layers** (checked by `SyncLayersTest`): `web/src/sync/ConfWriter.php` (write, roll back, lock) < the `Sync*.php` modules < `web/src/asterisk_sync.php` (the orchestrator). A module never calls the orchestrator. The order of `PENDING_SYNC_DOMAIN_MAP` is the order Apply runs the domains in.
- **Cloud AI accounts** (checked by `AiLayersTest`): `AiProviderManifest` (reads `ai/aipbx_ai/providers.json`, which the AI service reads too) < `AiEndpointGuard`, `AiUsageMeter`, `AiProviderCatalog` < `AiAccountStore` < `AiProviderClient` < `CloudAiService`, the one entry the rest of the portal calls. `AiAccountTester` (the Test button) sits above `AiGateway`.

### 4.3 Role-Based Access Control (RBAC)
Granular security policies are enforced via the `sys_role_permissions` database matrix:
- **Matrix Dimensions**: Roles (`admin`, `read_only_admin`, `cc_manager`, `cc_agent`, `fax_user`, `user`, plus custom roles) mapped against modules (`extensions`, `trunks`, `inbound_routes`, `outbound_routes`, `queues`, `ivrs`, `time_conditions`, `sounds`, `call_center`, `fax`, `my_phone`, `chat`, `settings`, etc.) with discrete flags: `can_view`, `can_access`, `can_edit`, `can_delete`.
- **Strict Read-Only Viewer Mode (`read_only_admin`)**: All form submissions, destructive API endpoints, and modal modification triggers are denied at the controller layer and visually disabled in the UI.
- **Self-Service Boundaries & Contacts Landing**: `user` (the default role for new extensions and users) lands on `/contacts` by default (while admins/managers land on `/dashboard` via `roleHomePath()`), uses the floating always-on chat drawer (`window.AiPBXChat`), WebPhone attended transfer (`Consult` + target modal), and is restricted to personal phone settings (`my_phone`), chat (`chat`), contacts/reminders, and their own CDRs; system `fax_user` accounts are automatically excluded from interactive chat directories.
- **Landing pages**: every sign-in path (password, 2FA, Google, passkey) uses `roleHomePath()` in `auth.php`.

### 4.4 Mobile-First Responsive UX & Adaptive Layouts
- **Master-Detail Sliding Navigation**: On mobile viewport widths (< 768px), dual-pane views such as `/chat` automatically collapse into single-screen sliding panels. Selecting a conversation slides the message history into view while hiding the conversation drawer.
- **Browser History Integration (`popstate`)**: Mobile chat panel transitions push a state to HTML5 `history.pushState()`. Tapping the hardware or gesture Back button emits a `popstate` event, cleanly returning the user to the conversation list without reloading the page.
- **Touch-Optimized Responsive Views**: Administrative pages (`my_phone`, `roles`, `push_settings`, and `pending_sync`) dynamically adapt from wide desktop data-grids into card-based and stacked form elements with large tap targets and contextual action bars.

### 4.5 REST API v1, Outbound Webhooks & First-Class Plugin System
- **Stateless REST API (`/api/v1/*`)**:
  - Authenticated via Bearer API tokens (`apbx_<40-hex>`, SHA-256 hashed in `sys_api_tokens`) with per-token scopes (`extensions:read/write`, `calls:read/write`, `trunks:read/write`, `system:read/write`, etc.), IPv4/IPv6 CIDR allowlists, and per-token sliding-window rate limits (`X-RateLimit-*`).
  - Covered by an OpenAPI 3.1 specification (`/api/v1/openapi.json` / `web/openapi.json`) and `ResourceNormalizer` which strips sensitive database columns before serialization.
- **Outbound Webhooks (`/webhooks` & `aipbx-webhook-worker`)**:
  - Event-driven notifications (`call.started`, `call.answered`, `call.ended`, `voicemail.received`, `fax.received`, `sync.applied`, etc.) queued in `sys_webhook_deliveries` and delivered asynchronously by `aipbx-webhook-worker.service`.
  - Payloads are signed with `X-AiPBX-Signature: sha256=<hmac>` and protected against SSRF and DNS rebinding via DNS resolution validation and `CURLOPT_RESOLVE` IP pinning.
- **First-Class & Isolated Plugin System (`/plugins`)**:
  - 13 official bundled plugins live in `/opt/aipbx/plugins/<slug>` and custom uploaded `.zip` plugins live in `/var/lib/aipbx/plugins/<slug>` (backed up and restored across `aipbx-update`), alongside a signed community catalog.
  - Legacy in-process PHP plugins declare hooks in `plugin.json` (`admin_page`, `sync_domain`, `events`, `auth_provider`, `ai_provider`, `public_endpoints`) and execute only when explicitly enabled in `sys_plugins`.
  - **Containerless Per-Plugin Isolation (`"service"` block):** Plugins opting into `"service"` (`runtime`: `php`, `python`, or `binary`) run inside dedicated hardened `systemd` units (`aipbx-plugin-<slug>.service`, `DynamicUser=yes`, `ProtectSystem=strict`, `PrivateNetwork=yes` by default, `LoadCredential=api_token`, `InaccessiblePaths`, root-staged `/var/lib/aipbx-plugin-code/<slug>`) generated by `/usr/local/sbin/aipbx-plugin-unit`. Portal PHP communicates via `PluginSocketClient` over `/run/aipbx-plugins/<slug>/plugin.sock` (`0660 www-data:www-data`), while edge TLS stays terminated at Nginx/Apache (`public_http: true` adds `/etc/apache2/aipbx/plugins/<slug>.conf`). See [docs/plugin-isolation.md](docs/plugin-isolation.md).
  - **Fault Isolation & Safe Mode**: `PluginManager` wraps every plugin hook and Unix-socket dispatch in `try / catch (\Throwable)` and tracks consecutive failures; after 5 errors, the plugin is automatically disabled (**Safe Mode**) and any isolated unit is stopped via `plugin-unit disable`.

### 4.6 Web Video Meetings & ConfBridge SFU Architecture (Spec 004, v1.60+)
- **Dual Video Telephony Modes**:
  - **SFU Mode (`video_mode=sfu`)**: Leverages Asterisk 22 `app_confbridge` Selective Forwarding Unit capabilities. RTP video streams (VP8, VP9, H.264) are forwarded directly between WebRTC endpoints without server-side video transcoding, keeping server CPU utilization minimal and allowing modern browsers to render high-definition gallery grid layouts.
  - **Follow-Talker Mode (`video_mode=follow_talker`)**: Evaluates active speaker audio levels in real time and routes the dominant speaker's video track to all participants, ensuring compatibility with standard single-stream hardware SIP video phones.
  - **Bridge Optimization Flags**: Generated ConfBridge profiles automatically configure `video_update_discard=0` for instant keyframe delivery on speaker transition, and REMB bandwidth adaptation (`remb_send_interval=1000`, `remb_behavior=average`).
  - **WebRTC PJSIP Stream Expansion**: Multi-stream endpoints configure `max_audio_streams=10` and `max_video_streams=10` to support concurrent stream forwarding.
- **Meeting Scheduler & Public Guest Gateway (`/meetings` & `/meet/{token}`)**:
  - Internal scheduling interface with calendar integration, RFC 5545 `.ics` MIME generation, and transactional email dispatch via `MailTemplateService` (`meeting_invite`).
  - Anonymous guest access gateway with zero installation, pre-join camera/mic hardware checks, responsive auto-resizing video grid (1 to 9+ tiles), and screen sharing via `getDisplayMedia`.

---

## 5. Android Mobile Application (Kotlin)

### 5.1 Architecture & Components
- **Architecture**: Single Activity (`DialerActivity`) hosting 5 primary navigation tabs:
  1. Keypad (dialer & call control)
  2. History (call history / CDR)
  3. Contacts (company directory & local contacts)
  4. Chat (real-time 1-to-1 and group chat)
  5. PBX (features, diagnostics & log viewer)
- **VoIP Subsystem**: Headless WebRTC WebView executing an optimized JsSIP engine with DTLS-SRTP.
- **Group & Direct Chat Integration**:
  - Full parity with Go chat backend: 1-to-1 direct messaging and multi-user group chat rooms.
  - Conversation filtering chips (`ChatFilter.ALL`, `ChatFilter.DIRECT`, `ChatFilter.GROUP`).
  - Deterministic sender color-coding algorithms and group role badges (admin / member).
  - Real-time event subscription via `ChatWebSocketManager` and `ChatEventListener` for incoming messages, typing notifications, and group lifecycle events.
  - Interactive group management modal with multi-selection contact picker (`ContactSelectionAdapter`).
- **Keepalive & Stability Engine**:
  - Mobile NAT keepalive ping every 30 seconds.
  - `register_expires` optimized to 300s.
  - Watchdog race-condition guards preventing spurious `DISCONNECTED` restarts.
  - Foreground Service (`PbxForegroundService`) with ongoing status notification for high-reliability background survival.
  - Firebase Cloud Messaging (FCM) wakeup service with conversation-level notification grouping.
- **Diagnostics System**: Integrated `AppLogManager` capturing runtime system parameters and Logcat traces with one-click export/sharing (see [AiPBX-Android](https://github.com/mahirgul/AiPBX-Android)).

### 5.2 Android 15 (API 35+) Edge-to-Edge Architectural Standard
- **Centralized Pattern**: All UI activities strictly extend `BaseActivity` in the [AiPBX-Android repository](https://github.com/mahirgul/AiPBX-Android), which applies system-bar icon appearance and root-view insets. Android 15+ provides edge-to-edge for the target SDK; Android 8–14 retains classic bars. Do not call AndroidX `enableEdgeToEdge()` or `EdgeToEdge.enable()`: their older-platform implementations introduce deprecated window APIs into the built app.
- **Zero Deprecation Guarantee**: Direct calls to `Window.setDecorFitsSystemWindows`, `WindowCompat.setDecorFitsSystemWindows`, `setStatusBarColor`, `setNavigationBarColor`, or custom `SystemBarStyle` parameters are strictly forbidden.
- **Window Insets Management**: Layout roots dynamically dispatch insets with `applyEdgeToEdgeInsets(view, consumeIme)` to preserve padding against status/navigation bars, display cutouts, and IME soft keyboards.
- **Automated Guardrails**: the Android repository runs `EdgeToEdgeComplianceTest`, release lint and source audits. `bin/check_deprecated_window_apis.sh` also audits the built release APK with its R8 mapping so dependency code is checked too.

---

## 6. Real-Time Messaging Engine (Go)

- High-throughput WebSocket server built in Go (`aipbx-chat`), running as a systemd service on `127.0.0.1:8086`. It reads users through the view `v_chat_users` (the ten columns it needs from `sys_users`), never the table.
- Proxied via `/chat/ws` with TLS termination at Nginx / Apache.
- Capabilities:
  - **Direct & Group Messaging**: 1-to-1 direct messaging and multi-user group chat rooms.
  - **Group Management**:
    - Group creation with custom title, description, and avatar.
    - Role-based membership (`admin` and `member`) with up to 256 members per group.
    - Admin actions: member invitation, removal, role promotion/demotion, and group deletion.
    - Member self-service: leave group (with automatic admin reassignment if the last admin leaves).
  - **System Audit Messages**: Real-time system notifications (`msg_type = 'system'`, `system_event`, `system_meta`) for member join/leave/removal/role updates.
  - **Media & File Attachments**: Image compression, thumbnailing, and document sharing with fail-closed participant access validation (`CH-G5`).
  - **Real-time Synchronization**: Instant event broadcasting (`group_created`, `group_updated`, `group_member_added`, `group_member_removed`, `group_role_updated`, `group_deleted`).
  - **Presence & Receipts**: Online/offline presence tracking, typing indicators, and message read receipts.
  - **Push Notifications**: Firebase Cloud Messaging (FCM) integration with conversation-level notification grouping.

---

## 7. NAT Traversal & Media Relay (coturn)

- **STUN/TURN**: Provides ICE candidates for WebRTC clients behind symmetric NATs or restrictive cellular carriers.
- **Ports & TLS Policy**: Port 3478 (STUN/TURN) and Port 5349 (TURNS over TLS). Clients are only given TURNS on the portal HTTPS port (`turns:<domain>:443` by default, `TURNS_PORT` in `/etc/ai-pbx.env`); nginx hands it to coturn on 5349. `/etc/turnserver.conf` honors `turns_tls_policy` (`default` vs `tls13_only`) and intentionally leaves `ec-curve-name` unset so OpenSSL 3.5 negotiates post-quantum hybrid groups (`X25519MLKEM768`) natively on TLS 1.3 (see [docs/post-quantum-cryptography.md](docs/post-quantum-cryptography.md)).
- **Relay address**: `relay-ip` is the server's own address. TURNS through the 443 edge arrives from `127.0.0.1`, and without it coturn relayed on loopback, where Asterisk's media never arrived.
- **NAT mapping**: with an external IP set, `rtp.conf` gets an `[ice_host_candidates]` section (`private => public`, `include_local_address=yes`) and every PJSIP transport `external_media_address` / `external_signaling_address` / `local_net`. `stunaddr` is off: it blocked each WebRTC call for ~6 s.
- **Dynamic Credentials**: Ephemeral username/password generation based on HMAC-SHA1 tokens tied to active user sessions via `/api/sip_credentials.php`.
- **Client Keep-Alive & Renewal**: In-browser softphones (`header_phone.js`) automatically renew ephemeral coturn credentials in-place every 30 minutes, preventing media relay timeouts and silent audio during continuous, all-day agent shifts.

---

## 8. Network Ports & Firewall Specification

| Port | Protocol | Layer / Service | Description | Access |
|------|----------|-----------------|-------------|--------|
| **80** | TCP | Ingress (Nginx / Apache) | HTTP (ACME challenge & HTTPS redirect) | Public |
| **443** *(default / configurable)* | TCP | Ingress (Nginx / Apache) | HTTPS Web Portal, WebRTC WSS (`/ws`), Chat WSS (`/chat/ws`) | Public |
| **5060** | UDP/TCP | Asterisk PJSIP | SIP Signaling for IP Desk Phones & Trunks | Trusted IPs / LAN |
| **10000–20000** | UDP | Asterisk RTP | Voice & Video Media Streams | Public |
| **4100–4999** | UDP | Asterisk UDPTL | T.38 Fax | Public |
| **3478** | UDP/TCP | coturn STUN/TURN | WebRTC NAT Traversal | Public |
| **5349** | TCP | coturn TURNS | WebRTC Secure TLS NAT Traversal | Public |
| **49152–65535** | UDP | coturn Relay | Relayed WebRTC Media Streams | Public |
| **5038** | TCP | Asterisk AMI | Manager Interface (Call control, monitoring) | Localhost (127.0.0.1) |
| **8088** | TCP | Asterisk HTTP | Internal WebRTC WebSocket backend | Localhost (127.0.0.1) |
| **8086** | TCP | Go Chat Service | Internal Chat WebSocket backend | Localhost (127.0.0.1) |
| **3306** | TCP | MariaDB | Database Server | Localhost (127.0.0.1) |

---

## 9. Security Architecture

1. **Principle of Least Privilege (Database)**:
   - `aipbx_portal`: Restricted solely to runtime DML (`SELECT`, `INSERT`, `UPDATE`, `DELETE`).
   - `aipbx_migrator`: Dedicated user for schema migrations (`CREATE`, `ALTER`, `DROP`).
2. **Strict Environment Isolation**: All production secrets, AMI passwords, and TLS paths are stored in `/etc/ai-pbx.env` (`640 root:asterisk`), completely detached from source code.
3. **fail2ban Protection**: Pre-configured jails monitor Asterisk SIP registration failures, Web Portal login brute-force attacks, and Nginx rate limit triggers.
4. **HSTS, TLS Hardening & Optional Post-Quantum Cryptography**: Configurable `web_tls_policy` (`hybrid` [default `X25519MLKEM768:SecP256r1MLKEM768:X25519:prime256v1:secp384r1`], `strict_tls13`, `classical`), `turns_tls_policy` (`default` / `tls13_only`), optional per-transport `tlsv1_3` SIP-TLS (`pbx_transports.tls_method`), PQ `age` remote backups (`ML-KEM-768 + X25519` on `age >= 1.3.0`), WireGuard 256-bit `PresharedKey` rotation, OpenVPN `tls-crypt`, and mandatory HTTP-to-HTTPS redirection (see [docs/post-quantum-cryptography.md](docs/post-quantum-cryptography.md)).
5. **Single Root Entry Point**: the portal reaches root only through `sudo /usr/local/sbin/aipbx-priv`, whose subcommands map to fixed operations with validated arguments. The larger subcommands are handlers in `/usr/local/lib/aipbx-priv` (`conf/sbin/aipbx-priv.d`), installed with the script as `root:root`; the script reads only a handler named in its own `case`, and only if root owns it and nobody else may write it.
6. **Apache & Per-Plugin Sandboxes**: Ubuntu's hardened `apache2.service` is kept; the installer's override only makes `/etc/sudoers*` readable and `/etc/asterisk`, `/etc/postfix`, `/etc/fail2ban/jail.d`, `/etc/apache2/aipbx` accessible as required. Plugins opting into `"service"` receive dedicated `DynamicUser=yes` systemd units isolated via Unix sockets ([docs/plugin-isolation.md](docs/plugin-isolation.md)).
7. **Optional Global Privacy & Telecom Compliance Engine (`/privacy`)**: 100% opt-in compliance controls (`PrivacyService` + `PrivacyDataSubjectHelper`) supporting KVKK, GDPR, US CCPA/FCC, HIPAA, PCI-DSS v4.0, and LGPD presets, `[sub-privacy-consent]` pre-call disclosure/opt-in/opt-out dialplan generation, `MixMonitor B(n)` periodic recording beeps, live AGI/AI transcript Luhn payment card & PII redaction (`[REDACTED-CARD]`), nightly dual-DB (`asteriskcdr` + `cdrs`) retention purge (`privacy_purge.php`), SAR JSON export, Right to Erasure (`PRIVACY_ERASURE`), and Cross-Border Cloud AI Lock.


## Runtime and privileged maintenance boundaries

The portal uses DML-only database credentials; migrations use a separate root-only credential file.
Plugin schema operations are validated by the privilege broker. Root job output belongs under
`/var/lib/aipbx-system`, separate from portal-writable data under `/var/lib/aipbx`. Root job logs
have a protected parent and remain readable, not writable, by the portal. See
[Security](docs/security.md#database-and-asterisk-privileges),
[Job state](docs/root-state-paths.md) and [Log permissions](docs/root-log-paths.md).

The server, Android and iOS clients have separate repositories and release workflows. A server release
does not automatically publish either mobile app. Community plugins have a separate signed catalog;
see [Plugin development](docs/plugin-development.md#from-the-community-catalog-aipbx-172).
