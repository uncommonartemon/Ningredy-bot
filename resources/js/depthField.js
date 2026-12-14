// The depth behind the start page (decision of 2026-11-28). Two layers share the laptop's canvas:
// registration marks far behind everything, and loose parts in flight - a memory module, a drive,
// a processor, a fan, a screw, a key, a battery - drawn in lines like the laptop's. Each answers
// the scroll at its own pace: what is far moves slower than the page, what is near passes it.
// Nothing here moves by itself; the scroll is the only clock.
import { wireOf } from './laptopWire.js';
import { PARTS } from './modelLines.js';

// Each part in its own space, centred on itself and 2.4 units across, lying flat like the laptop:
// the lines of a solid model (resources/models/parts.sculta, decision of 2026-12-14) that
// scripts/models-to-lines.mjs turned into resources/js/modelLines.js.
export const MODELS = Object.fromEntries(Object.entries(PARTS).map(([name, drawing]) => [name, wireOf(drawing)]));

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
