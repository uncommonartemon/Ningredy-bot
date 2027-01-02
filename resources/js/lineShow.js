// The show behind the start page below its first screen (decision of 2026-12-24): one scene of lines, drawn by the scroll.
// A pen draws the laptop beside the question what is in the buyer's computer, and it comes apart under the answers; its lines
// become the goods of the first pair beside the comparison of new and used, a carton with a new one rising from it and a machine with a
// tag over the words of the conditions; they loosen into a field of parts behind the brands, and fly together into the laptop
// again, which shuts under the last words.
// One list of acts holds all of it: at any scroll either one figure stands or the lines are on their way between two.
// Nothing here knows the page or a clock: the page measures its rooms and asks what is drawn.
import { OPEN, draft, figureOf, fitIn, sheetFor } from './lineFigures.js';
import { matchLines } from './lineMorph.js';

/** The kinds of goods the scene has a figure of, by the page's own word for the kind (App\Services\Catalog\HomeGoods). */
const KIND_FIGURES = { ram: 'modules', ssd: 'drives', cpu: 'chips', gpu: 'card', laptop: 'notebook' };
/** Which figure belongs to the comparison, by the kind of its first pair, and to each condition. */
const WAY_FIGURES = { ...KIND_FIGURES, new: 'carton', open_box: 'carton', used: 'tagged', refurbished: 'tagged' };
/** The comparison without a figure: with no pair, or one of a kind that is not drawn, no goods stand beside its words. */
export const BARE = 'bare';

/** What the part with the comparison is known by to the scene. */
export const comparedFigure = (pairs) => (Object.hasOwn(KIND_FIGURES, pairs[0]?.kind ?? '') ? pairs[0].kind : BARE);

/**
 * The parts of the page that have a figure, in its order: neighbours with one figure share it, from the first one's place to
 * the last one's.
 * @param {string[]} keys
 * @returns {{key: string, first: number, last: number}[]} the places of the first and the last of them among the keys
 */
export const figureParts = (keys) => keys.reduce((parts, key, index) => {
    const before = parts.at(-1);
    if (before && WAY_FIGURES[before.key] === WAY_FIGURES[key]) before.last = index;
    else parts.push({ key, first: index, last: index });

    return parts;
}, []);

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
    tagged: [{ ...still, work: 0, glow: 0.5, yaw: 0.55, pitch: 0.5 }, { ...still, work: 1, glow: 0.7, yaw: 0.28, pitch: 0.44 }],
    carton: [{ ...still, flaps: 0, rise: 0, open: 0, yaw: -0.62, pitch: 0.42 }, { ...still, flaps: 1, rise: 1, open: 1, glow: 1, yaw: -0.36, pitch: 0.36 }],
    notebook: [{ ...still, open: OPEN * 0.7, glow: 0.5, yaw: 0.5, pitch: 0.42 }, { ...still, open: OPEN, glow: 0.8, yaw: 0.2, pitch: 0.36 }],
    modules: [{ ...still, apart: 0, yaw: -0.5, pitch: 0.7 }, { ...still, apart: 1, yaw: -0.15, pitch: 0.95 }],
    drives: [{ ...still, apart: 0, yaw: -0.5, pitch: 0.7 }, { ...still, apart: 1, yaw: -0.15, pitch: 0.95 }],
    chips: [{ ...still, apart: 0, yaw: -0.5, pitch: 0.7 }, { ...still, apart: 1, yaw: -0.15, pitch: 0.95 }],
    card: [{ ...still, turn: 0, pass: 0, yaw: 0.42, pitch: 0.86 }, { ...still, turn: 6, pass: 1, yaw: 0.06, pitch: 0.98 }],
    field: [{ ...still, pass: 0, yaw: -0.1, pitch: 0.06 }, { ...still, pass: 1, yaw: 0.1, pitch: 0.06 }],
};
/**
 * The strength of the scene: full, a little less under the last words, half where a narrow window has no place beside the doors
 * into the catalog and they are read over the laptop, and none beside a comparison without a figure.
 */
export const LIGHTS = { full: 1, under: 0.8, behind: 0.5, out: 0 };

const between = (from, to, share) => Object.fromEntries(Object.keys(from).map((key) => [key, from[key] + (to[key] - from[key]) * share]));

