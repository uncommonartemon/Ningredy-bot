// The guide of the first screen (decision of 2026-12-23): one kind of goods is always on. Until the visitor gives a sign
// the light walks over the board by itself; from the first sign on it never moves by itself again and stands on the kind
// the visitor points at. This is the whole rule, without a clock and without the page, so a test can walk it.

/** How long the light stands on a tile before it walks on, in milliseconds. */
export const STAND = 3000;

/**
 * How long everything takes that happens when the light goes to another tile, in seconds. The walk of the guide is calm,
 * for nobody asked for it; a visitor who points at a tile is answered about twice as fast (decision of 2026-12-24): the
 * plate stands on the tile and the window beside it has turned in a fifth of a second. The order is the same in both:
 * the plate's leading edges, its trailing ones, then the window and the drawing.
 *   lead   the plate's leading edges; follow and after: its trailing edges, and how much later they start
 *   turn   the window's new sheet; pause: how much later it starts
 *   act    how much later the drawing on the tile starts to act, and tempo: how fast it acts
 *   back   the drawing left behind goes back to its rest
 */
export const PACE = {
    walk: { lead: 0.34, follow: 0.36, after: 0.13, turn: 0.36, pause: 0, act: 0.3, tempo: 1, back: 0.2 },
    answer: { lead: 0.14, follow: 0.15, after: 0.05, turn: 0.15, pause: 0.02, act: 0.12, tempo: 1.8, back: 0.1 },
};

/** The pace a guide goes at: calm until the visitor's first sign. */
export const paceOf = (guide) => (guide.led ? PACE.answer : PACE.walk);

/** @param {number[]} path the cells in the order the light visits them */
export const startGuide = (path) => ({ path, on: path[0] ?? null, by: 1, led: false });

/**
 * @param {{path: number[], on: number|null, by: number, led: boolean}} guide
 * @param {{type: 'tick'}|{type: 'sign'}|{type: 'point', cell: number}|{type: 'path', path: number[]}} event
 *   tick: the light has stood long enough; sign: the visitor did anything at all; point: the visitor pointed at a cell
 *   or reached it by the keyboard; path: the board was laid out anew (a turned phone, a resized window)
 */
export function nextGuide(guide, event) {
    if (event.type === 'point') return { ...guide, on: event.cell, led: true };
    if (event.type === 'sign') return guide.led ? guide : { ...guide, led: true };
    if (event.type === 'path') return { ...guide, path: event.path };
    if (guide.led || guide.path.length < 2) return guide;
    // To the end of the board and back the same way: the light never jumps across it.
    const at = guide.path.indexOf(guide.on);
    const by = guide.path[at + guide.by] === undefined ? -guide.by : guide.by;

    return { ...guide, by, on: guide.path[at + by] };
}

/** Whether the light is to walk on at all: not after a sign, not in a hidden tab, not for whoever asked for less motion. */
export const walks = (guide, { hidden = false, still = false } = {}) => !guide.led && !hidden && !still && guide.path.length > 1;

/**
 * Whether the pointer is on its way to a place: the step brought it nearer by most of its own length. The way from a
 * tile to the window with its three products leads over other tiles, and they must not take the light on the way.
 * @param {{x: number, y: number}} from
 * @param {{x: number, y: number}} to
 * @param {{left: number, top: number, right: number, bottom: number}|null} place
 */
export function headsFor(from, to, place) {
    if (!place) return false;
    const distance = ({ x, y }) => Math.hypot(Math.max(place.left - x, 0, x - place.right), Math.max(place.top - y, 0, y - place.bottom));
    const step = Math.hypot(to.x - from.x, to.y - from.y);

    return step > 0 && distance(from) - distance(to) > step * 0.6;
}

/**
 * How the plate of light goes from one tile to another, as insets of the board. It goes only between tiles that stand
 * side by side or one over the other: its leading edges go first and the others follow. Between any others it would
 * light the whole board on the way, so there it opens on the new tile from the side it comes from.
 * @param {{top: number, right: number, bottom: number, left: number}} from
 * @param {{top: number, right: number, bottom: number, left: number}} to
 * @param {{width: number, height: number}} board
 * @returns {{start: object, leading: string[], trailing: string[]}}
 */
export function plateMove(from, to, board) {
    const sides = ['top', 'right', 'bottom', 'left'];
    const across = { near: from.left < board.width - to.right - 1 && to.left < board.width - from.right - 1, gap: Math.max(to.left - (board.width - from.right), from.left - (board.width - to.right)) };
    const down = { near: from.top < board.height - to.bottom - 1 && to.top < board.height - from.bottom - 1, gap: Math.max(to.top - (board.height - from.bottom), from.top - (board.height - to.bottom)) };
    const beside = (across.near && down.gap <= 2) || (down.near && across.gap <= 2);
    let start = from;
    if (!beside) {
        start = to.left >= from.left ? { ...to, right: board.width - to.left } : { ...to, left: board.width - to.right };
        if (down.near === false && across.near) start = to.top >= from.top ? { ...to, bottom: board.height - to.top } : { ...to, top: board.height - to.bottom };
    }
    // An inset that shrinks is an edge going outwards.
    const leading = sides.filter((side) => to[side] < start[side]);

    return { start, leading, trailing: sides.filter((side) => !leading.includes(side)) };
}
