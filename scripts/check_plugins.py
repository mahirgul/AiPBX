#!/usr/bin/env python3
"""AiPBX Plugin Validator & Manifest Contract Checker.

Validates official bundled plugins (plugins/<slug>/) and custom uploaded plugins
against the PluginManager specification:
  1. Manifest format (plugin.json: slug, name, version, author, hooks, scopes)
  2. Hook definitions and matching handler files (admin, events, worker, public, sync)
  3. Settings schema consistency (no duplicate keys, secret=password, type validity)
  4. Static code analysis: verifies PHP code does not read undeclared settings keys
  5. Core contract verification: checks RBAC module/action keys and audit log domains
  6. Database schema security: enforces plg_* prefix and rejects destructive SQL
  7. PHP syntax linting (php -l) on all plugin scripts

Usage:
  python3 scripts/check_plugins.py                     # check all plugins in plugins/
  python3 scripts/check_plugins.py --plugins-dir <dir> # check all plugins in another directory
  python3 scripts/check_plugins.py --plugin <slug>     # check a single plugin
  python3 scripts/check_plugins.py --path <dir>        # check an external/uploaded plugin folder
  python3 scripts/test_check_plugins.py                # run self-tests
"""

from __future__ import annotations

import argparse
import ipaddress
import json
import os
import re
import subprocess
import sys
import urllib.parse

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))

KNOWN_HOOKS = {
    "admin_page",
    "user_page",
    "auth_provider",
    "ai_provider",
    "tts_provider",
    "public_endpoints",
    "oauth_resource_metadata",
    "configures",
    "settings_validate",
    "sync_domain",
    "destination",
    "events",
    "worker",
}

VALID_SETTING_TYPES = {
    "text",
    "password",
    "boolean",
    "number",
    "select",
    "textarea",
    "email",
    "url",
    "roles",
    "users",
    "extensions",
}

SERVICE_RUNTIMES = {"php", "python", "binary"}
SERVICE_NETWORK_MODES = {"none", "loopback", "outbound", "outbound_public"}
ALLOWED_SERVICE_KEYS = {
    "runtime",
    "entry",
    "network",
    "memory_max",
    "cpu_quota",
    "public_http",
    "public_ws",
    "hooks",
}
FORBIDDEN_SERVICE_KEYS = {
    "listen",
    "port",
    "ports",
    "tls",
    "ssl",
    "https",
    "bind",
    "bind_address",
    "listen_addr",
    "listen_port",
    "host",
    "address",
    "addr",
    "cert",
    "key",
}

FORBIDDEN_SQL_KEYWORDS = re.compile(
    r"\b(DROP|TRUNCATE|ALTER|GRANT|REVOKE|INTO\s+OUTFILE|INTO\s+DUMPFILE|LOAD_FILE|"
    r"SELECT|UNION|INSERT|REPLACE|LIKE|DATA\s+DIRECTORY|INDEX\s+DIRECTORY|"
    r"REFERENCES|GENERATED|sys_[a-z0-9_]+|pbx_[a-z0-9_]+)\b",
    re.IGNORECASE,
)
CREATE_TABLE_STRICT_RE = re.compile(
    r"^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([a-zA-Z0-9_]+)`?\s*\(.+\)\s*"
    r"(?:ENGINE\s*=\s*[A-Za-z0-9_]+)?(?:\s+DEFAULT\s+CHARSET\s*=\s*[A-Za-z0-9_]+)?"
    r"(?:\s+COLLATE\s*=\s*[A-Za-z0-9_]+)?\Z",
    re.IGNORECASE | re.DOTALL,
)
CREATE_TABLE_AS_RE = re.compile(
    r"\)\s*AS\b|^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?[a-zA-Z0-9_]+`?\s+AS\b",
    re.IGNORECASE | re.DOTALL,
)

SETTINGS_DIRECT_READ = re.compile(r"\$settings\s*\[\s*['\"]([a-zA-Z0-9_]+)['\"]\s*\]")
SETTINGS_CHAINED_READ = re.compile(
    r"getAllSettings\(\s*['\"][^'\"]+['\"]\s*(?:,\s*(?:true|false)\s*)?\)\s*\[\s*['\"]([a-zA-Z0-9_]+)['\"]\s*\]"
)
SETTINGS_VAR_ASSIGN = re.compile(
    r"\$([a-zA-Z0-9_]+)\s*=\s*[^;]*?getAllSettings\(\s*['\"]([^'\"]+)['\"]"
)

AI_PROVIDER_ALLOWED_TOP_KEYS = {"id", "title", "url", "free", "caps", "llm", "models", "test"}
AI_PROVIDER_ALLOWED_CAPS = {"llm", "embed"}
AI_PROVIDER_ALLOWED_LLM_KEYS = {"endpoint", "model", "headers", "model_list", "json_mode"}
AI_PROVIDER_ALLOWED_MODELS_KEYS = {"llm"}
AI_PROVIDER_ALLOWED_TEST_KEYS = {"url", "auth", "display_field", "display_prefix", "display_decimals"}
AI_PROVIDER_FORBIDDEN_HEADER_PREFIXES = (
    "x-forwarded-",
    "x-original-",
    "x-rewrite-",
    "x-real-",
    "x-api-key",
    "x-auth",
    "proxy-",
)
AI_PROVIDER_BLOCKED_HOSTS = frozenset({
    "localhost",
    "localhost.localdomain",
    "metadata.goog",
    "metadata.google.internal",
    "instance-data",
    "instance-data.ec2.internal",
})
AI_PROVIDER_BLOCKED_SUFFIXES = (
    ".localhost",
    ".local",
    ".localdomain",
    ".internal",
    ".metadata.goog",
    ".metadata.google.internal",
    ".home.arpa",
    ".lan",
    ".corp",
    ".intranet",
)
AI_PROVIDER_BUILTIN_RESERVED = frozenset({
    "azure",
    "claude",
    "deepgram",
    "elevenlabs",
    "google",
    "google_ai",
    "groq",
    "nvidia_local",
    "ollama",
    "openai",
    "openai_compat",
    "polly",
    "qwen",
})


_CORE_RBAC_CACHE: dict[str, dict[str, set[str]]] = {}
_CORE_AUDIT_CACHE: dict[str, set[str]] = {}

PHP_TOKEN_COMMENT_RE = re.compile(
    r"""(?:"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*')|/\*[\s\S]*?\*/|//[^\n]*"""
)
RBAC_CALL_RE = re.compile(
    r"\b(hasModulePermission|requireModulePermission|requireModule|hasNonReadOnlyModulePermission)\s*\(\s*"
    r"(['\"])([a-zA-Z0-9_.-]+)\2(?:\s*,\s*(['\"])([a-zA-Z_]+)\4)?"
)
AUDIT_CALL_RE = re.compile(
    r"\bwriteAuditLog\s*\(\s*(['\"])([a-zA-Z0-9_-]+)\1"
)


def _strip_php_comments(src: str) -> str:
    return PHP_TOKEN_COMMENT_RE.sub(
        lambda m: m.group(0) if m.group(0)[0] in ("'", '"') else " ",
        src,
    )


