// The figures of the start page's line scene (decision of 2026-12-24): what the scroll draws and turns one into the next.
// Each is a set of bodies - parts of the solid models in resources/models - that a state poses: a laptop, a laptop
// with a tag, a carton with a laptop rising from it, a graphics card, two modules, drives or processors, a field of parts in flight.
// Nothing here knows the page, the scroll or a clock; resources/js/lineShow.js says which state stands where, and
// resources/js/lineMorph.js turns the lines of one figure into the lines of the next.
import { eased, laptop, projector, turnAbout } from './laptopWire.js';
import { FIGURES, PARTS } from './modelLines.js';

/** How far the lid is open while the laptop is in use, in degrees. */
export const OPEN = 106;

/**
 * How a body is drawn, by its name. What is not here is drawn as the laptop's plan says, in the plain line.
 *   weight  its lines' width against the plain one
 *   face    it has a surface: a dark one, which hides what lies behind it, or one of the accent, which glows a little
 *   edge    its outline is the figure's: it is drawn again, wider, and has a wide faint stroke under it
 */
const LOOK = {
    lid__shell: { face: 'dark', edge: true, weight: 1.5 },
    lid__screen: { weight: 1.6, edge: true },
    lid__panel: { face: 'dark' },
    deck__case: { face: 'dark', edge: true, weight: 1.4 },
    deck__keys: { weight: 1 },
    board__pcb: { face: 'dark', weight: 1.4 },
    board__ram: { face: 'mint', weight: 1.4 },
    board__ram2: { face: 'mint', weight: 1.4 },
    board__ssd: { face: 'mint', weight: 1.4 },
    board__cpu: { face: 'mint', weight: 1.5 },
    board__wifi: { face: 'dark' },
    board__fan: { face: 'dark', weight: 1.3 },
    board__battery: { weight: 1.4 },
    bottom__plate: { face: 'dark', edge: true, weight: 1.4 },
    tag__plate: { face: 'mint', edge: true, tone: 'accent', weight: 1.5 },
    tag__words: { weight: 1.3 },
    carton__front: { face: 'dark', edge: true, weight: 1.7 },
    carton__left: { face: 'dark', edge: true, weight: 1.7 },
    carton__right: { face: 'dark', edge: true, weight: 1.7 },
    carton__back: { face: 'dark', weight: 1.5 },
    carton__floor: { weight: 1 },
    carton__lidfront: { face: 'dark', edge: true, weight: 1.7 },
    carton__lidback: { face: 'dark', edge: true, weight: 1.7 },
    carton__lidleft: { face: 'dark', edge: true, weight: 1.7 },
    carton__lidright: { face: 'dark', edge: true, weight: 1.7 },
    carton__marks: { tone: 'accent', weight: 1.4 },
    gpu__board: { face: 'dark', tone: 'accent', strength: 0.8 },
    gpu__bracket: { face: 'dark', weight: 1.3 },
    gpu__fins: { strength: 0.45 },
    gpu__shroud: { face: 'dark', edge: true, weight: 1.6 },
    gpu__trim: { tone: 'accent', weight: 1.3 },
    gpu__fan: { tone: 'accent', weight: 1.3 },
};

// A body that is not one of the laptop's: a drawing with a place of its own, which `place` writes anew for every state.
const body = (name, drawing, place, look = {}) => {
    const points = Float64Array.from(drawing.points, (value) => value / 1000);

    return { name, points, moved: points.slice(), edges: Uint16Array.from(drawing.edges), alpha: 1, moving: 0, place, look: { ...LOOK[name], ...look } };
};
const posed = (item, state) => {
    item.moved.set(item.points);
    item.alpha = 1;
    item.place(item, state);
};
const about = (item, pivot, turn, move = [0, 0, 0], scale = 1) => turnAbout(item.moved, 0, item.moved.length, pivot, turn, move, scale);
const O = [0, 0, 0];

// A figure's bodies are kept in one list, back to front as they are drawn; `layers` says that order for a state.
const figure = (name, bodies, pose, { layers = null, fits = () => true, screen = null } = {}) => {
    let count = 0;
    for (const item of bodies) {
        item.look ??= LOOK[item.name] ?? {};
        item.shade = item.look.strength ?? 1;
        item.accent = (item.look.tone ?? item.tone) === 'accent' ? 1 : 0;
        item.from = count;
        item.fits = fits(item);
        count += item.edges.length / 2;
    }

    return { name, bodies, count, pose, layers: layers ?? (() => bodies), screen };
};

