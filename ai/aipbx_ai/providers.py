"""The provider catalogue: what the AI service needs to know about each cloud provider.

providers.json is the one place for built-in providers. The portal reads the same file
(web/src/services/ai/AiProviderManifest.php), so the address, the default model and the "own address"
rule cannot differ between the two. Enabled declarative `hooks.ai_provider` community plugins are
synced by the portal into `/var/lib/aipbx/plugin-ai-providers.json` (overridable via
`AIPBX_PLUGIN_AI_PROVIDERS_FILE` for tests) and reloaded automatically on mtime change without
restarting the AI service.

This module imports nothing from the service (stdlib only, Layer 0): cloud_llm, cloud_stt, realtime
and secret_refs read from it, never the other way round.
"""
import ipaddress
import json
import os
import re
import urllib.parse

_PATH = os.path.join(os.path.dirname(os.path.abspath(__file__)), "providers.json")
with open(_PATH, encoding="utf-8") as _f:
    _BUILTINS = json.load(_f)["providers"]

CATALOGUE = _BUILTINS

PLUGIN_REGISTRY_DEFAULT = "/var/lib/aipbx/plugin-ai-providers.json"
_BUILTIN_RESERVED = frozenset(_BUILTINS) | frozenset({"azure", "google", "polly"})
_PROVIDER_ID_RE = re.compile(r"^[a-z][a-z_]{1,17}$")
_MODEL_RE = re.compile(r"^[A-Za-z0-9][A-Za-z0-9._:/-]{0,99}$")
_HOST_RE = re.compile(r"^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$")
_HEADER_NAME_RE = re.compile(r"^X-[A-Za-z0-9-]{1,40}$")
_HEADER_VAL_RE = re.compile(r"^[\x20-\x7E]{1,120}$")
_FORBIDDEN_HEADER_PREFIXES = (
    "x-forwarded-",
    "x-original-",
    "x-rewrite-",
    "x-real-",
    "x-api-key",
    "x-auth",
    "proxy-",
)
_BLOCKED_HOSTS = frozenset({
    "localhost",
    "localhost.localdomain",
    "metadata.goog",
    "metadata.google.internal",
    "instance-data",
    "instance-data.ec2.internal",
})
_BLOCKED_SUFFIXES = (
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

_plugin_cache = {"path": None, "sig": None, "data": {}}


def _is_non_canonical_ipv4(host):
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


def _is_safe_public_https_endpoint(url):
    if not isinstance(url, str):
        return False
    url = url.strip()
    if not url or len(url) > 200 or any(c in url for c in " \t\r\n#\\?@") or any(ord(c) < 32 or ord(c) == 127 for c in url):
        return False
    parts = urllib.parse.urlsplit(url)
    if parts.scheme != "https" or parts.username or parts.password or parts.query or parts.fragment:
        return False
    try:
        port = parts.port
    except ValueError:
        return False
    if port is not None and port != 443:
        return False
    host = (parts.hostname or "").rstrip(".").lower()
    if not host or not _HOST_RE.fullmatch(host) or _is_non_canonical_ipv4(host):
        return False
    try:
        ipaddress.ip_address(host)
        return False
    except ValueError:
        pass
    if host in _BLOCKED_HOSTS or any(host.endswith(suf) for suf in _BLOCKED_SUFFIXES):
        return False
    return parts.path.endswith("/chat/completions")


def _is_safe_header(name, value):
    if not isinstance(name, str) or not isinstance(value, str) or not _HEADER_VAL_RE.fullmatch(value):
        return False
    low = name.lower()
    if low == "http-referer":
        return True
    if not _HEADER_NAME_RE.fullmatch(name):
        return False
    return not any(low.startswith(pref) for pref in _FORBIDDEN_HEADER_PREFIXES)


def _validate_plugin_entry(name, entry):
    if not isinstance(name, str) or not _PROVIDER_ID_RE.fullmatch(name) or name in _BUILTIN_RESERVED:
        return None
    if not isinstance(entry, dict):
        return None
    llm = entry.get("llm")
    if not isinstance(llm, dict):
        return None
    endpoint = llm.get("endpoint")
    model = llm.get("model")
    if not _is_safe_public_https_endpoint(endpoint) or not isinstance(model, str) or not _MODEL_RE.fullmatch(model):
        return None
    headers_raw = llm.get("headers") or {}
    if not isinstance(headers_raw, dict) or len(headers_raw) > 5:
        return None
    headers = {}
    for hk, hv in headers_raw.items():
        if not _is_safe_header(hk, hv):
            return None
        headers[hk] = hv
    json_mode = llm.get("json_mode", False)
    if not isinstance(json_mode, bool):
        return None
    norm_llm = {"endpoint": endpoint.strip(), "model": model}
    if headers:
        norm_llm["headers"] = headers
    if json_mode:
        norm_llm["json_mode"] = True
    return {"llm": norm_llm}


def plugin_registry_path():
    env_path = os.environ.get("AIPBX_PLUGIN_AI_PROVIDERS_FILE", "").strip()
    return env_path or PLUGIN_REGISTRY_DEFAULT


def reset_cache():
    _plugin_cache["path"] = None
    _plugin_cache["sig"] = None
    _plugin_cache["data"] = {}


def _plugin_providers():
    path = plugin_registry_path()
    try:
        st = os.lstat(path)
    except OSError:
        _plugin_cache.update({"path": path, "sig": None, "data": {}})
        return {}
    if not os.path.isfile(path) or os.path.islink(path) or st.st_size > 262144:
        return {}
    sig = (st.st_mtime_ns, st.st_size)
    if _plugin_cache["path"] == path and _plugin_cache["sig"] == sig:
        return _plugin_cache["data"]
    try:
        with open(path, encoding="utf-8") as fh:
            raw = json.load(fh)
    except (OSError, ValueError):
        return {}
    raw_providers = raw.get("providers") if isinstance(raw, dict) else None
    if not isinstance(raw_providers, dict):
        _plugin_cache.update({"path": path, "sig": sig, "data": {}})
        return {}
    valid = {}
    for name, entry in raw_providers.items():
        norm = _validate_plugin_entry(name, entry)
        if norm is not None:
            valid[name] = norm
    _plugin_cache.update({"path": path, "sig": sig, "data": valid})
    return valid


def catalogue():
    """Built-in providers merged with enabled declarative plugin providers (built-ins win)."""
    plugins = _plugin_providers()
    if not plugins:
        return _BUILTINS
    return {**plugins, **_BUILTINS}


def _llm(name):
    return (catalogue().get(name) or {}).get("llm") or {}


# Static built-in snapshots kept for backwards compatibility with existing callers/tests.
LLM_ENDPOINTS = {name: (_BUILTINS[name].get("llm") or {}).get("endpoint") for name, p in _BUILTINS.items() if "llm" in p}
LLM_MODELS = {name: (_BUILTINS[name].get("llm") or {})["model"] for name, p in _BUILTINS.items() if "llm" in p and (_BUILTINS[name].get("llm") or {}).get("model")}
LLM_HEADERS = {name: (_BUILTINS[name].get("llm") or {})["headers"] for name in _BUILTINS if (_BUILTINS[name].get("llm") or {}).get("headers")}
JSON_MODE = tuple(name for name, p in _BUILTINS.items() if (p.get("llm") or {}).get("json_mode"))
OWN_ADDRESS = tuple(name for name, p in _BUILTINS.items() if p.get("own_address"))
PRIVATE_OK = tuple(name for name, p in _BUILTINS.items() if p.get("private_ok"))
KEYLESS = tuple(name for name, p in _BUILTINS.items() if p.get("keyless"))


def has_llm(name):
    entry = catalogue().get(name)
    return isinstance(entry, dict) and "llm" in entry


def llm_endpoint(name):
    return _llm(name).get("endpoint")


def llm_model(name):
    return _llm(name).get("model")


def llm_headers(name):
    return dict(_llm(name).get("headers") or {})


def is_json_mode(name):
    return bool(_llm(name).get("json_mode"))


def is_own_address(name):
    return bool((catalogue().get(name) or {}).get("own_address"))


def is_private_ok(name):
    return bool((catalogue().get(name) or {}).get("private_ok"))


def is_keyless(name):
    return bool((catalogue().get(name) or {}).get("keyless"))


def stt_model(name, default=""):
    """The speech-to-text model used when an account names none."""
    return (catalogue().get(name, {}).get("stt") or {}).get("model") or default


def realtime_model(name, default=""):
    """The Realtime model used when an account names none."""
    return (catalogue().get(name, {}).get("realtime") or {}).get("model") or default