def _load_core_rbac_modules(core_root: str = ROOT) -> dict[str, set[str]]:
    key = os.path.abspath(core_root)
    if key in _CORE_RBAC_CACHE:
        return _CORE_RBAC_CACHE[key]
    repo_file = os.path.join(key, "web", "src", "repositories", "RoleRepository.php")
    modules: dict[str, set[str]] = {}
    try:
        with open(repo_file, "r", encoding="utf-8") as fh:
            src = fh.read()
    except OSError:
        _CORE_RBAC_CACHE[key] = modules
        return modules

    m_fn = re.search(r"function\s+modulesDefinition\s*\([^)]*\)\s*:\s*array\s*\{(.*?)\n    \}", src, re.DOTALL)
    body = m_fn.group(1) if m_fn else src
    action_sets: dict[str, set[str]] = {}
    for cm in re.finditer(r"const\s+([A-Z_]+)\s*=\s*\[([^\]]*)\]\s*;", src):
        action_sets["self::" + cm.group(1)] = set(re.findall(r"'([a-z_]+)'", cm.group(2)))
    if "self::ALL_ACTIONS" in action_sets:
        action_sets["$all"] = set(action_sets["self::ALL_ACTIONS"])
    for m in re.finditer(
        r"'([a-z0-9_]+)'\s*=>\s*\[[^\n]*?'actions'\s*=>\s*(\$all|self::[A-Z_]+|\[[^\]]*\])",
        body,
    ):
        mod_key, expr = m.group(1), m.group(2).strip()
        if expr in action_sets:
            modules[mod_key] = set(action_sets[expr])
        elif expr.startswith("["):
            modules[mod_key] = set(re.findall(r"'([a-z_]+)'", expr))

    _CORE_RBAC_CACHE[key] = modules
    return modules


def _load_core_audit_domains(core_root: str = ROOT) -> set[str]:
    key = os.path.abspath(core_root)
    if key in _CORE_AUDIT_CACHE:
        return _CORE_AUDIT_CACHE[key]
    domains: set[str] = set()

    pending_file = os.path.join(key, "web", "src", "pending_sync.php")
    try:
        with open(pending_file, "r", encoding="utf-8") as fh:
            psrc = fh.read()
        m_ps = re.search(r"define\(\s*'PENDING_SYNC_DOMAIN_MAP'\s*,\s*\[(.*?)\]\s*\);", psrc, re.DOTALL)
        if m_ps:
            domains.update(re.findall(r"'([a-z0-9_-]+)'\s*=>", m_ps.group(1)))
    except OSError:
        pass

    audit_ctrl = os.path.join(key, "web", "src", "controllers", "AuditLogController.php")
    try:
        with open(audit_ctrl, "r", encoding="utf-8") as fh:
            asrc = fh.read()
        m_ac = re.search(r"\$audit_domains\s*=\s*array_merge\(\s*PENDING_SYNC_DOMAIN_MAP\s*,\s*\[(.*?)\]\s*\);", asrc, re.DOTALL)
        if m_ac:
            domains.update(re.findall(r"'([a-z0-9_-]+)'\s*=>", m_ac.group(1)))
    except OSError:
        pass

    _CORE_AUDIT_CACHE[key] = domains
    return domains


def _load_builtin_ai_provider_ids() -> set[str]:
    ids = set(AI_PROVIDER_BUILTIN_RESERVED)
    providers_json = os.path.join(ROOT, "ai", "aipbx_ai", "providers.json")
    try:
        with open(providers_json, "r", encoding="utf-8") as fh:
            data = json.load(fh)
        if isinstance(data, dict) and isinstance(data.get("providers"), dict):
            ids.update(str(k) for k in data["providers"])
    except (OSError, ValueError):
        pass
    return ids


def _is_non_canonical_ipv4(host: str) -> bool:
    parts = host.split(".")
    if not 1 <= len(parts) <= 4:
        return False
    for part in parts:
        if not part:
            return False
        if re.fullmatch(r"0[xX][0-9a-fA-F]+", part) or re.fullmatch(r"0[0-7]+", part) or re.fullmatch(r"[0-9]+", part):
            continue
        return False
    return True


def _is_safe_public_https_url(url: object, allow_query: bool, max_len: int) -> bool:
    if not isinstance(url, str):
        return False
    url = url.strip()
    if not url or len(url) > max_len or any(c in url for c in " \t\r\n#\\@") or any(ord(c) < 32 or ord(c) == 127 for c in url):
        return False
    if not allow_query and "?" in url:
        return False
    parts = urllib.parse.urlsplit(url)
    if parts.scheme != "https" or parts.username or parts.password or parts.fragment:
        return False
    try:
        port = parts.port
    except ValueError:
        return False
    if port is not None and port != 443:
        return False
    host = (parts.hostname or "").rstrip(".").lower()
    if not host or not re.fullmatch(r"[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+", host):
        return False
    if _is_non_canonical_ipv4(host):
        return False
    try:
        ipaddress.ip_address(host)
        return False
    except ValueError:
        pass
    if host in AI_PROVIDER_BLOCKED_HOSTS or any(host.endswith(suf) for suf in AI_PROVIDER_BLOCKED_SUFFIXES):
        return False
    return True


