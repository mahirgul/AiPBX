// The icon buttons' tooltips (data-tip) must show on mouse hover even where the browser
// reports (hover: none) for a real mouse (remote desktop, virtual machines), and must not
// show for the mouseover a tap fires right after its touch events.
import test from 'node:test';
import assert from 'node:assert/strict';
import { loadScripts, fakeElement } from './harness.mjs';

function setup() {
    const listeners = {};
    const body = fakeElement();
    let now = 1_000_000;
    const ctx = loadScripts(['ui_helper.js'], {
        globals: {
            CSS: { escape: s => s },
            URL, URLSearchParams,
            location: { protocol: 'https:', host: 'pbx.example', origin: 'https://pbx.example', href: 'https://pbx.example/phones', pathname: '/phones' },
            history: { replaceState() {} },
            matchMedia: q => ({ matches: q === '(hover: none)', addEventListener() {}, addListener() {} }),
            innerHeight: 900,
            Date: { now: () => now },
            document: {
                readyState: 'loading',
                hidden: false,
                body,
                getElementById: () => null,
                querySelector: () => null,
                querySelectorAll: () => [],
                addEventListener(type, fn) { (listeners[type] ||= []).push(fn); },
                createElement: () => {
                    const el = fakeElement();
                    el.isConnected = true;
                    el.getBoundingClientRect = () => ({ top: 0, bottom: 20, left: 0, width: 80, height: 20 });
                    return el;
                },
            },
        },
    });
    const button = fakeElement();
    button.setAttribute('data-tip', 'New URL');
    button.hasAttribute = k => k in button.attrs;
    button.closest = sel => (sel.includes('[data-tip]') ? button : null);
    button.getBoundingClientRect = () => ({ top: 300, bottom: 330, left: 500, right: 530, width: 30, height: 30 });
    const fire = (type, ev) => (listeners[type] || []).forEach(fn => fn({ target: button, relatedTarget: null, ...ev }));
    return { ctx, body, button, fire, advance: ms => { now += ms; } };
}

test('a mouse hover shows the tooltip even when the browser reports (hover: none)', () => {
    const { body, fire } = setup();
    fire('mouseover', {});
    const tip = body.children.find(c => c.id === 'aipbx-tooltip');
    assert.ok(tip, 'tooltip element created');
    assert.equal(tip.textContent, 'New URL');
    assert.ok(tip.classList.contains('is-visible'));
});

test('the mouseover that follows a tap does not open it; a later hover does', () => {
    const { body, fire, advance } = setup();
    fire('touchstart', {});
    fire('mouseover', {});
    assert.equal(body.children.find(c => c.id === 'aipbx-tooltip'), undefined);
    advance(1000);
    fire('mouseover', {});
    assert.ok(body.children.find(c => c.id === 'aipbx-tooltip')?.classList.contains('is-visible'));
});
