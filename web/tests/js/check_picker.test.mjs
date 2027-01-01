import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const UI_HELPER_JS = fs.readFileSync(path.resolve(HERE, '../../assets/js/ui_helper.js'), 'utf8');

function buildPickerDom() {
    const docListeners = [];
    const makeCheckbox = (val, checked = false) => ({
        tagName: 'INPUT',
        type: 'checkbox',
        value: val,
        checked,
        disabled: false,
        dispatched: [],
        matches: (sel) => sel === '[data-check-picker] input[type="checkbox"]',
        dispatchEvent(ev) { this.dispatched.push(ev.type); },
    });

    const items = [
        { val: 'admin', search: 'administrator admin', checked: true },
        { val: 'cc_manager', search: 'call center manager cc_manager', checked: false },
        { val: 'user', search: 'standard user user', checked: false },
    ].map(spec => {
        const cb = makeCheckbox(spec.val, spec.checked);
        const item = {
            hidden: false,
            dataset: { checkSearch: spec.search },
            textContent: spec.search,
            cb,
            querySelector: (s) => (s === 'input[type="checkbox"]' ? cb : null),
        };
        return item;
    });

    const searchInput = {
        value: '',
        closest: (s) => (s === '[data-check-picker-search]' ? searchInput : (s === '[data-check-picker]' ? picker : null)),
    };
    const countEl = { textContent: '1 / 3' };
    const allBtn = {
        hasAttribute: (a) => a === 'data-check-picker-all',
        closest: (s) => (s === '[data-check-picker-all], [data-check-picker-none]' ? allBtn : (s === '[data-check-picker]' ? picker : null)),
    };
    const noneBtn = {
        hasAttribute: () => false,
        closest: (s) => (s === '[data-check-picker-all], [data-check-picker-none]' ? noneBtn : (s === '[data-check-picker]' ? picker : null)),
    };
    const form = { dataset: {}, classList: { contains: () => false } };
    const picker = {
        tagName: 'DIV',
        closest: (s) => (s === '.content-area form' ? form : (s === '[data-check-picker]' ? picker : null)),
        querySelector(sel) {
            if (sel === '[data-check-picker-count]') return countEl;
            if (sel === '[data-check-picker-search]') return searchInput;
            if (sel === 'input[type="checkbox"]') return items[0].cb;
            return null;
        },
        querySelectorAll(sel) {
            if (sel === 'input[type="checkbox"]') return items.map(i => i.cb);
            if (sel === '.ui-check-picker-item') return items;
            return [];
        },
    };
    items.forEach(i => { i.cb.closest = (s) => (s === '[data-check-picker]' ? picker : null); });

    const ctx = {
        console,
        Array, Set, Map, Object, String, Number, Boolean, URL,
        Event: class { constructor(type) { this.type = type; } },
        location: { pathname: '/plugins/operator-panel', href: 'https://pbx.test/plugins/operator-panel' },
        history: { replaceState() {} },
        document: {
            readyState: 'complete',
            body: { appendChild() {}, querySelectorAll: () => [] },
            getElementById: (id) => (id === 'test_picker' ? picker : null),
            querySelectorAll: () => [],
            querySelector: () => null,
            createElement: () => ({ style: {}, classList: { add() {}, remove() {} }, setAttribute() {}, appendChild() {} }),
            addEventListener(type, fn) { docListeners.push({ type, fn }); },
        },
        addEventListener() {},
        setTimeout: () => 1,
        clearTimeout() {},
    };
    ctx.window = ctx;
    vm.createContext(ctx);
    vm.runInContext(UI_HELPER_JS, ctx, { filename: 'ui_helper.js' });
    const UIHelper = vm.runInContext('UIHelper', ctx);
    ctx.UIHelper = UIHelper;

    const fire = (type, target) => {
        docListeners.filter(l => l.type === type).forEach(l => l.fn({ target, isTrusted: true }));
    };

    return { UIHelper, picker, items, searchInput, countEl, allBtn, noneBtn, form, fire };
}

test('UIHelper.setCheckPickerValues supports CSV, disabledValues, clears search and updates counter', () => {
    const { UIHelper, items, searchInput, countEl } = buildPickerDom();
    searchInput.value = 'admin';
    items[1].hidden = true;

    UIHelper.setCheckPickerValues('test_picker', 'admin,cc_manager,user', { disabledValues: ['admin'] });
    assert.equal(searchInput.value, '');
    assert.equal(items[1].hidden, false);
    assert.equal(items[0].cb.disabled, true);
    assert.equal(items[0].cb.checked, false, 'disabled item must not be checked');
    assert.equal(items[1].cb.checked, true);
    assert.equal(items[2].cb.checked, true);
    assert.equal(countEl.textContent, '2 / 3');
});

test('uiCheckPicker delegated filter, select-all and clear operate only on visible non-disabled items', () => {
    const { items, searchInput, countEl, allBtn, noneBtn, fire } = buildPickerDom();
    items[0].cb.checked = false;
    items[2].cb.disabled = true;

    // Filter to "manager"
    searchInput.value = 'manager';
    fire('input', searchInput);
    assert.equal(items[0].hidden, true);
    assert.equal(items[1].hidden, false);
    assert.equal(items[2].hidden, true);

    // Select all visible -> checks only cc_manager
    fire('click', allBtn);
    assert.equal(items[0].cb.checked, false);
    assert.equal(items[1].cb.checked, true);
    assert.equal(items[2].cb.checked, false);
    assert.equal(countEl.textContent, '1 / 3');

    // Clear filter and clear all -> unchecks cc_manager
    searchInput.value = '';
    fire('input', searchInput);
    assert.equal(items[0].hidden, false);
    fire('click', noneBtn);
    assert.equal(items[1].cb.checked, false);
    assert.equal(countEl.textContent, '0 / 3');
});
