# Post-Quantum Cryptography & Configurable TLS

AiPBX ships with an optional, backward-compatible post-quantum cryptography (PQC) layer built for Ubuntu 26.04 LTS (OpenSSL 3.5+) and mixed VoIP/WebRTC estates. Hybrid ML-KEM key exchange protects modern TLS 1.3 browsers, WebRTC peers, remote backups, and VPN tunnels against "harvest-now, decrypt-later" collection while allowing older SIP desk phones and legacy clients to keep connecting without disruption.

See also: [Certificates](certificates.md) · [Transports](transports.md) · [Reverse Proxy](reverse-proxy.md) · [Backup & Rollback](backup-and-rollback.md) · [VPN](vpn.md) · [Health Checks](health.md)

---

## Architecture overview

| Layer | Control / Key | Default | PQ Capability | Where managed |
| --- | --- | --- | --- | --- |
| **Web / WSS HTTPS** | `web_tls_policy` | `hybrid` | `X25519MLKEM768`, `SecP256r1MLKEM768` | **Security → Certificates** (`PqcService`, `aipbx-tls-policy`) |
| **Coturn TURNS** | `turns_tls_policy` | `default` (`no-tlsv1`, `no-tlsv1_1`) | Capability-gated (`tls13_only` enabled only when installed `coturn` supports TLS 1.3; Ubuntu 26.04 `coturn 4.6.1` caps at TLS 1.2) | **Security → Certificates** (`12-coturn.sh`, `aipbx-tls-policy`) |
| **External Reverse Proxy** | Reads `web_tls_policy` | Follows Web TLS policy | Matching `ssl_ecdh_curve` / `SSLOpenSSLConfCmd Groups` | **Network → Reverse Proxy** (`ReverseProxyService`) |
| **Global SIP-TLS** | `pjsip_tls_method` | `tlsv1_2` | Optional `tlsv1_2,tlsv1_3` or `tlsv1_3` | **PBX Settings → PJSIP & Net** (`AsteriskSettingsService`) |
| **Per-Transport SIP-TLS** | `pbx_transports.tls_method` | `NULL` (inherit global) | `tlsv1_3` (`TLSv1.3 (PQC-capable)`) | **System → Transports** (`SyncTransports`) |
| **Remote Encrypted Backups** | `age` identity (`AGE-SECRET-KEY-...`) | Auto-detected (`age >= 1.3.0` → PQ; `1.2.1` → X25519) | `ML-KEM-768 + X25519` (`AGE-SECRET-KEY-PQ-1...`) | **System → Backup & Restore** (`aipbx-backup-storage`) |
| **WireGuard VPN** | Per-peer `PresharedKey` | Auto-generated 256-bit key | 256-bit symmetric PSK + live rotation | **Network → VPN Server / Client** (`aipbx-vpn`) |
| **OpenVPN** | `tls-crypt` | Enabled | Symmetric control-channel key wrap | **Network → VPN Server / Client** (`aipbx-vpn`) |

---

## 1. Web & WSS TLS Policy (`web_tls_policy`)

The Web portal, WebSocket signaling (`/ws`), and browser HTTPS endpoints terminate at Apache (`127.0.0.1:8443`) behind Nginx's TLS stream ALPN multiplexer (`443` or the configured portal HTTPS port). Administrators configure the HTTPS TLS policy under **Security → Certificates** in the **Post-Quantum TLS Policy** card.

### Policy modes

| Mode (`web_tls_policy`) | Protocols | OpenSSL Groups (`SSLOpenSSLConfCmd Groups`) | Behaviour |
| --- | --- | --- | --- |
| `hybrid` *(default)* | `TLSv1.2`, `TLSv1.3` | `X25519MLKEM768:SecP256r1MLKEM768:X25519:prime256v1:secp384r1` | Prefers hybrid ML-KEM-768 on TLS 1.3 while retaining classical X25519/ECDHE and TLS 1.2 compatibility. |
| `strict_tls13` | `TLSv1.3` only | `X25519MLKEM768:SecP256r1MLKEM768:X25519:prime256v1` | Requires TLS 1.3 and hybrid/classical modern groups; rejects TLS 1.2 clients. |
| `classical` | `TLSv1.2`, `TLSv1.3` | `X25519:prime256v1:secp384r1` | Disables ML-KEM key shares for troubleshooting strict firewalls or middleboxes sensitive to larger ClientHello messages. |

