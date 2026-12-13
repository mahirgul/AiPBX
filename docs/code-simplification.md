# AiPBX code simplification plan

Reduce the number of places that implement the same behavior. Start with the portal and
Community plugin UI. Apply the same review process to backend code, the public website,
and the client repositories using the components owned by each repository.

## Before editing

1. Read the working repository's agent instructions and check `git status --short`.
   Inspect the nearest working feature that already does the job.
2. Search by visible label, route, behavior, function, or CSS class. Check the existing
   callers, shared components, and tests for the same behavior.
3. Reuse an existing helper when its contract fits. Extend it only when the change
   belongs to that helper and existing callers keep their behavior.
4. Keep a new implementation local when the behavior is genuinely specific to one
   feature. Create a shared helper when demonstrated callers have the same contract
   and the helper makes those callers simpler.
5. Review the diff for duplicate behavior and dependencies. For a simplification
   change, report the reused component, migrated callers, removed copies, and tests run.

## Reuse map

| Need | Start here |
| --- | --- |
| Portal page header, help, tabs, table, row actions, buttons, badges or modal footer | [/ui-kit](../web/templates/views/ui_kit/index.php) and [PHP UI helpers](../web/src/ui_helpers.php) |
| JavaScript dialogs, tabs, table filtering, or common interactions | [Portal JavaScript UI helpers](../web/assets/js/ui_helper.js) |
| Theme colors, spacing and reusable CSS | [Theme variables](../web/assets/css/variables.css) and [UI utilities](../web/assets/css/ui/utilities.css) |
| Portal form actions or page rendering | [PBXHelper](../web/src/helpers.php) and [BaseController](../web/src/core/BaseController.php) |
| Asterisk configuration writes, locks or reload recovery | [Configuration writer](../web/src/sync/ConfWriter.php) and the existing generator for that configuration |
| File storage and recording operations | [BucketFiles](../web/src/services/BucketFiles.php) and the relevant media service, such as [RecordingStorage](../web/src/services/RecordingStorage.php) |
| AI provider requests and feature routing | [AI provider client](../web/src/services/ai/AiProviderClient.php) and [AI gateway](../web/src/services/ai/AiGateway.php) |
| Community plugin UI | Use the host UI Kit where supported by the plugin's declared minimum AiPBX version |
| Public site | Reuse the website's own `includes/`, `includes/sections/` and `css/site.css` |
| Browser extension and mobile apps | Reuse that client's own components and design tokens within its repository |

Use PHP UI helpers for server-rendered elements and existing UI utilities for HTML
built in JavaScript. Match existing theme tokens and translations. Before adding a UI
helper, CSS rule or markup pattern, check the equivalent screen at desktop and mobile
width. Extend the existing component when the missing capability is common.

## Work order

### 1. Inventory repeated code

- Scan source PHP, JavaScript, CSS, Go, Python and shell code by area. Start with
  `rg` for repeated helpers, markup, literals and call sequences. Use a language-aware
  token scan if the manual search misses meaningful repeated blocks.
- Exclude generated output, dependencies, assets, translations and migration history
  from duplication counts. Review fixtures and protocol-specific adapters in context.
- Record each candidate with paths and line numbers, the repeated behavior, its actual
  contract, the preferred existing owner, the risk, and how to verify it. Use
  **Reuse**, **Consolidate**, or **Keep separate** as the review decision.
- Record a baseline by repository and module. Treat matches as review leads.
  Count confirmed duplicate implementations and migrated callers alongside line changes.

### 2. Bring existing screens onto the UI Kit

- Compare portal views, bundled plugins, and Community plugin admin and user pages
  against `/ui-kit`. Include dynamically rendered JavaScript HTML.
- Start with headers, tabs, tables, dialogs, status badges and action buttons. Check
  nested cards when the page container already provides a card.
- Convert a screen or a small related group at a time. Verify desktop, narrow mobile,
  dark mode, keyboard navigation, empty states and error states where relevant.
- Preserve form field names, action routes, permissions and translation keys during
  markup consolidation. Check Community screens against the minimum supported host
  and current stable.

### 3. Consolidate verified backend duplication

- Start with repeated presentation and request handling within the same feature.
  Review recording storage, retries, and other state-changing paths separately.
- Compare input and output contracts, errors, timeouts, retries, permissions,
  locking, audit logs, and retry safety before sharing implementations. Keep provider
  protocol differences and intentional security boundaries independent.
- Choose one owner. Move real callers in the same patch and remove the superseded
  implementation once references are gone. Use narrow adapters for supported caller
  or host-version differences where needed.
- Preserve public routes, settings, stored data, and documented behavior. Cover edge
  cases from both callers when merging logic. Treat a behavior change as a separate fix.

### 4. Prevent new duplication

