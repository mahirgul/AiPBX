---
name: aipbx-pr-review
description: >-
  Use when reviewing, auditing, hardening, retargeting, or merging contributor
  pull requests in mahirgul/AiPBX.
---

# AiPBX Pull Request Review & Hardening

Audit every contributor PR line by line before merging. Never rubber-stamp or merge blindly.

## Workflow

1. **Inspect PR metadata and full diff:**
   - Check target branch (must be `next`, not `main`), changed files, and scope (`.github/workflows/pr-scope.yml` expects one topic per PR).
   - Read every modified file in context, not just diff hunks.
2. **Audit security, concurrency, and architecture:**
   - Security: SQL injection, XSS, command/AMI injection, path traversal, auth/RBAC bypass, SSRF, secret exposure.
   - Concurrency: check read-modify-write DB sequences for races; guard extension/user provisioning with `GET_LOCK` or atomic `UPDATE ... rowCount()` checks.
   - Coupling: confirm lower-triangular architecture (and `ai/tests/test_ai_layers.py` if touching `ai/aipbx_ai/`).
   - Portal UI: follow the AiPBX UI Design Standard when touching `web/templates/views/`, `web/assets/css/`, or `web/assets/js/`.
3. **Retarget PR to `next` if opened against `main`:**
   - Use the REST API (see Gotchas below):
     `gh api -X PATCH repos/mahirgul/AiPBX/pulls/<number> -f base=next`
4. **Fix issues cleanly:**
   - Apply hardening fixes either on the PR branch or as a follow-up commit on `next` after merging.
   - Add or extend unit tests covering every bug or edge case you fixed.
5. **Verify locally and on CI:**
   - Run the relevant commands from `AGENTS.md` (PHP lint, `lint_lang.php`, `i18n.py check`, Python `unittest`, Go `test -race`).
   - Confirm `Web & Chat CI` passes all 4 jobs (`web`, `chat`, `ai`, `plugins`) after pushing.
6. **Reply to the contributor:**
   - Thank the contributor, state the merge target (`next`) and expected release window, and list every fix/hardening change made so they can learn from it.

## Gotchas

- **`gh pr edit --base next` fails on GitHub GraphQL:** Classic Projects deprecation causes `repository.pullRequest.projectCards` GraphQL errors. Always use `gh api -X PATCH repos/mahirgul/AiPBX/pulls/<number> -f base=next` instead.
- **OIDC / SAML claims may be nested:** Enterprise IdPs often return dot-path nested claims (e.g. `pbx.extension`), not just top-level keys — check nested traversal and strict type/format validation.
- **Race conditions in auto-provisioning:** Checking "is extension free?" in PHP and then `UPDATE`/`INSERT` allows double assignment under concurrent logins; serialize with MySQL `GET_LOCK` or conditional `WHERE` + `rowCount()`.
- **Translations break CI fast:** Any new key in `web/lang/en.php` or `tr.php` must satisfy both `php web/bin/lint_lang.php` and `python3 scripts/i18n.py check` (placeholder parity and HTML tag balance).
- **Voice prompts & caching:** Never put per-call dynamic values (`caller_name`, `date`, `history`) into `system_text` in `ai/aipbx_ai/conversation.py`; keep them in `user_text` so provider prompt caching stays warm.
- **Zero inline `style="..."` or undefined `u-*` classes in views:** `web/bin/smoke.php` fails on any inline `style=` attribute or any `u-*` class missing from `web/assets/css/ui/helpers.css` / `utilities.css`. Always verify exact class names before committing view edits.
