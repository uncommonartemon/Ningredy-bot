// A laptop drawn as lines in space, for the start page's background. The page's scroll opens its lid, takes it apart
// part by part and puts it back together (resources/js/laptopShow.js says when). No 3D library: the drawing is about two
// thousand line segments and one perspective projection, cheap enough to redraw on every scroll frame. The lines are
// those of a solid model of a 14-inch laptop (resources/models/laptop.sculta, decision of 2026-12-14), which
// scripts/models-to-lines.mjs turns into resources/js/modelLines.js.
import { LAPTOP } from './modelLines.js';

/**
 * A generated drawing as segments, each a pair of points in the drawing's own units.
 * @param {{points: number[], edges: number[]}} drawing points in whole thousandths of a unit
 * @returns {number[][][]}
 */
export function wireOf({ points, edges }) {
    const point = (index) => [points[index * 3] / 1000, points[index * 3 + 1] / 1000, points[index * 3 + 2] / 1000];
    const segments = [];
    for (let index = 0; index < edges.length; index += 2) segments.push([point(edges[index]), point(edges[index + 1])]);

    return segments;
}

/**
 * How each part of the model is drawn and how it leaves (decision of 2026-12-24).
 *   tone    the parts the shop sells and the lid are in the accent, the rest in the plain line
 *   whole   its strength while the laptop is assembled, and apart: once it has been taken apart. What shapes the laptop is
 *           drawn firmly from the start; what lies inside shows as the deck comes off it.
 *   leaves  its turn: from which to which share of the taking apart it is on its way. The lid goes first, then the
 *           keyboard deck, then the cooling; the screws let the bottom plate go, and the memory, the drive, the processor and
 *           the battery come last. A part never passes through one that is in its way: what lies outside it goes before it.
 *   rise    how far up it goes, in units of 100 mm; below zero it drops
 *   out     for a part of the lid: how far it comes out of the lid toward the eye
 *   spin    how far it turns about its own upright axis on the way, in radians
 *   fine    detail a narrow screen does without: there the drawing is small, and a phone draws it on every frame
 */
const SHELL = { leaves: [0, 0.3], rise: 1.5 };
const DISPLAY = { leaves: [0.12, 0.4], rise: 1.5, out: 0.46 };
const DECK = { leaves: [0.16, 0.46], rise: 1.2 };
const PLATE = { leaves: [0.5, 0.78], rise: -1.3 };
const COOLING = { leaves: [0.38, 0.62], rise: 0.4 };
export const PLAN = {
    lid__shell: { tone: 'accent', whole: 0.95, apart: 0.8, ...SHELL },
    lid__camera: { tone: 'accent', whole: 0.5, apart: 0.5, ...DISPLAY },
    lid__screen: { tone: 'accent', whole: 0.95, apart: 0.8, ...DISPLAY },
    lid__glint: { tone: 'line', whole: 0.5, apart: 0.5, ...DISPLAY },
    lid__panel: { tone: 'line', whole: 0, apart: 0.7, ...DISPLAY },
    lid__hinges: { tone: 'line', whole: 0.6, apart: 0.8, ...SHELL },
    deck__keys: { tone: 'line', whole: 0.7, apart: 0.75, leaves: [0.16, 0.46], rise: 1.44 },
    deck__case: { tone: 'line', whole: 0.8, apart: 0.95, ...DECK },
    deck__trackpad: { tone: 'line', whole: 0.65, apart: 0.75, ...DECK },
    deck__hinges: { tone: 'line', whole: 0, apart: 0.45, ...DECK, fine: true },
    deck__grilles: { tone: 'line', whole: 0.35, apart: 0.4, ...DECK, fine: true },
    deck__ports: { tone: 'line', whole: 0.5, apart: 0.5, ...DECK, fine: true },
    board__pipes: { tone: 'line', whole: 0, apart: 0.95, ...COOLING },
    board__fins: { tone: 'line', whole: 0, apart: 0.7, ...COOLING },
    board__cooler: { tone: 'line', whole: 0, apart: 0.8, ...COOLING },
    board__fan: { tone: 'line', whole: 0, apart: 0.9, leaves: [0.44, 0.68], rise: 0.2 },
    board__impeller: { tone: 'line', whole: 0, apart: 0.75, leaves: [0.44, 0.72], rise: 0.36, spin: 4.2 },
    board__ram: { tone: 'accent', whole: 0, apart: 1, leaves: [0.48, 0.7], rise: 0.3 },
    board__ram2: { tone: 'accent', whole: 0, apart: 1, leaves: [0.52, 0.74], rise: 0.3 },
    board__ssd: { tone: 'accent', whole: 0, apart: 1, leaves: [0.56, 0.78], rise: 0.3 },
    board__wifi: { tone: 'line', whole: 0, apart: 0.6, leaves: [0.58, 0.8], rise: 0.18, fine: true },
    board__cpu: { tone: 'accent', whole: 0, apart: 1, leaves: [0.6, 0.82], rise: 0.12 },
    board__pcb: { tone: 'line', whole: 0.35, apart: 0.9, leaves: [0.38, 0.6], rise: 0 },
    board__chips: { tone: 'line', whole: 0, apart: 0.5, leaves: [0.38, 0.6], rise: 0, fine: true },
    board__slots: { tone: 'line', whole: 0, apart: 0.5, leaves: [0.38, 0.6], rise: 0, fine: true },
    board__battery: { tone: 'line', whole: 0, apart: 0.9, leaves: [0.66, 0.96], rise: -0.5 },
    board__speakers: { tone: 'line', whole: 0, apart: 0.7, leaves: [0.7, 1], rise: -0.5 },
    bottom__plate: { tone: 'line', whole: 0.7, apart: 0.95, ...PLATE },
    bottom__feet: { tone: 'line', whole: 0, apart: 0.5, ...PLATE, fine: true },
    bottom__vents: { tone: 'line', whole: 0, apart: 0.5, ...PLATE, fine: true },
    bottom__screws: { tone: 'accent', whole: 0, apart: 0.7, leaves: [0.46, 0.76], rise: -1.72 },
};

