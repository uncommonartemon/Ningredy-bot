// A page is fetched ahead only when the pointer itself comes to its link (decision of 2026-12-24). While a page scrolls,
// links pass under a resting pointer and the browser reports each as entered; Inertia's Link would fetch a whole page
// for every one of them. The enter of a marked link is therefore held back until the pointer has moved inside it, and
// then handed on, so the Link does what it always does. The rest - leaving, clicks, focus, the look under the pointer -
// is not touched. A tap has no such movement: the page is opened by the click alone.
const MARK = 'data-hover-intent';

/** One pointer is over one link at most, so one is remembered. The answers say what the page is to do with the event. */
export function createHoverIntent() {
    let waiting = null;
    let x = null;
    let y = null;
    return {
        /** True: the event is to be held back. An untrusted enter is the one handed on below, or a script's own. */
        enter({ target, isTrusted }) {
            if (!isTrusted || !target?.hasAttribute?.(MARK)) return false;
            waiting = target;
            return true;
        },
        /** The link the pointer has now come to by itself, once; otherwise null. */
        move({ target, screenX, screenY }) {
            // A browser may repeat a move in place after a layout change; only other coordinates are a movement.
            if (screenX === x && screenY === y) return null;
            x = screenX;
            y = screenY;
            if (!waiting?.contains(target)) return null;
            const link = waiting;
            waiting = null;
            return link;
        },
        leave({ target }) {
            if (target === waiting) waiting = null;
        },
    };
}

let started = false;

export function startHoverIntent() {
    if (started || typeof document === 'undefined') return;
    started = true;
    const intent = createHoverIntent();
    // `mouseenter` and `mouseleave` do not bubble; on the document they are seen in the capture phase only, which is
    // also before the link's own handler.
    const listen = (type, handler) => document.addEventListener(type, handler, { capture: true, passive: true });
    listen('mouseenter', (event) => { if (intent.enter(event)) event.stopPropagation(); });
    listen('mouseleave', (event) => intent.leave(event));
    listen('pointermove', (event) => intent.move(event)?.dispatchEvent(new MouseEvent('mouseenter')));
}
