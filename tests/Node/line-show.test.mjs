import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { OPEN, draft, figureOf, sheetFor } from '../../resources/js/lineFigures.js';
import { BARE, LIGHTS, comparedFigure, figureParts, sceneAt, showActs, stateAt, stillFigures } from '../../resources/js/lineShow.js';

// A page as it is measured: a wide window and a phone.
const stretch = (top, bottom) => ({ top, bottom });
// The comparison, the new goods with the opened boxes under them, and the used ones.
const ways = (tops, tall) => [['ram', 0], ['new', tall * 0.6], ['used', 0]].map(([key, further], index) => ({ key, top: tops[index], last: tops[index] + further, bottom: tops[index] + tall,
    ...(index ? {} : { words: tops[0] + tall * 0.54, read: tops[0] + tall * 0.82 }) }));
const wide = {
    wide: true, header: 78, width: 1440, height: 900, max: 7498, stage: stretch(1200, 2100), ways: ways([2100, 3254, 4654], 900),
    brands: stretch(5608, 6323), foot: stretch(6323, 7403), outro: stretch(7403, 8231),
    rooms: { rest: { left: 640, top: 98, width: 730, height: 600 }, stage: { left: 76, top: 118, width: 1288, height: 740 },
        over: { left: 76, top: 78, width: 1288, height: 498 }, aside: { left: 760, top: 118, width: 604, height: 602 } },
};
const alone = { left: 8, top: 151, width: 344, height: 556 };
const over = { left: 8, top: 122, width: 344, height: 307 };
const phone = {
    wide: false, header: 118, width: 360, height: 740, max: 6080, stage: stretch(1300, 2040), ways: ways([2040, 2780, 3858], 740),
    brands: stretch(4643, 5137), foot: stretch(5137, 6025), outro: stretch(6025, 6706), rooms: { rest: { left: 16, top: 336, width: 328, height: 266 }, stage: alone, over, aside: over },
};
// The same pages with the pairs and a heading between the comparison and the conditions, and the room under the heading's
// sentence where the first figure of them stands: `above` and `room.top` are counted from the first condition's top.
const under = (page, further, above, room) => {
    const lower = ({ top, bottom }) => ({ top: top + further, bottom: bottom + further });
    const [compared, ...conditions] = page.ways;
    const moved = conditions.map((way) => ({ ...way, ...lower(way), last: way.last + further }));
    moved[0].after = { words: moved[0].top - above, room: { ...room, top: moved[0].top + room.top } };

    return { ...page, max: page.max + further, ways: [compared, ...moved], brands: lower(page.brands), foot: lower(page.foot), outro: lower(page.outro) };
};
const wideUnder = under(wide, 520, 385, { left: 600, top: -14, width: 764, height: 440 });
const phoneUnder = under(phone, 700, 221, { left: 8, top: -15, width: 344, height: 237 });
const at = (page, scroll) => {
    const acts = showActs(page);
    const scene = sceneAt(acts, scroll);

    return { ...scene, figure: acts[scene.act].figure, state: stateAt(acts[scene.act], scroll, {}) };
};

for (const [name, page] of [['a wide window', wide], ['a phone', phone], ['a wide window with a heading over the conditions', wideUnder], ['a phone with one', phoneUnder]]) {
    test(`${name}: each part of the page has the figure its text is about`, () => {
        const h = page.height;
        assert.deepEqual(showActs(page).map(({ figure }) => figure), ['machine', 'modules', 'carton', 'tagged', 'field', 'machine']);
        const standing = (scroll, figure) => { const now = at(page, scroll); assert.deepEqual([now.figure, now.next], [figure, null], `at ${scroll}`); return now.state; };
        // The words are read when their part fills the window; a figure two conditions share stands until the second is read.
        page.ways.forEach(({ top, last }, index) => [top, last].forEach((scroll) => standing(scroll, ['modules', 'carton', 'tagged'][index])));
        standing(page.brands.top - h * 0.3, 'field');
        const first = standing(0, 'machine');
        assert.deepEqual([first.draw, first.explode, first.open], [1, 0, OPEN]);
        assert.equal(standing(page.stage.top, 'machine').explode, 1);
        const last = standing(page.max, 'machine');
        assert.deepEqual([last.explode, last.flung, last.open], [0, 0, 0]);
    });

    test(`${name}: the scroll draws the laptop before its scene stands`, () => {
        const way = Array.from({ length: 20 }, (_, step) => at(page, -page.height * (1 - step / 20)).state.draw);
        assert.equal(way[0], 0);
        way.slice(1).forEach((draw, index) => assert.ok(draw >= way[index]));
        assert.ok(way[12] > 0.2 && way[12] < 0.9);
    });

    test(`${name}: parts fly out only when the layers are apart, and are back before the layers close`, () => {
        for (const act of showActs(page).filter(({ figure }) => figure === 'machine')) {
            for (let scroll = -page.height; scroll <= page.max; scroll += 5) {
                const { explode, spread, flung } = stateAt(act, scroll, {});
                assert.ok((spread < 1e-6 && flung < 1e-6) || explode > 0.999, `${explode} at ${scroll}`);
            }
        }
    });

    test(`${name}: a figure never jumps while it stands, wherever the scroll is`, () => {
        for (const act of showActs(page)) {
            let before = null;
            for (let scroll = Math.max(-page.height, act.arrive); scroll <= Math.min(page.max, act.leave); scroll += 1) {
                const now = stateAt(act, scroll, {});
                if (before) {
                    assert.ok(Math.hypot(now.cx - before.cx, now.cy - before.cy) < 8, `${act.figure} at ${scroll}`);
                    assert.ok(Math.abs(now.yaw - before.yaw) < 0.02 && Math.abs(now.size - before.size) < 5);
                }
                before = now;
            }
        }
    });
}