/**
 * The acts of the show in the order of the scroll.
 * @param {object} page
 * @param {boolean} page.wide whether there is room for the drawing beside the text
 * @param {number} page.header the height of what stands over the page's top
 * @param {number} page.width the window's width
 * @param {number} page.height the window's height
 * @param {number} page.max the length of the scroll, counted from the first scene
 * @param {{top: number, bottom: number}} page.stage the stretch of the page where the laptop stands apart alone, in the same count
 * @param {{key: string, top: number, last: number}[]} page.ways the parts with a figure, as `figureParts()` joins them; `last` is
 *   the top of the last part the figure belongs to. The comparison has `words` and `read` as well: where its large lines begin and
 *   where its sentence ends. The first condition under a heading of the page has `after`: where that heading's `words` begin, and
 *   the `room` of the page under its sentence that is kept for the figure
 * @param {{top: number, bottom: number}|null} page.brands
 * @param {{top: number, bottom: number}} page.foot the stretch where it goes back together alone
 * @param {{top: number, bottom: number}} page.outro
 * @param {{rest: object, stage: object, over: object, aside: object}} page.rooms where a figure has room in the
 *   window: by the first scene's words, alone, over a condition's word, and beside the words of the comparison
 * @returns {{figure: string, arrive: number, leave: number, settle: number, places: object[]}[]} a figure stands from `arrive`
 *   to `leave`; from there to the next one's arrival its lines are on their way
 */
/**
 * The place the page keeps on a narrow window over the words of the comparison, counted from the top of its part. The figure
 * stands in it and goes up with the page: no line of it runs through the words.
 */
const slotOf = (way, room, h) => ({ ...room, top: h * 0.03, height: Math.max(0, way.words - way.top - h * 0.06) });

/**
 * How the carton of new goods and of opened boxes stands while its words pass: shut as long as new goods are read of, and
 * open once the opened ones have come to the place where they are read. Of new goods alone it stays shut.
 */
const cartonActs = ({ key, top, last }, h, arrive, leave) => {
    const [from, to] = ACTS.carton;
    const both = last > top;
    const begin = key === 'open_box' ? arrive : both ? last - h * 0.62 : Infinity;
    const end = key === 'open_box' ? leave : last - h * 0.2;
    const share = (at) => (begin === Infinity ? 0 : Math.max(0, Math.min(1, (at - begin) / (end - begin))));
    const turned = (at) => Math.max(0, Math.min(1, (at - arrive) / (leave - arrive)));

    return { share, stops: begin === Infinity ? [] : [0, 0.35, 0.7, 1].map((part) => begin + (end - begin) * part),
        stance: (at) => ({ ...between(from, to, share(at)), yaw: from.yaw + (to.yaw - from.yaw) * turned(at), pitch: from.pitch + (to.pitch - from.pitch) * turned(at) }) };
};

