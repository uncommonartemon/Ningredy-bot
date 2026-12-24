import assert from 'node:assert/strict';
import test from 'node:test';
import { after, chosen, moves, OPENING, pace, reach, STAGES, SWING, swing } from '../../resources/buyout/pace.js';
import { glance, GLANCES, pointsOf, SCENES } from '../../resources/buyout/scenes.js';

const steps = Array.from({ length: 101 }, (_, i) => i / 100);

test('the pen of the opening starts and ends slowly, keeps one speed between and never turns back', () => {
    assert.ok(OPENING >= 2200 && OPENING <= 2800);
    assert.equal(pace(0), 0);
    assert.ok(Math.abs(pace(1) - 1) < 1e-9);
    assert.equal(pace(-1), 0);
    assert.equal(pace(2), pace(1));
    const speeds = steps.slice(1).map((t, i) => pace(t) - pace(steps[i]));
    assert.ok(speeds.every((speed) => speed > 0));
    const steady = speeds.slice(25, 67);
    assert.ok(Math.max(...steady) - Math.min(...steady) < 1e-9);
    assert.ok(speeds[0] < steady[0] / 10 && speeds[99] < steady[0] / 10);
    assert.ok(Math.max(...speeds) < steady[0] + 1e-9);
});

test('the tag swings twice, less each time, and comes to rest', () => {
    assert.equal(swing(0), 0);
    assert.equal(swing(SWING), 0);
    assert.equal(swing(SWING * 5), 0);
    const angles = steps.slice(1, 100).map((t) => swing(t * SWING));
    const turns = angles.filter((angle, i) => i && Math.sign(Math.round(angle * 1e6)) * Math.sign(Math.round(angles[i - 1] * 1e6)) < 0).length;
    assert.ok(turns <= 3);
    const top = (from, to) => Math.max(...steps.filter((t) => t >= from && t <= to).map((t) => Math.abs(swing(t * SWING))));
    assert.ok(top(0, .25) > 5 && top(0, .25) < 15);
    assert.ok(top(.25, .5) < top(0, .25) && top(.5, .75) < top(.25, .5) && top(.75, 1) < 1);
});

test('the kinds are taken from the attribute in its order, unknown and repeated ones are passed over', () => {
    assert.deepEqual(chosen('phone notebook', GLANCES), ['phone', 'notebook']);
    assert.deepEqual(chosen(' monitor, bicycle\n monitor toString tablet ', GLANCES), ['monitor', 'tablet']);
    assert.deepEqual(chosen('', GLANCES), []);
    assert.deepEqual(chosen(undefined, GLANCES), []);
});

test('each outline is drawn, held, wiped and followed by the next; a single one is drawn once and stays', () => {
    let at = { kind: 0, stage: 0 };
    const seen = [];
    for (let i = 0; i < 9; i++) {
        seen.push(`${at.kind} ${STAGES[at.stage][0]}`);
        at = after(at, 2);
    }
    assert.deepEqual(seen, ['0 draw', '0 hold', '0 wipe', '0 rest', '1 draw', '1 hold', '1 wipe', '1 rest', '0 draw']);
    assert.equal(after({ kind: 0, stage: 0 }, 1), null);
    assert.deepEqual(STAGES.map((_, stage) => moves(stage)), [true, false, true, false]);
    assert.ok(STAGES[0][1] < 1000 && STAGES[1][1] > 2 * STAGES[0][1]);
});

test('an outline is empty before it is drawn, whole while it is held and gone after the wipe', () => {
    const near = (stage, ms, expected) => reach(stage, ms).forEach((part, i) => assert.ok(Math.abs(part - expected[i]) < 1e-9));
    near(0, 0, [0, 0]);
    near(0, STAGES[0][1], [0, 1]);
    near(1, 0, [0, 1]);
    near(2, 0, [0, 1]);
    near(2, STAGES[2][1], [1, 1]);
    near(3, 0, [1, 1]);
});

test('every thing on the shelf has its outline, and it stays inside the lit field', () => {
    assert.deepEqual(Object.keys(GLANCES), ['notebook', 'phone', 'tablet', 'computer', 'monitor', 'component']);
    for (const kind of Object.keys(GLANCES)) {
        assert.ok(SCENES[kind], kind);
        for (const [x, y] of glance(kind, [115, 47, 452, 270], 1).flat()) {
            assert.ok(x > 125 && x < 442 && y > 57 && y < 260, `${kind} ${x},${y}`);
        }
    }
    assert.ok(GLANCES[SCENES.laptop.glance]);
    assert.ok(pointsOf(SCENES.laptop).marks[SCENES.laptop.swing.fill]);
});
