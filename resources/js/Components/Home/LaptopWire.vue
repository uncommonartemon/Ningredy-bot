<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { gridMarks, partsInView } from '../../depthField';
import { laptopLines, lidCorners, project, projector, screenCorners } from '../../laptopWire';
import { standIn } from '../../screenStage';

// The canvas behind the start page: the laptop, and the depth around it - registration marks far
// behind and loose parts in flight (decision of 2026-11-28). The page owns the pose and the field
// (it ties both to the scroll) and calls render() when either changed; nothing is redrawn while
// nothing moves. The laptop's screen carries the page's showcase (decision of 2026-12-05): the
// page is told where the screen was drawn, in the same frame, and can ask where the laptop must
// stand for its screen to fill a room of the page.
const canvas = ref(null);
const pose = {
    open: 0, explode: 0, yaw: -0.6, pitch: 0.34, x: 0, y: 0, scale: 1, alpha: 1,
    // The entrance fades the drawing in and the last scene closes the lid; both are kept
    // apart from the values the scroll writes, so the two never fight over one number.
    fade: 1, close: 0,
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
let follower;

const ACCENT = '128, 255, 219';
const LINE = '214, 220, 236';
// The two ends of the line being drawn, on the screen: kept, not made anew for every line.
const from = [0, 0, 0];
const to = [0, 0, 0];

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
    context.strokeStyle = `rgba(${LINE}, ${(0.13 * field.power).toFixed(3)})`;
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
    context.strokeStyle = `rgba(${part.accent ? ACCENT : LINE}, ${(part.alpha * field.power).toFixed(3)})`;
    // A nearer part is drawn with a heavier line, as a nearer thing is.
    context.lineWidth = ratio * (part.depth > 1 ? 1.5 : 1);
    const see = projector(view);
    for (const [a, b] of part.segments) {
        see(a, from);
        see(b, to);
        line(from[0], from[1], to[0], to[1]);
    }
};

// Pixels per unit of the laptop's own space at its centre, for a drawing surface of that size.
const unit = (across, down) => Math.min(across, down * 1.5) * 0.17;
// How a stance is seen on a surface of that size: the turn (the pointer adds a little), the size
// and the centre's place.
const viewOf = (stance, across, down) => ({
    yaw: stance.yaw + (stance.lookX ?? 0) * 0.12, pitch: stance.pitch + (stance.lookY ?? 0) * 0.08,
    size: unit(across, down) * stance.scale,
    cx: across * (0.5 + stance.x), cy: down * (0.54 + stance.y + (stance.lift ?? 0)),
});

const drawLaptop = () => {
    const alpha = pose.alpha * pose.fade;
    if (alpha <= 0.01) return;
    const view = viewOf(pose, width, height);
    const see = projector(view);
    const { segments, labels } = laptopLines(pose.open * (1 - pose.close), pose.explode);
    // Lines of one tone and one strength (in hundredths) are drawn one after another: a few dozen
    // changes of colour a frame rather than one for each of the drawing's lines.
    const strokes = { line: [], accent: [] };
    for (const segment of segments) {
        if (segment.alpha <= 0.02) continue;
        see(segment.a, from);
        see(segment.b, to);
        // Lines farther from the eye are fainter: that alone gives the drawing its depth.
        const depth = 1 - Math.max(0, Math.min(1, ((from[2] + to[2]) / 2 + 2.2) / 4.4)) * 0.62;
        const level = Math.round(segment.alpha * depth * alpha * (segment.tone === 'accent' ? 90 : 50));
        if (level > 0) (strokes[segment.tone][level] ??= []).push(from[0], from[1], to[0], to[1]);
    }
    for (const tone of ['line', 'accent']) {
        const color = tone === 'accent' ? ACCENT : LINE;
        strokes[tone].forEach((ends, level) => {
            context.strokeStyle = `rgba(${color}, ${(level / 100).toFixed(2)})`;
            for (let index = 0; index < ends.length; index += 4) line(ends[index], ends[index + 1], ends[index + 2], ends[index + 3]);
        });
    }
    // On a narrow screen the drawing lies under the page's own text: its part names would be
    // words on top of words, so they are left out there.
    if (width / ratio < 900) return;
    context.font = `600 ${13 * ratio}px "Manrope Variable", sans-serif`;
    context.textBaseline = 'middle';
    for (const label of labels) {
        if (label.alpha <= 0.02) continue;
        const [x, y] = see(label.at);
        context.fillStyle = `rgba(${ACCENT}, ${(label.alpha * alpha).toFixed(3)})`;
        context.fillText(label.text, x + 8 * ratio, y - 12 * ratio);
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
    context.lineWidth = ratio;
    drawLaptop();
    parts.filter((part) => part.depth > 1).forEach(drawPart);
    // Whatever lies on the screen is moved in the frame the screen was drawn in, not one ahead of it.
    follower?.(screenOf(pose));
};

// The corners of the laptop's screen for a stance, in the page's own pixels (the canvas fills the
// window): top left, top right, bottom right, bottom left.
const screenOf = (stance) => {
    const view = viewOf(stance, width / ratio, height / ratio);

    return screenCorners(stance.open * (1 - (stance.close ?? 0)), stance.explode ?? 0).map((corner) => project(corner, view).slice(0, 2));
};

/**
 * Where the laptop must stand for its lid to fill a room of the window as far as it can while
 * its screen touches nothing given to keep clear of. The lid's frame is a line and may pass
 * behind the page's text like the rest of the drawing; the lit screen may not.
 * @param {{left: number, top: number, width: number, height: number}} room in the window's pixels
 * @param {{open: number, yaw: number, pitch: number}} stance the lid and the turn it will rest in
 * @param {{left: number, top: number, width: number, height: number}[]} keepClear
 * @returns {{x: number, y: number, scale: number}|null} the pose's place and size
 */
const standFor = (room, stance, keepClear = []) => {
    const across = width / ratio;
    const down = height / ratio;
    if (!(across > 0 && down > 0)) return null;
    const drawn = (corners) => corners.map((corner) => project(corner, { yaw: stance.yaw, pitch: stance.pitch, size: 1, cx: 0, cy: 0 }).slice(0, 2));
    const stand = standIn(drawn(screenCorners(stance.open)), drawn(lidCorners(stance.open)), room, keepClear);

    return stand ? { x: stand.cx / across - 0.5, y: stand.cy / down - 0.54, scale: stand.size / unit(across, down) } : null;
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

defineExpose({ pose, field, render, rest, screenOf, standFor, follow: (callback) => { follower = callback; } });
</script>

<template>
    <canvas ref="canvas" class="laptop-wire" aria-hidden="true"></canvas>
</template>
