<?php
/**
 * Central UI component helpers (button / form / badge / table row builders)
 *
 * Split out of config.php (483 lines) on 2026-08-31: config.php should hold
 * the environment variables, DB connection, settings reads and session/
 * security helpers; HTML-producing UI functions had no business there. For
 * backward compatibility config.php requires this file at its end — the ~30
 * existing consumer files need no change.
 */
/**
 * UI Component Helpers for Centralized Single-Point UI Management
 */
require_once __DIR__ . '/helpers.php';
/**
 * The shared styles, in cascade order: a later file may refine an earlier one, so keep this order.
 */
function uiStylesheets(): string {
    $html = '';
    foreach (['cards', 'tables', 'forms', 'buttons', 'feedback', 'auth', 'topbar', 'widgets', 'tooltips', 'responsive', 'helpers', 'utilities'] as $name) {
        $html .= '<link rel="stylesheet" href="' . asset('/assets/css/ui/' . $name . '.css') . '">' . "\n";
    }
    return $html;
}

/**
 * HTML-escape for output, the same on every page. Until 2026-12-04 each view declared its own
 * $h closure for this (four near-identical variants); they all became h() calls. Like the old
 * closures it stringifies anything and quotes single and double quotes.
 */
function h(mixed $value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Resolve a shorter display title for a page header (falls back to the original title).
 *
 * @return array{0: string, 1: string} [displayTitleHtml, fullPlainTitleForTooltip]
 */
function uiResolveShortPageTitle(string $title): array {
    $plain = trim(html_entity_decode(strip_tags($title), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($plain === '') {
        return [$title, ''];
    }

    $path = rtrim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/');
    static $routeShortKey = [
        '/advanced-config'      => 'sidebar.item_advanced_config',
        '/ai-cloud'             => 'sidebar.item_ai_cloud',
        '/ai-tts'               => 'sidebar.item_ai_tts',
        '/audit-log'            => 'sidebar.item_audit_log',
        '/backup'               => 'sidebar.item_backup',
        '/blacklist'            => 'sidebar.item_blacklist',
        '/boss-secretary'       => 'sidebar.item_boss_secretary',
        '/brand-settings'       => 'sidebar.item_brand_settings',
        '/call-modifiers'       => 'sidebar.item_call_modifiers',
        '/call-quality'         => 'sidebar.item_call_quality',
        '/cdr-reports'          => 'sidebar.item_cdr_reports',
        '/conferences'          => 'sidebar.item_conferences',
        '/custom-configs'       => 'sidebar.item_custom_configs',
        '/custom-dialplan'      => 'sidebar.item_custom_dialplan',
        '/dialplan-rules'       => 'sidebar.item_normalization',
        '/end-call'             => 'sidebar.item_end_call',
        '/extensions'           => 'sidebar.item_extensions',
        '/external-dbs'         => 'sidebar.item_external_dbs',
        '/fail2ban'             => 'sidebar.item_fail2ban',
        '/feature-codes'        => 'sidebar.item_feature_codes',
        '/feature-codes-status' => 'sidebar.item_feature_codes_status',
        '/file-storage'         => 'sidebar.item_file_storage',
        '/firewall'             => 'sidebar.item_firewall',
        '/google-integration'   => 'sidebar.item_google_integration',
        '/integrations/google'  => 'sidebar.item_google_integration',
        '/inbound-normalization'=> 'sidebar.item_normalization',
        '/mail-settings'        => 'sidebar.item_mail_settings',
        '/mail-templates'       => 'sidebar.item_mail_settings',
        '/meetings'             => 'sidebar.item_meetings',
        '/ms-teams'             => 'sidebar.item_ms_teams',
        '/network-services'     => 'sidebar.item_network_services',
        '/pause-reports'        => 'sidebar.item_pause_reports',
        '/pause-reasons'        => 'sidebar.item_pause_reports',
        '/pending-sync'         => 'sidebar.item_pending_sync',
        '/plugins'              => 'sidebar.item_plugins',
        '/privacy'              => 'sidebar.item_privacy',
        '/reminders'            => 'sidebar.item_reminders',
        '/reverse-proxy'        => 'sidebar.item_reverse_proxy',
        '/ring-groups'          => 'sidebar.item_ring_groups',
        '/roles'                => 'sidebar.item_roles',
        '/scheduled-tasks'      => 'sidebar.item_scheduled_tasks',
        '/sip-capture-settings' => 'sidebar.item_sip_capture_settings',
        '/sounds'               => 'sidebar.item_sounds',
        '/system-users'         => 'sidebar.item_system_users',
        '/trunks'               => 'sidebar.item_trunks',
    ];

    if ($path !== '' && isset($routeShortKey[$path]) && function_exists('t')) {
        $skip = ($path === '/system-users' && $plain !== trim(html_entity_decode(strip_tags((string) t('system_users.title')), ENT_QUOTES | ENT_HTML5, 'UTF-8')))
            || ($path === '/extensions' && $plain !== trim(html_entity_decode(strip_tags((string) t('extensions.title')), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if (!$skip) {
            $key = $routeShortKey[$path];
            $short = trim((string) t($key));
            if ($short !== '' && $short !== $key && mb_strlen($short, 'UTF-8') < mb_strlen($plain, 'UTF-8')) {
                return [htmlspecialchars($short, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $plain];
            }
        }
    }

    if (!str_contains($title, '<') && mb_strlen($plain, 'UTF-8') > 18) {
        $clean = trim((string) preg_replace('/\s*\([^()]{2,}\)\s*$/u', '', $plain));
        if ($clean !== '' && mb_strlen($clean, 'UTF-8') >= 3 && mb_strlen($clean, 'UTF-8') < mb_strlen($plain, 'UTF-8')) {
            return [htmlspecialchars($clean, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $plain];
        }
    }

    return [$title, ''];
}

/**
 * The title of a page, the same everywhere: bar, icon tile, title, then status badges on the left and
 * actions on the right, with the help button first. See /ui-kit.
 *
 *     echo uiPageHeader('fa-phone', $title, 'xHelpBox');
 *
 * With badges or actions:
 *
 *     echo uiPageHeaderOpen('fa-phone', $title, 'xHelpBox');
 *     ...badges...
 *     echo uiPageHeaderActions();
 *     ...buttons...
 *     echo uiPageHeaderClose();
 *
 * @param string $icon  'fa-x', or 'fab fa-x' for a brand icon
 * @param string $title Ready HTML, like every t() on these pages
 * @param string $help  Id of the uiHelpBoxOpen() it opens
 */
function uiPageHeaderOpen(string $icon, string $title, string $help = ''): string {
    $GLOBALS['uiPageHeaderHelp'] = $help;
    $class = str_contains($icon, ' ') ? $icon : 'fas ' . $icon;
    [$displayTitle, $fullTitle] = uiResolveShortPageTitle($title);
    $tipAttr = $fullTitle !== ''
        ? ' data-tip="' . htmlspecialchars($fullTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" data-tip-tap="1"'
        : '';
    return '<div class="card-header"><div class="card-title"><i class="' . htmlspecialchars($class) . '"></i> <span class="page-title-text"' . $tipAttr . '>' . $displayTitle . '</span>';
}

/** The "Experimental" mark of a feature that still changes (sidebar entry, page title). */
function uiExperimentalBadge(): string {
    $hint = htmlspecialchars(t('common.experimental_hint'), ENT_QUOTES);
    return '<span class="badge badge-warning u-fs-10" data-tip="' . $hint . '" data-tip-tap="1" aria-label="' . $hint . '">'
        . htmlspecialchars(t('common.experimental')) . '</span>';
}

/**
 * Builds the `data-match-paths` attribute for a nav link so SPA navigation
 * keeps the parent sidebar/topbar item & group active on sibling/child routes
 * (e.g. /mail-templates -> /mail-settings, /outbound-routes -> /did-routes).
 * Derived once from src/routes.php (single source of truth).
 */
function uiNavMatchPathsAttr(array $item): string {
    static $pathsByModule = null;
    if ($pathsByModule === null) {
        $pathsByModule = [];
        $routesFile = __DIR__ . '/routes.php';
        if (is_file($routesFile)) {
            foreach ((array) require $routesFile as $rPath => $rTarget) {
                if (is_array($rTarget) && !empty($rTarget['module'])) {
                    $pathsByModule[$rTarget['module']][] = (string) $rPath;
                }
            }
        }
    }
    $paths = [(string) ($item['href'] ?? '')];
    foreach ((array) ($item['pages'] ?? []) as $p) {
        foreach ($pathsByModule[$p] ?? [] as $rp) {
            if (!in_array($rp, $paths, true)) {
                $paths[] = $rp;
            }
        }
    }
    $paths = array_values(array_filter($paths, static fn(string $v): bool => $v !== ''));
    if (count($paths) <= 1) {
        return '';
    }
    return ' data-match-paths="' . htmlspecialchars(implode(',', $paths), ENT_QUOTES) . '"';
}

function uiPageHeaderActions(): string {
    $help = (string) ($GLOBALS['uiPageHeaderHelp'] ?? '');
    return '</div><div class="page-actions">' . ($help !== '' ? uiHelpButton($help) : '');
}

function uiPageHeaderClose(): string {
    return '</div></div>';
}

function uiPageHeader(string $icon, string $title, string $help = ''): string {
    return uiPageHeaderOpen($icon, $title, $help) . uiPageHeaderActions() . uiPageHeaderClose();
}

/** The round "?" that opens a help box. */
function uiHelpButton(string $boxId): string {
    $label = htmlspecialchars(t('common.module_guide'), ENT_QUOTES);
    return '<button type="button" class="btn-help" onclick="toggleModuleHelp(' . jsArg($boxId) . ')" data-tip="'
        . $label . '" aria-label="' . $label . '"><i class="fas fa-question-circle" aria-hidden="true"></i></button>';
}

/** A help box, closed until its button is pressed. The body goes between Open and Close. */
function uiHelpBoxOpen(string $id, string $title): string {
    return '<div class="module-help-box" id="' . htmlspecialchars($id, ENT_QUOTES) . '"><h4><i class="fas fa-info-circle"></i> ' . $title . '</h4>';
}

function uiHelpBoxClose(): string {
    require_once __DIR__ . '/doc_links.php';
    return uiDocLink() . '</div>';                 // the page's documentation, when it has one (doc_links.php)
}

/**
 * Compact "(i)" info button next to a label that reveals hint text on hover/tap.
 */
function uiHint(string $text): string {
    $safe = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return '<button type="button" class="ui-hint-icon" data-tip="' . $safe . '" data-tip-tap="1" aria-label="' . $safe . '"><i class="fas fa-info-circle" aria-hidden="true"></i></button>';
}

/**
 * A row of tabs, the same on every page. Panes are elements with data-tab-pane="key"; the shared
 * script shows the chosen one. An item with 'onclick' or 'href' does its own thing instead.
 *
 * @param array<string, array{label: string, icon?: string, icon_only?: bool, badge?: string, badge_html?: string, badge_class?: string, onclick?: string, href?: string}> $items
 */
function uiTabs(array $items, string $active): string {
    $html = '<div class="ui-tabs" role="tablist">';
    foreach ($items as $key => $item) {
        $on = (string) $key === $active;
        $iconOnly = !empty($item['icon_only']) && !empty($item['icon']);
        $icon = !empty($item['icon'])
            ? '<i class="fas ' . htmlspecialchars($item['icon'], ENT_QUOTES) . '"' . ($iconOnly ? ' aria-hidden="true"' : '') . '></i>' . ($iconOnly ? '' : ' ')
            : '';
        // 'badge' is text; 'badge_html' is trusted markup (an icon), never user data.
        $badgeInner = ($item['badge_html'] ?? '') !== '' ? $item['badge_html'] : htmlspecialchars($item['badge'] ?? '');
        $badge = $badgeInner !== ''
            ? ' <span class="badge ' . htmlspecialchars($item['badge_class'] ?? 'badge-secondary', ENT_QUOTES) . '">' . $badgeInner . '</span>'
            : '';
        $inner = $icon . ($iconOnly ? '' : '<span>' . htmlspecialchars($item['label']) . '</span>') . $badge;
        $class = 'ui-tab' . ($on ? ' active' : '') . ($iconOnly ? ' is-icon-only' : '');
        $data = ' data-tab="' . htmlspecialchars((string) $key, ENT_QUOTES) . '" role="tab" aria-selected="' . ($on ? 'true' : 'false') . '"';
        if ($iconOnly) {
            $safeLabel = htmlspecialchars($item['label'], ENT_QUOTES);
            $data .= ' data-tip="' . $safeLabel . '" aria-label="' . $safeLabel . '"';
        }
        if (!empty($item['href'])) {
            $html .= '<a href="' . htmlspecialchars($item['href'], ENT_QUOTES) . '" class="' . $class . ' u-text-decoration-none"' . $data . '>' . $inner . '</a>';
        } else {
            $click = $item['onclick'] ?? 'UIHelper.selectTab(this)';
            $html .= '<button type="button" class="' . $class . '"' . $data . ' onclick="' . htmlspecialchars($click, ENT_QUOTES) . '">' . $inner . '</button>';
        }
    }
    return $html . '</div>';
}

function uiSaveButton($title = null, $extra_attr = '', $icon = 'fa-save', ?bool $canEdit = null) {
    $title = $title ?? t('common.save');
    $allowed = $canEdit ?? hasModulePermission(getModuleKeyForPage(), 'edit');
    if (!$allowed) {
        return '';
    }
    $safe = htmlspecialchars($title, ENT_QUOTES);
    return '<button type="submit" class="btn btn-primary" data-tip="' . $safe . '" aria-label="' . $safe . '" ' . $extra_attr . '><i class="fas ' . htmlspecialchars($icon, ENT_QUOTES) . '" aria-hidden="true"></i><span class="btn-label">' . $safe . '</span></button>';
}

function uiCancelButton($onclick = '', $title = null) {
    $title = $title ?? t('common.cancel');
    $click_attr = !empty($onclick) ? 'onclick="' . htmlspecialchars($onclick, ENT_QUOTES) . '"' : '';
    $safe = htmlspecialchars($title, ENT_QUOTES);
    return '<button type="button" class="btn btn-secondary" ' . $click_attr . ' data-tip="' . $safe . '" aria-label="' . $safe . '"><i class="fas fa-times" aria-hidden="true"></i><span class="btn-label">' . $safe . '</span></button>';
}

function uiModalFooter($close_fn = '', $save_title = null, $save_attr = '', $save_icon = 'fa-save', ?string $customActionsHtml = null, ?bool $canEdit = null) {
    $can_edit = $canEdit ?? hasModulePermission(getModuleKeyForPage(), 'edit');
    if ($customActionsHtml !== null) {
        $close_btn = ($close_fn !== false && $close_fn !== '') ? uiCancelButton($close_fn, t('common.cancel')) : '';
        return '<div class="modal-footer">' . $close_btn . $customActionsHtml . '</div>';
    }
    $has_save = $save_title !== false;
    $save_title = $save_title ?? t('common.save');
    $close_label = (!$has_save || !$can_edit) ? t('common.close') : t('common.cancel');
    return '<div class="modal-footer">' .
               uiCancelButton($close_fn, $close_label) .
               ($has_save && $can_edit ? uiSaveButton($save_title, $save_attr, $save_icon, $can_edit) : '') .
           '</div>';
}

/**
 * Renders the 1-click Aktif/Pasif status-toggle form that ends nearly every list row.
 * Posts to each page's existing 'toggle_status' handler (PBXHelper::toggleStatus()) — $idFieldName
 * is passed in rather than assumed, so no page's POST handler needs to change to adopt this.
 */
function uiStatusToggleForm($id, $isActive, $idFieldName, $toggleField = 'toggle_status', $toggleValue = '1', ?bool $canEdit = null) {
    $active = ((int)$isActive === 1);
    $icon = $active ? 'fa-check-circle' : 'fa-times-circle';
    $label = $active ? t('common.active') : t('common.passive');
    $safeLabel = htmlspecialchars($label, ENT_QUOTES);
    $stateClass = $active ? 'is-active' : 'is-inactive';
    $allowed = $canEdit ?? hasModulePermission(getModuleKeyForPage(), 'edit');
    if (!$allowed) {
        return '<span class="ui-status-icon ' . $stateClass . '" data-tip="' . $safeLabel . '" data-tip-tap="1" aria-label="' . $safeLabel . '">'
            . '<i class="fas ' . $icon . '" aria-hidden="true"></i>'
            . '</span>';
    }
    $tip = htmlspecialchars($label . ' — ' . t('common.toggle_status'), ENT_QUOTES);
    return '<form method="POST" autocomplete="off" class="u-inline">'
        . '<input type="hidden" name="csrf_token" value="' . getCSRFToken() . '">'
        . '<input type="hidden" name="' . htmlspecialchars($toggleField) . '" value="' . htmlspecialchars((string)$toggleValue, ENT_QUOTES) . '">'
        . '<input type="hidden" name="' . htmlspecialchars($idFieldName) . '" value="' . htmlspecialchars((string)$id, ENT_QUOTES) . '">'
        . '<button type="submit" class="ui-status-icon ui-status-toggle ' . $stateClass . '" data-tip="' . $tip . '" aria-label="' . $tip . '">'
        . '<i class="fas ' . $icon . '" aria-hidden="true"></i>'
        . '</button></form>';
}

/**
 * Renders the delete-confirm mini-form (trash icon + JS confirm()) that ends nearly every list row.
 * $extraHidden lets pages with a compound delete key (e.g. roles.php's role_key) add extra hidden
 * fields after the id field, in insertion order, without needing their own copy of this form.
 */
function uiDeleteForm($id, $idFieldName, $deleteField, $confirmMessage = null, $title = null, $icon = 'fa-trash-alt', array $extraHidden = [], $formStyle = '', ?bool $canDelete = null) {
    $confirmMessage = $confirmMessage ?? t('common.confirm_delete');
    $title = $title ?? t('common.delete');
    $allowed = $canDelete ?? hasModulePermission(getModuleKeyForPage(), 'delete');
    if (!$allowed) {
        return '';
    }
    $extraHtml = '';
    foreach ($extraHidden as $name => $val) {
        $extraHtml .= '<input type="hidden" name="' . htmlspecialchars($name) . '" value="' . htmlspecialchars($val) . '">';
    }
    $formAttr = ($formStyle === '' || $formStyle === 'display:inline;')
        ? 'class="u-inline"'
        : 'style="' . htmlspecialchars($formStyle) . '"';
    $safeTitle = htmlspecialchars($title, ENT_QUOTES);
    return '<form method="POST" autocomplete="off" ' . $formAttr . ' onsubmit="return confirm(' . jsArg($confirmMessage) . ');">'
        . '<input type="hidden" name="csrf_token" value="' . getCSRFToken() . '">'
        . '<input type="hidden" name="' . htmlspecialchars($deleteField) . '" value="1">'
        . '<input type="hidden" name="' . htmlspecialchars($idFieldName) . '" value="' . htmlspecialchars($id) . '">'
        . $extraHtml
        . '<button type="submit" class="btn btn-danger btn-sm" data-tip="' . $safeTitle . '" aria-label="' . $safeTitle . '"><i class="fas ' . htmlspecialchars($icon) . '" aria-hidden="true"></i></button>'
        . '</form>';
}

/**
 * Renders just the edit button (calls the page's existing openEditXModal(rowJson) JS function — left
 * page-specific, not touched here). Standalone so pages whose actions cell has extra custom buttons
 * (e.g. system_users.php's "reset password") can still reuse this piece instead of the full
 * uiRowActions() wrapper.
 */
function uiEditButton(array $row, $editJsFn, $title = null, $icon = 'fa-edit', $btnClass = 'btn-secondary') {
    $title = $title ?? t('common.edit');
    $module = getModuleKeyForPage();
    $can_edit = hasModulePermission($module, 'edit');
    if (!$can_edit) {
        $title = t('common.view');
        $icon = 'fa-eye';
    }
    $safeFn = preg_replace('/[^a-zA-Z0-9_$.]/', '', (string) $editJsFn);
    $label = htmlspecialchars($title, ENT_QUOTES);
    return '<button type="button" class="btn ' . htmlspecialchars($btnClass) . ' btn-sm" onclick=\'' . $safeFn . '(' . jsArg($row) . ')\' data-tip="' . $label . '" aria-label="' . $label . '"><i class="fas ' . htmlspecialchars($icon) . '" aria-hidden="true"></i></button>';
}

/**
 * Composes optional $prefixHtml (e.g. uiStatusToggleForm() / copy button) + uiEditButton() + uiDeleteForm()
 * into a single canonical .table-actions-cell wrapper. Set $showDelete = false for rows where deletion is
 * conditionally disabled (e.g. end_call.php's built-in hangup/busy/congestion).
 */
function uiRowActions(array $row, $editJsFn, $idFieldName, $deleteField, $confirmMessage = null, $deleteTitle = null, $deleteIcon = 'fa-trash-alt', $editTitle = null, $editIcon = 'fa-edit', array $extraHidden = [], $showDelete = true, $editBtnClass = 'btn-secondary', string $prefixHtml = '') {
    $module = getModuleKeyForPage();
    if (!hasModulePermission($module, 'delete')) {
        $showDelete = false;
    }
    $id = $row['id'] ?? '';
    $html = '<div class="table-actions-cell">' . $prefixHtml . uiEditButton($row, $editJsFn, $editTitle, $editIcon, $editBtnClass);
    if ($showDelete) {
        $html .= uiDeleteForm($id, $idFieldName, $deleteField, $confirmMessage, $deleteTitle, $deleteIcon, $extraHidden);
    }
    return $html . '</div>';
}

/**
 * The badge of a boolean state, the same on every page: green when $on, $offClass (grey by default)
 * when not. $onLabel and $offLabel are ready HTML like t(); $offLabel falls back to $onLabel when
 * null (a badge whose text stays and only the color changes), and a null $onLabel prints no text.
 * $extraClass carries size and spacing utilities such as 'u-fs-11 u-ml-8'. A state with more than
 * two looks, or one driven by a value rather than a boolean, is uiStatusBadge().
 */
function uiBoolBadge(bool $on, $onLabel = null, $offLabel = null, string $extraClass = '', string $offClass = 'secondary'): string {
    $label = ($on ? $onLabel : $offLabel) ?? $onLabel;
    return '<span class="badge badge-' . ($on ? 'success' : $offClass) . ($extraClass !== '' ? ' ' . $extraClass : '') . '">'
        . ($label ?? '') . '</span>';
}

/**
 * Map-driven status/event badge (e.g. $map = ['SUCCESS' => 'success', 'FAILED' => 'danger']).
 * Falls back to $default when $value isn't in $map, mirroring DestinationRegistry::badgeClassFor()'s
 * ?? fallback style. $label defaults to $value itself when not given. PHP-rendered pages only —
 * client-side (JS-built) badges such as cc_supervisor.php's live view are out of scope.
 */
function uiStatusBadge($value, array $map, $default = 'info', $label = null, $icon = '') {
    $cls = 'badge-' . ($map[$value] ?? $default);
    $text = $label ?? $value;
    $iconHtml = $icon ? '<i class="fas ' . htmlspecialchars($icon) . '"></i> ' : '';
    return '<span class="badge ' . $cls . '">' . $iconHtml . htmlspecialchars($text) . '</span>';
}

/**
 * A table, the same on every page: scroll frame, table, header row. The page writes only its rows:
 *
 *     echo uiTableOpen([$name, ['label' => $ext, 'class' => 'col-hide-mobile'], '']);
 *     foreach ($rows as $r) { ... }   // <tr>...</tr>
 *     echo uiTableClose();
 *
 * A column is its label (ready HTML, like t(): escape anything a user typed before passing it) or
 * ['label', 'class', 'title']; null skips it (a column
 * only some users see: $canEdit ? $actions : null). No columns, no header row.
 * $opt: id, body_id, search (false: no search, paging or sorting), class (a script's hook),
 * attrs (trusted data-* for a script), frame (classes on the frame, e.g. a height limit).
 */
function uiTableOpen(array $columns, array $opt = []): string {
    $th = '';
    foreach ($columns as $c) {
        if ($c === null) {
            continue;
        }
        $c = is_array($c) ? $c : ['label' => $c];
        $th .= '<th' . (!empty($c['class']) ? ' class="' . htmlspecialchars($c['class'], ENT_QUOTES) . '"' : '')
            . (!empty($c['title']) ? ' title="' . htmlspecialchars($c['title'], ENT_QUOTES) . '"' : '') . '>' . ($c['label'] ?? '') . '</th>';
    }
    $class = trim('data-table ' . (($opt['search'] ?? true) ? '' : 'no-dt ') . ($opt['class'] ?? ''));
    $id = static fn(string $k): string => !empty($opt[$k]) ? ' id="' . htmlspecialchars($opt[$k], ENT_QUOTES) . '"' : '';
    return '<div class="' . htmlspecialchars(trim('table-responsive ' . ($opt['frame'] ?? '')), ENT_QUOTES) . '"><table class="' . htmlspecialchars($class, ENT_QUOTES) . '"'
        . $id('id') . (!empty($opt['attrs']) ? ' ' . $opt['attrs'] : '') . '>' . ($th !== '' ? '<thead><tr>' . $th . '</tr></thead>' : '')
        . '<tbody' . $id('body_id') . '>';
}

function uiTableClose(): string {
    return '</tbody></table></div>';
}

/**
 * Centralized Empty Table State Row Renderer
 */
function uiTableEmptyRow($colspan = 1, $message = null, $icon = 'fa-inbox') {
    $message = $message ?? t('common.no_records');
    return '<tr><td colspan="' . (int)$colspan . '">' .
               '<div class="empty-table-box">' .
                   '<i class="fas ' . htmlspecialchars($icon) . '"></i>' .
                   '<span>' . htmlspecialchars($message) . '</span>' .
               '</div>' .
           '</td></tr>';
}

/**
 * Unified audio announcement picker (single or multi-select) with inline audio preview
 * and an optional quick link to /sounds to upload or manage announcements.
 *
 * @param array<string, mixed> $config
 */
function uiAudioPicker(array $config): string {
    $name = (string) ($config['name'] ?? '');
    $id = (string) ($config['id'] ?? '');
    $mode = (($config['mode'] ?? 'single') === 'multiple') ? 'multiple' : 'single';
    $valueField = (string) ($config['value_field'] ?? 'audio_file');
    $announcements = is_array($config['announcements'] ?? null) ? $config['announcements'] : [];
    $selectedRaw = $config['selected'] ?? ($mode === 'multiple' ? [] : '');
    if (is_array($selectedRaw)) {
        $selectedList = array_map('strval', $selectedRaw);
    } elseif ((string) $selectedRaw !== '') {
        $selectedList = [(string) $selectedRaw];
    } else {
        $selectedList = [];
    }
    $selectClass = trim('form-control ' . (string) ($config['select_class'] ?? ''));
    $requiredAttr = !empty($config['required']) ? ' required' : '';
    $onchangeAttr = !empty($config['onchange']) ? ' onchange="' . h((string) $config['onchange']) . '"' : '';
    $multipleAttr = $mode === 'multiple'
        ? ' multiple size="' . max(2, min(10, (int) ($config['size'] ?? 4))) . '"'
        : '';

    $optionsHtml = '';
    if ($mode === 'single' && isset($config['empty_option'])) {
        $emptyVal = (string) ($config['empty_value'] ?? '');
        $isSel = in_array($emptyVal, $selectedList, true) ? ' selected' : '';
        $optionsHtml .= '<option value="' . h($emptyVal) . '" data-audio-file=""' . $isSel . '>'
            . h((string) $config['empty_option']) . '</option>';
    }
    if ($mode === 'single' && is_array($config['default_option'] ?? null)) {
        $defVal = (string) ($config['default_option']['value'] ?? '');
        $defLbl = (string) ($config['default_option']['label'] ?? $defVal);
        $defAudio = (string) preg_replace('/\.wav$/i', '', str_replace('custom/', '', $defVal));
        $isSel = in_array($defVal, $selectedList, true) ? ' selected' : '';
        $optionsHtml .= '<option value="' . h($defVal) . '" data-audio-file="' . h($defAudio) . '"' . $isSel . '>'
            . h($defLbl) . '</option>';
    }
    $showPath = !empty($config['show_audio_path']);
    foreach ($announcements as $anc) {
        $audioFile = (string) ($anc['audio_file'] ?? '');
        $cleanAudio = (string) preg_replace('/\.wav$/i', '', str_replace('custom/', '', $audioFile));
        $optVal = match ($valueField) {
            'id' => (string) ($anc['id'] ?? ''),
            'basename' => $cleanAudio,
            default => $audioFile,
        };
        $optLabel = (string) ($anc['title'] ?? $audioFile);
        if ($showPath && $audioFile !== '') {
            $optLabel .= ' (' . $audioFile . ')';
        }
        $isSel = in_array($optVal, $selectedList, true) ? ' selected' : '';
        $optionsHtml .= '<option value="' . h($optVal) . '" data-audio-file="' . h($cleanAudio) . '"' . $isSel . '>'
            . h($optLabel) . '</option>';
    }

    $previewTip = h(t('sounds.listen_tooltip'));
    $manageTip = h(t('sounds.manage_sounds_tooltip'));
    $showManage = ($config['show_manage_link'] ?? true)
        && function_exists('hasModulePermission')
        && hasModulePermission('sounds', 'view');

    $actionsHtml = '<div class="ui-audio-picker-actions">'
        . '<button type="button" class="btn btn-icon btn-secondary btn-sm" onclick="UIHelper.toggleAudioPickerPreview(' . jsArg($id) . ', this)" data-tip="' . $previewTip . '" aria-label="' . $previewTip . '">'
        . '<i class="fas fa-play" aria-hidden="true"></i>'
        . '</button>';
    if ($showManage) {
        $actionsHtml .= '<a href="/sounds" class="btn btn-icon btn-secondary btn-sm" data-tip="' . $manageTip . '" aria-label="' . $manageTip . '">'
            . '<i class="fas fa-folder-open" aria-hidden="true"></i>'
            . '</a>';
    }
    $actionsHtml .= '</div>';

    $randomHtml = '';
    if ($mode === 'multiple' && !empty($config['random_name'])) {
        $rndName = h((string) $config['random_name']);
        $rndIdAttr = !empty($config['random_id']) ? ' id="' . h((string) $config['random_id']) . '"' : '';
        $rndChecked = !empty($config['random_checked']) ? ' checked' : '';
        $rndLabel = h((string) ($config['random_label'] ?? ''));
        $randomHtml = '<label class="ui-audio-picker-random">'
            . '<input type="hidden" name="' . $rndName . '" value="0">'
            . '<input type="checkbox" name="' . $rndName . '"' . $rndIdAttr . ' value="1" class="u-accent"' . $rndChecked . '>'
            . '<span>' . $rndLabel . '</span>'
            . '</label>';
    }

    if ($mode === 'multiple') {
        $labelledByAttr = !empty($config['labelled_by'])
            ? ' aria-labelledby="' . h((string) $config['labelled_by']) . '"'
            : '';
        $itemsHtml = '';
        foreach ($announcements as $anc) {
            $audioFile = (string) ($anc['audio_file'] ?? '');
            $cleanAudio = (string) preg_replace('/\.wav$/i', '', str_replace('custom/', '', $audioFile));
            $optVal = match ($valueField) {
                'id' => (string) ($anc['id'] ?? ''),
                'basename' => $cleanAudio,
                default => $audioFile,
            };
            $optLabel = (string) ($anc['title'] ?? $audioFile);
            if ($showPath && $audioFile !== '') {
                $optLabel .= ' (' . $audioFile . ')';
            }
            $isChecked = in_array($optVal, $selectedList, true) ? ' checked' : '';
            $itemsHtml .= '<div class="ui-audio-picker-item">'
                . '<label class="ui-audio-picker-check">'
                . '<input type="checkbox" name="' . h($name) . '" value="' . h($optVal) . '" data-audio-file="' . h($cleanAudio) . '" class="u-accent"' . $isChecked . '>'
                . '<span class="ui-audio-picker-label">' . h($optLabel) . '</span>'
                . '</label>'
                . '<button type="button" class="btn btn-icon btn-secondary btn-sm ui-audio-picker-item-play" onclick="UIHelper.toggleAudioFilePreview(' . jsArg($cleanAudio) . ', this)" data-tip="' . $previewTip . '" aria-label="' . $previewTip . '">'
                . '<i class="fas fa-play" aria-hidden="true"></i>'
                . '</button>'
                . '</div>';
        }
        if ($itemsHtml === '') {
            $itemsHtml = '<div class="ui-audio-picker-empty">' . h(t('common.no_records')) . '</div>';
        }
        $controlHtml = '<div id="' . h($id) . '" class="ui-audio-picker-list" role="group"' . $labelledByAttr . ' data-audio-picker-list>'
            . $itemsHtml
            . '</div>';
    } else {
        $controlHtml = '<select name="' . h($name) . '" id="' . h($id) . '" class="' . h($selectClass) . '"' . $multipleAttr . $requiredAttr . $onchangeAttr . '>'
            . $optionsHtml
            . '</select>';
    }

    return '<div class="ui-audio-picker" data-audio-picker>'
        . '<div class="ui-audio-picker-row">'
        . $controlHtml
        . $actionsHtml
        . '</div>'
        . $randomHtml
        . '</div>';
}

/**
 * Unified searchable checkbox-card multi-picker for roles, users, and extensions.
 * Matches the Queues supervisor card grid & uiAudioPicker active styling across core
 * pages and plugins while submitting standard checkbox arrays (`name[]`).
 *
 * @param array<string, mixed> $config
 */
function uiCheckPicker(array $config): string {
    $name = (string) ($config['name'] ?? '');
    $id = (string) ($config['id'] ?? '');
    $items = is_array($config['items'] ?? null) ? $config['items'] : [];
    $selectedRaw = $config['selected'] ?? [];
    if (is_array($selectedRaw)) {
        $selectedList = array_values(array_filter(array_map(static fn($v): string => trim((string) $v), $selectedRaw), static fn(string $v): bool => $v !== ''));
    } else {
        $selectedList = array_values(array_filter(array_map('trim', explode(',', (string) $selectedRaw)), static fn(string $v): bool => $v !== ''));
    }
    $selectedMap = array_fill_keys($selectedList, true);

    $total = count($items);
    $searchable = array_key_exists('searchable', $config) ? !empty($config['searchable']) : ($total >= 7);
    $showActions = array_key_exists('show_actions', $config) ? !empty($config['show_actions']) : ($total >= 4);
    $columns = (string) ($config['columns'] ?? '2');
    $maxHeight = max(100, min(420, (int) ($config['max_height'] ?? 200)));
    $checkboxClass = trim('u-accent ' . (string) ($config['checkbox_class'] ?? ''));
    $sentField = trim((string) ($config['sent_field'] ?? ''));
    $emptyText = (string) ($config['empty_text'] ?? t('common.no_records'));
    $searchPh = (string) ($config['search_placeholder'] ?? t('common.filter_placeholder', 'Filter…'));
    $labelledByAttr = !empty($config['labelled_by']) ? ' aria-labelledby="' . h((string) $config['labelled_by']) . '"' : '';
    $idAttr = $id !== '' ? ' id="' . h($id) . '"' : '';

    $gridClass = 'ui-check-picker-grid';
    if ($columns === '1') {
        $gridClass .= ' ui-check-picker-cols-1';
    } elseif ($columns === 'compact') {
        $gridClass .= ' ui-check-picker-cols-compact';
    }

    $checkedCount = 0;
    $itemsHtml = '';
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $val = (string) ($item['value'] ?? '');
        $label = (string) ($item['label'] ?? $val);
        $sub = (string) ($item['sub'] ?? '');
        $badge = (string) ($item['badge'] ?? '');
        $badgeClass = (string) ($item['badge_class'] ?? 'badge-secondary');
        $disabled = !empty($item['disabled']);
        $isChecked = !$disabled && isset($selectedMap[$val]);
        if ($isChecked) {
            $checkedCount++;
        }
        $searchHay = mb_strtolower(trim($label . ' ' . $sub . ' ' . $val . ' ' . $badge), 'UTF-8');

        $metaHtml = '<span class="ui-check-picker-text">'
            . '<span class="ui-check-picker-title">' . h($label) . '</span>'
            . ($sub !== '' && $sub !== $label ? '<span class="ui-check-picker-sub">' . h($sub) . '</span>' : '')
            . '</span>';
        $badgeHtml = $badge !== ''
            ? '<span class="badge ' . h($badgeClass) . ' ui-check-picker-badge">' . h($badge) . '</span>'
            : '';

        $itemsHtml .= '<label class="ui-check-picker-item" data-check-search="' . h($searchHay) . '">'
            . '<input type="checkbox" name="' . h($name) . '" value="' . h($val) . '" class="' . h($checkboxClass) . '"'
            . ($isChecked ? ' checked' : '')
            . ($disabled ? ' disabled' : '')
            . '>'
            . $metaHtml
            . $badgeHtml
            . '</label>';
    }

    if ($itemsHtml === '') {
        $itemsHtml = '<div class="ui-check-picker-empty">' . h($emptyText) . '</div>';
    }

    $barHtml = '';
    if ($total > 0 && ($searchable || $showActions)) {
        $searchHtml = '';
        if ($searchable) {
            $searchHtml = '<div class="ui-check-picker-search">'
                . '<i class="fas fa-search" aria-hidden="true"></i>'
                . '<input type="search" class="form-control ui-check-picker-filter" placeholder="' . h($searchPh) . '" aria-label="' . h($searchPh) . '" data-check-picker-search>'
                . '</div>';
        }
        $selectAllTip = h(t('common.select_all', 'Select all'));
        $clearTip = h(t('common.clear_selection', 'Clear selection'));
        $actionsHtml = '<div class="ui-check-picker-meta">'
            . '<span class="ui-check-picker-count" data-check-picker-count>' . $checkedCount . ' / ' . $total . '</span>';
        if ($showActions) {
            $actionsHtml .= '<button type="button" class="btn btn-icon btn-secondary btn-xs" data-check-picker-all data-tip="' . $selectAllTip . '" aria-label="' . $selectAllTip . '">'
                . '<i class="fas fa-check-double" aria-hidden="true"></i></button>'
                . '<button type="button" class="btn btn-icon btn-secondary btn-xs" data-check-picker-none data-tip="' . $clearTip . '" aria-label="' . $clearTip . '">'
                . '<i class="fas fa-times" aria-hidden="true"></i></button>';
        }
        $actionsHtml .= '</div>';
        $barHtml = '<div class="ui-check-picker-bar">' . $searchHtml . $actionsHtml . '</div>';
    }

    $sentHtml = $sentField !== ''
        ? '<input type="hidden" name="' . h($sentField) . '" value="1">'
        : '';

    return '<div' . $idAttr . ' class="ui-check-picker" data-check-picker>'
        . $sentHtml
        . $barHtml
        . '<div class="' . $gridClass . '" role="group"' . $labelledByAttr . ' data-check-picker-grid style="--ui-cp-maxh:' . $maxHeight . 'px">'
        . $itemsHtml
        . '</div>'
        . '</div>';
}
