/**
 * How far something is to move along one axis to stand inside its window; 0 when it does already. Something longer than
 * the window shows its beginning.
 */
export const shiftIntoSight = (start, end, from, to) => {
    if (start < from || end - start > to - from) return from - start;

    return end > to ? to - end : 0;
};

/**
 * Scrolls the list, and nothing around it, until the row stands in the part of the list that is on the screen. Without a
 * glide: a highlight moved by a held key is where the visitor looks at once.
 */
export const showRow = (list, row) => {
    const frame = list.getBoundingClientRect();
    const box = row.getBoundingClientRect();
    list.scrollTop -= shiftIntoSight(box.top, box.bottom, Math.max(frame.top, 0), Math.min(frame.bottom, window.innerHeight));
};
