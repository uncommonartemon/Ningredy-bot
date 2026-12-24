import test from 'node:test';
import assert from 'node:assert/strict';
import { PACE, STAND, headsFor, nextGuide, paceOf, plateMove, startGuide, walks } from '../../resources/js/boardGuide.js';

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

test('a visitor is answered twice as fast as the guide walks by itself, in the same order', () => {
    const plate = ({ lead, follow, after }) => Math.max(lead, after + follow);
    const guide = startGuide([0, 1, 2]);
    assert.equal(paceOf(nextGuide(guide, tick)), PACE.walk);
    assert.equal(paceOf(nextGuide(guide, { type: 'sign' })), PACE.answer);
    assert.equal(paceOf(nextGuide(guide, { type: 'point', cell: 1 })), PACE.answer);

    assert.ok(plate(PACE.answer) <= 0.21, `the plate is there after ${plate(PACE.answer)} s`);
    assert.ok(PACE.answer.pause + PACE.answer.turn <= 0.21, 'the window has turned with it');
    assert.ok(plate(PACE.walk) >= 2 * plate(PACE.answer));
    for (const { lead, follow, after, act } of Object.values(PACE)) {
        assert.ok(after > 0 && after < lead && after + follow > lead, 'the trailing edges start later and arrive last');
        assert.ok(act >= after, 'the drawing acts once the light is on its way');
    }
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

test('a pointer on its way to the window is told from one that goes elsewhere', () => {
    const window = { left: 0, top: 200, right: 400, bottom: 800 };
    assert.equal(headsFor({ x: 900, y: 500 }, { x: 860, y: 505 }, window), true);
    assert.equal(headsFor({ x: 900, y: 500 }, { x: 940, y: 500 }, window), false);
    assert.equal(headsFor({ x: 900, y: 500 }, { x: 898, y: 540 }, window), false);
    assert.equal(headsFor({ x: 900, y: 500 }, { x: 900, y: 500 }, window), false);
    assert.equal(headsFor({ x: 900, y: 500 }, { x: 860, y: 505 }, null), false);
});

test('the plate goes to a neighbour with its leading edge first and opens on a tile that is no neighbour', () => {
    const board = { width: 300, height: 200 };
    const cell = (column, row) => ({ left: column * 100, right: 200 - column * 100, top: row * 100, bottom: 100 - row * 100 });

    const beside = plateMove(cell(0, 0), cell(1, 0), board);
    assert.deepEqual([beside.start, beside.leading], [cell(0, 0), ['right']]);
    assert.deepEqual(plateMove(cell(1, 0), cell(1, 1), board).leading, ['bottom']);

    // Across the corner, and past a tile that stands between them.
    for (const [from, to] of [[cell(0, 0), cell(1, 1)], [cell(0, 0), cell(2, 0)]]) {
        const { start, leading } = plateMove(from, to, board);
        assert.deepEqual([start.top, start.bottom, start.left, start.right], [to.top, to.bottom, to.left, 300 - to.left]);
        assert.deepEqual(leading, ['right']);
    }
});
