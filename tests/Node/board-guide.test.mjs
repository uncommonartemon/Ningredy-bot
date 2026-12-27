import test from 'node:test';
import assert from 'node:assert/strict';
import { PACE, STAND, headsFor, nextGuide, paceOf, passes, startGuide, trailed, walks } from '../../resources/js/boardGuide.js';

const tick = { type: 'tick' };
const walked = (guide, steps) => Array.from({ length: steps }, () => { guide = nextGuide(guide, tick); return guide.on; });

test('one kind is on from the start and the light walks to the end of the board and back', () => {
    const guide = startGuide([0, 1, 3, 2]);
    assert.equal(guide.on, 0);
    assert.deepEqual(walked(guide, 8), [1, 3, 2, 3, 1, 0, 1, 3]);
    assert.ok(STAND >= 2500, 'a kind must stand long enough to be read');
});

test('the first sign of the visitor stops the walk for good and leaves the light where it is', () => {
    const guide = nextGuide(nextGuide(startGuide([0, 1, 2]), tick), { type: 'sign' });
    assert.equal(guide.on, 1);
    assert.deepEqual(walked(guide, 3), [1, 1, 1]);
    assert.equal(walks(guide), false);
    assert.equal(nextGuide(guide, { type: 'sign' }), guide, 'another sign changes nothing');
});

test('the kind the visitor points at is on, the whole catalog too, and stays on', () => {
    let guide = nextGuide(startGuide([0, 1, 2]), { type: 'point', cell: 2 });
    assert.equal(guide.on, 2);
    guide = nextGuide(guide, { type: 'point', cell: 3 });
    assert.deepEqual([guide.on, ...walked(guide, 2)], [3, 3, 3]);
});

test('a visitor is answered at once: the frame in no more than 90 ms, the stage in a tenth of a second', () => {
    const guide = startGuide([0, 1, 2]);
    assert.equal(paceOf(nextGuide(guide, tick)), PACE.walk);
    assert.equal(paceOf(nextGuide(guide, { type: 'sign' })), PACE.answer);
    assert.equal(paceOf(nextGuide(guide, { type: 'point', cell: 1 })), PACE.answer);

    assert.ok(PACE.answer.frame <= 0.09, `the frame is there after ${PACE.answer.frame} s`);
    assert.ok(PACE.answer.pause + PACE.answer.turn <= 0.1, 'the stage shows the new kind');
    assert.ok(PACE.walk.turn <= 0.1 && PACE.walk.frame > PACE.answer.frame, 'the walk is the calmer of the two');
});

test('nobody walks in a hidden tab, on a still page, or where there is nowhere to go', () => {
    const guide = startGuide([0, 1]);
    assert.equal(walks(guide), true);
    assert.equal(walks(guide, { hidden: true }), false);
    assert.equal(walks(guide, { still: true }), false);
    assert.equal(walks(startGuide([0])), false);
    assert.deepEqual([startGuide([]).on, nextGuide(startGuide([]), tick).on], [null, null]);
});

test('a board laid out anew keeps the kind that is on and goes on from it', () => {
    const guide = nextGuide(nextGuide(startGuide([0, 1, 2, 3]), tick), { type: 'path', path: [0, 2, 1, 3] });
    assert.equal(guide.on, 1);
    assert.equal(nextGuide(guide, tick).on, 3);
});

test('a pointer on its way to the stage is told from one that goes elsewhere', () => {
    const stage = { left: 0, top: 200, right: 400, bottom: 800 };
    assert.equal(headsFor({ x: 900, y: 500 }, { x: 860, y: 505 }, stage), true);
    assert.equal(headsFor({ x: 900, y: 500 }, { x: 940, y: 500 }, stage), false);
    assert.equal(headsFor({ x: 900, y: 500 }, { x: 898, y: 540 }, stage), false);
    assert.equal(headsFor({ x: 900, y: 500 }, { x: 900, y: 500 }, stage), false);
    assert.equal(headsFor({ x: 900, y: 500 }, { x: 860, y: 505 }, null), false);
});

test('only a fast pointer passes over the board to the stage: a slow one is looking at the tiles', () => {
    const stage = { left: 0, top: 200, right: 400, bottom: 800 };
    // Moves 16 ms apart, `step` pixels each.
    const way = (step, moves = 6) => Array.from({ length: moves }).reduce((trail, _, index) => trailed(trail, { x: 1200 - index * step, y: 500, time: index * 16 }), []);
    assert.equal(passes(way(6), stage), false, '375 pixels a second');
    assert.equal(passes(way(25), stage), true, 'some 1,500 pixels a second');
    assert.equal(passes(way(-25), stage), false, 'fast, but away from it');
    assert.equal(passes(way(25, 1), stage), false, 'the first place says nothing of a way');
    // Slowing down counts within the trail, and a long pause before the last step makes it a slow one.
    assert.ok(way(25, 40).length <= 5);
    assert.equal(passes(trailed(way(25), { x: 1060, y: 500, time: 900 }), stage), false);
});
