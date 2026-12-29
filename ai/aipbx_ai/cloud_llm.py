"""Understanding a caller with a cloud language model (stdlib only).

A voice-requests or routing-by-speech application may let a cloud model
decide which request the caller meant: its config then has
"understand": "cloud" and "llm_cloud": {"provider", "api_key", "model"},
sent by the portal from AI -> Cloud services.

A language model reads the list and may answer "none" when the caller wants
something else entirely ("I'd like to order a pizza"). Language models are
not run on the PBX itself, they are used from the cloud.

The model gets the requests (id, name, keywords, examples) and what the
caller said, and must answer with JSON {"intent": "<id>" | "none",
"confidence": 0..1}. Temperature 0. When the provider does not answer in
time, answers something else, or names an unknown id, ``classify`` raises
CloudLlmError and the caller falls back to keyword matching.

The key is stored with the app config ($AIPBX_AI_DATA/apps/<id>.json, mode
0600) like the cloud speech-to-text key, and never returned by the API.
"""
import http.client
import json
import re
import socket
import urllib.parse

from . import net, providers

# The addresses, default models and provider rules come from providers.json (providers.py): the portal reads the
# same file. OpenAI-compatible chat completions and Google's Gemini API; NVIDIA NIM and Qwen speak the OpenAI API
# too; "openai_compat" is any other such service at an address the administrator gives (DeepSeek, Mistral,
# Together, an Ollama or vLLM server ...).
ENDPOINTS = providers.LLM_ENDPOINTS
# Small, fast and cheap models that follow a JSON instruction reliably.
DEFAULT_MODELS = providers.LLM_MODELS
# Providers known to accept response_format {"type": "json_object"}; for the
# others the prompt asks for JSON and the answer is searched for it.
JSON_MODE = providers.JSON_MODE
# Providers whose address may be given (Qwen: international or mainland China).
OWN_ADDRESS = providers.OWN_ADDRESS
PROVIDERS = tuple(ENDPOINTS)
_BASE_URL = re.compile(r"^https?://[^\s/?#@]+(/[^\s?#]*)?$")
TIMEOUT = 6           # the caller is waiting on the line
_MODEL = re.compile(r"^[A-Za-z0-9][A-Za-z0-9._:/-]{0,99}$")
ALLOW_PRIVATE_URLS = False


def _is_forbidden_ip(ip, allow_private=False, allow_loopback=False):
    return net.is_forbidden_ip(ip, allow_private=allow_private, allow_loopback=allow_loopback)


def assert_public_url(url, *, resolve=True, allow_private=False, allow_loopback=False):
    """Validates an http(s) URL and rejects loopback, link-local, reserved, or public cleartext hosts."""
    try:
        net.validate_url(
            url,
            schemes=("http", "https"),
            allow_cleartext=(allow_private or allow_loopback),
            allow_public_cleartext=False,
            resolve=resolve,
            allow_private=allow_private,
            allow_loopback=allow_loopback,
            resolver=socket.getaddrinfo,
        )
    except OSError as e:
        raise ValueError("hostname could not be resolved") from e
    return url


class CloudLlmError(Exception):
    pass


def check_model(value, label):
    """A model name of the account settings; ValueError when it is not a safe name."""
    if not isinstance(value, str) or not _MODEL.match(value):
        raise ValueError(f"{label}.model is not valid")
    return value


def check_number(value, label, lo, hi, integer=False):
    if isinstance(value, bool) or not isinstance(value, (int, float)) or not lo <= value <= hi \
            or (integer and value != int(value)):
        raise ValueError(f"{label} must be {'a whole number' if integer else 'a number'} from {lo} to {hi}")
    return int(value) if integer else float(value)


def _settings(cfg):
    """The per-account settings of llm_cloud that are present: temperature 0..2, max_tokens 16..4096."""
    out = {}
    if cfg.get("temperature") is not None:
        out["temperature"] = check_number(cfg["temperature"], "llm_cloud.temperature", 0, 2)
    if cfg.get("max_tokens") is not None:
        out["max_tokens"] = check_number(cfg["max_tokens"], "llm_cloud.max_tokens", 16, 4096, integer=True)
    return out


