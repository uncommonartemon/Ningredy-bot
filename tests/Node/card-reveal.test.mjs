import test from 'node:test';
import assert from 'node:assert/strict';
import { LONGEST_QUEUE, queue, side } from '../../resources/js/cardReveal.js';

test('cards that came into view together go by rows, left to right', () => {
    const row = (top) => [{ top, left: 800 }, { top, left: 40 }, { top, left: 420 }];
    assert.deepEqual(queue([...row(900), ...row(200)]), [5, 3, 4, 2, 0, 1]);
});

test('a hair of difference between two tops does not split a row', () => {
    assert.deepEqual(queue([{ top: 200.4, left: 420 }, { top: 200, left: 800 }, { top: 201.2, left: 40 }]), [1, 2, 0]);
});

test('late cards of a full screen do not wait longer than the queue allows', () => {
    const boxes = Array.from({ length: 24 }, (_, index) => ({ top: Math.floor(index / 4) * 300, left: (index % 4) * 300 }));
    const places = queue(boxes);
    assert.deepEqual(places.slice(0, 5), [0, 1, 2, 3, 4]);
    assert.equal(Math.max(...places), LONGEST_QUEUE);
    assert.equal(places.at(-1), LONGEST_QUEUE);
});

test('one card and no cards are their own queue', () => {
    assert.deepEqual(queue([{ top: 10, left: 10 }]), [0]);
    assert.deepEqual(queue([]), []);
});

test('a card found on the way down rises from below, one found on the way up comes from above', () => {
    assert.equal(side({ top: 640 }), 1);
    assert.equal(side({ top: 0 }), 1);
    assert.equal(side({ top: -320 }), -1);
});
