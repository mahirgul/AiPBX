import test from 'node:test';
import assert from 'node:assert/strict';
import { loadScripts, fakeElement } from './harness.mjs';

const ORDER = ['waiting', 'queues', 'favs', 'chats'];

function setup(stored) {
    const grid = fakeElement();
    const cards = ORDER.map(id => {
        const el = fakeElement({ classes: ['cc-agent-card'], dataset: { cardId: id } });
        grid.children.push(el);
        return el;
    });
    const ctx = loadScripts(['card_grid_layout.js'], {
        elements: { grid },
        storage: stored === undefined ? {} : { 'test.layout': typeof stored === 'string' ? stored : JSON.stringify(stored) },
    });
    const layout = ctx.CardGridLayout.create({
        storageKey: 'test.layout', gridId: 'grid', modalId: 'm', colsWrapId: 'c', listId: 'l',
        defaultOrder: ORDER, defaultSpans: { waiting: 2 }, defaultCols: 2,
    });
    return { grid, cards, layout, ctx };
}

const order = grid => grid.children.map(el => el.dataset.cardId);

test('defaults: 2 columns, default order, default span clamped to columns', () => {
    const { grid, cards, layout } = setup();
    layout.apply();
    assert.ok(grid.classList.contains('cc-cols-2'));
    assert.deepEqual(order(grid), ORDER);
    assert.ok(cards[0].classList.contains('cc-card-span-2'));
    assert.ok(cards[1].classList.contains('cc-card-span-1'));
});

test('stored layout: order, hidden cards and spans are applied; span never exceeds columns', () => {
    const { grid, cards, layout } = setup({ cols: 3, order: ['chats', 'favs'], hidden: ['queues'], spans: { favs: 4 } });
    layout.apply();
    assert.ok(grid.classList.contains('cc-cols-3'));
    assert.deepEqual(order(grid), ['chats', 'favs', 'waiting', 'queues']); // missing ids are appended
    assert.ok(cards[1].classList.contains('cc-card-hidden'));
    assert.ok(cards[2].classList.contains('cc-card-span-3')); // 4 clamped to 3 columns
});

test('tampered storage is sanitized: unknown ids, duplicates, bad cols and spans are dropped', () => {
    const { grid, cards, layout } = setup({
        cols: 9, order: ['favs', 'favs', '<img onerror=x>', 'waiting'], hidden: ['nope', 'chats'], spans: { queues: 7, favs: '3' },
    });
    layout.apply();
    assert.ok(grid.classList.contains('cc-cols-2')); // 9 -> default 2
    assert.deepEqual(order(grid), ['favs', 'waiting', 'queues', 'chats']);
    assert.ok(cards[3].classList.contains('cc-card-hidden'));
    assert.ok(cards[1].classList.contains('cc-card-span-1')); // 7 rejected
    assert.ok(cards[2].classList.contains('cc-card-span-2')); // '3' accepted, clamped to 2 cols
});

test('corrupt JSON in storage falls back to the defaults', () => {
    const { grid, layout } = setup('{not json');
    layout.apply();
    assert.ok(grid.classList.contains('cc-cols-2'));
    assert.deepEqual(order(grid), ORDER);
    assert.equal(grid.classList.contains('cc-show-titles'), true);
});

test('showTitles toggle defaults to true and hides titles when explicitly disabled', () => {
    const { grid, layout } = setup({ cols: 4, showTitles: false });
    layout.apply();
    assert.equal(grid.classList.contains('cc-show-titles'), false);
});
