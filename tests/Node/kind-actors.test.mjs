import test from 'node:test';
import assert from 'node:assert/strict';
import { ACTORS, actorFor } from '../../resources/js/kindActors.js';

// A timeline that only writes down which parts it was asked to move and until when.
const recorder = () => {
    const seen = { targets: [], end: 0 };
    const note = (targets, at, vars = {}) => {
        [targets].flat().forEach((target) => seen.targets.push(target));
        const once = vars.keyframes ? vars.keyframes.reduce((sum, frame) => sum + frame.duration, 0) : vars.duration ?? 0;
        seen.end = Math.max(seen.end, (at ?? 0) + once * ((vars.repeat ?? 0) + 1));
        return timeline;
    };
    const timeline = { to: (targets, vars, at) => note(targets, at, vars), set: (targets, vars, at) => note(targets, at, vars), fromTo: (targets, from, vars, at) => note(targets, at, vars) };

    return { timeline, seen };
};

test('every actor is a drawing of flat papers whose parts are the ones its act moves', () => {
    for (const [name, actor] of Object.entries(ACTORS)) {
        const drawing = actor.draw('x1');
        const parts = Object.fromEntries([...drawing.matchAll(/data-p="(\w+)"/g)].map(([, part]) => [part, part]));
        assert.match(actor.box, /^0 0 \d+ 180$/, name);
        assert.doesNotMatch(drawing, /NaN|undefined|#[0-9a-f]{3,6}"/i, name);
        const { timeline, seen } = recorder();
        actor.act(timeline, parts);
        assert.ok(seen.targets.length > 0 && seen.targets.every(Boolean), `${name} moves a part it does not have`);
        assert.ok(seen.end <= 2.45, `${name} is still acting when the light walks on: ${seen.end}`);
    }
});

test('a kind finds its actor as it finds its icon, and one nobody has drawn is a box', () => {
    assert.equal(actorFor(['laptop', 'laptops']), 'laptop');
    assert.equal(actorFor([null, 'monitors-2', 'devices']), 'monitor');
    assert.equal(actorFor(['component', 'components']), 'component');
    assert.equal(actorFor(['other-tech']), 'devices');
    assert.equal(actorFor(['psu', 'power-supply']), 'box');
    assert.equal(actorFor([]), 'box');
});
