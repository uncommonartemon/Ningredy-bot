// How the lines of one figure become the lines of the next (decision of 2026-12-24). Which line goes to which is worked out
// once for a pair of figures; a frame of the scroll only moves them. Every line is one stroke of its own the whole way: no
// figure fades out while another fades in.

const midX = (ends, line) => (ends[line * 4] + ends[line * 4 + 2]) / 2;
const midY = (ends, line) => (ends[line * 4 + 1] + ends[line * 4 + 3]) / 2;
const long = (ends, line) => Math.hypot(ends[line * 4 + 2] - ends[line * 4], ends[line * 4 + 3] - ends[line * 4 + 1]);
/** A number from 0 to 1 that is always the same for the same line: what looks scattered must not differ between two frames. */
const scatter = (value) => {
    const turned = Math.sin(value * 12.9898 + 4.1414) * 43758.5453;

    return turned - Math.floor(turned);
};

/** How many neighbouring lines travel together as one piece. */
const GROUP = 28;
/** The latest a piece sets off, as a share of the way. */
const LATEST = 0.42;

/**
 * Which line of one figure becomes which line of another, near to near. Both sets are halved by the same cut again and again,
 * across the longer side of the place they stand in, until one line stands against one or a few: so neighbours stay
 * neighbours on the way, and the whole reads as a flow. Lines of a part both figures have go to themselves.
 * Of the lines left over each grows from a point of its neighbour's partner, or shrinks into one.
 * @param {{ends: Float32Array, names: string[]}} from where the lines stand in the window, and of which body each is
 * @param {{ends: Float32Array, names: string[]}} to
 * @returns {{count: number, rigid: number, starts: Uint16Array, a: Uint16Array, b: Uint16Array, grows: Uint8Array, shrinks: Uint8Array, flip: Uint8Array, delay: Float32Array, near: Float32Array, axis: Float32Array, aside: Float32Array}}
 *   the first `rigid` pieces are whole parts; the last four are by piece
 */
export function matchLines(from, to) {
    const pairs = [];
    // Where each travelling piece begins in the list: a part both figures have is one piece, whole and rigid on its way.
    const starts = [];
    const own = (side) => {
        const lines = new Map();
        side.names.forEach((name, line) => { if (!lines.has(name)) lines.set(name, []); lines.get(name).push(line); });
        return lines;
    };
    const [left, right] = [own(from), own(to)];
    const [restA, restB] = [[], []];
    for (const [name, lines] of left) {
        const same = right.get(name);
        if (same?.length === lines.length) {
            starts.push(pairs.length);
            lines.forEach((line, index) => pairs.push([line, same[index], 0, 0]));
        }
        else restA.push(...lines);
    }
    for (const [name, lines] of right) if (left.get(name)?.length !== lines.length) restB.push(...lines);

    const cut = (some, others) => {
        if (!some.length || !others.length) return;
        if (Math.min(some.length, others.length) === 1) {
            // The longest of the few is the partner; the others grow from the middle of the one, or shrink into it.
            const [one, few, ends] = some.length === 1 ? [some, others, to.ends] : [others, some, from.ends];
            const best = few.reduce((found, line) => (long(ends, line) > long(ends, found) ? line : found), few[0]);
            for (const line of few) pairs.push(few === others ? [one[0], line, line === best ? 0 : 1, 0] : [line, one[0], 0, line === best ? 0 : 1]);
            return;
        }
        const spread = (ends, lines, mid) => {
            let low = Infinity;
            let high = -Infinity;
            for (const line of lines) { const at = mid(ends, line); low = Math.min(low, at); high = Math.max(high, at); }
            return high - low;
        };
        const wide = spread(from.ends, some, midX) + spread(to.ends, others, midX) >= spread(from.ends, some, midY) + spread(to.ends, others, midY);
        const mid = wide ? midX : midY;
        const sorted = (ends, lines) => [...lines].sort((p, q) => mid(ends, p) - mid(ends, q) || p - q);
        const [a, b] = [sorted(from.ends, some), sorted(to.ends, others)];
        // The larger set is cut so that neither half of it is smaller than the half it meets.
        const [small, large] = a.length <= b.length ? [a, b] : [b, a];
        const half = small.length >> 1;
        const part = Math.max(half, Math.min(large.length - (small.length - half), Math.round((large.length * half) / small.length)));
        const [cutA, cutB] = a.length <= b.length ? [half, part] : [part, half];
        cut(a.slice(0, cutA), b.slice(0, cutB));
        cut(a.slice(cutA), b.slice(cutB));
    };
    const rigid = starts.length;
    const loose = pairs.length;
    if (restA.length && restB.length) cut(restA, restB);
    // One figure is made of the other's parts alone: what is left has a point of any line to go to.
    else if (restA.length) restA.forEach((line) => pairs.push([line, line % (to.ends.length / 4), 0, 1]));
    else restB.forEach((line) => pairs.push([line % (from.ends.length / 4), line, 1, 0]));

    const count = pairs.length;
    for (let index = loose; index < count; index += GROUP) starts.push(index);
    const groups = starts.length;
    const plan = { count, rigid, starts: Uint16Array.from([...starts, count]), a: new Uint16Array(count), b: new Uint16Array(count), grows: new Uint8Array(count), shrinks: new Uint8Array(count), flip: new Uint8Array(count),
        delay: new Float32Array(groups), near: new Float32Array(groups), axis: new Float32Array(groups), aside: new Float32Array(groups) };
    pairs.forEach(([a, b, grows, shrinks], index) => {
        plan.a[index] = a;
        plan.b[index] = b;
        plan.grows[index] = grows;
        plan.shrinks[index] = shrinks;
        const dot = (from.ends[a * 4 + 2] - from.ends[a * 4]) * (to.ends[b * 4 + 2] - to.ends[b * 4]) + (from.ends[a * 4 + 3] - from.ends[a * 4 + 1]) * (to.ends[b * 4 + 3] - to.ends[b * 4 + 1]);
        plan.flip[index] = dot < 0 ? 1 : 0;
    });
    // The figure lets go from one side to the other, its pieces a little apart from each other.
    const places = Array.from({ length: groups }, (_, group) => {
        let sum = 0;
        const [first, end] = [plan.starts[group], plan.starts[group + 1]];
        for (let index = first; index < end; index++) sum += midX(from.ends, plan.a[index]) + midY(from.ends, plan.a[index]) * 0.5;

        return sum / (end - first);
    });
    const [low, high] = [Math.min(...places), Math.max(...places)];
    places.forEach((place, group) => {
        plan.delay[group] = LATEST * (0.7 * ((place - low) / Math.max(1e-6, high - low)) + 0.3 * scatter(group));
        plan.near[group] = scatter(group + 0.5);
        plan.axis[group] = Math.PI * scatter(group + 0.25);
        plan.aside[group] = Math.PI * 2 * scatter(group + 0.75);
    });

    return plan;
}