test('on a phone the laptop goes up with the page until its place is under the header', () => {
    const rest = at(phone, 0).state;
    for (const scroll of [40, 120, 218]) assert.ok(Math.abs(at(phone, scroll).state.cy - (rest.cy - scroll)) < 1e-9);
});

test('a page with nothing between its scenes, without ways or brands, keeps the acts in their order', () => {
    const nothing = stretch(900, 900);
    const acts = showActs({ ...wide, max: 1000, stage: nothing, ways: [], brands: null, foot: nothing, outro: stretch(900, 1500) });
    assert.deepEqual(acts.map(({ figure }) => figure), ['machine', 'machine']);
    acts.slice(1).forEach((act, index) => assert.ok(act.arrive >= acts[index].leave));
    for (let scroll = -900; scroll <= 1000; scroll += 10) {
        const { act, share, solid } = sceneAt(acts, scroll);
        for (const value of [share, solid, ...Object.values(stateAt(acts[act], scroll, {}))]) assert.ok(Number.isFinite(value));
    }
});

test('with no comparison between them the laptop\'s pieces go up with the page before the heading over the conditions, seen until the next figure comes', () => {
    for (const page of [wideUnder, phoneUnder]) {
        const bare = { ...page, ways: page.ways.slice(1) };
        // The conditions follow the laptop's own stretch at once.
        const higher = bare.ways[0].after.words - bare.stage.bottom - page.height * 0.12;
        const lift = ({ top, bottom, ...way }) => ({ ...way, top: top - higher, bottom: bottom - higher });
        bare.ways = bare.ways.map((way) => ({ ...lift(way), last: way.last - higher, ...(way.after ? { after: { words: way.after.words - higher, room: { ...way.after.room, top: way.after.room.top - higher } } } : {}) }));
        Object.assign(bare, { max: page.max - higher, brands: lift(page.brands), foot: lift(page.foot), outro: lift(page.outro) });
        const [h, begin, next] = [page.height, page.stage.top + page.height * 0.05, bare.ways[0].after.room.top - page.height];
        assert.equal(at(bare, next - 1).figure, 'machine');
        assert.equal(at(bare, next + 1).figure, 'carton');
        const stood = at(bare, begin).state;
        for (let scroll = begin; scroll < next - h * 0.1; scroll += 10) {
            const { state } = at(bare, scroll);
            assert.ok(state.light > 0.99, `at ${scroll} its light is ${state.light}`);
            assert.ok(Math.abs(stood.cy - state.cy - (scroll - begin)) < h * 0.04, `at ${scroll} it stands at ${state.cy}, not ${stood.cy - scroll + begin}`);
        }
        assert.ok(at(bare, next - 0.5).state.light < 0.02);
    }
});

test('conditions of one figure share it, and the others have their own', () => {
    assert.deepEqual(figureParts(['ssd', 'new', 'open_box', 'used', 'refurbished']), [{ key: 'ssd', first: 0, last: 0 }, { key: 'new', first: 1, last: 2 }, { key: 'used', first: 3, last: 4 }]);
    assert.deepEqual(figureParts(['open_box']), [{ key: 'open_box', first: 0, last: 0 }]);
    assert.deepEqual(figureParts([]), []);
});

