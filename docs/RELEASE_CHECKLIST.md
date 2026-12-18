# AiPBX Multi-Repo Release & Stabilization Checklist

Run `bash scripts/pre_release_check.sh` before tagging or publishing any release.

## 1. Information Architecture & UX Rule
- Before adding a new setting or tool to an existing page, verify it belongs to that menu's operational domain (**Security**, **Troubleshooting**, **System**, **PBX**).
- If a settings page serves more than two distinct operational workflows, separate them with `uiTabs()` instead of stacking `<details>` or unrelated cards.
- Multi-field modals must lay out fields side-by-side on desktop (`u-grid-2` / `u-grid-3`) while staying single-column on mobile.

## 2. Privileged Helper (`aipbx-priv`) Modularity
- Keep `/usr/local/sbin/aipbx-priv` as a thin dispatcher + strict argument validator.
- Place any non-trivial domain handler (>25 lines) in `conf/sbin/aipbx-priv.d/<domain>.sh` (`0644`, `root:root`).
- Verify `bash -n conf/sbin/aipbx-priv conf/sbin/aipbx-priv.d/*.sh` and `python3 -m unittest scripts/test_privilege_isolation.py`.

## 3. Shared Mobile SIP Core (`aipbx-sip-core.js`)
- Android (`AiPBX-Android/app/src/main/assets/aipbx-sip-core.js`) and iOS (`AiPBX-ios/AiPBX/Resources/aipbx-sip-core.js`) **must remain byte-for-byte identical**.
- Any JsSIP/WebRTC change (ICE restart, `contact_uri`, TURN normalization, transfer, media timeout) goes into `aipbx-sip-core.js` and is synced to both repos before release.
- Never let `phone_engine.html` diverge beyond the iOS `window.AndroidBridge` shim.

## 4. Plugin Upgrade & Migration Safety (`AiPBX-plugins`)
- For every plugin bumping its version:
  1. Test **upgrade from the previous released version** with existing database rows (not just clean install) via `scripts/tests/plugin-upgrade-paths.php`.
  2. Verify `requires_aipbx` in `plugin.json` matches any new core API/schema dependency (`>= 1.82.29` for `migrations/versions.json`).
  3. Run `python3 scripts/check_plugins.py` and the plugin's test suite before publishing the catalog.

## 5. Weekly Release Cadence & Patch Policy
- **Working branch (`next`) → Production (`main`):** Throughout the week, all development commits are pushed to the `next` branch (off-machine backup + GitHub Actions CI without affecting `main` installs/updates). Every **Friday at 20:00 (local time)**, after soaking and passing all automated gates, `next` is merged into `main` and tagged (`v1.X.0`).
- **GitHub Wiki sync:** `.github/workflows/sync-wiki.yml` runs `scripts/sync_wiki.py` to publish `docs/*.md` changes to the [GitHub Wiki](https://github.com/mahirgul/AiPBX/wiki) automatically when docs land on `main`.
- **Out-of-band patch releases (`v1.X.Y`):** Reserved strictly for urgent security vulnerabilities, data-loss risks, or live call/upgrade regressions — never for unbaked feature additions.
- **Stabilization priority:** Prioritize incoming issues, community PRs, log-noise elimination, and incremental simplification of large files over expanding feature surface.

## 6. Automated Pre-Release Gate
```bash
bash scripts/pre_release_check.sh
bash scripts/test_upgrade_path.sh
```
Checks:
1. `bash -n` on `conf/sbin/aipbx-priv` and all `conf/sbin/aipbx-priv.d/*.sh`
2. Python privilege / HA / TLS policy / update unit tests
3. PHP syntax + PHPStan + `lint_lang.php` + `i18n.py check`
4. JS syntax (`node --check`) on web + mobile SIP core
5. Byte-for-byte sync check between Android and iOS `aipbx-sip-core.js` (when sibling repos exist)
6. `AiPBX-plugins` isolation runner check (when sibling repo exists)
7. `scripts/test_upgrade_path.sh`: populates baseline schema (`20260822043221`) with realistic users/trunks/queues/DIDs/CDRs, runs all subsequent Phinx migrations to HEAD, asserts zero data loss, and smoke-renders core routes
