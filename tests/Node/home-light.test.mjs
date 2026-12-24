import test from 'node:test';
import assert from 'node:assert/strict';
import { LIGHT, LIT_BY } from '../../resources/js/homeLight.js';

test('what is read is fully lit while it still stands in the lower part of the window', () => {
    assert.ok(LIT_BY >= 0.7, 'a block lit higher up is met dim by the eye');
    assert.ok(LIT_BY < 1, 'a block lit at once has no entrance');
    assert.deepEqual(LIGHT, { start: 'top 100%', end: 'top 78%' });
});
