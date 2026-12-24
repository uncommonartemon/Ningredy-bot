import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { OPEN } from '../../resources/js/lineFigures.js';
import { LIGHTS, sceneAt, showActs, stateAt, stillFigures } from '../../resources/js/lineShow.js';

// A page as it is measured: a wide window and a phone.
const stretch = (top, bottom) => ({ top, bottom });
const ways = (tops, tall) => ['restored', 'new', 'parts'].map((key, index) => ({ key, top: tops[index], bottom: tops[index] + tall }));
const wide = {
    wide: true, header: 78, width: 1440, height: 900, max: 7498, manifesto: stretch(900, 1954), stage: stretch(1954, 2854), ways: ways([2854, 3754, 4654], 900),
    brands: stretch(5608, 6323), foot: stretch(6323, 7403), outro: stretch(7403, 8231),
    rooms: { rest: { left: 640, top: 98, width: 730, height: 600 }, beside: { left: 860, top: 118, width: 500, height: 740 }, stage: { left: 76, top: 118, width: 1288, height: 740 },
        over: { left: 76, top: 78, width: 1288, height: 498 }, corner: { left: 76, top: 78, width: 900, height: 606 } },
};
const alone = { left: 8, top: 151, width: 344, height: 556 };
const over = { left: 8, top: 122, width: 344, height: 307 };
const phone = {
    wide: false, header: 118, width: 360, height: 740, max: 6080, manifesto: stretch(961, 1638), stage: stretch(1638, 2378), ways: ways([2378, 3118, 3858], 740),
    brands: stretch(4643, 5137), foot: stretch(5137, 6025), outro: stretch(6025, 6706), rooms: { rest: { left: 16, top: 336, width: 328, height: 266 }, beside: alone, stage: alone, over, corner: over },
};
const at = (page, scroll) => {
    const acts = showActs(page);
    const scene = sceneAt(acts, scroll);

    return { ...scene, figure: acts[scene.act].figure, state: stateAt(acts[scene.act], scroll, {}) };
};

for (const [name, page] of [['a wide window', wide], ['a phone', phone]]) {
    test(`${name}: each part of the page has the figure its text is about`, () => {
        const h = page.height;
        assert.deepEqual(showActs(page).map(({ figure }) => figure), ['machine', 'repair', 'carton', 'card', 'field', 'machine']);
        const standing = (scroll, figure) => { const now = at(page, scroll); assert.deepEqual([now.figure, now.next], [figure, null], `at ${scroll}`); return now.state; };
        // A way's words are read when its part fills the window.
        page.ways.forEach(({ top }, index) => standing(top, ['repair', 'carton', 'card'][index]));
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
    const acts = showActs({ ...wide, max: 1000, manifesto: stretch(800, 900), stage: nothing, ways: [], brands: null, foot: nothing, outro: stretch(900, 1500) });
    assert.deepEqual(acts.map(({ figure }) => figure), ['machine', 'machine']);
    acts.slice(1).forEach((act, index) => assert.ok(act.arrive >= acts[index].leave));
    for (let scroll = -900; scroll <= 1000; scroll += 10) {
        const { act, share, solid } = sceneAt(acts, scroll);
        for (const value of [share, solid, ...Object.values(stateAt(acts[act], scroll, {}))]) assert.ok(Number.isFinite(value));
    }
});

test('a still page has a figure standing whole for every part of it', () => {
    const still = stillFigures({ ...wide, hero: stretch(900, 1800), stage: stretch(2854, 3754), brands: stretch(6500, 7200), outro: stretch(7200, 8000) });
    assert.deepEqual(still.map(({ figure }) => figure), ['machine', 'machine', 'repair', 'carton', 'card', 'field', 'machine']);
    for (const { state, height } of still) {
        assert.equal(state.draw, 1);
        assert.ok(state.cy > 0 && state.cy < height && state.size > 0);
    }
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
    for (const small of ['.hero__copy p', '.hero__stats', '.way__text', '.way__price small', '.way__count', '.way__link', '.home-label', '.brands__row sup', '.outro__lead', '.outro__count', '.outro__budgets a', '.store-contacts', '.catalog-footer']) {
        assert.ok(selectors.split(', ').includes(small), `${small} has no ground of its own`);
    }
    // A later rule of the same strength may not take the ground away again.
    assert.ok(!/\.way__link \{[^}]*background:/.test(css) && !/\.outro__budgets a \{[^}]*background:/.test(css));
});
