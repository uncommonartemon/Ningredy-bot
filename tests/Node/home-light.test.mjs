import test from 'node:test';
import assert from 'node:assert/strict';
import { LIGHT, LIT_BY, cardsOnScreen } from '../../resources/js/homeLight.js';

test('what is read is fully lit while it still stands in the lower part of the window', () => {
    assert.ok(LIT_BY >= 0.7, 'a block lit higher up is met dim by the eye');
    assert.ok(LIT_BY < 1, 'a block lit at once has no entrance');
    assert.deepEqual(LIGHT, { start: 'top 100%', end: 'top 78%' });
});

test('only the cards on the screen come up in turn: the ones beyond its edge are lit already', () => {
    const cards = [460, 880, 1300, 1720, 2140].map((offsetLeft) => ({ offsetLeft }));
    assert.deepEqual(cardsOnScreen(cards, 1440), cards.slice(0, 3));
    assert.deepEqual(cardsOnScreen(cards, 390), []);
    assert.deepEqual(cardsOnScreen([], 1440), []);
});
