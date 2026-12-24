// The show behind the start page below its first screen (decision of 2026-12-24): one scene of lines, drawn by the scroll.
// A pen draws the laptop beside the first words; it comes apart beside the text that says how it is checked; its lines become
// a machine under repair, a carton with a new one rising from it and a graphics card, one for each way into the catalog; they
// loosen into a field of parts behind the brands, and fly together into the laptop again, which shuts under the last words.
// One list of acts holds all of it: at any scroll either one figure stands or the lines are on their way between two.
// Nothing here knows the page or a clock: the page measures its rooms and asks what is drawn.
import { OPEN, draft, figureOf, fitIn, sheetFor } from './lineFigures.js';
import { matchLines } from './lineMorph.js';

/** Which figure belongs to which way into the catalog. */
const WAY_FIGURES = { restored: 'repair', new: 'carton', parts: 'card' };

/** What the machine does and how it is turned at each place of its two acts; `draw` is how far the pen has got, `glow` how lit its screen is. */
const whole = { open: OPEN, explode: 0, spread: 0, flung: 0, draw: 1, glow: 1, boot: 1 };
const apart = { ...whole, explode: 1, glow: 0.35 };
const MACHINE = {
    rest: { ...whole, yaw: -0.5, pitch: 0.3 },
    leaving: { ...whole, yaw: -0.66, pitch: 0.36 },
    parting: { ...whole, explode: 0.6, glow: 0.7, yaw: -0.36, pitch: 0.4 },
    parted: { ...apart, yaw: -0.16, pitch: 0.42 },
    burst: { ...apart, spread: 1, flung: 1, yaw: 0.16, pitch: 0.46 },
    held: { ...apart, spread: 1, flung: 1.4, yaw: 0.46, pitch: 0.5 },
    back: { ...apart, spread: 1, flung: 1.4, boot: 0, yaw: -0.62, pitch: 0.5 },
    seating: { ...apart, boot: 0, yaw: -0.2, pitch: 0.44 },
    joined: { ...whole, glow: 0.5, boot: 0, yaw: 0.2, pitch: 0.36 },
    awake: { ...whole, yaw: 0.36, pitch: 0.3 },
    under: { ...whole, yaw: 0.46, pitch: 0.32 },
    shut: { ...whole, open: 0, glow: 0, yaw: 0.66, pitch: 0.55 },
};
const still = { draw: 1, glow: 0, boot: 1 };
/** The other figures at the beginning and at the end of their acts. */
const ACTS = {
    repair: [{ ...still, work: 0, glow: 0.5, yaw: 0.55, pitch: 0.5 }, { ...still, work: 1, glow: 0.7, yaw: 0.28, pitch: 0.44 }],
    carton: [{ ...still, flaps: 0, rise: 0, open: 0, yaw: -0.62, pitch: 0.42 }, { ...still, flaps: 1, rise: 1, open: 1, glow: 1, yaw: -0.36, pitch: 0.36 }],
    card: [{ ...still, turn: 0, pass: 0, yaw: 0.42, pitch: 0.86 }, { ...still, turn: 6, pass: 1, yaw: 0.06, pitch: 0.98 }],
    field: [{ ...still, pass: 0, yaw: -0.1, pitch: 0.06 }, { ...still, pass: 1, yaw: 0.1, pitch: 0.06 }],
};
/**
 * The strength of the scene: full, a little less under the last words, and half where a narrow window has no place beside the
 * text about the shop and the whole of it is read over the laptop.
 */
export const LIGHTS = { full: 1, under: 0.8, behind: 0.5 };

const between = (from, to, share) => Object.fromEntries(Object.keys(from).map((key) => [key, from[key] + (to[key] - from[key]) * share]));

/**
 * The acts of the show in the order of the scroll.
 * @param {object} page
 * @param {boolean} page.wide whether there is room for the drawing beside the text
 * @param {number} page.header the height of what stands over the page's top
 * @param {number} page.width the window's width
 * @param {number} page.height the window's height
 * @param {number} page.max the length of the scroll, counted from the first scene
 * @param {{top: number, bottom: number}} page.manifesto where that text stands, in the same count
 * @param {{top: number, bottom: number}} page.stage the stretch of the page where the laptop stands apart alone
 * @param {{key: string, top: number, bottom: number}[]} page.ways
 * @param {{top: number, bottom: number}|null} page.brands
 * @param {{top: number, bottom: number}} page.foot the stretch where it goes back together alone
 * @param {{top: number, bottom: number}} page.outro
 * @param {{rest: object, beside: object, stage: object, over: object, corner: object}} page.rooms where a figure has room in the
 *   window: by the first scene's words, beside the text, alone, over a way's words, and beside a short word
 * @returns {{figure: string, arrive: number, leave: number, settle: number, places: object[]}[]} a figure stands from `arrive`
 *   to `leave`; from there to the next one's arrival its lines are on their way
 */