- Extend [portal smoke checks](../web/bin/smoke.php) and
  [plugin validation](../scripts/check_plugins.py) before introducing a second
  linter for the same rule. Start by measuring coverage in templates, bundled and
  Community plugin views, and JavaScript-rendered markup.
- Add deterministic checks for new violations, such as an in-scope hand-written
  table with an existing helper or new inline styling. Prove each check with a
  passing and failing fixture. Report baseline violations and reduce them as screens
  are converted.
- Keep similarity detection advisory. Review real behavior before approving a
  consolidation. A falling line count or clone score alone does not establish a simpler design.
- Wire proven checks into the existing web and catalog workflows. Validate affected
  modules together after each batch, and use the repository's existing checks
  for PHP, Go, Python, the install flow and UI as applicable.

## Queue, routing and voicemail review

| Behavior | Decision | Current owner and verification |
| --- | --- | --- |
| Partial queue edits from REST and the Assistant | Consolidate | `QueueService::editPayload()` merges both callers. Queue and Assistant tests cover the saved identifier, separate recording mode and enabled flag, and assignment preservation. |
| Queue save, toggle and delete | Reuse | `QueueService` owns the lifecycle and uses the existing pending Apply mechanism. Keep each action's domain, entity key and audit action. Verify active state and internal numbers on Asterisk. |
| Queue and time condition tabs | Reuse | The portal UI Kit controls the panes. The queue modal reveals a field with a validation error. |
| Routing destination selectors | Reuse | IVR, inbound routes, time conditions and ring groups share one loader. Reopening an editor restores the saved selection. An older response cannot overwrite a newer selection, and DID context belongs to its own selector. |
| Local and archived voicemail playback | Consolidate | The portal and mobile endpoints authorize their callers and delegate audio lookup and streaming to `VoicemailService`. |
| Outbound and fallback trunk guards | Extract the shared lines | Both use the same generator for hairpin protection and trunk limits. Emergency, failover and dialing behavior stay in their respective branches. |

## Recording and fax storage review

| Behavior | Decision | Current owner and verification |
| --- | --- | --- |
| Local file and bucket deletion | Consolidate | `BucketFiles` checks the media namespace and local root and distinguishes confirmed removal from a storage failure. Existing recording jobs retain their retry schedules. |
| Fax deletion and retention | Consolidate | `FaxStorage` keeps shared files and retains the fax record on removal failure. Users can repeat the portal action. Scheduled retention retries expired records on the next run. The fax archive worker and resend use the same storage lock. The storage regression test simulates a failed bucket delete followed by recovery. |

## Review closeout

| Area | Result |
| --- | --- |
| Form CSRF | Controllers use `BaseController::verifyCsrf()` for POST form tokens and keep their own error responses. Dialplan simulation also accepts an AJAX header and keeps its existing 403 JSON response. |
| REST partial updates | `ResourceNormalizer` maps the selected record onto the service's form ID and preserves omitted fields. The tests cover the eleven resources handled by the normalizer, outbound trunks, time rules and holidays, ring group members, and feature role lists. Queue has its own service and partial-edit test. |
| Fixed JavaScript styles | First-party portal JavaScript uses UI utilities and the owning stylesheets for markup. The existing smoke check rejects inline style attributes and bulk CSS assignments. Runtime values such as sender color and progress still update individual DOM properties. |
| UI Kit & smoke ratchets | `uiModalFooter()` now owns modal action footers (migrating the remaining views and `phone_target_modal.php`), `data_source_help.php` uses `uiTableOpen()`, `ui_helpers.php` and `security/index.php` dropped inline styles, and five page scripts were deduplicated onto global `escapeHtml()` (`footer_notify.js` uses DOM `textContent` for unauthenticated pages). `smoke.php` now covers root/layout templates (`0`/`0h`), enforces a `var(--...)` ratchet (`0c`), blocks duplicate JS `escapeHtml`/`esc` helpers (`0k`), and enforces `uiModalFooter()` (`0l`). |
| AI HTTP and quota | Provider requests already use `TtsHttp` where their transport contracts match. Other callers keep their distinct network and response policies. CDR processing uses the existing quota reservation directly. |
| Browser, iOS and website | Each repository records its review in its own roadmap. The website 404 stays independent of locale redirects. iOS build verification requires macOS and Xcode. |

## Maintenance checks

| Candidate | First action |
| --- | --- |
| Portal and plugin markup coverage | Use the portal smoke check for views and first-party JavaScript. Use the plugin validator for bundled and Community PHP views. Use stylesheet classes for static presentation and keep provider package checks in the catalog workflow. |
| WhatsApp and Telegram inboxes | Both use the shared transport, polling, timeline ordering and media helpers. Future changes should preserve the provider action fields, delivery states and minimum host version. |
| Existing public-site includes | Use the website roadmap and the existing shared header, navigation and footer before adding a section. Preserve the standalone localized 404 response. |

