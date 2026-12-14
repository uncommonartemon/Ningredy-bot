// A laptop drawn as lines in space, for the start page's background. The page's scroll opens
// its lid, takes it apart into layers (lid, keyboard deck, board with its parts, bottom plate)
// and puts it back together. No 3D library: the drawing is about fourteen hundred line segments
// and one perspective projection, cheap enough to redraw on every scroll frame. The lines are
// those of a solid model of a 14-inch laptop (resources/models/laptop.sculta, decision of
// 2026-12-14), which scripts/models-to-lines.mjs turns into resources/js/modelLines.js.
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

// The box round some segments: its least corner and its greatest.
const boxOf = (segments) => {
    const ends = segments.flat();
    return [Math.min, Math.max].map((pick) => [0, 1, 2].map((axis) => pick(...ends.map((end) => end[axis]))));
};

/**
 * How each part of the model is drawn: its tone, its strength while the laptop is whole, and the
 * strength it gains as it is taken apart. What shapes the laptop is drawn firmly; what lies inside
 * it shows only when it opens up, the parts the shop sells in the accent; small detail is fainter
 * than the outline it sits in, so the drawing keeps its shape from afar.
 */
export const STYLE = {
    lid__shell: ['accent', 0.95, 0],
    lid__screen: ['accent', 0.95, 0],
    lid__camera: ['accent', 0.5, 0],
    lid__hinges: ['line', 0.6, 0],
    deck__case: ['line', 0.8, 0],
    deck__keys: ['line', 0.7, 0],
    deck__trackpad: ['line', 0.65, 0],
    deck__grilles: ['line', 0.35, 0],
    deck__ports: ['line', 0.5, 0],
    board__pcb: ['line', 0.35, 0.4],
    board__ssd: ['accent', 0, 1],
    board__ram: ['accent', 0, 1],
    board__cpu: ['accent', 0, 1],
    board__chips: ['line', 0, 0.5],
    board__cooler: ['line', 0, 0.7],
    board__fan: ['line', 0, 0.7],
    board__impeller: ['line', 0, 0.45],
    board__battery: ['line', 0, 0.7],
    bottom__plate: ['line', 0.7, 0],
    bottom__feet: ['line', 0, 0.5],
    bottom__vents: ['line', 0, 0.45],
    bottom__screws: ['line', 0, 0.45],
};

// The model's parts, read once: each with its layer (the first word of its name) and its lines.
const PARTS = Object.entries(LAPTOP).map(([name, drawing]) => {
    const [tone, whole, apartGain] = STYLE[name] ?? ['line', 0, 0.5];
    return { name, layer: name.split('__')[0], segments: wireOf(drawing), tone, whole, apartGain };
});
const part = (name) => PARTS.find((item) => item.name === name);

// The lid turns on the axis its hinge barrels share; the page reads the axis from them.
const [hingeLow, hingeHigh] = boxOf(part('lid__hinges').segments);
const AXIS_Y = (hingeLow[1] + hingeHigh[1]) / 2;
const AXIS_Z = (hingeLow[2] + hingeHigh[2]) / 2;

// The lid's inner face and the screen set into it, by their corners the way someone sitting at the
// laptop reads them: top left, top right, bottom right, bottom left. The closed lid's free edge,
// the top of the open screen, is its front edge.
const cornersOf = (segments) => {
    const [[x0, y0, z0], [x1, , z1]] = boxOf(segments);
    return [[x0, y0, z1], [x1, y0, z1], [x1, y0, z0], [x0, y0, z0]];
};
const LID_FACE = cornersOf(part('lid__shell').segments);
const SCREEN = cornersOf(part('lid__screen').segments);

// The part names the exploded view shows, at the top of the part they name.
const LABELS = [['SSD', 'board__ssd'], ['RAM', 'board__ram'], ['CPU', 'board__cpu']].map(([text, name]) => {
    const [low, high] = boxOf(part(name).segments);
    return { text, at: [(low[0] + high[0]) / 2, high[1], (low[2] + high[2]) / 2] };
});

// How far the lid is open, in radians, and how far the laptop is taken apart: both held in their range.
const lidAngle = (open) => (Math.max(0, Math.min(open, 135)) * Math.PI) / 180;
const apart = (explode) => Math.max(0, Math.min(explode, 1));
// Taken apart, the layers move away from each other: the deck rises, the board drops, the bottom
// plate drops farther, and the lid rises off the body and moves back a little.
const BOARD_DROP = 0.42;
const BOTTOM_DROP = 1.05;
const DECK_RISE = 0.42;
const LID_RISE = 1.0;
const LID_BACK = -0.25;

// A point of the lid with the lid open by the angle and the laptop taken apart by e.
const onLid = ([x, y, z], cos, sin, e) => {
    const across = y - AXIS_Y;
    const along = z - AXIS_Z;
    return [x, AXIS_Y + across * cos + along * sin + e * LID_RISE, AXIS_Z + along * cos - across * sin + e * LID_BACK];
};

