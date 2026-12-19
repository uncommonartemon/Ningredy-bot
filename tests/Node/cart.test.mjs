import test from 'node:test';
import assert from 'node:assert/strict';
import { cartMessage, MESSAGE_LINES, newer, serial } from '../../resources/js/cart.js';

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
    unpriced: (count) => `Bez uvedené ceny: ${count} ks`,
};
const line = (index, extra = {}) => ({ title: `Notebook ${index}`, condition: 'used', counted: 1, quantity: 1, price: 1000, currency: 'CZK', ...extra });

test('the message to the shop names what the cart counts, its totals and its address', () => {
    const message = cartMessage({
        url: 'https://shop.example/cart/abcdefghjk',
        lines: [
            line(1, { counted: 2, quantity: 3 }),
            line(2, { condition: null, price: 90, currency: 'EUR' }),
            line(3, { counted: 0, state: 'gone' }),
            line(4, { price: null, condition: 'new' }),
        ],
        totals: [{ currency: 'CZK', sum: 2000 }, { currency: 'EUR', sum: 90 }],
        unpriced: 1,
    }, words);

    assert.equal(message, [
        'Dobrý den, mám zájem o zboží z košíku:',
        '— Notebook 1, Použité: 2 ks × 1000 CZK',
        '— Notebook 2: 1 ks × 90 EUR',
        '— Notebook 4, Nové: 1 ks',
        'Celkem: 2000 CZK + 90 EUR',
        'Bez uvedené ceny: 1 ks',
        'https://shop.example/cart/abcdefghjk',
    ].join('\n'));
});

test('a long cart names its first lines and counts the rest', () => {
    const lines = Array.from({ length: MESSAGE_LINES + 3 }, (_, index) => line(index + 1));
    const message = cartMessage({ url: 'https://shop.example/cart/abcdefghjk', lines, totals: [{ currency: 'CZK', sum: 11000 }], unpriced: 0 }, words).split('\n');

    assert.equal(MESSAGE_LINES, 8);
    assert.equal(message.filter((row) => row.startsWith('— ')).length, 8);
    assert.equal(message[9], 'a další položky: 3');
    assert.equal(message.at(-2), 'Celkem: 11000 CZK');
    assert.ok(!message.some((row) => row.startsWith('Bez uvedené ceny')), 'nothing is said of prices that are all there');
});
