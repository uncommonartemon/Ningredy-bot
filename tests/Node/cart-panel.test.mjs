import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import { after, before, test } from 'node:test';
import vue from '@vitejs/plugin-vue';
import { chromium } from 'playwright-core';
import { build } from 'vite';

// The header's cart panel in a real browser: its lines and links are drawn only once the dialog is open. Nothing leaves
// the browser: every request is answered from this file.
const root = fileURLToPath(new URL('../../', import.meta.url));
const entry = `
    import { createInertiaApp } from '@inertiajs/vue3';
    import { createApp, h } from 'vue';
    import CartPanel from '/resources/js/Components/Cart/CartPanel.vue';
    import { openCartPanel } from '/resources/js/cart.js';
    createInertiaApp({ page: window.__page, progress: false, resolve: () => CartPanel,
        setup: ({ el, App, props, plugin }) => createApp({ render: () => h(App, props) }).use(plugin).mount(el) });
    window.openCartPanel = openCartPanel;`;
const CODE = 'abcdefghjk';
// The server writes the address to send for the world: https, whatever the page was opened by.
const sheet = { code: CODE, url: `https://shop.test/cart/${CODE}`, limit: 50, pieces: 1, read_at: 2, totals: [{ currency: 'CZK', sum: 100 }],
    lines: [{ variant_id: 1, quantity: 1, counted: 1, most: 9, left: 9, state: 'ok', title: 'Notebook 1', translations: {}, brand: null, condition: null,
        variant: { is_base_configuration: true }, price: 100, compare_at_price: null, own_price: false, currency: 'CZK', sum: 100, url: null, others_url: null,
        image: null, image_set: null, added_at: '2026-12-24T10:00:01+00:00' }] };

let browser = null;
let script = '';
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
        plugins: [{ name: 'entry', resolveId: (id) => (id.endsWith('cart-panel.js') ? '\0cart-panel.js' : null), load: (id) => (id === '\0cart-panel.js' ? entry : null) }, vue()],
        build: { write: false, minify: false, lib: { entry: 'cart-panel.js', formats: ['iife'], name: 'CartPanelPage', fileName: 'app' } },
    })].flat();
    script = result.output.find((file) => file.type === 'chunk').code;
});
after(() => browser?.close());

test('«open the cart» stays on the site the page was opened on, and the address to send is the one for the world', async (t) => {
    if (!browser) {
        t.skip('No Chromium available on this machine.');
        return;
    }
    const context = await browser.newContext();
    try {
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', (error) => errors.push(error.message));
        const data = JSON.stringify({ component: 'CartPanel', props: { errors: {} }, url: '/', version: '1' });
        await context.route('**/*', (route) => {
            const { pathname } = new URL(route.request().url());
            if (pathname === '/') return route.fulfill({ contentType: 'text/html', body: `<!doctype html><meta charset="utf-8"><div id="app"></div><script>window.__page = ${data}</script><script src="/app.js"></script>` });
            if (pathname === '/app.js') return route.fulfill({ contentType: 'text/javascript; charset=utf-8', body: script });
            if (pathname === '/cart/state') return route.fulfill({ json: { cart: sheet, current: { code: CODE, pieces: 1, lines: 1, offers: { 1: 1 }, read_at: 2 } } });

            return route.fulfill({ contentType: 'text/html', body: pathname });
        });
        // The shop opened on the machine itself: plain http, a port of its own, and no https behind either.
        await page.goto('http://127.0.0.1:8099/');
        await page.evaluate(() => Object.defineProperty(navigator, 'clipboard', { value: { writeText: async (text) => { window.copied = text; } } }));
        await page.evaluate(() => window.openCartPanel());
        const open = page.locator('.cart-panel__open');
        await open.waitFor();
        const [opened] = await Promise.all([context.waitForEvent('page'), open.click()]);
        await opened.waitForURL(/\/cart\//);
        assert.equal(opened.url(), `http://127.0.0.1:8099/cart/${CODE}`);

        await page.locator('.cart-panel__copy').click();
        assert.equal(await page.evaluate(() => window.copied), sheet.url);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});
