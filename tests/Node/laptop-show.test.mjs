import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { LIGHTS, showPlaces, standAt } from '../../resources/js/laptopShow.js';

// A page as it is measured: a wide window and a phone.
const wide = {
    wide: true, header: 78, height: 900, max: 6500,
    manifesto: { top: 822, bottom: 1876 }, stage: { top: 1876, bottom: 2776 }, ways: { top: 2776, bottom: 4334 }, foot: { top: 4779, bottom: 5679 }, outro: { top: 5679, bottom: 6507 },
    rooms: { rest: { left: 680, top: 98, width: 690, height: 600 }, beside: { left: 960, top: 118, width: 400, height: 740 }, stage: { left: 76, top: 118, width: 1288, height: 740 } },
};
const alone = { left: 8, top: 145, width: 344, height: 560 };
const phone = {
    wide: false, header: 112, height: 740, max: 4500,
    manifesto: { top: 843, bottom: 1520 }, stage: { top: 1520, bottom: 2260 }, ways: { top: 2260, bottom: 3346 }, foot: { top: 3618, bottom: 4358 }, outro: { top: 4358, bottom: 5039 },
    rooms: { rest: { left: 16, top: 330, width: 328, height: 266 }, beside: alone, stage: alone },
};
const seen = (page, step = 10) => {
    const places = showPlaces(page);
    return Array.from({ length: Math.floor(page.max / step) + 1 }, (_, index) => ({ scroll: index * step, ...standAt(places, index * step, {}) }));
};
const at = (page, scroll) => standAt(showPlaces(page), scroll, {});

for (const [name, page] of [['a wide window', wide], ['a phone', phone]]) {
    test(`${name}: the laptop comes apart once, is held apart, and is whole and shut at the foot of the page`, () => {
        const way = seen(page).map(({ explode }) => explode);
        const top = way.findIndex((explode) => explode === 1);
        const after = way.findLastIndex((explode) => explode === 1);
        assert.equal(way[0], 0);
        assert.ok(top > 0 && way.slice(0, top).every((explode, index) => index === 0 || explode >= way[index - 1]));
        // Held for longer than a window's height, all the ways into the catalog long.
        assert.ok((after - top) * 10 > page.height && way.slice(top, after).every((explode) => explode === 1));
        assert.ok(way.slice(after).every((explode, index, rest) => index === 0 || explode <= rest[index - 1]));
        assert.deepEqual([at(page, page.max).explode, at(page, page.max).close], [0, 1]);
    });

    test(`${name}: in the stretches that are its own the laptop is in full light, over the text it is faint`, () => {
        const light = page.wide ? LIGHTS.wide : LIGHTS.narrow;
        assert.equal(at(page, page.stage.top - page.height * 0.1).alpha, 1);
        assert.equal(at(page, page.foot.top - page.height * 0.2).alpha, 1);
        for (let scroll = page.ways.top - page.height * 0.6; scroll <= page.ways.bottom - page.height * 0.6; scroll += 50) {
            assert.ok(Math.abs(at(page, scroll).alpha - light.under) < 1e-9);
        }
        assert.ok(at(page, page.max).alpha <= 0.28);
    });

    test(`${name}: the laptop never jumps, wherever the scroll is`, () => {
        const way = seen(page, 1);
        way.slice(1).forEach((pose, index) => {
            const before = way[index];
            assert.ok(Math.hypot(pose.cx - before.cx, pose.cy - before.cy) < 8, `at ${pose.scroll} it moves ${Math.hypot(pose.cx - before.cx, pose.cy - before.cy)} px for one of the scroll`);
            assert.ok(Math.abs(pose.yaw - before.yaw) < 0.02 && Math.abs(pose.explode - before.explode) < 0.02);
        });
    });
}

test('on a phone the laptop goes up with the page until its place is under the header', () => {
    const rest = at(phone, 0);
    for (const scroll of [40, 120, 218]) assert.ok(Math.abs(at(phone, scroll).cy - (rest.cy - scroll)) < 1e-9);
    assert.equal(at(phone, 218).alpha, rest.alpha);
    assert.ok(at(phone, 320).alpha < 0.3, 'faint again before the text reaches it');
});

test('a page with nothing between its scenes keeps the places in their order', () => {
    const nothing = { top: 900, bottom: 900 };
    const places = showPlaces({ ...wide, max: 1000, manifesto: { top: 800, bottom: 900 }, stage: nothing, ways: nothing, foot: nothing, outro: { top: 900, bottom: 1500 } });
    places.slice(1).forEach((place, index) => assert.ok(place.at >= places[index].at));
    for (const value of Object.values(standAt(places, 700, {}))) assert.ok(Number.isFinite(value));
});

test('where words are read over the laptop, a line of it leaves the quiet ones a contrast of 4.5 to 1', () => {
    const drawn = readFileSync(new URL('../../resources/js/Components/Home/LaptopWire.vue', import.meta.url), 'utf8');
    const tones = Object.fromEntries([...drawn.match(/const TONES = (.*);/)[1].matchAll(/(\w+): '([\d, ]+)'/g)].map(([, name, rgb]) => [name, rgb.split(',').map(Number)]));
    const full = Object.fromEntries([...drawn.match(/const FULL = (.*);/)[1].matchAll(/(\w+): (\d+)/g)].map(([, name, value]) => [name, Number(value) / 100]));
    const luminance = (rgb) => rgb.map((value) => value / 255).map((value) => (value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4)).reduce((sum, value, index) => sum + value * [0.2126, 0.7152, 0.0722][index], 0);
    const [ground, muted] = [[11, 12, 16], [170, 170, 185]];
    for (const { under, shut } of Object.values(LIGHTS)) {
        for (const [name, tone] of Object.entries(tones)) {
            // The strongest plain part is drawn at 0.95 of its tone, the parts in the accent at all of it, and the depth takes
            // a twelfth of that at least; the shut laptop is drawn at 0.95, and no line of it stands nearer than 0.85.
            const strength = Math.max(under * (name === 'accent' ? 0.92 : 0.95), shut * 0.95 * 0.85) * full[name];
            const line = tone.map((value, index) => value * strength + ground[index] * (1 - strength));
            const contrast = (luminance(muted) + 0.05) / (luminance(line) + 0.05);
            assert.ok(contrast >= 4.5, `${name}: ${contrast.toFixed(2)}`);
        }
    }
});
