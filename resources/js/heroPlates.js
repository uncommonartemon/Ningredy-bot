// The product plates of the start page's first screen under a mouse (decision of 2026-11-30).
// The pointer's movement leans them the way it goes and they come back to rest in one move,
// without swinging (decision of 2026-12-02); the pointer's place turns each a little, by its
// distance. Pointing at one inspects it the way the
// laptop behind the page is taken apart: the photo lifts off the plate and leaves its outline, a
// scan line passes, the price counts itself again, and the other plates step back. A plate is
// never simply made bigger.
import { gsap } from 'gsap';
import { recounted, swayStep } from './plateMotion.js';

/**
 * @param {Element} scope the start page
 * @returns {{look: (x: number, y: number, moved: number) => void, detach: () => void}}
 */
export function attachPlates(scope) {
    const plates = gsap.utils.toArray('.hero__plate', scope).map((element, index) => {
        const to = (property) => gsap.quickTo(element, property, { duration: 0.9, ease: 'power3.out' });
        gsap.set(element, { transformPerspective: 900 });

        return {
            element, near: [1, 0.55, 0.8][index % 3], x: to('x'), turn: to('rotationY'), nod: to('rotationX'),
            tile: element.querySelector('.hero__plate-tile'), print: element.querySelector('.hero__plate-print'),
            caption: element.querySelector('.hero__plate-caption'), scan: element.querySelector('.hero__plate-scan'),
            price: element.querySelector('.hero__plate-caption em'),
            sway: { angle: 0, velocity: 0 }, open: false, listeners: [],
        };
    });
    let pushed = 0;
    let running = false;

    const step = (time, delta) => {
        const seconds = Math.min(delta, 50) / 1000;
        let moving = false;
        plates.forEach((plate) => {
            // The plate being inspected stands still: it is being looked at.
            plate.sway = swayStep(plate.sway, plate.open ? 0 : pushed * plate.near * 0.6, seconds);
            gsap.set(plate.element, { rotation: plate.sway.angle });
            if (Math.abs(plate.sway.angle) > 0.01 || Math.abs(plate.sway.velocity) > 0.05) moving = true;
        });
        pushed = 0;
        if (!moving) {
            gsap.ticker.remove(step);
            running = false;
        }
    };

    const recount = (plate) => {
        const node = plate.price?.firstChild;
        if (!node) return;
        const price = plate.priceText ?? node.nodeValue;
        plate.priceText = price;
        const run = { settled: 0 };
        gsap.to(run, { settled: 1, duration: 0.55, ease: 'none', overwrite: true,
            onUpdate: () => { node.nodeValue = recounted(price, run.settled); },
            onComplete: () => { node.nodeValue = price; plate.priceText = undefined; } });
        plate.recount = run;
    };
    const inspect = (plate) => {
        plate.open = true;
        gsap.to(plate.element, { z: 46, duration: 0.5, ease: 'power3.out', overwrite: 'auto' });
        gsap.to(plate.tile, { z: 62, y: -8, boxShadow: '0 26px 44px rgba(16, 17, 22, .32)', duration: 0.55, ease: 'power3.out', overwrite: true });
        gsap.to(plate.print, { autoAlpha: 1, duration: 0.3, overwrite: true });
        gsap.to(plate.caption, { z: 20, duration: 0.55, ease: 'power3.out', overwrite: true });
        if (plate.scan) gsap.fromTo(plate.scan, { top: '0%', autoAlpha: 1 }, { top: '100%', autoAlpha: 0, duration: 0.8, ease: 'power2.inOut', overwrite: true });
        recount(plate);
        plates.filter((other) => other !== plate).forEach((other) => gsap.to(other.element, { z: -70, opacity: 0.5, duration: 0.5, ease: 'power3.out', overwrite: 'auto' }));
    };
    const release = (plate) => {
        plate.open = false;
        gsap.to(plate.tile, { z: 0, y: 0, boxShadow: '0 0 0 rgba(16, 17, 22, 0)', duration: 0.5, ease: 'power3.out', overwrite: true });
        gsap.to(plate.print, { autoAlpha: 0, duration: 0.25, overwrite: true });
        gsap.to(plate.caption, { z: 0, duration: 0.5, ease: 'power3.out', overwrite: true });
        plates.forEach((each) => gsap.to(each.element, { z: 0, opacity: 1, duration: 0.5, ease: 'power3.out', overwrite: 'auto' }));
    };
    // Over a plate the pointer turns that plate by where it is on the plate itself.
    const turnUnder = (plate, event) => {
        const box = plate.element.getBoundingClientRect();
        plate.turn(((event.clientX - box.left) / box.width - 0.5) * 18);
        plate.nod(-((event.clientY - box.top) / box.height - 0.5) * 14);
    };
    plates.forEach((plate) => {
        const handlers = [['pointerenter', () => inspect(plate)], ['pointerleave', () => release(plate)], ['pointermove', (event) => turnUnder(plate, event)]];
        handlers.forEach(([name, handler]) => plate.element.addEventListener(name, handler));
        plate.listeners = handlers;
    });

    return {
        look(x, y, moved) {
            plates.forEach((plate) => {
                plate.x(-x * 34 * plate.near);
                if (!plate.open) {
                    plate.turn(x * 10 * plate.near);
                    plate.nod(-y * 8 * plate.near);
                }
            });
            pushed += Math.max(-40, Math.min(40, moved));
            if (!running && Math.abs(pushed) > 0.5) {
                running = true;
                gsap.ticker.add(step);
            }
        },
        detach() {
            gsap.ticker.remove(step);
            plates.forEach((plate) => {
                plate.listeners.forEach(([name, handler]) => plate.element.removeEventListener(name, handler));
                gsap.killTweensOf([plate.element, plate.tile, plate.print, plate.caption, plate.scan, plate.recount].filter(Boolean));
                if (plate.priceText !== undefined && plate.price?.firstChild) plate.price.firstChild.nodeValue = plate.priceText;
            });
        },
    };
}