export function showActs({ wide, header, width, height: h, max, manifesto, stage, ways, brands, foot, outro, rooms }) {
    const aspect = width / h;
    const stood = (figure, at, stance, room, light = LIGHTS.full) => {
        const state = { ...stance, ...(figure === 'field' ? { aspect } : {}), light };
        // A window is taller than wide on a phone: the stack has room as a column there, and stays one.
        if ('spread' in state && !wide) state.spread = 0;
        // The field is the window's own depth: it stands in all of it.
        const view = figure === 'field' ? { cx: width / 2, cy: h / 2, size: h / 6 } : fitIn(figureOf(figure, !wide), state, room);

        return { at, ...state, ...view };
    };
    // The laptop is measured on the way too where it closes or parts: it must not grow out of its room between two places.
    const joining = (from, to, begin, end, room) => [0.25, 0.5, 0.75].map((share) => stood('machine', begin + (end - begin) * share, between(from, to, share), room));
    const M = MACHINE;
    // On a narrow window the first scene keeps a place for the laptop between its words and its button: there the laptop goes
    // up with the page until its place reaches the header.
    const ride = wide ? 0 : Math.max(0, rooms.rest.top - header);
    const risen = { ...rooms.rest, top: rooms.rest.top - ride };
    const middle = (manifesto.top + manifesto.bottom - h) / 2;
    const first = ways[0]?.top ?? foot.top;
    const acts = [{
        figure: 'machine', arrive: -Infinity, leave: first - h * 0.8,
        places: [
            stood('machine', -h * 0.8, { ...M.rest, draw: 0 }, rooms.rest),
            { ...stood('machine', 0, M.rest, rooms.rest), steady: true },
            ...(wide ? [] : [{ ...stood('machine', ride, M.rest, risen), steady: true }]),
            stood('machine', wide ? manifesto.top - h * 0.72 : ride + h * 0.1, M.leaving, risen),
            stood('machine', middle, M.parting, rooms.beside, wide ? LIGHTS.full : LIGHTS.behind),
            stood('machine', stage.top - h * 0.5, M.parted, rooms.beside, wide ? LIGHTS.full : LIGHTS.behind),
            stood('machine', stage.top - h * 0.06, M.burst, rooms.stage),
            stood('machine', first - h * 0.35, M.held, rooms.stage),
        ],
    }];
    ways.forEach((way, index) => {
        const name = WAY_FIGURES[way.key] ?? 'card';
        const [arrive, leave] = [way.top - h * 0.32, way.top + h * 0.22];
        const room = name === 'carton' ? rooms.corner : rooms.over;
        const [from, to] = ACTS[name];
        acts.push({ figure: name, arrive, leave, places: [stood(name, arrive - h * 0.1, from, room), ...(name === 'carton' ? [0.35, 0.7].map((share) => stood(name, arrive + (leave - arrive) * share, between(from, to, share), room)) : []), stood(name, leave, to, room)] });
    });
    if (brands) {
        const [arrive, leave] = [brands.top - h * 0.5, Math.max(brands.top - h * 0.2, brands.bottom - h * 0.72)];
        acts.push({ figure: 'field', arrive, leave, places: [{ ...stood('field', arrive - h * 0.6, ACTS.field[0]) }, { ...stood('field', leave + h * 0.6, ACTS.field[1]), steady: true }] });
    }
    const [seated, joined, end] = [foot.top + h * 0.2, outro.top - h * 0.58, Math.max(outro.top, Math.min(max, outro.bottom - h * 0.3) - h * 0.05)];
    acts.push({
        figure: 'machine', arrive: foot.top - h * 0.14, leave: Infinity,
        places: [
            stood('machine', foot.top - h * 0.5, M.back, rooms.stage),
            stood('machine', foot.top - h * 0.1, { ...M.back, flung: 1.1 }, rooms.stage),
            stood('machine', seated, M.seating, rooms.stage),
            ...joining(M.seating, M.joined, seated, joined, rooms.stage).map((place) => ({ ...place, steady: true })),
            { ...stood('machine', joined, M.joined, rooms.stage), steady: true },
            stood('machine', outro.top - h * 0.4, M.awake, rooms.stage, LIGHTS.under),
            stood('machine', outro.top - h * 0.12, M.under, rooms.stage, LIGHTS.under),
            stood('machine', end, M.shut, rooms.stage, LIGHTS.under),
        ],
    });

    // On a short page or a tall window two places may change their order: the later one waits for the earlier.
    let reached = -Infinity;
    const wait = (at) => { reached = Math.max(reached, at); return reached; };
    acts.forEach((act) => {
        act.arrive = wait(act.arrive);
        act.leave = wait(act.leave);
        act.settle = h * 0.1;
        let before = -Infinity;
        for (const place of act.places) { before = Math.max(before, place.at); place.at = before; }
    });

    return acts;
}

