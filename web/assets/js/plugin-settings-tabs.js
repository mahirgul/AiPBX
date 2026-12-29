'use strict';

window.initPluginSettingsTabs = function (root) {
    const scope = (root && typeof root.querySelectorAll === 'function') ? root : document;
    const cards = [];
    if (scope.matches && scope.matches('[data-plugin-settings-tabs]')) {
        cards.push(scope);
    }
    scope.querySelectorAll('[data-plugin-settings-tabs]').forEach((el) => {
        if (!cards.includes(el)) cards.push(el);
    });

    cards.forEach((card) => {
        if (card.dataset && card.dataset.pluginTabsInit === '1') return;

        let bar = card.querySelector(':scope > [data-plugin-tab-bar] .ui-tabs');
        if (!bar) {
            const template = card.querySelector(':scope > template[data-plugin-tab-bar]');
            bar = template?.content?.firstElementChild || null;
            if (!bar) return;
            template.replaceWith(bar);
        }

        const tabs = Array.from(bar.querySelectorAll('.ui-tab'));
        const defaultTab = bar.querySelector('.ui-tab.active') || tabs[0];
        const sections = Array.from(card.querySelectorAll(':scope > section[id]'));
        const panes = tabs.map(tab => sections.find(section => section.id === tab.dataset.tab));
        if (panes.some(pane => !pane)) return;

        if (card.dataset) card.dataset.pluginTabsInit = '1';

        for (const [index, pane] of panes.entries()) {
            const tab = tabs[index];
            tab.id = pane.id + '-tab';
            tab.setAttribute('aria-controls', pane.id);
            pane.dataset.tabPane = pane.id;
            pane.setAttribute('role', 'tabpanel');
            pane.setAttribute('aria-labelledby', tab.id);
            for (const form of pane.querySelectorAll('form')) {
                const target = new URL(form.getAttribute('action') || location.pathname + location.search, location.href);
                if (target.origin === location.origin && target.pathname === location.pathname && !target.hash) {
                    target.hash = pane.id;
                    form.action = target.href;
                }
            }
        }

        bar.addEventListener('tabchange', event => {
            tabs.forEach(tab => { tab.tabIndex = tab.dataset.tab === event.detail ? 0 : -1; });
        });

        function remember(tab) {
            history.replaceState(history.state, '', '#' + tab.dataset.tab);
        }

        function restoreTab() {
            const tab = tabs.find(candidate => '#' + candidate.dataset.tab === location.hash);
            UIHelper.selectTab(tab || defaultTab);
        }

        tabs.forEach((tab, index) => {
            tab.addEventListener('click', () => remember(tab));
            tab.addEventListener('keydown', event => {
                let next;
                switch (event.key) {
                    case 'ArrowRight': next = (index + 1) % tabs.length; break;
                    case 'ArrowLeft': next = (index + tabs.length - 1) % tabs.length; break;
                    case 'Home': next = 0; break;
                    case 'End': next = tabs.length - 1; break;
                    default: return;
                }
                event.preventDefault();
                UIHelper.selectTab(tabs[next]);
                remember(tabs[next]);
                tabs[next].focus();
            });
        });
        restoreTab();
        window.addEventListener('hashchange', restoreTab);
        if (typeof window.registerSpaCleanup === 'function') {
            window.registerSpaCleanup(() => window.removeEventListener('hashchange', restoreTab));
        }
    });
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => window.initPluginSettingsTabs(document));
} else {
    window.initPluginSettingsTabs(document);
}
