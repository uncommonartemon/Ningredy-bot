import assert from 'node:assert/strict';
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
    import { createInertiaApp } from '@inertiajs/vue3';
    import { createApp, h } from 'vue';
    import CartSearch from '/resources/js/Components/Cart/CartSearch.vue';
    import FilterSection from '/resources/js/Components/FilterSection.vue';
    import HomeStory from '/resources/js/Components/Home/HomeStory.vue';
    import ProductGallery from '/resources/js/Components/ProductGallery.vue';
    import StoreSearch from '/resources/js/Components/StoreSearch.vue';
    // The header's search hangs its answers from the header's bar.
    const Header = { render: () => h('header', { class: 'store-header' }, h('div', { class: 'store-header__bar' }, h(StoreSearch))) };
    const pages = { CartSearch, HomeStory, ProductGallery, Header, Filters: { render: () => h('div', { class: 'filters-panel' }, h(FilterSection, { title: 'Brand' })) } };
    createInertiaApp({ page: window.__page, progress: false, resolve: (name) => ({ render() { return h('main', { class: 'catalog-page' }, h(pages[name], this.$attrs)); } }),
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
const home = { arrivals: [], ways: [], brands, stats: { products: 24, lowest: null, updated_at: null } };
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