def validate(cfg):
    """Normalised llm_cloud settings, or ValueError."""
    if not isinstance(cfg, dict):
        raise ValueError("llm_cloud must be an object")
    if 'secret_ref' in cfg:
        from .secret_refs import validate_reference
        out = validate_reference(cfg, "llm")
        if cfg.get("model"):
            out["model"] = check_model(cfg["model"], "llm_cloud")
        if cfg.get("base_url") and providers.is_own_address(cfg["provider"]):
            out["base_url"] = _check_base(cfg["base_url"], cfg["provider"])
        return {**out, **_settings(cfg)}
    provider = cfg.get("provider")
    if not providers.has_llm(provider):
        raise ValueError("llm_cloud.provider is not supported")
    key = cfg.get("api_key") or ""
    keyless = providers.is_keyless(provider)
    if not isinstance(key, str) or any(c in key for c in "\r\n") or len(key.strip()) > 400 \
            or (not keyless and len(key.strip()) < 8):
        raise ValueError("llm_cloud.api_key is missing")
    model = cfg.get("model") or providers.llm_model(provider)
    if not isinstance(model, str) or not _MODEL.match(model):
        raise ValueError("llm_cloud.model is not valid")
    out = {"provider": provider, "api_key": key.strip(), "model": model, **_settings(cfg)}
    base = cfg.get("base_url")
    if providers.is_own_address(provider) and base:
        out["base_url"] = _check_base(base, provider)
    elif providers.is_keyless(provider):
        raise ValueError("llm_cloud.base_url is missing")
    return out


def _check_base(base, provider):
    if not isinstance(base, str) or len(base) > 200 or not _BASE_URL.match(base.rstrip("/")):
        raise ValueError("llm_cloud.base_url is not valid")
    allow = ALLOW_PRIVATE_URLS or providers.is_private_ok(provider)
    try:
        assert_public_url(base.rstrip("/"), resolve=False, allow_private=allow, allow_loopback=allow)
    except ValueError:
        raise ValueError("llm_cloud.base_url is not valid") from None
    return base.rstrip("/")


def prompt(transcript, intents):
    """The instruction: the requests and what the caller said."""
    lines = []
    for intent in intents:
        parts = [f'id "{intent["id"]}"', f'name "{intent.get("name") or intent["id"]}"']
        if intent.get("keywords"):
            parts.append("keywords: " + ", ".join(intent["keywords"]))
        if intent.get("examples"):
            parts.append("examples: " + " | ".join(intent["examples"]))
        lines.append("- " + "; ".join(parts))
    return (
        "You route callers of a telephone line. A speech recogniser wrote down what the caller said; "
        "it may contain recognition errors, so judge by meaning, not by exact words.\n"
        "Requests:\n" + "\n".join(lines) + "\n\n"
        f"The caller said: \"{transcript}\"\n\n"
        "Which request does the caller mean? Answer \"none\" when it is none of them, or when the words "
        "are too unclear to decide. Reply with JSON only: "
        "{\"intent\": \"<id or none>\", \"confidence\": <0 to 1>}"
    )


# Current Claude models (the 5 family) refuse temperature 0, think before they answer and count that
# thinking toward max_tokens: no temperature, room for the thinking, and the lowest effort, because a
# caller is waiting on the line. Older Claude models accept the same body without the effort field.
_CLAUDE_EFFORT = re.compile(r"^claude-(haiku|sonnet|opus|fable|mythos)-5")
CLAUDE_MIN_TOKENS = 2048


def claude_body(model, text, max_tokens, system=None):
    """The Messages API body for one instruction (with ephemeral prompt caching on `system`)."""
    body = {"model": model, "max_tokens": max(CLAUDE_MIN_TOKENS, int(max_tokens or 0)),
            "messages": [{"role": "user", "content": text}]}
    if system:
        body["system"] = [{"type": "text", "text": system, "cache_control": {"type": "ephemeral"}}]
    if _CLAUDE_EFFORT.match(model or ""):
        body["output_config"] = {"effort": "low"}
    return body


def claude_text(d):
    """The first text block of a Messages API answer (thinking blocks come first); None when there is none."""
    try:
        return next(b["text"] for b in d["content"] if isinstance(b, dict) and b.get("type", "text") == "text")
    except (KeyError, TypeError, StopIteration):
        return None


def gemini_text(d):
    """Joins non-thought text parts from a Gemini generateContent response; None when there is none."""
    try:
        parts = d["candidates"][0]["content"]["parts"]
    except (KeyError, IndexError, TypeError):
        return None
    if not isinstance(parts, list):
        return None
    texts = [
        p["text"]
        for p in parts
        if isinstance(p, dict) and not p.get("thought") and isinstance(p.get("text"), str)
    ]
    return "".join(texts) if texts else None


