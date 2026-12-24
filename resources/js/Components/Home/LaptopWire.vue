<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { gridMarks, partsInView } from '../../depthField';
import { laptopParts, projector } from '../../laptopWire';

// The canvas behind the start page: the laptop, and the depth around it - registration marks far behind and loose parts
// in flight (decision of 2026-11-28). It is a background and nothing else (decision of 2026-12-24): nothing of the page
// is laid onto it. The page owns the pose and the field (it ties both to the scroll) and calls render() when either
// changed; nothing is redrawn while nothing moves.
const canvas = ref(null);
const pose = {
    // The lid in degrees, how far the laptop is taken apart, and how far the last scene has shut the lid.
    open: 0, explode: 0, close: 0,
    // Its turn, where its centre stands in the window and its size, in pixels per unit of the drawing.
    yaw: 0, pitch: 0, cx: 0, cy: 0, size: 0,
    // Its strength; the entrance fades it in by a number of its own, so the two never fight over one.
    alpha: 1, fade: 1,
    // How much is seen of the loose parts that fly by.
    company: 1,
    // A small turn after the pointer, added on top of the scroll's pose.
    lookX: 0, lookY: 0,
    // How far below its place the drawing stands, as a share of the window: it comes up with the scene it belongs to.
    lift: 0,
};
// Where the page is scrolled, how long the scroll is, how strongly the depth shows (0 hides it),
// and whether parts fly at all: on a still page only the marks are drawn.
const field = { scroll: 0, max: 1, power: 0, parts: true };
let context;
let width = 0;
let height = 0;
let ratio = 1;
let queued = false;
// Nobody sees the canvas: what changed meanwhile is drawn when it comes back.
let resting = false;
let drawnIn = null;
let observer;

const TONES = { line: '214, 220, 236', accent: '128, 255, 219' };
// The strength of a line at full light, in hundredths: a line of the accent is a thing to look at, a plain one its setting.
const FULL = { line: 76, accent: 98 };
// The two ends of a part's line, and the places of the laptop's points, on the canvas: kept, not made anew every frame.
const ends = [0, 0, 0, 0, 0, 0];
let spots = new Float64Array(3 * 512);
// The laptop's lines of one tone and one strength wait here for each other: a few dozen changes of colour a frame rather
// than one for each line.
const waiting = { line: Array.from({ length: 101 }, () => []), accent: Array.from({ length: 101 }, () => []) };

// A line is a stroke of its own with a flat end (decision of 2026-12-23): browsers hand a lone line to the graphics
// card as a plain rectangle, many hundreds at one go. A path of many lines, or a round end, is cut into triangles
// first, and on a dense screen that took longer than the whole rest of the page. Measure before joining them again.
const line = (x1, y1, x2, y2) => {
    context.beginPath();
    context.moveTo(x1, y1);
    context.lineTo(x2, y2);
    context.stroke();
};

const drawMarks = () => {
    const { marks } = gridMarks(field.scroll, width / ratio, height / ratio);
    const arm = 3.5 * ratio;
    // The marks lean a little away from the pointer: the farthest layer moves the least.
    const dx = -pose.lookX * 8 * ratio;
    const dy = -pose.lookY * 6 * ratio;
    context.strokeStyle = `rgba(${TONES.line}, ${(0.13 * field.power).toFixed(3)})`;
    for (const [x, y] of marks) {
        const cx = x * ratio + dx;
        const cy = y * ratio + dy;
        line(cx - arm, cy, cx + arm, cy);
        line(cx, cy - arm, cx, cy + arm);
    }
};

const drawPart = (part) => {
    // A near part answers the pointer more than a far one: that is what sets them apart in depth.
    const view = {
        yaw: part.yaw + pose.lookX * 0.22 * part.depth, pitch: part.pitch + pose.lookY * 0.14 * part.depth,
        size: part.unit * ratio,
        cx: (part.cx - pose.lookX * 30 * part.depth) * ratio, cy: (part.cy - pose.lookY * 20 * part.depth) * ratio,
    };
    context.strokeStyle = `rgba(${part.accent ? TONES.accent : TONES.line}, ${(part.alpha * field.power * pose.company).toFixed(3)})`;
    // A nearer part is drawn with a heavier line, as a nearer thing is.
    context.lineWidth = ratio * (part.depth > 1 ? 1.5 : 1);
    const see = projector(view);
    for (const [a, b] of part.segments) {
        see(a, 0, ends, 0);
        see(b, 0, ends, 3);
        line(ends[0], ends[1], ends[3], ends[4]);
    }
};

const drawLaptop = () => {
    const alpha = pose.alpha * pose.fade;
    if (alpha <= 0.01) return;
    const see = projector({
        yaw: pose.yaw + pose.lookX * 0.12, pitch: pose.pitch + pose.lookY * 0.08,
        size: pose.size * ratio, cx: pose.cx * ratio, cy: pose.cy * ratio + pose.lift * height,
    });
    for (const { tone, alpha: strength, moved, edges } of laptopParts(pose.open * (1 - pose.close), pose.explode, width / ratio < 900)) {
        if (strength <= 0.02) continue;
        if (spots.length < moved.length) spots = new Float64Array(moved.length);
        for (let index = 0; index < moved.length; index += 3) see(moved, index, spots, index);
        const full = strength * alpha * FULL[tone];
        for (let index = 0; index < edges.length; index += 2) {
            const a = edges[index] * 3;
            const b = edges[index + 1] * 3;
            // Lines farther from the eye are fainter: that alone gives the drawing its depth.
            const depth = 1 - Math.max(0, Math.min(1, ((spots[a + 2] + spots[b + 2]) / 2 + 2.2) / 4.4)) * 0.62;
            const level = Math.round(full * depth);
            if (level > 0) waiting[tone][level].push(spots[a], spots[a + 1], spots[b], spots[b + 1]);
        }
    }
    for (const tone of ['line', 'accent']) {
        waiting[tone].forEach((lines, level) => {
            if (!lines.length) return;
            context.strokeStyle = `rgba(${TONES[tone]}, ${(level / 100).toFixed(2)})`;
            for (let index = 0; index < lines.length; index += 4) line(lines[index], lines[index + 1], lines[index + 2], lines[index + 3]);
            lines.length = 0;
        });
    }
};

// The browser's own number for the frame it is preparing: the same for everything that runs in one frame.
const frame = () => document.timeline?.currentTime ?? null;

const draw = () => {
    queued = false;
    if (!context) return;
    drawnIn = frame();
    context.clearRect(0, 0, width, height);
    context.lineWidth = ratio;
    context.lineCap = 'butt';
    const parts = field.power > 0.01 && field.parts ? partsInView(field.scroll, field.max, width / ratio, height / ratio) : [];
    // Back to front: the marks, what flies behind the laptop, the laptop, what flies before it.
    if (field.power > 0.01) drawMarks();
    parts.filter((part) => part.depth <= 1).forEach(drawPart);
    context.lineWidth = ratio * 1.2;
    drawLaptop();
    parts.filter((part) => part.depth > 1).forEach(drawPart);
};

// Drawn in the frame that asked for it, once everything else that frame changes has changed: a frame later the
// laptop would trail the page. Asked again after that, the drawing waits for the next frame: one drawing a frame.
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

onMounted(() => {
    context = canvas.value.getContext('2d');
    observer = new ResizeObserver(resize);
    observer.observe(canvas.value);
    resize();
});
onBeforeUnmount(() => { observer?.disconnect(); context = undefined; });

defineExpose({ pose, field, render, rest });
</script>

<template>
    <canvas ref="canvas" class="laptop-wire" aria-hidden="true"></canvas>
</template>
