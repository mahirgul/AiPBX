---
name: aipbx-release
description: >-
  Use when preparing, verifying, or promoting an AiPBX server release from next
  to main and publishing release notes.
---

# AiPBX Server Release Checklist

Promote `next` to `main` only after every CI job and audit is green.

## Workflow

1. **Verify `next` is clean and green:**
   - Confirm the latest `Web & Chat CI` run on `next` passed all jobs (`web`, `chat`, `ai`, `plugins`).
   - Check `git log origin/main..origin/next --oneline` to compile accurate release highlights.
2. **Run local sanity checks:**
   - `php web/bin/lint_lang.php`
   - `python3 scripts/i18n.py check`
   - `PYTHONPATH=ai python3 -m unittest discover -v ai/tests`
   - `python3 scripts/test_sync_wiki.py`
   - `python3 scripts/check_plugins.py --no-php-lint`
3. **Prepare version & release notes:**
   - Confirm the version bump matches the planned release tag and update changelog/release notes with clear user-facing sections (`Added`, `Changed`, `Fixed`, contributor credits).
4. **Promote `next` → `main` and publish:**
   - Fast-forward or merge `next` into `main`, push `main`, and wait for `Web & Chat CI` on `main`.
   - Create the GitHub Release on `main` and verify release workflows complete cleanly.
5. **Follow up on linked issues/PRs:**
   - Check open issues promised for this release and notify waiting users if appropriate.

## Gotchas

- **Separate Android release pipeline:** Publishing an `AiPBX` server release does **not** publish `AiPBX-Android` to Google Play; Android has its own repository and release workflow.
- **Keep `main` and `next` aligned after release:** Fast-forward `next` if any release-bump commit landed on `main` so the branches never diverge.
- **Never skip failing smoke/translation checks:** `web/bin/smoke.php` validates every route in `tr`/`en`, RBAC, and conventions against MariaDB 11.
