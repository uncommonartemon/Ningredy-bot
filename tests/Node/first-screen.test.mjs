import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import { after, before, test } from 'node:test';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import { chromium } from 'playwright-core';
import { build } from 'vite';

// The first screen of the start page as a visitor meets it (decision of 2026-12-27): the light is a frame that answers at
// once, and the stage names the kind it is on. The shop's own components and styles are built here and pointed at in a
// real browser. Nothing leaves it: every request is answered from this file.
const root = fileURLToPath(new URL('../../', import.meta.url));
const entry = `
    import '/resources/css/app.css';
    import '/resources/css/header.css';
    import { createInertiaApp } from '@inertiajs/vue3';
    import { createApp, h } from 'vue';
    import FirstScreen from '/resources/js/Components/Home/FirstScreen.vue';
    createInertiaApp({ page: window.__page, progress: false, resolve: () => ({ render() { return h('main', { class: 'catalog-page home-page' }, h(FirstScreen, this.$attrs)); } }),
        setup: ({ el, App, props, plugin }) => createApp({ render: () => h(App, props) }).use(plugin).mount(el) });`;

let browser = null;
let script = '';
let styles = '';
before(async () => {
    for (const channel of ['msedge', 'chrome', null]) {
        try {
            browser = await chromium.launch({ headless: true, ...(channel ? { channel } : {}) });
            break;
        } catch {
            // Try the next locally available Chromium channel.
        }
    }
    if (!browser) return;
    const [result] = [await build({
        root,
        configFile: false,
        publicDir: false,
        logLevel: 'error',
        define: { 'process.env.NODE_ENV': '"production"' },
        plugins: [{ name: 'entry', resolveId: (id) => (id.endsWith('first-screen-entry.js') ? '\0first-screen-entry.js' : null), load: (id) => (id === '\0first-screen-entry.js' ? entry : null) }, tailwindcss(), vue()],
        build: { write: false, minify: false, cssCodeSplit: false, lib: { entry: 'first-screen-entry.js', formats: ['iife'], name: 'FirstScreen', fileName: 'app' } },
    })].flat();
    script = result.output.find((file) => file.type === 'chunk').code;
    styles = result.output.find((file) => file.fileName.endsWith('.css')).source;
});
after(() => browser?.close());

const NAMES = ['Laptops', 'Drives', 'Memory', 'Processors', 'Graphics cards', 'Monitors', 'Mobile phones'];
const lowest = { price: 100, currency: 'CZK' };
const product = (kind, index) => ({
    id: kind * 10 + index, url: `/products/${kind}-${index}`, title: `${NAMES[kind]} product number ${index} with a long name of many words, 16 GB, 1 TB`, translations: {},
    price: 100 * (index + 1) + kind, price_from: false, currency: 'CZK', own_price: false, stock_status: 'in_stock', condition: ['new', 'used', 'open_box'][index], image: `/photos/${kind}-${index}.svg`, image_set: [],
});
const SLUGS = ['laptops', 'ssd', 'ram', 'cpu', 'gpu', 'monitors', 'mobile-phones'];
// The second kind has two products, the third one, the fourth none with a photo.
const COUNTS = [3, 2, 1, 0, 3, 3, 3];
const props = {
    board: { products: 142, kinds: SLUGS.map((slug, kind) => ({ name: NAMES[kind], slug, translations: {}, icons: [slug], count: kind + 2, lowest })) },
    picks: Object.fromEntries(SLUGS.map((slug, kind) => [slug, Array.from({ length: COUNTS[kind] }, (_, index) => product(kind, index))])),
    arrivals: [2, 1, 0].map((index) => product(0, index)),
    goods: ['laptop', 'component', 'other'],
    conditions: [{ key: 'new', count: 3 }, { key: 'used', count: 2 }],
    stats: { products: 142, in_stock: 139, lowest },
};

