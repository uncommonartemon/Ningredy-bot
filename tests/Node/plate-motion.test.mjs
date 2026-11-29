import test from 'node:test';
import assert from 'node:assert/strict';
import { recounted, swayStep } from '../../resources/js/plateMotion.js';

const settle = (state, seconds) => {
    for (let passed = 0; passed < seconds; passed += 1 / 60) state = swayStep(state, 0, 1 / 60);
    return state;
};

test('a push sways a plate and it comes to rest by itself', () => {
    const pushed = swayStep({ angle: 0, velocity: 0 }, 20, 1 / 60);
    assert.ok(pushed.angle > 0);
    const later = settle(pushed, 4);
    assert.ok(Math.abs(later.angle) < 0.05 && Math.abs(later.velocity) < 0.1);
});

test('it swings past rest before it settles, like a hanging tag', () => {
    let state = swayStep({ angle: 0, velocity: 0 }, 25, 1 / 60);
    let lowest = 0;
    for (let frame = 0; frame < 120; frame++) { state = swayStep(state, 0, 1 / 60); lowest = Math.min(lowest, state.angle); }
    assert.ok(lowest < -0.2, 'it crosses to the other side');
});

test('a plate never turns more than six degrees, whatever the push', () => {
    let state = { angle: 0, velocity: 0 };
    for (let frame = 0; frame < 30; frame++) state = swayStep(state, 400, 1 / 60);
    assert.ok(Math.abs(state.angle) <= 6);
});

test('a price counts itself again from left to right and keeps everything that is not a digit', () => {
    const price = '12 990 Kč';
    const nine = () => 0.95;
    assert.equal(recounted(price, 0, nine), '99 999 Kč');
    assert.equal(recounted(price, 0.5, nine), '12 999 Kč');
    assert.equal(recounted(price, 1, nine), price);
    assert.equal(recounted(price, 0).length, price.length);
});
