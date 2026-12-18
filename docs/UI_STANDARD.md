# AiPBX Portal UI Design Standard

This document defines the canonical UI design and implementation standard for all AiPBX portal pages (`web/templates/views/`, `web/src/ui_helpers.php`, `web/assets/css/`, `web/assets/js/`, and `web/lang/`).

- **Canonical reference view:** [`web/templates/views/ring_groups/index.php`](../web/templates/views/ring_groups/index.php)
- **Automated linter / test suite:** [`web/tests/unit/UiConsistencyTest.php`](../web/tests/unit/UiConsistencyTest.php)

---

## 1. Page Header

- Render page headers via `uiPageHeaderOpen()` / `uiPageHeader()` in `web/src/ui_helpers.php`.
- Display a FontAwesome icon + short, scannable title.
- **No item-count badges** in page headers.
- Right-aligned header actions MUST be **`32×32px` icon-only buttons** with `data-tip` and `aria-label` (avoid native `title` attributes).
- Use the `[?]` help toggle in the page header for page-level documentation instead of inline info banners or multi-line intros.

---

## 2. Tabs

- Use `uiTabs()` whenever a page serves more than two distinct operational workflows (e.g., `/health` with **Checks**, **Alarms**, and **Daily summary** tabs).
- Keep tab labels short and scannable.
- **No duplicate `card-title` / `card-header`** inside `[data-tab-pane]` or `.settings-tab-pane` that merely repeats the active tab name and contains no interactive controls.
- **Tabbed table toolbar merging:** Tabbed table pages MUST NOT waste a separate `.card-header` row for `.card-title` + `+` action button above a DataTable; action buttons and any help `[?]` (`data-tip`) sit inline right beside `.dt-length-select` inside `.dt-toolbar-actions` in the DataTable toolbar (automated by `mergeTabHeaderIntoTableToolbar()` in `web/assets/js/ui_helper.js`).
- Keep `.card-header` only for distinct secondary stacked sections inside a single tab pane or non-table status headers.

---

## 3. CRUD List Tables (Reference: `ring_groups`)

1. **No standalone `#` / `ID` display column:**
   - Do not render `<th>#</th>` or `<th>ID</th>` for database row IDs.
   - Explicit allowlist ONLY for genuine non-ID `#` columns: `pause_reasons`, `my_phone` (voicemail slot), and `cdr_reports` (call-journey toggle).
2. **No drag-and-drop row reorder handles:**
   - Do not use `.row-drag-handle` or `enableRowReorder` in list views.
3. **No separate `DURUM` (`Status`) column for Active/Inactive toggles:**
   - Do **NOT** create a separate `DURUM` / `Status` column for enable/disable toggles (saves horizontal space across all CRUD tables).
   - Live runtime telemetry columns (e.g., `CANLI DURUM` on `/extensions`) remain untouched.
   - Use read-only `span.ui-status-icon` (`.is-active`, `.is-inactive`, `.is-muted`, `.is-warn`, `.is-info`) only for non-toggleable indicators (e.g., 2FA or permission flags).
4. **Dedicated `İŞLEMLER` (`Actions`) column (far right):**
   - Header MUST use standardized `t('common.actions')` (TR: **`İşlemler`**, EN: **`Actions`**, DE: **`Aktionen`** — never `Eylemler` or singular `İşlem`).
   - All action controls MUST be uniform **`28×28px`** (`gap: 6px`) inside `.table-actions-cell` with `data-tip` and `aria-label`.
   - Fixed left-to-right order inside `.table-actions-cell`:
     `[Status toggle: soft pastel uiStatusToggleForm] -> [extra domain actions] -> [Edit: fa-edit] -> [Delete: ALWAYS red btn-danger with fa-trash / fa-trash-alt, NEVER fa-phone-slash]`
   - `uiStatusToggleForm(...)` renders `button.ui-status-icon.ui-status-toggle` (`.is-active` / `.is-inactive`) and MUST live inside `.table-actions-cell` — never in a separate `DURUM` column, never as a harsh solid `btn-success`/`btn-danger` button, and never read-only when toggleable.
5. **Dense Cell Formatting:**
   - Truncate long emails/identifiers with `.table-email-ellipsis` + `data-tip`.
   - **Multi-badge vertical stacking:** Whenever a table cell (or row field) contains 2+ `.badge` pills, stack them vertically (`display: flex; flex-direction: column; align-items: flex-start; gap: 3px;` via `:has(> .badge + .badge)` / `.badge-stack` in `web/assets/css/ui/tables.css`, and `.table-role-stack` for role lists).
   - Keep empty-state `colspan` attributes synchronized with the actual column count.

---

## 4. Forms & Hints

- **Zero verbose inline `<p>` / `<small>` descriptions** in forms, cards, or tab panes.
- Attach inline `(i)` hints via `uiHint(...)` directly next to the label or heading; tooltips render via the dark `#aipbx-tooltip` engine (`data-tip`).
- **Zero legacy tooltip markup:** never use `.field-help`, `.form-label-help`, or `.field-help-tip`.

---

## 5. Buttons

- Prefer **icon-only buttons** (`data-tip` + `aria-label`) for toolbar, card, and table actions.
- Use **single-word labels** (`Kaydet` / `Save`, `İptal` / `Cancel`, `Sil` / `Delete`, `Ekle` / `Add`, `Ara` / `Search`) for primary form/modal buttons.
- Avoid verbose multi-word button labels everywhere.

---

## 6. Layout Shell, Branding & Masonry Dashboards

- Desktop layout uses **`10px` framing gaps** and **4-corner rounded slot panels** (`web/assets/css/themes_slots.css`).
- `.content-area` is **self-scrolling** with `padding: 0`.
- Brand subtitle text is shown via `#aipbx-tooltip` (`data-tip`) on `brand_logo` hover rather than adding a second line to the header bar.
- Masonry card dashboards (`/dashboard`, `/cc-board`, `/cc-agent`) default to **Show card titles** enabled with concise short titles, `tabular-nums`, and batched layout updates to avoid first-paint jitter.

---

## 7. Verification

Run the automated UI consistency suite after any view/UI change:

```bash
php -l web/templates/views/<module>/index.php
web/vendor/bin/phpunit -c web/phpunit.xml web/tests/unit/UiConsistencyTest.php
```
