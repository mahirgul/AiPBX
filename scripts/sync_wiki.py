#!/usr/bin/env python3
"""Synchronize AiPBX docs/ and root guides into a GitHub Wiki checkout.

Source of truth stays in the main repository (docs/*.md, INSTALL.md, etc.).
This script populates a cloned *.wiki.git directory with:
  - One Wiki page per doc file
  - Rewritten intra-doc markdown links and raw.githubusercontent.com image URLs
  - A categorized _Sidebar.md and Home.md
"""

import argparse
import posixpath
import re
from pathlib import Path

RAW_BASE = "https://raw.githubusercontent.com/mahirgul/AiPBX/main"
BLOB_BASE = "https://github.com/mahirgul/AiPBX/blob/main"

ROOT_PAGES = {
    "INSTALL.md": ("Install", "Installation Guide"),
    "ARCHITECTURE.md": ("Architecture", "System Architecture"),
    "SECURITY.md": ("Security-Policy", "Security Policy"),
    "CHANGELOG.md": ("Changelog", "Changelog"),
    "CONTRIBUTING.md": ("Contributing", "Contributing Guide"),
}

SKIP_DOCS = {
    "README.md",
    "RELEASE_CHECKLIST.md",
    "roadmap-archive.md",
    "code-simplification.md",
}

CATEGORIES = [
    ("Getting Started", [
        "Install", "portal", "incus-lxd", "testing-next", "troubleshooting", "cli", "Changelog",
    ]),
    ("Telephony & Routing", [
        "extensions", "trunks", "inbound-routes", "outbound-routes", "ring-groups",
        "queues", "queue-callbacks", "time-conditions", "dynamic-routing", "caller-id",
        "call-normalization", "number-normalization", "call-modifiers",
        "blacklist", "parking", "voicemail", "sounds", "recordings",
        "fax-users", "fax-cover-page", "sms", "reports", "call-quality",
    ]),
    ("Phones, WebRTC & Meetings", [
        "phones", "phonebook", "blf", "provider-templates", "cisco-callmanager",
        "cisco-mpp", "webrtc-nat", "video-calls", "meetings", "web-widgets",
        "transports", "sip-tls-probe", "ws-sip-probe", "signaling",
    ]),
    ("Voice AI & MCP", [
        "local-ai", "cloud-ai", "cloud-tts", "ai-settings", "ai-apps",
        "ai-gateway", "ai-voicemail", "pbx-mcp", "auto-dialer",
        "external-databases", "privacy",
    ]),
    ("Security & Networking", [
        "security", "Security-Policy", "threat-model", "sso", "certificates",
        "post-quantum-cryptography", "reverse-proxy", "network-settings",
        "network-ports", "network-services", "vpn", "high-availability",
        "backup-and-rollback", "security-regression-tests",
    ]),
    ("Administration & Integrations", [
        "users-and-roles", "pbx-settings", "pbx-tuning", "linux-tuning",
        "advanced-config", "custom-dialplan", "agi-scripts", "mail",
        "file-storage", "health", "scheduled-tasks", "crm-integrations",
        "cnam", "connections", "translating",
    ]),
    ("Developers & Architecture", [
        "Architecture", "system-map", "rest-api-v1", "plugin-development",
        "plugin-isolation", "theme-and-slot-architecture", "UI_STANDARD",
        "Contributing", "root-log-paths", "root-state-paths", "roadmap",
    ]),
]


def extract_title(md_text: str, fallback: str) -> str:
    for line in md_text.splitlines():
        m = re.match(r"^\s*#\s+(.+?)\s*$", line)
        if m:
            title = re.sub(r"[`*_]", "", m.group(1)).strip()
            return title or fallback
    return fallback.replace("-", " ").replace("_", " ").title()


def _repo_rel_path(path_part: str, is_root_file: bool) -> str | None:
    base = path_part if is_root_file else f"docs/{path_part}"
    norm = posixpath.normpath(base).lstrip("/")
    if norm in ("", ".") or norm.startswith(".."):
        return None
    return norm


