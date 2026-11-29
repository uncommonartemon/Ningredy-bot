// What the header does for a scroll position (decision of 2026-11-30): at the top it stands open;
// further down it is compact; a real move down sends it away and any real move up brings it back.
// A real move is more than a tremble of the wheel: the distance travelled in one direction counts,
// and it starts over when the direction turns.

const LEAVES_AFTER = 48; // pixels down in a row before it leaves
const RETURNS_AFTER = 24; // pixels up in a row before it returns
const ALWAYS_THERE = 120; // this near the top it never leaves
const COMPACT_FROM = 24;

/**
 * @param {{y: number, travel: number, hidden: boolean}} state the state after the previous position
 * @param {number} y pixels scrolled now
 * @param {number} max the whole length of the scroll
 * @returns {{y: number, travel: number, hidden: boolean, compact: boolean, progress: number}}
 */
export function nextHeaderState(state, y, max) {
    const delta = y - state.y;
    const sameWay = delta === 0 || state.travel === 0 || Math.sign(delta) === Math.sign(state.travel);
    const travel = sameWay ? state.travel + delta : delta;
    let hidden = state.hidden;
    if (y <= ALWAYS_THERE) hidden = false;
    else if (travel > LEAVES_AFTER) hidden = true;
    else if (travel < -RETURNS_AFTER) hidden = false;

    return { y, travel, hidden, compact: y > COMPACT_FROM, progress: max > 0 ? Math.min(1, Math.max(0, y / max)) : 0 };
}
