# Containerless Per-Plugin Isolation (`systemd` + Unix Sockets)

AiPBX runs on lean VoIP servers where Docker-per-plugin daemons waste memory and complicate live telephony state. Instead, plugins can opt into **containerless kernel isolation**: each isolated plugin executes inside its own hardened **systemd service unit** under an ephemeral `DynamicUser` and communicates with the PHP portal strictly over a permission-restricted **Unix-domain socket**—with zero exposed TCP ports and zero duplicate container runtimes.

See also: [Plugin system & developer guide](plugin-development.md) · [Security architecture](security.md) · [System map](system-map.md) · [Security regression tests](security-regression-tests.md)

![Containerless per-plugin systemd isolation and Unix-socket edge proxy](img/plugin-isolation.svg)

---

## Architecture comparison

| Aspect | Legacy in-process PHP *(default)* | Isolated systemd service (`"service"` block) |
| --- | --- | --- |
| **Migration effort** | None — existing plugins keep working unchanged | Opt-in `"service"` key in `plugin.json` |
| **Execution context** | Runs inside Apache / `www-data` PHP or CLI worker | Dedicated `aipbx-plugin-<slug>.service` (`DynamicUser=yes`) |
| **Supported runtimes** | PHP | `php`, `python`, or compiled `binary` |
| **Filesystem access** | Shares `www-data` permissions | Staged root-owned `/var/lib/aipbx-plugin-code/<slug>`, `ProtectSystem=strict`, `InaccessiblePaths` hiding `/etc/aipbx`, `/etc/asterisk`, `/var/lib/aipbx`, `/etc/ai-pbx*.env` |
| **Network policy** | Inherits host `www-data` network | Explicit `none` (`PrivateNetwork=yes`), `loopback`, `outbound`, or `outbound_public` |
| **IPC & HTTP routing** | Direct PHP `require` | `/run/aipbx-plugins/<slug>/plugin.sock` (`0660 www-data:www-data`) + `X-AiPBX-Plugin-Token` |
| **Failure containment** | Uncaught fatal error can abort request | Process-isolated + 5-error Safe Mode disables DB row and systemd unit |

---

## 1. Opting In via `plugin.json`

Add a `"service"` object to the plugin's `plugin.json` manifest:

```json
{
  "slug": "crm-sync",
  "name": "CRM Sync Daemon",
  "version": "1.0.0",
  "type": "official",
  "service": {
    "runtime": "python",
    "entry": "service/server.py",
    "network": "outbound",
    "memory_max": "256M",
    "cpu_quota": "50%",
    "public_http": false,
    "hooks": ["onCallEnded", "worker"]
  }
}
```

### Allowed `"service"` keys

| Field | Required | Default | Validation / Allowed values |
| --- | --- | --- | --- |
| `runtime` | Yes | — | `"php"`, `"python"`, or `"binary"` |
| `entry` | Yes | — | Relative path inside the plugin directory (no leading `/`, no `..`, symlinks rejected) |
| `network` | No | `"none"` | `"none"`, `"loopback"`, `"outbound"`, or `"outbound_public"` |
| `memory_max` | No | `"256M"` | `^[0-9]{1,5}[KMG]$` → systemd `MemoryMax=` |
| `cpu_quota` | No | `"50%"` | `^[0-9]{1,3}%$` → systemd `CPUQuota=` |
| `public_http` | No | `false` | Boolean; exposes `/api/plugins/<slug>/` through Apache Unix-socket proxy |
| `public_ws` | No | `false` | Boolean; exposes `/api/plugins/<slug>/ws` through Apache Unix-socket WebSocket proxy (`upgrade=websocket timeout=3600 keepalive=On`) |
| `hooks` | No | `[]` | Array of hook identifiers matching `^[A-Za-z0-9_.:*-]{1,64}$` (e.g. `onCallEnded`, `call.ended`, `worker`, `webhook.*`) |

### Network profiles

