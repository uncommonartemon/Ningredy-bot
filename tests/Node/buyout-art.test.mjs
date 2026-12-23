import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import test from 'node:test';
import { SCENES } from '../../resources/buyout/scenes.js';
import { picture } from '../../scripts/buyout-art.mjs';

const folder = new URL('../../public/vykup/art/', import.meta.url);

// With scripts off the page shows these files in place of its line; a changed scene must be drawn anew.
test('the still pictures of the buyout page are the scenes its line draws', () => {
    assert.deepEqual(readdirSync(folder).sort(), Object.keys(SCENES).map((name) => `${name}.svg`).sort());
    for (const name of Object.keys(SCENES)) {
        assert.equal(readFileSync(new URL(`${name}.svg`, folder), 'utf8'), picture(name), name);
    }
});
