import test from 'node:test';
import assert from 'node:assert/strict';
import { gridMarks, railState } from '../../resources/js/depthField.js';

const MAX = 5200;

test('the marks cover the screen and drift up slower than the page, without end', () => {
    const still = gridMarks(0, 1440, 900);
    const moved = gridMarks(100, 1440, 900);
    const oneGapOn = gridMarks(still.gap / 0.14, 1440, 900);

    assert.ok(Math.min(...still.marks.map(([x]) => x)) <= 0 && Math.max(...still.marks.map(([x]) => x)) >= 1440);
    assert.ok(Math.max(...still.marks.map(([, y]) => y)) >= 900);
    assert.equal(Math.round(still.marks[0][1] - moved.marks[0][1]), 14);
    // After a whole gap the lattice looks the same as at the start.
    assert.ok(Math.abs(oneGapOn.marks[0][1] - still.marks[0][1]) < 0.001 || Math.abs(Math.abs(oneGapOn.marks[0][1] - still.marks[0][1]) - still.gap) < 0.001);
});

test('the rail has a tick where each section begins and knows the section the reader is in', () => {
    const tops = [78, 900, 1900, 3400, 4200, 5000, 5600];
    const state = (scroll) => railState(tops, MAX, scroll);

    assert.deepEqual(state(0).ticks.map((tick) => Number(tick.toFixed(3))), [0.015, 0.173, 0.365, 0.654, 0.808, 0.962, 1]);
    assert.equal(state(0).index, 0);
    assert.equal(state(890).index, 0);
    // A section counts as reached a couple of pixels early: a scroll rarely stops on the exact pixel.
    assert.equal(state(899).index, 1);
    assert.equal(state(900).index, 1);
    assert.equal(state(3390).index, 2);
    assert.equal(state(MAX).index, 6);
    assert.deepEqual(railState([], 0, 0), { ticks: [], index: 0 });
});
