import test from 'node:test';
import assert from 'node:assert/strict';
import { cartMessage, cartMove, cartPage, MESSAGE_LINES, newer, piecesIn, searchTarget, serial } from '../../resources/js/cart.js';

// The cart with an address of its own (decision of 2026-12-17): what the storefront decides about it in the browser.

test('of two states of a cart the one the server read later wins, and an unread one never does', () => {
    assert.equal(newer({ read_at: 2000 }, { read_at: 1000 }), true);
    assert.equal(newer({ read_at: 1000 }, { read_at: 2000 }), false, 'a page brought back by «Back» must not undo a change made since');
    assert.equal(newer({ read_at: 1000 }, { read_at: 1000 }), false);
    assert.equal(newer({ read_at: 1000 }, null), true);
    assert.equal(newer({ read_at: 1000 }, {}), true);
    assert.equal(newer({ read_at: 0, unread: true }, null), false, 'a page that could not read the cart says nothing about it');
    assert.equal(newer(null, { read_at: 1 }), false);
});

test('changes go one after another, and one that failed does not stop the next', async () => {
    const queue = serial();
    const order = [];
    const slow = queue(() => new Promise((resolve) => setTimeout(() => { order.push('first'); resolve('made'); }, 30)));
    const failing = queue(async () => { order.push('second'); throw new Error('refused'); });
    const quick = queue(async () => { order.push('third'); return 'found'; });

    assert.equal(await slow, 'made');
    await assert.rejects(failing, /refused/);
    assert.equal(await quick, 'found');
    assert.deepEqual(order, ['first', 'second', 'third'], 'the second press waits for the cart the first one makes');
});

const words = {
    greeting: 'Dobrý den, mám zájem o zboží z košíku:',
    pieces: 'ks',
    total: 'Celkem',
    name: (line) => line.title,
    condition: (line) => (line.condition ? { used: 'Použité', new: 'Nové' }[line.condition] : null),
    price: (value, currency) => `${value} ${currency}`,
    andMore: (count) => `a další položky: ${count}`,
};
const line = (index, extra = {}) => ({ title: `Notebook ${index}`, condition: 'used', counted: 1, quantity: 1, price: 1000, currency: 'CZK', ...extra });

test('the message to the shop names what the cart counts, its totals and its address', () => {
    const message = cartMessage({
        url: 'https://shop.example/cart/abcdefghjk',
        lines: [
            line(1, { counted: 2, quantity: 3 }),
            line(2, { condition: null, price: 90, currency: 'EUR' }),
            line(3, { counted: 0, state: 'gone' }),
            // An offer that lost its price is no longer sold (decision of 2026-12-19): the cart counts nothing of it.
            line(4, { counted: 0, state: 'gone', price: null, condition: 'new' }),
        ],
        totals: [{ currency: 'CZK', sum: 2000 }, { currency: 'EUR', sum: 90 }],
    }, words);

    assert.equal(message, [
        'Dobrý den, mám zájem o zboží z košíku:',
        '— Notebook 1, Použité: 2 ks × 1000 CZK',
        '— Notebook 2: 1 ks × 90 EUR',
        'Celkem: 2000 CZK + 90 EUR',
        'https://shop.example/cart/abcdefghjk',
    ].join('\n'));
});

test('a long cart names its first lines and counts the rest', () => {
    const lines = Array.from({ length: MESSAGE_LINES + 3 }, (_, index) => line(index + 1));
    const message = cartMessage({ url: 'https://shop.example/cart/abcdefghjk', lines, totals: [{ currency: 'CZK', sum: 11000 }] }, words).split('\n');

    assert.equal(MESSAGE_LINES, 8);
    assert.equal(message.filter((row) => row.startsWith('— ')).length, 8);
    assert.equal(message[9], 'a další položky: 3');
    assert.equal(message.at(-2), 'Celkem: 11000 CZK');
    assert.equal(message.at(-1), 'https://shop.example/cart/abcdefghjk');
});

test('the page without a cart stands for the browser\'s current one as soon as there is one', () => {
    const [opened, mine] = [{ code: 'opened', read_at: 1 }, { code: 'mine', read_at: 2 }];
    assert.deepEqual(cartPage({ current: { code: null } }), { sheet: null, leadsTo: null, other: false }, 'nothing has been added yet');
    assert.deepEqual(cartPage({ current: { code: 'mine' }, sheets: { mine } }), { sheet: mine, leadsTo: 'mine', other: false }, 'added in the shop, then «Back», or in another tab');
    assert.deepEqual(cartPage({ current: { code: 'mine' } }), { sheet: null, leadsTo: 'mine', other: false }, 'the cart is known, its lines are not yet');
    assert.deepEqual(cartPage({ missing: true, current: { code: 'mine' }, sheets: { mine } }), { sheet: null, leadsTo: null, other: false }, 'the page of a cart that is gone keeps saying so');
    assert.equal(cartPage({ shown: opened, current: { code: 'opened' } }).leadsTo, null, 'a cart opened by its address stays open');
});

