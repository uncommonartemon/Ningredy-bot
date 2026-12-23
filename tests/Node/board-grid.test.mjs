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

test('in three columns one missing cell widens the first tile, two widen the first and the last', () => {
    assert.deepEqual(boardSpans(12), Array(12).fill(1));
    assert.deepEqual(boardSpans(11), [2, ...Array(10).fill(1)]);
    assert.deepEqual(boardSpans(7), [2, 1, 1, 1, 1, 1, 2]);
    assert.deepEqual(boardSpans(13), [2, ...Array(11).fill(1), 2]);
    assert.deepEqual(boardSpans(0), []);
});

test('the light goes along one row and back along the next, over every kind once, and not over the whole catalog', () => {
    assert.deepEqual(boardRows(boardSpans(11)), [[0, 1], [2, 3, 4], [5, 6, 7], [8, 9, 10]]);
    assert.deepEqual(walkPath(boardSpans(11)), [0, 1, 4, 3, 2, 5, 6, 7, 9, 8]);
    for (let cells = 2; cells <= 25; cells++) {
        assert.deepEqual(walkPath(boardSpans(cells)).sort((a, b) => a - b), Array.from({ length: cells - 1 }, (_, cell) => cell));
    }
    assert.deepEqual(walkPath(boardSpans(1)), []);
});