test('a still page has a figure standing whole for every part of it', () => {
    const still = stillFigures({ ...wide, hero: stretch(900, 1800), stage: stretch(2854, 3754), brands: stretch(6500, 7200), outro: stretch(7200, 8000) });
    assert.deepEqual(still.map(({ figure }) => figure), ['machine', 'machine', 'modules', 'carton', 'tagged', 'field', 'machine']);
    for (const { state, height } of still) {
        assert.equal(state.draw, 1);
        assert.ok(state.cy > 0 && state.cy < height && state.size > 0);
    }
});

/** How low in the window a figure's lowest line comes. */
const lowest = (figure, state, plain) => {
    const item = figureOf(figure, plain);
    const { ends } = draft(item, state, sheetFor(item.count));

    return Math.max(...ends.filter((_, index) => index % 2));
};

for (const [name, page] of [['a wide window', wideUnder], ['a phone', phoneUnder]]) {
    test(`${name}: the lines are under the heading over the conditions before it comes into the window, and stay under its sentence`, () => {
        const { words, room } = page.ways[1].after;
        const [, , act] = showActs(page);
        // On a phone the goods of the comparison have left over the window's top by then: nothing is seen between the two.
        assert.ok(act.arrive <= (page.wide ? words : room.top) - page.height);
        if (!page.wide) assert.equal(showActs(page)[1].leave, act.arrive);
        const item = figureOf(act.figure, !page.wide);
        for (let scroll = act.arrive; scroll < room.top; scroll += 10) {
            const { ends } = draft(item, stateAt(act, scroll, {}), sheetFor(item.count));
            assert.ok(Math.min(...ends.filter((_, index) => index % 2)) > room.top - scroll - 1, `at ${scroll}`);
        }
    });
}

for (const [name, page] of [['a wide window', wide], ['a phone', phone], ['a wide window with a heading', wideUnder], ['a phone with one', phoneUnder]]) {
    test(`${name}: the carton stays shut while new goods are read of and opens when the opened boxes are`, () => {
        const [, fresh] = page.ways;
        const flaps = (scroll) => at(page, scroll).state.flaps;
        for (let scroll = fresh.top - page.height * 0.3; scroll <= fresh.last - page.height * 0.62; scroll += 10) assert.equal(flaps(scroll), 0, `at ${scroll}`);
        assert.ok(flaps(fresh.last - page.height * 0.4) > 0.2);
        assert.equal(flaps(fresh.last - page.height * 0.19), 1);
        // With no opened boxes nobody opens it; of them alone it is opened from the start on.
        const alone = (key) => ({ ...page, ways: page.ways.map((way, index) => (index === 1 ? { ...way, key, last: way.top } : way)) });
        assert.equal(at(alone('new'), fresh.top + page.height * 0.2).state.flaps, 0);
        assert.ok(at(alone('open_box'), fresh.top).state.flaps > 0.3);
    });
}

test('beside the comparison stand goods of the kind of its first pair, or none', () => {
    const figures = { ram: 'modules', ssd: 'drives', cpu: 'chips', gpu: 'card', laptop: 'notebook' };
    for (const [kind, figure] of Object.entries(figures)) {
        assert.equal(comparedFigure([{ kind }, { kind: 'gpu' }]), kind);
        assert.equal(showActs({ ...wide, ways: [{ ...wide.ways[0], key: kind }, ...wide.ways.slice(1)] })[1].figure, figure);
    }
    for (const pairs of [[], [{ kind: null }], [{ kind: 'toString' }], [{ kind: 'new' }], [{ kind: null }, { kind: 'ssd' }]]) assert.equal(comparedFigure(pairs), BARE);
});

for (const [name, page] of [['a wide window', wide], ['a phone', phone]]) {
    test(`${name}: without a figure for the comparison nothing is drawn behind its words, and the next one comes up from there`, () => {
        const bare = { ...page, ways: [{ ...page.ways[0], key: BARE }, ...page.ways.slice(1)] };
        assert.deepEqual(showActs(bare).map(({ figure }) => figure), ['machine', 'carton', 'tagged', 'field', 'machine']);
        assert.ok(at(bare, page.stage.top + page.height * 0.05).state.light === 1);
        for (let scroll = page.ways[0].top - page.height * 0.44; scroll < page.ways[1].top - page.height * 0.8; scroll += 20) assert.equal(at(bare, scroll).state.light, 0, `at ${scroll}`);
        assert.equal(at(bare, page.ways[1].top).state.light, 1);
        const still = stillFigures({ ...bare, hero: stretch(900, 1800), stage: stretch(2854, 3754), outro: stretch(7200, 8000) });
        assert.deepEqual(still.map(({ figure }) => figure), ['machine', 'machine', 'carton', 'tagged', 'field', 'machine']);
    });
}

