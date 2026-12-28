import test from 'node:test';
import assert from 'node:assert/strict';
import { boardRows, boardSpans, walkPath } from '../../resources/js/boardGrid.js';

test('the board has no hole, whatever the number of kinds, on a phone and on a wide screen', () => {
    for (const columns of [2, 3]) {
        for (let cells = 1; cells <= 25; cells++) {
            const spans = boardSpans(cells, columns);
            assert.equal(spans.length, cells);
            for (const row of boardRows(spans, columns)) {
                assert.equal(row.reduce((sum, cell) => sum + spans[cell], 0), columns, `${cells} cells in ${columns} columns: ${spans}`);
            }
        }
    }
});

test('every kind is one size, and the whole catalog, the last tile, takes what is left of its row', () => {
    for (const columns of [2, 3]) {
        for (let kinds = 1; kinds <= 14; kinds++) {
            const spans = boardSpans(kinds + 1, columns);
            assert.deepEqual(spans.slice(0, -1), Array(kinds).fill(1), `${kinds} kinds in ${columns} columns`);
            assert.equal(spans.at(-1), columns - (kinds % columns), `${kinds} kinds in ${columns} columns`);
        }
    }
    assert.deepEqual(boardSpans(0), []);
});

test('the light goes along one row and back along the next, over every kind once, and not over the whole catalog', () => {
    assert.deepEqual(boardRows(boardSpans(11)), [[0, 1, 2], [3, 4, 5], [6, 7, 8], [9, 10]]);
    assert.deepEqual(walkPath(boardSpans(11)), [0, 1, 2, 5, 4, 3, 6, 7, 8, 9]);
    for (let cells = 2; cells <= 25; cells++) {
        assert.deepEqual(walkPath(boardSpans(cells)).sort((a, b) => a - b), Array.from({ length: cells - 1 }, (_, cell) => cell));
    }
    assert.deepEqual(walkPath(boardSpans(1)), []);
});
