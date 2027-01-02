<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { gridMarks } from '../../depthField';
import { draft, figureOf, sheetFor } from '../../lineFigures';
import { between, penOrder } from '../../lineMorph';
import { planOf, sceneAt, stateAt } from '../../lineShow';

// The canvas behind the start page: one scene of lines the scroll draws and turns from figure to figure (decision of
// 2026-12-24), and registration marks far behind it. It is a background and nothing else: nothing of the page is laid onto
// it, it has no labels and takes no pointer. The page owns the show and the scroll and calls render() when either changed;
// nothing is redrawn while nothing moves.
const canvas = ref(null);
// The acts (resources/js/lineShow.js), where the page is scrolled in their count, and whether the window is a narrow one.
// `lift` is how far below its place the drawing stands, as a share of the window: it comes up with the scene it belongs to.
// `figures` is the still page's: figures that stand each at its own place of the page and pass with it.
const show = { acts: [], scroll: 0, plain: false, lift: 0, lookX: 0, lookY: 0, figures: null };
let context;
let width = 0;
let height = 0;
let ratio = 1;
let queued = false;
// Nobody sees the canvas: what changed meanwhile is drawn when it comes back.
let resting = false;
let drawnIn = null;
let observer;

const TONES = { line: [226, 232, 244], accent: [96, 255, 220] };
const FACES = { dark: '19, 22, 31', mint: '14, 47, 46' };
const LIT = '82, 246, 218';
const LEVELS = 20;
// The colours of the lines, from the plain one to the accent in five steps and in twenty strengths, written out once.
const INK = Array.from({ length: 5 }, (_, mix) => Array.from({ length: LEVELS + 1 }, (__, level) => {
    const rgb = TONES.line.map((value, index) => Math.round(value + (TONES.accent[index] - value) * (mix / 4)));
    return `rgba(${rgb.join(', ')}, ${(level / LEVELS).toFixed(2)})`;
}));
// Lines of one tone, one strength and one weight wait here for each other and are drawn in one pass.
const WEIGHTS = [0.8, 1, 1.35, 1.75, 2.3];
const waiting = Array.from({ length: 5 * (LEVELS + 1) * WEIGHTS.length }, () => []);
const used = [];

// The figures' lines on the window: of the one that stands or leaves, of the one that comes, and of what is between them.
const sheets = [0, 1, 2].map(() => sheetFor(2600));
const states = [{}, {}];
const pens = new Map();

// A line is a stroke of its own with a flat end (decision of 2026-12-23): browsers hand a lone line to the graphics
// card as a plain rectangle, many hundreds at one go. A path of many lines, or a round end, is cut into triangles
// first, and on a dense screen that took longer than the whole rest of the page. Measure before joining them again.
const line = (x1, y1, x2, y2) => {
    context.beginPath();
    context.moveTo(x1, y1);
    context.lineTo(x2, y2);
    context.stroke();
};
const queue = (x1, y1, x2, y2, light, accent, weight) => {
    const level = Math.round(Math.min(1, light) * LEVELS);
    // A line shorter than half a pixel is not seen, only paid for.
    if (level <= 0 || Math.abs(x2 - x1) + Math.abs(y2 - y1) < 0.5) return;
    const heavy = weight < 0.9 ? 0 : weight < 1.18 ? 1 : weight < 1.55 ? 2 : weight < 2.02 ? 3 : 4;
    const key = (Math.round(accent * 4) * (LEVELS + 1) + level) * WEIGHTS.length + heavy;
    if (!waiting[key].length) used.push(key);
    waiting[key].push(x1, y1, x2, y2);
};
const flush = () => {
    for (const key of used) {
        const lines = waiting[key];
        const ink = Math.floor(key / WEIGHTS.length);
        context.strokeStyle = INK[Math.floor(ink / (LEVELS + 1))][ink % (LEVELS + 1)];
        context.lineWidth = WEIGHTS[key % WEIGHTS.length] * ratio * 1.1;
        for (let index = 0; index < lines.length; index += 4) line(lines[index], lines[index + 1], lines[index + 2], lines[index + 3]);
        lines.length = 0;
    }
    used.length = 0;
};

