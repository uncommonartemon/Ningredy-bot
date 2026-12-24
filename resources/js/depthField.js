// The depth behind the start page's line scene (decision of 2026-11-28): registration marks far behind everything, which
// answer the scroll slower than the page does, and the rail beside the page. The parts in flight are figures of the scene
// itself since 2026-12-24 (resources/js/lineFigures.js). Nothing here moves by itself; the scroll is the only clock.

/**
 * The registration marks: a lattice of small crosses that drifts up a little as the page is
 * scrolled, endlessly - a mark that leaves at the top is the one that comes in at the bottom.
 * @param {number} scroll pixels scrolled
 * @param {number} width the screen's width in CSS pixels
 * @param {number} height the screen's height in CSS pixels
 * @param {number} pace the lattice's pace against the page
 * @returns {{gap: number, marks: [number, number][]}}
 */
export function gridMarks(scroll, width, height, pace = 0.14) {
    const gap = Math.max(84, Math.min(width / 11, 140));
    const columns = Math.ceil(width / gap) + 1;
    const rows = Math.ceil(height / gap) + 2;
    const left = (width - (columns - 1) * gap) / 2;
    const top = -(((scroll * pace) % gap) + gap) % gap;
    const marks = [];
    for (let row = 0; row < rows; row++) {
        for (let column = 0; column < columns; column++) marks.push([left + column * gap, top + row * gap]);
    }

    return { gap, marks };
}

/**
 * Where the page's sections begin along the scroll, for the rail beside the page: a share of the
 * whole scroll for each, and which section the reader is in.
 * @param {number[]} tops each section's top in the document, in pixels
 * @param {number} max the whole length of the scroll
 * @param {number} scroll pixels scrolled
 * @returns {{ticks: number[], index: number}}
 */
export function railState(tops, max, scroll) {
    const ticks = tops.map((top) => Math.max(0, Math.min(1, max > 0 ? top / max : 0)));
    const progress = max > 0 ? scroll / max : 0;
    let index = 0;
    ticks.forEach((tick, position) => { if (progress + 0.0005 >= tick) index = position; });

    return { ticks, index };
}
