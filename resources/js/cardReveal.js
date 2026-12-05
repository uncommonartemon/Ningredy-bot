// A product card comes into view (decision of 2026-12-05): the first time a card enters the
// window it rises into its place and its photo settles, once. Cards that come in together - a
// row, or the first screen of the list - follow one another by rows, left to right. A card
// outside the window waits for the visitor to reach it, and a visitor who asked for no motion
// gets the cards as they are.
//
// One IntersectionObserver serves every card. The motion itself is in app.css (`.card-reveal`);
// this module says when a card starts and how long it waits for its neighbours, and takes the
// classes off again when the card has arrived, so they never meet the list's own moves. While
// one page gives way to another the cards stand as they are (navigation-transitions.css).

// The wait between two cards that came in together, and after how many of them the wait stops
// growing: a full screen of cards must not take seconds to appear.
export const STEP = 45;
export const LONGEST_QUEUE = 6;
// The motion's longest part (the photo) in app.css ends before this; then the classes go.
const ARRIVED_AFTER = 760;
// Two boxes whose tops differ by less than this stand in one row.
const SAME_ROW = 4;

/**
 * The place in the queue of each card that came into view together: by rows from the top, left
 * to right inside a row, the place capped so that late cards do not wait long.
 * @param {{top: number, left: number}[]} boxes
 * @param {number} longest the last place a card can get
 * @returns {number[]} a place for each box, in the order the boxes were given
 */
export function queue(boxes, longest = LONGEST_QUEUE) {
    const order = boxes.map((box, index) => ({ box, index }))
        .sort((a, b) => a.box.top - b.box.top || a.box.left - b.box.left);
    // Rows are told apart from the top down, so that a hair's difference in two tops does not
    // send the right neighbour ahead of the left one.
    let row = 0;
    let rowTop = order[0]?.box.top ?? 0;
    for (const item of order) {
        if (item.box.top - rowTop >= SAME_ROW) {
            row += 1;
            rowTop = item.box.top;
        }
        item.row = row;
    }
    order.sort((a, b) => a.row - b.row || a.box.left - b.box.left);
    const places = new Array(boxes.length);
    order.forEach((item, place) => { places[item.index] = Math.min(place, longest); });

    return places;
}

/**
 * From which side a card comes in: one found by scrolling down rises from below, one found on
 * the way back up comes down from above.
 * @param {{top: number}} box the card's place in the window when it came into view
 * @returns {1|-1} 1 from below, -1 from above
 */
export function side(box) {
    return box.top < 0 ? -1 : 1;
}

const WAITING = 'card-reveal';
const COMING = 'card-reveal--in';
const timers = new WeakMap();
let observer;
let arrived = [];
let frame = 0;

const still = () => typeof window === 'undefined' || typeof IntersectionObserver !== 'function'
    || window.matchMedia('(prefers-reduced-motion: reduce)').matches;

const settle = (card) => {
    clearTimeout(timers.get(card));
    timers.delete(card);
    card.classList.remove(WAITING, COMING);
    card.style.removeProperty('--reveal-wait');
    card.style.removeProperty('--reveal-from');
};

const start = () => {
    frame = 0;
    const cards = arrived.filter((card) => card.isConnected && card.classList.contains(WAITING));
    arrived = [];
    const boxes = cards.map((card) => card.getBoundingClientRect());
    const places = queue(boxes);
    cards.forEach((card, index) => {
        const wait = places[index] * STEP;
        card.style.setProperty('--reveal-wait', `${wait}ms`);
        card.style.setProperty('--reveal-from', String(side(boxes[index])));
    });
    // The side a card comes from must be drawn before the card starts, or it would start from
    // the other one.
    requestAnimationFrame(() => cards.forEach((card, index) => {
        if (!card.classList.contains(WAITING)) return;
        card.classList.add(COMING);
        timers.set(card, setTimeout(() => settle(card), places[index] * STEP + ARRIVED_AFTER));
    }));
};

const watcher = () => {
    observer ??= new IntersectionObserver((entries) => {
        for (const entry of entries) {
            if (!entry.isIntersecting) continue;
            observer.unobserve(entry.target);
            arrived.push(entry.target);
        }
        if (arrived.length && !frame) frame = requestAnimationFrame(start);
    }, { threshold: 0.06 });

    return observer;
};

/**
 * `v-card-reveal` on a card: hidden until it first enters the window, then shown once.
 */
export const vCardReveal = {
    mounted(card) {
        if (still()) return;
        card.classList.add(WAITING);
        watcher().observe(card);
    },
    // A card that leaves is left as it is: one still waiting must not show up on its way out.
    beforeUnmount(card) {
        observer?.unobserve(card);
        clearTimeout(timers.get(card));
        timers.delete(card);
    },
};
