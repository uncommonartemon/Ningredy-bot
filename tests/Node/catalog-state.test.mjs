import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import test, { after, before } from 'node:test';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import { chromium } from 'playwright-core';
import { build } from 'vite';
import { sameList } from '../../resources/js/catalogHistory.js';

// The catalog's page as a visitor works it: the storefront's own code, built in memory, in a real browser. The shop behind
// it is a small one made here, which answers as the server does; nothing leaves the machine.
const root = fileURLToPath(new URL('../..', import.meta.url));
const ORIGIN = 'http://shop.test';
const PORTION = 12;
const BRANDS = ['Acme', 'Bolt', 'Core', 'Delta'];
// Delta has nothing under 9 000: with that limit its option finds nothing.
const goods = Array.from({ length: 60 }, (_, index) => ({
    id: index + 1, attributes: { storage: ['256 gb', '512 gb', '1 tb'][Math.floor(index / 3) % 3], ram: ['8 gb', '16 gb', '32 gb', '64 gb'][index % 4] }, brand: index % 15 === 14 ? 'Delta' : BRANDS[index % 3], price: index % 15 === 14 ? 9500 + index : 1000.5 + ((index * 17) % 60) * 100,
}));
const card = ({ id, brand, price }) => ({ id, slug: `item-${id}`, variant_id: id, url: `/products/item-${id}`, title: `${brand} item ${id}`, translations: {}, condition: 'new', brand,
    model: String(id), type: 'component', category: { name: 'Things', slug: 'things', translations: {} }, price, compare_at_price: null, own_price: false, price_from: false, offers: 1,
    currency: 'CZK', stock_status: 'in_stock', image: null, image_set: [], attributes: [] });

const shared = { errors: {}, appName: 'Shop', catalogLocales: { storefront: ['cs', 'uk'], content: ['cs', 'uk'] }, board: { products: 60, kinds: [] }, shop: null, customer: null,
    cart: { code: null, pieces: 0, offers: [], read_at: 1 } };
/** A product's page as far as the way there and back needs it. */
const productPage = (url) => {
    const { id, slug, title, brand, price } = card(goods.find((item) => url.pathname.endsWith(`/item-${item.id}`)));
    const variant = { id, name: null, sku: null, mpn: null, gtin: null, color: null, condition: 'new', translations: {}, price, compare_at_price: null, own_price: false, currency: 'CZK', stock_status: 'in_stock', quantity: 1,
        warranty_months: null, is_default: true, attributes: [], said: [], codes: { model: null, mpn: null, gtin: null }, media_variant_id: null };
    return { component: 'Products/Show', url: url.pathname, version: '1', props: { ...shared, facts: { card: [], form: [] }, buyer: {}, similar: false, more: [],
        product: { id, slug, title, translations: {}, description: null, model: String(id), type: 'component', brand: { name: brand, country: null }, category: { name: 'Things', slug: 'things', translations: {} },
            media: [], attributes: [], variants: [variant], sources: [], selected_variant_id: id } } };
};

const answer = (url, headers) => {
    const asked = { brands: [], attributes: {} };
    for (const [key, value] of url.searchParams) {
        const [, name] = key.match(/^attributes\[(\w+)\]/) ?? [];
        if (key.startsWith('brands[')) asked.brands.push(value);
        else if (name) (asked.attributes[name] ??= []).push(value);
        else asked[key] = value;
    }
    const filters = { search: asked.search ?? '', category: asked.category ?? '', brands: asked.brands, types: [], countries: [], colors: [], stock: [], condition: [],
        // As the shop in service wrote it: with nothing chosen, an empty list and not an object.
        attributes: Object.keys(asked.attributes).length ? asked.attributes : [],
        min_price: asked.min_price ? Number(asked.min_price) : null, max_price: asked.max_price ? Number(asked.max_price) : null, sort: asked.sort ?? 'newest' };
    const chosen = (item, but) => Object.entries(asked.attributes).every(([name, values]) => name === but || values.includes(item.attributes[name]));
    const inPrice = goods.filter((item) => (filters.min_price === null || item.price >= filters.min_price) && (filters.max_price === null || item.price <= filters.max_price)
        && `${item.brand} item ${item.id}`.toLowerCase().includes(filters.search.toLowerCase()));
    const ofBrands = (item) => !filters.brands.length || filters.brands.includes(item.brand);
    const priced = inPrice.filter((item) => chosen(item));
    const found = priced.filter((item) => !filters.brands.length || filters.brands.includes(item.brand));
    if (filters.sort === 'price_asc') found.sort((one, other) => one.price - other.price);
    const current = Number(asked.page ?? 1);
    const last = Math.max(1, Math.ceil(found.length / PORTION));
    const products = { data: found.slice((current - 1) * PORTION, current * PORTION).map(card), current_page: current, last_page: last, per_page: PORTION, total: found.length };
    const facets = { trail: filters.category ? [{ name: 'Things', slug: 'things', translations: {} }] : [], tiles: [],
        columns: [{ key: 'brands', label: 'Brand', leading: true, options: BRANDS.map((value) => ({ value, label: value, translations: [], count: priced.filter((item) => item.brand === value).length })) }],
        attributes: ['storage', 'ram'].map((key) => ({ key, label: key, translations: {}, in_form: true, options: [...new Set(goods.map((item) => item.attributes[key]))]
            .map((value) => ({ value, label: value, translations: [], count: inPrice.filter((item) => ofBrands(item) && chosen(item, key) && item.attributes[key] === value).length })) })),
        price: found.length ? { min: 1000.5, max: 9559, currency: 'CZK' } : { min: null, max: null, currency: null } };
    const { page, ...rest } = asked;
    const query = new URLSearchParams(Object.entries(rest).flatMap(([key, value]) => (key === 'brands' ? value.map((brand, index) => [`brands[${index}]`, brand])
        : key === 'attributes' ? Object.entries(value).flatMap(([name, values]) => values.map((held, index) => [`attributes[${name}][${index}]`, held])) : [[key, value]])));
    if (page) query.set('page', page);
    const only = headers['x-inertia-partial-data']?.split(',');
    const props = { ...shared, products, filters, facets };
    const reset = headers['x-inertia-reset'] === 'products';

    // A space is %20 in the server's spelling of an address and + in the browser's.
    return { component: 'Catalog/Index', url: `/catalog${query.size ? `?${String(query).replaceAll('+', '%20')}` : ''}`, version: '1',
        props: only ? Object.fromEntries(Object.entries(props).filter(([key]) => key === 'errors' || only.includes(key))) : props,
        ...(reset ? {} : { [headers['x-inertia-infinite-scroll-merge-intent'] === 'prepend' ? 'prependProps' : 'mergeProps']: ['products.data'], matchPropsOn: ['products.data.id'] }),
        scrollProps: { products: { pageName: 'page', previousPage: current > 1 ? current - 1 : null, nextPage: current < last ? current + 1 : null, currentPage: current, reset } } };
};