// The machine's parts from the lowest layer up; the lid is behind the rest while its glass faces the eye and over it when
// its back does.
const LAID = ['bottom__screws', 'bottom__feet', 'bottom__plate', 'bottom__vents', 'board__battery', 'board__speakers', 'board__pcb', 'board__chips', 'board__slots', 'board__wifi', 'board__ssd', 'board__ram2', 'board__ram',
    'board__cpu', 'board__fan', 'board__impeller', 'board__fins', 'board__cooler', 'board__pipes', 'deck__hinges', 'deck__ports', 'deck__case', 'deck__grilles', 'deck__trackpad', 'deck__keys'];
const LID = ['lid__shell', 'lid__hinges', 'lid__panel', 'lid__screen', 'lid__camera', 'lid__glint'];
const laidOut = (parts) => {
    const named = Object.fromEntries(parts.map((part) => [part.name, part]));
    const pick = (names) => names.map((name) => named[name]).filter(Boolean);
    const [body, lid] = [pick(LAID), pick(LID)];
    const orders = { front: [...lid, ...body], back: [...body, ...[...lid].reverse()] };

    return { all: orders.front, order: (facing) => (facing ? orders.front : orders.back) };
};
/** Whether the eye of a view sees the glass of an open lid, and not the lid's back. */
const facesGlass = (view, open) => {
    const angle = (open * Math.PI) / 180;

    // The glass looks down when the lid is shut and at the hands when it stands.
    return -Math.cos(angle) * Math.sin(view.pitch) + Math.sin(angle) * Math.cos(view.pitch) * Math.cos(view.yaw) > 0;
};

const machine = (plain) => {
    const own = laptop((_, plan) => !(plain && plan.fine));
    const laid = laidOut(own.parts);
    // What has flown out toward the eye passes before the machine, whatever layer it left.
    const loose = new Set(own.parts.filter((part) => part.flight).map((part) => part.name));
    const far = new Set(['board__ram2', 'board__wifi']);

    return figure('machine', laid.all, own.pose, {
        layers: (state, view) => {
            const order = laid.order(facesGlass(view, state.open));
            if (!(state.flung > 0.3)) return order;

            return [...order.filter(({ name }) => far.has(name)), ...order.filter(({ name }) => !loose.has(name)), ...order.filter(({ name }) => loose.has(name) && !far.has(name))];
        },
        fits: (part) => !loose.has(part.name),
        screen: laid.all.find((part) => part.name === 'lid__screen'),
    });
};

// A machine that has had an owner, on a shelf: its lid opens to how it is used, and a tag hangs from the lid's corner and comes
// to rest. Whatever the shop's goods that are not new are called, each says its condition. `work` is how far that has gone.
const tagged = (plain) => {
    const own = laptop((name, plan) => !(plain && plan.fine) && !name.startsWith('board') && !['lid__panel', 'bottom__screws'].includes(name));
    const laid = laidOut(own.parts);
    const shell = own.parts.find(({ name }) => name === 'lid__shell');
    // The corner the tag hangs from: the lid's farthest point to the right and from the hinge.
    let corner = 0;
    for (let index = 3; index < shell.points.length; index += 3) if (shell.points[index] + shell.points[index + 2] > shell.points[corner] + shell.points[corner + 2]) corner = index;
    const hung = (name, drawing, down, look) => body(name, drawing, (item, { work }) => {
        about(item, O, O, [0, -down, 0.08]);
        about(item, O, [0, 0, 0.45 * Math.sin(work * 9) * (1 - work)], [0, 1, 2].map((axis) => shell.moved[corner + axis]));
    }, look);
    const tag = [hung('tag__string', { points: [-160, 0, 0, 0, -420, 0, 0, -60, 0], edges: [0, 1, 1, 2] }, 0, { tone: 'accent' }), hung('tag__plate', FIGURES.tag__plate, 0.42), hung('tag__words', FIGURES.tag__words, 0.42)];

    return figure('tagged', [...laid.all, ...tag], (state) => {
        own.pose({ open: OPEN * (0.55 + 0.45 * eased(state.work, [0, 0.7])) });
        for (const item of tag) posed(item, state);
    }, { layers: (_, view) => [...laid.order(facesGlass(view, OPEN)), ...tag], screen: own.parts.find((part) => part.name === 'lid__screen') });
};