A batch is ready for review when real callers use the chosen shared component, the
replacement avoids a second live implementation, and relevant behavior and visual
checks pass. Link that batch from the roadmap of the repository that owns the changes.

## Incremental large-file decomposition (Boy Scout Rule)

Do **not** perform big-bang rewrites of working, tested monoliths. Instead, split large
files incrementally: whenever a feature or bug fix touches one of the files below, first
extract the affected responsibility into a dedicated, lower-triangular module with tests,
then apply the change.

### Completed baseline wave (2026-12-10)
- `conf/sbin/aipbx-priv`: extracted `update` (`conf/sbin/aipbx-priv.d/update.sh`) and `ai` (`conf/sbin/aipbx-priv.d/ai.sh`) handlers; verified by `scripts/test_privilege_isolation.py`.
- Mobile SIP engine: unified Android and iOS `phone_engine.html` (~900 lines duplicated per platform) into a single byte-for-byte shared `aipbx-sip-core.js` verified by `scripts/pre_release_check.sh`.
- Portal information architecture: moved Live Diagnostics from `/asterisk-settings` to `/asterisk-logs`, moved PJSIP ACL & Protected Safelist to `/fail2ban?tab=pjsip_acl`, consolidated `/push-settings` JSON upload to a single auto-detecting button, widened desktop form modals, and converted `/backup`, `/system-update`, and `/certificates` to `uiTabs()`.

### Completed Wave 1, Wave 2 & Mobile large-file splits (2026-12-13)
All 7 large-file and mobile CI targets were completed with strictly lower-triangular module boundaries, zero circular dependencies, and 100% preserved public APIs / CLI / Activity contracts:

| File / Target | Before -> After | Extracted modules / deliverables | Verification gate |
| --- | --- | --- | --- |
| `conf/sbin/aipbx-ha` | 2,796 -> **969 lines** (-65.3%) | `conf/sbin/aipbx_ha_lib/`: `validators.py` (726), `ha_sys.py` (676), `ha_ssh.py` (270), `ha_replication.py` (395), `ha_vip.py` (182), `ha_watchdog.py` (602) | `py_compile`, `scripts/test_aipbx_ha.py` (19/19 OK) |
| `web/src/core/PluginManager.php` | 2,140 -> **1,544 lines** (-27.9%) | `PluginCatalogClient.php`, `PluginKeyValueStore.php`, `PluginServiceBridge.php`, `PluginSchemaValidator.php` (385), `PluginArchiveInstaller.php` (322) | `php -l`, PHPStan level 5, `Plugin*Test.php` + `SystemUpdateServiceTest` |
| `web/assets/js/header_phone.js` | 1,283 -> **404 lines** (-68.5%) | `header_phone_sip.js` (494) -> `header_phone_call.js` (351) -> `header_phone.js` (404), alongside `header_phone_{transfer,devices,video}.js` | `node --check`, `php -l app_header.php` |
| `web/assets/js/chat.js` | 1,185 -> **631 lines** (-46.8%) | `chat_ws.js` (162) -> `chat_render.js` (419) -> `chat.js` (631) -> `chat_groups.js` | `node --check`, `php -l chat/index.php` |
| `conf/sbin/aipbx-vpn` | 1,252 -> **871 lines** (-30.4%) | `conf/sbin/aipbx_vpn_lib/`: `profiles.py` (296), `pki.py` (62), `firewall.py` (77), `config_gen.py` (247), `runtime.py` (139) | `py_compile`, `scripts/test_aipbx_vpn.py` (37/37 OK), `scripts/test_tls_policy.py` (10/10 OK) |
| `AiPBX-Android/.../DialerActivity.kt` | 2,443 -> **756 lines** (-69.1%) | `DialerDialpadTab.kt` (173), `DialerHistoryTab.kt` (174), `DialerContactsTab.kt` (176), `DialerChatTab.kt` (462), `DialerChatRoom.kt` (462), `DialerFeaturesTab.kt` (317) | `./gradlew :app:compileDebugKotlin :app:testDebugUnitTest` (BUILD SUCCESSFUL) |
| `AiPBX-ios` Swift unit test CI | — | Added `.github/workflows/ios-tests.yml` (`macos-latest`, `xcodegen generate`, `xcodebuild test -scheme AiPBX -only-testing:AiPBXTests`, `CODE_SIGNING_ALLOWED=NO`) | YAML + `project.yml` scheme/target validation |

### Guardrails
- **Stabilization cadence:** After every major feature wave, reserve 1–2 patch releases strictly for field bug fixes, upgrade-path testing (DB + plugins from previous released version), and UI simplification.
- **Pre-release gate:** Always run `bash scripts/pre_release_check.sh` and follow [RELEASE_CHECKLIST.md](RELEASE_CHECKLIST.md) before tagging.
