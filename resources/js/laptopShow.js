// The show behind the start page (decision of 2026-12-24): what the laptop does at which place of the scroll. It opens
// with the first scene, comes apart beside the text that says how it is checked, stands apart in a stretch of the page
// that is its own, stays so, faint, behind the ways into the catalog, goes back together in another such stretch and shuts
// its lid behind the page's last words.
// One list of places holds all of it, so no two scenes ever move the laptop at once. Nothing here knows the page or a
// clock: the page measures its rooms and asks where the laptop is.
import { fitIn } from './laptopWire.js';

/** How far the lid is open while the laptop is in use, in degrees. */
export const OPEN = 106;

/** How the laptop is turned at each place of the show, and how far it is taken apart. */
const STANCES = {
    rest: { explode: 0, close: 0, yaw: -0.5, pitch: 0.3 },
    leaving: { explode: 0, close: 0, yaw: -0.62, pitch: 0.34 },
    parting: { explode: 0.62, close: 0, yaw: -0.3, pitch: 0.4 },
    parted: { explode: 0.86, close: 0, yaw: -0.12, pitch: 0.42 },
    apart: { explode: 1, close: 0, yaw: 0.2, pitch: 0.44 },
    held: { explode: 1, close: 0, yaw: 0.5, pitch: 0.44 },
    passing: { explode: 1, close: 0, yaw: 0.9, pitch: 0.46 },
    joined: { explode: 0, close: 0, yaw: 0.62, pitch: 0.42 },
    shut: { explode: 0, close: 1, yaw: 0.46, pitch: 0.5 },
};

/**
 * The strength of the drawing. Beside the text and alone on the page it is in full light; where words are read over it no
 * line of it is stronger than a quarter, so the smallest of them keep a contrast of 4.5 to 1 wherever a line crosses them.
 * On a narrow screen the text about the shop lies over it as well.
 */
export const LIGHTS = {
    wide: { rest: 0.9, leaving: 0.4, parting: 0.9, parted: 0.9, apart: 1, held: 1, under: 0.24, passing: 1, joined: 1, shut: 0.28 },
    narrow: { rest: 0.9, leaving: 0.24, parting: 0.22, parted: 0.22, apart: 1, held: 1, under: 0.2, passing: 1, joined: 1, shut: 0.28 },
};
/** How much is seen of the loose parts that fly by: they step back while the laptop's own parts are the thing to look at. */
const COMPANY = { rest: 0.7, leaving: 0.6, parting: 0.4, parted: 0.3, apart: 0.25, held: 0.25, under: 0.6, passing: 0.25, joined: 0.25, shut: 0.6 };

const turned = (from, to, share) => Object.fromEntries(Object.keys(from).map((key) => [key, from[key] + (to[key] - from[key]) * share]));

/**
 * The places of the show, in the order of the scroll.
 * @param {object} page
 * @param {boolean} page.wide whether there is room for the drawing beside the text
 * @param {number} page.header the height of what stands over the page's top
 * @param {number} page.height the window's height
 * @param {number} page.max the length of the scroll, counted from the first scene
 * @param {{top: number, bottom: number}} page.manifesto where that text stands, in the same count
 * @param {{top: number, bottom: number}} page.stage the stretch of the page where the laptop stands apart alone
 * @param {{top: number, bottom: number}} page.ways
 * @param {{top: number, bottom: number}} page.foot the stretch where it goes back together alone
 * @param {{top: number, bottom: number}} page.outro
 * @param {{rest: object, beside: object, stage: object}} page.rooms where the laptop has room in the window: by the first
 *   scene's words, beside the text, and alone
 * @returns {{at: number, explode: number, close: number, yaw: number, pitch: number, cx: number, cy: number, size: number, alpha: number, company: number, steady: boolean}[]}
 */
export function showPlaces({ wide, header, height, max, manifesto, stage, ways, foot, outro, rooms }) {
    const light = wide ? LIGHTS.wide : LIGHTS.narrow;
    const stood = (at, stance, room, lit, steady = false) => ({ at, ...stance, ...fitIn({ ...stance, open: OPEN * (1 - stance.close) }, room), alpha: light[lit], company: COMPANY[lit], steady });
    const place = (at, name, room, lit = name) => stood(at, STANCES[name], room, lit);
    // On a narrow screen the first scene keeps a place for the laptop between its words and its button: there the laptop goes
    // up with the page until its place reaches the header, so the text under it never runs over it in full light.
    const ride = wide ? 0 : Math.max(0, rooms.rest.top - header);
    const risen = { ...rooms.rest, top: rooms.rest.top - ride };
    const shutBy = Math.min(max, outro.top + height * 0.2);
    const joining = foot.top - height * 0.35;
    const joined = Math.max(foot.top - height * 0.2, outro.top - height * 0.8);
    const places = [
        place(0, 'rest', rooms.rest),
        ...(wide ? [] : [stood(ride, STANCES.rest, risen, 'rest', true)]),
        place(wide ? manifesto.top - height * 0.72 : ride + height * 0.12, 'leaving', risen),
        place((manifesto.top + manifesto.bottom - height) / 2, 'parting', rooms.beside),
        // Beside the text until its last lines are in the upper half of the window; under it there is nowhere to wait.
        ...(wide ? [place(stage.top - height * 0.62, 'parted', rooms.beside)] : []),
        // Alone: from where the text's last line leaves the top of the window to where the first way comes in at its foot.
        place(stage.top - height * (wide ? 0.15 : 0.3), 'apart', rooms.stage),
        place(Math.max(stage.top - height * 0.2, ways.top - height * 0.86), 'held', rooms.stage),
        place(ways.top - height * 0.6, 'held', rooms.stage, 'under'),
        place(foot.top - height * 0.6, 'passing', rooms.stage, 'under'),
        place(joining, 'passing', rooms.stage),
        // Going back together it is measured on the way too: it grows as it closes, and must not grow out of its room.
        ...[0.2, 0.4, 0.6, 0.8, 1].map((share) => stood(joining + (joined - joining) * share, turned(STANCES.passing, STANCES.joined, share), rooms.stage, 'joined', true)),
        place(outro.top - height * 0.55, 'joined', rooms.stage, 'under'),
        place(shutBy, 'shut', rooms.stage),
    ];

    // On a short page or a tall window two places may change their order: the later one waits for the earlier.
    let reached = 0;

    return places.map((item) => {
        reached = Math.max(reached, item.at);
        return { ...item, at: reached };
    });
}

/** What eases in and out between two places, unless the way is steady. The turn never does: it goes on through them. */
const EASED = ['explode', 'close', 'pitch', 'cx', 'cy', 'size', 'alpha', 'company'];

/**
 * The laptop at a scroll position, written into the pose it is drawn from.
 * @param {ReturnType<typeof showPlaces>} places
 * @param {number} scroll counted from the first scene
 * @param {object} pose
 * @returns {object} the pose
 */
export function standAt(places, scroll, pose) {
    let next = places.findIndex(({ at }) => at > scroll);
    if (next === -1) next = places.length;
    const from = places[Math.max(0, next - 1)];
    const to = places[Math.min(next, places.length - 1)];
    const share = to.at > from.at ? Math.max(0, (scroll - from.at) / (to.at - from.at)) : 0;
    const eased = to.steady ? share : share * share * (3 - 2 * share);
    for (const key of EASED) pose[key] = from[key] + (to[key] - from[key]) * eased;
    pose.yaw = from.yaw + (to.yaw - from.yaw) * share;

    return pose;
}