### OpenSSL 3.5+ runtime and webserver drop-ins

1. **Runtime KEM detection:** `/usr/local/sbin/aipbx-tls-policy status` queries `openssl list -kem-algorithms` to verify whether OpenSSL 3.5+ advertises `X25519MLKEM768` and `SecP256r1MLKEM768`.
2. **Apache policy drop-in (`/etc/apache2/aipbx/tls-policy.conf`):** Written with mode `0644` (`root:www-data`) under `.tls-policy.lock`. Before reloading Apache, `aipbx-tls-policy` runs `apache2ctl -t` and automatically restores the previous configuration if syntax validation fails.
3. **Nginx ALPN stream `preread_buffer_size 32k;` (`/etc/nginx/aipbx-stream.d/10-tls-preread.conf`):** Hybrid ML-KEM ClientHello key shares exceed classical TLS handshake sizes and can overflow Nginx stream's default `16k` preread buffer during ALPN inspection. When `/etc/nginx/aipbx-stream.conf` loads `/etc/nginx/aipbx-stream.d/*.conf`, `aipbx-tls-policy` maintains `10-tls-preread.conf` with `preread_buffer_size 32k;`, validates with `nginx -t -q` (rolling back on error), and leaves sibling drop-ins such as `portal-port.conf` intact.

### External reverse proxy integration

When placing an external reverse proxy in front of AiPBX under **Network → Reverse Proxy**, `ReverseProxyService::generateProxyConfig()` reads `PqcService::webMode()` and adapts the generated configuration snippet to match your active web TLS policy:

- **Nginx:** Emits mode-matched `ssl_protocols` and `ssl_ecdh_curve X25519MLKEM768:SecP256r1MLKEM768:...` (in `hybrid`/`strict_tls13`) or classical curves in `classical` mode.
- **Apache:** Emits matching `SSLProtocol` and `SSLOpenSSLConfCmd Groups` directives.
- **Caddy, Traefik, and HAProxy:** Include generated comments reflecting the active policy mode (`hybrid`, `strict_tls13`, or `classical`) so edge proxies do not silently downgrade security expectations.

---

## 2. Coturn TURNS Policy (`turns_tls_policy`)

Coturn serves WebRTC TURN-over-TLS (`5349` directly and via Nginx ALPN `stun.turn` multiplexing on the portal HTTPS port). Its TLS policy is stored in `sys_settings` under `turns_tls_policy` and written to `/etc/turnserver.conf` (`0640 root:turnserver`) by both `scripts/install/12-coturn.sh` and `aipbx-tls-policy apply-turns`.

