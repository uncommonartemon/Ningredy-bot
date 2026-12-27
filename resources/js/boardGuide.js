// The guide of the first screen (decision of 2026-12-23): one kind of goods is always on. Until the visitor gives a sign
// the light walks over the board by itself; from the first sign on it never moves by itself again and stands on the kind
// the visitor points at. This is the whole rule, without a clock and without the page, so a test can walk it.

/** How long the light stands on a tile before it walks on, in milliseconds. */
export const STAND = 3000;

/**
 * How long everything takes that happens when the light goes to another tile, in seconds. The light is a frame: it goes
 * out on one tile and comes on on another and never travels between them. The walk of the guide is calm, for nobody
 * asked for it; a visitor who points at a tile has the frame there at once and the kind on the stage a tenth of a second
 * later (decision of 2026-12-27).
 *   frame  the frame comes on, and goes out where it was
 *   turn   the stage's new sheet; pause: how much later it starts, so that a pointer passing by turns nothing
 *   act    how much later the drawing on the tile starts to act, and tempo: how fast it acts
 *   back   the drawing left behind goes back to its rest
 */
export const PACE = {
    walk: { frame: 0.2, turn: 0.1, pause: 0, act: 0.3, tempo: 1, back: 0.2 },
    answer: { frame: 0.06, turn: 0.08, pause: 0.02, act: 0.08, tempo: 1.8, back: 0.1 },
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
 * tile to the stage with its three products leads over other tiles, and they must not take the light on the way.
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

/** What is remembered of the pointer's way, in milliseconds, and the pace, in pixels in one, below which it is looking. */
export const TRAIL = 60;
export const LOOKING = 0.6;

/** The pointer's way with one place more: what lies further back is forgotten, but never the place before this one. */
export const trailed = (trail, at) => [...trail.filter(({ time }, index) => index === trail.length - 1 || at.time - time <= TRAIL), at];

/**
 * Whether the pointer only passes over the board to a place: it heads there, and fast. A slow one is looking at the tiles
 * it goes over, whichever way it goes, and each of them answers it at once.
 * @param {{x: number, y: number, time: number}[]} trail
 */
export function passes(trail, place) {
    if (trail.length < 2) return false;
    const [first, before, now] = [trail[0], trail.at(-2), trail.at(-1)];

    return headsFor(before, now, place) && Math.hypot(now.x - first.x, now.y - first.y) > (now.time - first.time) * LOOKING;
}
