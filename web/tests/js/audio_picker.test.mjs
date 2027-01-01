import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { loadScripts, fakeElement } from './harness.mjs';

function makeAudioMock() {
    const instances = [];
    class FakeAudio {
        constructor(src) {
            this.src = src;
            this.paused = false;
            this.currentTime = 0;
            this._listeners = {};
            instances.push(this);
        }
        addEventListener(type, fn) {
            (this._listeners[type] ||= []).push(fn);
        }
        play() {
            this.played = true;
            return Promise.resolve();
        }
        pause() {
            this.paused = true;
        }
        emit(type) {
            (this._listeners[type] || []).forEach(fn => fn());
        }
    }
    return { FakeAudio, instances };
}

function makeButton() {
    const icon = { className: 'fas fa-play' };
    const btn = fakeElement({ classes: ['btn', 'btn-secondary'] });
    btn.querySelector = sel => (sel === 'i' ? icon : null);
    return { btn, icon };
}

function setup(elements = {}) {
    const { FakeAudio, instances } = makeAudioMock();
    const toasts = [];
    const ctx = loadScripts(['ui_helper.js'], {
        elements,
        globals: {
            Audio: FakeAudio,
            URL,
            URLSearchParams,
            matchMedia: () => ({ matches: false, addEventListener() {}, addListener() {} }),
            showFooterToast: (msg, kind) => toasts.push({ msg, kind }),
        },
    });
    const UIHelper = vm.runInContext('UIHelper', ctx);
    return { ctx, UIHelper, instances, toasts };
}

test('setAudioPickerValues checks matching checkboxes and unchecks others', () => {
    const cb1 = fakeElement();
    cb1.value = 'custom/hold-1';
    cb1.checked = true;
    cb1.setAttribute('data-audio-file', 'custom/hold-1');

    const cb2 = fakeElement();
    cb2.value = 'custom/hold-2';
    cb2.checked = false;
    cb2.setAttribute('data-audio-file', 'custom/hold-2');

    const list = fakeElement();
    list.tagName = 'DIV';
    list.querySelectorAll = sel => {
        if (sel === 'input[type="checkbox"]') return [cb1, cb2];
        if (sel === 'input[type="checkbox"]:checked') return [cb1, cb2].filter(c => c.checked);
        return [];
    };

    const { UIHelper } = setup({ modal_periodic_announce: list });
    UIHelper.setAudioPickerValues('modal_periodic_announce', ['custom/hold-2']);

    assert.equal(cb1.checked, false);
    assert.equal(cb2.checked, true);
});

test('toggleAudioPickerPreview plays checked checkbox files sequentially and stops on second click', () => {
    const cb1 = fakeElement();
    cb1.value = 'custom/a';
    cb1.checked = true;
    cb1.setAttribute('data-audio-file', 'custom/a');

    const cb2 = fakeElement();
    cb2.value = 'custom/b';
    cb2.checked = true;
    cb2.setAttribute('data-audio-file', 'custom/b');

    const list = fakeElement();
    list.tagName = 'DIV';
    list.querySelectorAll = sel => (sel === 'input[type="checkbox"]:checked' ? [cb1, cb2] : []);

    const { UIHelper, instances } = setup({ modal_periodic_announce: list });
    const { btn, icon } = makeButton();

    UIHelper.toggleAudioPickerPreview('modal_periodic_announce', btn);
    assert.equal(instances.length, 1);
    assert.equal(instances[0].src, '/api/sound_play.php?file=custom%2Fa');
    assert.equal(icon.className, 'fas fa-stop');
    assert.ok(btn.classList.contains('btn-primary'));

    // Finishing the first track advances to the second selected checkbox.
    instances[0].emit('ended');
    assert.equal(instances.length, 2);
    assert.equal(instances[1].src, '/api/sound_play.php?file=custom%2Fb');

    // Second click stops playback and resets button icon/style.
    UIHelper.toggleAudioPickerPreview('modal_periodic_announce', btn);
    assert.equal(instances[1].paused, true);
    assert.equal(icon.className, 'fas fa-play');
    assert.ok(btn.classList.contains('btn-secondary'));
});

test('toggleAudioFilePreview previews a single row item and toggles cleanly', () => {
    const { UIHelper, instances } = setup();
    const { btn, icon } = makeButton();

    UIHelper.toggleAudioFilePreview('custom/welcome', btn);
    assert.equal(instances.length, 1);
    assert.equal(instances[0].src, '/api/sound_play.php?file=custom%2Fwelcome');
    assert.equal(icon.className, 'fas fa-stop');

    UIHelper.toggleAudioFilePreview('custom/welcome', btn);
    assert.equal(instances[0].paused, true);
    assert.equal(icon.className, 'fas fa-play');
});
