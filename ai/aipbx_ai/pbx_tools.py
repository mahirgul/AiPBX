"""Client & schema formatters for PbxToolRegistry (Faz 6)."""
from __future__ import annotations

import json
import urllib.error
import urllib.request
from typing import Any


def format_examples(examples: Any, *, limit: int = 2) -> str:
    """Renders up to `limit` realistic input_examples dicts as compact JSON snippets."""
    if not isinstance(examples, list) or limit <= 0:
        return ""
    parts: list[str] = []
    for ex in examples:
        if not isinstance(ex, dict) or not ex:
            continue
        parts.append(json.dumps(ex, ensure_ascii=False, separators=(",", ":")))
        if len(parts) >= limit:
            break
    return "; ".join(parts)


def as_openai_tools(schemas: list[dict[str, Any]]) -> list[dict[str, Any]]:
    """Converts PbxToolRegistry schemas to OpenAI / Realtime tool definitions.

    Compact input_examples are appended to `description` rather than emitted as a
    non-standard top-level key so OpenAI Realtime, Gemini Live, and Chat APIs accept
    the schema without rejecting unknown fields.
    """
    out: list[dict[str, Any]] = []
    for s in schemas:
        if not isinstance(s, dict) or not s.get("name"):
            continue
        desc = str(s.get("description") or "").strip()
        ex_text = format_examples(s.get("input_examples"))
        if ex_text:
            desc = f"{desc} Examples: {ex_text}" if desc else f"Examples: {ex_text}"
        out.append({
            "type": "function",
            "name": str(s["name"]),
            "description": desc,
            "parameters": s.get("parameters") or {"type": "object", "properties": {}},
        })
    return out


def format_for_prompt(schemas: list[dict[str, Any]]) -> str:
    """Formats PbxToolRegistry schemas into concise instructions for local LLMs."""
    if not schemas:
        return ""
    lines = ["Available PBX tools (reply with {\"action\":\"tool\",\"tool\":\"<name>\",\"args\":{...}}):"]
    for s in schemas:
        name = str(s.get("name") or "")
        desc = str(s.get("description") or "")
        confirm = " [requires caller confirmation: confirmed=true]" if s.get("confirm") else ""
        props = list(((s.get("parameters") or {}).get("properties") or {}).keys())
        ex_text = format_examples(s.get("input_examples"))
        ex_suffix = f" [e.g. {ex_text}]" if ex_text else ""
        lines.append(f"- {name}({', '.join(props)}): {desc}{confirm}{ex_suffix}")
    return "\n".join(lines)


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    """Refuses 301/302/307/308 redirects so POST tool calls fail loudly instead of downgrading to GET."""

    def redirect_request(self, *args: Any, **kwargs: Any) -> None:
        return None


_OPENER = urllib.request.build_opener(urllib.request.ProxyHandler({}), _NoRedirect())


_MAX_RESPONSE_BYTES = 256 * 1024


class PbxToolsClient:
    """Calls /api/internal_ai_tools.php over loopback HTTP."""

    def __init__(self, url: str = "http://127.0.0.1/api/internal_ai_tools.php", key: str = "", timeout: float = 10.0) -> None:
        self.url = url
        self.key = key
        self.timeout = timeout

    def execute(self, tool: str, args: dict[str, Any], caller: dict[str, Any] | None = None) -> dict[str, Any]:
        payload = json.dumps({"tool": tool, "args": args, "caller": caller or {}}, ensure_ascii=False).encode("utf-8")
        headers = {"Content-Type": "application/json", "Accept": "application/json"}
        if self.key:
            headers["X-AIPBX-Key"] = self.key
        req = urllib.request.Request(
            self.url,
            data=payload,
            method="POST",
            headers=headers,
        )
        try:
            with _OPENER.open(req, timeout=self.timeout) as resp:
                raw = resp.read(_MAX_RESPONSE_BYTES + 1)
                if len(raw) > _MAX_RESPONSE_BYTES:
                    return {"ok": False, "kind": "lookup", "text": "Tool execution response too large"}
                data = json.loads(raw.decode("utf-8"))
                return data if isinstance(data, dict) else {"ok": False, "text": "Invalid response"}
        except urllib.error.HTTPError as e:
            code = getattr(e, "code", 0)
            try:
                return {"ok": False, "kind": "lookup", "text": f"Tool execution error (HTTP {code})"}
            finally:
                e.close()
        except (urllib.error.URLError, OSError, json.JSONDecodeError) as e:
            return {"ok": False, "kind": "lookup", "text": f"Tool execution error ({type(e).__name__})"}
