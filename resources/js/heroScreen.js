// The showcase of the start page's line laptop (decision of 2026-12-05): the screen of the laptop
// drawn behind the page is lit and shows the shop's products. This module stands the laptop where
// its screen fills the room the words leave, and lays the plate with the products onto the screen
// exactly as it is drawn, so the plate opens with the lid, turns with the pointer and leaves with
// the scroll. Opening a product's row inspects it: one scan line passes and the price counts
// itself again.
import { gsap } from 'gsap';
import { plateSize, quadMatrix, recounted } from './screenStage.js';

// Where an element lies inside one of its ancestors by the page's layout alone: a move in
// progress (a line still rising, a block fading away) does not shift what is measured.
const placeWithin = (element, ancestor) => {
    let left = 0;
    let top = 0;
    for (let node = element; node && node !== ancestor; node = node.offsetParent) {
        left += node.offsetLeft;
        top += node.offsetTop;
    }

    return { left, top, width: element.offsetWidth, height: element.offsetHeight };
};

/**
 * @param {HTMLElement} hero the scene the laptop belongs to
 * @param {{screenOf: Function, standFor: Function, follow: Function}} wire the drawing behind the page
 * @param {{stance: {open: number, yaw: number, pitch: number}, top: () => number, pinned: boolean, moved: () => void}} options
 *   the lid and the turn the laptop rests in; top is where the scene stands in the window when it is at rest: under the
 *   header, wherever on the page the scene itself is; pinned keeps the plate with the drawing while the
 *   page is scrolled; moved is called when what the laptop stands beside changed its size
 * @returns {{stand: () => ({x: number, y: number, scale: number}|null), detach: () => void}}
 */
export function attachScreen(hero, wire, { stance, top, pinned, moved }) {
    const plate = hero.querySelector('.hero__screen');
    let width = 0;
    let height = 0;
    // Where the scene stands in the window at rest.
    let origin = { left: 0, top: 0 };

    // What the laptop stands beside can change after it stood: a font arrives, a number is read
    // in, a line is fitted again. Whenever one of those blocks changes its size, the page is
    // asked to stand the laptop again.
    let asked = 0;
    let watching = false;
    const watcher = new ResizeObserver(() => {
        cancelAnimationFrame(asked);
        asked = requestAnimationFrame(() => moved?.());
    });
    // Each block is watched once: watching it again would report its size anew, and so without end.
    const watch = () => {
        if (watching) return;
        watching = true;
        hero.querySelectorAll('.hero__word-inner, .hero__copy, .hero__stats').forEach((block) => watcher.observe(block));
    };

    const place = (quad) => {
        // Gone dark with the first screen, the plate is not moved any more; it is placed again in the frame it comes back.
        if (plate.style.visibility === 'hidden') return;
        // A plate that is part of the scene is laid out from where the scene is now, the drawing having come with it.
        const box = pinned ? null : hero.getBoundingClientRect();
        const points = box ? quad.map(([x, y]) => [x - box.left, y - box.top]) : quad;
        const matrix = width ? quadMatrix(width, height, points) : null;
        // A screen seen from its edge or from behind shows nothing.
        plate.style.transform = matrix ? `matrix3d(${matrix.map((value) => value.toFixed(10)).join(',')})` : 'scale(0)';
    };

    return {
        /**
         * Measures the room beside the words and under the header, and sizes the plate for the
         * screen that fills it. Returns where the laptop must stand; null when there is no room.
         */
        stand() {
            origin = { left: hero.getBoundingClientRect().left + window.scrollX, top: top() };
            const inWindow = (rect) => ({ ...rect, left: rect.left + origin.left, top: rect.top + origin.top });
            const lines = [...hero.querySelectorAll('.hero__word')].map((line) => {
                const at = placeWithin(line, hero);
                const size = parseFloat(getComputedStyle(line).fontSize);
                // A line's box is as wide as the page; its letters end where the text does.
                return inWindow({ left: at.left, top: at.top + size * 0.16, width: line.firstElementChild.offsetWidth, height: at.height - size * 0.16 });
            });
            const foot = [...hero.querySelectorAll('.hero__copy, .hero__stats')].map((block) => inWindow(placeWithin(block, hero)));
            const gap = Math.max(20, Math.min(hero.clientWidth * 0.03, 48));
            const keepClear = [...lines, ...foot].map((rect) => ({ left: rect.left - gap, top: rect.top - gap * 0.4, width: rect.width + gap * 2, height: rect.height + gap * 0.8 }));
            const first = lines[0] ?? { top: origin.top };
            const room = { left: origin.left, top: first.top, width: hero.clientWidth, height: Math.max(0, origin.top + hero.offsetHeight - first.top) };
            const rest = wire.standFor(room, stance, keepClear);
            if (!rest) {
                width = 0;
                return null;
            }
            // The plate is as large of its own as the screen is drawn at rest, so its text is set
            // at the size it is read at.
            const size = plateSize(wire.screenOf({ ...stance, ...rest }));
            width = Math.round(size.width);
            height = Math.round(size.height);
            plate.style.width = `${width}px`;
            plate.style.height = `${height}px`;
            wire.follow(place);
            watch();

            return rest;
        },
        detach() {
            watcher.disconnect();
            cancelAnimationFrame(asked);
            wire.follow(null);
            ['width', 'height', 'transform'].forEach((property) => plate.style.removeProperty(property));
        },
    };
}

// Puts back the price being counted, if one is: a row opened meanwhile lets the earlier price stand.
let settle;

/**
 * A row of the showcase was opened: one scan line passes down the screen and the row's price
 * counts itself again. The scan is the only thing that ever crosses a photo, for that one pass.
 * @param {HTMLElement} plate the showcase
 * @param {Element} row the row that was opened
 */
export function inspectRow(plate, row) {
    const scan = plate?.querySelector('.hero__screen-scan');
    if (scan) gsap.fromTo(scan, { top: '0%', autoAlpha: 1 }, { top: '100%', autoAlpha: 0, duration: 0.6, ease: 'power2.inOut', overwrite: true });
    settle?.();
    const node = row?.querySelector('.hero__pane-price')?.firstChild;
    if (!node) return;
    const price = node.nodeValue;
    const run = { settled: 0 };
    const tween = gsap.to(run, { settled: 1, duration: 0.5, ease: 'none', onUpdate: () => { node.nodeValue = recounted(price, run.settled); }, onComplete: () => settle?.() });
    settle = () => {
        tween.kill();
        node.nodeValue = price;
        settle = undefined;
    };
}