/**
 * The lines between two figures. A piece of a few neighbouring lines travels as one: its middle goes on an arc, it turns over
 * in space once on the way, nearer to the eye or farther from it, and its lines go over into the lines of its new place.
 * @param {ReturnType<typeof matchLines>} plan
 * @param {object} from the figure that leaves, drafted where it is now (resources/js/lineFigures.js, `draft`)
 * @param {object} to the figure that comes
 * @param {number} share 0 is the first figure exactly, 1 the second
 * @param {number} reach how far aside of its way a piece may fly, in pixels
 * @param {object} sheet written over; its first `plan.count` lines are the drawing
 */
export function between(plan, from, to, share, reach, sheet) {
    const { a, b, grows, shrinks, flip } = plan;
    const [A, B, out] = [from.ends, to.ends, sheet.ends];
    for (let group = 0; group < plan.starts.length - 1; group++) {
        const first = plan.starts[group];
        const end = plan.starts[group + 1];
        const time = Math.max(0, Math.min(1, (share - plan.delay[group]) / (1 - LATEST)));
        const way = time * time * (3 - 2 * time);
        const swell = time > 0 && time < 1 ? Math.sin(Math.PI * way) : 0;
        const depth = plan.near[group];
        let [ax, ay, bx, by] = [0, 0, 0, 0];
        for (let index = first; index < end; index++) {
            const i = a[index] * 4;
            const j = b[index] * 4;
            ax += A[i] + A[i + 2];
            ay += A[i + 1] + A[i + 3];
            bx += B[j] + B[j + 2];
            by += B[j + 1] + B[j + 3];
        }
        const all = 2 * (end - first);
        ax /= all; ay /= all; bx /= all; by /= all;
        // Aside of the straight way, more for what flies near the eye.
        const bend = swell * (0.08 + 0.16 * depth);
        const far = swell * reach * (0.25 + 0.75 * depth);
        const x = ax + (bx - ax) * way - (by - ay) * bend + far * Math.cos(plan.aside[group]);
        const y = ay + (by - ay) * way + (bx - ax) * bend + far * Math.sin(plan.aside[group]) * 0.7;
        // One turn about an axis that lies in the window: across it the piece narrows, shows its back and opens again.
        const over = Math.cos(Math.PI * 2 * way);
        const c = Math.cos(plan.axis[group]);
        const s = Math.sin(plan.axis[group]);
        const scale = 1 + swell * (depth * 0.9 - 0.25);
        const xx = scale * (c * c + s * s * over);
        const xy = scale * c * s * (1 - over);
        const yy = scale * (s * s + c * c * over);
        for (let index = first; index < end; index++) {
            const i = a[index] * 4;
            const j = b[index] * 4;
            // The middle of the line in its piece, and half of the line, from its middle to its end; a point has none.
            const mx = ((A[i] + A[i + 2]) / 2 - ax) * (1 - way) + ((B[j] + B[j + 2]) / 2 - bx) * way;
            const my = ((A[i + 1] + A[i + 3]) / 2 - ay) * (1 - way) + ((B[j + 1] + B[j + 3]) / 2 - by) * way;
            const kept = grows[index] ? 0 : (1 - way) / 2;
            const comes = shrinks[index] ? 0 : (flip[index] ? -way : way) / 2;
            let hx = (A[i + 2] - A[i]) * kept + (B[j + 2] - B[j]) * comes;
            let hy = (A[i + 3] - A[i + 1]) * kept + (B[j + 3] - B[j + 1]) * comes;
            let pull = 1;
            if (swell > 0 && group >= plan.rigid) {
                // A long line and a piece that is wide are drawn in for the flight, or a few of them would cross the whole swarm.
                const cap = reach * 0.26;
                const size = Math.hypot(hx, hy);
                if (size > cap) { const short = 1 + (cap / size - 1) * swell; hx *= short; hy *= short; }
                const wide = Math.hypot(mx, my);
                if (wide > cap * 2) pull = 1 + ((cap * 2) / wide - 1) * swell;
            }
            const px = x + (mx * xx + my * xy) * pull;
            const py = y + (mx * xy + my * yy) * pull;
            const qx = hx * xx + hy * xy;
            const qy = hx * xy + hy * yy;
            const k = index * 4;
            out[k] = px - qx;
            out[k + 1] = py - qy;
            out[k + 2] = px + qx;
            out[k + 3] = py + qy;
            const light = from.light[a[index]] + (to.light[b[index]] - from.light[a[index]]) * way;
            sheet.light[index] = light + (0.4 + 0.6 * depth - light) * swell * 0.8;
            const accent = from.accent[a[index]] + (to.accent[b[index]] - from.accent[a[index]]) * way;
            sheet.accent[index] = Math.min(1, accent + swell * (group % 3 === 0 ? 0.8 : 0.1));
            const weight = from.weight[a[index]] + (to.weight[b[index]] - from.weight[a[index]]) * way;
            sheet.weight[index] = weight + swell * (depth > 0.7 && group >= plan.rigid ? 0.9 : 0.15);
        }
    }

    return sheet;
}

