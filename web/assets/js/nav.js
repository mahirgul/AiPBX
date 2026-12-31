/**
 * Navigation Accordion & Sidebar Menu Module
 */
function toggleNavGroup(groupId) {
    const target = document.getElementById(groupId);
    if (!target) return;

    const isOpen = target.classList.contains('open');

    // Accordion: close every other open menu
    document.querySelectorAll('.nav-group').forEach(function(group) {
        if (group.id !== groupId) {
            group.classList.remove('open');
        }
    });

    // Open/close the selected group
    if (isOpen) {
        target.classList.remove('open');
    } else {
        target.classList.add('open');
        if (typeof target.scrollIntoView === 'function') {
            target.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        }
    }
}

function updateSidebarToggleIcon(isOpen) {
    const icon = document.getElementById('header-sidebar-toggle-icon') || document.querySelector('#header-sidebar-toggle i');
    if (!icon) return;
    if (isOpen) {
        icon.className = 'fas fa-chevron-left';
    } else {
        icon.className = 'fas fa-chevron-right';
    }
}

function toggleSidebar(e) {
    if (e) {
        e.stopPropagation();
    }
    const sidebar = document.getElementById('app-sidebar');
    const overlay = document.getElementById('mobile-sidebar-overlay');
    if (!sidebar) return;

    // On mobile screens (<=900px) open/close as a drawer
    if (window.innerWidth <= 900) {
        sidebar.classList.remove('collapsed');
        const isMobileOpen = sidebar.classList.toggle('mobile-open');
        if (overlay) {
            if (isMobileOpen) overlay.classList.add('active');
            else overlay.classList.remove('active');
        }
        updateSidebarToggleIcon(isMobileOpen);
        return;
    }

    // On desktop screens open/close as a fully sliding menu (Linear / Slack style)
    // Remembered for this browser session only: the portal opens with the menu open.
    const isCollapsed = sidebar.classList.toggle('collapsed');
    sessionStorage.setItem('sidebar_collapsed', isCollapsed ? 'true' : 'false');
    document.cookie = "sidebar_collapsed=" + (isCollapsed ? "true" : "false") + "; path=/; SameSite=Lax";
    updateSidebarToggleIcon(!isCollapsed);
}

/**
 * Mobile Drawer Functions
 */
function toggleMobileSidebar() {
    const sidebar = document.getElementById('app-sidebar');
    const overlay = document.getElementById('mobile-sidebar-overlay');
    if (!sidebar) return;

    sidebar.classList.remove('collapsed');
    const isOpen = sidebar.classList.contains('mobile-open');
    if (isOpen) {
        closeMobileSidebar();
    } else {
        sidebar.classList.add('mobile-open');
        if (overlay) overlay.classList.add('active');
        updateSidebarToggleIcon(true);
    }
}

function closeMobileSidebar() {
    const sidebar = document.getElementById('app-sidebar');
    const overlay = document.getElementById('mobile-sidebar-overlay');
    if (sidebar) sidebar.classList.remove('mobile-open');
    if (overlay) overlay.classList.remove('active');
    if (window.innerWidth <= 900) {
        updateSidebarToggleIcon(false);
    } else if (sidebar) {
        updateSidebarToggleIcon(!sidebar.classList.contains('collapsed'));
    }
}

document.addEventListener('DOMContentLoaded', function() {
    const sidebar = document.getElementById('app-sidebar');

    if (sidebar) {
        if (window.innerWidth <= 900) {
            sidebar.classList.remove('collapsed');
            updateSidebarToggleIcon(sidebar.classList.contains('mobile-open'));
            return;
        }
        // Restore saved sidebar state on desktop
        localStorage.removeItem('sidebar_collapsed'); // older versions kept it for a year
        const isCollapsed = sessionStorage.getItem('sidebar_collapsed') === 'true';
        // The page may have been drawn closed from an old year-long cookie: follow the session.
        sidebar.classList.toggle('collapsed', isCollapsed);
        updateSidebarToggleIcon(!isCollapsed);
    }
});
