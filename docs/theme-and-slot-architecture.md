# Theme & Slot Layout Architecture

> **Status:** Implemented (16-slot shell, Classic/Minimal themes, monochrome icons, Gravatar & Manual Profile Photo Upload, and `theme.json` Export/Import complete; `PluginManager` `ui_widget` plugin hook deferred — tracked alongside Issue #204)
> **Scope:** Web Portal Shell (`web/templates/layouts/`, `web/templates/widgets/`, `web/src/services/ui/LayoutThemeService.php`, `web/themes/`, `web/assets/css/themes_slots.css`)

## 1. Goal

Allow AiPBX administrators and users to customize the portal's visual style and layout—including CMS-style widget placement across the 16-slot shell (`header-top`, `header-1/2/3`, `header-bottom`, `left-top/mid/bottom`, `right-top/mid/bottom`, `footer-top`, `footer-1/2/3`, `footer-bottom`), top-navbar vs. sidebar navigation, monochrome icons, and clean minimal themes (such as `shadcn/ui`-inspired presets)—without modifying core PHP files or breaking upgrades.

## 2. Architectural Principles

![Declarative theme.json and 16-slot portal shell resolution](img/theme-slot-architecture.svg)

1. **Zero Arbitrary PHP in Themes:** Themes must never execute custom PHP code. A theme package consists strictly of a declarative `theme.json` manifest (slot assignments, layout mode, CSS token overrides) and optional scoped CSS custom properties. This prevents RCE/XSS risks and guarantees forward compatibility across AiPBX upgrades.
2. **Uncoupled Presentation Layer (Axiomatic Design):** Layout and theme resolution live strictly in the shell layer (`app_header.php`, `app_footer.php`, `LayoutThemeService`). Business services, controllers, and RBAC (`auth.php`, `RoleRepository`) must never depend on the active theme or slot placement.
3. **Single Shell, Zero Page Rewrites:** Because all 100+ portal views already render inside `web/templates/layouts/app_header.php` and `web/templates/layouts/app_footer.php` and consume `web/assets/css/variables.css` + `layout.css`, slot rendering can be introduced centrally without rewriting individual view files.

## 3. Slot Grid Model

The portal shell exposes 16 standard regions around the fixed `content` workspace (empty regions collapse automatically via CSS Grid; legacy aliases `left-side` → `left-mid` and `right-side` → `right-mid` are normalized automatically):

![16-slot CMS portal layout grid](img/cms-slot-layout.svg)

```text
+--------------------------------------------------------------+
|                         header-top                           |
+--------------------+--------------------+--------------------+
|     header-1       |     header-2       |     header-3       |
+--------------------+--------------------+--------------------+
|                        header-bottom                         |
+--------------------+--------------------+--------------------+
|     left-top       |                    |     right-top      |
+--------------------+                    +--------------------+
|     left-mid       |      content       |     right-mid      |
|                    |   (active page)    |                    |
+--------------------+                    +--------------------+
|    left-bottom     |                    |    right-bottom    |
+--------------------+--------------------+--------------------+
|                         footer-top                           |
+--------------------+--------------------+--------------------+
|     footer-1       |     footer-2       |     footer-3       |
+--------------------+--------------------+--------------------+
|                        footer-bottom                         |
+--------------------------------------------------------------+
```

## 4. Built-in & Plugin Widgets (Modules)

Each slot accepts an ordered list of registered widget IDs from `LayoutThemeService::WIDGETS`. Every widget enforces its own RBAC visibility check before rendering:

| Widget ID | Description | Supported Orientations |
| :--- | :--- | :--- |
| `brand_logo` | Brand Logo (site logo, title, and hover tooltip showing brand subtitle) | Header, Sidebar |
| `nav_menu` | Navigation Menu (main portal navigation) | Vertical (`left-*`/`right-*`) or Horizontal (`header-*`/`footer-*`) |
| `phone_bar` | Phone & Quick Dial (WebPhone drawer trigger, quick dial & active call bar) | Header, Footer, Sidebar |
| `topbar_actions` | Notices & Pending Sync (live alerts, pending sync pill, quick actions) | Header, Footer |
| `user_menu` | User Menu & Avatar (uploaded photo / Gravatar / initials + profile & logout dropdown) | Header, Footer, Sidebar |
| `footer_links` | Version & Links (version, GitHub, language & license modal links) | Footer, Header |
| `plugin:<slug>:<widget>` | Sandboxed widget registered by an enabled plugin *(deferred)* | Any declared slot |

## 5. Declarative `theme.json` Format

```json
{
  "schema_version": 1,
  "id": "minimal",
  "name": "Minimal (Topbar / Monochrome)",
  "icon_style": "monochrome",
  "menu_display": "icon_only",
  "tokens": {
    "--bg-page": "#ffffff",
    "--bg-surface": "#f8fafc",
    "--border-color": "#e2e8f0",
    "--text-primary": "#0f172a",
    "--accent": "#2563eb",
    "--radius-md": "8px"
  },
  "slots": {
    "header-top": ["brand_logo", "nav_menu", "user_menu"],
    "header-1": [],
    "header-2": [],
    "header-3": [],
    "header-bottom": [],
    "left-top": [],
    "left-mid": [],
    "left-bottom": [],
    "right-top": [],
    "right-mid": [],
    "right-bottom": [],
    "footer-top": [],
    "footer-1": ["phone_bar"],
    "footer-2": ["topbar_actions"],
    "footer-3": ["footer_links"],
    "footer-bottom": []
  }
}
```

Validation rules on save/import:
- Only allowlisted CSS custom property names (`--*`) with sanitized color/length/font values (no `url()`, `expression()`, or raw `<style>` injection).
- Only registered widget IDs are accepted; unknown IDs are ignored safely.
- `content` is always rendered and cannot be removed or hidden by any theme.

## 6. Phased Rollout Status

### Phase 1 — Built-in Presets & Profile Upgrades (Implemented — Issue #204)
- User profile avatars: manual profile photo upload and removal (`256×256` PNG via `/my-phone?tab=appearance` and `/security`), Gravatar, and automatic initials fallback (`LayoutThemeService::renderUserAvatarHtml()`).
- Built-in declarative theme presets (`Classic`, `Minimal`) with light/dark support and `Multicolor` / `Monochrome` icon modes via allowlisted CSS custom properties.
- Configurable menu display (`Icon + Text`, `Icon only`, `Text only`), brand subtitle hover tooltip on `brand_logo`, and flexible navigation/user-menu placement.

### Phase 2 — 16-Slot CMS Engine, Per-User Appearance & Theme Export/Import (Implemented; Plugin Widget Hook Deferred)
- Implemented `LayoutThemeService` inside `web/src/services/ui/LayoutThemeService.php` with declarative `web/themes/*/theme.json` manifests and strict token/slot sanitization.
- Refactored `app_header.php` and `app_footer.php` to render the **16-slot grid** (`header-top`, `header-1/2/3`, `header-bottom`, `left-top/mid/bottom`, `right-top/mid/bottom`, `footer-top`, `footer-1/2/3`, `footer-bottom`) with automatic empty-slot collapse.
- Added Admin UI (`Settings → Appearance & Layout` in `brand_settings/index.php`) with interactive slot diagram (`cms_slot_layout_diagram_{en,tr,de}.svg`), slot placement selectors, theme defaults reset, and `theme.json` **Export / Import** (`GET /brand-settings?action=export_theme`, `POST /brand-settings` with `import_theme_json=1`).
- Added per-user **Theme & Layout** overrides and profile photo management under **My Phone → Appearance** (`/my-phone?tab=appearance`, persisted in `sys_users.ui_prefs`, honoring administrator theme lock when enabled).
- *Deferred:* `PluginManager` `ui_widget` hook for third-party plugin slot widgets.
