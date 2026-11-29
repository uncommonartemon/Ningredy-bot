import test from 'node:test';
import assert from 'node:assert/strict';
import { nextHeaderState } from '../../resources/js/headerScroll.js';

const walk = (positions, max = 5000) => positions.reduce((state, y) => nextHeaderState(state, y, max), { y: positions[0], travel: 0, hidden: false });

test('at the top the header stands open, further down it is compact', () => {
    assert.equal(walk([0, 10]).compact, false);
    assert.equal(walk([0, 30]).compact, true);
    assert.equal(walk([0, 30]).hidden, false);
});

test('a real move down sends it away, and any real move up brings it back', () => {
    assert.equal(walk([0, 200, 260]).hidden, true);
    assert.equal(walk([0, 200, 260, 250]).hidden, true, 'ten pixels up is a tremble, not a move');
    assert.equal(walk([0, 200, 260, 250, 230]).hidden, false);
});

test('small steps in one direction add up, and a turn starts the count over', () => {
    assert.equal(walk([150, 160, 170, 180, 190]).hidden, false);
    assert.equal(walk([150, 160, 170, 180, 190, 200]).hidden, true);
    // Up twenty, then down again: the way down is counted from the turn.
    const turned = walk([150, 210, 190, 200]);
    assert.equal(turned.travel, 10);
    assert.equal(turned.hidden, true);
});

test('near the top it never leaves, and coming back there shows it', () => {
    assert.equal(walk([0, 60, 119]).hidden, false);
    assert.equal(walk([0, 400, 500, 100]).hidden, false);
});

test('the line along its edge says how far down the page the visitor is', () => {
    assert.equal(walk([0, 2500]).progress, 0.5);
    assert.equal(walk([0, 9000]).progress, 1);
    assert.equal(nextHeaderState({ y: 0, travel: 0, hidden: false }, 0, 0).progress, 0);
});