export function showActs({ wide, header, width, height: h, max, stage, ways, brands, foot, outro, rooms }) {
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
    const drawn = ways.filter(({ key }) => WAY_FIGURES[key]);
    const first = drawn[0]?.top ?? brands?.top ?? foot.top;
    // Where a part without a figure comes next, what is left of the laptop goes out before its words are read.
    const bare = ways[0] && ways[0] !== drawn[0] ? ways[0].top : null;
    // A heading of the page is read on a clear ground (decision of 2026-12-30): no line crosses it. The figure of the part
    // under it stands in a room of the page below its sentence and comes up from below the window with it. The lines get there
    // before the heading enters the window; where the figure before has gone out, or has left the window over its top as on a
    // narrow one, there is nothing to be seen on the way, and the next one is simply there when its room comes up.
    const unseen = (way) => !wide || way === drawn[0];
    const enter = (way) => (way.after ? (unseen(way) ? way.after.room.top : way.after.words) - h : way.top - h * 0.32);
    const headed = drawn[0]?.after;
    const out = bare !== null ? bare - h * 0.45 : null;
    const last = headed ? enter(drawn[0]) : first - h * 0.35;
    // With such a heading right after the laptop's own stretch, the pieces go up with the page over it and stay in sight until
    // that figure is about to come (decision of 2026-12-31): standing still they would have to be gone when the heading comes.
    const burst = stage.top + h * 0.05;
    const rising = (at, light) => ({ ...stood('machine', at, M.held, { ...rooms.stage, top: rooms.stage.top - Math.max(0, at - burst) }, light), steady: true });
    const acts = [{
        figure: 'machine', arrive: -Infinity, leave: headed ? enter(drawn[0]) : first - h * 0.8,
        places: [
            stood('machine', -h * 0.8, { ...M.rest, draw: 0 }, rooms.rest),
            { ...stood('machine', 0, M.rest, rooms.rest), steady: true },
            ...(wide ? [] : [{ ...stood('machine', ride, M.rest, risen), steady: true }]),
            stood('machine', wide ? Math.max(0, stage.top - h * 0.8) : ride + h * 0.1, M.leaving, risen),
            stood('machine', stage.top - h * 0.45, M.parting, rooms.stage, wide ? LIGHTS.full : LIGHTS.behind),
            stood('machine', stage.top - h * 0.25, M.parted, rooms.stage, wide ? LIGHTS.full : LIGHTS.behind),
            stood('machine', burst, M.burst, rooms.stage),
            ...(out === null ? [] : [stood('machine', out, M.held, rooms.stage, LIGHTS.out)]),
            ...(headed && out === null ? [rising(last - h * 0.1, LIGHTS.full), rising(last, LIGHTS.out)] : [stood('machine', last, M.held, rooms.stage, out === null ? LIGHTS.full : LIGHTS.out)]),
        ],
    }];
    drawn.forEach((way, index) => {
        const name = WAY_FIGURES[way.key];
        const compared = way.key in KIND_FIGURES;
        const [from, to] = ACTS[name];
        if (compared && !wide) {
            // It is there when the words come into the window, and its lines go on when the sentence is under the header.
            const next = drawn[index + 1];
            const [arrive, leave] = [way.top - h * 0.46, Math.max(way.read - header, next?.after ? enter(next) : -Infinity)];
            const slot = slotOf(way, rooms.over, h);
            const riding = (at, stance) => ({ ...stood(name, at, stance, { ...slot, top: slot.top + way.top - at }), steady: true });
            acts.push({ figure: name, arrive, leave, places: [riding(arrive - h * 0.1, from), ...[0.25, 0.5, 0.75].map((share) => riding(arrive + (leave - arrive) * share, between(from, to, share))), riding(leave, to)] });
            return;
        }
        const [arrive, leave] = [enter(way), way.last + h * 0.22];
        const room = compared ? rooms.aside : rooms.over;
        const carton = name === 'carton' ? cartonActs(way, h, arrive, leave) : null;
        const stance = carton?.stance ?? ((at) => between(from, to, Math.max(0, Math.min(1, (at - arrive) / (leave - arrive)))));
        // Under a heading: up with the page until its room is under the header, and there until the next condition is read.
        const held = way.after ? { ...way.after.room, top: rooms.over.top } : room;
        const docked = way.after ? way.after.room.top - held.top : arrive;
        const roomAt = (at) => (way.after && at < docked ? { ...held, top: way.after.room.top - at } : between(held, room, carton?.share(at) ?? 0));
        const stops = way.after ? [arrive, docked, ...(carton?.stops ?? []), leave].filter((at) => at >= arrive && at <= leave) : [arrive - h * 0.1, ...(carton?.stops ?? []), leave];
        acts.push({ figure: name, arrive, leave, places: stops.map((at) => ({ ...stood(name, at, stance(at), roomAt(at)), ...(way.after && at <= docked ? { steady: true } : {}) })) });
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
 * the document and measured from the top of its part. Nothing turns into anything there, so conditions that share a figure have
 * one each, as it is of that condition: new goods in a carton that was not opened, an opened box in one that was.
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
        const name = WAY_FIGURES[way.key];
        if (!name) continue;
        const compared = way.key in KIND_FIGURES;
        // The room over a way's words, wherever its words begin.
        const room = compared && !wide ? slotOf(way, rooms.over, h) : lifted(compared ? rooms.aside : rooms.over, header * 0.5);
        figures.push(stand(name, way, ACTS[name][way.key === 'new' ? 0 : 1], room));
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
