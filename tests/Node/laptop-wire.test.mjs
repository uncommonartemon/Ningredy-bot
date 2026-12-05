import test from 'node:test';
import assert from 'node:assert/strict';
import { laptopLines, lidCorners, project, screenCorners } from '../../resources/js/laptopWire.js';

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
