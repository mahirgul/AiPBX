<?php
/**
 * Widget: nav_menu — Orientation-aware main navigation.
 * Renders vertical accordion sidebar when in left-side/right-side,
 * or horizontal dropdown/dropup navbar when in header-* / footer-*.
 */
$is_collapsed_cookie = $is_collapsed_cookie ?? (isset($_COOKIE['sidebar_collapsed']) && $_COOKIE['sidebar_collapsed'] === 'true');
$_slot_orientation = $_slot_orientation ?? 'vertical';

$sidebar_label = fn($l) => is_array($l) ? t($l[0], $l[1]) : t($l);
$sidebar_esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$sidebar_icon = static function (array $e): string {
    $rawIcon = trim((string) ($e['icon'] ?? ''));
    $icon = ($rawIcon !== '' && strlen($rawIcon) <= 120 && preg_match('/^[a-zA-Z0-9 _-]+$/', $rawIcon) === 1)
        ? $rawIcon
        : 'fas fa-puzzle-piece';
    $rawStyle = trim((string) ($e['icon_style'] ?? ''));
    $styleAttr = '';
    if ($rawStyle !== '' && strlen($rawStyle) <= 160) {
        $safe = [];
        $ok = true;
        foreach (explode(';', $rawStyle) as $decl) {
            $decl = trim($decl);
            if ($decl === '') {
                continue;
            }
            if (preg_match('/^(color|background-color|opacity|font-size)\s*:\s*(?:#[0-9a-fA-F]{3,8}|var\(--[a-zA-Z0-9-]{1,40}\)|rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}(?:\s*,\s*(?:0|1|0?\.\d+))?\s*\)|[a-zA-Z]{2,20}|\d+(?:\.\d+)?(?:px|rem|em|%)?)$/i', $decl) !== 1) {
                $ok = false;
                break;
            }
            $safe[] = $decl;
        }
        if ($ok && $safe !== []) {
            $styleAttr = ' style="' . htmlspecialchars(implode('; ', $safe) . ';', ENT_QUOTES, 'UTF-8') . '"';
        }
    }
    return '<i class="' . htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') . '"' . $styleAttr . '></i>';
};
$request_path = parse_url($request_uri ?? '', PHP_URL_PATH) ?: '/';
$is_active = fn($item) => ($item['href'] === $request_path)
    || ($active_page !== 'index.php' && in_array($active_page, $item['pages'], true))
    || (isset($item['uri']) && str_contains($request_uri, $item['uri']));

$visibleGroups = [];
$hasOps = false;
$hasSettings = false;
$forcedSection = null;
foreach (require dirname(__DIR__) . '/sidebar_menu.php' as $group) {
    $items = array_filter($group['items'], fn($item) => $item['show']);
    if (!$items) {
        continue;
    }
    $sec = (string) ($group['section'] ?? 'ops');
    if ($sec === 'settings') {
        $hasSettings = true;
    } else {
        $hasOps = true;
    }
    $open = ($active_page !== 'index.php' && in_array($active_page, $group['open_on'] ?? [], true))
        || ($request_path === '/' && in_array('index.php', $group['open_on'] ?? [], true))
        || (bool) array_filter($items, $is_active);
    if ($open && $forcedSection === null) {
        $forcedSection = $sec;
    }
    $visibleGroups[] = ['group' => $group, 'items' => $items, 'section' => $sec, 'open' => $open];
}

if ($_slot_orientation === 'horizontal'):
?>
<nav class="topbar-nav-menu" id="topbar-nav-menu" aria-label="Main Navigation">
    <?php foreach ($visibleGroups as $vg):
        $group = $vg['group'];
        $items = $vg['items'];
        $hasActive = $vg['open'];
        $group_label = $sidebar_label($group['label']);
    ?>
    <div class="topbar-nav-group <?php echo $hasActive ? 'has-active' : ''; ?>">
        <button type="button" class="topbar-nav-group-btn" onclick="toggleTopbarNavGroup(this, event)" aria-expanded="false" data-tip="<?php echo $sidebar_esc($group_label); ?>" aria-label="<?php echo $sidebar_esc($group_label); ?>">
            <?php echo $sidebar_icon($group); ?>
            <span><?php echo $sidebar_esc($group_label); ?></span>
            <i class="fas fa-chevron-down topbar-nav-chevron"></i>
        </button>
        <div class="topbar-nav-dropdown">
            <?php foreach ($items as $item): ?>
                <a href="<?php echo $sidebar_esc((string) $item['href']); ?>"<?php echo uiNavMatchPathsAttr($item); ?> class="topbar-nav-item<?php echo !empty($item['is_plugin']) ? ' is-plugin' : ''; ?><?php echo $is_active($item) ? ' active' : ''; ?>" title="<?php echo $sidebar_esc($sidebar_label($item['title'] ?? $item['label'])); ?>" onclick="onTopbarNavItemClick(this)">
                    <?php echo $sidebar_icon($item); ?>
                    <span><?php echo $sidebar_esc($sidebar_label($item['label'])); ?><?php echo !empty($item['experimental']) ? ' ' . uiExperimentalBadge() : ''; ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endforeach; ?>