- **`"none"` *(default)*:** Sets `PrivateNetwork=yes` and `RestrictAddressFamilies=AF_UNIX`. The plugin has no IP network interfaces at all and can only talk over Unix-domain sockets.
- **`"loopback"`:** Sets `RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6`, `IPAddressDeny=any`, and `IPAddressAllow=localhost` for talking to a local database or daemon on `127.0.0.1` / `::1`.
- **`"outbound"`:** Sets `RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6` without IP allow-list restrictions so webhook/CRM connectors can reach external HTTPS APIs (as well as LAN directories such as LDAP or self-hosted CNAM servers).
- **`"outbound_public"`:** Sets `RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6` together with `IPAddressDeny=127.0.0.0/8 ::1/128 10.0.0.0/8 172.16.0.0/12 192.168.0.0/16 169.254.0.0/16 100.64.0.0/10 fc00::/7 fe80::/10` and `IPAddressAllow` for `systemd-resolved` stubs (`127.0.0.53/32`, `127.0.0.54/32`) plus any private DNS `nameserver` listed in `/etc/resolv.conf` (excluding `127.0.0.1` and `::1`). Recommended for cloud-API connectors so kernel cgroup rules block loopback, RFC1918 LAN, cloud metadata (`169.254.169.254`), and CGNAT/ULA egress underneath application SSRF/DNS-pinning checks.

### Forbidden TCP & TLS keys

Plugins never bind TCP ports or touch TLS keys directly. Edge TLS terminates solely at Nginx ALPN and Apache. Any manifest declaring `listen`, `port`, `ports`, `tls`, `ssl`, `https`, `bind`, `bind_address`, `listen_addr`, `listen_port`, `host`, `address`, `addr`, `cert`, or `key` (or any custom key containing `listen`, `port`, `tls`, or `ssl`) is rejected by `PluginManager`, `conf/sbin/aipbx-plugin-unit`, and `scripts/check_plugins.py`.

---

## 2. `systemd` Unit Hardening & File Layout

`/usr/local/sbin/aipbx-plugin-unit` (invoked through `aipbx-priv plugin-unit <action> <slug>`) stages plugin files and generates `/etc/systemd/system/aipbx-plugin-<slug>.service`.

### Key directories

| Path | Owner / Mode | Purpose |
| --- | --- | --- |
| `/var/lib/aipbx-plugin-code/<slug>/` | `root:root` (`0755`/`0644`) | Immutable root-staged copy of plugin files (symlinks rejected) |
| `/etc/aipbx/plugins/<slug>/api_token` | `root:www-data` (`0640`) | 64-hex random shared secret injected into `systemd` via `LoadCredential=` |
| `/var/lib/aipbx-plugins/<slug>/` | Managed by systemd (`0750`) | Persistent plugin state (`StateDirectory=aipbx-plugins/<slug>`, exported as `AIPBX_PLUGIN_STATE_DIR`) |
| `/run/aipbx-plugins/<slug>/plugin.sock` | `www-data:www-data` (`0660`) | Unix-domain socket inside `0750` `root:www-data` directory |
| `/etc/apache2/aipbx/plugins/<slug>.conf` | `root:www-data` (`0640`) | Apache reverse proxy config created only when `public_http: true` |

### Security directives generated in every unit

Every `aipbx-plugin-<slug>.service` applies:

- **Identity & capabilities:** `DynamicUser=yes`, `NoNewPrivileges=yes`, `CapabilityBoundingSet=`, `LockPersonality=yes`, `RestrictSUIDSGID=yes`, `RestrictRealtime=yes`.
- **Filesystem confinement:** `ProtectSystem=strict`, `ProtectHome=yes`, `PrivateTmp=yes`, `ProtectKernelTunables=yes`, `ProtectKernelModules=yes`, `ProtectControlGroups=yes`, `ProtectClock=yes`, `ProtectHostname=yes`.
- **Blocked secret paths:** `InaccessiblePaths=-/etc/aipbx -/etc/asterisk -/var/lib/aipbx -/root -/home -/etc/ai-pbx.env -/etc/ai-pbx-migrator.env`.
- **Syscall & resource ceilings:** `SystemCallFilter=@system-service`, `SystemCallArchitectures=native`, `MemoryMax=<memory_max>`, `CPUQuota=<cpu_quota>`, `Restart=on-failure`, `RestartSec=2`.
- **Credentials & environment:** `LoadCredential=api_token:/etc/aipbx/plugins/<slug>/api_token` alongside `AIPBX_PLUGIN_SLUG`, `AIPBX_PLUGIN_SOCKET=/run/aipbx-plugins/<slug>/plugin.sock`, and `AIPBX_PLUGIN_STATE_DIR=/var/lib/aipbx-plugins/<slug>`.

