import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadScripts, fakeElement } from './harness.mjs';

const WEB_ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

// The header's "Number/name + Enter" box: extensions at once, then the address book
// entries from the transfer box's own search (api/phonebook_search.php).
function setup(contacts, devices = null) {
    const dropdown = fakeElement();
    dropdown.querySelectorAll = () => [];
    const input = fakeElement();
    input.value = '';
    const fetched = [];
    const replies = [];
    const ccAsked = [];
    const ctx = loadScripts(['header_phone_video.js'], {
        elements: { 'header-autocomplete-dropdown': dropdown, 'header-quick-dial-input': input },
        globals: {
            SYSTEM_EXTENSIONS: [
                { extension: '1000', full_name: 'Administrator' },
                { extension: '1002', full_name: 'Giulia Bianchi' },
            ],
            escapeJsAttr: s => String(s).replace(/[^0-9A-Za-z+*#]/g, ''),
            __: k => k,
            UIHelper: { ccGet: action => { ccAsked.push(action); return Promise.resolve(devices ? { success: true, devices } : { success: false }); } },
            fetch(url) {
                fetched.push(url);
                return new Promise(resolve => replies.push(() => resolve({ json: () => ({ success: true, contacts }) })));
            },
        },
    });
    const type = value => { input.value = value; ctx.handleHeaderQuickDialInput(value); };
    const runTimers = () => ctx.__timers.filter(t => !t.cleared && !t.ran).forEach(t => { t.ran = true; t.fn(); });
    const settle = async () => { replies.splice(0).forEach(r => r()); for (let i = 0; i < 5; i++) await Promise.resolve(); };
    return { ctx, dropdown, input, fetched, ccAsked, type, runTimers, settle };
}

const BOOK = [
    { name: 'Mario Rossi', company: '', numbers: [{ label: 'Ufficio', number: '1000' }, { label: 'Cellulare', number: '3330000001' }] },
    { name: 'Giulia Bianchi', company: 'ACME', numbers: [{ label: 'Ufficio', number: '1002' }, { label: 'Cellulare', number: '3330000002' }] },
];

test('address book entries follow the extensions after two characters', async () => {
    const { dropdown, fetched, type, runTimers, settle } = setup([BOOK[0]]);
    type('m');
    assert.equal(fetched.length, 0, 'one character: extensions only');
    type('Ma');
    assert.equal(dropdown.style.display, 'none', 'no extension is called "ma"');
    runTimers();
    assert.deepEqual(fetched, ['/api/phonebook_search.php?q=ma']);
    await settle();
    assert.equal(dropdown.style.display, 'block');
    assert.match(dropdown.innerHTML, /Mario Rossi<\/span><span class="header-autocomplete-sub">Cellulare<\/span>/);
    assert.match(dropdown.innerHTML, /data-ext="3330000001"/);
    assert.match(dropdown.innerHTML, /data-ext="1000"/);
});

test('a number already listed as an extension is not repeated, and the label carries the company', async () => {
    const { dropdown, type, runTimers, settle } = setup([BOOK[1]]);
    type('giu');
    assert.match(dropdown.innerHTML, /Giulia Bianchi<\/span><\/span>/, 'the extension first, without a label');
    runTimers();
    await settle();
    assert.equal((dropdown.innerHTML.match(/data-ext="1002"/g) || []).length, 1);
    assert.match(dropdown.innerHTML, /ACME · Cellulare/);
    assert.ok(dropdown.innerHTML.indexOf('data-ext="1002"') < dropdown.innerHTML.indexOf('data-ext="3330000002"'));
});

test('a reply for text that was changed meanwhile is dropped, and names are escaped', async () => {
    const { dropdown, fetched, type, runTimers, settle } = setup([{ name: '<b>x</b>', company: '', numbers: [{ label: 'Altro', number: '5550123' }] }]);
    type('ex');
    runTimers();
    type('');
    await settle();
    assert.equal(fetched.length, 1);
    assert.equal(dropdown.style.display, 'none');

    type('xx');
    runTimers();
    await settle();
    assert.match(dropdown.innerHTML, /&lt;b&gt;x&lt;\/b&gt;/);
    assert.doesNotMatch(dropdown.innerHTML, /<b>x<\/b>/);
});

test('Escape cancels a pending or in-flight address book search so the dropdown stays closed', async () => {
    const { ctx, dropdown, fetched, type, runTimers, settle } = setup([BOOK[0]]);
    type('Ma');
    ctx.handleHeaderQuickDialKeydown({ key: 'Escape' });
    runTimers();
    assert.equal(fetched.length, 0, 'debounced timer was cancelled on Escape');

    type('Ma');
    runTimers();
    assert.equal(fetched.length, 1);
    ctx.handleHeaderQuickDialKeydown({ key: 'Escape' });
    await settle();
    assert.equal(dropdown.style.display, 'none', 'in-flight reply does not reopen dismissed dropdown');
});

test('with a desk phone or the app, each result offers one icon per available device', async () => {
    const { ctx, dropdown, ccAsked, type, runTimers, settle } = setup([BOOK[0]], { web: true, sip: true, mob: false });
    type('Ma');
    runTimers();
    await settle();
    assert.deepEqual(ccAsked, ['own_devices']);
    const row = dropdown.innerHTML.slice(dropdown.innerHTML.indexOf('data-ext="3330000001"'));
    assert.match(row, /headerPhoneCallFrom\('web', this\.closest\('\.header-autocomplete-item'\)\.dataset\.ext\)/);
    assert.match(row, /headerPhoneCallFrom\('sip', this\.closest\('\.header-autocomplete-item'\)\.dataset\.ext\)/);
    assert.doesNotMatch(dropdown.innerHTML, /headerPhoneCallFrom\('[a-z]+', '/, 'the number never goes into the handler code');
    assert.doesNotMatch(dropdown.innerHTML, /headerPhoneCallFrom\('mob'/, 'no app: no app icon');
    assert.match(dropdown.innerHTML, /fa-phone-alt/);

    const calls = [];
    ctx.headerPhoneMakeCallAMI = (target, device) => calls.push(['ami', target, device]);
    ctx.headerPhoneMakeCall = (video, mode) => calls.push(['web', video, mode]);
    ctx.headerPhoneCallFrom('sip', '333 000 0001');
    ctx.headerPhoneCallFrom('web', '3330000001');
    ctx.headerPhoneCallFrom('mob', '3330000001');
    ctx.headerPhoneCallFrom('evil', '3330000001');
    assert.deepEqual(calls, [['ami', '3330000001', 'sip'], ['web', false, 'webrtc'], ['ami', '3330000001', 'mob']]);
    assert.equal(dropdown.style.display, 'none');
});

test('with only the web phone, results stay as before (no icons)', async () => {
    const { dropdown, type, runTimers, settle } = setup([BOOK[0]], { web: true, sip: false, mob: false });
    type('Ma');
    runTimers();
    await settle();
    assert.doesNotMatch(dropdown.innerHTML, /header-autocomplete-from/);
});

test('form submit dials direct IVR/numeric targets, prevents default, and blurs the mobile input', () => {
    const { ctx, dropdown, input } = setup([]);
    const dialed = [];
    let blurred = 0;
    let prevented = 0;
    input.value = '1010';
    input.blur = () => { blurred++; };
    ctx.headerPhoneMakeCall = withVideo => dialed.push([input.value, !!withVideo]);

    const ret = ctx.handleHeaderQuickDialSubmit({ preventDefault: () => { prevented++; } });
    assert.equal(ret, false);
    assert.equal(prevented, 1);
    assert.equal(blurred, 1);
    assert.equal(dropdown.style.display, 'none');
    assert.deepEqual(dialed, [['1010', false]]);
});

test('form submit resolves selected autocomplete contact when text is non-numeric', () => {
    const { ctx, dropdown, input, type } = setup([]);
    const dialed = [];
    dropdown.querySelectorAll = () => [{ getAttribute: attr => (attr === 'data-ext' ? '1002' : null) }];
    ctx.headerPhoneMakeCall = withVideo => dialed.push([input.value, !!withVideo]);

    type('Giulia');
    ctx.handleHeaderQuickDialSubmit({ preventDefault() {} });
    assert.deepEqual(dialed, [['1002', false]]);
    assert.equal(dropdown.style.display, 'none');
});

test('Enter keydown respects IME composition (isComposing / keyCode 229) and dials when direct', () => {
    const { ctx, input } = setup([]);
    const dialed = [];
    input.value = '1010';
    ctx.headerPhoneMakeCall = withVideo => dialed.push([input.value, !!withVideo]);

    let prevented = 0;
    ctx.handleHeaderQuickDialKeydown({ key: 'Enter', isComposing: true, preventDefault: () => { prevented++; } });
    ctx.handleHeaderQuickDialKeydown({ key: 'Enter', isComposing: false, keyCode: 229, preventDefault: () => { prevented++; } });
    assert.equal(prevented, 2);
    assert.deepEqual(dialed, [], 'IME confirmation Enter must not dial prematurely');

    ctx.handleHeaderQuickDialKeydown({ key: 'Enter', isComposing: false, keyCode: 13, preventDefault: () => { prevented++; } });
    assert.equal(prevented, 3);
    assert.deepEqual(dialed, [['1010', false]]);
});

test('topbar and phone_bar templates wrap quick-dial input in a mobile-submittable form with enterkeyhint="go"', () => {
    for (const rel of ['templates/topbar.php', 'templates/widgets/phone_bar.php']) {
        const html = fs.readFileSync(path.join(WEB_ROOT, rel), 'utf8').replace(/<\?php[\s\S]*?\?>/g, '');
        const formMatch = html.match(/<form\b[^>]*id="header-quick-dial-form"[^>]*>([\s\S]*?)<\/form>/);
        assert.ok(formMatch, `${rel} must wrap quick-dial input in #header-quick-dial-form`);
        assert.match(formMatch[0], /onsubmit="return handleHeaderQuickDialSubmit\(event\)"/, `${rel} form must call handleHeaderQuickDialSubmit`);
        assert.match(formMatch[0], /data-no-spa="true"/, `${rel} form must opt out of SPA form interception`);
        assert.match(formMatch[1], /<input\b[^>]*id="header-quick-dial-input"[^>]*enterkeyhint="go"/, `${rel} quick-dial input must set enterkeyhint="go"`);
        assert.match(formMatch[1], /<button\s+type="submit"/, `${rel} quick-dial form must contain a submit button for mobile keyboard submission`);
    }
});