class PluginValidator:
    def __init__(self, plugin_dir: str, slug: str | None = None, check_php_syntax: bool = True, core_root: str = ROOT):
        self.plugin_dir = os.path.abspath(plugin_dir)
        self.slug = slug or os.path.basename(self.plugin_dir)
        self.check_php_syntax = check_php_syntax
        self.core_root = os.path.abspath(core_root)
        self.errors: list[str] = []
        self.warnings: list[str] = []
        self.manifest_data: dict = {}
        self.declared_settings: set[str] = set()
        self.has_service: bool = False
        self.service_public_http: bool = False

    def add_error(self, message: str) -> None:
        self.errors.append(f"[{self.slug}] ERROR: {message}")

    def add_warning(self, message: str) -> None:
        self.warnings.append(f"[{self.slug}] WARN: {message}")

    # Optional keys inside hooks.user_page (AiPBX 1.87+; older cores ignore them): buttons the core draws on
    # chat messages and calls, and a card on Call Center -> Operator. Each is {"label", "icon", "label_i18n"}.
    USER_PAGE_ACTION_KEYS = ("chat_message_action", "call_action", "operator_summary")

    def validate_user_page_actions(self, user_page: dict) -> None:
        for sub in self.USER_PAGE_ACTION_KEYS:
            if sub not in user_page:
                continue
            sub_val = user_page[sub]
            if not isinstance(sub_val, dict):
                self.add_error(f"hooks.user_page.{sub} must be an object (e.g. {{'label': 'Open ticket', 'icon': 'fas fa-ticket-alt'}})")
                continue
            label = sub_val.get("label")
            if not isinstance(label, str) or not label.strip() or len(label) > 60:
                self.add_error(f"hooks.user_page.{sub}.label must be a non-empty string of at most 60 characters")
            icon = sub_val.get("icon", "")
            if icon and (not isinstance(icon, str) or not re.match(r"^[a-zA-Z0-9 _-]{1,120}$", icon)):
                self.add_error(f"hooks.user_page.{sub}.icon may contain only letters, digits, spaces, '_' and '-'")
            if "label_i18n" in sub_val:
                li18n = sub_val["label_i18n"]
                if not isinstance(li18n, dict) or not all(isinstance(k, str) and isinstance(v, str) for k, v in li18n.items()):
                    self.add_error(f"hooks.user_page.{sub}.label_i18n must be an object mapping language codes to strings")
        if "operator_summary" in user_page and not os.path.isfile(os.path.join(self.plugin_dir, "user", "summary.php")):
            self.add_error("hooks.user_page.operator_summary specified, but user/summary.php was not found")

    def validate(self) -> bool:
        if not os.path.isdir(self.plugin_dir):
            self.add_error(f"Plugin directory not found: {self.plugin_dir}")
            return False

        manifest_path = os.path.join(self.plugin_dir, "plugin.json")
        if not os.path.isfile(manifest_path):
            self.add_error("Missing required manifest: plugin.json")
            return False

        try:
            with open(manifest_path, "r", encoding="utf-8") as f:
                self.manifest_data = json.load(f)
        except Exception as e:
            self.add_error(f"Invalid JSON in plugin.json: {e}")
            return False

        if not isinstance(self.manifest_data, dict):
            self.add_error("plugin.json root must be a JSON object")
            return False

        self._validate_manifest_fields()
        self._validate_service()
        self._validate_hooks()
        self._validate_settings_schema()
        self._validate_settings_usage_in_code()
        self._validate_core_contracts()
        self._validate_database_schema()
        self._validate_view_markup()
        self._validate_lang_files()
        self._validate_filesystem_hygiene()

        if self.check_php_syntax:
            self._validate_php_syntax()

        return len(self.errors) == 0

    def _validate_manifest_fields(self) -> None:
        data = self.manifest_data

        # Slug check
        slug = data.get("slug")
        if not slug or not isinstance(slug, str):
            self.add_error("Missing or empty 'slug'")
        elif not re.match(r"^[a-z0-9][a-z0-9-]{1,48}$", slug):
            self.add_error(f"Invalid slug format '{slug}': must match ^[a-z0-9][a-z0-9-]{{1,48}}$")
        elif slug != self.slug:
            self.add_error(f"Slug mismatch: manifest specifies '{slug}', directory is '{self.slug}'")

        # Name check
        name = data.get("name")
        if not name or not isinstance(name, str) or not name.strip():
            self.add_error("Missing or empty 'name'")

        # Name i18n check (optional)
        if "name_i18n" in data:
            if not isinstance(data["name_i18n"], dict):
                self.add_error("'name_i18n' must be a JSON object mapping language codes to strings")
            else:
                for lang, text in data["name_i18n"].items():
                    if not isinstance(lang, str) or len(lang) != 2 or not isinstance(text, str):
                        self.add_error(f"Invalid entry in 'name_i18n': '{lang}'")

        # Version check
        version = data.get("version")
        if not version or not isinstance(version, str) or not version.strip():
            self.add_error("Missing or empty 'version'")

        # Author check
        author = data.get("author")
        if not author or not isinstance(author, str) or not author.strip():
            self.add_error("Missing or empty 'author'")

        # Author URL check (optional)
        author_url = data.get("author_url")
        if author_url is not None:
            if not isinstance(author_url, str) or not re.match(r"^https?://[^\s]+$", author_url):
                self.add_error(f"Invalid 'author_url': must be a valid http:// or https:// URL")

        # Type check (official or community)
        p_type = data.get("type", "community")
        if p_type not in ("official", "community"):
            self.add_error(f"Invalid 'type': must be 'official' or 'community', got '{p_type}'")

        # The AiPBX a plugin needs (optional, AiPBX 1.72+)
        requires = data.get("requires_aipbx")
        if requires is not None and (not isinstance(requires, str) or not re.match(r"^\d+\.\d+(\.\d+)?$", requires)):
            self.add_error("'requires_aipbx' must be a version such as \"1.71.0\"")

        # Scopes check (optional)
        if "scopes" in data:
            if not isinstance(data["scopes"], list) or not all(isinstance(s, str) for s in data["scopes"]):
                self.add_error("'scopes' must be a list of strings")

    def _validate_lang_files(self) -> None:
        lang_dir = os.path.join(self.plugin_dir, "lang")
        if not os.path.exists(lang_dir):
            return
        if os.path.islink(lang_dir) or not os.path.isdir(lang_dir):
            self.add_error("'lang' must be a regular directory (not a symlink)")
            return

        parsed: dict[str, set[str]] = {}
        for entry in sorted(os.listdir(lang_dir)):
            full = os.path.join(lang_dir, entry)
            if os.path.islink(full) or not os.path.isfile(full):
                self.add_error(f"lang/{entry} must be a regular JSON file")
                continue
            if not re.fullmatch(r"[a-z]{2}\.json", entry):
                self.add_error(f"lang/{entry} must be named '<2-letter-code>.json' (e.g. en.json, tr.json)")
                continue
            if os.path.getsize(full) > 262144:
                self.add_error(f"lang/{entry} exceeds 256 KB limit")
                continue
            try:
                with open(full, "r", encoding="utf-8") as fh:
                    obj = json.load(fh)
            except Exception as exc:
                self.add_error(f"lang/{entry} is not valid UTF-8 JSON: {exc}")
                continue
            if not isinstance(obj, dict):
                self.add_error(f"lang/{entry} root must be a JSON object mapping keys to strings")
                continue
            keys: set[str] = set()
            for k, v in obj.items():
                if not isinstance(k, str) or not k.strip() or not isinstance(v, str):
                    self.add_error(f"lang/{entry} contains invalid non-string key/value for {k!r}")
                    continue
                keys.add(k)
            parsed[entry[:-5]] = keys

        if "en" in parsed:
            en_keys = parsed["en"]
            for code, keys in parsed.items():
                if code == "en":
                    continue
                missing = sorted(en_keys - keys)
                if missing:
                    self.add_warning(
                        f"lang/{code}.json is missing {len(missing)} key(s) from en.json: {', '.join(missing[:5])}"
                    )

    def _validate_service(self) -> None:
        service = self.manifest_data.get("service")
        if service is None:
            self.has_service = False
            self.service_public_http = False
            return

        if not isinstance(service, dict):
            self.add_error("'service' must be a JSON object")
            return

        self.has_service = True

        # Reject any TCP/TLS/port/listen configuration: isolated plugins listen ONLY on a Unix socket.
        for key in service:
            kl = str(key).lower()
            if kl in FORBIDDEN_SERVICE_KEYS or any(tok in kl for tok in ("listen", "port", "tls", "ssl")):
                self.add_error(
                    f"service.{key} is forbidden: isolated plugins listen only on their dedicated Unix socket (no TCP ports or TLS)"
                )
            elif key not in ALLOWED_SERVICE_KEYS:
                self.add_error(
                    f"Unknown key 'service.{key}'. Supported: {', '.join(sorted(ALLOWED_SERVICE_KEYS))}"
                )

        runtime = service.get("runtime")
        if not isinstance(runtime, str) or runtime not in SERVICE_RUNTIMES:
            self.add_error("service.runtime is required and must be one of: php, python, binary")

        entry = service.get("entry")
        if not isinstance(entry, str) or not entry.strip():
            self.add_error("service.entry is required and must be a relative path inside the plugin directory")
        else:
            if (
                entry.startswith("/")
                or entry.startswith("\\")
                or entry.endswith("/")
                or "\x00" in entry
                or "\\" in entry
                or ".." in entry.split("/")
                or not re.fullmatch(r"[A-Za-z0-9._/-]{1,200}", entry)
            ):
                self.add_error(f"Invalid service.entry '{entry}': must be a safe relative path with no '..' or leading '/'")
            else:
                plugin_real = os.path.realpath(self.plugin_dir)
                entry_real = os.path.realpath(os.path.join(plugin_real, entry))
                if entry_real == plugin_real or not entry_real.startswith(plugin_real + os.sep):
                    self.add_error(f"service.entry '{entry}' escapes plugin directory")
                elif not os.path.isfile(entry_real):
                    self.add_error(f"service.entry file not found: '{entry}'")

        network = service.get("network", "none")
        if not isinstance(network, str) or network not in SERVICE_NETWORK_MODES:
            self.add_error(
                f"Invalid service.network '{network}': must be 'none', 'loopback', 'outbound', or 'outbound_public'"
            )

        if "memory_max" in service:
            memory_max = service["memory_max"]
            if (
                not isinstance(memory_max, str)
                or not re.fullmatch(r"[0-9]{1,5}[KMG]", memory_max)
                or int(memory_max[:-1]) <= 0
            ):
                self.add_error(
                    f"Invalid service.memory_max '{memory_max}': must match ^[0-9]{{1,5}}[KMG]$ (e.g. '256M')"
                )

        if "cpu_quota" in service:
            cpu_quota = service["cpu_quota"]
            if (
                not isinstance(cpu_quota, str)
                or not re.fullmatch(r"[0-9]{1,3}%", cpu_quota)
                or int(cpu_quota[:-1]) <= 0
            ):
                self.add_error(
                    f"Invalid service.cpu_quota '{cpu_quota}': must match ^[0-9]{{1,3}}%$ (e.g. '50%')"
                )

        if "public_http" in service:
            if type(service["public_http"]) is not bool:
                self.add_error("service.public_http must be a boolean")
            else:
                self.service_public_http = service["public_http"]

        if "public_ws" in service:
            if type(service["public_ws"]) is not bool:
                self.add_error("service.public_ws must be a boolean")

        if "hooks" in service:
            svc_hooks = service["hooks"]
            if not isinstance(svc_hooks, list) or not all(
                isinstance(h, str) and re.fullmatch(r"[A-Za-z0-9_.:*-]{1,64}", h) for h in svc_hooks
            ):
                self.add_error("service.hooks must be a list of valid hook names (e.g. ['onCallEnded'])")

    def _validate_hooks(self) -> None:
        data = self.manifest_data
        hooks = data.get("hooks")
        if hooks is None:
            return

        if not isinstance(hooks, dict):
            self.add_error("'hooks' must be a JSON object")
            return

        is_official = data.get("type") == "official"

        for hook_name, hook_val in hooks.items():
            if hook_name not in KNOWN_HOOKS:
                self.add_error(f"Unknown hook '{hook_name}'. Supported: {', '.join(sorted(KNOWN_HOOKS))}")
                continue

            if hook_name == "admin_page":
                if not isinstance(hook_val, dict):
                    self.add_error("hooks.admin_page must be an object (e.g. {'group': 'integrations'} or {'route': '...'})")
                else:
                    route = hook_val.get("route")
                    group = hook_val.get("group")
                    if not route and not group:
                        self.add_error("hooks.admin_page must specify either 'group' or 'route'")
                    if "label" in hook_val and (not isinstance(hook_val["label"], str) or not hook_val["label"].strip()):
                        self.add_error("hooks.admin_page.label must be a non-empty string")
                    if "label_i18n" in hook_val:
                        li18n = hook_val["label_i18n"]
                        if not isinstance(li18n, dict) or not all(isinstance(k, str) and isinstance(v, str) for k, v in li18n.items()):
                            self.add_error("hooks.admin_page.label_i18n must be an object mapping language codes to strings")
                    # A settings schema can render the admin page without a custom template.
                    if not route and not data.get("settings_schema"):
                        page_php = os.path.join(self.plugin_dir, "admin", "page.php")
                        if not os.path.isfile(page_php):
                            self.add_error("hooks.admin_page requires a route or settings_schema; admin/page.php was not found")

            elif hook_name == "worker":
                if hook_val and not self.has_service:
                    tick_php = os.path.join(self.plugin_dir, "worker", "tick.php")
                    if not os.path.isfile(tick_php):
                        self.add_error("hooks.worker is enabled, but worker/tick.php was not found")

            elif hook_name == "public_endpoints":
                if hook_val is True and not self.service_public_http:
                    public_handler = os.path.join(self.plugin_dir, "public", "handler.php")
                    if not os.path.isfile(public_handler):
                        self.add_error("hooks.public_endpoints is enabled, but public/handler.php was not found")
                elif isinstance(hook_val, list):
                    # List of custom route endpoints (e.g. ['/widget-api'])
                    if not is_official and not self.service_public_http:
                        public_handler = os.path.join(self.plugin_dir, "public", "handler.php")
                        if not os.path.isfile(public_handler):
                            self.add_error("hooks.public_endpoints list specified, but public/handler.php was not found")

            elif hook_name == "events":
                if not isinstance(hook_val, list) or not all(isinstance(e, str) for e in hook_val):
                    self.add_error("hooks.events must be a list of event strings (e.g. ['call.ended'])")
                else:
                    # In community plugins or standalone plugins with events, events/handler.php should exist
                    # unless the plugin declares an isolated service daemon handling events over Unix socket.
                    events_handler = os.path.join(self.plugin_dir, "events", "handler.php")
                    if not os.path.isfile(events_handler) and not is_official and not self.has_service:
                        self.add_error("hooks.events declared, but events/handler.php was not found")

            elif hook_name == "user_page":
                if not isinstance(hook_val, dict) or not isinstance(hook_val.get("label", ""), str):
                    self.add_error("hooks.user_page must be an object (e.g. {'label': 'Messages', 'icon': 'fas fa-comment-sms'})")
                elif not os.path.isfile(os.path.join(self.plugin_dir, "user", "page.php")):
                    self.add_error("hooks.user_page specified, but user/page.php was not found")
                else:
                    self.validate_user_page_actions(hook_val)

            elif hook_name == "sync_domain":
                if not isinstance(hook_val, str) or not hook_val.strip():
                    self.add_error("hooks.sync_domain must be a non-empty string domain name")

            elif hook_name == "destination":
                if type(hook_val) is not bool:
                    self.add_error("hooks.destination must be a boolean")
                elif hook_val:
                    dest_php = os.path.join(self.plugin_dir, "destination", "Destination.php")
                    if not os.path.isfile(dest_php):
                        self.add_error("hooks.destination is enabled, but destination/Destination.php was not found")

            elif hook_name == "oauth_resource_metadata":
                if not isinstance(hook_val, str) or not hook_val.strip():
                    self.add_error("hooks.oauth_resource_metadata must be a non-empty handler subpath")
                elif not os.path.isfile(os.path.join(self.plugin_dir, "public", "handler.php")):
                    self.add_error("hooks.oauth_resource_metadata requires public/handler.php, which was not found")

            elif hook_name == "configures":
                if not isinstance(hook_val, str) or not re.match(r"^[a-z0-9_]{1,64}$", hook_val):
                    self.add_error("hooks.configures must be a lowercase alphanumeric/underscore capability name")

            elif hook_name == "settings_validate":
                if not isinstance(hook_val, bool):
                    self.add_error("hooks.settings_validate must be a boolean")
                elif hook_val and not os.path.isfile(os.path.join(self.plugin_dir, "admin", "validate-settings.php")):
                    self.add_error("hooks.settings_validate is enabled, but admin/validate-settings.php was not found")

            elif hook_name == "ai_provider":
                self._validate_ai_provider_hook(hook_val, is_official)

    def _validate_ai_provider_hook(self, hook_val: object, is_official: bool) -> None:
        if hook_val is True:
            if not is_official:
                self.add_error("hooks.ai_provider boolean flag is reserved for official bundled plugins; community plugins must provide a declarative provider object")
            return
        if not isinstance(hook_val, dict):
            self.add_error("hooks.ai_provider must be a JSON object describing the cloud LLM provider")
            return

        for key in hook_val:
            if key not in AI_PROVIDER_ALLOWED_TOP_KEYS:
                self.add_error(f"hooks.ai_provider: unknown key '{key}'")

        pid = hook_val.get("id")
        if not isinstance(pid, str) or not re.fullmatch(r"[a-z][a-z_]{1,17}", pid):
            self.add_error("hooks.ai_provider.id must match ^[a-z][a-z_]{1,17}$")
        elif pid in _load_builtin_ai_provider_ids():
            self.add_error(f"hooks.ai_provider.id '{pid}' collides with a built-in core provider")

        title = hook_val.get("title")
        if not isinstance(title, str) or not title.strip() or len(title.strip()) > 60 or re.search(r"[\x00-\x1F\x7F]", title):
            self.add_error("hooks.ai_provider.title must be a non-empty printable string (1-60 chars)")

        if not _is_safe_public_https_url(hook_val.get("url"), True, 250):
            self.add_error("hooks.ai_provider.url must be a valid public https:// URL")

        if "free" in hook_val and type(hook_val["free"]) is not bool:
            self.add_error("hooks.ai_provider.free must be a boolean")

        if "caps" in hook_val:
            caps = hook_val["caps"]
            if (
                not isinstance(caps, list)
                or not (1 <= len(caps) <= 2)
                or not all(isinstance(c, str) and c in AI_PROVIDER_ALLOWED_CAPS for c in caps)
                or "llm" not in caps
            ):
                self.add_error("hooks.ai_provider.caps must be a list containing 'llm' (and optionally 'embed')")

        llm = hook_val.get("llm")
        if not isinstance(llm, dict):
            self.add_error("hooks.ai_provider.llm must be a JSON object")
            return
        for key in llm:
            if key not in AI_PROVIDER_ALLOWED_LLM_KEYS:
                self.add_error(f"hooks.ai_provider.llm: unknown key '{key}'")

        endpoint = llm.get("endpoint")
        if not _is_safe_public_https_url(endpoint, False, 200):
            self.add_error("hooks.ai_provider.llm.endpoint must be a valid public https:// URL (no query or fragment)")
        elif not urllib.parse.urlsplit(str(endpoint).strip()).path.endswith("/chat/completions"):
            self.add_error("hooks.ai_provider.llm.endpoint path must end with /chat/completions")

        model = llm.get("model")
        if not isinstance(model, str) or not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9._:/-]{0,99}", model):
            self.add_error("hooks.ai_provider.llm.model must be a valid model identifier")

        if "headers" in llm:
            headers = llm["headers"]
            if not isinstance(headers, dict) or len(headers) > 5:
                self.add_error("hooks.ai_provider.llm.headers must be an object with at most 5 headers")
            else:
                for hk, hv in headers.items():
                    if not isinstance(hk, str) or not isinstance(hv, str) or not re.fullmatch(r"[\x20-\x7E]{1,120}", hv):
                        self.add_error(f"hooks.ai_provider.llm.headers contains disallowed header '{hk}'")
                        continue
                    low = hk.lower()
                    if low == "http-referer":
                        continue
                    if not re.fullmatch(r"X-[A-Za-z0-9-]{1,40}", hk) or any(low.startswith(p) for p in AI_PROVIDER_FORBIDDEN_HEADER_PREFIXES):
                        self.add_error(f"hooks.ai_provider.llm.headers contains disallowed header '{hk}'")

        if "model_list" in llm and llm["model_list"] != "":
            if not _is_safe_public_https_url(llm["model_list"], True, 250):
                self.add_error("hooks.ai_provider.llm.model_list must be a valid public https:// URL")

        if "json_mode" in llm and type(llm["json_mode"]) is not bool:
            self.add_error("hooks.ai_provider.llm.json_mode must be a boolean")

        if "models" in hook_val:
            models = hook_val["models"]
            if not isinstance(models, dict):
                self.add_error("hooks.ai_provider.models must be a JSON object")
            else:
                for mk in models:
                    if mk not in AI_PROVIDER_ALLOWED_MODELS_KEYS:
                        self.add_error(f"hooks.ai_provider.models: unknown key '{mk}'")
                if "llm" in models:
                    mlist = models["llm"]
                    if not isinstance(mlist, list) or not (1 <= len(mlist) <= 50) or not all(
                        isinstance(m, str) and re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9._:/-]{0,99}", m) for m in mlist
                    ):
                        self.add_error("hooks.ai_provider.models.llm must be a list of 1-50 valid model names")

        if "test" in hook_val:
            test_cfg = hook_val["test"]
            if not isinstance(test_cfg, dict):
                self.add_error("hooks.ai_provider.test must be a JSON object")
            else:
                for tk in test_cfg:
                    if tk not in AI_PROVIDER_ALLOWED_TEST_KEYS:
                        self.add_error(f"hooks.ai_provider.test: unknown key '{tk}'")
                if not _is_safe_public_https_url(test_cfg.get("url"), True, 250):
                    self.add_error("hooks.ai_provider.test.url must be a valid public https:// URL")
                if test_cfg.get("auth", "bearer") != "bearer":
                    self.add_error("hooks.ai_provider.test.auth must be 'bearer'")
                if "display_field" in test_cfg and test_cfg["display_field"] != "":
                    df = test_cfg["display_field"]
                    if not isinstance(df, str) or not re.fullmatch(r"[a-zA-Z0-9_]+(?:\.[a-zA-Z0-9_]+){0,3}", df):
                        self.add_error("hooks.ai_provider.test.display_field must be a dotted field path (e.g. data.limit_remaining)")
                if "display_prefix" in test_cfg and test_cfg["display_prefix"] != "":
                    dp = test_cfg["display_prefix"]
                    if not isinstance(dp, str) or len(dp) > 16 or re.search(r"[\x00-\x1F\x7F]", dp):
                        self.add_error("hooks.ai_provider.test.display_prefix must be a printable string (max 16 chars)")
                if "display_decimals" in test_cfg:
                    dd = test_cfg["display_decimals"]
                    if type(dd) is not int or not (0 <= dd <= 6):
                        self.add_error("hooks.ai_provider.test.display_decimals must be an integer between 0 and 6")

    def _validate_settings_schema(self) -> None:
        data = self.manifest_data
        schema = data.get("settings_schema")
        if schema is None:
            return

        if not isinstance(schema, list):
            self.add_error("'settings_schema' must be a list of setting definitions")
            return

        seen_keys: set[str] = set()
        for idx, item in enumerate(schema):
            if not isinstance(item, dict):
                self.add_error(f"settings_schema[{idx}] must be a JSON object")
                continue

            key = item.get("key")
            if not key or not isinstance(key, str) or not re.match(r"^[a-zA-Z0-9_]{1,64}$", key):
                self.add_error(f"settings_schema[{idx}]: invalid or missing 'key' (must be alphanumeric/underscore)")
                continue

            if key in seen_keys:
                self.add_error(f"settings_schema: duplicate key '{key}'")
            seen_keys.add(key)
            self.declared_settings.add(key)

            stype = item.get("type")
            if not stype or stype not in VALID_SETTING_TYPES:
                self.add_error(f"settings_schema[{key}]: invalid 'type' '{stype}'. Supported: {', '.join(sorted(VALID_SETTING_TYPES))}")

            if item.get("secret") and stype != "password":
                self.add_error(f"settings_schema[{key}]: 'secret' is true but 'type' is '{stype}' (must be 'password')")

            if stype == "select":
                options = item.get("options")
                if not options or not isinstance(options, (list, dict)):
                    self.add_error(f"settings_schema[{key}]: type 'select' requires an 'options' list or map")

        self._validate_show_when([item for item in schema if isinstance(item, dict)])

    def _validate_show_when(self, schema: list[dict]) -> None:
        """Mirror of PluginSettingsVisibility: the core ignores a broken show_when, the catalog rejects it."""
        fields = {item["key"]: item for item in schema if isinstance(item.get("key"), str)}
        graph: dict[str, list[str]] = {}
        for key, item in fields.items():
            if "show_when" not in item:
                continue
            rule = item["show_when"]
            if not isinstance(rule, dict) or not rule:
                self.add_error(f"settings_schema[{key}]: 'show_when' must be an object of field => value(s)")
                continue
            if len(rule) > 10:
                self.add_error(f"settings_schema[{key}]: 'show_when' may name at most 10 fields")
                continue
            ok = True
            for controller, want in rule.items():
                if controller == key:
                    self.add_error(f"settings_schema[{key}]: 'show_when' cannot depend on the field itself")
                elif controller not in fields:
                    self.add_error(f"settings_schema[{key}]: 'show_when' names unknown field '{controller}'")
                elif fields[controller].get("secret") or fields[controller].get("type") == "password":
                    self.add_error(f"settings_schema[{key}]: 'show_when' cannot depend on secret field '{controller}'")
                else:
                    values = want if isinstance(want, list) else [want]
                    if not values or len(values) > 50 or any(
                        isinstance(v, (dict, list)) or v is None or len(str(v)) > 200 for v in values
                    ):
                        self.add_error(
                            f"settings_schema[{key}]: 'show_when' values for '{controller}' must be 1-50 texts, numbers or true/false"
                        )
                    else:
                        continue
                ok = False
            if ok:
                graph[key] = list(rule.keys())

        state: dict[str, int] = {}

        def walk(node: str, path: list[str]) -> None:
            if state.get(node) == 2:
                return
            if state.get(node) == 1:
                cycle = path[path.index(node):] + [node]
                self.add_error(f"settings_schema: 'show_when' conditions form a cycle: {' -> '.join(cycle)}")
                return
            state[node] = 1
            for nxt in graph.get(node, []):
                walk(nxt, path + [node])
            state[node] = 2

        for node in list(graph):
            walk(node, [])

    def _validate_settings_usage_in_code(self) -> None:
        """Scan PHP files in this plugin for reads of $settings['key'] and ensure they are declared."""
        for root_dir, _, files in os.walk(self.plugin_dir):
            for file_name in files:
                if not file_name.endswith(".php"):
                    continue
                file_path = os.path.join(root_dir, file_name)
                rel_path = os.path.relpath(file_path, self.plugin_dir)

                try:
                    with open(file_path, "r", encoding="utf-8", errors="replace") as f:
                        content = f.read()
                except OSError:
                    continue

                accessed_keys: set[str] = set()

                # $settings['key']
                for m in SETTINGS_DIRECT_READ.findall(content):
                    accessed_keys.add(m)

                # PluginManager::getAllSettings('slug')['key']
                for m in SETTINGS_CHAINED_READ.findall(content):
                    accessed_keys.add(m)

                # Variable assign: $cfg = PluginManager::getAllSettings('slug'); $cfg['key']
                for var_name, assigned_slug in SETTINGS_VAR_ASSIGN.findall(content):
                    if assigned_slug == self.slug:
                        var_read_pattern = re.compile(r"\$" + re.escape(var_name) + r"\s*\[\s*['\"]([a-zA-Z0-9_]+)['\"]\s*\]")
                        for m in var_read_pattern.findall(content):
                            accessed_keys.add(m)

                for k in accessed_keys:
                    if k not in self.declared_settings:
                        self.add_error(
                            f"{rel_path}: reads setting '{k}', but '{k}' is never declared in plugin.json settings_schema"
                        )

    def _lex_sql_statements(self, raw_sql: str, rel_label: str) -> list[tuple[str, str]] | None:
        """Mirror PluginSchemaValidator::parseAndValidate() lexer: reject /*! comments, track quotes."""
        n = len(raw_sql)
        i = 0
        clean_buf: list[str] = []
        unquoted_buf: list[str] = []
        parts: list[tuple[str, str]] = []
        while i < n:
            ch = raw_sql[i]
            if ch == "'":
                clean_buf.append("'")
                unquoted_buf.append("''")
                i += 1
                closed = False
                while i < n:
                    c = raw_sql[i]
                    clean_buf.append(c)
                    i += 1
                    if c == "'":
                        if i < n and raw_sql[i] == "'":
                            clean_buf.append("'")
                            i += 1
                            continue
                        closed = True
                        break
                if not closed:
                    self.add_error(f"{rel_label} security violation: unterminated string literal")
                    return None
                continue
            if ch == "`":
                clean_buf.append("`")
                unquoted_buf.append("`")
                i += 1
                closed = False
                while i < n:
                    c = raw_sql[i]
                    clean_buf.append(c)
                    unquoted_buf.append(c)
                    i += 1
                    if c == "`":
                        if i < n and raw_sql[i] == "`":
                            clean_buf.append("`")
                            unquoted_buf.append("`")
                            i += 1
                            continue
                        closed = True
                        break
                if not closed:
                    self.add_error(f"{rel_label} security violation: unterminated identifier")
                    return None
                continue
            if ch == "/" and i + 1 < n and raw_sql[i + 1] == "*":
                if i + 2 < n and raw_sql[i + 2] == "!":
                    self.add_error(f"{rel_label} security violation: executable SQL comments (/*! ... */) are not allowed")
                    return None
                end = raw_sql.find("*/", i + 2)
                if end == -1:
                    self.add_error(f"{rel_label} security violation: unterminated block comment")
                    return None
                clean_buf.append(" ")
                unquoted_buf.append(" ")
                i = end + 2
                continue
            if (ch == "-" and i + 1 < n and raw_sql[i + 1] == "-") or ch == "#":
                nl = raw_sql.find("\n", i)
                i = n if nl == -1 else nl
                clean_buf.append(" ")
                unquoted_buf.append(" ")
                continue
            if ch == ";":
                c_trim = "".join(clean_buf).strip()
                u_trim = "".join(unquoted_buf).strip()
                if c_trim or u_trim:
                    parts.append((c_trim, u_trim))
                clean_buf.clear()
                unquoted_buf.clear()
                i += 1
                continue
            clean_buf.append(ch)
            unquoted_buf.append(ch)
            i += 1
        c_trim = "".join(clean_buf).strip()
        u_trim = "".join(unquoted_buf).strip()
        if c_trim or u_trim:
            parts.append((c_trim, u_trim))
        return parts

    def _validate_core_contracts(self) -> None:
        """Verify plugin PHP code only references valid core RBAC module/action keys and audit log domains."""
        core_modules = _load_core_rbac_modules(self.core_root)
        core_audit_domains = _load_core_audit_domains(self.core_root)
        if not core_modules and not core_audit_domains:
            return

        skip_dirs = {"tests", "vendor", "node_modules", "__pycache__"}
        for root_dir, dirs, files in os.walk(self.plugin_dir):
            dirs[:] = [d for d in dirs if d not in skip_dirs]
            for file_name in sorted(files):
                if not file_name.endswith(".php"):
                    continue
                path = os.path.join(root_dir, file_name)
                rel = os.path.relpath(path, self.plugin_dir)
                try:
                    with open(path, "r", encoding="utf-8", errors="replace") as fh:
                        src = _strip_php_comments(fh.read())
                except OSError:
                    continue

                if core_modules:
                    for m in RBAC_CALL_RE.finditer(src):
                        fn_name = m.group(1)
                        mod_key = m.group(3)
                        action = m.group(5)
                        if mod_key not in core_modules:
                            self.add_error(
                                f"{rel}: unknown RBAC module key '{mod_key}' in {fn_name}() "
                                "(not in core RoleRepository::modulesDefinition())"
                            )
                        elif action and action not in core_modules[mod_key]:
                            allowed = ", ".join(sorted(core_modules[mod_key]))
                            self.add_error(
                                f"{rel}: unsupported RBAC action '{action}' for module '{mod_key}' in {fn_name}() "
                                f"(allowed: {allowed})"
                            )

                if core_audit_domains:
                    for m in AUDIT_CALL_RE.finditer(src):
                        dom = m.group(2)
                        if dom not in core_audit_domains:
                            self.add_error(
                                f"{rel}: unknown audit domain '{dom}' in writeAuditLog() "
                                "(not registered in core AuditLogController)"
                            )

    def _validate_database_schema(self) -> None:
        """Enforce plg_* prefix and security rules on schema.sql and migrations/install.sql."""
        schema_candidates = [
            ("schema.sql", os.path.join(self.plugin_dir, "schema.sql")),
            ("migrations/install.sql", os.path.join(self.plugin_dir, "migrations", "install.sql")),
        ]
        present = [(lbl, p) for lbl, p in schema_candidates if os.path.isfile(p)]
        if not present:
            return

        created_tables: list[str] = []
        for rel_label, schema_file in present:
            try:
                with open(schema_file, "r", encoding="utf-8", errors="replace") as f:
                    raw_sql = f.read()
            except OSError as e:
                self.add_error(f"Failed to read {rel_label}: {e}")
                continue

            parts = self._lex_sql_statements(raw_sql, rel_label)
            if parts is None:
                continue

            for stmt, unquoted in parts:
                if FORBIDDEN_SQL_KEYWORDS.search(unquoted) or CREATE_TABLE_AS_RE.search(unquoted):
                    self.add_error(f"{rel_label} security violation: statement contains forbidden SQL keyword or core table reference")
                    continue

                m = CREATE_TABLE_STRICT_RE.match(stmt)
                if not m:
                    self.add_error(f"{rel_label} violation: only 'CREATE TABLE [IF NOT EXISTS] plg_<name> (...)' statements are allowed")
                    continue

                tbl_name = m.group(1).lower()
                if not re.fullmatch(r"plg_[a-z0-9_]{2,58}", tbl_name):
                    self.add_error(f"{rel_label} security violation: table '{tbl_name}' must start with 'plg_' prefix")
                else:
                    created_tables.append(tbl_name)

        # Check declared tables in plugin.json
        declared_tables = self.manifest_data.get("tables")
        if declared_tables is not None:
            if not isinstance(declared_tables, list):
                self.add_error("plugin.json 'tables' must be a list of table names")
            else:
                for t in declared_tables:
                    if not str(t).startswith("plg_"):
                        self.add_error(f"plugin.json 'tables' entry '{t}' must start with 'plg_' prefix")
                for created in created_tables:
                    if created not in declared_tables:
                        self.add_warning(f"schema.sql creates table '{created}', but it is not listed in plugin.json 'tables'")

    def _validate_view_markup(self) -> None:
        """A plugin's admin/user pages are portal screens: the shared UI Kit owns the table frame
        and fixed inline styles drift exactly like templates/views (web/bin/smoke.php rules 0c
        and 0h, 2026-11-06). The same limits apply to plugin view files; lib/, worker/ and other
        code that only builds strings is out of scope."""
        for view_dir in ("admin", "user"):
            dir_path = os.path.join(self.plugin_dir, view_dir)
            if not os.path.isdir(dir_path):
                continue
            for root_dir, _, files in os.walk(dir_path):
                for file_name in sorted(files):
                    if not file_name.endswith(".php"):
                        continue
                    path = os.path.join(root_dir, file_name)
                    rel = os.path.relpath(path, self.plugin_dir)
                    try:
                        with open(path, "r", encoding="utf-8", errors="replace") as f:
                            src = f.read()
                    except OSError:
                        continue

                    if re.search(r"<table\b", src, re.IGNORECASE):
                        self.add_error(f"{rel}: hand-written <table>: use uiTableOpen() / uiTableClose() (see /ui-kit)")

                    old_markup = re.search(
                        r'class="(table(?: [^"]*)?|modal fade[^"]*|modal-backdrop|modal-dialog[^"]*|modal-content|modal-close|btn-close|close)"',
                        src,
                    )
                    if old_markup:
                        self.add_error(f'{rel}: old markup class="{old_markup.group(1)}": use the shared UI Kit classes')

                    if re.search(r'<div\s+class="modal-footer\b', src):
                        self.add_error(f"{rel}: hand-written modal-footer: use uiModalFooter()")

                    # Fixed inline styles: strip script/style blocks and PHP first — display:
                    # toggles, CSS custom-property declarations (--prop: val), and values PHP
                    # computes are allowed, matching web/bin/smoke.php rules 0c and 0j.
                    html = re.sub(r"<script\b.*?</script>|<style\b.*?</style>|<\?(?:php|=).*?\?>", "@php@", src, flags=re.IGNORECASE | re.DOTALL)
                    for m in re.finditer(r'<[a-zA-Z][^<>]*?\sstyle="([^"@]*)"', html):
                        style = m.group(1)
                        is_custom_prop = re.match(r"^\s*--[\w-]+\s*:", style) is not None
                        if re.match(r"^\s*(display:\s*[\w-]+;?\s*)?$", style) or "url(" in style or is_custom_prop:
                            continue
                        self.add_error(f'{rel}: fixed inline style "{style}": use a class (see assets/css/ui/utilities.css)')

                    for m in re.finditer(r'<a\b[^>]*\btarget\s*=\s*["\']_blank["\'][^>]*>', html, re.IGNORECASE):
                        tag = m.group(0)
                        if not re.search(r'\brel\s*=\s*["\'][^"\']*\b(?:noopener|noreferrer)\b[^"\']*["\']', tag, re.IGNORECASE):
                            self.add_error(f'{rel}: target="_blank" link without rel="noopener" or rel="noreferrer"')

    def _validate_filesystem_hygiene(self) -> None:
        """Reject broken/escaping symlinks and stray editor/OS artifacts inside a plugin."""
        plugin_real = os.path.realpath(self.plugin_dir)
        allowed_shared_roots = (
            os.path.realpath(os.path.join(os.path.dirname(self.plugin_dir), "shared")),
            os.path.realpath(os.path.join(os.path.dirname(os.path.dirname(self.plugin_dir)), "shared")),
        )
        cache_dirs = {"__pycache__", ".pytest_cache", ".mypy_cache", ".ruff_cache"}

        for root_dir, dirs, files in os.walk(self.plugin_dir):
            kept_dirs: list[str] = []
            for d in dirs:
                d_full = os.path.join(root_dir, d)
                rel_d = os.path.relpath(d_full, self.plugin_dir)
                if os.path.islink(d_full):
                    self.add_error(f"{rel_d}: directory symlinks are not allowed inside a plugin")
                    continue
                if d in cache_dirs:
                    continue
                kept_dirs.append(d)
            dirs[:] = kept_dirs

            for file_name in files:
                f_full = os.path.join(root_dir, file_name)
                rel_f = os.path.relpath(f_full, self.plugin_dir)
                if os.path.islink(f_full):
                    target_real = os.path.realpath(f_full)
                    if not os.path.exists(f_full) or not os.path.isfile(target_real):
                        self.add_error(f"{rel_f}: broken or non-regular symlink inside plugin")
                        continue
                    in_plugin = target_real.startswith(plugin_real + os.sep)
                    in_shared = any(
                        os.path.isdir(sr) and target_real.startswith(sr + os.sep)
                        for sr in allowed_shared_roots
                    )
                    if not in_plugin and not in_shared:
                        self.add_error(f"{rel_f}: symlink target escapes plugin and plugins/shared directory")
                    continue

                if file_name in (".DS_Store", "Thumbs.db") or file_name.endswith((".swp", ".orig", ".rej", "~")):
                    self.add_error(f"{rel_f}: stray editor/OS artifact must not be inside a plugin")

    def _validate_php_syntax(self) -> None:
        """Run php -l on every PHP file in this plugin."""
        for root_dir, _, files in os.walk(self.plugin_dir):
            for file_name in files:
                if not file_name.endswith(".php"):
                    continue
                php_file = os.path.join(root_dir, file_name)
                rel_path = os.path.relpath(php_file, self.plugin_dir)

                res = subprocess.run(["php", "-l", php_file], capture_output=True, text=True)
                if res.returncode != 0:
                    err_msg = res.stderr.strip() or res.stdout.strip()
                    self.add_error(f"PHP syntax error in {rel_path}: {err_msg}")