// The inside of the laptop is seen while the deck comes off it.
const SEEN = [0.14, 0.4];

const clamp = (value, low, high) => Math.max(low, Math.min(value, high));
/** From 0 to 1 between two values, without a jerk at either end. */
const eased = (value, [from, to]) => {
    const share = clamp((value - from) / (to - from), 0, 1);

    return share * share * (3 - 2 * share);
};

const middle = (points, axis) => {
    let low = Infinity;
    let high = -Infinity;
    for (let index = axis; index < points.length; index += 3) {
        low = Math.min(low, points[index]);
        high = Math.max(high, points[index]);
    }

    return (low + high) / 2;
};

// The model's parts, read once. A point many lines share is moved and projected once, and the place it is moved to is
// kept between frames, so a frame of the scroll makes nothing anew.
const PARTS = Object.entries(PLAN).map(([name, plan]) => {
    const points = Float64Array.from(LAPTOP[name].points, (value) => value / 1000);

    return { ...plan, name, lid: name.startsWith('lid__'), edges: Uint16Array.from(LAPTOP[name].edges), points, moved: points.slice(), middle: [middle(points, 0), middle(points, 2)], alpha: plan.whole };
});
const PLAIN = PARTS.filter((part) => !part.fine);

// The lid turns on the axis its hinge barrels share; the page reads the axis from them.
const barrels = PARTS.find((part) => part.name === 'lid__hinges').points;
const AXIS_Y = middle(barrels, 1);
const AXIS_Z = middle(barrels, 2);

const move = (part, cos, sin, explode) => {
    const { points, moved } = part;
    const gone = eased(explode, part.leaves);
    const rise = gone * part.rise;
    part.alpha = part.whole + (part.apart - part.whole) * (part.whole > 0 ? gone : eased(explode, SEEN));
    if (part.lid) {
        const out = gone * (part.out ?? 0);
        for (let index = 0; index < points.length; index += 3) {
            const across = points[index + 1] - out - AXIS_Y;
            const along = points[index + 2] - AXIS_Z;
            moved[index + 1] = AXIS_Y + across * cos + along * sin + rise;
            moved[index + 2] = AXIS_Z + along * cos - across * sin;
        }

        return;
    }
    const turn = gone * (part.spin ?? 0);
    if (turn) {
        const [x, z] = part.middle;
        const c = Math.cos(turn);
        const s = Math.sin(turn);
        for (let index = 0; index < points.length; index += 3) {
            const dx = points[index] - x;
            const dz = points[index + 2] - z;
            moved[index] = x + dx * c + dz * s;
            moved[index + 1] = points[index + 1] + rise;
            moved[index + 2] = z + dz * c - dx * s;
        }

        return;
    }
    // Back at no turn the points stand exactly where the model has them.
    moved.set(points);
    for (let index = 1; index < points.length; index += 3) moved[index] += rise;
};