def extract_json_object(raw, prefer_key=None):
    """Extracts a balanced JSON object from `raw` using JSONDecoder.raw_decode."""
    text = str(raw or "")
    decoder = json.JSONDecoder()
    first = None
    pos = 0
    while True:
        idx = text.find("{", pos)
        if idx < 0:
            return first
        try:
            obj, end = decoder.raw_decode(text, idx)
        except ValueError:
            pos = idx + 1
            continue
        if isinstance(obj, dict):
            if prefer_key is None or prefer_key in obj:
                return obj
            if first is None:
                first = obj
        pos = end


def _post(url, headers, body, allow_private=ALLOW_PRIVATE_URLS):
    try:
        raw = net.http_request(
            "POST",
            url,
            headers=dict(headers, **{"Content-Type": "application/json", "User-Agent": "aipbx-ai"}),
            body=json.dumps(body).encode("utf-8"),
            timeout=TIMEOUT,
            max_bytes=1024 * 1024,
            allow_private=allow_private,
            allow_loopback=allow_private,
            allow_cleartext=allow_private,
            allow_public_cleartext=False,
            resolver=socket.getaddrinfo,
        )
        return json.loads(raw.decode("utf-8"))
    except net.HttpResponseError as e:
        raise CloudLlmError(f"{e.status}") from None
    except (TimeoutError, ValueError, OSError, http.client.HTTPException, net.ResponseTooLargeError) as e:
        raise CloudLlmError(type(e).__name__) from None


def _answer_text(cfg, text, post, system=None):
    from .secret_refs import resolve
    try:
        cfg = validate(resolve(cfg))
    except ValueError:
        raise CloudLlmError("credential unavailable") from None
    provider, model = cfg["provider"], cfg["model"]
    temperature = cfg.get("temperature", 0)
    if provider == "google_ai":
        generation = {"temperature": temperature, "responseMimeType": "application/json"}
        if cfg.get("max_tokens"):
            generation["maxOutputTokens"] = cfg["max_tokens"]
        if re.match(r"^gemini-2\.5-flash\b", model or ""):
            generation["thinkingConfig"] = {"thinkingBudget": 0}
        payload = {"contents": [{"parts": [{"text": text}]}], "generationConfig": generation}
        if system:
            payload["systemInstruction"] = {"parts": [{"text": system}]}
        d = post(providers.llm_endpoint(provider).format(model=urllib.parse.quote(model, safe="")), {"x-goog-api-key": cfg["api_key"]}, payload)
        answer = gemini_text(d)
        if answer is None:
            raise CloudLlmError("no answer")
        return answer
    if provider == "claude":
        d = post(providers.llm_endpoint(provider), {"x-api-key": cfg["api_key"], "anthropic-version": "2023-06-01"},
                 claude_body(model, text, cfg.get("max_tokens") or 512, system=system))
        answer = claude_text(d)
        if answer is None:
            raise CloudLlmError("no answer")
        return answer
    url = cfg["base_url"] + "/chat/completions" if cfg.get("base_url") else providers.llm_endpoint(provider)
    messages = [{"role": "system", "content": system}, {"role": "user", "content": text}] if system else [{"role": "user", "content": text}]
    body = {"model": model, "temperature": temperature, "messages": messages}
    if cfg.get("max_tokens"):
        body["max_tokens"] = cfg["max_tokens"]
    if providers.is_json_mode(provider):
        body["response_format"] = {"type": "json_object"}
    req_headers = providers.llm_headers(provider)
    if cfg["api_key"]:
        req_headers["Authorization"] = "Bearer " + cfg["api_key"]
    if post is _post:
        d = _post(url, req_headers, body, allow_private=(ALLOW_PRIVATE_URLS or providers.is_private_ok(provider)))
    else:
        d = post(url, req_headers, body)
    try:
        return d["choices"][0]["message"]["content"]
    except (KeyError, IndexError, TypeError):
        raise CloudLlmError("no answer") from None


def answer_text(cfg, text, post=_post, system=None):
    """The model's raw answer to one instruction; CloudLlmError when unusable."""
    return _answer_text(cfg, text, post, system=system)


def classify(cfg, transcript, intents, post=_post):
    """{"intent": id or None, "confidence": 0..1}; CloudLlmError when unusable."""
    raw = _answer_text(cfg, prompt(transcript, intents), post)
    data = extract_json_object(raw, prefer_key="intent")
    if not isinstance(data, dict):
        raise CloudLlmError("not JSON")
    intent = data.get("intent")
    try:
        confidence = max(0.0, min(1.0, float(data.get("confidence", 1.0))))
    except (TypeError, ValueError):
        confidence = 1.0
    if intent in (None, "none", ""):
        return {"intent": None, "confidence": confidence}
    if intent not in {i["id"] for i in intents}:
        raise CloudLlmError("unknown intent")
    return {"intent": intent, "confidence": round(confidence, 3)}
