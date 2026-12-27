// The grid of the first screen's board (decision of 2026-12-23): the kinds of goods and, last, the whole catalog, laid
// out so that there is never a hole, whatever the number of kinds. Plain arithmetic, tested apart from the page.

/**
 * How many columns each cell takes. Every kind takes one; what the last row lacks goes to the last tile, the whole
 * catalog: it is the way out of the board and no kind, so no kind is ever larger than another.
 * @param {number} cells the kinds and the whole catalog
 * @param {number} columns two on a phone, three elsewhere
 * @returns {number[]}
 */
export function boardSpans(cells, columns = 3) {
    const spans = Array.from({ length: cells }, () => 1);
    const missing = cells ? (columns - (cells % columns)) % columns : 0;
    if (cells) spans[cells - 1] += missing;

    return spans;
}

/**
 * The cells row by row, as the browser places them.
 * @param {number[]} spans
 * @param {number} columns
 * @returns {number[][]}
 */
export function boardRows(spans, columns = 3) {
    const rows = [];
    let room = 0;
    spans.forEach((span, cell) => {
        if (span > room) {
            rows.push([]);
            room = columns;
        }
        rows.at(-1).push(cell);
        room -= span;
    });

    return rows;
}

/**
 * The way the light walks: along one row and back along the next, so the next tile stands beside the last or under it.
 * The whole catalog, the last cell, is not a kind and is passed by.
 * @param {number[]} spans
 * @param {number} columns
 * @returns {number[]}
 */
export function walkPath(spans, columns = 3) {
    return boardRows(spans, columns).flatMap((row, index) => (index % 2 ? [...row].reverse() : row)).filter((cell) => cell !== spans.length - 1);
}