---

## 3. Unix-Socket IPC, Edge Proxy & Runners

### Socket permissions & startup check

When starting a unit, `ExecStartPost` polls up to 5 seconds (`50 × 0.1s`) for `/run/aipbx-plugins/<slug>/plugin.sock` to exist, sets `/run/aipbx-plugins` to `0711`, the per-plugin runtime directory to `root:www-data` (`0750`), and the socket itself to `www-data:www-data` (`0660`). Unprivileged local users cannot connect to it.

### Edge TLS, `/api/plugins/<slug>/` (`public_http`) & `/ws` (`public_ws`)

Edge HTTPS terminates at Nginx ALPN → Apache (`8443`). When `public_http: true` is declared in `plugin.json`:

1. `aipbx-plugin-unit` writes `/etc/apache2/aipbx/plugins/<slug>.conf` mapping `ProxyPass /api/plugins/<slug>/` to `unix:/run/aipbx-plugins/<slug>/plugin.sock|http://localhost/`, forwarding `X-AiPBX-Plugin-Token` automatically via `RequestHeader set`, testing syntax with `apache2ctl configtest` (rolling back on error), and reloading Apache.
2. Portal PHP fallback routing (`PluginManager::servePublicEndpoint()`) also forwards `/api/plugins/<slug>/...` requests over `PluginSocketClient` when `public_http: true`, and returns HTTP `404` when `public_http: false`.
3. When `public_ws: true` is declared (for example, by the community `wss-voice-bridge` plugin), `aipbx-plugin-unit` adds `ProxyPassMatch "^/api/plugins/<slug>(/ws)$" unix:/run/aipbx-plugins/<slug>/plugin.sock|http://localhost$1 upgrade=websocket timeout=3600 keepalive=On` (requires TLS ALPN `http/1.1` through Nginx port 443) without exposing generic HTTP routes when `public_http` is `false`.

### PHP service runner (`web/bin/plugin_service_runner.php`) & wire contract

For `"runtime": "php"`, the unit launches `php /var/www/html/bin/plugin_service_runner.php`:

- Reads the plugin's token from `$CREDENTIALS_DIRECTORY/api_token` and checks the `X-AiPBX-Plugin-Token` request header on every non-health endpoint using `hash_equals()`.
- Binds `stream_socket_server("unix://$socket")` and serves HTTP/1.1 requests:
  - `GET /healthz` → `200 {"ok":true,"slug":"<slug>","runtime":"php"}` (no token required for liveness check).
  - `POST /hook/<name>` → executes the plugin entry's registered handler (matching exact hook name, `onCallEnded` ↔ `call.ended` normalization, or wildcard `*`).
  - Custom paths (`GET|POST /...`) → dispatches to `http` / `routes` handlers returned by the plugin entry script.

`python` and compiled `binary` plugins follow the exact same HTTP-over-Unix-socket contract (`AIPBX_PLUGIN_SOCKET`, `$CREDENTIALS_DIRECTORY/api_token`, `X-AiPBX-Plugin-Token`, `/healthz`, `/hook/<name>`).

### `PluginSocketClient` (`web/src/core/PluginSocketClient.php`)

Portal PHP code calls isolated services using `PluginSocketClient` (zero-dependency `ext-curl` over `CURLOPT_UNIX_SOCKET_PATH` with `CURLPROTO_HTTP` and redirects disabled):