const show = (name, [width, height], assertions, { given = props, ...options } = {}) => test(name, async (t) => {
    if (!browser) {
        t.skip('No Chromium available on this machine.');
        return;
    }
    const context = await browser.newContext({ viewport: { width, height }, ...options });
    try {
        const page = await context.newPage();
        const errors = [];
        const photos = [];
        page.on('pageerror', (error) => errors.push(error.message));
        const data = JSON.stringify({ component: 'Home', props: { errors: {}, ...given }, url: '/', version: '1' }).replaceAll('<', '\\u003c');
        await page.route('**/*', (route) => {
            const { pathname } = new URL(route.request().url());
            if (pathname === '/') return route.fulfill({ contentType: 'text/html', body: `<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><link rel="stylesheet" href="/app.css"><div id="app"></div><script>window.__page = ${data}</script><script src="/app.js"></script>` });
            if (pathname === '/app.js') return route.fulfill({ contentType: 'text/javascript; charset=utf-8', body: script });
            if (pathname === '/app.css') return route.fulfill({ contentType: 'text/css; charset=utf-8', body: styles });
            if (pathname.startsWith('/photos/')) {
                photos.push(pathname);
                return route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="80" height="60"><rect width="80" height="60"/></svg>' });
            }

            return route.fulfill({ status: 404, body: '' });
        });
        await page.goto('http://shop.test/');
        await page.locator('.kind--on').waitFor();
        await assertions(page, photos);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

/** The first answer in time of a few, or the last one: a page may stumble once over something else the machine does. */
const inTime = async (page, index, sign) => {
    let answer;
    for (let attempt = 0; attempt < 4 && (answer?.late ?? true); attempt++) {
        if (attempt) await answered(page, 0, sign);
        answer = await answered(page, index, sign);
    }
    return answer;
};

const tile = (page, index) => page.locator('.kind').nth(index);
/** The kind the light is on, and the one the stage names: its newest sheet. */
const state = (page) => page.evaluate(() => ({
    lit: [...document.querySelectorAll('.kind')].flatMap((kind, index) => (kind.classList.contains('kind--on') ? [index] : [])),
    stage: [...document.querySelectorAll('.onstage__sheet')].filter((sheet) => !sheet.inert).map((sheet) => sheet.querySelector('strong').textContent).join(),
}));
/**
 * Gives the sign inside the page and tells how long the frame and the stage took to answer, and whether that was within
 * 150 ms by the page's own clock: a timer of that length starts with the sign, and both are looked at on the same frames,
 * so a busy machine, which draws late, is late for the two alike.
 */
const answered = (page, index, sign) => page.evaluate(([cell, kind]) => new Promise((resolve) => {
    const node = document.querySelectorAll('.kind')[cell];
    const name = node.querySelector('.kind__name').textContent;
    const box = node.getBoundingClientRect();
    // The pointer comes from outside the board: on its way to the stage it would be waited for.
    document.querySelector('.board').dispatchEvent(new PointerEvent('pointerleave'));
    const start = performance.now();
    let over = false;
    setTimeout(() => { over = true; }, 150);
    let lit;
    let late = false;
    if (kind === 'focus') node.focus();
    else node.dispatchEvent(new PointerEvent('pointerover', { bubbles: true, pointerType: 'mouse', clientX: box.x + 9, clientY: box.y + 9 }));
    const look = () => {
        // The frame on which the timer is first seen still counts.
        const last = over;
        if (lit === undefined && getComputedStyle(node.querySelector('.kind__frame')).opacity === '1') lit = performance.now() - start;
        const sheet = [...document.querySelectorAll('.onstage__sheet')].find((one) => !one.inert);
        if (lit !== undefined && sheet.querySelector('strong').textContent === name) return resolve({ lit, stage: performance.now() - start, late });
        if (performance.now() - start > 2000) return resolve({ lit: lit ?? Infinity, stage: Infinity, late: true });
        late = last;
        requestAnimationFrame(look);
    };
    look();
}), [index, sign]);

show('the light is a frame: the tile it is on keeps its size, its ground and its drawing', [1440, 900], async (page) => {
    const looks = () => page.evaluate(() => [...document.querySelectorAll('.kind')].map((kind) => {
        const { width, height } = kind.getBoundingClientRect();
        return { size: [width, height].map(Math.round).join('x'), ground: getComputedStyle(kind).backgroundColor, paper: getComputedStyle(kind.querySelector('.a') ?? kind).fill, price: getComputedStyle(kind.querySelector('.kind__price')).color };
    }));
    await answered(page, 4, 'point');
    const kinds = (await looks()).slice(0, -1);
    assert.equal(new Set(kinds.map((kind) => kind.size.split('x')[0])).size, 1, 'a kind is wider than another');
    assert.equal(new Set(kinds.map((kind) => kind.ground)).size, 1, 'the lit tile is filled');
    assert.equal(new Set(kinds.map((kind) => kind.paper)).size, 1);
    assert.deepEqual(kinds.map((kind) => kind.price === kinds[4].price), kinds.map((_, index) => index === 4), 'the price of the lit tile alone is mint');
});

show('a pointer is answered at once: the frame, and the stage within 150 ms, with the plate as large as before', [1440, 900], async (page) => {
    const plate = () => page.locator('.onstage').boundingBox();
    const size = await plate();
    // One after another, with offers three, two, one and none.
    for (const index of [4, 1, 2, 3, 7]) {
        const answer = await inTime(page, index, 'point');
        assert.ok(!answer.late, `tile ${index} is answered late: ${JSON.stringify(answer)}`);
        assert.deepEqual((await state(page)).lit, [index]);
        assert.deepEqual(await plate(), size);
    }
    const fades = await page.evaluate(() => getComputedStyle(document.querySelector('.kind__frame')).transitionDuration);
    assert.ok(parseFloat(fades) <= 0.09, fades);
});

show('a pointer on its way to the stage takes the light to none of the tiles it crosses, and to the one it stops on', [1440, 900], async (page) => {
    await answered(page, 2, 'point');
    // Along the first row towards the stage, over the second tile and the first, without a stop.
    const cross = (last) => page.evaluate((end) => {
        const boxes = [2, 1, 0].map((index) => document.querySelectorAll('.kind')[index].getBoundingClientRect());
        for (let x = boxes[0].x + 100; x > end; x -= 30) {
            const at = { bubbles: true, pointerType: 'mouse', clientX: x, clientY: boxes[0].y + 60 };
            document.elementFromPoint(at.clientX, at.clientY).dispatchEvent(new PointerEvent('pointermove', at));
        }
        if (end < boxes[2].x) document.querySelector('.board').dispatchEvent(new PointerEvent('pointerleave'));
    }, last);
    await cross((await page.locator('.board').boundingBox()).x - 40);
    await page.waitForTimeout(150);
    assert.deepEqual(await state(page), { lit: [2], stage: NAMES[2] });
    await cross((await tile(page, 1).boundingBox()).x + 60);
    await page.waitForTimeout(250);
    assert.deepEqual(await state(page), { lit: [1], stage: NAMES[1] });
});

show('a slow pointer lights every tile it goes over, towards the stage too', [1440, 900], async (page) => {
    await answered(page, 2, 'point');
    // About 300 pixels a second, from the third tile to the first; what is lit is read right after each step.
    const missed = await page.evaluate(async () => {
        document.querySelector('.board').dispatchEvent(new PointerEvent('pointerleave'));
        const boxes = [2, 0].map((index) => document.querySelectorAll('.kind')[index].getBoundingClientRect());
        const [start, end, y] = [boxes[0].x + 40, boxes[1].right - 40, boxes[0].y + 60];
        const [begun, wrong] = [performance.now(), []];
        for (let x = start; x > end;) {
            await new Promise((resolve) => { setTimeout(resolve, 16); });
            const now = performance.now();
            x = start - (now - begun) * 0.3;
            const target = document.elementFromPoint(x, y);
            const move = new PointerEvent('pointermove', { bubbles: true, pointerType: 'mouse', clientX: x, clientY: y });
            // As a real one, it says when the pointer was there, however busy the page has been since.
            Object.defineProperty(move, 'timeStamp', { value: now });
            target.dispatchEvent(move);
            await Promise.resolve();
            if (!target.closest('.kind').classList.contains('kind--on')) wrong.push(Math.round(x));
        }
        return wrong;
    });
    assert.deepEqual(missed, []);
});

show('a kind with two offers, with one and with none fills the stage', [1440, 900], async (page) => {
    const sheet = page.locator('.onstage__sheet:not([inert])');
    const offers = () => sheet.locator('.onstage__offers > li').evaluateAll((items) => items.map((item) => { const box = item.getBoundingClientRect(); return { left: box.left, right: box.right, top: box.top, bottom: box.bottom }; }));

    await answered(page, 1, 'point');
    const two = await offers();
    assert.equal(two.length, 2);
    assert.deepEqual([two[0].left, two[0].right], [two[1].left, two[1].right], 'the second of two leaves a hole beside it');
    // The lead is the first the page was given, the cheapest; each offer is one link to its product, with its condition.
    assert.deepEqual(await sheet.locator('.offer').evaluateAll((links) => links.map((link) => link.getAttribute('href'))), ['/products/1-0', '/products/1-1']);
    assert.match(await sheet.locator('.onstage__lead').innerText(), /product number 0[\s\S]*(New|Nové)[\s\S]*101/);
    assert.equal(await sheet.locator('.offer__notes').count(), 2);

    await answered(page, 2, 'point');
    const one = await offers();
    assert.equal(one.length, 1);
    assert.ok(one[0].bottom >= two[1].bottom - 1, 'a single offer leaves the lower part empty');

    await answered(page, 3, 'point');
    assert.equal(await sheet.locator('.onstage__actor').count(), 1);
    assert.equal(await sheet.locator('.onstage__all').getAttribute('href'), '/catalog?category=cpu');
});

show('the keyboard lights the tile in focus, which has a line of its own', [1440, 900], async (page) => {
    await page.keyboard.press('Tab');
    await page.keyboard.press('Tab');
    await page.waitForTimeout(150);
    assert.deepEqual(await state(page), { lit: [1], stage: NAMES[1] });
    assert.equal(await tile(page, 1).evaluate((node) => getComputedStyle(node).outlineStyle), 'solid');
    const answer = await inTime(page, 5, 'focus');
    assert.ok(!answer.late, JSON.stringify(answer));
});

show('the light walks by itself until the first sign, and the stage with it', [1440, 900], async (page) => {
    assert.deepEqual((await state(page)).lit, [0]);
    await page.waitForFunction(() => document.querySelectorAll('.kind')[1].classList.contains('kind--on'), null, { timeout: 5000 });
    await page.waitForTimeout(150);
    assert.equal((await state(page)).stage, NAMES[1]);
    await page.keyboard.press('Shift');
    await page.waitForTimeout(3300);
    assert.deepEqual((await state(page)).lit, [1]);
});

show('with less motion nothing fades, moves or walks, and a pointer is still answered', [1440, 900], async (page) => {
    await page.waitForTimeout(3700);
    assert.deepEqual((await state(page)).lit, [0]);
    await tile(page, 4).hover();
    // The sheet that leaves is gone with the next frames.
    await page.waitForTimeout(100);
    const now = await page.evaluate(() => ({ running: document.getAnimations().length, sheets: document.querySelectorAll('.onstage__sheet').length, moved: document.querySelectorAll('.kind--on [data-p][transform], .kind--on [data-p][style*="transform"]').length }));
    assert.deepEqual(now, { running: 0, sheets: 1, moved: 0 });
    assert.deepEqual(await state(page), { lit: [4], stage: NAMES[4] });
}, { reducedMotion: 'reduce' });

for (const [width, height] of [[1366, 768], [1440, 900], [1920, 1080]]) {
    show(`the whole first screen fits ${width}x${height}, the stage beside the board`, [width, height], async (page) => {
        const box = (selector) => page.locator(selector).boundingBox();
        const [screen, stage, board] = [await box('.first'), await box('.onstage'), await box('.board')];
        // The header's bar is not on this page: its height is what the screen leaves it.
        assert.ok(screen.height <= height - 78 + 1, `${screen.height}`);
        assert.ok(stage.x + stage.width < board.x && Math.abs(stage.y - board.y) <= 1);
    });
}

show('on a phone whose window shows the top of the stage, the walk loads no photos of the kinds it visits', [412, 915], async (page, photos) => {
    assert.ok((await page.locator('.onstage').boundingBox()).y < 915, 'the stage is out of sight and the test says nothing');
    await page.waitForFunction(() => document.querySelectorAll('.kind')[4].classList.contains('kind--on') || document.querySelectorAll('.kind')[3].classList.contains('kind--on'), null, { timeout: 9000 });
    await page.waitForTimeout(300);
    assert.ok(photos.every((path) => path.startsWith('/photos/0-')), `photos of kinds nobody looked at: ${photos}`);
    // The place of the photo is not empty meanwhile, and the visitor's first sign brings the photo.
    const [lit] = (await state(page)).lit;
    assert.equal(await page.locator('.onstage__sheet:not([inert]) .onstage__lead .onstage__actor').count(), COUNTS[lit] ? 1 : 0);
    await tile(page, 4).dispatchEvent('pointerdown', { pointerType: 'touch', bubbles: true });
    await page.locator('.onstage__sheet:not([inert]) .onstage__lead img').waitFor();
    await page.waitForTimeout(300);
    assert.ok(photos.includes('/photos/4-0.svg'));
}, { hasTouch: true, isMobile: true });

for (const size of [[360, 740], [390, 844], [1024, 768], [1440, 900]]) {
    show(`the stage names every kind whole at ${size.join('x')}`, size, async (page) => {
        for (let index = 0; index <= NAMES.length; index++) {
            await answered(page, index, 'point');
            const [room, text] = await page.locator('.onstage__sheet:not([inert]) strong').evaluate((node) => [node.clientWidth, node.scrollWidth]);
            assert.ok(text <= room, `${(await state(page)).stage}: ${text} in ${room}`);
        }
    });
}

show('on a phone the board stands first, the stage under it, and its photos are asked for once it is seen', [360, 740], async (page, photos) => {
    const box = (selector) => page.locator(selector).first().boundingBox();
    assert.ok((await box('.board')).y < (await box('.onstage')).y);
    const [first, second, third] = [await tile(page, 0).boundingBox(), await tile(page, 1).boundingBox(), await tile(page, 2).boundingBox()];
    assert.ok(first.y === second.y && third.y > first.y, 'two in a row');
    const small = await page.evaluate(() => [...document.querySelectorAll('.first *')].filter((node) => [...node.childNodes].some((child) => child.nodeType === 3 && child.textContent.trim()) && node.getClientRects().length && parseFloat(getComputedStyle(node).fontSize) < 13).map((node) => node.className));
    assert.deepEqual(small, []);
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'the page is wider than the phone');

    if ((await box('.onstage')).y >= 740) assert.deepEqual(photos, []);
    // A finger on a tile lights it before the page it opens is there.
    await tile(page, 4).dispatchEvent('pointerdown', { pointerType: 'touch', bubbles: true });
    await page.waitForTimeout(150);
    assert.deepEqual(await state(page), { lit: [4], stage: NAMES[4] });
    await page.locator('.onstage').scrollIntoViewIfNeeded();
    await page.locator('.onstage__lead img').waitFor();
    await page.waitForTimeout(2200);
    assert.ok(photos.length > 0 && photos.every((path) => /^\/photos\/[04]-/.test(path)), `photos of kinds nobody looked at: ${photos}`);
}, { hasTouch: true, isMobile: true });

for (const [held, line] of [[['new', 'used'], ['New and used.', 'Nové i použité.']], [['open_box'], ['Open-box.', 'Rozbalené.']], [[], []]]) {
    show(`the page names the conditions the catalog holds and no others: ${held.join(', ') || 'none'}`, [1440, 900], async (page) => {
        const said = await page.locator('.first__conditions').allInnerTexts();
        if (held.length) assert.ok(line.includes(said.join().replaceAll('\u00a0', ' ')), said.join());
        else assert.deepEqual(said, []);
    }, { given: { ...props, conditions: held.map((key) => ({ key, count: 1 })) } });
}

show('a screen reader is told how many products the whole catalog holds, as of any kind', [1440, 900], async (page) => {
    for (const [index, count] of [[0, 2], [NAMES.length, 142]]) assert.match(await tile(page, index).ariaSnapshot(), new RegExp(`\\b${count} produ`));
});

// The longest things an offer can say of itself, with a «from» price, on every kind of stage: beside the board, across the
// screen and on a phone. Three offers and two.
const worst = (product) => ({ ...product, condition: 'refurbished', stock_status: 'unknown', price_from: true, price: product.price + 118000 });
const noted = { ...props, picks: Object.fromEntries(Object.entries(props.picks).map(([slug, products]) => [slug, products.map(worst)])) };
for (const size of [[360, 740], [390, 844], [768, 1024], [1024, 768], [1366, 768], [1440, 900]]) {
    show(`an offer's words stay in their place at ${size.join('x')}`, size, async (page) => {
        for (const index of [4, 1]) {
            await answered(page, index, 'point');
            await page.waitForTimeout(150);
            const wrong = await page.locator('.onstage__sheet:not([inert]) li').evaluateAll((items) => items.flatMap((item) => {
                const place = item.getBoundingClientRect();
                const parts = [...item.querySelectorAll('.offer__photo, .offer__name, .offer__notes > span, .offer__price')].map((node) => [node.className || node.textContent, node.getBoundingClientRect(), node.scrollWidth - node.clientWidth]);
                return parts.flatMap(([name, box, over], at) => [
                    // The place of a note's dot lies to the left of the words, cut off when the note begins a line.
                    ...(over > 1 || box.right > place.right + 1 || box.top < place.top - 4 || box.bottom > place.bottom + 4 ? [`${name} runs out`] : []),
                    ...parts.slice(at + 1).filter(([, other]) => box.right > other.left + 16 && other.right > box.left + 16 && box.bottom > other.top + 3 && other.bottom > box.top + 3).map(([other]) => `${name} lies on ${other}`),
                ]);
            }));
            assert.deepEqual(wrong, [], `${NAMES[index]}`);
        }
    }, { given: noted });
}
