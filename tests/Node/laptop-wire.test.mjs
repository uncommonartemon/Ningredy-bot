import test from 'node:test';
import assert from 'node:assert/strict';
import { figureOf, fitIn } from '../../resources/js/lineFigures.js';
import { PLAN, laptop, projector, wireOf } from '../../resources/js/laptopWire.js';
import { LAPTOP } from '../../resources/js/modelLines.js';

const box = (points) => [Math.min, Math.max].map((pick) => [0, 1, 2].map((axis) => pick(...points.filter((_, index) => index % 3 === axis))));
// The parts' arrays are written over by the next pose, so a test keeps copies.
const machine = laptop();
const posed = (open, explode, more = {}) => Object.fromEntries(machine.pose({ open, explode, ...more }).map(({ name, moved, alpha }) => [name, { moved: [...moved], alpha }]));
const heightOf = (parts, name) => box(parts[name].moved)[0][1];

test('the lid lies on the body when closed and stands up when open', () => {
    const top = (parts) => Math.max(...Object.values(parts).map(({ moved }) => box(moved)[1][1]));
    assert.ok(top(posed(0, 0)) < 0.1);
    assert.ok(top(posed(100, 0)) > 2);
});

test('assembled, every part stands exactly where the model has it, also after it has been apart', () => {
    posed(100, 1, { spread: 1, flung: 1.4 });
    const parts = posed(0, 0);
    for (const [name, { points }] of Object.entries(LAPTOP)) {
        parts[name].moved.forEach((value, index) => assert.ok(Math.abs(value - points[index] / 1000) < 1e-9, `${name} has moved`));
    }
});

test('a pose outside the range is held at its limit', () => {
    const beyond = posed(500, 7);
    posed(0, 0);
    assert.deepEqual(beyond, posed(135, 1));
});

test('taken apart, the layers stand over one another from the lid down to the screws', () => {
    const apart = posed(106, 1);
    const layers = ['lid__shell', 'deck__keys', 'deck__case', 'board__ram', 'board__pcb', 'board__battery', 'bottom__plate', 'bottom__screws'];
    const heights = layers.map((name) => heightOf(apart, name));
    assert.deepEqual(heights, [...heights].sort((a, b) => b - a));
    // The gaps between the large layers are wide enough to look into.
    const gap = (upper, lower) => heightOf(apart, upper) - box(apart[lower].moved)[1][1];
    for (const pair of [['deck__case', 'board__pcb'], ['board__pcb', 'board__battery'], ['board__battery', 'bottom__plate']]) assert.ok(gap(...pair) > 0.4, `${pair}: ${gap(...pair)}`);
});

test('the parts leave in turn: the lid, the deck, the cooling, the screws and the plate they hold, what stands on the board, the battery', () => {
    const order = ['lid__shell', 'lid__panel', 'deck__case', 'board__pipes', 'board__fan', 'bottom__screws', 'bottom__plate', 'board__ram2', 'board__ssd', 'board__cpu', 'board__battery', 'board__speakers'];
    const starts = order.map((name) => PLAN[name].leaves[0]);
    assert.deepEqual(starts, [...starts].sort((a, b) => a - b));
    for (const [name, { leaves: [from, to] }] of Object.entries(PLAN)) assert.ok(from >= 0 && to <= 1 && to - from >= 0.2, `${name} is not given time to leave`);

    const half = posed(106, 0.46);
    const whole = posed(106, 0);
    assert.ok(heightOf(half, 'deck__case') > heightOf(whole, 'deck__case') + 1);
    assert.equal(heightOf(half, 'bottom__plate'), heightOf(whole, 'bottom__plate'));
});

test('no part passes through its neighbour on the way', () => {
    const start = posed(106, 0);
    const pairs = [['deck__keys', 'deck__case'], ['deck__case', 'board__pipes'], ['board__pipes', 'board__cpu'], ['board__impeller', 'board__fan'], ['board__cpu', 'board__pcb'],
        ['board__ssd', 'board__pcb'], ['board__pcb', 'board__battery'], ['board__battery', 'bottom__plate'], ['board__speakers', 'bottom__plate'], ['bottom__plate', 'bottom__screws']];
    for (let explode = 0; explode <= 1; explode += 0.02) {
        const now = posed(106, explode);
        const gone = (name) => heightOf(now, name) - heightOf(start, name);
        for (const [upper, lower] of pairs) assert.ok(gone(upper) >= gone(lower) - 1e-9, `${upper} sinks into ${lower} at ${explode.toFixed(2)}`);
    }
});

test('the inside is not drawn while the laptop is whole and is in full light once it is apart', () => {
    const inside = Object.keys(LAPTOP).filter((name) => PLAN[name].whole === 0);
    const whole = posed(106, 0);
    const apart = posed(106, 1);
    assert.ok(inside.includes('board__cpu') && inside.includes('board__battery') && inside.includes('lid__panel'));
    for (const name of inside) assert.deepEqual([whole[name].alpha, apart[name].alpha], [0, PLAN[name].apart], name);
});

