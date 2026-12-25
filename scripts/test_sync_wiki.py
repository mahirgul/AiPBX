#!/usr/bin/env python3
"""Unit and repository-integrity tests for single-source documentation & Wiki sync."""

import re
import sys
import tempfile
import unittest
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(REPO_ROOT / "scripts"))
import sync_wiki  # noqa: E402

TOKEN_RE = re.compile(r"(`+[^`]*`+)|(!?)\[((?:`[^`]+`|[^\]`]+)+)\]\(([^)\s]+)\)")
FENCE_RE = re.compile(r"^\s*(`{3,}|~{3,})")


def iter_markdown_links(text: str):
    """Yield (line_no, bang, label, target) outside fenced and standalone inline code."""
    fence_char = ""
    fence_len = 0
    for idx, line in enumerate(text.splitlines(), 1):
        m = FENCE_RE.match(line)
        if m:
            token = m.group(1)
            if not fence_char:
                fence_char, fence_len = token[0], len(token)
            elif token[0] == fence_char and len(token) >= fence_len and line.strip() == token:
                fence_char, fence_len = "", 0
            continue
        if fence_char:
            continue
        for tm in TOKEN_RE.finditer(line):
            if tm.group(1) is not None:
                continue
            yield idx, tm.group(2), tm.group(3), tm.group(4)


class SyncWikiTest(unittest.TestCase):
    def test_root_pages_match_docs_service_root_docs(self):
        ds = (REPO_ROOT / "web/src/services/DocsService.php").read_text(encoding="utf-8")
        m = re.search(r"ROOT_DOCS\s*=\s*\[(.*?)\];", ds, re.S)
        self.assertIsNotNone(m, "DocsService::ROOT_DOCS constant not found")
        portal_roots = {f"{name}.md" for name in re.findall(r"'([^']+)'", m.group(1))}
        wiki_roots = set(sync_wiki.ROOT_PAGES.keys())
        self.assertEqual(
            wiki_roots,
            portal_roots,
            "sync_wiki.ROOT_PAGES must stay in parity with DocsService::ROOT_DOCS",
        )
        for rel in portal_roots:
            self.assertTrue((REPO_ROOT / rel).is_file(), f"Missing root doc: {rel}")

    def test_workflow_triggers_cover_all_root_pages(self):
        wf = (REPO_ROOT / ".github/workflows/sync-wiki.yml").read_text(encoding="utf-8")
        for rel in sync_wiki.ROOT_PAGES:
            self.assertIn(f"'{rel}'", wf, f"sync-wiki.yml missing path trigger for {rel}")
        self.assertIn("'docs/**'", wf)
        self.assertIn("'scripts/sync_wiki.py'", wf)

    def test_rewrite_links_preserves_code_and_resolves_targets(self):
        valid = {"portal", "cli", "Install", "Architecture", "Contributing"}
        src = "\n".join([
            "See [Portal](docs/portal.md#login) and [Docs](docs/README.md).",
            "Backticked label [`aipbx-update`](docs/cli.md#aipbx-update--system-updating--rollback) rewrites.",
            "Internal [Plan](docs/code-simplification.md) and [Plate](docs/diagrams/x.mmd).",
            "Inline `[NotALink](docs/portal.md)` and `[name](+type=endpoint)` stay literal.",
            "![Diagram](docs/img/ai-architecture.svg)",
            "```markdown",
            "![Example](img/<name>.svg)",
            "[Ignored](docs/portal.md)",
            "```",
        ])
        out = sync_wiki.rewrite_links(src, valid, is_root_file=True)
        self.assertIn("[Portal](portal#login)", out)
        self.assertIn("[Docs](Home)", out)
        self.assertIn("[`aipbx-update`](cli#aipbx-update--system-updating--rollback)", out)
        self.assertIn(
            f"[Plan]({sync_wiki.BLOB_BASE}/docs/code-simplification.md)",
            out,
        )
        self.assertIn(
            f"[Plate]({sync_wiki.BLOB_BASE}/docs/diagrams/x.mmd)",
            out,
        )
        self.assertIn("`[NotALink](docs/portal.md)`", out)
        self.assertIn("`[name](+type=endpoint)`", out)
        self.assertIn(
            f"![Diagram]({sync_wiki.RAW_BASE}/docs/img/ai-architecture.svg)",
            out,
        )
        self.assertIn("![Example](img/<name>.svg)", out)
        self.assertIn("[Ignored](docs/portal.md)", out)

    def test_full_repo_sync_has_no_broken_links_or_stale_categories(self):
        with tempfile.TemporaryDirectory() as tmp:
            wiki = Path(tmp)
            count = sync_wiki.sync(REPO_ROOT, wiki)
            expected_docs = {
                p.stem
                for p in (REPO_ROOT / "docs").glob("*.md")
                if p.name not in sync_wiki.SKIP_DOCS
            }
            expected_roots = {v[0] for v in sync_wiki.ROOT_PAGES.values()}
            expected_pages = expected_docs | expected_roots
            self.assertEqual(count, len(expected_pages))

            cat_slugs = {s for _, slugs in sync_wiki.CATEGORIES for s in slugs}
            stale = sorted(cat_slugs - expected_pages)
            self.assertEqual(stale, [], f"Stale slugs in sync_wiki.CATEGORIES: {stale}")

            generated = {p.stem for p in wiki.glob("*.md")}
            self.assertEqual(generated, expected_pages | {"Home", "_Sidebar"})

            # Contributing code snippet must remain intact
            contributing = (wiki / "Contributing.md").read_text(encoding="utf-8")
            self.assertIn("![What it shows](img/<name>.svg)", contributing)

            # Every non-external link across every synced Wiki page must resolve
            broken = []
            for p in sorted(wiki.glob("*.md")):
                text = p.read_text(encoding="utf-8")
                for line_no, _bang, _label, target in iter_markdown_links(text):
                    if target.startswith(("http://", "https://", "mailto:", "#")):
                        continue
                    slug = target.split("#", 1)[0]
                    if slug not in generated:
                        broken.append(f"{p.name}:{line_no} -> {target}")
            self.assertEqual(broken, [], f"Broken Wiki links: {broken}")

    def test_all_diagrams_and_doc_images_exist(self):
        mmds = [
            p.stem
            for p in (REPO_ROOT / "docs/diagrams").glob("*.mmd")
            if not p.name.startswith("_")
        ]
        missing_svgs = [n for n in mmds if not (REPO_ROOT / f"docs/img/{n}.svg").is_file()]
        self.assertEqual(missing_svgs, [], f"Missing rendered SVGs for .mmd: {missing_svgs}")

        doc_files = list((REPO_ROOT / "docs").glob("*.md")) + [
            REPO_ROOT / rel for rel in sync_wiki.ROOT_PAGES
        ]
        missing_imgs = []
        for md in sorted(doc_files):
            text = md.read_text(encoding="utf-8")
            for line_no, bang, _label, target in iter_markdown_links(text):
                if bang != "!" or target.startswith(("http://", "https://")):
                    continue
                path_part = target.split("#", 1)[0]
                if not (md.parent / path_part).resolve().is_file():
                    missing_imgs.append(f"{md.relative_to(REPO_ROOT)}:{line_no} -> {target}")
        self.assertEqual(missing_imgs, [], f"Missing local doc images: {missing_imgs}")


if __name__ == "__main__":
    unittest.main()
