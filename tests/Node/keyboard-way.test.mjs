import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { after, before, test } from 'node:test';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import { chromium } from 'playwright-core';
import { build } from 'vite';
import { shiftIntoSight } from '../../resources/js/keepInSight.js';

// The keyboard's way through the storefront: whoever moves with keys alone always sees where they are. Where a control
// stands on the screen is known to a browser only, so the shop's own components and styles are built here and pressed in
// a real one. Nothing leaves it: every request is answered from this file.
const root = fileURLToPath(new URL('../../', import.meta.url));
const entry = `
    import '/resources/css/app.css';
    import '/resources/css/header.css';
    import '/resources/css/product.css';
    import '/resources/css/first-screen.css';
    import { createInertiaApp } from '@inertiajs/vue3';
    import { createApp, h } from 'vue';
    import CartSearch from '/resources/js/Components/Cart/CartSearch.vue';
    import FilterSection from '/resources/js/Components/FilterSection.vue';
    import HomeStory from '/resources/js/Components/Home/HomeStory.vue';
    import ProductGallery from '/resources/js/Components/ProductGallery.vue';
    import StoreMasthead from '/resources/js/Components/StoreMasthead.vue';
    import StoreSearch from '/resources/js/Components/StoreSearch.vue';
    // The header's search hangs its answers from the header's bar.
    const Header = { render: () => h('header', { class: 'store-header' }, h('div', { class: 'store-header__bar' }, h(StoreSearch))) };
    // The start page's lower part under a first screen, which here is one link two windows high.
    const Below = { render() { return h('div', [h('a', { href: '/first', style: 'display: block; height: 200vh' }, 'First screen'), h(HomeStory, this.$attrs)]); } };
    // The same under the header every page has.
    const Whole = { inheritAttrs: false, render() { return [h(StoreMasthead), h(Below, this.$attrs)]; } };
    const pages = { CartSearch, HomeStory, Below, Whole, StoreMasthead, ProductGallery, Header, Filters: { render: () => h('div', { class: 'filters-panel' }, h(FilterSection, { title: 'Brand' })) } };
    createInertiaApp({ page: window.__page, progress: false, resolve: (name) => ({ render() { return h('main', { class: ['catalog-page', { 'home-page': ['HomeStory', 'Below', 'Whole'].includes(name) }] }, h(pages[name], this.$attrs)); } }),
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
        plugins: [{ name: 'entry', resolveId: (id) => (id.endsWith('keyboard-way.js') ? '\0keyboard-way.js' : null), load: (id) => (id === '\0keyboard-way.js' ? entry : null) }, tailwindcss(), vue()],
        build: { write: false, minify: false, cssCodeSplit: false, lib: { entry: 'keyboard-way.js', formats: ['iife'], name: 'KeyboardWay', fileName: 'app' } },
    })].flat();
    script = result.output.find((file) => file.type === 'chunk').code;
    styles = result.output.find((file) => file.fileName.endsWith('.css')).source;
});
after(() => browser?.close());

const photo = (name) => `<svg xmlns="http://www.w3.org/2000/svg" width="80" height="60"><text y="30">${name}</text></svg>`;
const answers = Array.from({ length: 6 }, (_, index) => ({
    id: index + 1, variant_id: index + 1, title: `Thing ${index + 1}`, translations: {}, brand: 'Brand', url: `/products/${index + 1}`,
    price: 100, currency: 'CZK', condition: 'new', variant: { is_base_configuration: true }, image: null,
}));

const show = (name, component, size, props, assertions, options = {}) => test(name, async (t) => {
    if (!browser) {
        t.skip('No Chromium available on this machine.');
        return;
    }
    const context = await browser.newContext({ viewport: { width: size[0], height: size[1] }, ...options });
    try {
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', (error) => errors.push(error.message));
        const data = JSON.stringify({ component, props: { errors: {}, ...props }, url: '/', version: '1' }).replaceAll('<', '\\u003c');
        await page.route('**/*', (route) => {
            const { pathname } = new URL(route.request().url());
            if (pathname === '/') return route.fulfill({ contentType: 'text/html', body: `<!doctype html><meta charset="utf-8"><link rel="stylesheet" href="/app.css"><div id="app"></div><script>window.__page = ${data}</script><script src="/app.js"></script>` });
            if (pathname === '/app.js') return route.fulfill({ contentType: 'text/javascript; charset=utf-8', body: script });
            if (pathname === '/app.css') return route.fulfill({ contentType: 'text/css; charset=utf-8', body: styles });
            if (pathname === '/search/suggest') return route.fulfill({ json: { items: answers, total: answers.length } });
            if (pathname.startsWith('/photos/')) return route.fulfill({ contentType: 'image/svg+xml', body: photo(pathname) });

            return route.fulfill({ status: 404, body: '' });
        });
        await page.goto('http://shop.test/');
        await assertions(page);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

/** Whether the whole element is on the screen, cut neither by the window nor by anything it stands in; `ring` counts its focus ring. */
const inSight = (page, selector, ring = false) => page.evaluate(([css, withRing]) => {
    const node = css ? document.querySelector(css) : document.activeElement;
    const style = getComputedStyle(node);
    const room = withRing ? parseFloat(style.outlineOffset) + parseFloat(style.outlineWidth) : 0;
    const box = node.getBoundingClientRect();
    const frames = [{ left: 0, top: 0, right: innerWidth, bottom: innerHeight }];
    for (let parent = node.parentElement; parent && parent !== document.body; parent = parent.parentElement) {
        if (getComputedStyle(parent).overflowX !== 'visible') frames.push(parent.getBoundingClientRect());
    }

    return frames.every((frame) => box.left - room >= frame.left - 1 && box.top - room >= frame.top - 1
        && box.right + room <= frame.right + 1 && box.bottom + room <= frame.bottom + 1);
}, [selector, ring]);

test('something out of its window moves by just as much as brings it in', () => {
    assert.equal(shiftIntoSight(10, 20, 0, 100), 0);
    assert.equal(shiftIntoSight(-30, -10, 0, 100), 30);
    assert.equal(shiftIntoSight(90, 130, 0, 100), -30);
    assert.equal(shiftIntoSight(50, 250, 0, 100), -50, 'what is longer than its window shows its beginning');
});

for (const [component, prefix, size] of [['Header', 'store-search', [360, 420]], ['CartSearch', 'cart-search', [360, 420]], ['CartSearch', 'cart-search', [1366, 360]]]) {
    show(`the answer the arrows highlight is on the screen and the page stands still: ${prefix} at ${size.join('x')}`, component, size, {}, async (page) => {
        // The page is longer than the window, and the cart's field stands lower than its top, under the heading.
        await page.addStyleTag({ content: '.catalog-page { min-height: 2000px; } .catalog-page:has(.cart-search) { padding-top: 90px !important; }' });
        await page.locator('input[type=search]').fill('thing');
        await page.locator(`.${prefix}__item`).last().waitFor();
        const highlighted = `.${prefix}__item.active`;
        for (const key of ['ArrowDown', 'ArrowUp']) {
            for (let step = 0; step < answers.length; step++) {
                await page.keyboard.press(key);
                await page.waitForTimeout(30);
                assert.ok(await inSight(page, highlighted), `${key} ${step + 1}: the highlighted row is out of sight`);
            }
            await page.keyboard.press(key); // Through the field itself, to the other end.
        }
        assert.equal(await page.evaluate(() => scrollY), 0);
    });
}

show('the list of answers takes the room there is, however the window, the page and what stands above it change', 'CartSearch', [1366, 400], {}, async (page) => {
    await page.addStyleTag({ content: '.catalog-page { min-height: 3000px; padding-top: 180px !important; }' });
    const list = () => page.evaluate(() => {
        const node = document.querySelector('.cart-search__results');
        const { height, bottom } = node.getBoundingClientRect();
        return { height: Math.round(height), below: Math.round(innerHeight - bottom), whole: node.scrollHeight <= node.clientHeight };
    });
    const settle = () => page.waitForTimeout(100);
    await page.locator('input[type=search]').fill('thing');
    await page.locator('.cart-search__item').last().waitFor();
    const low = await list();
    assert.ok(low.height < 200, 'the list is fitted when it is shown, before any arrow');
    await page.keyboard.press('ArrowDown');

    await page.setViewportSize({ width: 1366, height: 1000 });
    await settle();
    assert.equal((await list()).whole, true, 'a grown window leaves the list cut');
    await page.setViewportSize({ width: 1366, height: 400 });
    await settle();
    assert.deepEqual(await list(), low);

    await page.evaluate(() => window.scrollTo(0, 150));
    await settle();
    const scrolled = await list();
    assert.ok(scrolled.height > low.height && scrolled.below >= 0, 'the room the scroll gave is not taken');
    await page.evaluate(() => window.scrollTo(0, 0));
    await settle();
    assert.deepEqual(await list(), low);

    // Something above the search goes away: a notice that was closed.
    await page.setViewportSize({ width: 1366, height: 460 });
    await settle();
    const under = await list();
    await page.addStyleTag({ content: '.catalog-page { min-height: 2900px; padding-top: 80px !important; }' });
    await settle();
    assert.ok((await list()).height > under.height, 'the room above is not taken');
});

show('a row that comes under a resting pointer does not take the highlight from the arrows', 'CartSearch', [360, 420], {}, async (page) => {
    await page.locator('input[type=search]').fill('thing');
    await page.locator('.cart-search__item').last().waitFor();
    await page.locator('.cart-search__item').first().hover();
    assert.equal(await page.locator('.cart-search__item.active').getAttribute('id'), 'cart-search-0', 'a moved pointer highlights');
    for (let step = 0; step < 5; step++) {
        await page.keyboard.press('ArrowDown');
        await page.waitForTimeout(150);
    }
    assert.equal(await page.locator('.cart-search__item.active').getAttribute('id'), 'cart-search-5');
});

show('Escape on an answer closes the list and gives the focus back to the words', 'Header', [1440, 900], {}, async (page) => {
    await page.locator('input[type=search]').fill('thing');
    await page.locator('.store-search__item').first().waitFor();
    await page.locator('.store-search__item').first().focus();
    await page.keyboard.press('Escape');
    assert.equal(await page.locator('.store-search__results').isVisible(), false);
    assert.equal(await page.evaluate(() => document.activeElement.type), 'search');
    assert.equal(await page.locator('input[type=search]').inputValue(), 'thing');
});

const media = Array.from({ length: 8 }, (_, index) => ({ id: index + 1, url: `/photos/${index + 1}.svg`, thumb: `/photos/small-${index + 1}.svg`, alt: '' }));
const count = (page) => page.locator('.product-gallery__count').innerText();

for (const width of [360, 1440]) {
    show(`Escape leaves the gallery at the photo that was looked at, with the focus on it, at ${width}`, 'ProductGallery', [width, 900], { media, title: 'Thing' }, async (page) => {
        await page.locator('.product-gallery__image').first().focus();
        await page.keyboard.press('Enter');
        await page.keyboard.press('ArrowRight');
        await page.keyboard.press('ArrowRight');
        await page.waitForTimeout(400);
        await page.keyboard.press('Escape');
        await page.waitForTimeout(500);
        assert.match(await count(page), /^03/);
        assert.equal(await page.evaluate(() => [...document.querySelectorAll('.product-gallery__image')].indexOf(document.activeElement)), 2);
        assert.ok(await inSight(page, null), 'the focus is out of sight');
    });
}

const focusedAmong = (page, selector) => page.evaluate((css) => [...document.querySelectorAll(css)].indexOf(document.activeElement), selector);
for (const reducedMotion of ['no-preference', 'reduce']) {
    show(`an arrow key pressed on the photo takes the focus along to the photo it shows (motion: ${reducedMotion})`, 'ProductGallery', [360, 900], { media, title: 'Thing' }, async (page) => {
        await page.locator('.product-gallery__image').first().focus();
        for (const [key, index] of [['ArrowRight', 1], ['ArrowRight', 2], ['ArrowLeft', 1], ['ArrowLeft', 0], ['ArrowLeft', 0]]) {
            await page.keyboard.press(key);
            await page.waitForTimeout(450);
            assert.match(await count(page), new RegExp(`^0${index + 1}`));
            assert.equal(await focusedAmong(page, '.product-gallery__swiper .swiper-slide > button'), index);
            assert.ok(await inSight(page, null), `${key}: the focus is out of sight at photo ${index + 1}`);
        }
        // From a thumbnail it goes along the strip, whose far end is out of sight.
        await page.locator('.product-gallery__thumbs button').first().focus();
        for (let press = 1; press < media.length; press++) await page.keyboard.press('ArrowRight');
        await page.waitForTimeout(450);
        assert.equal(await focusedAmong(page, '.product-gallery__thumbs button'), media.length - 1);
        assert.ok(await inSight(page, null, true));
        // The arrows on the screen do not move, so they keep it.
        await page.locator('.product-gallery__arrows button').first().focus();
        await page.keyboard.press('Enter');
        await page.keyboard.press('ArrowLeft');
        await page.waitForTimeout(450);
        assert.match(await count(page), /^06/);
        assert.equal(await focusedAmong(page, '.product-gallery__arrows button'), 0);
    }, { reducedMotion });
}

// The third photo does not load, though its small copy does. A photo that is not there has no button to take the focus.
const broken = media.map((item) => (item.id === 3 ? { ...item, url: '/gone.svg' } : item));
for (const opener of ['.product-gallery__image', '.product-gallery__expand']) {
    show(`Escape at a photo that did not load puts the focus on its thumbnail, on the screen: opened by ${opener}`, 'ProductGallery', [720, 400], { media: broken, title: 'Thing' }, async (page) => {
        // The strip of thumbnails stands below the lower edge of a low window.
        await page.addStyleTag({ content: '.catalog-page { min-height: 2000px; padding-top: 120px !important; }' });
        assert.equal(await inSight(page, '.product-gallery__thumbs button'), false);
        await page.locator(opener).first().focus();
        await page.keyboard.press('Enter');
        await page.keyboard.press('ArrowRight');
        await page.keyboard.press('ArrowRight');
        await page.waitForTimeout(400);
        await page.keyboard.press('Escape');
        await page.waitForTimeout(300);
        assert.match(await count(page), /^03/);
        assert.equal(await focusedAmong(page, '.product-gallery__thumbs button'), 2);
        assert.ok(await inSight(page, null, true), 'the thumbnail and its ring are not on the screen');
    });
}

show('a photo that fails while it has the focus hands it to its thumbnail', 'ProductGallery', [360, 900], { media: broken, title: 'Thing' }, async (page) => {
    let fail;
    await page.route('**/gone.svg', async (route) => { await new Promise((resolve) => { fail = resolve; }); await route.fulfill({ status: 404, body: '' }); });
    await page.locator('.product-gallery__image').first().focus();
    await page.keyboard.press('ArrowRight');
    await page.keyboard.press('ArrowRight');
    await page.waitForTimeout(450);
    assert.equal(await focusedAmong(page, '.product-gallery__swiper .swiper-slide > button'), 2);
    fail();
    await page.locator('.product-gallery__swiper .product-gallery__placeholder').waitFor();
    await page.waitForTimeout(100);
    assert.equal(await focusedAmong(page, '.product-gallery__thumbs button'), 2);
    await page.keyboard.press('ArrowRight');
    assert.match(await count(page), /^04/, 'the keys are heard no more');
});

show('the arrow keys go on working at the last photo and at the first', 'ProductGallery', [1440, 900], { media: media.slice(0, 3), title: 'Thing' }, async (page) => {
    await page.locator('.product-gallery__expand').click();
    for (const [index, back, there, next] of [[1, 'ArrowLeft', '3', '2'], [0, 'ArrowRight', '1', '2']]) {
        const button = page.locator('.product-lightbox__controls button').nth(index);
        await button.focus();
        for (let press = 0; press < 4; press++) await page.keyboard.press('Enter');
        const shown = page.locator('.product-lightbox__controls [role=status]');
        assert.equal(await shown.innerText(), `${there} / 3`, 'the buttons stop at the end');
        assert.equal(await button.getAttribute('aria-disabled'), 'true');
        assert.equal(await button.evaluate((node) => getComputedStyle(node).opacity), '1', 'a dimmed button dims its focus ring');
        await page.keyboard.press(back);
        assert.equal(await shown.innerText(), `${next} / 3`);
    }
});

show('the ring of every thumbnail is whole', 'ProductGallery', [360, 900], { media, title: 'Thing' }, async (page) => {
    await page.locator('.product-gallery__arrows button').last().focus();
    for (let index = 0; index < media.length; index++) {
        await page.keyboard.press('Tab');
        await page.waitForTimeout(50);
        assert.equal(await page.evaluate(() => document.activeElement.closest('.product-gallery__thumbs') !== null), true);
        assert.ok(await inSight(page, null, true), `the ring of thumbnail ${index + 1} is cut`);
    }
});

show('the ring of a filter\'s heading is whole', 'Filters', [1440, 900], {}, async (page) => {
    await page.keyboard.press('Tab');
    assert.equal(await page.evaluate(() => document.activeElement.className), 'filter-section__trigger');
    assert.ok(await inSight(page, null, true));
});

const brands = ['Samsung', 'Intel', 'Patriot', 'Micron', 'Western Digital', 'Kingston', 'Asus', 'Lenovo'].map((name) => ({ name, count: 3 }));
const home = { arrivals: [], conditions: [], brands, stats: { products: 24, lowest: null } };
for (const reducedMotion of ['no-preference', 'reduce']) {
    show(`a brand that takes the focus is on the screen (motion: ${reducedMotion})`, 'HomeStory', [360, 800], home, async (page) => {
        const row = () => page.evaluate(() => document.querySelector('.brands__row').getBoundingClientRect().left);
        const links = page.locator('.brands__row').first().locator('a:not([tabindex])');
        // Down to the row, and time for the run to carry its names away.
        await page.keyboard.press('Tab');
        await links.first().evaluate((node) => window.scrollTo(0, node.getBoundingClientRect().top + scrollY - 400));
        await page.waitForTimeout(3000);
        for (let index = 0; index < brands.length; index++) {
            if (index === 0) await links.first().evaluate((node) => node.focus({ preventScroll: true }));
            else await page.keyboard.press('Tab');
            await page.waitForTimeout(500);
            const box = await page.evaluate(() => { const { left, right } = document.activeElement.getBoundingClientRect(); return { left, right, name: document.activeElement.textContent }; });
            assert.ok(box.left >= 0 && (box.right <= 360 || box.left <= 32), `${box.name} stands from ${box.left} to ${box.right}`);
        }
        const held = await row();
        await page.waitForTimeout(300);
        assert.equal(await row(), held, 'the row runs away under the focus');

        // Let go, it runs on from the same place; for a visitor who asked for less motion it never ran.
        await page.evaluate(() => document.activeElement.blur());
        await page.waitForTimeout(300);
        assert.equal(await row() !== held, reducedMotion === 'no-preference');
        assert.equal(await page.evaluate(() => document.querySelector('.brands').scrollLeft), 0);
    }, { reducedMotion });
}

// The answers below the start page's first screen, with names as long as the catalog has them.
const lowest = { price: 128500, currency: 'CZK' };
const door = (label, count) => ({ place: null, values: [{ label, translations: {} }], count, lowest, href: `/catalog?door=${label}` });
const offer = (condition) => ({ id: 1, url: `/products/${condition}`, title: 'Example ABC00D0000E0FG00HI0JKLM-NOP 16GB DDR5-4800 ECC RDIMM', translations: {}, condition, currency: 'CZK', image: null, image_set: null, price: 128500 });
const asked = {
    ...home, brands: [], conditions: ['new', 'open_box', 'used'].map((key) => ({ key, count: 12, lowest, href: `/catalog?condition=${key}`, meaning: null })),
    doors: { kinds: [{ name: 'Processors', slug: 'cpu', translations: {}, word: 'cpu', by: 'socket', count: 14, href: '/catalog?category=cpu', doors: [door('1700', 6), door('1851', 4), door('AM5', 3)] }], server: null },
    pairs: [{ same: [{ key: 'socket', label: 'Socket', label_translations: {}, value: 'AM5', translations: {} }], offers: [offer('new'), offer('used')] }],
    budgets: { currency: 'CZK', ranges: [{ min: null, max: 3000, href: '/catalog?max_price=3000', count: 5 }, { min: 3000, max: 9000, href: '/catalog?min_price=3000&max_price=9000', count: 6 }, { min: 9000, max: null, href: '/catalog?min_price=9000', count: 4 }] },
};
for (const width of [360, 768, 1440, 1920]) {
    show(`what the start page asks and answers stays within the page at ${width}`, 'HomeStory', [width, 900], asked, async (page) => {
        // The big lines are fitted to the page once its letters are ready.
        await page.waitForTimeout(500);
        const found = await page.evaluate(() => {
            const boxes = (selector) => [...document.querySelectorAll(selector)].map((node) => { const { left, right, top, bottom } = node.getBoundingClientRect(); return { left, right, top, bottom, spills: node.scrollWidth > node.clientWidth + 1 }; });
            const texts = [...document.querySelectorAll('.home-story *')].filter((node) => !node.children.length && node.textContent.trim() && node.getClientRects().length);

            return { doors: boxes('.door'), pair: boxes('.pair'), offers: boxes('.pair__offer'), words: boxes('.hero__word-inner, .ask__line, .way__line'), links: boxes('.way__link, .outro__budgets a'),
                small: texts.filter((node) => parseFloat(getComputedStyle(node).fontSize) < 13).length, wide: document.documentElement.scrollWidth, sections: document.querySelectorAll('.ask--seller, .brands').length };
        });
        assert.deepEqual([found.doors.length, found.offers.length, found.links.length], [3, 2, 6]);
        for (const [name, boxes] of Object.entries(found)) {
            if (!Array.isArray(boxes)) continue;
            for (const box of boxes) assert.ok(box.left >= -1 && box.right <= width + 1 && (name === 'words' || !box.spills), `${name}: ${JSON.stringify(box)}`);
        }
        // One offer stands beside the other, on a phone too: it is the two prices that answer.
        assert.ok(Math.abs(found.offers[0].top - found.offers[1].top) < 1 && found.offers[0].right <= found.offers[1].left);
        assert.equal(found.small, 0);
        assert.ok(found.wide <= width);
        // No brands, no seller named in the settings: neither has a place on the page.
        assert.equal(found.sections, 0);
    }, { reducedMotion: 'reduce' });
}

show('a catalog with nothing to compare or to open by a part asks neither, and leads to the goods', 'HomeStory', [1440, 900], { ...home, brands: [] }, async (page) => {
    assert.deepEqual(await page.evaluate(() => ['.doors', '.pairs', '.ask', '.way', '.outro__budgets', '.hero__cta', '.outro__link'].map((selector) => document.querySelectorAll(selector).length)), [0, 0, 0, 0, 0, 1, 1]);
}, { reducedMotion: 'reduce' });

const said = (page) => page.evaluate(() => ({ lines: [...document.querySelectorAll('.hero__words, .ask__words, .way__word')].map((node) => node.getAttribute('aria-label')),
    leads: [...document.querySelectorAll('.ask__lead')].map((node) => node.textContent), server: document.querySelector('.doors__server')?.textContent ?? null,
    prices: document.querySelectorAll('.outro__budgets a').length, pairs: document.querySelectorAll('.pair').length }));
const about = (parts) => ({ ...asked, ...parts });
show('the start page says of servers, used goods, pairs and ranges only what it was given', 'HomeStory', [1440, 900],
    about({ conditions: asked.conditions.slice(0, 1), pairs: [], budgets: null }), async (page) => {
        const { lines, leads, server, prices, pairs } = await said(page);
        assert.deepEqual([server, prices, pairs], [null, 0, 0]);
        // The doors and the one condition: no comparison without a pair, no line of used goods, none of money.
        assert.deepEqual([lines.length, lines.at(-1)], [2, 'Nové']);
        // The doors to one kind have no sentence of their own: the common one is said once.
        assert.equal(leads.length, 1);
        assert.doesNotMatch(leads[0], /vedle sebe/i);
    }, { reducedMotion: 'reduce' });
for (const [width, height] of [[360, 740], [768, 1024], [1440, 900]]) {
    for (const reducedMotion of ['no-preference', 'reduce']) {
        show(`without a pair the page goes from the laptop to the conditions with no place kept between them, at ${width} (motion: ${reducedMotion})`, 'HomeStory', [width, height], about({ pairs: [] }), async (page) => {
            await page.waitForTimeout(500);
            const found = await page.evaluate(() => {
                const parts = [...document.querySelectorAll('.home-story > :is(section, .stage)')].filter((node) => node.offsetHeight > 0);

                return { names: parts.map((node) => node.className), gaps: parts.slice(1).map((node, index) => Math.round(node.getBoundingClientRect().top - parts[index].getBoundingClientRect().bottom)),
                    stage: document.querySelector('.stage--apart').offsetHeight, figures: [...document.querySelectorAll('[data-figure]')].map((node) => node.dataset.figure) };
            });
            assert.deepEqual(found.names, ['hero', 'stage stage--apart', 'ask ask--states', ...(reducedMotion === 'reduce' ? [] : ['stage stage--foot']), 'outro']);
            assert.deepEqual([...new Set(found.gaps)], [0]);
            assert.equal(found.stage, height);
            assert.deepEqual(found.figures, ['new', 'open_box', 'used']);
        }, { reducedMotion });
    }
}
show('a comparison of goods that have no drawing has the whole width for its heading', 'HomeStory', [1440, 900], about({ pairs: [{ ...asked.pairs[0], kind: null, offers: [offer('new'), offer('open_box')] }] }), async (page) => {
    await page.waitForTimeout(500);
    const [words, section, fitted] = await page.evaluate(() => [document.querySelector('.ask--compare .ask__words').clientWidth, document.querySelector('.ask--compare').clientWidth, document.querySelector('.ask--compare .ask__words').style.fontSize]);
    assert.deepEqual([words, fitted], [section, '']);
}, { reducedMotion: 'reduce' });
show('server memory is named beside the doors while there is any', 'HomeStory', [1440, 900],
    about({ doors: { ...asked.doors, server: { count: 7, lowest, href: '/catalog?server' } } }), async (page) => {
        const { lines, leads, server, prices } = await said(page);
        assert.match(server, /RDIMM.*\(7\)/s);
        assert.equal(prices, 3);
        assert.equal(lines.filter((line) => /říkáme/.test(line)).length, 1);
        assert.equal(leads.filter((lead) => /vedle sebe/.test(lead)).length, 1);
    }, { reducedMotion: 'reduce' });

const shop = { legal: { name: 'Example s.r.o.', company_id: '00000000' }, address: 'Praha',
    channels: [{ kind: 'email', text: 'shop@example.test', href: 'mailto:shop@example.test' }, { kind: 'telegram', text: '@example', href: 'https://t.me/example' }] };
const plain = (text) => text?.replaceAll(/[\u00a0\u202f]/g, ' ').replaceAll(/\s+/g, ' ').trim() ?? null;
const textsOf = async (page, selector) => (await page.locator(selector).allTextContents()).map(plain);

// Doors enough to fill a phone's window, with names as long as the shop has: the fixed button to the catalog comes in among them.
const memory = (place, type, count) => ({ place, values: [{ label: place === 'laptop' ? 'SO-DIMM' : 'DIMM', translations: {} }, { label: type, translations: {} }], count, lowest, href: `/catalog?door=${place}-${type}` });
const everyDoor = { kinds: [{ name: 'Paměti', slug: 'ram', translations: {}, word: 'ram', by: 'memory', count: 24, href: '/catalog?category=ram', doors: [memory('laptop', 'DDR4', 6), memory('laptop', 'DDR5', 5), memory('desktop', 'DDR4', 7), memory('desktop', 'DDR5', 6)] }, ...asked.doors.kinds],
    server: { count: 7, lowest, href: '/catalog?server' } };
const way = about({ brands, shop, board: { products: 3, kinds: [] }, doors: everyDoor });
const STOPS = '.home-story :is(a[href], button):not(.home-dock):not([tabindex="-1"])';
/** What has the focus, and whatever fixed to the window lies over it: the header where it stands, the button where it comes to stand. */
const underFixed = () => {
    const node = document.activeElement;
    const { top, bottom, left, right } = node.getBoundingClientRect();
    const [header, dock] = [document.querySelector('.store-header__bar'), document.querySelector('.home-dock')];
    const [bar, style] = [header.getBoundingClientRect(), getComputedStyle(dock)];
    const button = { top: innerHeight - parseFloat(style.bottom) - dock.offsetHeight, left: dock.offsetLeft, right: dock.offsetLeft + dock.offsetWidth };
    let light = 1;
    for (let at = node; at instanceof Element; at = at.parentElement) light *= Number(getComputedStyle(at).opacity);

    return { href: node.getAttribute('href') ?? node.textContent, dock: node === dock, light, top: Math.round(top), bottom: Math.round(bottom), height: innerHeight, scroll: scrollY,
        header: header.offsetHeight, underHeader: getComputedStyle(header).visibility !== 'hidden' && bar.bottom > top + 0.5,
        shown: dock.classList.contains('home-dock--shown'), underDock: dock.classList.contains('home-dock--shown') && bottom > button.top + 0.5 && right > button.left && left < button.right };
};
const SIZES = [[360, 740], [360, 640], [390, 844], [1440, 900]];
const setUp = async (page, locale) => {
    await page.addInitScript((chosen) => localStorage.setItem('catalog_locale', chosen), locale);
    await page.reload();
    await page.waitForTimeout(1500);
};
// With motion on an entrance that has not played yet hides nothing from the keyboard.
for (const size of SIZES) {
    for (const locale of ['cs', 'uk']) {
        for (const reducedMotion of ['no-preference', 'reduce']) {
            const at = `at ${size.join('x')} in ${locale} (motion: ${reducedMotion})`;
            show(`the keyboard goes down through every link of the start page, each lit and clear of what is fixed to the window, ${at}`, 'Whole', size, way, async (page) => {
                await setUp(page, locale);
                const links = await page.evaluate((stops) => [...document.querySelectorAll(stops)].map((node) => node.getAttribute('href') ?? node.textContent), STOPS);
                for (const part of ['/catalog?door=1700', '/catalog?door=desktop-DDR5', '/catalog?category=cpu', '/catalog?server', '/products/used', '/catalog?condition=used', 'mailto:shop@example.test', '/catalog?min_price=9000', '/catalog']) assert.ok(links.includes(part), `${part} is not on the page`);
                await page.locator('a[href="/first"]').evaluate((node) => node.focus({ preventScroll: true }));
                const [covered, buttons] = [[], []];
                for (const [step, link] of links.entries()) {
                    await page.keyboard.press('Tab');
                    let now = await page.evaluate(underFixed);
                    assert.equal(now.href, link, `stop ${step + 1}`);
                    // At once, not when the scroll has brought the block to its light.
                    assert.ok(now.light > 0.99, `${now.href} is dim under the focus: ${now.light}`);
                    // The button comes in and the header goes out in a moment.
                    await page.waitForTimeout(100);
                    for (let wait = 0; wait < 8 && (now = await page.evaluate(underFixed)).underHeader; wait++) await page.waitForTimeout(60);
                    buttons.push(now.shown);
                    if (now.underHeader || now.underDock || now.top < -0.5 || now.bottom > now.height + 0.5) covered.push(`${now.href}: ${now.top}-${now.bottom} of ${now.height}${now.underDock ? ', under the button' : ''}${now.underHeader ? ', under the header' : ''}`);
                }
                assert.deepEqual(covered, []);
                assert.ok(buttons.filter(Boolean).length > 5, `the button stood at ${buttons.map((one, index) => (one ? links[index] : '-')).join(' ')}`);
            }, { reducedMotion });

            // Back up the page the header comes in again, over the place a browser scrolls a focused link to.
            show(`the keyboard goes back up through every link of the start page, each clear of what is fixed to the window, ${at}`, 'Whole', size, way, async (page) => {
                await setUp(page, locale);
                const links = await page.evaluate((stops) => [...document.querySelectorAll(stops)].map((node) => node.getAttribute('href') ?? node.textContent).reverse(), STOPS);
                assert.ok(links.length > 20);
                const covered = [];
                // The header counts where it stands once it is in, whether it is still on its way or not.
                const judge = (now, when) => { if (now.top < now.header - 0.5 || now.bottom > now.height + 0.5 || now.underDock) covered.push(`${now.href} ${when}: ${now.top}-${now.bottom} of ${now.height}, header ${now.header}${now.underDock ? ', under the button' : ''}`); };
                // A visitor who came down to the footer: the header went away on the way.
                await page.evaluate(() => window.scrollTo({ top: document.documentElement.scrollHeight, behavior: 'instant' }));
                await page.waitForTimeout(700);
                await page.locator(STOPS).last().evaluate((node) => node.focus());
                for (const [step, link] of links.entries()) {
                    if (step > 0) await page.keyboard.press('Shift+Tab');
                    let now = await page.evaluate(underFixed);
                    // The fixed button to the catalog stands last on the page and is no stop of the way.
                    if (now.dock) { await page.keyboard.press('Shift+Tab'); now = await page.evaluate(underFixed); }
                    assert.equal(now.href, link, `stop ${step + 1}`);
                    judge(now, 'at once');
                    await page.waitForTimeout(100);
                    judge(await page.evaluate(underFixed), 'a moment later');
                }
                assert.deepEqual(covered, []);
            }, { reducedMotion });
        }
    }
}
// In a low window the page's end lies under its last link: the link has gone out over the top, and the button does not come back.
for (const size of [[740, 360], [360, 480]]) {
    show(`at the end of the page the fixed button to the catalog is away though the last link has left the window, at ${size.join('x')}`, 'Whole', size, way, async (page) => {
        await page.waitForTimeout(1500);
        const button = () => page.evaluate(() => document.querySelector('.home-dock').classList.contains('home-dock--shown'));
        await page.locator('.ask--states').evaluate((node) => window.scrollTo({ top: node.getBoundingClientRect().top + scrollY, behavior: 'instant' }));
        await page.waitForTimeout(300);
        assert.equal(await button(), true);
        // At one jump, as the End key goes: the link is never seen in the window.
        await page.evaluate(() => window.scrollTo({ top: document.documentElement.scrollHeight, behavior: 'instant' }));
        await page.waitForTimeout(300);
        assert.ok(await page.evaluate(() => document.querySelector('.outro__link').getBoundingClientRect().bottom) < 0, 'the last link is still in the window');
        assert.equal(await button(), false);
    }, { reducedMotion: 'reduce' });
}
for (const size of [[360, 740], [1440, 900]]) {
    // The header stands in the very stretch of the window the page keeps clear for it: its own controls are not brought out of there.
    show(`the page stands still while the keyboard goes through the header, at ${size[0]}`, 'Whole', size, about({ brands, shop, board: { products: 3, kinds: [] } }), async (page) => {
        await page.waitForTimeout(1500);
        // Down, and a little up again: the header is there.
        for (const top of [2400, 2300]) {
            await page.evaluate((place) => window.scrollTo({ top: place, behavior: 'instant' }), top);
            await page.waitForTimeout(900);
        }
        const before = await page.evaluate(() => scrollY);
        await page.locator('.store-header__cart').evaluate((node) => node.focus());
        const seen = [];
        for (let step = 0; step < 6; step++) {
            await page.waitForTimeout(100);
            seen.push(await page.evaluate(() => [Boolean(document.activeElement.closest('.store-header')), scrollY]));
            await page.keyboard.press('Shift+Tab');
        }
        assert.ok(seen.filter(([inside]) => inside).length >= 4);
        assert.deepEqual([...new Set(seen.filter(([inside]) => inside).map(([, scroll]) => scroll))], [before]);
    });
}
show('the header can be used while it is still coming in', 'StoreMasthead', [1440, 900], { board: { products: 3, kinds: [] }, shop }, async (page) => {
    // Counted in every frame from the first one on: the entrance is over in a second.
    await page.addInitScript(() => {
        // Nothing remembers that the header has come in already: this file's pages are mounted twice.
        sessionStorage.clear();
        Storage.prototype.setItem = () => {};
        window.__reach = [];
        const look = () => {
            const controls = [...document.querySelectorAll('.store-header :is(.catalog-menu__button, .store-header__contact, .store-header__cart, input)')];
            if (controls.length) window.__reach.push(controls.filter((node) => node.checkVisibility({ visibilityProperty: true })).length);
            if (window.__reach.length < 30) requestAnimationFrame(look);
        };
        requestAnimationFrame(look);
    });
    await page.reload();
    await page.waitForFunction(() => window.__reach.length === 30);
    assert.deepEqual(await page.evaluate(() => [...new Set(window.__reach)]), [4]);
});

show('of a condition the page prints what the shop wrote and has no words of its own for it', 'HomeStory', [1440, 900],
    about({ conditions: asked.conditions.map((way) => (way.key === 'used' ? { ...way, meaning: { cs: 'Vyzkoušeno u nás.', uk: 'Працює.' } } : way)) }), async (page) => {
        assert.deepEqual(await textsOf(page, '.way__text'), ['', '', 'Vyzkoušeno u nás.']);
        // Everything else the block of a silent condition says is a figure or a link.
        assert.deepEqual(await textsOf(page, '.way:first-child .way__body > *'), ['', 'od128 500 Kč', '12 produktůZobrazit nové']);
    }, { reducedMotion: 'reduce' });

show('who sells is said with every way to reach them', 'HomeStory', [1440, 900], about({ shop }), async (page) => {
    assert.deepEqual(await textsOf(page, '.ask--seller .ask__lead'), ['Example s.r.o., IČO 00000000, Praha.', 'Vybrané zboží dejte do košíku a pošlete nám odkaz na něj – domluvíme se napřímo.']);
    assert.deepEqual(await page.evaluate(() => [...document.querySelectorAll('.ask--seller a')].map((node) => node.getAttribute('href'))), shop.channels.map(({ href }) => href));
    assert.match((await textsOf(page, '.ask--seller a'))[0], /shop@example\.test$/);
}, { reducedMotion: 'reduce' });
const phone = { kind: 'phone', text: '+420 000 000 000', href: 'tel:+420000000000' };
show('nobody is promised a cart sent by phone', 'HomeStory', [1440, 900], about({ shop: { ...shop, channels: [phone] } }), async (page) => {
    assert.deepEqual(await textsOf(page, '.ask--seller .ask__lead'), ['Example s.r.o., IČO 00000000, Praha.']);
}, { reducedMotion: 'reduce' });
for (const [missing, given] of [['a name', { ...shop, legal: { company_id: '00000000' } }], ['legal details', { ...shop, legal: null }], ['a way to reach them', { ...shop, channels: [] }]]) {
    show(`without ${missing} nothing is said of who sells`, 'HomeStory', [1440, 900], about({ shop: given }), async (page) => {
        assert.equal(await page.locator('.ask--compare').count(), 1);
        assert.equal(await page.locator('.ask--seller').count(), 0);
    }, { reducedMotion: 'reduce' });
}

show('the page prints the counts, the prices and the conditions it was given, and its links are theirs', 'HomeStory', [1440, 900], about({
    pairs: [{ kind: 'cpu', same: asked.pairs[0].same, offers: [{ ...offer('new'), price: 4500 }, { ...offer('used'), price: 3900 }] }] }), async (page) => {
    assert.deepEqual(await textsOf(page, '.door'), [['1700', '6 produktů'], ['1851', '4 produkty'], ['AM5', '3 produkty']].map(([socket, count]) => `Processors, patice ${socket}${count}od 128 500 Kč`));
    assert.deepEqual(await textsOf(page, '.doors__all'), ['Processors Zobrazit vše (14)']);
    assert.deepEqual(await textsOf(page, '.pair__offer .condition-mark'), ['Nové', 'Použité']);
    assert.deepEqual(await textsOf(page, '.pair__price'), ['4 500 Kč', '3 900 Kč']);
    assert.deepEqual(await textsOf(page, '.pair__same > div'), ['SocketAM5']);
    assert.deepEqual(await textsOf(page, '.way__count'), Array(3).fill('12 produktů'));
    assert.deepEqual(await textsOf(page, '.outro__budgets a'), ['do 3 000 Kč5 produktů', '3 000–9 000 Kč6 produktů', 'od 9 000 Kč4 produkty']);
    assert.deepEqual(await page.evaluate(() => [...document.querySelectorAll('.outro__budgets a')].map((node) => node.getAttribute('href'))), asked.budgets.ranges.map(({ href }) => href));
}, { reducedMotion: 'reduce' });

// The strokes of the drawing itself, without the marks far behind it, and what is read of a heading: each line's own letters.
const strokes = () => {
    window.__strokes = [];
    const { clearRect, moveTo, lineTo } = CanvasRenderingContext2D.prototype;
    let from = null;
    CanvasRenderingContext2D.prototype.clearRect = function (...box) { window.__strokes = []; return clearRect.apply(this, box); };
    CanvasRenderingContext2D.prototype.moveTo = function (x, y) { from = [x, y]; return moveTo.call(this, x, y); };
    CanvasRenderingContext2D.prototype.lineTo = function (x, y) {
        if (from && !/, 0\.13\)$/.test(this.strokeStyle)) window.__strokes.push([...from, x, y]);
        from = [x, y];
        return lineTo.call(this, x, y);
    };
};
const crossing = () => {
    const read = [...document.querySelectorAll('.ask--states > .ask__head > .ask__lead, .ask--states > .ask__head .ask__line')].map((node) => node.getBoundingClientRect()).filter(({ top, bottom }) => bottom > 0 && top < innerHeight);
    const ratio = document.querySelector('.line-scene').width / document.querySelector('.line-scene').clientWidth;
    // Whether a stroke comes into a box: what is left of it after it was cut by the box's four edges.
    const into = ([ax, ay, bx, by], { left, right, top, bottom }) => {
        let [begin, end] = [0, 1];
        for (const [at, step, low, high] of [[ax, bx - ax, left, right], [ay, by - ay, top, bottom]]) {
            if (step === 0) { if (at < low || at > high) return false; continue; }
            const [one, other] = [(low - at) / step, (high - at) / step];
            begin = Math.max(begin, Math.min(one, other));
            end = Math.min(end, Math.max(one, other));
        }
        return begin <= end;
    };
    const drawn = window.__strokes.map((stroke) => stroke.map((value) => value / ratio));

    return { seen: read.length, drawn: drawn.filter(([, ay, , by]) => Math.max(ay, by) > 0 && Math.min(ay, by) < innerHeight).length, crossed: drawn.filter((stroke) => read.some((box) => into(stroke, box))).length };
};
for (const [width, height] of [[360, 740], [768, 1024], [1440, 900], [1920, 1080]]) {
    for (const locale of ['cs', 'uk']) {
        for (const [before, pairs] of [['a comparison with a figure', [{ ...asked.pairs[0], kind: 'ssd' }]], ['one without', [{ ...asked.pairs[0], kind: null }]], ['the laptop alone', []]]) {
            show(`no line of the drawing crosses the heading over the conditions or its sentence at ${width} in ${locale}, after ${before}`, 'Below', [width, height],
                about({ brands, pairs }), async (page) => {
                    await page.addInitScript((chosen) => localStorage.setItem('catalog_locale', chosen), locale);
                    await page.addInitScript(strokes);
                    await page.reload();
                    await page.waitForTimeout(900);
                    assert.match(await page.locator('.ask--states .ask__words').getAttribute('aria-label'), locale === 'cs' ? /říkáme/ : /називаємо/i);
                    const [from, to] = await page.evaluate(() => {
                        const head = document.querySelector('.ask--states > .ask__head').getBoundingClientRect();
                        return [head.top + scrollY - innerHeight - 40, head.bottom + scrollY];
                    });
                    const [found, step] = [[], (to - from) / 40];
                    for (let at = from; at <= to; at += step) {
                        await page.evaluate((top) => window.scrollTo({ top, behavior: 'instant' }), at);
                        await page.waitForTimeout(45);
                        found.push({ at: Math.round(at - from), ...await page.evaluate(crossing) });
                    }
                    assert.ok(found.filter(({ seen }) => seen).length > 30);
                    assert.deepEqual(found.filter(({ crossed }) => crossed).map(({ at, crossed }) => `${at}: ${crossed}`), []);
                    // It is not an empty page that nothing crosses: the box stands under the sentence while it is read.
                    assert.ok(found.at(-10).drawn > 50, `${found.at(-10).drawn} strokes in the window`);
                });
        }
    }
}

// The comparison has the goods beside its words in a wide window. Whatever the words are - its heading knows three choices -
// they and the sentence under them have a column of their own, and the goods stand past it (decision of 2026-12-30).
const beside = () => {
    const boxes = [...document.querySelectorAll('.ask--compare .ask__line, .ask--compare .ask__lead')].map((node) => node.getBoundingClientRect());
    const [top, bottom] = [Math.min(...boxes.map((box) => box.top)), Math.max(...boxes.map((box) => box.bottom))];
    const ratio = document.querySelector('.line-scene').width / document.querySelector('.line-scene').clientWidth;
    const level = window.__strokes.map((stroke) => stroke.map((value) => value / ratio)).filter(([, ay, , by]) => Math.max(ay, by) > Math.max(0, top) && Math.min(ay, by) < Math.min(innerHeight, bottom));

    return { lines: Math.round(Math.max(...boxes.map((box) => box.right))), drawing: Math.round(Math.min(...level.map(([ax, , bx]) => Math.min(ax, bx)))), strokes: level.length };
};
for (const width of [900, 1280, 1440, 1920]) {
    for (const locale of ['cs', 'uk']) {
        for (const [newer, older] of [['new', 'used'], ['new', 'open_box'], ['open_box', 'used']]) {
            show(`the words of the comparison and the goods beside them do not meet at ${width} in ${locale}: ${newer}, ${older}`, 'Below', [width, 900],
                about({ pairs: [{ ...asked.pairs[0], kind: 'ssd', offers: [offer(newer), offer(older)] }] }), async (page) => {
                    await page.addInitScript((chosen) => localStorage.setItem('catalog_locale', chosen), locale);
                    await page.addInitScript(strokes);
                    for (const reducedMotion of ['reduce', 'no-preference']) {
                        await page.emulateMedia({ reducedMotion });
                        await page.reload();
                        await page.waitForTimeout(900);
                        const top = await page.evaluate(() => document.querySelector('.ask--compare').getBoundingClientRect().top + scrollY);
                        // From where the goods stand until their lines go on to the next figure.
                        for (const part of [-0.3, -0.2, -0.1, 0, 0.1, 0.2]) {
                            await page.evaluate((place) => window.scrollTo({ top: place, behavior: 'instant' }), top + part * 900);
                            await page.waitForTimeout(80);
                            const { lines, drawing, strokes: count } = await page.evaluate(beside);
                            // Lower down the words are still on their way up to where the goods stand.
                            if (part >= 0) assert.ok(count > 20, `${reducedMotion} ${part}: ${count} strokes beside the words`);
                            assert.ok(lines < drawing, `${reducedMotion} ${part}: the words end at ${lines}, the drawing begins at ${drawing}`);
                        }
                        const cut = await page.evaluate(() => [...document.querySelectorAll('.ask--compare .ask__line')].filter((line) => line.getBoundingClientRect().right > line.closest('.ask__head').getBoundingClientRect().right + 1).length);
                        assert.equal(cut, 0, `${reducedMotion}: a line is cut`);
                        // However long a word is, the goods do not become a stamp: two fifths of the page are theirs.
                        const share = await page.evaluate(() => { const { left, width: page } = document.querySelector('.ask--compare').getBoundingClientRect(); return Math.max(...[...document.querySelectorAll('.ask--compare .ask__line')].map((line) => (line.getBoundingClientRect().right - left) / page)); });
                        assert.ok(share < 0.6, `${reducedMotion}: the words take ${share.toFixed(2)} of the page`);
                    }
                });
        }
    }
}

show('on a still page every condition keeps the room for a figure of its own', 'HomeStory', [1440, 900], asked, async (page) => {
    const heights = await page.evaluate(() => [...document.querySelectorAll('.way')].map((node) => node.getBoundingClientRect().height));
    assert.ok(heights[1] >= 899 && heights[2] >= 899, heights.join());
}, { reducedMotion: 'reduce' });

// The big lines are fitted to the page by the letters they are really drawn with. Each part of the poster face is a file of
// its own, asked for by the first letter that needs it, and here it comes only when the test lets it.
const LATE = { cs: ['latin', 'latin-ext'], uk: ['cyrillic'], en: ['latin'] };
const fitted = (page) => page.evaluate(() => [...document.querySelectorAll('.hero__words, .ask__words, .way__word, .outro__link')].map((node) => {
    const lines = [...node.querySelectorAll('.hero__word-inner, .ask__line, .way__line, :scope > span > i:last-child')];
    return { text: node.getAttribute('aria-label'), shrunk: node.style.fontSize !== '', size: Math.round(parseFloat(getComputedStyle(node).fontSize) * 10) / 10, right: Math.round(Math.max(...lines.map((line) => line.offsetLeft + line.offsetWidth))) };
}));
/** The same lines of the same size within the page. With motion on the letters lean while they are measured: a line may differ by a hair. */
const asFitted = (found, wanted) => {
    assert.deepEqual(found.map(({ text }) => text), wanted.map(({ text }) => text));
    found.forEach(({ text, size, right }, index) => assert.ok(right <= 328 && Math.abs(size / wanted[index].size - 1) < 0.04, `${text}: ${size} px up to ${right}, not ${wanted[index].size} px`));
};
const PARTS = ['latin', 'latin-ext', 'cyrillic', 'cyrillic-ext'].map((name) => ({ name, file: readFileSync(`${root}resources/fonts/sofia-sans-extra-condensed-${name}.woff2`) }));
/** The page in a language, with those parts of the poster face that `held` names kept back until `release` is called. */
const lettered = async (page, locale, held) => {
    const waiting = [];
    const sheet = PARTS.reduce((css, { name, file }) => css.replace(`data:font/woff2;base64,${file.toString('base64')}`, `/fonts/${name}.woff2`), String(styles));
    await page.route('**/app.css', (route) => route.fulfill({ contentType: 'text/css; charset=utf-8', body: sheet }));
    await page.route('**/fonts/*.woff2', async (route) => {
        const { name, file } = PARTS.find((part) => route.request().url().endsWith(`/${part.name}.woff2`));
        if (held.includes(name)) await new Promise((resolve) => { waiting.push(resolve); });
        await route.fulfill({ contentType: 'font/woff2', body: file });
    });
    await page.evaluate((chosen) => localStorage.setItem('catalog_locale', chosen), locale);
    await page.reload({ waitUntil: 'commit' });
    await page.locator('.outro__link').waitFor({ state: 'attached' });
    await page.waitForTimeout(700);

    return { asked: () => waiting.length, release: async () => { waiting.splice(0).forEach((resolve) => resolve()); await page.waitForTimeout(500); } };
};
for (const reducedMotion of ['reduce', 'no-preference']) {
    for (const locale of ['cs', 'uk', 'en']) {
        show(`the big lines are fitted by the letters they are drawn with, however late those come: ${locale} (motion: ${reducedMotion})`, 'HomeStory', [360, 740], about({ shop }), async (page) => {
            await lettered(page, locale, []);
            const wanted = await fitted(page);
            assert.ok(wanted.length >= 7);
            // Within the page, and one made smaller is no smaller than it has to be.
            assert.ok(wanted.every(({ right, shrunk }) => right <= 328 && (!shrunk || right > 328 * 0.93)), JSON.stringify(wanted));

            const late = await lettered(page, locale, LATE[locale]);
            assert.ok(late.asked() > 0, 'nothing was kept back');
            await late.release();
            asFitted(await fitted(page), wanted);
        }, { reducedMotion });
    }
}
show('one part of the letters does not wait for another', 'HomeStory', [360, 740], about({ shop }), async (page) => {
    const states = async () => (await fitted(page)).find(({ text }) => /називаємо/i.test(text)).size;
    await lettered(page, 'uk', []);
    const wanted = await states();
    // Of this line only the full stop is a latin sign, and it is the one still on its way.
    const late = await lettered(page, 'uk', ['latin']);
    assert.ok(late.asked() > 0, 'nothing was kept back');
    assert.ok(Math.abs(await states() - wanted) < 1, `${await states()} instead of ${wanted}`);
}, { reducedMotion: 'reduce' });
for (const reducedMotion of ['reduce', 'no-preference']) {
    show(`another language brings letters of its own, and the big lines are fitted by those (motion: ${reducedMotion})`, 'Whole', [360, 740], about({ shop, board: { products: 3, kinds: [] } }), async (page) => {
        await lettered(page, 'uk', []);
        const wanted = await fitted(page);
        const late = await lettered(page, 'cs', LATE.uk);
        assert.equal(late.asked(), 0);
        await page.locator('.locale-switcher button[aria-label="Українська"]').first().evaluate((node) => node.click());
        await page.waitForTimeout(500);
        assert.ok(late.asked() > 0, 'nothing was kept back');
        await late.release();
        asFitted(await fitted(page), wanted);
    }, { reducedMotion });
}