test('the fan turns in its own place while it leaves', () => {
    const flat = (parts) => box(parts.board__impeller.moved).flatMap(([x, , z]) => [x, z]);
    const [before, after] = [posed(106, 0), posed(106, 0.6)];
    assert.notDeepEqual(before.board__impeller.moved.slice(0, 3), after.board__impeller.moved.slice(0, 3));
    flat(before).forEach((edge, index) => assert.ok(Math.abs(edge - flat(after)[index]) < 0.03));
});

test('the front edge is the nearest: it is drawn larger and reported nearer than the hinge', () => {
    const see = projector({ yaw: 0, pitch: 0, size: 100, cx: 0, cy: 0 });
    const spots = [];
    see([1, 0, 1], 0, spots, 0);
    see([1, 0, -1], 0, spots, 3);
    assert.ok(spots[0] > spots[3]);
    assert.ok(spots[5] > spots[2]);
});

test('the drawing is the model: every part has lines, a tone and a strength, and nothing else has', () => {
    assert.deepEqual(Object.keys(PLAN).sort(), Object.keys(LAPTOP).sort());
    for (const [name, drawing] of Object.entries(LAPTOP)) {
        assert.ok(wireOf(drawing).length > 0, name);
        assert.ok(drawing.edges.every((index) => index >= 0 && index < drawing.points.length / 3), `${name} joins a point it does not have`);
        assert.ok(['line', 'accent'].includes(PLAN[name].tone), name);
    }
});

test('a part that flies out goes between the layers and turns only when it is clear of them', () => {
    const start = posed(106, 1);
    const still = { deck: box(start.deck__case.moved), board: box(start.board__pcb.moved) };
    for (const spread of [0, 1]) {
        for (let flung = 0; flung <= 1.0001; flung += 0.02) {
            // The parts and the layers drift together: as far as the parts have flown the layers have gone apart.
            const now = posed(106, 1, { spread: spread * flung, flung });
            for (const name of ['board__ram', 'board__ram2', 'board__ssd', 'board__wifi', 'board__cpu', 'board__fan', 'board__impeller']) {
                const [low, high] = box(now[name].moved);
                const [deckLow, deckHigh] = box(now.deck__case.moved);
                const under = low[0] < deckHigh[0] && high[0] > deckLow[0] && low[2] < deckHigh[2] && high[2] > deckLow[2];
                if (under) assert.ok(high[1] < deckLow[1], `${name} goes through the deck at ${flung.toFixed(2)}, spread ${spread}`);
                const [boardLow, boardHigh] = box(now.board__pcb.moved);
                const above = low[0] < boardHigh[0] && high[0] > boardLow[0] && low[2] < boardHigh[2] && high[2] > boardLow[2];
                if (above) assert.ok(low[1] > boardHigh[1] - 0.02, `${name} goes through the board at ${flung.toFixed(2)}, spread ${spread}`);
            }
        }
    }
    assert.ok(still.deck[0][1] > still.board[1][1]);
});

test('spread into a fan, the layers keep their order and their own shape', () => {
    const [column, fan] = [posed(106, 1), posed(106, 1, { spread: 1 })];
    const layers = ['lid__shell', 'deck__case', 'board__pcb', 'board__battery', 'bottom__plate'];
    const heights = layers.map((name) => heightOf(fan, name));
    assert.deepEqual(heights, [...heights].sort((a, b) => b - a));
    for (const name of layers) {
        const tall = (parts) => { const [low, high] = box(parts[name].moved); return high[1] - low[1]; };
        assert.ok(Math.abs(tall(column) - tall(fan)) < 1e-9, name);
    }
});

test('a figure fills the room it is given and does not leave it', () => {
    const room = { left: 700, top: 100, width: 600, height: 640 };
    const states = [['machine', { open: 106, explode: 0, yaw: -0.5, pitch: 0.3 }], ['machine', { open: 106, explode: 1, yaw: 0.5, pitch: 0.44 }], ['repair', { work: 1, yaw: 0.3, pitch: 0.44 }], ['carton', { flaps: 1, rise: 1, open: 1, yaw: -0.4, pitch: 0.36 }], ['card', { turn: 3, pass: 0.5, yaw: 0.1, pitch: 0.95 }]];
    for (const [name, state] of states) {
        const item = figureOf(name);
        const see = projector({ ...state, ...fitIn(item, state, room) });
        const spots = [];
        for (const { moved, fits } of item.bodies) if (fits) for (let index = 0; index < moved.length; index += 3) see(moved, index, spots, spots.length);
        const [low, high] = box(spots);
        const [width, height] = [high[0] - low[0], high[1] - low[1]];
        assert.ok(low[0] >= 700 - 1e-6 && high[0] <= 1300 + 1e-6 && low[1] >= 100 - 1e-6 && high[1] <= 740 + 1e-6, name);
        assert.ok(Math.abs(width - 600) < 1e-6 || Math.abs(height - 640) < 1e-6, name);
    }
});