// The page draws one pose many times over (the laptop turns, fades and follows the pointer while
// its lid and its layers stay put): the lines of the last pose are kept and given again.
let last = { angle: NaN, e: NaN, result: null };

/**
 * The laptop's lines for a pose. The same pose twice gives the same object: read it, do not change it.
 * @param {number} open lid angle in degrees: 0 closed, about 105 in use
 * @param {number} explode 0 assembled, 1 taken apart
 * @returns {{segments: {a: number[], b: number[], tone: string, alpha: number}[], labels: {text: string, at: number[], alpha: number}[]}}
 */
export function laptopLines(open, explode) {
    const angle = lidAngle(open);
    const e = apart(explode);
    if (angle === last.angle && e === last.e) return last.result;
    const cos = Math.cos(angle);
    const sin = Math.sin(angle);
    // How much of the inside shows: all of it once the layers are a little apart.
    const shown = Math.min(1, e * 1.6);
    const lift = { deck: e * DECK_RISE, board: -e * BOARD_DROP, bottom: -e * BOTTOM_DROP };
    const segments = [];
    for (const { layer, segments: lines, tone, whole, apartGain } of PARTS) {
        const alpha = whole + shown * apartGain;
        if (layer === 'lid') {
            for (const [a, b] of lines) segments.push({ a: onLid(a, cos, sin, e), b: onLid(b, cos, sin, e), tone, alpha });
            continue;
        }
        const dy = lift[layer] ?? 0;
        for (const [a, b] of lines) segments.push({ a: [a[0], a[1] + dy, a[2]], b: [b[0], b[1] + dy, b[2]], tone, alpha });
    }

    const result = {
        segments,
        labels: LABELS.map(({ text, at }) => ({ text, at: [at[0], at[1] + lift.board, at[2]], alpha: Math.max(0, (e - 0.45) / 0.55) })),
    };
    last = { angle, e, result };

    return result;
}

const onLidCorners = (corners, open, explode) => {
    const angle = lidAngle(open);
    const e = apart(explode);

    return corners.map((corner) => onLid(corner, Math.cos(angle), Math.sin(angle), e));
};

/**
 * The four corners of the laptop's screen for a pose, in the laptop's space: top left, top right,
 * bottom right, bottom left, as someone sitting at the laptop reads the screen. The start page lays
 * its showcase onto them (decision of 2026-12-05).
 * @param {number} open lid angle in degrees
 * @param {number} explode 0 assembled, 1 taken apart
 * @returns {number[][]}
 */
export const screenCorners = (open, explode = 0) => onLidCorners(SCREEN, open, explode);

/**
 * The four corners of the lid's inner face, in the same order: the screen with its frame. The
 * start page stands the laptop by them, so the whole lid stays inside the room it is given.
 * @param {number} open lid angle in degrees
 * @param {number} explode 0 assembled, 1 taken apart
 * @returns {number[][]}
 */
export const lidCorners = (open, explode = 0) => onLidCorners(LID_FACE, open, explode);

/**
 * A view's projection as a function of a point, its turn worked out once: for drawing many points
 * seen the same way. The answer can be written into an array the caller keeps, so that thousands
 * of points a frame leave nothing behind to collect.
 * @param {{yaw: number, pitch: number, size: number, cx: number, cy: number}} view size in pixels per unit at the origin
 * @returns {(point: number[], into?: number[]) => number[]} x, y and depth (larger is farther)
 */
export function projector(view) {
    const cosYaw = Math.cos(view.yaw);
    const sinYaw = Math.sin(view.yaw);
    const cosPitch = Math.cos(view.pitch);
    const sinPitch = Math.sin(view.pitch);
    const camera = 9;

    return (point, into = [0, 0, 0]) => {
        const x1 = point[0] * cosYaw + point[2] * sinYaw;
        const z1 = -point[0] * sinYaw + point[2] * cosYaw;
        const y1 = point[1] * cosPitch - z1 * sinPitch;
        const z2 = point[1] * sinPitch + z1 * cosPitch;
        const scale = (camera / (camera - z2)) * view.size;
        into[0] = view.cx + x1 * scale;
        into[1] = view.cy - y1 * scale;
        into[2] = -z2;

        return into;
    };
}

/**
 * A point in the laptop's space onto the screen, as an eye before the laptop and above it sees it:
 * the front edge, where the hands are, is the nearest and the largest. (Until 2026-12-05 the far
 * side was drawn larger; a wire drawing forgives that, a lit screen with a photo on it does not.)
 * @param {number[]} point
 * @param {{yaw: number, pitch: number, size: number, cx: number, cy: number}} view size in pixels per unit at the origin
 * @returns {[number, number, number]} x, y and depth (larger is farther)
 */
export const project = (point, view) => projector(view)(point);