// A machine shown for itself: its lid opens a little further while it is looked at.
const notebook = (plain) => {
    const own = laptop((name, plan) => !(plain && plan.fine) && !name.startsWith('board') && !['lid__panel', 'bottom__screws'].includes(name));
    const laid = laidOut(own.parts);

    return figure('notebook', laid.all, ({ open }) => own.pose({ open }), { layers: (state, view) => laid.order(facesGlass(view, state.open)), screen: own.parts.find((part) => part.name === 'lid__screen') });
};

// Two of one part, one beside the other, as the goods of a pair stand: `apart` says how far they have come from each other.
const two = (name, part, size, step) => () => {
    const bodies = [-1, 1].map((side) => body(part, PARTS[part], (item, { apart }) => about(item, O, [0, side * 0.1 * apart, 0], step.map((way) => side * way * (0.8 + 0.2 * apart)), size),
        side < 0 ? { face: 'dark', edge: true, weight: 1.4 } : { face: 'mint', edge: true, tone: 'accent', weight: 1.4 }));

    return figure(name, bodies, (state) => { for (const item of bodies) posed(item, state); });
};

// A new machine: the flaps of its carton open one after another, it rises out of it shut, and its lid opens.
// `flaps`, `rise` and `open` say how far each of the three has gone.
const carton = (plain) => {
    const own = laptop((name, plan) => !(plain && plan.fine) && !name.startsWith('board') && !['lid__panel', 'deck__hinges', 'bottom__screws', 'bottom__vents', 'bottom__feet'].includes(name));
    const laid = laidOut(own.parts);
    const still = () => {};
    // A flap turns on the edge it hangs on, past the upright and a little down outside.
    const flap = (name, pivot, axis, way, during) => body(name, FIGURES[name], (item, { flaps }) => {
        const angle = way * 3.7 * eased(flaps, during);
        about(item, pivot, axis === 'x' ? [angle, 0, 0] : [0, 0, angle]);
    });
    const [wide, deep, high] = [1.9, 1.4, 1.5];
    const back = [
        body('carton__floor', FIGURES.carton__floor, still), body('carton__back', FIGURES.carton__back, still),
        flap('carton__lidback', [0, high, -deep], 'x', -1, [0, 0.7]), body('carton__left', FIGURES.carton__left, still), flap('carton__lidleft', [-wide, high, 0], 'z', 1, [0.3, 1])];
    const front = [body('carton__right', FIGURES.carton__right, still), body('carton__front', FIGURES.carton__front, still), body('carton__marks', FIGURES.carton__marks, still),
        flap('carton__lidright', [wide, high, 0], 'z', -1, [0.3, 1]), flap('carton__lidfront', [0, high, deep], 'x', 1, [0, 0.7])];

    return figure('carton', [...back, ...laid.all, ...front], (state) => {
        own.pose({ open: OPEN * state.open });
        const up = 0.35 + 1.85 * state.rise;
        for (const part of own.parts) {
            turnAbout(part.moved, 0, part.moved.length, O, [0.16 * state.rise, -0.3 * state.rise, 0], [0, up, 0]);
        }
        for (const item of [...back, ...front]) posed(item, state);
    }, { layers: (state, view) => [...back, ...laid.order(facesGlass(view, OPEN * state.open)), ...front], screen: own.parts.find((part) => part.name === 'lid__screen') });
};

// A graphics card seen from its fans, which `turn` turns, with a memory module and a drive passing by it.
const card = (plain) => {
    const still = () => {};
    const fans = [-0.96, 0, 0.96].map((x, index) => body('gpu__fan', FIGURES.gpu__fan, (item, { turn }) => about(item, O, [0, (index === 1 ? -1 : 1) * turn, 0], [x, 0, 0])));
    const by = (name, scale, place, spin) => body(name, PARTS[name], (item, { turn, pass }) => about(item, O, spin.map((angle, axis) => angle + turn * 0.12 * (axis - 0.6)), [place[0], place[1], place[2] - pass * 0.8], scale), { face: 'mint', tone: 'accent', weight: 1.3 });
    const company = [by('ram', 0.42, [-2.25, 0.9, -0.55], [0.3, 0.5, 0.2]), by('ssd', 0.44, [2.35, 1.1, 0.5], [-0.3, -0.6, 0.3])];
    const bodies = [body('gpu__board', FIGURES.gpu__board, still), body('gpu__bracket', FIGURES.gpu__bracket, still), ...(plain ? [] : [body('gpu__fins', FIGURES.gpu__fins, still)]),
        body('gpu__shroud', FIGURES.gpu__shroud, still), ...fans, body('gpu__trim', FIGURES.gpu__trim, still)];

    return figure('card', [...bodies, ...company], (state) => { for (const item of [...bodies, ...company]) posed(item, state); }, { fits: (item) => item.name.startsWith('gpu') });
};