/**
 * The order in which a pen draws a figure: for each line, when it is begun and from which end, as shares of the drawing. Every
 * body has a pen of its own, which goes on from where its last line ended to the nearest one that is left.
 * @param {{bodies: {from: number, moved: Float64Array, edges: Uint16Array}[], count: number}} figure posed
 * @returns {{begins: Float32Array, lasts: number, back: Uint8Array}}
 */
export function penOrder(figure) {
    const begins = new Float32Array(figure.count);
    const back = new Uint8Array(figure.count);
    const lasts = 0.1;
    figure.bodies.forEach(({ from, moved, edges }, place) => {
        const left = Array.from({ length: edges.length / 2 }, (_, index) => index);
        const start = 0.34 * (place / figure.bodies.length);
        const total = left.length;
        let pen = null;
        for (let step = 0; step < total; step++) {
            let [best, least, turned] = [0, Infinity, 0];
            left.forEach((line, index) => {
                for (const end of pen ? [0, 1] : [0]) {
                    const at = edges[line * 2 + end] * 3;
                    const way = pen ? Math.hypot(moved[at] - pen[0], moved[at + 1] - pen[1], moved[at + 2] - pen[2]) : index;
                    if (way < least) [best, least, turned] = [index, way, end];
                }
            });
            const [line] = left.splice(best, 1);
            begins[from + line] = start + (1 - lasts - 0.34) * (step / total);
            back[from + line] = turned;
            const end = edges[line * 2 + 1 - turned] * 3;
            pen = [moved[end], moved[end + 1], moved[end + 2]];
        }
    });

    return { begins, lasts, back };
}