let browser;
let files;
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
    const { output } = await build({ root, configFile: false, logLevel: 'silent', publicDir: false, plugins: [tailwindcss(), vue()],
        build: { write: false, minify: false, rollupOptions: { input: 'resources/js/app.js' } } });
    files = new Map(output.map((file) => [`/${file.fileName}`, file]));
}, { timeout: 120000 });
after(() => browser?.close());

const TYPES = { js: 'text/javascript', css: 'text/css' };
const SIZES = { phone: { width: 360, height: 800 }, desktop: { width: 1440, height: 900 } };

/** One visitor who came to the catalog from the start page. `late(url)` says for how long an answer is on its way. */
const visit = (name, size, path, story, { motion = 'reduce' } = {}) => test(name, { timeout: 60000 }, async (t) => {
    if (!browser) {
        t.skip('No Chromium available on this machine.');
        return;
    }
    const context = await browser.newContext({ viewport: SIZES[size], reducedMotion: motion, locale: 'cs-CZ' });
    try {
        await context.addCookies([{ name: 'catalog_locale', value: 'cs', url: ORIGIN }]);
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', (error) => errors.push(error.message));
        // What the browser itself notes about an answer that failed is not the page's.
        page.on('console', (message) => message.type() === 'error' && !message.text().startsWith('Failed to load resource') && errors.push(message.text()));
        /** `fails(url)`: 'network', or the status of an answer that is no list. */
        const shop = { late: () => 0, fails: () => null, asked: [] };
        await page.route('**/*', async (route) => {
            const url = new URL(route.request().url());
            const file = files.get(url.pathname);
            if (file) return route.fulfill({ contentType: TYPES[url.pathname.split('.').at(-1)] ?? 'font/woff2', body: file.code ?? Buffer.from(file.source) });
            if (url.pathname === '/') return route.fulfill({ contentType: 'text/html', body: '<h1>Start</h1>' });
            if (url.pathname.startsWith('/products/')) return route.fulfill({ contentType: 'application/json', headers: { 'X-Inertia': 'true', Vary: 'X-Inertia' }, body: JSON.stringify(productPage(url)) });
            if (url.pathname !== '/catalog') return route.fulfill({ status: 404, body: '' });
            const headers = route.request().headers();
            const data = answer(url, headers);
            if (headers['x-inertia']) {
                shop.asked.push(url.search);
                await new Promise((resolve) => { setTimeout(resolve, shop.late(url)); });
                const failing = shop.fails(url);
                if (failing === 'network') return route.abort('connectionrefused').catch(() => {});
                if (failing) return route.fulfill({ status: failing, contentType: 'text/html', body: '<h1>Server error</h1>' }).catch(() => {});
                return route.fulfill({ contentType: 'application/json', headers: { 'X-Inertia': 'true', Vary: 'X-Inertia' }, body: JSON.stringify(data) }).catch(() => {});
            }
            const entry = [...files.values()].find((chunk) => chunk.isEntry);
            const sheets = [...files.keys()].filter((name) => name.endsWith('.css')).map((name) => `<link rel="stylesheet" href="${name}">`).join('');
            return route.fulfill({ contentType: 'text/html', body: `<!doctype html><html lang="cs"><head>${sheets}<script type="module" src="/${entry.fileName}"></script></head><body>
                <script data-page="app" type="application/json">${JSON.stringify(data).replaceAll('</', '<\\/')}</script><div id="app"></div></body></html>` });
        });
        const see = {
            /** The address as the visitor reads it, in one order and without the sorting nobody chose. */
            address: () => page.evaluate(() => decodeURIComponent(location.pathname + location.search.replaceAll('%20', '+')))
                .then((address) => { const [path, query = ''] = address.split('?'); return [path, query.split('&').filter((part) => part && part !== 'sort=newest').sort().join('&')].filter(Boolean).join('?'); }),
            total: async () => Number.parseInt(await page.locator('.catalog-title__count').textContent(), 10),
            cards: () => page.locator('.products-grid .product-card__link').count(),
            focused: () => page.evaluate(() => { const at = document.activeElement; return at.type === 'checkbox' ? at.value : at.className.split(' ')[0] || at.tagName; }),
            drawer: () => page.locator('.filters-panel--open').count().then(Boolean),
            // The answer is on the page, and what Inertia does a quarter of a second after it is done.
            settled: async (wait = 60) => {
                await page.waitForTimeout(wait);
                await page.waitForFunction(() => document.querySelector('#catalog-results')?.getAttribute('aria-busy') === 'false');
                await page.waitForTimeout(400);
            },
            /** What the visitor sees of the page's state: without the address, which few of them read. */
            screen: () => page.evaluate(() => JSON.stringify([document.querySelector('.catalog-heading')?.textContent, document.querySelector('.catalog-title__count')?.textContent,
                [...document.querySelectorAll('.products-grid .product-card__link')].map((link) => link.textContent.trim()), [...document.querySelectorAll('.filter-chip')].map((chip) => chip.textContent),
                document.querySelector('.sort-tabs button[aria-pressed="true"], .sort-tabs .active')?.textContent, Boolean(document.querySelector('.filters-panel--open')), document.querySelector('h1')?.textContent])),
            back: async () => { await page.goBack(); await page.waitForTimeout(400); },
            brand: (value) => page.locator(`.filters-panel input[value="${value}"]`),
            upTo: () => page.locator('.price-fields input').nth(1),
            openDrawer: async () => { await page.locator('.mobile-filter-button').click(); await page.waitForTimeout(300); },
        };
        await page.goto(`${ORIGIN}/`);
        await page.goto(ORIGIN + path);
        await page.waitForSelector('.products-grid .product-card__link');
        await see.settled();
        await story(page, see, shop);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

/** Presses Back until the start page. Every press must change what is on the screen; the addresses it went through are returned. */
const backToStart = async (page, see) => {
    const way = [];
    for (let step = 0; step < 20 && await see.address() !== '/'; step++) {
        const shown = await see.screen();
        await see.back();
        assert.notEqual(await see.screen(), shown, `a press of Back changed nothing at ${await see.address()}`);
        way.push(await see.address());
    }
    return way;
};

const readTo = async (page, see, cards) => {
    for (let step = 0; step < 40 && await see.cards() < cards; step++) {
        await page.mouse.wheel(0, 900);
        await page.waitForTimeout(100);
    }
    await page.waitForTimeout(400);
    assert.equal(await see.cards(), cards);
};

visit('a list that starts again is not addressed by the portions of the list before', 'desktop', '/catalog', async (page, see) => {
    await readTo(page, see, 36);
    assert.match(await see.address(), /page=[23]/);

    // Eleven products, all on the page already, most of them with the second and the third portion.
    await page.locator('.store-search input').fill('item 2');
    await see.settled(400);
    assert.equal(await see.total(), 11);
    for (let step = 0; step < 6; step++) {
        assert.equal(await see.address(), '/catalog?search=item+2');
        await page.mouse.wheel(0, 150);
        await page.waitForTimeout(350);
    }

    await page.locator('.catalog-title__clear').click();
    await see.settled();
    await readTo(page, see, 36);
    assert.match(await see.address(), /^\/catalog\?page=[23]$/, 'a list read further is addressed again');
});

visit('a portion of the list before does not join the list after it', 'desktop', '/catalog', async (page, see, shop) => {
    shop.late = (url) => (url.searchParams.has('page') ? 900 : 0);
    await page.mouse.wheel(0, 2500);
    await page.waitForTimeout(200);
    assert.ok(shop.asked.some((address) => address.includes('page=2')));

    await page.evaluate(() => document.querySelector('.filters-panel input[value="Delta"]').click());
    await see.settled();
    await page.waitForTimeout(900);

    assert.equal(await see.address(), '/catalog?brands[0]=Delta');
    assert.equal(await see.cards(), await see.total());
});

visit('Back undoes the filters one by one and leaves the catalog only after them', 'desktop', '/catalog?category=things', async (page, see) => {
    await see.brand('Acme').click();
    await see.settled();
    await page.locator('.sort-tabs button').nth(1).click();
    await see.settled();
    assert.equal(await see.address(), '/catalog?brands[0]=Acme&category=things&sort=price_asc');

    await see.back();
    assert.equal(await see.address(), '/catalog?brands[0]=Acme&category=things');
    assert.ok(await see.brand('Acme').isChecked());
    await see.back();
    assert.equal(await see.address(), '/catalog?category=things');
    assert.equal(await see.total(), 60);
    assert.ok(!await see.brand('Acme').isChecked());
    await page.goForward();
    await page.waitForTimeout(400);
    assert.ok(await see.brand('Acme').isChecked());
    await see.back();
    await see.back();
    assert.equal(await see.address(), '/');
});

visit('Back from a filter brings the list back with every portion that was read', 'desktop', '/catalog', async (page, see) => {
    await readTo(page, see, 36);
    await page.evaluate(() => document.querySelector('.filters-panel input[value="Acme"]').click());
    await see.settled();
    // The window stays as far down as it was, and the shorter list may have its second portion there already.
    assert.match(await see.address(), /^\/catalog\?brands\[0\]=Acme(&page=2)?$/);

    await see.back();
    assert.equal(await see.cards(), 36);
    assert.match(await see.address(), /^\/catalog\?page=[23]$/);
});

visit('words typed in one go are one entry, words typed later are another', 'desktop', '/catalog', async (page, see) => {
    const search = page.locator('.store-search input');
    await search.pressSequentially('acme', { delay: 30 });
    await see.settled(400);
    await search.pressSequentially(' item 1', { delay: 30 });
    await see.settled(400);
    assert.equal(await see.address(), '/catalog?search=acme+item+1');
    await page.waitForTimeout(3100);
    await search.fill('bolt');
    await see.settled(400);

    await see.back();
    assert.equal(await see.address(), '/catalog?search=acme+item+1');
    await see.back();
    assert.equal(await see.address(), '/catalog');
});

for (const [name, clear] of Object.entries({
    'by emptying the field': (page) => page.locator('.store-search input').fill(''),
    'by the cross in the field': (page) => page.locator('.store-search__clear').click(),
    'by the cross of the heading': (page) => page.locator('.catalog-title__clear').click(),
    'by the button of the empty page': (page) => page.locator('.empty-state button').click(),
})) {
    visit(`a search cleared at once is taken back by Back, and no press of it changes nothing (${name})`, 'desktop', '/catalog', async (page, see) => {
        const words = name.includes('empty page') ? 'zqzq' : 'acme';
        const search = page.locator('.store-search input');
        await search.fill(words);
        await see.settled(400);
        await clear(page);
        await see.settled();
        assert.equal(await see.address(), '/catalog');
        // Other words and then the same again, within the same pause: the last ones do not take a place beside their equals.
        await search.fill('bolt');
        await see.settled(400);
        await search.fill(words);
        await see.settled(400);
        assert.deepEqual(await backToStart(page, see), ['/catalog?search=bolt', `/catalog?search=${words}`, '/catalog', '/']);
    });
}

visit('a choice that ends in the list already shown is no entry', 'desktop', '/catalog', async (page, see, shop) => {
    const search = page.locator('.store-search input');
    await search.focus();
    await page.keyboard.press('Enter');
    await see.settled();
    shop.late = () => 250;
    await see.brand('Acme').click();
    await page.waitForTimeout(80);
    await see.brand('Acme').click();
    await see.settled();
    shop.late = () => 0;
    await readTo(page, see, 24);
    await search.focus();
    await page.keyboard.press('Enter');
    await see.settled();
    assert.equal(await see.address(), '/catalog');
    await search.fill('acme ');
    await see.settled(400);
    await page.waitForTimeout(3100);
    await search.fill('acme');
    await see.settled(400);
    assert.deepEqual(await backToStart(page, see), ['/catalog', '/']);
});

visit('the whole catalog has one address, whether it was opened or cleared to', 'desktop', '/catalog?brands[]=Acme', async (page, see) => {
    await page.locator('.clear-filters').click();
    await see.settled();
    assert.equal(await page.evaluate(() => location.search), '');
    await page.locator('.catalog-footer__all').click();
    await see.settled();
    assert.deepEqual(await backToStart(page, see), ['/catalog?brands[0]=Acme', '/']);
});

visit('a visitor who goes Back at once breaks nothing', 'desktop', '/catalog', async (page, see) => {
    await see.brand('Acme').click();
    await page.waitForFunction(() => location.search.includes('Acme'));
    await see.back();
    assert.equal(await see.address(), '/catalog');
    assert.equal(await see.total(), 60);
});

visit('Back closes the drawer first, with what was chosen in it, and then undoes the choices', 'phone', '/catalog', async (page, see) => {
    await page.evaluate(() => { document.querySelector('.products-grid').dataset.same = 'yes'; });
    await see.openDrawer();
    await see.brand('Acme').click();
    await see.settled();
    await see.brand('Bolt').click();
    await see.settled();
    assert.ok(await see.drawer());

    await see.back();
    assert.ok(!await see.drawer());
    assert.equal(await see.address(), '/catalog?brands[0]=Acme&brands[1]=Bolt');
    assert.equal(await see.focused(), 'mobile-filter-button');
    assert.equal(await page.locator('.products-grid').getAttribute('data-same'), 'yes', 'the page under the drawer is not built again');
    await see.back();
    assert.equal(await see.address(), '/catalog?brands[0]=Acme');
    await see.back();
    assert.equal(await see.address(), '/catalog');
    await see.back();
    assert.equal(await see.address(), '/');
});

visit('a drawer closed by its button leaves nothing to press Back through', 'phone', '/catalog', async (page, see) => {
    await see.openDrawer();
    await page.locator('.filters-close').click();
    await page.waitForTimeout(300);
    assert.ok(!await see.drawer());
    await page.goForward();
    await page.waitForTimeout(400);
    assert.ok(await see.drawer(), 'Forward opens it again');
    await see.back();
    assert.ok(!await see.drawer());
    await see.openDrawer();
    await see.brand('Acme').click();
    await see.settled();
    await page.locator('.filters-mobile-footer > button').click();
    await page.waitForTimeout(300);
    assert.ok(!await see.drawer());

    await see.back();
    assert.equal(await see.address(), '/catalog');
    await see.back();
    assert.equal(await see.address(), '/');
});

visit('a drawer left before the answer came keeps the choice and its entry', 'phone', '/catalog', async (page, see, shop) => {
    shop.late = () => 700;
    for (const leave of [() => page.goBack(), () => page.locator('.filters-mobile-footer > button').click()]) {
        await see.openDrawer();
        await see.brand('Acme').click();
        await page.waitForTimeout(100);
        await leave();
        await see.settled();
        assert.ok(!await see.drawer());
        assert.equal(await see.address(), '/catalog?brands[0]=Acme');
        await see.back();
        assert.equal(await see.address(), '/catalog');
    }
    await see.back();
    assert.equal(await see.address(), '/');
});

visit('a drawer open when the page is loaded again is open after it, and Back closes it', 'phone', '/catalog', async (page, see) => {
    await see.openDrawer();
    await see.brand('Acme').click();
    await see.settled();
    for (let time = 0; time < 2; time++) {
        await page.reload();
        await see.settled();
        assert.ok(await see.drawer(), 'as it was before the page was loaded again');
    }
    await see.brand('Bolt').click();
    await see.settled();
    await see.back();
    assert.ok(!await see.drawer());
    assert.equal(await see.address(), '/catalog?brands[0]=Acme&brands[1]=Bolt');
    await see.back();
    assert.equal(await see.address(), '/catalog?brands[0]=Acme');
    await see.back();
    assert.equal(await see.address(), '/catalog');
    await see.back();
    assert.equal(await see.address(), '/');
});

visit('a window that has become wide has no drawer, and nothing to press Back through for it', 'phone', '/catalog', async (page, see) => {
    await see.openDrawer();
    await see.back();
    await page.setViewportSize(SIZES.desktop);
    await page.goForward();
    await page.waitForTimeout(700);
    assert.ok(!await see.drawer());
    assert.deepEqual(await backToStart(page, see), ['/']);
});

visit('the drawer\'s main button applies a typed price', 'phone', '/catalog', async (page, see) => {
    await see.openDrawer();
    await see.upTo().fill('3000');
    assert.equal(await page.locator('.filters-mobile-footer > button').textContent(), 'Zobrazit', 'the number of the list without the price is not promised');
    await page.locator('.filters-mobile-footer > button').click();
    await see.settled();

    assert.ok(!await see.drawer());
    assert.equal(await see.address(), '/catalog?max_price=3000');
    await see.back();
    assert.equal(await see.address(), '/catalog');
});

visit('a typed price goes with the next choice and is not kept by a drawer closed without it', 'phone', '/catalog', async (page, see) => {
    await see.openDrawer();
    await see.upTo().fill('3000.5');
    await see.brand('Acme').click();
    await see.settled();
    assert.equal(await see.address(), '/catalog?brands[0]=Acme&max_price=3000.5');
    assert.equal(await see.upTo().inputValue(), '3000.5');

    await see.upTo().fill('2000');
    await page.locator('.filters-close').click();
    await page.waitForTimeout(300);
    await see.openDrawer();
    assert.equal(await see.upTo().inputValue(), '3000.5', 'the drawer shows the price in force');
});

visit('a price that is no price is not applied and the drawer says so', 'phone', '/catalog', async (page, see) => {
    await see.openDrawer();
    await see.upTo().fill('-5');
    await page.locator('.filters-mobile-footer > button').click();
    await page.waitForTimeout(300);
    assert.ok(await see.drawer());
    assert.equal(await see.address(), '/catalog');
});

for (const size of ['phone', 'desktop']) {
    visit(`the option just used keeps the focus and can be taken back (${size})`, size, '/catalog', async (page, see, shop) => {
        shop.late = () => 300;
        if (size === 'phone') await see.openDrawer();
        await see.brand('Bolt').focus();
        await page.keyboard.press('Space');
        await page.waitForTimeout(80);
        assert.equal(await page.locator('.filters-panel').getAttribute('aria-busy'), 'true');
        assert.equal(await see.focused(), 'Bolt');
        await see.settled();
        assert.equal(await see.address(), '/catalog?brands[0]=Bolt');
        assert.equal(await see.focused(), 'Bolt');
        await page.keyboard.press('Space');
        await see.settled();
        assert.equal(await see.address(), '/catalog');
        assert.equal(await see.focused(), 'Bolt');
    });
}

visit('choices made faster than the answers come are all kept', 'desktop', '/catalog', async (page, see, shop) => {
    shop.late = () => 250;
    await see.brand('Acme').click();
    await page.waitForTimeout(100);
    await see.brand('Bolt').click();
    await page.waitForTimeout(100);
    await see.brand('Delta').click();
    await see.settled();
    assert.equal(await see.address(), '/catalog?brands[0]=Acme&brands[1]=Bolt&brands[2]=Delta');
});

visit('an option that finds nothing after it was unticked can be ticked again', 'desktop', '/catalog?max_price=3000&brands[]=Delta&brands[]=Acme', async (page, see) => {
    await see.brand('Delta').focus();
    await page.keyboard.press('Space');
    await see.settled();
    assert.equal(await see.address(), '/catalog?brands[0]=Acme&max_price=3000');
    assert.equal(await see.focused(), 'Delta');
    await page.keyboard.press('Space');
    await see.settled();
    assert.match(await see.address(), /Delta/);
});

visit('a removed filter hands the focus to the next one, the last to the heading', 'desktop', '/catalog?brands[]=Acme&brands[]=Bolt', async (page, see) => {
    await page.locator('.filter-chip').first().focus();
    await page.keyboard.press('Enter');
    await see.settled();
    assert.equal(await see.focused(), 'filter-chip');
    await page.keyboard.press('Enter');
    await see.settled();
    assert.equal(await see.address(), '/catalog');
    assert.equal(await see.focused(), 'catalog-heading');
});

visit('the slider moves by whole crowns, reaches the exact ends and keeps the focus', 'desktop', '/catalog', async (page, see) => {
    const [least, most] = [page.locator('.price-range__input--min'), page.locator('.price-range__input--max')];
    await most.focus();
    for (let press = 0; press < 3; press++) await page.keyboard.press('ArrowLeft');
    assert.equal(await see.upTo().inputValue(), '9556');
    await page.keyboard.press('Enter');
    await see.settled();
    assert.equal(await see.address(), '/catalog?max_price=9556');
    assert.equal(await see.focused(), 'price-range__input');
    await least.focus();
    await page.keyboard.press('ArrowRight');
    assert.match(await page.locator('.price-fields input').first().inputValue(), /^100[12]$/);
    await page.keyboard.press('Home');
    assert.equal(await page.locator('.price-fields input').first().inputValue(), '1000.5', 'the cheapest product stays within the limit');
});

visit('a search that found nothing speaks of the search', 'desktop', '/catalog', async (page, see) => {
    await page.locator('.store-search input').fill('zqzq');
    await see.settled(400);
    const empty = page.locator('.empty-state');
    assert.match(await empty.textContent(), /Zkuste kratší název modelu nebo kód/);
    assert.deepEqual(await empty.locator('button').allTextContents(), ['Smazat hledání']);
    assert.ok(!await page.locator('.filters-reset').count(), 'no filter is set, none is offered to be reset');
    assert.doesNotMatch(await page.locator('.filters-panel').textContent(), /nejsou uvedeny ceny/);

    await empty.locator('button').click();
    await see.settled();
    assert.equal(await see.address(), '/catalog');
    assert.equal(await see.cards(), PORTION);
    await see.back();
    assert.equal(await see.address(), '/catalog?search=zqzq');
});

visit('filters that found nothing offer to reset the filters', 'desktop', '/catalog?category=things', async (page, see) => {
    await page.locator('.price-fields input').first().fill('999999');
    await page.keyboard.press('Enter');
    await see.settled();
    assert.match(await page.locator('.empty-state').textContent(), /Upravte nebo vymažte filtry/);
    assert.deepEqual(await page.locator('.empty-state button').allTextContents(), ['Vymazat filtry']);
});

visit('words and filters that found nothing are cleared apart', 'desktop', '/catalog', async (page, see) => {
    const ways = page.locator('.empty-state button');
    const start = async () => {
        await page.goto(`${ORIGIN}/catalog?search=acme&brands[]=Bolt&category=things&sort=price_asc`);
        await see.settled();
        assert.deepEqual(await ways.allTextContents(), ['Vymazat filtry', 'Smazat hledání']);
    };
    await start();
    await ways.nth(0).click();
    await see.settled();
    assert.equal(await see.address(), '/catalog?category=things&search=acme&sort=price_asc');
    assert.equal(await page.locator('.store-search input').inputValue(), 'acme');
    assert.equal(await page.locator('.filters-panel input:checked').count(), 0);
    await start();
    await ways.nth(1).click();
    await see.settled();
    assert.equal(await see.address(), '/catalog?brands[0]=Bolt&category=things&sort=price_asc');
    assert.equal(await page.locator('.store-search input').inputValue(), '');
    await start();
    await page.locator('.filters-reset').click();
    await see.settled();
    assert.equal(await see.address(), '/catalog?category=things&sort=price_asc', 'the panel resets everything chosen on the page');
});

for (const size of ['desktop', 'phone']) {
    visit(`going backwards, the keyboard's place in the filters is not under what sticks to the panel (${size})`, size, '/catalog', async (page, see) => {
        await page.setViewportSize({ width: SIZES[size].width, height: 420 });
        if (size === 'phone') await see.openDrawer();
        const seen = { forth: 0, back: 0 };
        for (const [way, key] of [['back', 'Shift+Tab'], ['forth', 'Tab']]) {
            // The rail stands beside the list only once the page has moved.
            const top = await page.evaluate((from) => {
                if (innerWidth > 900) scrollTo(0, 900);
                const stops = document.querySelectorAll('.filters-panel .filter-section__trigger, .filters-panel .check-row input');
                stops[from === 'back' ? stops.length - 1 : 0].focus();
                return scrollY;
            }, way);
            await page.waitForTimeout(200);
            for (let step = 0; step < 12; step++) {
                await page.keyboard.press(key);
                await page.waitForTimeout(80);
                const place = await page.evaluate(() => {
                    const at = document.activeElement;
                    const panel = at.closest('.filters-panel');
                    if (!panel || at.closest('.filters-panel > header, .filters-mobile-footer')) return null;
                    const box = at.getBoundingClientRect();
                    const ring = at.type === 'range' || at.matches('.filter-section__trigger') ? 0 : 6; // A handle wears its own ring, and the first heading touches the title.
                    const foot = panel.querySelector('.filters-mobile-footer').getBoundingClientRect();
                    return { page: scrollY, over: box.top - ring - panel.querySelector('header').getBoundingClientRect().bottom, under: (foot.height ? foot.top : panel.getBoundingClientRect().bottom) - box.bottom - ring, name: at.className || at.value };
                });
                if (!place) break;
                seen[way]++;
                assert.equal(place.page, top, 'the page beside the panel stays where it is');
                assert.ok(place.over >= 0 && place.under >= 0, `${way} ${step}: ${JSON.stringify(place)}`);
            }
        }
        assert.ok(seen.back > 5 && seen.forth > 5);
    });
}

visit('a reset from the keyboard draws no ring around the whole panel', 'phone', '/catalog?brands[]=Acme', async (page, see) => {
    await see.openDrawer();
    await page.locator('.filters-reset').focus();
    await page.keyboard.press('Enter');
    await see.settled();
    assert.equal(await see.focused(), 'filters-panel');
    assert.equal(await page.locator('.filters-panel').evaluate((panel) => getComputedStyle(panel).outlineStyle), 'none');
    await page.keyboard.press('Tab');
    assert.equal(await see.focused(), 'filters-close');
});

visit('what the keyboard reaches is not under the bar at the foot of a phone\'s window', 'phone', '/catalog', async (page) => {
    // Names as long as the shop's: the browser reckons a link of several lines shorter than it is.
    await page.evaluate(() => document.querySelectorAll('.products-grid .product-card__link').forEach((link, index) => { link.textContent += ' of many words'.repeat(1 + (index * 5) % 12); }));
    await page.locator('.products-grid a').first().focus();
    let seen = 0;
    for (let step = 0; step < 46; step++) {
        await page.keyboard.press('Tab');
        await page.waitForTimeout(100);
        const covered = await page.evaluate(() => {
            const bar = document.querySelector('.catalog-bar--shown')?.getBoundingClientRect();
            const at = document.activeElement;
            return bar && at.closest('.products-grid') ? at.getBoundingClientRect().bottom - bar.top : null;
        });
        if (covered === null) continue;
        seen++;
        assert.ok(covered <= 0, `step ${step}: ${covered}px under the bar`);
    }
    assert.ok(seen > 5, 'the bar was there');
});

/** The ways out of the open drawer. */
const WAYS_OUT = {
    'its button': (page) => page.locator('.filters-mobile-footer > button').click(),
    'the cross': (page) => page.locator('.filters-close').click(),
    Escape: (page) => page.keyboard.press('Escape'),
    'a tap beside it': (page) => page.mouse.click(350, 400),
    Back: (page) => page.goBack(),
};
for (const [name, leave] of Object.entries(WAYS_OUT)) {
    visit(`the first characteristics ticked in the drawer stay when it is closed by ${name}`, 'phone', '/catalog?category=things', async (page, see) => {
        await see.openDrawer();
        await see.brand('512 gb').click();
        await see.settled();
        assert.equal(await see.total(), 21);
        assert.equal(await page.locator('.check-row:has(input[value="8 gb"]) small').textContent(), '(5)', 'the numbers follow the choice');
        await leave(page);
        await see.settled();
        assert.ok(!await see.drawer());
        assert.equal(await see.address(), '/catalog?attributes[storage][0]=512+gb&category=things');
        assert.equal(await see.total(), 21);

        // One more value of it and another characteristic.
        await see.openDrawer();
        await see.brand('1 tb').click();
        await see.settled();
        await see.brand('16 gb').click();
        await see.settled();
        await leave(page);
        await see.settled();
        assert.equal(await see.address(), '/catalog?attributes[ram][0]=16+gb&attributes[storage][0]=512+gb&attributes[storage][1]=1+tb&category=things');
        assert.deepEqual(await backToStart(page, see), ['/catalog?attributes[storage][0]=512+gb&attributes[storage][1]=1+tb&category=things',
            '/catalog?attributes[storage][0]=512+gb&category=things', '/catalog?category=things', '/']);
    });
}

visit('Back undoes the characteristics one by one, from the first', 'desktop', '/catalog?category=things', async (page, see) => {
    for (const value of ['512 gb', '1 tb', '16 gb']) {
        await see.brand(value).click();
        await see.settled();
    }
    assert.equal(await see.address(), '/catalog?attributes[ram][0]=16+gb&attributes[storage][0]=512+gb&attributes[storage][1]=1+tb&category=things');
    await see.back();
    assert.deepEqual([await see.brand('16 gb').isChecked(), await see.brand('1 tb').isChecked()], [false, true]);
    await see.back();
    await see.back();
    assert.equal(await see.address(), '/catalog?category=things');
    assert.equal(await see.total(), 60);
    assert.equal(await page.locator('.filters-panel input:checked').count(), 0);
    await see.back();
    assert.equal(await see.address(), '/');
});

test('two lists are told apart by what is chosen, not by the brackets it came in', () => {
    const named = [];
    named.storage = ['512 gb'];
    const list = (attributes, brands = []) => ({ search: '', brands, attributes, min_price: null, sort: 'newest' });
    assert.ok(sameList(list([]), list({})));
    assert.ok(sameList(list({ storage: [] }), list([])));
    assert.ok(sameList(list({ storage: ['a', 'b'] }), list({ ram: [], storage: { 1: 'b', 2: 'a' } })));
    assert.ok(sameList(list([], ['Acme']), list([], { 1: 'Acme' })), 'a list with a gap in its numbers');
    assert.ok(!sameList(list(named), list([])));
    assert.ok(!sameList(list({ storage: ['a'] }), list({ ram: ['a'] })));
    assert.ok(!sameList(list([], ['Acme']), list([])));
});

for (const size of ['desktop', 'phone']) {
    for (const [name, choose] of Object.entries({
        'sorted': async (page) => {
            if (size === 'desktop') await page.evaluate(() => document.querySelectorAll('.sort-tabs button')[1].click());
            else await page.locator('.sort-select select').selectOption('price_asc');
        },
        'filtered': async (page, see) => {
            if (size === 'phone') await see.openDrawer();
            await page.evaluate(() => document.querySelector('.filters-panel input[value="Acme"]').click());
            await see.settled();
            if (size === 'phone') await page.locator('.filters-mobile-footer > button').click();
        },
        'freed of a filter': (page) => page.evaluate(() => document.querySelector('.filter-chip').click()),
    })) {
        visit(`a list just ${name} is where it was left after a product (${size})`, size, '/catalog?brands[]=Bolt&brands[]=Core', async (page, see) => {
            const ways = { browser: () => page.goBack(), page: () => page.locator('.product-show__breadcrumb button').click() };
            for (const [way, back] of Object.entries(ways)) {
                await page.goto(`${ORIGIN}/catalog?brands[]=Bolt&brands[]=Core`);
                await see.settled();
                await page.evaluate(() => scrollTo(0, 230));
                await page.waitForTimeout(300);
                await choose(page, see);
                await see.settled();
                assert.equal(await page.evaluate(() => scrollY), 230);
                await page.evaluate(() => [...document.querySelectorAll('.products-grid .product-card__link')].find((link) => link.getBoundingClientRect().top > 120).click());
                await page.waitForSelector('.product-show');
                await page.waitForTimeout(300);
                await back();
                await page.waitForSelector('.products-grid');
                await see.settled();
                assert.equal(await page.evaluate(() => scrollY), 230, `the way back: the ${way}'s`);
            }
        });
    }

    for (const [name, failing] of Object.entries({ 'no answer': 'network', 'an error of the server': 500 })) {
        visit(`a choice met by ${name} is taken back, said and offered again (${size})`, size, '/catalog?brands[]=Bolt', async (page, see, shop) => {
            const notice = page.locator('.catalog-error');
            const phone = size === 'phone';
            if (phone) await see.openDrawer();
            shop.fails = () => failing;
            for (const value of ['Acme', '512 gb']) {
                await see.brand(value).click();
                await see.settled();
                assert.ok(!await see.brand(value).isChecked());
                assert.ok(await see.brand('Bolt').isChecked());
                assert.equal(await see.address(), '/catalog?brands[0]=Bolt');
                assert.equal(await see.total(), 20);
                assert.match(await notice.textContent(), /Seznam se nepodařilo aktualizovat/);
                assert.equal(await page.locator('#inertia-error-dialog').count(), 0, 'the server\'s own page does not cover the shop\'s');
                assert.equal(await notice.evaluate((box) => { const { left, top, width, height } = box.getBoundingClientRect(); return box.contains(document.elementFromPoint(left + width / 2, top + height / 2)); }), true, 'in sight');
            }
            await notice.locator('button').click();
            await see.settled();
            assert.equal(await notice.count(), 1, 'it failed again');
            assert.equal(await see.focused(), phone ? 'filters-panel' : 'catalog-heading');

            shop.fails = () => null;
            await notice.locator('button').click();
            await see.settled();
            assert.equal(await notice.count(), 0);
            assert.equal(await see.address(), '/catalog?attributes[storage][0]=512+gb&brands[0]=Bolt');
            assert.ok(await see.brand('512 gb').isChecked());
            assert.equal(await see.drawer(), phone);
            if (phone) await see.back();
            assert.deepEqual(await backToStart(page, see), ['/catalog?brands[0]=Bolt', '/']);
        });
    }
}

visit('a drawer opened while the page still moved leaves the place of the list as it was', 'phone', '/catalog', async (page, see) => {
    await page.evaluate(() => { scrollTo(0, 230); document.querySelector('.mobile-filter-button').click(); });
    await page.waitForTimeout(400);
    await see.back();
    assert.ok(!await see.drawer());
    await page.evaluate(() => [...document.querySelectorAll('.products-grid .product-card__link')].find((link) => link.getBoundingClientRect().top > 120).click());
    await page.waitForSelector('.product-show');
    await page.waitForTimeout(300);
    await page.goBack();
    await page.waitForSelector('.products-grid');
    await see.settled();
    assert.equal(await page.evaluate(() => scrollY), 230);
});

visit('Back that loads the page anew goes on past it', 'desktop', '/catalog?category=things', async (page, see) => {
    await see.brand('512 gb').click();
    await see.settled();
    // Inertia's infinite scroll spells the address its own way once the list has been read.
    await readTo(page, see, 21);
    await page.evaluate(() => scrollTo(0, 0));
    await page.waitForFunction(() => location.search.includes('512+gb') && !location.search.includes('page='), null, { timeout: 5000 });
    await page.waitForTimeout(300);
    // What an answer that overtook a reload leaves behind: an entry that remembers nothing of its list.
    await page.evaluate(() => history.replaceState({ ...history.state, page: { ...history.state.page, rememberedState: {} } }, ''));
    await page.goto(`${ORIGIN}/`);
    await see.back();
    await see.settled();
    assert.equal(await see.address(), '/catalog?attributes[storage][0]=512+gb&category=things');
    assert.deepEqual(await backToStart(page, see), ['/catalog?category=things', '/']);
});

visit('a drawer closed before its answer failed leaves the notice on the page', 'phone', '/catalog', async (page, see, shop) => {
    shop.fails = () => 'network';
    shop.late = () => 300;
    await see.openDrawer();
    await see.brand('Acme').click();
    await page.locator('.filters-mobile-footer > button').click();
    await see.settled(200);
    assert.ok(!await see.drawer());
    assert.ok(await page.locator('.catalog-main .catalog-error').isVisible());
    assert.equal(await see.address(), '/catalog');
    assert.deepEqual(await backToStart(page, see), ['/']);
});

visit('a portion that did not come is said and can be asked for again', 'desktop', '/catalog', async (page, see, shop) => {
    shop.fails = (url) => (url.searchParams.has('page') ? 500 : null);
    await page.evaluate(() => scrollTo(0, 2500));
    await page.waitForSelector('.catalog-error');
    await page.waitForTimeout(300);
    assert.equal(await see.cards(), 12);
    shop.fails = () => null;
    await page.locator('.catalog-error button').click();
    await page.waitForFunction(() => document.querySelectorAll('.products-grid .product-card__link').length >= 24);
    await page.waitForTimeout(300);
    assert.equal(await page.locator('.catalog-error').count(), 0);
});

visit('the list changes under the open drawer without a transition drawn over it', 'phone', '/catalog', async (page, see) => {
    // A transition that comes to its pictures is drawn; one that was skipped never does.
    await page.evaluate(() => {
        window.drawn = 0;
        const start = document.startViewTransition.bind(document);
        document.startViewTransition = (update) => {
            const transition = start(update);
            transition.ready.then(() => { window.drawn++; }, () => {});
            return transition;
        };
    });
    await see.openDrawer();
    for (const value of ['Acme', '512 gb']) {
        await see.brand(value).click();
        await see.settled();
    }
    assert.equal(await see.total(), 7);
    await see.brand('Acme').click();
    await see.settled();
    assert.equal(await see.total(), 21);
    assert.equal(await page.evaluate(() => window.drawn), 0);

    await see.back();
    await page.locator('.sort-select select').selectOption('price_asc');
    await see.settled();
    assert.equal(await page.evaluate(() => window.drawn), 1, 'with the drawer closed it is drawn as before');
}, { motion: 'no-preference' });

visit('the button of the chosen filters says whether it clears the words too', 'desktop', '/catalog?brands[]=Bolt', async (page, see) => {
    const button = page.locator('.clear-filters');
    assert.equal(await button.textContent(), 'Vymazat filtry');
    await page.goto(`${ORIGIN}/catalog?search=acme&brands[]=Bolt`);
    await see.settled();
    assert.equal(await button.textContent(), 'Vymazat vše');
    assert.equal(await page.locator('.empty-state button').first().textContent(), 'Vymazat filtry', 'this one keeps the words');
    await button.click();
    await see.settled();
    assert.equal(await see.address(), '/catalog');
    assert.equal(await page.locator('.store-search input').inputValue(), '');
});

// What Inertia puts off (a quarter of a second for the portions of the list, a tenth for the place of the window) falls due
// right after Back, while Inertia still waits for the page of the entry: the worst moment, every time.
const dueAtReturn = (page) => page.addInitScript(() => {
    const [later, never] = [window.setTimeout, window.clearTimeout];
    const waiting = new Map();
    window.setTimeout = (run, delay, ...rest) => {
        const id = later((...given) => { waiting.delete(id); run(...given); }, delay, ...rest);
        if (delay === 250 || delay === 100) waiting.set(id, run);
        return id;
    };
    window.clearTimeout = (id) => { waiting.delete(id); never(id); };
    const fall = () => [...waiting].forEach(([id, run]) => { window.clearTimeout(id); run(); });
    window.addEventListener('load', () => later(() => window.addEventListener('popstate', fall), 200));
});

for (const [name, choose] of Object.entries({
    'a tick': (page) => page.evaluate(() => document.querySelector('.filters-panel input[value="Acme"]').click()),
    'a sorting': (page) => page.evaluate(() => document.querySelectorAll('.sort-tabs button')[1].click()),
    'a search': (page) => page.locator('.store-search input').fill('item'),
})) {
    visit(`Back soon after ${name} leaves every entry its own list and address`, 'desktop', '/catalog', async (page, see) => {
        await dueAtReturn(page);
        await page.goto(`${ORIGIN}/catalog`);
        await see.settled();
        // An entry that remembers its portions is not written again when it is shown: what was put into it stays.
        await readTo(page, see, 24);
        const left = await see.address();
        await choose(page, see);
        await page.waitForFunction((before) => location.search !== before, await page.evaluate(() => location.search));
        const chosen = await see.address();
        await page.waitForTimeout(80);
        for (let time = 0; time < 2; time++) {
            await see.back();
            await see.settled();
            assert.equal(await see.address(), left);
            assert.equal(await see.total(), 60);
            assert.equal(await see.cards(), 24);
            await page.goForward();
            await see.settled();
            assert.equal((await see.address()).replace(/&page=\d+/, ''), chosen);
            assert.equal(await see.total(), name === 'a tick' ? 20 : 60);
        }
        await see.back();
        await page.reload();
        await see.settled();
        assert.equal(await see.address(), left);
        assert.equal(await see.total(), 60);
    });
}

visit('Back pressed before a transition has put its list in ends at the list of the address', 'desktop', '/catalog', async (page, see) => {
    await page.addInitScript(() => {
        const push = history.pushState.bind(history);
        history.pushState = (...entry) => {
            push(...entry);
            if (location.search.includes('Acme')) setTimeout(() => history.back(), 0);
        };
    });
    await page.goto(`${ORIGIN}/catalog`);
    await see.settled();
    await see.brand('Acme').click();
    await see.settled(600);
    assert.equal(await see.address(), '/catalog');
    assert.equal(await see.total(), 60);
    assert.ok(!await see.brand('Acme').isChecked());
    await page.goForward();
    await see.settled(400);
    assert.equal(await see.address(), '/catalog?brands[0]=Acme');
    assert.equal(await see.total(), 20);
}, { motion: 'no-preference' });

for (const motion of ['reduce', 'no-preference']) {
    visit(`a product left at once does not take the place of the list (${motion})`, 'desktop', '/catalog', async (page, see) => {
        await dueAtReturn(page);
        for (const back of [() => page.locator('.product-show__breadcrumb button').click(), () => page.goBack()]) {
            await page.goto(`${ORIGIN}/catalog`);
            await see.settled();
            await page.evaluate(() => scrollTo({ top: 230, behavior: 'instant' }));
            await page.waitForTimeout(300);
            await page.evaluate(() => [...document.querySelectorAll('.products-grid .product-card__link')].find((link) => link.getBoundingClientRect().top > 120).click());
            await page.waitForSelector('.product-show');
            await back();
            await page.waitForSelector('.products-grid');
            await see.settled(400);
            assert.equal(await page.evaluate(() => scrollY), 230);
        }
    }, { motion });
}

for (const size of ['desktop', 'phone']) {
    for (const [name, control] of Object.entries({ 'the first filter': '.filters-panel input[value="Acme"]', 'the last chip': '.filter-chip', 'clearing all': '.clear-filters' })) {
        if (size === 'phone' && name === 'the first filter') continue; // Chosen in the drawer, on whose entry the new list stands.
        visit(`Back to the list before ${name} finds it where it was left (${size})`, size, name === 'the first filter' ? '/catalog' : '/catalog?brands[]=Bolt', async (page, see, shop) => {
            await page.evaluate(() => scrollTo(0, 230));
            await page.waitForTimeout(300);
            const press = () => page.evaluate((css) => document.querySelector(css).click(), control);
            for (const late of [0, 400]) {
                shop.late = () => late;
                await press();
                await see.settled();
                await see.back();
                await see.settled();
                assert.equal(await page.evaluate(() => scrollY), 230, `an answer after ${late} ms`);
            }
            // Whoever read on while the answer was on its way left it further down.
            await press();
            await page.waitForTimeout(150);
            await page.evaluate(() => scrollBy(0, 100));
            await see.settled();
            await see.back();
            await see.settled();
            assert.equal(await page.evaluate(() => scrollY), 330);
        });
    }

    visit(`another sorting leaves the window where it is (${size})`, size, '/catalog', async (page, see) => {
        await page.evaluate(() => scrollTo(0, 600));
        await page.waitForTimeout(300);
        for (const sorting of ['price_asc', 'newest']) {
            if (size === 'desktop') await page.evaluate((second) => document.querySelectorAll('.sort-tabs button')[second].click(), Number(sorting === 'price_asc'));
            else await page.locator('.sort-select select').evaluate((select, value) => { select.value = value; select.dispatchEvent(new Event('change', { bubbles: true })); }, sorting);
            await see.settled(500);
            assert.equal(await page.evaluate(() => scrollY), 600);
        }
    });
}

visit('a portion that comes leaves the notice of a choice that failed', 'desktop', '/catalog', async (page, see, shop) => {
    const notice = page.locator('.catalog-error');
    shop.fails = () => 500;
    await see.brand('Acme').click();
    await see.settled();
    assert.equal(await notice.count(), 1);
    shop.fails = () => null;
    await readTo(page, see, 24);
    assert.equal(await notice.count(), 1);
    await notice.locator('button').click();
    await see.settled();
    assert.equal(await see.address(), '/catalog?brands[0]=Acme');
    assert.equal(await notice.count(), 0);
});

visit('a drawer opened while a list is being drawn ends the drawing', 'phone', '/catalog', async (page, see) => {
    const running = () => page.evaluate(() => document.getAnimations().some((animation) => animation.effect?.pseudoElement?.startsWith('::view-transition')));
    await page.addStyleTag({ content: '::view-transition-old(*), ::view-transition-new(*) { animation-duration: 3s !important; }' });
    await page.locator('.sort-select select').selectOption('price_asc');
    await page.waitForFunction(() => document.getAnimations().some((animation) => animation.effect?.pseudoElement?.startsWith('::view-transition')));
    await page.evaluate(() => document.querySelector('.mobile-filter-button').click());
    await page.waitForTimeout(150);
    assert.ok(await see.drawer());
    assert.equal(await running(), false);
}, { motion: 'no-preference' });