</nav>
<script>
(function () {
    if (window._aipbxTopbarNavBound) return;
    window._aipbxTopbarNavBound = true;
    window.closeAllTopbarNavGroups = function () {
        document.querySelectorAll('.topbar-nav-group.open').forEach(function (g) {
            g.classList.remove('open');
            var b = g.querySelector('.topbar-nav-group-btn');
            if (b) b.setAttribute('aria-expanded', 'false');
        });
    };
    window.toggleTopbarNavGroup = function (btn, ev) {
        if (ev) ev.stopPropagation();
        var group = btn.closest('.topbar-nav-group');
        var willOpen = !group.classList.contains('open');
        window.closeAllTopbarNavGroups();
        if (willOpen) {
            group.classList.add('open');
            btn.setAttribute('aria-expanded', 'true');
            var dd = group.querySelector('.topbar-nav-dropdown');
            if (dd) {
                dd.classList.remove('align-right');
                var rect = dd.getBoundingClientRect();
                if (rect.right > window.innerWidth - 12) {
                    dd.classList.add('align-right');
                }
            }
        }
    };
    window.onTopbarNavItemClick = function (link) {
        document.querySelectorAll('.topbar-nav-item.active').forEach(function (el) { el.classList.remove('active'); });
        document.querySelectorAll('.topbar-nav-group.has-active').forEach(function (el) { el.classList.remove('has-active'); });
        link.classList.add('active');
        var grp = link.closest('.topbar-nav-group');
        if (grp) grp.classList.add('has-active');
        window.closeAllTopbarNavGroups();
    };
    document.addEventListener('click', function (ev) {
        if (!ev.target.closest('.topbar-nav-group')) {
            window.closeAllTopbarNavGroups();
        }
    });
    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape') {
            window.closeAllTopbarNavGroups();
        }
    });
})();
</script>
<?php
else:
    require_once dirname(__DIR__, 2) . '/src/asterisk_sync.php';
    $pending_sync_count = hasModulePermission('pending_sync', 'view') ? getPendingSyncCount() : 0;
    if (hasModulePermission('pending_sync', 'view')):
?>
    <a href="/pending-sync" class="nav-link" id="pending-sync-badge" style="display: <?php echo $pending_sync_count > 0 ? 'flex' : 'none'; ?>; align-items: center; justify-content: center; gap: 8px; margin: 0 12px 12px; padding: 10px 12px; border-radius: 8px; background: var(--warning); color: #1a1a1a; font-weight: 700; font-size: 13px; text-decoration: none;" title="<?php echo t('sidebar.pending_sync_tooltip'); ?>">
        <i class="fas fa-cloud-upload-alt"></i>
        <span class="nav-text"><?php echo t('sidebar.pending_sync_label'); ?> (<span id="pending-sync-count"><?php echo $pending_sync_count; ?></span>)</span>
    </a>
<?php endif; ?>

<?php
    $other_active_admins = ($role === 'admin') ? getOtherActiveAdmins($user['id'] ?? 0) : [];
    if (!empty($other_active_admins)):
        $other_names = array_map(fn($a) => $a['full_name'], $other_active_admins);
?>
    <div class="nav-link" style="display: flex; align-items: center; justify-content: center; gap: 8px; margin: 0 12px 12px; padding: 10px 12px; border-radius: 8px; background: var(--nav-active-bg); color: var(--primary); font-weight: 700; font-size: 12px; text-align: center;" title="<?php echo htmlspecialchars(implode(', ', $other_names)); ?>">
        <i class="fas fa-user-clock"></i>
        <span class="nav-text"><?php echo t('sidebar.other_admin_active'); ?></span>
    </div>
<?php endif; ?>

    <div class="sidebar-search-wrap">
        <div class="u-relative">
            <i class="fas fa-search u-pos-absolute u-left-10 u-top-50pc u-transform-translatey-50pc u-muted u-fs-12 u-pointer-events-none"></i>
            <input type="search" id="sidebar-menu-search" class="form-control form-control-sm u-pl-28 sidebar-search-input" placeholder="<?php echo htmlspecialchars(t('common.search', 'Ara...')); ?>" autocomplete="off" readonly onpointerdown="this.removeAttribute('readonly')" ontouchstart="this.removeAttribute('readonly')" onfocus="this.removeAttribute('readonly')" onblur="if(!this.value&&!(window.matchMedia&&window.matchMedia('(pointer:coarse)').matches))this.setAttribute('readonly','')" data-lpignore="true" data-1p-ignore="true" data-bwignore="true" data-form-type="other">
            <script>if(window.matchMedia&&window.matchMedia('(pointer:coarse)').matches){var _sb=document.getElementById('sidebar-menu-search');if(_sb)_sb.removeAttribute('readonly');}</script>
        </div>
    </div>

<?php
    $showSwitcher = $hasOps && $hasSettings && getSystemSetting('sidebar_layout', 'split') !== 'single';
    $activeSection = $forcedSection ?? 'ops';
    if ($showSwitcher):