test('on a phone the goods beside the comparison go up over its words and are never behind them', () => {
    for (const key of ['ram', 'ssd', 'cpu', 'gpu', 'laptop']) {
        const page = { ...phone, ways: [{ ...phone.ways[0], key }, ...phone.ways.slice(1)] };
        const [, act] = showActs(page);
        const { words, read } = page.ways[0];
        // They are there before the words come into the window, and stay until the last of them is under the header.
        assert.ok(words - act.arrive >= page.height * 0.99 && read - act.leave <= page.header);
        for (let scroll = act.arrive; scroll <= act.leave; scroll += 10) {
            const bottom = lowest(act.figure, stateAt(act, scroll, {}), true);
            assert.ok(bottom < words - scroll, `${key} at ${scroll}: ${bottom}`);
        }
        const [, , still] = stillFigures({ ...page, hero: stretch(900, 1800), stage: stretch(2854, 3754), outro: stretch(7200, 8000) });
        assert.ok(lowest(still.figure, still.state, true) < words - page.ways[0].top);
    }
});

test('on a still page new goods stand in a carton nobody opened, and an opened box has its own', () => {
    const parts = ['ram', 'new', 'open_box', 'used'].map((key, index) => ({ key, top: 3754 + index * 900, bottom: 4654 + index * 900, words: 4240 }));
    const still = stillFigures({ ...wide, ways: parts, hero: stretch(900, 1800), stage: stretch(2854, 3754), brands: null, outro: stretch(7400, 8200) }).slice(3, 6);
    assert.deepEqual(still.map(({ figure, top, state }) => [figure, top, state.flaps, state.rise]), [['carton', 4654, 0, 0], ['carton', 5554, 1, 1], ['tagged', 6454, undefined, undefined]]);
});

test('through the ground of a small text the strongest line of the scene leaves the quietest letters 4.5 to 1', () => {
    const css = readFileSync(new URL('../../resources/css/home.css', import.meta.url), 'utf8');
    const drawn = readFileSync(new URL('../../resources/js/Components/Home/LineScene.vue', import.meta.url), 'utf8');
    const [, selectors, veil] = css.match(/:is\(([^)]*)\) \{\s*--veil: rgb\(([^)]*)\); background-color: var\(--veil\)/);
    const [red, green, blue, , cover] = veil.split(' ');
    const ground = [red, green, blue].map(Number);
    const tones = [...drawn.match(/const TONES = (.*);/)[1].matchAll(/\[([\d, ]+)\]/g)].map(([, rgb]) => rgb.split(',').map(Number));
    const luminance = (rgb) => rgb.map((value) => value / 255).map((value) => (value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4)).reduce((sum, value, index) => sum + value * [0.2126, 0.7152, 0.0722][index], 0);
    const muted = [170, 170, 185];
    assert.equal(tones.length, 2);
    assert.ok(Math.max(...Object.values(LIGHTS)) <= 1);
    for (const tone of tones) {
        const seen = tone.map((value, index) => ground[index] * Number(cover) + value * (1 - Number(cover)));
        const contrast = (luminance(muted) + 0.05) / (luminance(seen) + 0.05);
        assert.ok(contrast >= 4.5, contrast.toFixed(2));
    }
    // Everything on this part of the page that is set small enough to need it.
    for (const small of ['.ask__lead', '.doors__all', '.door', '.doors__server', '.pair', '.way__text', '.way__price small', '.way__price span', '.way__count', '.way__link', '.home-label', '.brands__row sup', '.outro__count', '.outro__budgets a', '.store-contacts', '.catalog-footer']) {
        assert.ok(selectors.split(', ').includes(small), `${small} has no ground of its own`);
    }
    // A later rule of the same strength may not take the ground away again.
    for (const own of ['door', 'pair', 'doors__all']) assert.ok(!new RegExp(`\\.${own} \\{[^}]*background(-color)?:`).test(css), own);
    assert.ok(!/\.way__link \{[^}]*background:/.test(css) && !/\.outro__budgets a \{[^}]*background:/.test(css));
});