def check_all_catalog_plugins(plugins_root: str, check_php_syntax: bool = True, core_root: str = ROOT) -> int:
    if not os.path.isdir(plugins_root):
        print(f"Plugins directory not found: {plugins_root}", file=sys.stderr)
        return 1

    total_plugins = 0
    total_errors = 0
    total_warnings = 0

    print(f"Scanning plugins in: {plugins_root}\n")

    for entry in sorted(os.listdir(plugins_root)):
        full_path = os.path.join(plugins_root, entry)
        if not os.path.isdir(full_path) or entry == "shared":
            continue  # Skip files like README.md and shared helper library directories

        validator = PluginValidator(full_path, slug=entry, check_php_syntax=check_php_syntax, core_root=core_root)
        total_plugins += 1
        success = validator.validate()

        if validator.warnings:
            for w in validator.warnings:
                print(w)
            total_warnings += len(validator.warnings)

        if not success:
            for e in validator.errors:
                print(e, file=sys.stderr)
            total_errors += len(validator.errors)
        else:
            p_type = validator.manifest_data.get("type", "community")
            version = validator.manifest_data.get("version", "1.0.0")
            author = validator.manifest_data.get("author", "Unknown")
            print(f"✓ {entry:<16} v{version:<7} [{p_type:<9}] by {author}")

    print("\n" + "=" * 55)
    print(f"Results: {total_plugins} plugin(s) inspected, {total_errors} error(s), {total_warnings} warning(s).")
    return 1 if total_errors > 0 else 0


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--plugin", help="Check a specific plugin by slug under plugins/")
    parser.add_argument("--path", help="Check a specific plugin directory anywhere on disk")
    parser.add_argument("--plugins-dir", help="Check all plugin directories under a given directory")
    parser.add_argument("--no-php-lint", action="store_true", help="Skip php -l syntax check")
    parser.add_argument("--root", help="Override repository root directory")
    args = parser.parse_args(argv)

    root_dir = os.path.abspath(args.root) if args.root else ROOT
    plugins_dir = os.path.abspath(args.plugins_dir) if args.plugins_dir else os.path.join(root_dir, "plugins")
    check_syntax = not args.no_php_lint

    if args.path:
        target_path = os.path.abspath(args.path)
        validator = PluginValidator(target_path, check_php_syntax=check_syntax, core_root=root_dir)
        ok = validator.validate()
        for w in validator.warnings:
            print(w)
        for e in validator.errors:
            print(e, file=sys.stderr)
        if ok:
            print(f"✓ Plugin at '{target_path}' passed validation.")
            return 0
        return 1

    if args.plugin:
        target_path = os.path.join(plugins_dir, args.plugin)
        validator = PluginValidator(target_path, slug=args.plugin, check_php_syntax=check_syntax, core_root=root_dir)
        ok = validator.validate()
        for w in validator.warnings:
            print(w)
        for e in validator.errors:
            print(e, file=sys.stderr)
        if ok:
            print(f"✓ Plugin '{args.plugin}' passed validation.")
            return 0
        return 1

    return check_all_catalog_plugins(plugins_dir, check_php_syntax=check_syntax, core_root=root_dir)


if __name__ == "__main__":
    sys.exit(main())