const drawMarks = (scroll) => {
    const { marks } = gridMarks(scroll, width / ratio, height / ratio);
    const arm = 3.5 * ratio;
    // The marks lean a little away from the pointer: the farthest layer moves the least.
    const dx = -show.lookX * 8 * ratio;
    const dy = -show.lookY * 6 * ratio;
    context.strokeStyle = `rgba(${TONES.line.join(', ')}, 0.13)`;
    context.lineWidth = ratio;
    for (const [x, y] of marks) {
        const cx = x * ratio + dx;
        const cy = y * ratio + dy;
        line(cx - arm, cy, cx + arm, cy);
        line(cx, cy - arm, cx, cy + arm);
    }
};

// The outline of a body on the window: the hull of its lines' ends, which for a plate or a box is its true outline.
const corners = [];
const hullOf = (ends, from, to) => {
    corners.length = 0;
    for (let index = from * 2; index < to * 2; index++) corners.push([ends[index * 2], ends[index * 2 + 1]]);
    corners.sort((a, b) => a[0] - b[0] || a[1] - b[1]);
    const turn = (o, a, b) => (a[0] - o[0]) * (b[1] - o[1]) - (a[1] - o[1]) * (b[0] - o[0]);
    const half = (points) => {
        const chain = [];
        for (const point of points) {
            while (chain.length > 1 && turn(chain[chain.length - 2], chain[chain.length - 1], point) <= 0) chain.pop();
            chain.push(point);
        }
        chain.pop();
        return chain;
    };
    const lower = half(corners);

    return [...lower, ...half(corners.reverse())];
};
const trace = (points) => {
    context.beginPath();
    points.forEach(([x, y], index) => (index ? context.lineTo(x, y) : context.moveTo(x, y)));
    context.closePath();
};

// The machine's screen is on (decision of 2026-12-24): lit glass, the lines a machine writes while it starts, a line that
// goes down the glass with the scroll, and a reflection. It says nothing of the shop, and at rest nothing on it moves.
const ROWS = [[0.34], [0.12, 0.42], [0.12, 0.26, 0.2], [0.12, 0.5], [0.12, 0.18, 0.3], [0.12, 0.36], [0.12, 0.22, 0.12], [0.5]];
const drawScreen = (ends, { from }, { glow, boot, light }, solid, scroll) => {
    const power = glow * light * solid;
    if (power <= 0.02) return;
    // Its four lines share four corners: the farthest from the hinge are the top. The model lists its points in one order.
    const quad = screenCorners(ends, from);
    const [tl, tr, br, bl] = quad;
    const at = (u, v) => [0, 1].map((axis) => (tl[axis] + (tr[axis] - tl[axis]) * u) * (1 - v) + (bl[axis] + (br[axis] - bl[axis]) * u) * v);
    const fill = (a, b, c, d, style) => { context.fillStyle = style; trace([a, b, c, d]); context.fill(); };
    const [top, foot] = [at(0.5, 0), at(0.5, 1)];
    const lit = context.createLinearGradient(top[0], top[1], foot[0], foot[1]);
    lit.addColorStop(0, `rgba(80, 168, 255, ${(0.16 * power).toFixed(3)})`);
    lit.addColorStop(0.55, `rgba(${LIT}, ${(0.13 * power).toFixed(3)})`);
    lit.addColorStop(1, `rgba(${LIT}, ${(0.34 * power).toFixed(3)})`);
    fill(tl, tr, br, bl, lit);
    fill(at(0.62, 0), at(0.8, 0), at(0.5, 1), at(0.32, 1), `rgba(255, 255, 255, ${(0.05 * power).toFixed(3)})`);
    const scan = (((scroll / 620) % 1) + 1) % 1;
    fill(at(0, Math.max(0, scan - 0.14)), at(1, Math.max(0, scan - 0.14)), at(1, scan), at(0, scan), `rgba(${LIT}, ${(0.1 * power).toFixed(3)})`);
    queue(...at(0, scan), ...at(1, scan), 0.8 * power, 1, 1);
    const written = boot * ROWS.length;
    ROWS.forEach((row, index) => {
        const share = Math.max(0, Math.min(1, written - index));
        if (!share) return;
        const v = 0.13 + index * 0.095;
        let u = 0.07;
        const end = u + share * 0.8;
        for (const size of row) {
            if (u < end) queue(...at(u, v), ...at(Math.min(u + size, end), v), 0.75 * power, index % 3 ? 1 : 0, 2.2);
            u += size + 0.03;
        }
        if (share < 1 || index === ROWS.length - 1) queue(...at(Math.min(u, end) + 0.01, v - 0.025), ...at(Math.min(u, end) + 0.01, v + 0.025), power, 1, 2.4);
    });
    flush();
};
let screenOrder = null;
const screenCorners = (ends, from) => {
    const points = [];
    for (let index = from * 2; index < from * 2 + 8; index++) points.push([ends[index * 2], ends[index * 2 + 1]]);
    // Which of the ends is which corner never changes: it is read from the model's own points once.
    screenOrder ??= (() => {
        const { points: model, edges } = figureOf('machine', false).screen;
        const place = (x, z) => Array.from(edges).findIndex((point) => Math.sign(model[point * 3]) === x && (model[point * 3 + 2] > 0) === z);
        return [place(-1, true), place(1, true), place(1, false), place(-1, false)];
    })();

    return screenOrder.map((index) => points[index]);
};