/**
 * The field of parts in flight behind the brands: set by hand like a page layout rather than scattered at random.
 *   x, y   where a part stands in the window when the field is in the middle of its way, from -1 to 1
 *   z      its depth, in units of the space: below zero is far, small and slow, above it near, large and quick
 *   size   its width in the same units
 *   turn   how far it turns on its own axes while the field passes, in radians
 *   narrow kept on a phone, where fewer parts fly
 */
export const FIELD = [
    { model: 'fan', x: -0.8, y: 0.62, z: -4.5, size: 1.5, spin: [0.9, 0.2, 0.3], turn: [1.2, 1.6, 0.6] },
    { model: 'ssd', x: 0.12, y: 0.78, z: -4, size: 1.5, spin: [0.7, -0.5, 0.2], turn: [1.8, 0.9, -0.5], narrow: true, accent: true },
    { model: 'cpu', x: 0.9, y: 0.2, z: -3.6, size: 1.2, spin: [0.9, 0.6, 0], turn: [-1.4, 1.2, 0.7], narrow: true },
    { model: 'wifi', x: -0.32, y: -0.35, z: -3.4, size: 1.1, spin: [0.8, -0.4, 0.5], turn: [1.6, -1.1, 0.8] },
    { model: 'key', x: 0.5, y: -0.7, z: -3, size: 0.8, spin: [0.6, 0.3, 0.2], turn: [2.2, 1.4, -0.8], accent: true },
    { model: 'ram', x: -0.9, y: -0.2, z: -2, size: 1.7, spin: [0.8, 0.5, 0.3], turn: [1.3, -1.5, 0.5], narrow: true, accent: true },
    { model: 'heatsink', x: 0.55, y: 0.5, z: -1.6, size: 1.4, spin: [0.6, -0.7, 0.1], turn: [-1.2, 1.7, 0.4], narrow: true },
    { model: 'cable', x: -0.36, y: 0.42, z: -0.8, size: 2, spin: [0.5, 0.4, -0.3], turn: [1.1, 0.8, 0.9], narrow: true },
    { model: 'key', x: -0.62, y: -0.75, z: -0.2, size: 0.75, spin: [0.7, -0.5, 0.4], turn: [-2, 1.6, 0.8], narrow: true },
    { model: 'battery', x: 0.86, y: -0.52, z: 0.4, size: 2.6, spin: [0.7, 0.4, 0.2], turn: [0.8, -0.9, 0.4] },
    { model: 'cpu', x: 0.02, y: -0.8, z: 1, size: 1.3, spin: [0.8, 0.5, -0.2], turn: [1.5, 1.1, -0.6], narrow: true, accent: true },
    { model: 'ram', x: 0.3, y: 0.08, z: 1.6, size: 2, spin: [0.9, -0.4, 0.3], turn: [1.4, 1.2, 0.5], narrow: true, accent: true },
    { model: 'screw', x: -0.12, y: 0.95, z: 2, size: 0.55, spin: [0.4, 0.2, 0.6], turn: [2.4, 1.8, 1.1], narrow: true, accent: true },
    { model: 'screw', x: -0.66, y: 0.1, z: 2.6, size: 0.6, spin: [0.9, 0.5, -0.4], turn: [-2.2, 2, 0.9], accent: true },
    { model: 'ssd', x: -0.5, y: -0.98, z: 2.8, size: 2, spin: [0.7, 0.6, 0.3], turn: [1.2, -1.3, 0.6], narrow: true },
    { model: 'fan', x: 0.72, y: 0.98, z: 3, size: 1.9, spin: [0.8, -0.3, 0.2], turn: [1, 1.5, -0.5] },
];
/** Half the height of the space the field stands in, and how far it rises on its way, at the depth of the page. */
const HALF = 3;
const RISE = 2.4;
// Parts in clear depth (a screw and a cable have no surface: the hull of either is not its outline): `pass` from 0 to 1 is the field's way past the window, `aspect` the window's width by its height.
const field = (plain) => {
    const bodies = FIELD.filter((part) => !plain || part.narrow).sort((a, b) => a.z - b.z).map((part) => body(part.model, PARTS[part.model], (item, { pass, aspect }) => {
        const way = pass - 0.5;
        about(item, O, part.spin.map((angle, axis) => angle + part.turn[axis] * way * 2),
            // What is far stands as wide in the window as what is near: its place is counted at its own depth.
            [part.x * HALF * aspect * (1 - part.z / 9), (part.y * HALF) * (1 - part.z / 9) + way * RISE * (1 + part.z / 9), part.z], (part.size / 2.4) * (plain ? 0.8 : 1));
    }, { face: ['screw', 'cable'].includes(part.model) ? null : part.accent ? 'mint' : 'dark', tone: part.accent ? 'accent' : 'line', weight: 1 + Math.max(-0.2, part.z * 0.2), strength: part.z < -2.5 ? 0.6 : 0.9 }));

    return figure('field', bodies, (state) => { for (const item of bodies) posed(item, state); });
};

