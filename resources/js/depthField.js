// The depth behind the start page (decision of 2026-11-28). Two layers share the laptop's canvas:
// registration marks far behind everything, and loose parts in flight - a memory module, a drive,
// a processor, a fan, a screw, a key, a battery - drawn in the laptop's own lines. Each answers
// the scroll at its own pace: what is far moves slower than the page, what is near passes it.
// Nothing here moves by itself; the scroll is the only clock.
import { flat, ring, slab } from './laptopWire.js';

const blade = (index, count) => {
    const from = (index / count) * Math.PI * 2;
    const to = from + 0.5;
    return [[Math.cos(from) * 0.2, 0, Math.sin(from) * 0.2], [Math.cos(to) * 0.7, 0, Math.sin(to) * 0.7]];
};

// Each part in its own space, about two and a half units across, lying flat like the laptop.
export const MODELS = {
    // A memory module: the board, eight chips, the row of contacts and the key notch.
    ram: [
        ...slab(-1.4, -0.3, 1.4, 0.3, -0.025, 0.025),
        ...Array.from({ length: 8 }, (_, chip) => flat(-1.26 + chip * 0.33, -0.2, -1.02 + chip * 0.33, 0.1, 0.025)).flat(),
        ...flat(-1.34, 0.2, 1.34, 0.27, 0.025),
        [[0.2, 0.025, 0.2], [0.2, 0.025, 0.3]],
    ],
    // An M.2 drive: the board, the controller, two memory chips, the screw notch and the contacts.
    ssd: [
        ...slab(-1.1, -0.3, 1.1, 0.3, -0.02, 0.02),
        ...flat(-0.95, -0.2, -0.45, 0.2, 0.02),
        ...flat(-0.3, -0.2, 0.2, 0.2, 0.02),
        ...flat(0.32, -0.2, 0.72, 0.2, 0.02),
        ...ring(1.1, 0, 0.09, 0.02, 10),
        ...flat(-1.1, -0.26, -1.02, 0.26, 0.02),
    ],
    // A processor: the package, its lid, the corner mark and a row of pins on two sides.
    cpu: [
        ...slab(-0.62, -0.62, 0.62, 0.62, -0.04, 0.04),
        ...slab(-0.44, -0.44, 0.44, 0.44, 0.04, 0.1),
        [[-0.62, 0.04, 0.44], [-0.44, 0.04, 0.62]],
        ...[-0.62, 0.62].flatMap((z) => Array.from({ length: 6 }, (_, pin) => [[-0.5 + pin * 0.2, -0.04, z], [-0.5 + pin * 0.2, -0.12, z]])),
    ],
    // A fan: the frame, the ring, the hub and seven blades.
    fan: [
        ...flat(-0.8, -0.8, 0.8, 0.8, 0),
        ...ring(0, 0, 0.72, 0, 28),
        ...ring(0, 0, 0.2, 0, 12),
        ...Array.from({ length: 7 }, (_, index) => blade(index, 7)),
    ],
    // A screw: the head with its cross, and the shaft.
    screw: [
        ...ring(0, 0, 0.32, 0.5, 14),
        [[-0.2, 0.5, 0], [0.2, 0.5, 0]], [[0, 0.5, -0.2], [0, 0.5, 0.2]],
        ...ring(0, 0, 0.12, 0.42, 8), ...ring(0, 0, 0.12, -0.5, 8),
        [[-0.12, 0.42, 0], [-0.12, -0.5, 0]], [[0.12, 0.42, 0], [0.12, -0.5, 0]],
    ],
    // A key cap: the foot, the smaller top and the four edges between them.
    key: [
        ...flat(-0.5, -0.5, 0.5, 0.5, 0),
        ...flat(-0.38, -0.4, 0.38, 0.34, 0.22),
        ...[[-0.5, -0.5, -0.38, -0.4], [0.5, -0.5, 0.38, -0.4], [0.5, 0.5, 0.38, 0.34], [-0.5, 0.5, -0.38, 0.34]]
            .map(([x0, z0, x1, z1]) => [[x0, 0, z0], [x1, 0.22, z1]]),
    ],
    // A battery pack: the shell, the lines between its cells and the connector.
    battery: [
        ...slab(-1.2, -0.42, 1.2, 0.42, -0.05, 0.05),
        ...[-0.4, 0.4].map((x) => [[x, 0.05, -0.42], [x, 0.05, 0.42]]),
        ...flat(1.2, -0.12, 1.3, 0.12, 0),
    ],
};

// How wide each drawing is in its own units, so a part's size below is its width on the screen.
const SPAN = Object.fromEntries(Object.entries(MODELS).map(([name, segments]) => {
    const across = segments.flatMap(([a, b]) => [a[0], b[0]]);
    const deep = segments.flatMap(([a, b]) => [a[2], b[2]]);
    return [name, Math.max(Math.max(...across) - Math.min(...across), Math.max(...deep) - Math.min(...deep))];
}));

