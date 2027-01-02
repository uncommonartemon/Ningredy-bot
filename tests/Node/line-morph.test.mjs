import test from 'node:test';
import assert from 'node:assert/strict';
import { FIELD, draft, figureOf, sheetFor } from '../../resources/js/lineFigures.js';
import { between, matchLines, penOrder } from '../../resources/js/lineMorph.js';
import { planOf, sceneAt, showActs, stateAt } from '../../resources/js/lineShow.js';
import { PARTS } from '../../resources/js/modelLines.js';

const room = { left: 76, top: 90, width: 1288, height: 760 };
const page = (wide, kind = 'ram') => ({
    wide, header: 78, width: wide ? 1440 : 360, height: 900, max: 7500, stage: { top: 1954, bottom: 2854 },
    ways: [kind, 'new', 'used'].map((key, index) => ({ key, top: 2854 + index * 900, last: 2854 + index * 900, bottom: 3754 + index * 900, words: 3340 + index * 900, read: 3560 + index * 900 })), brands: { top: 5608, bottom: 6323 },
    foot: { top: 6323, bottom: 7403 }, outro: { top: 7403, bottom: 8231 }, rooms: { rest: room, stage: room, over: room, aside: room },
});
const acts = { wide: showActs(page(true)), narrow: showActs(page(false)) };
const waysOf = (size, shown) => shown.slice(1).map((to, index) => ({ size, plain: size === 'narrow', from: shown[index], to, name: `${size}: ${shown[index].figure} into ${to.figure}` }));
// Every way of one figure into the next that the show has, on a wide window and on a phone; beside the comparison stand the
// goods of any kind that is drawn.
const morphs = ['wide', 'narrow'].flatMap((size) => [...waysOf(size, acts[size]), ...['ssd', 'cpu', 'gpu', 'laptop'].flatMap((kind) => waysOf(size, showActs(page(size === 'wide', kind))).slice(0, 2))]);
const drafts = ({ plain, from, to }, scroll) => [from, to].map((act) => {
    const item = figureOf(act.figure, plain);
    return draft(item, stateAt(act, scroll, {}), sheetFor(item.count));
});
/** The lines of a sheet that have a length, each written the same way whichever end it begins from. */
const linesOf = ({ ends }, count) => Array.from({ length: count }, (_, line) => [...ends.slice(line * 4, line * 4 + 4)])
    .filter(([a, b, c, d]) => Math.hypot(c - a, d - b) > 0.01)
    .map(([a, b, c, d]) => (a < c || (a === c && b <= d) ? [a, b, c, d] : [c, d, a, b]));

for (const morph of morphs) {
    const plan = planOf(morph.from.figure, morph.to.figure, morph.plain);
    const [leaves, comes] = [figureOf(morph.from.figure, morph.plain).count, figureOf(morph.to.figure, morph.plain).count];

    test(`${morph.name}: every line of both figures has its way, and none is drawn twice`, () => {
        const whole = (lines, partial, count) => {
            const taken = Array.from(lines).filter((_, index) => !partial[index]);
            assert.equal(new Set(taken).size, taken.length, 'a line goes two ways');
            assert.equal(taken.length, count, 'a line is left behind');
        };
        whole(plan.a, plan.grows, leaves);
        whole(plan.b, plan.shrinks, comes);
        assert.ok(plan.grows.every((grows, index) => !(grows && plan.shrinks[index])), 'a point becomes a point');
    });

    test(`${morph.name}: the drawing stays within its budget`, () => {
        // Parts both figures have go to themselves, so there may be a few more lines than the larger figure has.
        assert.ok(plan.count <= (morph.plain ? 1600 : 2500), `${plan.count} lines`);
    });

    test(`${morph.name}: at both ends the lines are exactly the figure's`, () => {
        for (const [share, scroll, side, count] of [[0, morph.from.leave, 0, leaves], [1, morph.to.arrive, 1, comes]]) {
            const sheets = drafts(morph, scroll);
            const drawn = between(plan, ...sheets, share, 180, sheetFor(plan.count));
            const lines = side === 0 ? plan.a : plan.b;
            const partial = side === 0 ? plan.grows : plan.shrinks;
            for (let index = 0; index < plan.count; index++) {
                const [a, b, c, d] = drawn.ends.slice(index * 4, index * 4 + 4);
                if (partial[index]) {
                    assert.ok(Math.hypot(c - a, d - b) < 0.01, 'a line with no partner is a point');
                    continue;
                }
                const own = sheets[side].ends.slice(lines[index] * 4, lines[index] * 4 + 4);
                const near = (x, y, u, v) => Math.hypot(x - u, y - v) < 0.02;
                assert.ok((near(a, b, own[0], own[1]) && near(c, d, own[2], own[3])) || (near(a, b, own[2], own[3]) && near(c, d, own[0], own[1])), `line ${index}`);
                assert.ok(Math.abs(drawn.light[index] - sheets[side].light[lines[index]]) < 1e-6);
            }
            assert.equal(linesOf(drawn, plan.count).length, linesOf(sheets[side], count).length);
        }
    });

    test(`${morph.name}: no line jumps on the way`, () => {
        const sheets = drafts(morph, (morph.from.leave + morph.to.arrive) / 2);
        let before = null;
        for (let share = 0; share <= 1; share += 0.002) {
            const now = between(plan, ...sheets, share, 180, sheetFor(plan.count)).ends;
            assert.ok(now.every(Number.isFinite));
            if (before) {
                let most = 0;
                for (let index = 0; index < now.length; index++) most = Math.max(most, Math.abs(now[index] - before[index]));
                assert.ok(most < 40, `${most.toFixed(1)} px at ${share.toFixed(3)}`);
            }
            before = now;
        }
    });
}