// The page draws one pose many times over (the laptop turns, fades and follows the pointer while its parts stay put):
// what was moved for the last pose stands until another is asked for.
let last = { open: NaN, explode: NaN };

/**
 * The laptop's parts for a pose, each with its points moved to their places. The arrays belong to the drawing and are
 * written over by the next pose: read them, do not keep them.
 * @param {number} open lid angle in degrees: 0 closed, about 105 in use
 * @param {number} explode 0 assembled, 1 taken apart
 * @param {boolean} plain without the fine detail, for a narrow screen
 * @returns {{name: string, tone: string, alpha: number, moved: Float64Array, edges: Uint16Array}[]}
 */
export function laptopParts(open, explode, plain = false) {
    const degrees = clamp(open, 0, 135);
    const apart = clamp(explode, 0, 1);
    if (degrees !== last.open || apart !== last.explode) {
        const angle = (degrees * Math.PI) / 180;
        for (const part of PARTS) move(part, Math.cos(angle), Math.sin(angle), apart);
        last = { open: degrees, explode: apart };
    }

    return plain ? PLAIN : PARTS;
}

/**
 * A view's projection as a function of a point, its turn worked out once: for drawing many points seen the same way, as
 * an eye before the laptop and above it sees them - the front edge, where the hands are, is the nearest and the largest.
 * The answer is written into an array the caller keeps, so that thousands of points a frame leave nothing to collect.
 * @param {{yaw: number, pitch: number, size: number, cx: number, cy: number}} view size in pixels per unit at the origin
 * @returns {(points: ArrayLike<number>, at: number, into: number[]|Float64Array, to: number) => void} takes the three
 *   numbers of a point standing in `points` from `at`, and writes x, y and depth (larger is farther) from `to`
 */
export function projector(view) {
    const cosYaw = Math.cos(view.yaw);
    const sinYaw = Math.sin(view.yaw);
    const cosPitch = Math.cos(view.pitch);
    const sinPitch = Math.sin(view.pitch);
    const camera = 9;

    return (points, at, into, to) => {
        const y = points[at + 1];
        const x1 = points[at] * cosYaw + points[at + 2] * sinYaw;
        const z1 = points[at + 2] * cosYaw - points[at] * sinYaw;
        const y1 = y * cosPitch - z1 * sinPitch;
        const z2 = y * sinPitch + z1 * cosPitch;
        const scale = (camera / (camera - z2)) * view.size;
        into[to] = view.cx + x1 * scale;
        into[to + 1] = view.cy - y1 * scale;
        into[to + 2] = -z2;
    };
}

/**
 * Where the laptop's centre stands and how large it is drawn to fill a room of the window as far as it can.
 * @param {{open: number, explode: number, yaw: number, pitch: number}} stance
 * @param {{left: number, top: number, width: number, height: number}} room
 * @returns {{cx: number, cy: number, size: number}} pixels, and pixels per unit
 */
export function fitIn(stance, room) {
    const see = projector({ yaw: stance.yaw, pitch: stance.pitch, size: 1, cx: 0, cy: 0 });
    const spot = [0, 0, 0];
    const box = [Infinity, Infinity, -Infinity, -Infinity];
    for (const { moved } of laptopParts(stance.open, stance.explode)) {
        for (let index = 0; index < moved.length; index += 3) {
            see(moved, index, spot, 0);
            box[0] = Math.min(box[0], spot[0]);
            box[1] = Math.min(box[1], spot[1]);
            box[2] = Math.max(box[2], spot[0]);
            box[3] = Math.max(box[3], spot[1]);
        }
    }
    const size = Math.max(0, Math.min(room.width / (box[2] - box[0]), room.height / (box[3] - box[1])));

    return { cx: room.left + room.width / 2 - ((box[0] + box[2]) / 2) * size, cy: room.top + room.height / 2 - ((box[1] + box[3]) / 2) * size, size };
}