/**
 * The state of an act's figure at a scroll position, written into a state the caller keeps.
 * @param {{places: object[]}} act
 * @param {number} scroll counted from the first scene
 * @param {object} state
 */
export function stateAt({ places }, scroll, state) {
    let next = places.findIndex(({ at }) => at > scroll);
    if (next === -1) next = places.length;
    const from = places[Math.max(0, next - 1)];
    const to = places[Math.min(next, places.length - 1)];
    const share = to.at > from.at ? Math.max(0, (scroll - from.at) / (to.at - from.at)) : 0;
    // The turn never eases: it goes on through the places.
    const eased = to.steady ? share : share * share * (3 - 2 * share);
    for (const key in from) if (key !== 'at' && key !== 'steady') state[key] = from[key] + (to[key] - from[key]) * (key === 'yaw' ? share : eased);

    return state;
}

/**
 * What is drawn at a scroll position.
 * @param {ReturnType<typeof showActs>} acts
 * @param {number} scroll
 * @returns {{act: number, next: number|null, share: number, solid: number}} the act whose figure stands and how solid its
 *   surfaces are; on the way to another, that one and how far the lines have come
 */
export function sceneAt(acts, scroll) {
    const act = acts.findIndex(({ leave }) => scroll < leave);
    const { arrive, leave, settle } = acts[act];
    if (scroll < arrive) {
        const from = acts[act - 1].leave;

        return { act: act - 1, next: act, share: (scroll - from) / (arrive - from), solid: 0 };
    }

    return { act, next: null, share: 0, solid: Math.max(0, Math.min(1, (scroll - arrive) / settle, (leave - scroll) / settle)) };
}

/**
 * The still page's figures, for a visitor who asked for less motion: one for every part of the page, each at its own place in
 * the document and measured from the top of its part.
 * @param {object} page as for the acts, its places counted from the document's top
 * @returns {{figure: string, state: object, top: number, height: number}[]}
 */
export function stillFigures({ wide, header, width, height: h, rooms, hero, stage, ways, brands, outro }) {
    const stand = (figure, part, stance, room, light = LIGHTS.full) => {
        const state = { ...stance, light };
        if ('spread' in state && !wide) state.spread = 0;

        return { figure, state: { ...state, ...fitIn(figureOf(figure, !wide), state, room) }, top: part.top, height: part.bottom - part.top };
    };
    // The rooms are the window's; a part's own begin at its top.
    const lifted = (room, by) => ({ ...room, top: room.top - by });
    const within = (part) => ({ ...rooms.stage, top: h * 0.04, height: part.bottom - part.top - h * 0.08 });
    const figures = [stand('machine', hero, MACHINE.rest, lifted(rooms.rest, header)), stand('machine', stage, MACHINE.burst, within(stage))];
    for (const way of ways) {
        const name = WAY_FIGURES[way.key] ?? 'card';
        // The room over a way's words, wherever its words begin.
        figures.push(stand(name, way, ACTS[name][1], lifted(name === 'carton' ? rooms.corner : rooms.over, header * 0.5)));
    }
    if (brands) {
        const tall = brands.bottom - brands.top;
        const high = Math.min(tall, h * 1.1);
        const state = { ...between(...ACTS.field, 0.5), aspect: width / high, light: LIGHTS.full, cx: width / 2, cy: tall / 2, size: high / 6 };
        figures.push({ figure: 'field', state, top: brands.top, height: tall });
    }
    figures.push(stand('machine', outro, MACHINE.awake, within(outro), LIGHTS.under));

    return figures;
}

const plans = new Map();
/**
 * How the lines of an act's figure go over into the next one's. It depends on the two figures alone and not on the window, so
 * it is worked out once: both are laid out as they stand when they meet.
 */
export function planOf(from, to, plain) {
    const key = `${from}>${to}:${plain}`;
    if (!plans.has(key)) {
        const laid = (name, end) => {
            const item = figureOf(name, plain);
            const stance = name === 'machine' ? { ...(end ? MACHINE.held : MACHINE.back), ...(plain ? { spread: 0 } : {}) } : ACTS[name][end];
            const [width, height] = plain ? [360, 740] : [1440, 900];
            const state = { ...stance, aspect: width / height, light: 1 };
            const view = name === 'field' ? { cx: width / 2, cy: height / 2, size: height / 6 } : fitIn(item, state, { left: 0, top: 0, width, height });

            return { ends: draft(item, { ...state, ...view }, sheetFor(item.count)).ends, names: item.bodies.flatMap((part) => Array(part.edges.length / 2).fill(part.name)) };
        };
        plans.set(key, matchLines(laid(from, 1), laid(to, 0)));
    }

    return plans.get(key);
}
