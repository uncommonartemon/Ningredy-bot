import assert from 'node:assert/strict';
import test from 'node:test';
import { foldedOptions, waitingOptions } from '../../resources/js/filterOptions.js';

const section = (counts, ticked = []) => {
    const options = Object.entries(counts).map(([value, count]) => ({ value, count }));
    const selected = (value) => ticked.includes(value);
    const unavailable = (option) => !selected(option.value) && option.count === 0;

    return foldedOptions(options, selected, unavailable).map((option) => option.value);
};

test('a greyed-out option never stands above one that can be chosen', () => {
    // A search that only one brand answers: the brand is shown, the others wait under «more».
    assert.deepEqual(section({ Acer: 0, AMD: 0, Apacer: 0, Apple: 0, Intel: 5, Lenovo: 0, Micron: 0 }), ['Intel']);
    assert.deepEqual(section({ HP: 0, Intel: 0, KIOXIA: 0, Lenovo: 0, Micron: 1, Samsung: 1 }), ['Micron', 'Samsung']);
});

test('the first five that can be chosen are shown in the order of the list', () => {
    assert.deepEqual(section({ a: 1, b: 0, c: 2, d: 3, e: 0, f: 4, g: 5, h: 6, i: 7 }), ['a', 'c', 'd', 'f', 'g']);
});

test('a ticked option stays in sight wherever it stands, also when it finds nothing', () => {
    assert.deepEqual(section({ a: 1, b: 1, c: 1, d: 1, e: 1, f: 1, g: 0, h: 1 }, ['g']), ['a', 'b', 'c', 'd', 'g']);
    assert.deepEqual(section({ a: 0, b: 0, c: 0, d: 0, e: 0, f: 0, g: 0 }, ['f']), ['f']);
});

test('a section where nothing can be chosen keeps its first five rather than an empty heading', () => {
    assert.deepEqual(section({ a: 0, b: 0, c: 0, d: 0, e: 0, f: 0, g: 0 }), ['a', 'b', 'c', 'd', 'e']);
});

test('one row alone is not folded: the link would take its place', () => {
    assert.deepEqual(section({ a: 1, b: 1, c: 1, d: 1, e: 1, f: 1 }), ['a', 'b', 'c', 'd', 'e', 'f']);
    assert.deepEqual(section({ New: 0, Used: 2 }), ['New', 'Used']);
    assert.deepEqual(section({ a: 1, b: 1, c: 0 }), ['a', 'b', 'c']);
});

test('a short list is shown whole', () => {
    assert.deepEqual(section({ a: 1, b: 2, c: 3 }), ['a', 'b', 'c']);
});

test('the link counts only the options that would find something', () => {
    const options = Object.entries({ a: 1, b: 0, c: 2, d: 3, e: 0, f: 4, g: 5, h: 6, i: 7 }).map(([value, count]) => ({ value, count }));
    const unavailable = (option) => option.count === 0;
    assert.equal(waitingOptions(options, foldedOptions(options, () => false, unavailable), unavailable), 2);
    const answered = options.map((option) => ({ ...option, count: option.value === 'c' ? 5 : 0 }));
    assert.equal(waitingOptions(answered, foldedOptions(answered, () => false, unavailable), unavailable), 0, 'nothing more to choose, no link');
});

test('one option left to choose is shown in place of the link, whatever finds nothing beside it', () => {
    assert.deepEqual(section({ a: 1, b: 0, c: 1, d: 1, e: 1, f: 1, g: 1, h: 0 }), ['a', 'c', 'd', 'e', 'f', 'g']);
});
