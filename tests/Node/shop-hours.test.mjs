import test from 'node:test';
import assert from 'node:assert/strict';
import { contactHref, hoursLines } from '../../resources/js/shopHours.js';

const week = [1, 2, 3, 4, 5].map((day) => ({ day, from: '10:00', to: '18:00' }));

test('neighbouring days with the same hours are one line, in the visitor\'s language', () => {
    const lines = hoursLines([...week, { day: 6, from: '09:30', to: '13:00' }], 'cs-CZ');

    assert.deepEqual(lines, [{ days: 'Po–Pá', time: '10:00–18:00' }, { days: 'So', time: '09:30–13:00' }]);
    assert.equal(hoursLines(week, 'uk-UA')[0].days, 'Пн–Пт');
});

test('a closed day breaks the run and days come in the order of the week', () => {
    const lines = hoursLines([{ day: 5, from: '10:00', to: '18:00' }, { day: 1, from: '10:00', to: '18:00' }, { day: 2, from: '10:00', to: '18:00' }], 'en-GB');

    assert.deepEqual(lines.map((line) => line.days), ['Mon–Tue', 'Fri']);
});

test('the same days with other hours are another line, and no hours give no lines', () => {
    assert.equal(hoursLines([{ day: 1, from: '10:00', to: '18:00' }, { day: 2, from: '10:00', to: '16:00' }], 'en-GB').length, 2);
    assert.deepEqual(hoursLines([], 'cs-CZ'), []);
});

test('a product page names the product where the way of writing carries a message', () => {
    const message = 'Dobrý den, mám zájem o ThinkPad E14 (SKU-1) — https://shop.example/products/e14';

    assert.equal(contactHref({ kind: 'telegram', href: 'https://t.me/shop' }, message, 'ThinkPad E14'), `https://t.me/shop?text=${encodeURIComponent(message)}`);
    assert.equal(contactHref({ kind: 'whatsapp', href: 'https://wa.me/420777123456' }, message, 'x'), `https://wa.me/420777123456?text=${encodeURIComponent(message)}`);
    assert.equal(contactHref({ kind: 'email', href: 'mailto:shop@example.cz' }, 'm', 'ThinkPad E14'), 'mailto:shop@example.cz?subject=ThinkPad%20E14&body=m');
    assert.equal(contactHref({ kind: 'phone', href: 'tel:+420777123456' }, message, 'x'), 'tel:+420777123456');
});
