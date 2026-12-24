import assert from 'node:assert/strict';
import { readdir, readFile } from 'node:fs/promises';
import test from 'node:test';
import { createHoverIntent } from '../../resources/js/hoverIntent.js';

// Enough of a link for the rule: a mark, and what lies inside it.
const link = ({ marked = true, inside = [] } = {}) => {
    const self = { hasAttribute: (name) => marked && name === 'data-hover-intent', contains: (node) => node === self || inside.includes(node) };
    return self;
};
const enter = (target, isTrusted = true) => ({ target, isTrusted });
const move = (target, screenX, screenY) => ({ target, screenX, screenY });

// A card that passes under a resting pointer is entered, and nothing moves.
test('an enter with no movement is held back and handed on to nobody', () => {
    const intent = createHoverIntent();
    const card = link();
    assert.equal(intent.move(move({}, 10, 10)), null);
    assert.equal(intent.enter(enter(card)), true);
    assert.equal(intent.move(move(card, 10, 10)), null);
});

// A browser reports the enter first and the movement that caused it right after, at the same instant.
test('an enter followed by its movement is handed on once', () => {
    const intent = createHoverIntent();
    const card = link();
    intent.move(move({}, 10, 10));
    intent.enter(enter(card));
    assert.equal(intent.move(move(card, 40, 10)), card);
    assert.equal(intent.move(move(card, 41, 10)), null);
});

test('a movement over something inside the link counts as one over the link', () => {
    const intent = createHoverIntent();
    const word = {};
    const card = link({ inside: [word] });
    intent.enter(enter(card));
    assert.equal(intent.move(move(word, 5, 5)), card);
});

test('a movement elsewhere does not hand the enter on', () => {
    const intent = createHoverIntent();
    intent.enter(enter(link()));
    assert.equal(intent.move(move({}, 5, 5)), null);
});

// The page came to rest with a card under the pointer; the smallest real movement afterwards is meant.
test('a move in place does nothing, and a real one after it still counts', () => {
    const intent = createHoverIntent();
    const card = link();
    intent.move(move({}, 10, 10));
    intent.enter(enter(card));
    assert.equal(intent.move(move(card, 10, 10)), null);
    assert.equal(intent.move(move(card, 10, 11)), card);
});

test('a link that was left is forgotten', () => {
    const intent = createHoverIntent();
    const card = link();
    intent.enter(enter(card));
    intent.leave({ target: card });
    assert.equal(intent.move(move(card, 5, 5)), null);
});

// Leaving is reported for every element around the pointer, and only the link's own is the end of its enter.
test('leaving something else does not forget the link', () => {
    const intent = createHoverIntent();
    const card = link();
    intent.enter(enter(card));
    intent.leave({ target: {} });
    assert.equal(intent.move(move(card, 5, 5)), card);
});

// The enter handed on passes the same listener; held back again, it would never reach the link.
test('an untrusted enter passes untouched', () => {
    const intent = createHoverIntent();
    const card = link();
    assert.equal(intent.enter(enter(card, false)), false);
    assert.equal(intent.move(move(card, 5, 5)), null);
});

test('a second enter while the link is remembered does not hand it on twice', () => {
    const intent = createHoverIntent();
    const card = link();
    intent.enter(enter(card));
    intent.enter(enter(card));
    assert.equal(intent.move(move(card, 5, 5)), card);
    assert.equal(intent.move(move(card, 6, 5)), null);
});

test('a link without the mark, and the document itself, are never touched', () => {
    const intent = createHoverIntent();
    const plain = link({ marked: false });
    assert.equal(intent.enter(enter(plain)), false);
    assert.equal(intent.enter(enter({})), false);
    assert.equal(intent.move(move(plain, 5, 5)), null);
});

// A link that fetches ahead without the mark would bring the requests of a scroll back unnoticed.
test('every link that fetches its page ahead carries the mark', async () => {
    const root = new URL('../../resources/js/', import.meta.url);
    const files = (await readdir(root, { recursive: true })).filter((name) => name.endsWith('.vue'));
    let found = 0;
    for (const name of files) {
        const source = await readFile(new URL(name.replaceAll('\\', '/'), root), 'utf8');
        for (const [tag] of source.matchAll(/<Link\b(?:"[^"]*"|'[^']*'|[^>"'])*>/g)) {
            if (!/\s:?prefetch\b/.test(tag)) continue;
            found++;
            assert.match(tag, /\sdata-hover-intent\b/, name);
        }
    }
    assert.ok(found > 0);
});
