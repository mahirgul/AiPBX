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

## First review candidates

| Candidate | First action |
| --- | --- |
| Portal and plugin markup coverage | The current smoke rules for hand-written tables and fixed inline styling scan `templates/views/*/*.php`. Compare that coverage with bundled and Community views and JavaScript-built elements. Record missed cases with exact paths. |
| WhatsApp and Telegram inboxes | Both `public/inbox.js` files implement the same request sequence for CSRF, JSON errors and attachment responses. Compare their request and timeline behavior. Preserve provider-specific action fields, routes and delivery status, and verify the host version contract before sharing code. |
| Existing public-site includes | Check page headers, navigation, locale routing and styles for copies outside existing shared includes. Keep this inventory in the website roadmap. |

A batch is ready for review when real callers use the chosen shared component, the
replacement avoids a second live implementation, and relevant behavior and visual
checks pass. Link that batch from the roadmap of the repository that owns the changes.
