# Theme & Slot Layout Architecture (Draft / RFC)

> **Status:** Planned (Design Draft — tracked alongside Issue #204)
> **Scope:** Web Portal Shell (`web/templates/layouts/`, `web/assets/css/`)

## 1. Goal

Allow AiPBX administrators and users to customize the portal's visual style and layout—including CMS-style widget placement (`header-1/2/3`, `left-side`, `content`, `right-side`, `footer-1/2/3`), top-navbar vs. sidebar navigation, monochrome icons, and clean minimal themes (such as `shadcn/ui`-inspired presets)—without modifying core PHP files or breaking upgrades.

## 2. Architectural Principles

1. **Zero Arbitrary PHP in Themes:** Themes must never execute custom PHP code. A theme package consists strictly of a declarative `theme.json` manifest (slot assignments, layout mode, CSS token overrides) and optional scoped CSS custom properties. This prevents RCE/XSS risks and guarantees forward compatibility across AiPBX upgrades.
2. **Uncoupled Presentation Layer (Axiomatic Design):** Layout and theme resolution live strictly in the shell layer (`app_header.php`, `app_footer.php`, `ThemeService`). Business services, controllers, and RBAC (`auth.php`, `RoleRepository`) must never depend on the active theme or slot placement.
3. **Single Shell, Zero Page Rewrites:** Because all 100+ portal views already render inside `web/templates/layouts/app_header.php` and `web/templates/layouts/app_footer.php` and consume `web/assets/css/variables.css` + `layout.css`, slot rendering can be introduced centrally without rewriting individual view files.

## 3. Slot Grid Model

The portal shell exposes 9 standard regions (empty regions collapse automatically via CSS Grid):

```text
+--------------------+--------------------+--------------------+
|     header-1       |     header-2       |     header-3       |
+--------------------+--------------------+--------------------+
|                    |                    |                    |
|     left-side      |      content       |     right-side     |
|                    |   (active page)    |                    |
|                    |                    |                    |
+--------------------+--------------------+--------------------+
|     footer-1       |     footer-2       |     footer-3       |
+--------------------+--------------------+--------------------+
```

## 4. Built-in & Plugin Widgets (Modules)

Each slot accepts an ordered list of registered widget IDs. Every widget enforces its own RBAC visibility check before rendering:

| Widget ID | Description | Supported Orientations |
| :--- | :--- | :--- |
| `brand-logo` | Site logo & title | Header, Sidebar |
| `nav-menu` | Main portal navigation | Vertical (`left-side`/`right-side`) or Horizontal (`header-1/2`) |
| `user-menu` | User avatar (uploaded / Gravatar / initials) + profile & logout dropdown | Header, Sidebar |
| `softphone-trigger` | WebPhone drawer toggle & active call indicator | Header, Sidebar |
| `notifications` | Live alerts & missed call badge | Header |
| `language-picker` | Portal language selector | Header, Footer |
| `system-status` | Asterisk / HA / sync status pill | Header, Footer |
| `footer-links` | Version, GitHub, and license modal links | Footer |
| `plugin:<slug>:<widget>` | Sandboxed widget registered by an enabled plugin | Any declared slot |

## 5. Declarative `theme.json` Format

```json
{
  "schema_version": 1,
  "id": "minimal-topbar",
  "name": "Minimal Topbar",
  "icon_style": "monochrome",
  "tokens": {
    "--bg-page": "#ffffff",
    "--bg-surface": "#f8fafc",
    "--border-color": "#e2e8f0",
    "--text-primary": "#0f172a",
    "--accent": "#2563eb",
    "--radius-md": "8px"
  },
  "slots": {
    "header-1": ["brand-logo", "nav-menu"],
    "header-2": [],
    "header-3": ["softphone-trigger", "notifications", "user-menu"],
    "left-side": [],
    "right-side": [],
    "footer-1": ["system-status"],
    "footer-2": [],
    "footer-3": ["language-picker", "footer-links"]
  }
}
```

Validation rules on save/import:
- Only allowlisted CSS custom property names (`--*`) with sanitized color/length/font values (no `url()`, `expression()`, or raw `<style>` injection).
- Only registered widget IDs are accepted; unknown IDs are ignored safely.
- `content` is always rendered and cannot be removed or hidden by any theme.

## 6. Phased Rollout Plan

### Phase 1 — Built-in Presets & Profile Upgrades (Covers Issue #204)
- Add user profile avatars (manual upload with safe image validation, optional Gravatar, and automatic initials fallback).
- Add built-in theme presets (`Classic`, `Minimal / shadcn-inspired`) and a `Monochrome Icons` toggle via `variables.css` overrides.
- Add layout options: `Navigation Position` (`Left Sidebar` vs. `Top Navbar`) and `User Menu Position` (`Top Right` vs. `Sidebar Bottom`).

### Phase 2 — CMS Slot Engine & Theme Export/Import
- Introduce `SlotRegistry` and `ThemeService` inside `web/src/services/ui/`.
- Refactor `app_header.php` and `app_footer.php` to render the 9-slot grid dynamically from the active theme configuration.
- Add an Admin UI (`Settings → Appearance & Layout`) for assigning widgets to slots, previewing changes, and exporting/importing `theme.json` packages.
- Expose a safe `ui_widget` hook in `PluginManager` so plugins can provide optional widgets for any slot.