?>
    <div id="sidebar-section-switcher" class="sidebar-section-switcher u-d-flex u-gap-6" role="tablist">
        <?php $opsTip = htmlspecialchars(t('sidebar.section_operations'), ENT_QUOTES); $setTip = htmlspecialchars(t('sidebar.section_settings'), ENT_QUOTES); ?>
        <button type="button" id="sb-sec-ops" role="tab" aria-selected="<?php echo $activeSection === 'ops' ? 'true' : 'false'; ?>" class="btn btn-xs u-flex-1 u-jc-center <?php echo $activeSection === 'ops' ? 'btn-primary' : 'btn-ghost'; ?>" onclick="switchSidebarSection('ops', true)" data-tip="<?php echo $opsTip; ?>" aria-label="<?php echo $opsTip; ?>">
            <i class="fas fa-briefcase" aria-hidden="true"></i>
        </button>
        <button type="button" id="sb-sec-settings" role="tab" aria-selected="<?php echo $activeSection === 'settings' ? 'true' : 'false'; ?>" class="btn btn-xs u-flex-1 u-jc-center <?php echo $activeSection === 'settings' ? 'btn-primary' : 'btn-ghost'; ?>" onclick="switchSidebarSection('settings', true)" data-tip="<?php echo $setTip; ?>" aria-label="<?php echo $setTip; ?>">
            <i class="fas fa-sliders-h" aria-hidden="true"></i>
        </button>
    </div>
<?php endif; ?>

    <ul class="nav-menu">
        <?php foreach ($visibleGroups as $vg):
            $group = $vg['group'];
            $items = $vg['items'];
            $sec = $vg['section'];
            $open = $vg['open'];
            $group_label = $sidebar_label($group['label']);
        ?>
            <li class="nav-group <?php echo ($open && !$is_collapsed_cookie) ? 'open' : ''; ?>" id="group-<?php echo $sidebar_esc((string) $group['id']); ?>" data-section="<?php echo $sidebar_esc($sec); ?>"<?php echo ($showSwitcher && $sec !== $activeSection) ? ' hidden' : ''; ?>>
                <button class="nav-toggle-btn" onclick="toggleNavGroup('group-<?php echo $sidebar_esc((string) $group['id']); ?>')" title="<?php echo $sidebar_esc($group_label); ?>">
                    <span class="toggle-title">
                        <?php echo $sidebar_icon($group); ?> <span class="nav-text"><?php echo $sidebar_esc($group_label); ?></span>
                    </span>
                    <i class="fas fa-chevron-down chevron-icon"></i>
                </button>
                <ul class="nav-submenu">
                    <?php foreach ($items as $item): ?>
                        <li>
                            <a href="<?php echo $sidebar_esc((string) $item['href']); ?>"<?php echo uiNavMatchPathsAttr($item); ?> class="nav-link<?php echo !empty($item['is_plugin']) ? ' is-plugin' : ''; ?><?php echo $is_active($item) ? ' active' : ''; ?>" title="<?php echo $sidebar_esc($sidebar_label($item['title'] ?? $item['label'])); ?>">
                                <?php echo $sidebar_icon($item); ?> <span class="nav-text"><?php echo $sidebar_esc($sidebar_label($item['label'])); ?><?php echo !empty($item['experimental']) ? ' ' . uiExperimentalBadge() : ''; ?></span>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </li>
        <?php endforeach; ?>
    </ul>
    <?php if ($showSwitcher): ?>
    <script>
    (function () {
        var forced = <?php echo json_encode($forcedSection); ?>;
        var current = forced || (localStorage.getItem('aipbx_sidebar_section') || 'ops');
        if (current !== 'ops' && current !== 'settings') current = 'ops';

        window.applySidebarSection = function () {
            var opsBtn = document.getElementById('sb-sec-ops');
            var setBtn = document.getElementById('sb-sec-settings');
            if (opsBtn && setBtn) {
                opsBtn.classList.toggle('btn-primary', current === 'ops');
                opsBtn.classList.toggle('btn-ghost', current !== 'ops');
                opsBtn.setAttribute('aria-selected', current === 'ops' ? 'true' : 'false');
                setBtn.classList.toggle('btn-primary', current === 'settings');
                setBtn.classList.toggle('btn-ghost', current !== 'settings');
                setBtn.setAttribute('aria-selected', current === 'settings' ? 'true' : 'false');
            }
            document.querySelectorAll('.sidebar .nav-group[data-section], .portal-center-pane .nav-group[data-section]').forEach(function (g) {
                g.hidden = g.getAttribute('data-section') !== current;
            });
        };

        window.switchSidebarSection = function (sec, persist) {
            current = (sec === 'settings') ? 'settings' : 'ops';
            if (persist) {
                try { localStorage.setItem('aipbx_sidebar_section', current); } catch (e) {}
            }
            window.applySidebarSection();
        };

        window.applySidebarSection();
    })();
    </script>
    <?php endif; ?>
<?php endif; ?>
