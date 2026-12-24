import assert from 'node:assert/strict';
import test from 'node:test';
import { factPlaces, factsLine, nameLengths } from '../../resources/js/cardFacts.js';

const card = (id, kind, keys) => ({
    id, category: { slug: kind }, card_keys: keys,
    attributes: keys.map((key, index) => ({ key, value: key, sort_order: index })),
});
const placed = (products) => [...factPlaces(products).values()].map((places) => places.map((fact) => fact?.key ?? null));

test('equal facts stand in the same place on every card of a kind', () => {
    // A drive that knows its form factor names its reading speed third in one card and fourth in another.
    assert.deepEqual(placed([
        card(1, 'ssd', ['storage', 'interface', 'read', 'write']),
        card(2, 'ssd', ['storage', 'interface', 'form', 'read']),
    ]), [['storage', 'interface', 'read', 'write'], ['storage', 'interface', 'read', 'form']]);
});

test('a fact a card does not know leaves its place empty, and a card always has four places', () => {
    assert.deepEqual(placed([
        card(1, 'laptops', ['cpu', 'gpu', 'ram', 'storage']),
        card(2, 'laptops', ['cpu', 'ram', 'storage']),
        card(3, 'laptops', []),
    ]), [['cpu', 'gpu', 'ram', 'storage'], ['cpu', null, 'ram', 'storage'], [null, null, null, null]]);
});

test('a kind has places of its own, and no fact is lost when two claim one place', () => {
    assert.deepEqual(placed([
        card(1, 'ram', ['ram', 'type', 'speed', 'form']),
        card(2, 'gpu', ['gpu', 'vram', 'type', 'speed']),
        card(3, 'ram', ['ram', 'type', 'speed', 'latency']),
        card(4, 'ram', ['type', 'form', 'latency']),
    ]), [['ram', 'type', 'speed', 'form'], ['gpu', 'vram', 'type', 'speed'], ['ram', 'type', 'speed', 'latency'], ['latency', 'type', null, 'form']]);
});

test('a portion joining the list moves no fact of the cards already there', () => {
    const first = [card(1, 'cpu', ['cores', 'turbo', 'socket', 'cache']), card(2, 'cpu', ['cores', 'base', 'turbo', 'socket'])];
    const more = [...first, card(3, 'cpu', ['base', 'cache', 'cores'])];
    assert.deepEqual(placed(more).slice(0, 2), placed(first));
});

test('the facts of a phone row are one line of values', () => {
    assert.equal(factsLine(['16 GB (1 × 16 GB)', 'DDR4', '3200 MT/s', 'SO-DIMM']), '16 GB (1 × 16 GB) · DDR4 · 3200 MT/s · SO-DIMM');
    assert.equal(factsLine(['512 GB', '', null, 'M.2 2230']), '512 GB · M.2 2230');
    assert.equal(factsLine([]), '');
});

test('notes in brackets go first when the line is too long, never a value itself', () => {
    assert.equal(factsLine(['16 GB (1 × 16 GB)', 'DDR5', '6000 MT/s (DDR5-6000; PC5-48000)', 'CL30 (XMP)'], 46), '16 GB · DDR5 · 6000 MT/s · CL30');
    assert.equal(factsLine(['(a note that is the whole of the value)', 'and a second value beside it'], 46), '(a note that is the whole of the value) · and a second value beside it');
    // The room is two lines of a phone: a laptop's four facts are said whole, and lose their notes only beyond that.
    assert.equal(factsLine(['AMD Ryzen 5 7530U', 'Integrated Radeon Graphics', '16 GB (1 × 16 GB)', '1 TB NVMe SSD']),
        'AMD Ryzen 5 7530U · Integrated Radeon Graphics · 16 GB (1 × 16 GB) · 1 TB NVMe SSD');
    assert.equal(factsLine(['AMD Ryzen 5 40 (4 cores / 8 threads, 2.8 / 4.3 GHz)', 'Integrated AMD Radeon 610M', '16 GB (soldered)', '512 GB SSD M.2 2242']),
        'AMD Ryzen 5 40 · Integrated AMD Radeon 610M · 16 GB · 512 GB SSD M.2 2242');
});

test('the names of a kind get the width of the longest of them, not of another kind\'s', () => {
    const products = [card(1, 'ssd', ['storage', 'sequential reading speed']), card(2, 'ssd', ['storage', 'sequential writing speed!']), card(3, 'laptops', ['cpu']), card(4, 'other', ['x'.repeat(80)])];
    const lengths = nameLengths(products, factPlaces(products), (fact) => fact.key);
    assert.deepEqual([...lengths], [['ssd', 25], ['laptops', 10], ['other', 28]]);
});