const MAKERS = { machine, tagged, carton, card, field, notebook, modules: two('modules', 'ram', 1, [0.12, 0, 0.5]), drives: two('drives', 'ssd', 1, [0.12, 0, 0.5]), chips: two('chips', 'cpu', 1, [1.3, 0, 0]) };
const made = new Map();
/**
 * A figure, made once.
 * @param {'machine'|'tagged'|'carton'|'card'|'field'|'notebook'|'modules'|'drives'|'chips'} name
 * @param {boolean} plain without the fine detail, for a narrow screen
 */
export function figureOf(name, plain = false) {
    const key = `${name}:${plain}`;
    if (!made.has(key)) made.set(key, MAKERS[name](plain));

    return made.get(key);
}

/**
 * Where a figure's centre stands and how large it is drawn to fill a room of the window as far as it can. The parts that
 * fly out of it do not count: they may leave the room.
 * @returns {{cx: number, cy: number, size: number}} pixels, and pixels per unit
 */
export function fitIn(item, state, room) {
    const see = projector({ yaw: state.yaw, pitch: state.pitch, size: 1, cx: 0, cy: 0 });
    const spot = [0, 0, 0];
    const box = [Infinity, Infinity, -Infinity, -Infinity];
    item.pose(state);
    for (const { moved, fits } of item.bodies) {
        if (!fits) continue;
        for (let index = 0; index < moved.length; index += 3) {
            see(moved, index, spot, 0);
            box[0] = Math.min(box[0], spot[0]);
            box[1] = Math.min(box[1], spot[1]);
            box[2] = Math.max(box[2], spot[0]);
            box[3] = Math.max(box[3], spot[1]);
        }
    }
    const size = Math.max(0, Math.min(room.width / (box[2] - box[0]), room.height / (box[3] - box[1])));

    return { cx: room.left + room.width / 2 - ((box[0] + box[2]) / 2) * size, cy: room.top + room.height / 2 - ((box[1] + box[3]) / 2) * size, size };
}

/** The arrays a figure's lines on the window are written into: two ends, how far from the eye, and how strong. */
export const sheetFor = (count) => ({ ends: new Float32Array(count * 4), light: new Float32Array(count), accent: new Float32Array(count), weight: new Float32Array(count) });

let spots = new Float64Array(3 * 512);
/**
 * A figure in a state as lines on the window.
 * @param {ReturnType<typeof figureOf>} item
 * @param {object} state the figure's own numbers and its view: yaw, pitch, cx, cy, size
 * @param {ReturnType<typeof sheetFor>} sheet written over
 */
export function draft(item, state, sheet) {
    item.pose(state);
    const see = projector(state);
    const { ends, light, accent, weight } = sheet;
    for (const { moved, edges, from, alpha, shade, accent: own, moving, look } of item.bodies) {
        if (spots.length < moved.length) spots = new Float64Array(moved.length);
        for (let index = 0; index < moved.length; index += 3) see(moved, index, spots, index);
        for (let index = 0; index < edges.length; index += 2) {
            const a = edges[index] * 3;
            const b = edges[index + 1] * 3;
            const line = from + index / 2;
            ends[line * 4] = spots[a];
            ends[line * 4 + 1] = spots[a + 1];
            ends[line * 4 + 2] = spots[b];
            ends[line * 4 + 3] = spots[b + 1];
            // Lines farther from the eye are fainter: that alone gives the drawing its depth.
            light[line] = alpha * shade * (1 - Math.max(0, Math.min(1, ((spots[a + 2] + spots[b + 2]) / 2 + 2.2) / 4.4)) * 0.55);
            // A part on its way is in the accent and heavier while it moves: the eye finds what leaves.
            accent[line] = Math.max(own, moving * 0.85);
            weight[line] = (look.weight ?? 1) * (1 + moving * 0.35);
        }
    }

    return sheet;
}