| Mode (`turns_tls_policy`) | Directives emitted in `/etc/turnserver.conf` | Notes |
| --- | --- | --- |
| `default` *(default)* | `no-tlsv1`, `no-tlsv1_1` | Disables legacy TLS 1.0/1.1 while preserving TLS 1.2 compatibility (and allowing TLS 1.3 if supported by `coturn`). |
| `tls13_only` *(capability-gated)* | `no-tlsv1`, `no-tlsv1_1`, `no-tlsv1_2` | Requires TLS 1.3 on all TURNS handshakes. Refused at runtime when the installed `coturn` does not negotiate TLS 1.3 (for example Ubuntu 26.04's `coturn 4.6.1-2build2`, whose TLS listener caps at TLS 1.2) so WebRTC relay service stays functional. |

> **Why `ec-curve-name` must stay unset:** Coturn 4.6.x passes any `ec-curve-name` configuration line through OpenSSL's legacy named-curve API (`EC_KEY_new_by_curve_name()`), which rejects post-quantum hybrid KEM identifiers such as `X25519MLKEM768`. Leaving `ec-curve-name` unset avoids breaking future TLS 1.3/PQ group negotiation on newer `coturn` builds. Both `aipbx-tls-policy` (which actively strips `ec-curve-name` when writing `/etc/turnserver.conf`) and the daily `tls_pqc` health check fail if `ec-curve-name` appears in `/etc/turnserver.conf`.

---

## 3. SIP-TLS Transport Method (`pjsip_tls_method` & `pbx_transports.tls_method`)

Desk phones and SIP hardware frequently ship older embedded TLS stacks that only speak TLS 1.2. AiPBX therefore splits SIP-TLS policy between a safe global default and an optional per-transport override:

1. **Global default (`PBX Settings → PJSIP & Net`):**
   - `pjsip_tls_method` in `AsteriskSettingsService` defaults to `tlsv1_2` so existing desk phones continue registering with zero manual changes.
   - Supported values: `tlsv1_2`, `tlsv1_2,tlsv1_3` (mixed), and `tlsv1_3`.
   - Changing the global value sets `transports_changed_at` and prompts **Apply Changes** (Asterisk reload/restart) to rewrite `/etc/asterisk/pbx/pjsip_transports.conf`.
2. **Per-transport override (`System → Transports`):**
   - Custom TLS transports carry an optional `tls_method` column (`pbx_transports.tls_method`, nullable `VARCHAR(16)`).
   - Leave **TLS Method** blank to inherit the global `pjsip_tls_method`, or choose `tlsv1_2`, `tlsv1_2,tlsv1_3`, or `tlsv1_3` (shown as **TLSv1.3 (PQC-capable)** in the portal).
   - `SyncTransports` renders the effective `method=` line into each custom `[transport-*]` section of `/etc/asterisk/pbx/pjsip_transports.conf`, allowing you to run a dedicated `tlsv1_3` TLS transport for modern trunks or softphones without breaking legacy phones on the primary `5061` transport.

---

## 4. Post-Quantum Remote Backup Encryption (`age`)

Offsite backups on **System → Backup & Restore** (`/backup`) support both classical X25519 and hybrid post-quantum **ML-KEM-768 + X25519** `age` identities through `/usr/local/sbin/aipbx-backup-storage` and `BackupService`.

### Runtime detection and fallback

- `/usr/local/sbin/aipbx-backup-storage` inspects `age --version` and checks `age-keygen -h` for the `-pq` flag (`age_capability()`):
  - **`age >= 1.3.0` (`-pq` present):** Supports post-quantum hybrid keys (`AGE-SECRET-KEY-PQ-1...`) alongside classical keys (`AGE-SECRET-KEY-1...`). Default key generation creates an `ML-KEM-768 + X25519` identity.
  - **`age 1.2.1` or older (`-pq` absent):** Falls back cleanly to classical `X25519` (`AGE-SECRET-KEY-1...`). Requesting PQ key generation or pasting an `AGE-SECRET-KEY-PQ-1...` secret key on a host without `-pq` support is explicitly rejected with a clear error message.
- **Validation rules (`PqcService` & `aipbx-backup-storage`):**
  - Classical X25519 secret key: `^AGE-SECRET-KEY-1[QPZRY9X8GF2TVDW0S3JN54KHCE6MUA7L]{58}$`
  - Post-quantum secret key: `^AGE-SECRET-KEY-PQ-1[QPZRY9X8GF2TVDW0S3JN54KHCE6MUA7L]+$` (max length 512 chars)

### Generating and managing keys in `/backup`

In **System → Backup & Restore → Encryption, remote storage and incremental backups**, the portal displays:

- The detected `age` binary version and PQ readiness badge.
- The active secret key scheme badge (**ML-KEM-768 + X25519** or **X25519**).
- A **Generate Key** button that runs `aipbx-priv backup storage-keygen` (accepting `auto`, `pq`, or `x25519`), writes the generated identity securely into `/etc/aipbx/backup-storage/age.key` via stdin, and shows the secret key and public recipient **once** in the UI for offline vaulting.

---

## 5. WireGuard PSK & OpenVPN `tls-crypt`

### WireGuard pre-shared keys

WireGuard uses Curve25519 for peer key exchange and strengthens tunnel confidentiality with an optional 256-bit symmetric `PresharedKey` (resisting future quantum attacks against handshake transcripts):

- **Automatic generation:** `conf/sbin/aipbx-vpn` generates a dedicated 256-bit `PresharedKey` (`wg genpsk`) for every new server peer and client WireGuard configuration.
- **Live inspection (`has_psk`):** `wg_preshared_keys()` checks active kernel state via `wg show <iface> preshared-keys` and surfaces `PSK` indicators on **Network → VPN Server** (`/vpn-server`) and **Network → VPN Client** (`/vpn-client`).
- **Zero-downtime rotation:** Clicking **Rotate PSK** on a WireGuard peer invokes `VpnService::rotatePeerPsk()` → `aipbx-priv vpn peer-rotate-psk <iface> <pubkey>`, which rotates the key in `state.json`, updates `/etc/wireguard/<iface>.conf`, and applies `wg set <iface> peer <pubkey> preshared-key /dev/stdin` to the live interface without restarting the tunnel. Administrators can also run `sudo aipbx-vpn peer-rotate-psk <iface> <pubkey>` from the CLI.

### OpenVPN `tls-crypt`

Both OpenVPN server setups (`server_tls_crypt`) and imported client profiles (`tls_crypt` / `tls-crypt-v2`) encrypt and authenticate TLS control-channel handshakes with a symmetric static key, surfaced via status badges on the VPN pages.

---

## 6. Live Handshake Probe & Health Monitoring

### Live probe on `/certificates`

In **Security → Certificates**, the **Post-Quantum TLS Policy** card lets you test live TLS handshakes on demand (`CertificateController` action `tls_probe` → `PqcService::probeStatus()` → `aipbx-tls-policy probe`):

- **`web`**: `127.0.0.1:<portal_https_port>` with ALPN `http/1.1` (full Nginx ALPN → Apache path)
- **`turns`**: `127.0.0.1:<portal_https_port>` with ALPN `stun.turn` (full Nginx ALPN → Coturn path)
- **`coturn`**: `127.0.0.1:5349` with no ALPN (direct Coturn TURNS port)

`aipbx-tls-policy probe` strictly validates probe targets to loopback (`127.0.0.1` / `localhost` / `::1`) or the configured `PORTAL_DOMAIN` to prevent SSRF, runs `openssl s_client -groups X25519MLKEM768:SecP256r1MLKEM768:X25519:prime256v1:secp384r1`, and parses **Protocol**, **Cipher**, **Peer Temp Key / Server Temp Key / Negotiated group**, and `pq_negotiated` (`true` when `MLKEM` or `KYBER` appears).

### Automated health check (`tls_pqc`)

The `tls_pqc` check in `HealthChecks::DEFAULTS` runs daily (every `1440` minutes) and reports:

- `fail`: `/etc/turnserver.conf` contains `ec-curve-name`, which breaks PQ group negotiation in Coturn.
- `info`: `web_tls_policy` is explicitly set to `classical`, or runtime status is unavailable on the host environment.
- `warn`: OpenSSL lacks ML-KEM support, `/etc/apache2/aipbx/tls-policy.conf` is missing, or the local handshake probe does not negotiate an `MLKEM` group under `hybrid`/`strict_tls13`.
- `ok`: Apache policy drop-in is present, OpenSSL supports ML-KEM, `/etc/turnserver.conf` omits `ec-curve-name`, and local handshake verification negotiates `MLKEM`.

---

## CLI & test references

```bash
# Inspect OpenSSL KEM algorithms, current drop-ins, and policy modes
sudo aipbx-tls-policy status

# Apply web + turns policy directly from stored modes or explicit arguments
sudo aipbx-tls-policy apply-web hybrid
sudo aipbx-tls-policy apply-turns default

# Probe local Nginx ALPN portal and Coturn TURNS listeners
sudo aipbx-tls-policy probe 127.0.0.1 443 http/1.1
sudo aipbx-tls-policy probe 127.0.0.1 443 stun.turn
sudo aipbx-tls-policy probe 127.0.0.1 5349

# Automated verification suites
python3 scripts/test_tls_policy.py
cd web && php vendor/bin/phpunit tests/unit/PqcServiceTest.php
```
