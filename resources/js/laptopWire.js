// A laptop drawn as lines in space, the first and the last figure of the start page's line scene. The page's scroll takes it
// apart part by part and puts it back together (resources/js/lineShow.js says when). No 3D library: the drawing is about two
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

/**
 * How far a layer goes on once every layer hangs free (decision of 2026-12-24): along the machine's width, and how far it turns
 * about the upright axis. On a wide window this makes a fan of the stack, which fills the window better than a column.
 */
const AWAY = { lid: [-1.5, -0.34], deck: [-0.75, -0.16], board: [0.15, 0.08], cells: [0.95, 0.24], bottom: [1.65, 0.42] };
/** How much of its rise a layer gives back in the fan: side by side the layers need less room between them. */
const FLATTER = 0.36;

/**
 * The parts that leave their layer and fly round the machine once it is apart.
 *   to     how far, in units of 100 mm: across, up, and toward the eye
 *   turn   how far it turns on its own axes on the way, in radians
 *   during from which to which share of the flight it is on its way
 */
const FLIGHT = {
    board__ram: { to: [-1.7, 0.1, 2.5], turn: [1.1, 0.7, -0.5], during: [0, 0.75] },
    board__ram2: { to: [-1.5, 0.35, -2.2], turn: [0.9, -0.8, 0.6], during: [0.1, 0.85] },
    board__ssd: { to: [-2.7, 0.2, 0.7], turn: [0.8, 1.2, 0.5], during: [0.05, 0.8] },
    board__wifi: { to: [-2.3, -0.1, -0.9], turn: [1.3, -0.9, 0.4], during: [0.25, 1] },
    board__cpu: { to: [1.6, 0.05, 2.7], turn: [1, -0.7, 0.4], during: [0.15, 0.9] },
    board__fan: { to: [2.1, 0.25, 0.5], turn: [0.9, 0.5, -0.5], during: [0.05, 0.85] },
    board__impeller: { to: [2.5, 0.75, 1], turn: [0.9, 2.4, -0.5], during: [0, 0.8] },
};
// It turns only after this share of its way: by then it is clear of the layers over it and under it.
const TURNS_AT = 0.45;

