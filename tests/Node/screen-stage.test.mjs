import test from 'node:test';
import assert from 'node:assert/strict';
import { carried, plateSize, quadMatrix, recounted, standIn } from '../../resources/js/screenStage.js';

const near = (actual, expected, slack = 1e-6) => actual.every((value, index) => Math.abs(value - expected[index]) < slack);
// A screen as the drawing shows it: leaning, its far side shorter. Top left first, then round.
const SCREEN = [[820, 120], [1340, 150], [1290, 520], [800, 460]];
const box = (left, top, width, height) => ({ left, top, width, height });
const overlap = (points, { left, top, width, height }) => {
    const xs = points.map(([x]) => x);
    const ys = points.map(([, y]) => y);
    return Math.min(...xs) < left + width && Math.max(...xs) > left && Math.min(...ys) < top + height && Math.max(...ys) > top;
};

test('a plate lands with its four corners on the four corners of the screen', () => {
    const matrix = quadMatrix(480, 300, SCREEN);
    assert.equal(matrix.length, 16);
    assert.ok(near(carried(matrix, 0, 0), SCREEN[0]));
    assert.ok(near(carried(matrix, 480, 0), SCREEN[1]));
    assert.ok(near(carried(matrix, 480, 300), SCREEN[2]));
    assert.ok(near(carried(matrix, 0, 300), SCREEN[3]));
});

test('the plate is carried as a flat thing seen in perspective: its middle lands where the screen\'s diagonals cross', () => {
    const matrix = quadMatrix(480, 300, SCREEN);
    const [[ax, ay], [bx, by], [cx, cy], [dx, dy]] = SCREEN;
    // The crossing of the lines top left - bottom right and top right - bottom left.
    const along = ((bx - ax) * (dy - by) - (by - ay) * (dx - bx)) / ((cx - ax) * (dy - by) - (cy - ay) * (dx - bx));
    assert.ok(near(carried(matrix, 240, 150), [ax + (cx - ax) * along, ay + (cy - ay) * along]));
});

test('a screen that faces the page squarely only moves and sizes the plate', () => {
    const matrix = quadMatrix(400, 250, [[100, 50], [900, 50], [900, 550], [100, 550]]);
    assert.ok(near(matrix, [2, 0, 0, 0, 0, 2, 0, 0, 0, 0, 1, 0, 100, 50, 0, 1]));
});

test('a screen seen from behind, on its edge or folded carries nothing', () => {
    const [topLeft, topRight, bottomRight, bottomLeft] = SCREEN;
    assert.equal(quadMatrix(480, 300, [topRight, topLeft, bottomLeft, bottomRight]), null, 'seen from behind');
    assert.equal(quadMatrix(480, 300, [[0, 0], [400, 0], [400, 0.02], [0, 0.02]]), null, 'on its edge');
    assert.equal(quadMatrix(480, 300, [topLeft, bottomRight, topRight, bottomLeft]), null, 'folded');
    assert.equal(quadMatrix(480, 300, [topLeft, topRight, [Number.NaN, 0], bottomLeft]), null, 'not a place');
    assert.equal(quadMatrix(0, 300, SCREEN), null, 'a plate without a size');
});

// The laptop as a drawing sees it at one pixel per unit: the lid's outline and the screen in it.
const LID = [[-2, -1], [2, -1], [2, 1], [-2, 1]];
const FACE = [[-1.8, -0.8], [1.8, -0.8], [1.8, 0.8], [-1.8, 0.8]];
const placed = (points, stand) => points.map(([x, y]) => [stand.cx + x * stand.size, stand.cy + y * stand.size]);

test('the laptop stands in the top right corner of its room, as large as the room lets it', () => {
    const stand = standIn(FACE, LID, box(100, 50, 800, 300));
    assert.equal(stand.size, 150);
    const lid = placed(LID, stand);
    assert.equal(Math.max(...lid.map(([x]) => x)), 900);
    assert.equal(Math.min(...lid.map(([, y]) => y)), 50);
    assert.ok(Math.max(...lid.map(([, y]) => y)) <= 350 && Math.min(...lid.map(([x]) => x)) >= 100);
});

test('it grows only until its screen would touch what it must keep clear of', () => {
    const words = box(100, 50, 500, 300);
    const stand = standIn(FACE, LID, box(100, 50, 800, 300), [words]);
    // The screen's left edge stops at the words: 900 - (2 + 1.8) x size = 600.
    assert.ok(stand.size <= 300 / 3.8 && stand.size > 300 / 3.8 - 0.01);
    assert.ok(!overlap(placed(FACE, stand), words));
});

test('the frame is a line and may pass behind what the screen keeps clear of', () => {
    // A strip along the room's top: the frame's upper edge crosses it, the screen starts below it.
    const strip = box(100, 50, 800, 20);
    const stand = standIn(FACE, LID, box(100, 50, 800, 300), [strip]);
    assert.equal(stand.size, 150);
    assert.ok(overlap(placed(LID, stand), strip) && !overlap(placed(FACE, stand), strip));
});

test('a screen that leans keeps clear by its own shape, not by the box around it', () => {
    // The lower left corner of the box around this screen is empty: something may stand there.
    const leaning = [[-1, -1], [2, -1], [2, 1], [1, 1]];
    const corner = box(100, 250, 290, 100);
    const stand = standIn(leaning, leaning, box(100, 50, 600, 300), [corner]);
    assert.equal(stand.size, 150);
});

test('without room there is nowhere to stand', () => {
    assert.equal(standIn(FACE, LID, box(100, 50, 0, 300)), null);
    assert.equal(standIn(FACE, LID, box(100, 50, 800, 300), [box(0, 0, 2000, 2000)]), null);
    assert.equal(standIn(FACE, [[0, 0], [0, 0], [0, 0], [0, 0]], box(100, 50, 800, 300)), null);
});

test('the plate takes the size of the screen it lies on: the mean of the opposite sides', () => {
    assert.deepEqual(plateSize([[0, 0], [400, 0], [400, 250], [0, 250]]), { width: 400, height: 250 });
    assert.deepEqual(plateSize([[0, 0], [400, 0], [300, 300], [100, 300]]), { width: 300, height: Math.hypot(100, 300) });
});

test('a price counts itself again from left to right and keeps everything that is not a digit', () => {
    const price = '12 990 Kč';
    const nine = () => 0.95;
    assert.equal(recounted(price, 0, nine), '99 999 Kč');
    assert.equal(recounted(price, 0.5, nine), '12 999 Kč');
    assert.equal(recounted(price, 1, nine), price);
    assert.equal(recounted(price, 0).length, price.length);
});
