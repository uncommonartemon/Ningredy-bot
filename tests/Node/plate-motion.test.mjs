import test from 'node:test';
import assert from 'node:assert/strict';
import { LEAN_LIMIT, recounted, swayStep } from '../../resources/js/plateMotion.js';

const settle = (state, seconds) => {
    for (let passed = 0; passed < seconds; passed += 1 / 60) state = swayStep(state, 0, 1 / 60);
    return state;
};

test('a push leans a plate and it comes to rest by itself', () => {
    const pushed = swayStep({ angle: 0, velocity: 0 }, 20, 1 / 60);
    assert.ok(pushed.angle > 0);
    const later = settle(pushed, 2);
    assert.ok(Math.abs(later.angle) < 0.05 && Math.abs(later.velocity) < 0.1);
});

test('it comes back in one move and never swings to the other side, at any frame rate', () => {
    for (const step of [1 / 120, 1 / 60, 1 / 30, 0.05]) {
        let state = swayStep({ angle: 0, velocity: 0 }, 25, step);
        let lowest = 0;
        for (let frame = 0; frame < 400; frame++) { state = swayStep(state, 0, step); lowest = Math.min(lowest, state.angle); }
        assert.ok(lowest > -0.001, `a step of ${step.toFixed(3)} s crossed to ${lowest}`);
    }
});

test('a plate never leans more than the limit, whatever the push', () => {
    let state = { angle: 0, velocity: 0 };
    for (let frame = 0; frame < 30; frame++) state = swayStep(state, 400, 1 / 60);
    assert.equal(LEAN_LIMIT, 3);
    assert.ok(Math.abs(state.angle) <= LEAN_LIMIT);
});

test('a price counts itself again from left to right and keeps everything that is not a digit', () => {
    const price = '12 990 Kč';
    const nine = () => 0.95;
    assert.equal(recounted(price, 0, nine), '99 999 Kč');
    assert.equal(recounted(price, 0.5, nine), '12 999 Kč');
    assert.equal(recounted(price, 1, nine), price);
    assert.equal(recounted(price, 0).length, price.length);
});