test('the page says that the buttons fill another cart by what they fill now, not by what it was opened with', () => {
    const [shown, newerSheet] = [{ code: 'opened', read_at: 1 }, { code: 'opened', read_at: 5 }];
    assert.equal(cartPage({ shown, current: { code: 'opened' } }).other, false);
    assert.equal(cartPage({ shown, current: { code: null } }).other, false, 'after «new cart» nothing is filled yet');
    assert.equal(cartPage({ shown, current: { code: 'another' } }).other, true);
    assert.equal(cartPage({ shown, current: { code: 'another' }, sheets: { opened: newerSheet } }).sheet, newerSheet, 'the newest answer is shown');
});

test('the page of a cart that is gone starts one new cart, and what is added next goes into it', () => {
    assert.deepEqual(searchTarget({ missing: true }), { code: null, start: true }, 'the first thing added makes the cart');
    // The page is still on its way to the new cart, or that way failed: the list is open and a second thing is added.
    assert.deepEqual(searchTarget({ missing: true, goingTo: 'fresh' }), { code: 'fresh', start: false });
    assert.deepEqual(searchTarget({ shown: 'opened', goingTo: 'fresh' }), { code: 'opened', start: false }, 'a cart shown is the one added to');
    assert.deepEqual(searchTarget({}), { code: null, start: false }, 'the empty page adds to the browser\'s current cart, made by the first thing');
});

test('the cart\'s search counts a line as the line itself does', () => {
    assert.deepEqual(piecesIn({ lines: [{ variant_id: 5, quantity: 4, counted: 2 }, { variant_id: 7, quantity: 1, counted: 1 }] }), { 5: 2, 7: 1 });
    assert.deepEqual(piecesIn(null), {});
});

test('an empty cart is no rival of the one opened, and one whose goods are all sold out is', () => {
    const shown = { code: 'opened', read_at: 1 };
    assert.equal(cartPage({ shown, current: { code: 'another', lines: 0, pieces: 0 } }).other, false, 'its last line was removed in another tab');
    assert.equal(cartPage({ shown, current: { code: 'another', lines: 1, pieces: 0 } }).other, true, 'it counts no pieces and still has its line');
    assert.equal(cartPage({ current: { code: 'mine', lines: 0 } }).leadsTo, 'mine', 'the page without a cart goes to the current one, empty or not, as the server does');
});

/** The way to a cart's address with the visits written down instead of made. */
const moving = () => {
    const [visits, finishes] = [[], new Set()];
    const move = cartMove((url, options) => visits.push({ url, ...options }), (listener) => { finishes.add(listener); return () => finishes.delete(listener); });

    return { move, visits, finishes };
};

test('the way to the cart\'s address says that it lasts and that it failed, and can be tried again', () => {
    for (const fail of ['onNetworkError', 'onHttpException']) {
        const { move, visits } = moving();
        assert.equal(move.state.value, 'still');
        move.go('mine');
        move.go('mine');
        assert.deepEqual([move.state.value, visits.map((visit) => visit.url)], ['moving', ['/cart/mine']], 'asked for once while it lasts');

        assert.equal(visits[0][fail]({}), false, 'the page says it itself, with no error page over it');
        visits[0].onFinish({ completed: true });
        assert.deepEqual([move.state.value, move.code.value], ['failed', 'mine']);

        move.go('mine');
        assert.equal(move.state.value, 'moving', 'the failure does not outlive the new try');
        visits[1].onSuccess({});
        visits[1].onFinish({ completed: true });
        assert.equal(move.state.value, 'still');
    }
});

test('a visitor who goes elsewhere meanwhile is told of no failure, unless that visit leaves them where they were', () => {
    const { move, visits, finishes } = moving();
    move.go('mine');
    visits[0].onFinish({ interrupted: true });
    assert.equal(move.state.value, 'moving');
    for (const listener of [...finishes]) listener();
    assert.deepEqual([move.state.value, finishes.size], ['failed', 0]);

    move.go('mine');
    visits[1].onFinish({ interrupted: true });
    move.leave();
    assert.equal(finishes.size, 0, 'the page left listens to nothing');
});

test('only the latest way counts, and a cart that is no longer current takes its failure with it', () => {
    const { move, visits } = moving();
    move.go('first');
    move.go('second');
    visits[0].onFinish({ interrupted: true });
    visits[0].onNetworkError({});
    assert.deepEqual([move.state.value, move.code.value], ['moving', 'second']);
    visits[1].onNetworkError({});
    move.go(null);
    assert.deepEqual([move.state.value, move.code.value], ['still', null]);
});