- `PluginSocketClient::health($slug)` → `GET /healthz`
- `PluginSocketClient::callHook($slug, $hook, array $payload, int $timeoutSec = 5)` → `POST /hook/<hook>` with `X-AiPBX-Plugin-Token`
- `PluginSocketClient::request($slug, $method, $path, ...)` → generic HTTP-over-Unix-socket request for `public_http` proxying

---

## 4. Compatibility, Safe Mode & Portal UI

### Existing in-process plugins

Existing plugins that omit `"service"` continue operating as legacy in-process PHP plugins—no rewrite or manifest edit is needed. When a plugin *does* add `"service"`, `PluginManager` keeps handling installation schemas (`migrations`), navigation tabs, permissions, settings schemas, and declarative Asterisk configs while delegating declared runtime `hooks`, worker ticks, event delivery, and optional `public_http` / `public_ws` routes across the Unix socket.

### Current isolation boundary (what runs isolated vs. in-process)

A `"service"` block isolates the plugin's declared **service runtime and hooks** inside `aipbx-plugin-<slug>.service` (`DynamicUser=yes`, `ProtectSystem=strict`, `InaccessiblePaths`, and the configured `network` profile). It does **not** currently forbid optional PHP integration files inside the same plugin archive. When present, the following files still run in-process as `www-data` (inside Apache or the PHP worker):

| Optional file in plugin archive | Execution context |
| --- | --- |
| `admin/page.php`, `admin/action.php`, `admin/validate-settings.php` | In-process as `www-data` (portal admin pages) |
| `user/*` | In-process as `www-data` (portal `/apps/<slug>` pages) |
| `public/handler.php` | In-process as `www-data` (when a plugin uses legacy PHP public handlers instead of `public_http` socket proxying) |
| `events/handler.php`, `sync/Sync.php`, `worker/tick.php` | In-process as `www-data` (when present alongside or instead of socket hooks) |

> **Security note:** Because optional PHP UI/adapter files still execute under `www-data`, the current `"service"` mode isolates the service process (e.g., Python/PHP/binary daemon, memory/CPU limits, network egress, and crash containment) rather than confining an untrusted plugin's arbitrary PHP files. Only install plugins from trusted or reviewed sources; a future `"service": {"strict": true}` mode is planned to reject in-process PHP files outside the isolated service runtime.

### Portal controls (`/plugins` & `/plugins/<slug>`)

- **Plugin Catalog (`/plugins`):** Displays an **Isolated** badge on isolated plugins and highlights systemd/Unix-socket enforcement.
- **Isolation & Sandbox card (`/plugins/<slug>`):** Shows unit activity (`active` / `sub_state`), runtime, network policy, memory/CPU limits, `public_http` status, socket path, a **View Logs** modal (`journalctl -u aipbx-plugin-<slug>`), and a **Restart Service** button (`web/api/plugin_service.php` + `web/assets/js/plugin_isolation.js`).

### Safe Mode interaction

If an isolated plugin accumulates **5 consecutive runtime failures** across `deliverEventToPlugin()`, `tickAllEnabledWorkers()`, `dispatchHook()`, or `proxyServiceHttp()`, `PluginManager` triggers Safe Mode: it marks the plugin disabled in `sys_plugins`, revokes its worker token, strips generated Asterisk configs, raises a top-bar alert (`NoticeService`), and calls `aipbx-priv plugin-unit disable <slug>` so the failing systemd unit is stopped and disabled immediately.

---

## CLI & Testing

```bash
# Inspect unit state or logs on a server
sudo aipbx-plugin-unit status <slug>
sudo aipbx-plugin-unit logs <slug> 80

# Static & PHPUnit verification (no live systemd required)
python3 scripts/check_plugins.py
python3 scripts/test_plugin_isolation.py
cd web && php vendor/bin/phpunit tests/unit/PluginIsolationTest.php

# Full live systemd + DynamicUser + Unix-socket E2E test (as root / inside LXD)
AIPBX_E2E=1 python3 scripts/e2e/plugin_isolation.py
```