const clamp = (value, low, high) => Math.max(low, Math.min(value, high));
/** From 0 to 1 between two values, without a jerk at either end. */
export const eased = (value, [from, to]) => {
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

/** Turns points about their own middle and then moves them, in place. */
export const turnAbout = (moved, from, to, [mx, my, mz], [rx, ry, rz], [x, y, z], scale = 1) => {
    const [cx, sx, cy, sy, cz, sz] = [Math.cos(rx), Math.sin(rx), Math.cos(ry), Math.sin(ry), Math.cos(rz), Math.sin(rz)];
    for (let index = from; index < to; index += 3) {
        const px = (moved[index] - mx) * scale;
        const py = (moved[index + 1] - my) * scale;
        const pz = (moved[index + 2] - mz) * scale;
        // About the upright axis, then toward the eye, then in the plane of the window.
        const ax = px * cy + pz * sy;
        const az = pz * cy - px * sy;
        const by = py * cx - az * sx;
        moved[index + 2] = py * sx + az * cx + mz + z;
        moved[index] = ax * cz - by * sz + mx + x;
        moved[index + 1] = ax * sz + by * cz + my + y;
    }
};

// A key cap and a screw are pieces of one part, each flying by itself: the points of a piece stand together in the model.
const piecesOf = (points, reach) => {
    const pieces = [];
    for (let index = 0; index < points.length; index += 3) {
        const near = pieces.find((piece) => Math.hypot(points[index] - piece.x, points[index + 2] - piece.z) < reach);
        if (near) near.at.push(index);
        else pieces.push({ x: points[index], z: points[index + 2], at: [index] });
    }

    return pieces;
};
const linkedPieces = (points, edges) => {
    const owner = Array.from({ length: points.length / 3 }, (_, index) => index);
    const root = (index) => { let at = index; while (owner[at] !== at) at = owner[at]; return at; };
    for (let index = 0; index < edges.length; index += 2) owner[root(edges[index])] = root(edges[index + 1]);
    const pieces = new Map();
    owner.forEach((_, index) => {
        const key = root(index);
        if (!pieces.has(key)) pieces.set(key, { at: [] });
        pieces.get(key).at.push(index * 3);
    });

    return [...pieces.values()].map((piece) => {
        const mean = (axis) => piece.at.reduce((sum, at) => sum + points[at + axis], 0) / piece.at.length;
        return { ...piece, x: mean(0), z: mean(2) };
    });
};

// The lid turns on the axis its hinge barrels share; the page reads the axis from them.
const barrels = LAPTOP.lid__hinges.points.map((value) => value / 1000);
const AXIS_Y = middle(barrels, 1);
const AXIS_Z = middle(barrels, 2);
const layerOf = (name) => (name.startsWith('lid') ? 'lid' : name.startsWith('deck') ? 'deck' : name.startsWith('bottom') ? 'bottom' : /battery|speakers/.test(name) ? 'cells' : 'board');

const move = (part, { cos, sin, explode, spread, flung }) => {
    const { points, moved } = part;
    const gone = eased(explode, part.leaves);
    const rise = gone * part.rise;
    part.moving = 4 * gone * (1 - gone);
    part.alpha = part.whole + (part.apart - part.whole) * (part.whole > 0 ? gone : eased(explode, SEEN));
    // Back at no turn the points stand exactly where the model has them.
    moved.set(points);
    if (part.lid) {
        const out = gone * (part.out ?? 0);
        for (let index = 0; index < points.length; index += 3) {
            const across = points[index + 1] - out - AXIS_Y;
            const along = points[index + 2] - AXIS_Z;
            moved[index + 1] = AXIS_Y + across * cos + along * sin + rise;
            moved[index + 2] = AXIS_Z + along * cos - across * sin;
        }
    } else {
        if (gone && part.spin) turnAbout(moved, 0, moved.length, [part.middle[0], 0, part.middle[2]], [0, gone * part.spin, 0], [0, 0, 0]);
        for (let index = 1; index < points.length; index += 3) moved[index] += rise;
    }
    if (spread) {
        const [drift, twist] = AWAY[part.layer];
        turnAbout(moved, 0, moved.length, [0, 0, 0], [0, twist * spread, 0], [drift * spread, -FLATTER * spread * rise, 0]);
    }
    if (!flung) return;
    if (part.flight) {
        const { to, turn, during } = part.flight;
        const way = eased(flung, during);
        const spin = eased(way, [TURNS_AT, 1]) + Math.max(0, flung - 1);
        const middleNow = [0, 1, 2].map((axis) => middle(moved, axis));
        // Past the end of its way a part goes on slowly in the same direction, so it never hangs dead in the air.
        const far = way + Math.max(0, flung - 1) * 0.35;
        turnAbout(moved, 0, moved.length, middleNow, turn.map((angle) => angle * spin), to.map((value) => value * far));
        part.moving = Math.max(part.moving, 4 * way * (1 - way));
    }
    if (part.pieces) {
        for (const piece of part.pieces) {
            const way = eased(flung, piece.during);
            if (!way) continue;
            for (const at of piece.at) {
                const dx = points[at] - piece.x;
                const tilt = way * piece.tilt;
                moved[at] += piece.away[0] * way - dx * (1 - Math.cos(tilt));
                moved[at + 1] += piece.away[1] * way + dx * Math.sin(tilt);
                moved[at + 2] += piece.away[2] * way;
            }
        }
    }
};

const flights = (name, points, edges) => {
    // The key caps rise off the deck in a wave from its left to its right; the screws go down and apart.
    if (name === 'deck__keys') {
        return linkedPieces(points, edges).map((piece, index) => {
            const from = 0.4 * ((piece.x + 1.6) / 3.2);
            const loose = ((index * 37) % 11) / 10;
            return { ...piece, during: [from, from + 0.55], away: [piece.x * 0.16, 0.22 + 0.5 * loose, piece.z * 0.1], tilt: (loose - 0.5) * 1.3 };
        });
    }
    if (name === 'bottom__screws') return piecesOf(points, 0.12).map((piece) => ({ ...piece, during: [0, 0.8], away: [piece.x * 0.34, -0.22, piece.z * 0.34], tilt: 0 }));

    return null;
};

/**
 * A laptop to pose: some of the model's parts, or all of them. Each has its own arrays, written over by its next pose, so a
 * frame of the scroll makes nothing anew; two figures of one frame need a laptop each.
 * @param {(name: string, plan: object) => boolean} keep
 * @returns {{parts: object[], pose: (state: {open?: number, explode?: number, spread?: number, flung?: number}) => object[]}}
 *   open: the lid's angle in degrees, 0 closed, about 105 in use; explode: 0 assembled, 1 apart; spread: how far the stack
 *   is a fan; flung: how far the loose parts have flown, a little over 1 while they drift on
 */
export function laptop(keep = () => true) {
    const parts = Object.entries(PLAN).filter(([name, plan]) => keep(name, plan)).map(([name, plan]) => {
        const points = Float64Array.from(LAPTOP[name].points, (value) => value / 1000);
        const edges = Uint16Array.from(LAPTOP[name].edges);

        return { ...plan, name, layer: layerOf(name), lid: name.startsWith('lid__'), edges, points, moved: points.slice(), middle: [0, 1, 2].map((axis) => middle(points, axis)),
            flight: FLIGHT[name], pieces: flights(name, points, edges), alpha: plan.whole, moving: 0 };
    });
    const pose = ({ open = 0, explode = 0, spread = 0, flung = 0 }) => {
        const angle = (clamp(open, 0, 135) * Math.PI) / 180;
        const state = { cos: Math.cos(angle), sin: Math.sin(angle), explode: clamp(explode, 0, 1), spread: clamp(spread, 0, 1), flung: clamp(flung, 0, 2) };
        for (const part of parts) move(part, state);

        return parts;
    };

    return { parts, pose };
}

/**
 * A view's projection as a function of a point, its turn worked out once: for drawing many points seen the same way, as
 * an eye before the laptop and above it sees them - the front edge, where the hands are, is the nearest and the largest.
 * The answer is written into an array the caller keeps, so that thousands of points a frame leave nothing to collect.
 * Nothing comes nearer to the eye than a third of its distance: a part that flies at it grows, and never turns inside out.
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
        const scale = (camera / Math.max(camera / 3, camera - z2)) * view.size;
        into[to] = view.cx + x1 * scale;
        into[to + 1] = view.cy - y1 * scale;
        into[to + 2] = -z2;
    };
}