test('a page without some of its parts passes between other figures, within the same budget', () => {
    // What the catalog does not hold is not on the page: any part may be followed by any later one, or by the laptop.
    for (const compared of ['modules', 'drives', 'chips', 'card', 'notebook']) {
        const order = ['machine', compared, 'carton', 'tagged', 'field', 'machine'];
        order.forEach((from, index) => order.slice(index + 1).filter((to) => to !== from).forEach((to) => {
            for (const plain of [false, true]) assert.ok(planOf(from, to, plain).count <= (plain ? 1600 : 2500), `${from} into ${to}: ${planOf(from, to, plain).count} lines`);
        }));
    }
});

test('the same two figures are always matched the same way, near to near', () => {
    const grid = (left) => ({ ends: Float32Array.from({ length: 400 }, (_, index) => (index % 2 ? Math.floor(index / 40) * 10 + (index % 4 === 3 ? 4 : 0) : left + (Math.floor(index / 4) % 10) * 10)), names: Array(100).fill(`grid ${left}`) });
    const [a, b] = [grid(0), grid(500)];
    assert.deepEqual(matchLines(a, b), matchLines(a, b));
    // The same drawing a little further on: each line goes to the one in its own place.
    const plan = matchLines(a, b);
    plan.a.forEach((line, index) => assert.equal(line, plan.b[index]));
});

test('a part both figures have stays itself on the way', () => {
    const plan = planOf('machine', 'tagged', false);
    const nameOf = (figure, line) => figure.bodies.find(({ from, edges }) => line >= from && line < from + edges.length / 2).name;
    const [machine, tagged] = [figureOf('machine'), figureOf('tagged')];
    for (let index = 0; index < plan.count; index++) {
        if (nameOf(machine, plan.a[index]) === 'deck__case') assert.equal(nameOf(tagged, plan.b[index]), 'deck__case');
    }
});

test('the pen draws every line of the laptop once and is done when the drawing is', () => {
    const item = figureOf('machine');
    item.pose(stateAt(acts.wide[0], 0, {}));
    const { begins, lasts } = penOrder(item);
    assert.equal(begins.length, item.count);
    assert.ok(begins.every((at) => at >= 0 && at + lasts <= 1 + 1e-6));
});

test('each figure stands within the budget, and a part in flight has at most a hundred and fifty lines', () => {
    for (const name of ['modules', 'drives', 'chips', 'notebook']) assert.ok(figureOf(name).count <= 2500 && figureOf(name, true).count <= 1600, name);
    for (const name of ['machine', 'tagged', 'carton', 'card', 'field']) {
        assert.ok(figureOf(name).count <= 2500 && figureOf(name, true).count <= 1600, name);
        assert.ok(figureOf(name, true).count < figureOf(name).count, `${name}: a phone draws fewer`);
    }
    for (const [name, { points, edges }] of Object.entries(PARTS)) {
        assert.ok(edges.length / 2 <= 150, name);
        // Its size in the field is its width only if every drawing is as wide.
        const span = (axis) => { const all = points.filter((_, index) => index % 3 === axis); return Math.max(...all) - Math.min(...all); };
        assert.ok(Math.abs(Math.max(span(0), span(2)) - 2400) <= 2, `${name} is ${Math.max(span(0), span(2))} across`);
    }
});

test('in the field what is near passes the window faster than what is far', () => {
    const item = figureOf('field');
    const act = acts.wide.find(({ figure }) => figure === 'field');
    const middles = (scroll) => {
        const { ends } = draft(item, stateAt(act, scroll, {}), sheetFor(item.count));
        return item.bodies.map(({ from, edges }) => { let sum = 0; for (let line = from; line < from + edges.length / 2; line++) sum += ends[line * 4 + 1]; return sum / (edges.length / 2); });
    };
    const [before, after] = [middles(act.arrive), middles(act.arrive + 200)];
    const moved = before.map((at, index) => at - after[index]);
    assert.equal(moved.length, FIELD.length);
    assert.ok(moved.every((way) => way > 0), 'every part goes up as the page does');
    assert.ok(moved.at(-1) > moved[0] * 1.8, `${moved[0].toFixed(0)} and ${moved.at(-1).toFixed(0)}`);
});

test('at any scroll one figure stands or two are on their way, and the acts follow each other', () => {
    for (const size of ['wide', 'narrow']) {
        let last = -1;
        for (let scroll = -900; scroll <= 7500; scroll += 7) {
            const { act, next, share, solid } = sceneAt(acts[size], scroll);
            assert.ok(act >= last && share >= 0 && share < 1 && solid >= 0 && solid <= 1);
            assert.ok(next === null || next === act + 1);
            last = act;
        }
        assert.equal(last, acts[size].length - 1);
    }
});
