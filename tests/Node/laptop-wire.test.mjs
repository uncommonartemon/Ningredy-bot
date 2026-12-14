import test from 'node:test';
import assert from 'node:assert/strict';
import { STYLE, laptopLines, lidCorners, project, screenCorners, wireOf } from '../../resources/js/laptopWire.js';
import { LAPTOP } from '../../resources/js/modelLines.js';

const top = (segments) => Math.max(...segments.flatMap(({ a, b }) => [a[1], b[1]]));

test('the lid lies on the body when closed and stands up when open', () => {
    assert.ok(top(laptopLines(0, 0).segments) < 0.1);
    assert.ok(top(laptopLines(100, 0).segments) > 2);
});

test('taking the laptop apart names the parts the shop sells', () => {
    const assembled = laptopLines(100, 0);
    const apart = laptopLines(100, 1);
    assert.deepEqual(apart.labels.map((label) => label.text), ['SSD', 'RAM', 'CPU']);
    assert.ok(assembled.labels.every((label) => label.alpha === 0));
    assert.ok(apart.labels.every((label) => label.alpha === 1));
    assert.ok(top(apart.segments) > top(assembled.segments));
});

test('a pose outside the range is held at its limit', () => {
    assert.deepEqual(laptopLines(500, 7), laptopLines(135, 1));
    assert.deepEqual(screenCorners(500, 7), screenCorners(135, 1));
});

test('the front edge is the nearest: it is drawn larger and reported nearer than the hinge', () => {
    const view = { yaw: 0, pitch: 0, size: 100, cx: 0, cy: 0 };
    const [frontX, , frontDepth] = project([1, 0, 1], view);
    const [hingeX, , hingeDepth] = project([1, 0, -1], view);
    assert.ok(frontX > hingeX);
    assert.ok(hingeDepth > frontDepth);
});

test('the screen lies on the body when the lid is closed and stands when it is open', () => {
    assert.ok(screenCorners(0).every(([, y]) => y === 0));
    const [topLeft, topRight, bottomRight, bottomLeft] = screenCorners(90);
    // Read as someone sitting at the laptop reads it: the top is the lid's free edge, left is left.
    assert.ok(topLeft[1] > bottomLeft[1] + 1.5 && topRight[1] > bottomRight[1] + 1.5);
    assert.ok(topLeft[0] < topRight[0] && bottomLeft[0] < bottomRight[0]);
    assert.ok(Math.abs(topLeft[0] - bottomLeft[0]) < 1e-9 && Math.abs(topRight[0] - bottomRight[0]) < 1e-9);
});

test('the screen has a frame around it: the lid is larger on every side', () => {
    const [screenTopLeft, , screenBottomRight] = screenCorners(90);
    const [lidTopLeft, , lidBottomRight] = lidCorners(90);
    assert.ok(lidTopLeft[0] < screenTopLeft[0] && lidTopLeft[1] > screenTopLeft[1]);
    assert.ok(lidBottomRight[0] > screenBottomRight[0] && lidBottomRight[1] < screenBottomRight[1]);
});

test('the corners named are the corners of the screen the drawing shows, in any pose', () => {
    for (const [open, explode] of [[0, 0], [104, 0], [104, 0.3], [135, 1]]) {
        const ends = laptopLines(open, explode).segments.flatMap(({ a, b }) => [a, b]);
        for (const corner of screenCorners(open, explode)) {
            assert.ok(
                ends.some((end) => end.every((value, axis) => Math.abs(value - corner[axis]) < 1e-9)),
                `no line of the drawing ends at a screen corner with the lid at ${open} and the laptop ${explode} apart`,
            );
        }
    }
});

const boxOf = (segments) => {
    const ends = segments.flat();
    return [Math.min, Math.max].map((pick) => [0, 1, 2].map((axis) => pick(...ends.map((end) => end[axis]))));
};
const minus = (a, b) => a.map((value, axis) => value - b[axis]);
const dot = (a, b) => a.reduce((sum, value, axis) => sum + value * b[axis], 0);
const cross = (a, b) => [a[1] * b[2] - a[2] * b[1], a[2] * b[0] - a[0] * b[2], a[0] * b[1] - a[1] * b[0]];

test('the drawing is the model: every layer the page takes apart has lines of its own', () => {
    const layers = new Set(Object.keys(LAPTOP).map((name) => name.split('__')[0]));
    assert.deepEqual([...layers].sort(), ['board', 'bottom', 'deck', 'lid']);
    for (const [name, drawing] of Object.entries(LAPTOP)) {
        assert.ok(drawing.edges.length > 0, name);
        assert.ok(drawing.edges.every((index) => index >= 0 && index < drawing.points.length / 3), `${name} joins a point it does not have`);
    }
});

test('every part of the model is given a tone and a strength, and nothing else is', () => {
    assert.deepEqual(Object.keys(STYLE).sort(), Object.keys(LAPTOP).sort());
    assert.ok(Object.values(STYLE).every(([tone]) => tone === 'line' || tone === 'accent'));
});

test('the lid and the screen named are those of the model: its inner face and the screen set into it', () => {
    const [[lx0, ly0, lz0], [lx1, , lz1]] = boxOf(wireOf(LAPTOP.lid__shell));
    const [[sx0, sy0, sz0], [sx1, , sz1]] = boxOf(wireOf(LAPTOP.lid__screen));
    assert.deepEqual(lidCorners(0), [[lx0, ly0, lz1], [lx1, ly0, lz1], [lx1, ly0, lz0], [lx0, ly0, lz0]]);
    assert.deepEqual(screenCorners(0), [[sx0, sy0, sz1], [sx1, sy0, sz1], [sx1, sy0, sz0], [sx0, sy0, sz0]]);
});

test('in any pose the screen lies on the lid\'s inner face, inside its frame', () => {
    for (const [open, explode] of [[0, 0], [35, 0], [104, 0], [104, 0.6], [135, 1]]) {
        const [topLeft, topRight, , bottomLeft] = lidCorners(open, explode);
        const across = minus(topRight, topLeft);
        const down = minus(bottomLeft, topLeft);
        const normal = cross(across, down);
        for (const corner of screenCorners(open, explode)) {
            const offset = minus(corner, topLeft);
            assert.ok(Math.abs(dot(offset, normal)) < 1e-9, `a screen corner off the lid's face with the lid at ${open}`);
            const along = dot(offset, across) / dot(across, across);
            const below = dot(offset, down) / dot(down, down);
            assert.ok(along > 0 && along < 1 && below > 0 && below < 1, `a screen corner outside the lid with the lid at ${open}`);
        }
    }
});

test('the laptop stays a drawing a phone redraws on every scroll frame: at most fifteen hundred lines', () => {
    const count = Object.values(LAPTOP).reduce((sum, drawing) => sum + drawing.edges.length / 2, 0);
    assert.ok(count <= 1500, `${count} lines`);
    assert.equal(laptopLines(104, 0.5).segments.length, count);
});