// The flight plan, set by hand like a page layout rather than scattered at random.
//   at     where in the whole scroll (0 to 1) the part crosses the middle of the screen
//   x      where it stands across the screen (0 to 1)
//   depth  its pace against the page: below 1 is far and slow, above 1 is near and fast
//   size   its width on a 1440 screen, in pixels
//   spin   how far it turns per thousand pixels of scroll, in radians
//   narrow kept on a phone, where fewer parts fly
//   accent drawn in the laptop's accent line; the rest are plain
export const FLIGHT = [
    { model: 'ram', at: 0.05, x: 0.6, depth: 0.45, size: 150, yaw: 0.5, pitch: 0.9, spin: 0.9 },
    { model: 'screw', at: 0.12, x: 0.93, depth: 1.5, size: 120, yaw: -0.3, pitch: 0.5, spin: -1.6, narrow: true, accent: true },
    { model: 'ssd', at: 0.2, x: 0.8, depth: 0.6, size: 170, yaw: -0.8, pitch: 0.7, spin: 0.7 },
    { model: 'key', at: 0.27, x: 0.52, depth: 1.35, size: 210, yaw: 0.4, pitch: 0.6, spin: 1.1 },
    { model: 'cpu', at: 0.33, x: 0.88, depth: 0.5, size: 100, yaw: 0.7, pitch: 0.8, spin: -0.8, narrow: true },
    { model: 'fan', at: 0.42, x: 0.13, depth: 0.4, size: 130, yaw: -0.5, pitch: 0.95, spin: 0.6 },
    { model: 'battery', at: 0.49, x: 0.7, depth: 1.6, size: 460, yaw: 0.3, pitch: 0.55, spin: -0.5 },
    { model: 'ram', at: 0.56, x: 0.3, depth: 0.55, size: 170, yaw: -0.9, pitch: 0.75, spin: 0.8, narrow: true, accent: true },
    { model: 'screw', at: 0.63, x: 0.07, depth: 1.4, size: 110, yaw: 0.2, pitch: 0.4, spin: 1.8 },
    { model: 'ssd', at: 0.7, x: 0.9, depth: 1.25, size: 340, yaw: 0.6, pitch: 0.65, spin: -0.9 },
    { model: 'cpu', at: 0.77, x: 0.2, depth: 0.45, size: 90, yaw: -0.4, pitch: 0.85, spin: 0.7, narrow: true },
    { model: 'key', at: 0.84, x: 0.82, depth: 0.6, size: 80, yaw: 0.9, pitch: 0.7, spin: -1.2, accent: true },
    { model: 'fan', at: 0.9, x: 0.12, depth: 1.5, size: 360, yaw: 0.35, pitch: 0.5, spin: 0.5, narrow: true },
    { model: 'ram', at: 0.97, x: 0.88, depth: 0.5, size: 150, yaw: -0.6, pitch: 0.8, spin: -0.7 },
];

/**
 * The parts on the screen for a scroll position, the far ones first.
 * @param {number} scroll pixels scrolled
 * @param {number} max the whole length of the scroll
 * @param {number} width the screen's width in CSS pixels
 * @param {number} height the screen's height in CSS pixels
 * @returns {{model: string, segments: number[][][], cx: number, cy: number, size: number, unit: number, yaw: number, pitch: number, depth: number, alpha: number, accent: boolean}[]}
 */
export function partsInView(scroll, max, width, height) {
    const narrow = width < 900;
    const scale = Math.max(0.6, Math.min(width / 1440, 1.3)) * (narrow ? 0.8 : 1);
    const visible = [];
    for (const part of FLIGHT) {
        if (narrow && !part.narrow) continue;
        const size = part.size * scale;
        const cy = height / 2 + (part.at * max - scroll) * part.depth;
        if (cy < -size * 1.5 || cy > height + size * 1.5) continue;
        visible.push({
            model: part.model, segments: MODELS[part.model], cx: part.x * width, cy, size,
            // Pixels per unit of the drawing's own space.
            unit: size / SPAN[part.model],
            yaw: part.yaw + (scroll / 1000) * part.spin, pitch: part.pitch, depth: part.depth,
            // What is near is large and faint, like something out of focus before the lens; what
            // is far is small and clearer. A phone's narrow column leaves less room beside the text.
            alpha: (part.depth > 1 ? 0.22 : 0.4) * (narrow ? 0.55 : 1),
            accent: part.accent === true,
        });
    }

    return visible.sort((a, b) => a.depth - b.depth);
}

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
