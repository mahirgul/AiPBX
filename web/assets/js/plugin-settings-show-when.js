'use strict';

/*
 * Plugin settings: "show_when" fields (PluginSettingsVisibility).
 *
 * The page marks each conditional field with data-setting-key and data-show-when
 * (JSON: controlling field => allowed values) and already hides the ones that do
 * not apply to the saved values. This script re-checks them whenever a value in the
 * form changes. A hidden field keeps its value and is still posted.
 * Values are compared as text; nothing from the schema is turned into HTML or code.
 */
(() => {
    function fieldValue(form, key) {
        let value = '';
        let found = false;
        for (const el of Array.from(form.elements || [])) {
            if (!el || el.name !== key) continue;
            if (el.type === 'checkbox') return el.checked ? '1' : '0';
            if (el.type === 'radio') {
                if (el.checked) return String(el.value).trim();
                found = true;
                continue;
            }
            if (!found) {
                value = String(el.value ?? '').trim();
                found = true;
            }
        }
        return value;
    }

    function parseRule(text) {
        try {
            const rule = JSON.parse(text || '');
            if (!rule || typeof rule !== 'object' || Array.isArray(rule)) return null;
            const out = {};
            for (const [key, values] of Object.entries(rule)) {
                if (!Array.isArray(values)) return null;
                out[key] = values.map(v => String(v));
            }
            return out;
        } catch (e) {
            return null; // a rule that cannot be read never hides a field
        }
    }

    /** Field key => shown, for the form's current values (a hidden controller hides its dependants). */
    function evaluate(form, groups) {
        const rules = new Map();
        for (const group of groups) {
            const key = group.dataset.settingKey;
            const rule = parseRule(group.dataset.showWhen);
            if (key && rule) rules.set(key, rule);
        }
        const shown = new Map();
        const visiting = new Set();
        const visit = key => {
            if (shown.has(key)) return shown.get(key);
            const rule = rules.get(key);
            if (!rule || visiting.has(key)) return true;
            visiting.add(key);
            let ok = true;
            for (const [controller, allowed] of Object.entries(rule)) {
                if (!visit(controller) || !allowed.includes(fieldValue(form, controller))) {
                    ok = false;
                    break;
                }
            }
            visiting.delete(key);
            shown.set(key, ok);
            return ok;
        };
        for (const key of rules.keys()) visit(key);
        return shown;
    }

    function apply(form) {
        const groups = Array.from(form.querySelectorAll('[data-show-when][data-setting-key]'));
        const shown = evaluate(form, groups);
        for (const group of groups) {
            const visible = shown.get(group.dataset.settingKey) !== false;
            group.hidden = !visible;
        }
    }

    function init(root) {
        for (const form of Array.from(root.querySelectorAll('form[data-plugin-settings-form]'))) {
            if (form.dataset.showWhenReady === '1') continue;
            form.dataset.showWhenReady = '1';
            const update = () => apply(form);
            form.addEventListener('change', update);
            form.addEventListener('input', update);
            update();
        }
    }

    window.PluginSettingsShowWhen = { evaluate, fieldValue, parseRule, apply };
    init(document);
})();
