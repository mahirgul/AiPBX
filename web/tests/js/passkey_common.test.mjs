import test from 'node:test';
import assert from 'node:assert/strict';
import { loadScripts, fakeElement } from './harness.mjs';

function makeBtoaAtobGlobals() {
    return {
        Uint8Array,
        ArrayBuffer,
        atob: b64 => Buffer.from(b64, 'base64').toString('binary'),
        btoa: bin => Buffer.from(bin, 'binary').toString('base64'),
    };
}

test('passkey_common encodes/decodes base64url, BINARY envelopes, IPv4 RP IDs, and POST payloads', async () => {
    const calls = [];
    const ctx = loadScripts(['passkey_common.js', 'passkey_common.js'], {
        globals: {
            ...makeBtoaAtobGlobals(),
            fetch: async (url, opts) => {
                calls.push({ url, opts });
                return { json: async () => ({ success: true }) };
            },
        },
    });

    const pk = ctx.PasskeyCommon;
    const sample = Uint8Array.from([0, 251, 255, 16, 42]);
    const b64url = Buffer.from(sample).toString('base64url');
    assert.deepEqual(Array.from(pk.base64urlToUint8Array(b64url)), Array.from(sample));

    const wrapped = '=?BINARY?B?' + Buffer.from(sample).toString('base64') + '?=';
    assert.deepEqual(Array.from(pk.base64urlToUint8Array(wrapped)), Array.from(sample));
    assert.equal(pk.arrayBufferToBase64(sample), Buffer.from(sample).toString('base64'));

    assert.equal(pk.isIpv4Host('192.168.1.10'), true);
    assert.equal(pk.isIpv4Host('pbx.example.com'), false);
    assert.equal(pk.isIpv4Host(undefined), false);

    const res1 = await pk.postJson({ action: 'auth-verify' });
    assert.equal(res1.success, true);
    assert.equal(calls[0].url, '/api/passkey.php');
    assert.equal(calls[0].opts.headers['X-CSRF-Token'], undefined);

    await pk.postJson({ action: 'register-options' }, 'tok-123');
    assert.equal(calls[1].opts.headers['X-CSRF-Token'], 'tok-123');
});

test('queues.js openCreateQueueModal and openEditQueueModal populate shared modal elements', () => {
    const ids = [
        'queueModalTitle', 'modal_queue_id', 'modal_queue_name', 'modal_queue_title',
        'modal_internal_number', 'modal_strategy', 'modal_timeout', 'modal_retry',
        'modal_wrapuptime', 'modal_musicclass', 'modal_maxlen', 'modal_language',
        'modal_announce_frequency', 'modal_announce_holdtime', 'modal_announce_position',
        'modal_periodic_frequency', 'modal_join_announce', 'modal_agent_announce',
        'modal_joinempty', 'modal_leavewhenempty', 'modal_ringinuse',
        'modal_supervisor_extension', 'modal_max_wait_seconds', 'modal_default_priority',
        'modal_fallback_action', 'modal_fallback_target', 'modal_fallback_random',
        'modal_record_mode', 'modal_pre_queue_ai_app_id', 'modal_is_active',
        'modal_callback_enabled', 'modal_callback_auto_enabled', 'modal_callback_announce',
        'modal_fallback_target_group', 'modal_fallback_announcements_group',
    ];
    const elements = Object.fromEntries(ids.map(id => [id, fakeElement()]));
    const opened = [];
    const ctx = loadScripts(['queues.js'], {
        elements,
        globals: {
            UIHelper: {
                openOverlayModal: id => opened.push(id),
                closeOverlayModal() {},
            },
            document: {
                getElementById: id => elements[id] || null,
                querySelector: () => null,
                querySelectorAll: () => [],
            },
        },
    });

    ctx.openCreateQueueModal();
    assert.equal(elements.modal_strategy.value, 'rrmemory');
    assert.equal(elements.modal_queue_name.readOnly, false);
    assert.equal(elements.modal_is_active.checked, true);

    ctx.openEditQueueModal({
        id: 7,
        queue_name: 'sales',
        title: 'Sales Queue',
        internal_number: '8001',
        strategy: 'leastrecent',
        timeout: 20,
        is_active: 0,
        callback_enabled: 1,
        fallback_action: 'closed_msg',
    });
    assert.equal(elements.modal_queue_id.value, 7);
    assert.equal(elements.modal_queue_name.value, 'sales');
    assert.equal(elements.modal_queue_name.readOnly, true);
    assert.equal(elements.modal_strategy.value, 'leastrecent');
    assert.equal(elements.modal_is_active.checked, false);
    assert.equal(elements.modal_callback_enabled.checked, true);
    assert.equal(elements.modal_fallback_action.value, 'announcement');
    assert.deepEqual(opened, ['queueModal', 'queueModal']);
});