// Light behind the figure: it lifts the lines off the ground without a blur.
const drawLight = (x, y, radius, strength) => {
    if (strength <= 0.01) return;
    const light = context.createRadialGradient(x, y, 0, x, y, radius);
    light.addColorStop(0, `rgba(64, 190, 190, ${(0.17 * strength).toFixed(3)})`);
    light.addColorStop(0.5, `rgba(60, 110, 190, ${(0.07 * strength).toFixed(3)})`);
    light.addColorStop(1, 'rgba(60, 110, 190, 0)');
    context.fillStyle = light;
    context.fillRect(x - radius, y - radius, radius * 2, radius * 2);
};

// A figure that stands: its bodies from the back to the front, each with its surface under its lines.
const drawFigure = (figure, state, sheet, solid, scroll) => {
    const { ends, light, accent, weight } = sheet;
    let pen = null;
    if (state.draw < 1) {
        const key = `${figure.name}:${figure.count}`;
        if (!pens.has(key)) pens.set(key, penOrder(figure));
        pen = pens.get(key);
    }
    for (const item of figure.layers(state, state)) {
        const [from, to] = [item.from, item.from + item.edges.length / 2];
        const seen = item.alpha * state.light;
        if (seen <= 0.02) continue;
        const { face, edge } = item.look;
        if (solid > 0.01 && (face || edge)) {
            trace(hullOf(ends, from, to));
            if (face) {
                context.fillStyle = `rgba(${FACES[face]}, ${(0.88 * solid * Math.min(1, seen * 1.2)).toFixed(3)})`;
                context.fill();
            }
            if (edge) {
                // Two wide faint strokes under the outline and a firm one on it: the light of a line, without a blur.
                const ink = item.accent > 0.5 ? TONES.accent : TONES.line;
                context.lineJoin = 'round';
                for (const [wide, strength] of [[11, 0.06], [5.5, 0.12], [2.3, 0.85]]) {
                    context.lineWidth = wide * ratio;
                    context.strokeStyle = `rgba(${ink.join(', ')}, ${(strength * solid * seen).toFixed(3)})`;
                    context.stroke();
                }
            }
        }
        for (let index = from; index < to; index++) {
            const k = index * 4;
            if (!pen) {
                queue(ends[k], ends[k + 1], ends[k + 2], ends[k + 3], light[index] * state.light, accent[index], weight[index]);
                continue;
            }
            const drawn = Math.min(1, (state.draw - pen.begins[index]) / pen.lasts);
            if (drawn <= 0) continue;
            const [a, b] = pen.back[index] ? [k + 2, k] : [k, k + 2];
            // What the pen is on is the brightest: it cools to the line's own light behind it.
            const hot = Math.max(0, Math.min(1, 1.9 - drawn - Math.max(0, (state.draw - pen.begins[index] - pen.lasts) * 5)));
            queue(ends[a], ends[a + 1], ends[a] + (ends[b] - ends[a]) * drawn, ends[a + 1] + (ends[b + 1] - ends[a + 1]) * drawn,
                Math.max(light[index], hot) * state.light, Math.max(accent[index], hot), weight[index] * (1 + hot * 0.5));
        }
        flush();
        if (item === figure.screen) drawScreen(ends, item, state, solid, scroll);
    }
};

// The view of a state in the canvas's own pixels, with the small turn after the pointer on top of it.
const viewOf = (state) => {
    state.yaw += show.lookX * 0.14;
    state.pitch += show.lookY * 0.09;
    state.cx = (state.cx - show.lookX * 14) * ratio;
    state.cy = (state.cy - show.lookY * 10) * ratio + show.lift * height;
    state.size *= ratio;

    return state;
};

