import test from 'node:test';
import assert from 'node:assert/strict';
import { FLIGHT, MODELS, gridMarks, partsInView, railState } from '../../resources/js/depthField.js';

const MAX = 5200;
const at = (model, share) => FLIGHT.find((part) => part.model === model && part.at === share);

test('every part in the flight plan has a drawing', () => {
    for (const part of FLIGHT) {
        assert.ok(MODELS[part.model].length > 8, part.model);
        assert.ok(MODELS[part.model].every(([a, b]) => a.length === 3 && b.length === 3), part.model);
    }
});

test('a part crosses the middle of the screen where its place in the scroll says', () => {
    const fan = at('fan', 0.42);
    const seen = partsInView(fan.at * MAX, MAX, 1440, 900).find((part) => part.model === 'fan' && Math.abs(part.cx - fan.x * 1440) < 1);

    assert.equal(seen.cy, 450);
});

test('what is near passes faster than the page and what is far slower', () => {
    const position = (model, share, scroll) => partsInView(scroll, MAX, 1440, 900)
        .find((part) => part.model === model && Math.abs(part.cx - at(model, share).x * 1440) < 1).cy;
    const far = at('fan', 0.42);
    const near = at('battery', 0.49);

    const farMoved = position('fan', 0.42, far.at * MAX) - position('fan', 0.42, far.at * MAX + 100);
    const nearMoved = position('battery', 0.49, near.at * MAX) - position('battery', 0.49, near.at * MAX + 100);

    assert.equal(Math.round(farMoved), 40);
    assert.equal(Math.round(nearMoved), 160);
    assert.ok(farMoved < 100 && nearMoved > 100);
});

test('the far parts are listed first, and a near one is larger and fainter', () => {
    const everything = Array.from({ length: 27 }, (_, step) => partsInView(step * 200, MAX, 1440, 900));
    for (const visible of everything) {
        assert.deepEqual(visible.map((part) => part.depth), visible.map((part) => part.depth).sort((a, b) => a - b));
        assert.ok(visible.length <= 8, 'never a crowd on the screen');
    }
    const all = everything.flat();
    assert.ok(all.filter((part) => part.depth > 1).every((part) => part.alpha < 0.25));
    assert.ok(all.filter((part) => part.depth <= 1).every((part) => part.alpha > 0.25));
});

test('a part turns with the scroll and stands still when the scroll does', () => {
    const turn = (scroll) => partsInView(scroll, MAX, 1440, 900).find((part) => part.model === 'ram').yaw;

    assert.equal(turn(100), turn(100));
    assert.notEqual(turn(100), turn(300));
});

test('a phone gets fewer, smaller and fainter parts', () => {
    const wide = Array.from({ length: 27 }, (_, step) => partsInView(step * 200, MAX, 1440, 900)).flat();
    const narrow = Array.from({ length: 27 }, (_, step) => partsInView(step * 200, MAX, 360, 780)).flat();

    assert.ok(narrow.length < wide.length);
    assert.ok(Math.max(...narrow.map((part) => part.alpha)) < Math.max(...wide.map((part) => part.alpha)));
    assert.ok(Math.max(...narrow.map((part) => part.size)) < Math.max(...wide.map((part) => part.size)));
});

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

test('each part in flight is a drawing of at most a hundred and fifty lines, as wide as the others', () => {
    for (const [name, segments] of Object.entries(MODELS)) {
        assert.ok(segments.length <= 150, `${name}: ${segments.length} lines`);
        const across = segments.flatMap(([a, b]) => [a[0], b[0]]);
        const deep = segments.flatMap(([a, b]) => [a[2], b[2]]);
        const span = Math.max(Math.max(...across) - Math.min(...across), Math.max(...deep) - Math.min(...deep));
        // Its size in the flight plan is its width on the screen only if every drawing is as wide.
        assert.ok(Math.abs(span - 2.4) < 0.002, `${name} is ${span} across`);
    }
});