def rewrite_links(text: str, valid_pages: set[str], is_root_file: bool) -> str:
    root_map = {k.lower(): v[0] for k, v in ROOT_PAGES.items()}
    # Match standalone inline code spans OR markdown links (whose label may contain
    # backticked code like [`aipbx-update`](cli.md)) in one left-to-right pass so
    # `[NotALink](docs/portal.md)` inside backticks stays literal while backticked
    # link labels still rewrite properly.
    token_re = re.compile(r"(`+[^`]*`+)|(!?)\[((?:`[^`]+`|[^\]`]+)+)\]\(([^)\s]+)\)")
    fence_re = re.compile(r"^\s*(`{3,}|~{3,})")

    def repl(match: re.Match) -> str:
        if match.group(1) is not None:
            return match.group(1)
        bang, label, target = match.group(2), match.group(3), match.group(4).strip()
        if target.startswith(("http://", "https://", "mailto:", "#")):
            return match.group(0)

        path_part, anchor = (target.split("#", 1) + [""])[:2]
        anchor_suffix = f"#{anchor}" if anchor else ""
        norm = _repo_rel_path(path_part, is_root_file)
        if norm is None:
            return match.group(0)

        # Embedded images -> raw GitHub URL so they render inline on the Wiki
        if bang == "!":
            return f"![{label}]({RAW_BASE}/{norm}{anchor_suffix})"

        # Markdown links -> Wiki page slugs when synced, else GitHub blob URL
        if path_part.lower().endswith(".md"):
            if norm.lower() == "docs/readme.md":
                return f"[{label}](Home{anchor_suffix})"
            if norm.lower() in root_map:
                return f"[{label}]({root_map[norm.lower()]}{anchor_suffix})"
            if norm.startswith("docs/") and norm.count("/") == 1:
                stem = Path(norm).stem
                if stem in valid_pages:
                    return f"[{label}]({stem}{anchor_suffix})"
            return f"[{label}]({BLOB_BASE}/{norm}{anchor_suffix})"

        # Non-image, non-markdown repo files (scripts, diagrams, source) -> GitHub blob viewer
        return f"[{label}]({BLOB_BASE}/{norm}{anchor_suffix})"

    out_lines: list[str] = []
    fence_char = ""
    fence_len = 0
    for line in text.splitlines(keepends=True):
        m = fence_re.match(line)
        if m:
            token = m.group(1)
            if not fence_char:
                fence_char, fence_len = token[0], len(token)
            elif token[0] == fence_char and len(token) >= fence_len and line.strip() == token:
                fence_char, fence_len = "", 0
            out_lines.append(line)
            continue
        if fence_char:
            out_lines.append(line)
            continue
        out_lines.append(token_re.sub(repl, line))
    return "".join(out_lines)


def sync(repo_dir: Path, wiki_dir: Path) -> int:
    docs_dir = repo_dir / "docs"
    pages: dict[str, tuple[str, str, bool]] = {}  # slug -> (title, raw_text, is_root)

    for rel, (slug, default_title) in ROOT_PAGES.items():
        p = repo_dir / rel
        if p.is_file():
            raw = p.read_text(encoding="utf-8")
            pages[slug] = (extract_title(raw, default_title), raw, True)

    if docs_dir.is_dir():
        for p in sorted(docs_dir.glob("*.md")):
            if p.name in SKIP_DOCS:
                continue
            raw = p.read_text(encoding="utf-8")
            pages[p.stem] = (extract_title(raw, p.stem), raw, False)

    valid_slugs = set(pages.keys())

    # Remove stale generated .md files
    keep = valid_slugs | {"Home", "_Sidebar"}
    for existing in wiki_dir.glob("*.md"):
        if existing.stem not in keep:
            existing.unlink()

    # Write all content pages
    for slug, (_title, raw, is_root) in sorted(pages.items()):
        body = rewrite_links(raw, valid_slugs, is_root)
        (wiki_dir / f"{slug}.md").write_text(body.rstrip() + "\n", encoding="utf-8")

    # Build categorized _Sidebar.md
    assigned: set[str] = set()
    sidebar_lines = ["### [AiPBX Wiki Home](Home)", ""]
    for cat_name, slugs in CATEGORIES:
        items = [s for s in slugs if s in pages]
        if not items:
            continue
        sidebar_lines.append(f"**{cat_name}**")
        for s in items:
            assigned.add(s)
            sidebar_lines.append(f"- [{pages[s][0]}]({s})")
        sidebar_lines.append("")

    remaining = sorted(valid_slugs - assigned)
    if remaining:
        sidebar_lines.append("**More Guides**")
        for s in remaining:
            sidebar_lines.append(f"- [{pages[s][0]}]({s})")
        sidebar_lines.append("")

    (wiki_dir / "_Sidebar.md").write_text("\n".join(sidebar_lines), encoding="utf-8")

    # Build Home.md
    home_lines = [
        "# AiPBX Documentation Wiki",
        "",
        "Welcome to the **AiPBX** documentation wiki — automatically synced from [`docs/`](https://github.com/mahirgul/AiPBX/tree/main/docs).",
        "",
        "- **Quick Start:** [Installation Guide](Install) · [Architecture](Architecture) · [Portal Overview](portal) · [Troubleshooting](troubleshooting)",
        "- **Community & Updates:** [r/AiPBX](https://www.reddit.com/r/AiPBX/) · [YouTube (@aipbx)](https://www.youtube.com/@aipbx) · [Changelog](Changelog)",
        "",
        "---",
        "",
    ]
    for cat_name, slugs in CATEGORIES:
        items = [s for s in slugs if s in pages]
        if not items:
            continue
        home_lines.append(f"## {cat_name}")
        for s in items:
            home_lines.append(f"- [{pages[s][0]}]({s})")
        home_lines.append("")
    if remaining:
        home_lines.append("## More Guides")
        for s in remaining:
            home_lines.append(f"- [{pages[s][0]}]({s})")
        home_lines.append("")

    (wiki_dir / "Home.md").write_text("\n".join(home_lines), encoding="utf-8")
    return len(pages)


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repo", type=Path, required=True)
    parser.add_argument("--wiki", type=Path, required=True)
    args = parser.parse_args()
    count = sync(args.repo.resolve(), args.wiki.resolve())
    print(f"Synced {count} wiki pages (+ Home.md and _Sidebar.md).")


if __name__ == "__main__":
    main()
