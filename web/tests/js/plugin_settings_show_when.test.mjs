// Plugin settings "show_when": the browser side re-checks the conditional fields when a value changes.
import test from 'node:test';
import assert from 'node:assert/strict';
import { loadScripts } from './harness.mjs';

const ctx = loadScripts(['plugin-settings-show-when.js']);
const api = ctx.PluginSettingsShowWhen;

function group(key, rule) {
    return { dataset: { settingKey: key, showWhen: JSON.stringify(rule) }, hidden: false };
}

function form(values, groups) {
    const elements = Object.entries(values).map(([name, v]) =>
        typeof v === 'boolean' ? { name, type: 'checkbox', checked: v } : { name, type: 'select-one', value: v });
    return {
        elements,
        querySelectorAll: () => groups,
        set(name, v) {
            const el = elements.find(e => e.name === name);
            if (el.type === 'checkbox') el.checked = v; else el.value = v;
        },
    };
}

test('a field is shown only for the values its rule names', () => {
    const groups = [group('glpi_token', { connector: ['glpi'] }), group('zammad_group', { connector: ['zammad'] })];
    const f = form({ connector: 'glpi', glpi_token: 'x', zammad_group: '' }, groups);
    api.apply(f);
    assert.equal(groups[0].hidden, false);
    assert.equal(groups[1].hidden, true);
    f.set('connector', 'zammad');
    api.apply(f);
    assert.equal(groups[0].hidden, true);
    assert.equal(groups[1].hidden, false);
});

test('checkboxes compare as "1" / "0" and several keys must all match', () => {
    const groups = [group('project', { connector: ['redmine'], enabled: ['1'] })];
    const f = form({ connector: 'redmine', enabled: false }, groups);
    api.apply(f);
    assert.equal(groups[0].hidden, true);
    f.set('enabled', true);
    api.apply(f);
    assert.equal(groups[0].hidden, false);
});

test('a hidden controller hides the fields that depend on it', () => {
    const groups = [group('mode', { connector: ['custom'] }), group('template', { mode: ['json'] })];
    const f = form({ connector: 'glpi', mode: 'json' }, groups);
    api.apply(f);
    assert.equal(groups[0].hidden, true);
    assert.equal(groups[1].hidden, true, 'mode is json but hidden itself');
    f.set('connector', 'custom');
    api.apply(f);
    assert.equal(groups[1].hidden, false);
});

test('a rule that cannot be read never hides a field', () => {
    const broken = { dataset: { settingKey: 'x', showWhen: '{not json' }, hidden: false };
    const list = { dataset: { settingKey: 'y', showWhen: '["a"]' }, hidden: false };
    const f = form({ connector: 'glpi' }, [broken, list]);
    api.apply(f);
    assert.equal(broken.hidden, false);
    assert.equal(list.hidden, false);
    assert.equal(api.parseRule('{"a":"b"}'), null, 'values must be lists, as the server writes them');
});

test('field names are matched exactly, never used as selectors', () => {
    const groups = [group('t', { 'a"],[x': ['1'] })];
    const f = form({ 'a"],[x': '1' }, groups);
    api.apply(f);
    assert.equal(groups[0].hidden, false);
});