const drawShow = () => {
    const { act, next, share, solid } = sceneAt(show.acts, show.scroll);
    const from = show.acts[act];
    const item = figureOf(from.figure, show.plain);
    const state = viewOf(stateAt(from, show.scroll, states[0]));
    const reach = Math.min(width, height) * 0.62;
    if (next === null) {
        draft(item, state, sheets[0]);
        // The surfaces come with the last strokes of the pen.
        const filled = Math.min(solid, Math.max(0, (state.draw - 0.7) / 0.3));
        drawLight(state.cx, state.cy, reach, state.light * Math.max(0, state.draw));
        drawFigure(item, state, sheets[0], filled, show.scroll);
        return;
    }
    const to = show.acts[next];
    const coming = figureOf(to.figure, show.plain);
    const arriving = viewOf(stateAt(to, show.scroll, states[1]));
    draft(item, state, sheets[0]);
    draft(coming, arriving, sheets[1]);
    // A figure that has gone out comes back to its light on the way to the next one.
    const strength = state.light + (arriving.light - state.light) * share;
    drawLight(state.cx + (arriving.cx - state.cx) * share, state.cy + (arriving.cy - state.cy) * share, reach, strength);
    const plan = planOf(from.figure, to.figure, show.plain);
    const { ends, light, accent, weight } = between(plan, sheets[0], sheets[1], share, reach * 0.34, sheets[2]);
    for (let index = 0; index < plan.count; index++) {
        const k = index * 4;
        queue(ends[k], ends[k + 1], ends[k + 2], ends[k + 3], light[index] * strength, accent[index], weight[index]);
    }
    flush();
};

// A still page: each figure stands at its own place of the page, and only those in the window are drawn.
const drawStill = () => {
    for (const { figure, state: own, top, height: tall } of show.figures) {
        const y = top - show.scroll;
        if (y > height / ratio || y + tall < 0) continue;
        const item = figureOf(figure, show.plain);
        const state = viewOf({ ...own, cy: own.cy + y });
        draft(item, state, sheets[0]);
        drawLight(state.cx, state.cy, (tall * ratio) / 1.6, state.light);
        drawFigure(item, state, sheets[0], 1, 0);
    }
};

// The browser's own number for the frame it is preparing: the same for everything that runs in one frame.
const frame = () => document.timeline?.currentTime ?? null;

const draw = () => {
    queued = false;
    if (!context) return;
    drawnIn = frame();
    context.clearRect(0, 0, width, height);
    context.lineCap = 'butt';
    drawMarks(show.figures ? 0 : show.scroll);
    if (show.figures) drawStill();
    else if (show.acts.length) drawShow();
};

// Drawn in the frame that asked for it, once everything else that frame changes has changed: a frame later the
// drawing would trail the page. Asked again after that, it waits for the next frame: one drawing a frame.
const render = () => {
    if (queued || resting) return;
    queued = true;
    if (drawnIn !== null && drawnIn === frame()) requestAnimationFrame(draw);
    else queueMicrotask(draw);
};

const rest = (still) => {
    resting = still;
    render();
};

const resize = () => {
    const element = canvas.value;
    if (!element) return;
    // Sharp on dense screens, but never more than twice the pixels: it is a background.
    ratio = Math.min(window.devicePixelRatio || 1, 2);
    width = Math.round(element.clientWidth * ratio);
    height = Math.round(element.clientHeight * ratio);
    element.width = width;
    element.height = height;
    render();
};

// Which line becomes which is worked out in the quiet moments after the page is up, a pair at a time, and not in the frame
// that first needs it.
let quiet;
const prepare = () => {
    const pairs = show.acts.slice(1).map((act, index) => [show.acts[index].figure, act.figure]);
    const next = () => {
        const pair = pairs.shift();
        if (!pair) return;
        planOf(...pair, show.plain);
        quiet = setTimeout(next, 30);
    };
    clearTimeout(quiet);
    quiet = setTimeout(next, 30);
};

onMounted(() => {
    context = canvas.value.getContext('2d');
    observer = new ResizeObserver(resize);
    observer.observe(canvas.value);
    resize();
});
onBeforeUnmount(() => { observer?.disconnect(); clearTimeout(quiet); context = undefined; });

defineExpose({ show, render, rest, prepare });
</script>

<template>
    <canvas ref="canvas" class="line-scene" aria-hidden="true"></canvas>
</template>
