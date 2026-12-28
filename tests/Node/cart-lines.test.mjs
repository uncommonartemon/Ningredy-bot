import test, { after, before } from 'node:test';
import assert from 'node:assert/strict';
import { App } from '@inertiajs/vue3';
import vue from '@vitejs/plugin-vue';
import axios from 'axios';
import { createSSRApp, h } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { createServer } from 'vite';

// What a cart's lines say after a change the server answered in its own way: the real module and the real component,
// drawn as the page draws them, over a server that answers what the test tells it to.
let vite = null;
let cart = null;
let CartLines = null;
let t = null;
let clock = 0;
const asked = [];
let answers = [];

before(async () => {
    vite = await createServer({ configFile: false, plugins: [vue()], appType: 'custom', logLevel: 'error',
        server: { middlewareMode: true, hmr: false, ws: false, watch: null }, optimizeDeps: { noDiscovery: true } });
    cart = await vite.ssrLoadModule('/resources/js/cart.js');
    ({ t } = (await vite.ssrLoadModule('/resources/js/i18n.js')).useI18n());
    CartLines = (await vite.ssrLoadModule('/resources/js/Components/Cart/CartLines.vue')).default;
    axios.defaults.adapter = async (config) => {
        asked.push({ method: config.method, url: config.url, data: config.data ? JSON.parse(config.data) : null });
        const { status, data } = await answers.shift();
        // The server reads the cart as it answers.
        if (data?.cart) data.cart.read_at = ++clock;
        const response = { status, data, headers: {}, config, statusText: '' };
        if (status >= 200 && status < 300) return response;
        throw Object.assign(new Error('refused'), status ? { response } : {});
    };
});
after(() => vite?.close());

const CODE = 'abcdefghjk';
const line = (id, extra = {}) => ({ variant_id: id, quantity: 1, counted: 1, most: 9, left: 9, state: 'ok', title: `Notebook ${id}`, translations: {}, brand: null,
    condition: null, variant: { is_base_configuration: true }, price: 100, compare_at_price: null, own_price: false, currency: 'CZK', sum: 100, url: null,
    others_url: null, image: null, image_set: null, added_at: `2026-12-24T10:00:0${id}+00:00`, ...extra });
const sheet = (...lines) => ({ code: CODE, url: `https://shop.example/cart/${CODE}`, lines, limit: 50, totals: [], pieces: 0, read_at: ++clock });
const ok = (...lines) => ({ status: 200, data: { cart: sheet(...lines), current: null } });
const no = (reason, lines, left = null) => ({ status: 422, data: { reason, left, limit: 50, cart: sheet(...lines), current: null } });
const offline = { status: 0 };

/** A fresh page with these lines; the answers come in their order. */
const open = (lines, ...next) => {
    const { state, keep } = cart.useCart();
    Object.assign(state, { removed: {}, notes: {}, pending: {} });
    keep({ cart: sheet(...lines) }, false);
    asked.length = 0;
    answers = next;

    return state;
};
/** The rows as the visitor reads them, each with whether it is a removed one. */
const rows = async (state) => {
    const html = await renderToString(createSSRApp({ render: () => h(CartLines, { sheet: state.sheets[CODE] }) }));

    return html.split('<li ').slice(1).map((row) => ({ removed: row.includes('cart-line--removed'), undo: row.includes('cart-line__undo'),
        note: row.match(/<p class="cart-line__note"[^>]*>(.*?)<\/p>/)?.[1] ?? '', name: row.match(/Notebook \d/)[0] }));
};

test('a removed line that is no longer sold stays where it was with the reason and its «undo»', async () => {
    const [first, second] = [line(1), line(2)];
    const state = open([first, second], ok(second), no('gone', [second]));
    await cart.removeLine(CODE, first, 0);
    assert.deepEqual((await rows(state))[0], { removed: true, undo: true, note: '', name: 'Notebook 1' });

    const result = await cart.undoRemove(CODE, 1);
    assert.equal(result.reason, 'gone');
    const [removed, other] = await rows(state);
    assert.deepEqual([removed.name, removed.removed, removed.undo, other.name], ['Notebook 1', true, true, 'Notebook 2']);
    assert.equal(removed.note, t('cart.gone'));
});

test('an «undo» that did not reach the shop can be pressed again and brings the line back', async () => {
    const [first, second] = [line(1), line(2)];
    const state = open([first, second], ok(second), offline, ok(first, second));
    await cart.removeLine(CODE, first, 0);
    await cart.undoRemove(CODE, 1);
    assert.equal((await rows(state))[0].note, t('cart.failed'));

    await cart.undoRemove(CODE, 1);
    assert.deepEqual((await rows(state)).map((row) => [row.name, row.removed, row.note]), [['Notebook 1', false, ''], ['Notebook 2', false, '']]);
});

test('a line that comes back with fewer pieces than it had says how many are left', async () => {
    const asking = line(1, { quantity: 4, counted: 2, left: 2, most: 2, state: 'short' });
    const state = open([asking], ok(), ok(line(1, { quantity: 2, counted: 2, left: 2, most: 2 })));
    await cart.removeLine(CODE, asking, 0);
    await cart.undoRemove(CODE, 1);
    assert.deepEqual(asked.at(-1), { method: 'put', url: `/cart/${CODE}/items/1`, data: { quantity: 4, added_at: asking.added_at } });
    const [back] = await rows(state);
    assert.deepEqual([back.removed, back.note], [false, t('cart.less').replace('{n}', 2)]);
});

test('an «undo» pressed twice asks once', async () => {
    const first = line(1);
    open([first], ok(), ok(first));
    await cart.removeLine(CODE, first, 0);
    await Promise.all([cart.undoRemove(CODE, 1), cart.undoRemove(CODE, 1)]);
    assert.deepEqual(asked.map((one) => one.method), ['delete', 'put']);
});

test('a refused «undo» is said even when another change cleared its row meanwhile, and never on a page opened since', async () => {
    const [first, second] = [line(1), line(2)];
    for (const left of [false, true]) {
        let answer = null;
        const late = new Promise((resolve) => { answer = resolve; });
        const state = open([first, second], ok(second), late, ok(second));
        await cart.removeLine(CODE, first, 0);
        const undo = cart.undoRemove(CODE, 1);
        const change = cart.setQuantity(CODE, 2, 2);
        // What going to another page does.
        if (left) state.removed = {};
        answer(no('gone', [second]));
        await Promise.all([undo, change]);
        assert.deepEqual((await rows(state)).map((row) => row.name), left ? ['Notebook 2'] : ['Notebook 1', 'Notebook 2']);
    }
});

test('the reason said in a removed row goes with the row and does not wait for the same offer added again', async () => {
    const [first, second] = [line(1), line(2)];
    const state = open([first, second], ok(second), no('gone', [second]), ok(second), ok(second, first));
    await cart.removeLine(CODE, first, 0);
    await cart.undoRemove(CODE, 1);
    await cart.setQuantity(CODE, 2, 2);
    assert.deepEqual((await rows(state)).map((row) => row.name), ['Notebook 2']);
    await cart.addToCart(1, { code: CODE });
    assert.deepEqual((await rows(state)).map((row) => [row.name, row.note]), [['Notebook 2', ''], ['Notebook 1', '']]);
});

test('a removal that failed leaves the line and says so, and another line removed meanwhile keeps its «undo»', async () => {
    const [first, second, third] = [line(1), line(2), line(3)];
    let state = open([first, second], offline);
    await cart.removeLine(CODE, first, 0);
    assert.deepEqual((await rows(state)).map((row) => [row.name, row.removed]), [['Notebook 1', false], ['Notebook 2', false]]);
    assert.equal((await rows(state))[0].note, t('cart.failed'));

    state = open([first, second, third], offline, ok(first, third));
    await Promise.all([cart.removeLine(CODE, first, 0), cart.removeLine(CODE, second, 1)]);
    assert.deepEqual((await rows(state)).map((row) => [row.name, row.undo]), [['Notebook 1', false], ['Notebook 2', true], ['Notebook 3', false]]);
});

test('the only line that could not be removed leaves no empty «removed» behind', async () => {
    const state = open([line(1)], offline);
    await cart.removeLine(CODE, line(1), 0);
    assert.equal(state.removed[CODE], undefined);
});

test('an «undo» answered after another line was removed brings its own line back and leaves the other its «undo»', async () => {
    const [first, second, third] = [line(1), line(2), line(3)];
    const state = open([first, second, third], ok(second, third), ok(first, second, third), ok(first, third), ok(first, second, third));
    await cart.removeLine(CODE, first, 0);
    // «Undo» is on its way when the next line is taken out.
    await Promise.all([cart.undoRemove(CODE, 1), cart.removeLine(CODE, second, 1)]);
    assert.deepEqual((await rows(state)).map((row) => [row.name, row.undo]), [['Notebook 1', false], ['Notebook 2', true], ['Notebook 3', false]]);

    await cart.undoRemove(CODE, 2);
    assert.deepEqual((await rows(state)).map((row) => [row.name, row.undo]), [['Notebook 1', false], ['Notebook 2', false], ['Notebook 3', false]]);
});

test('something added ends the «undo» that stood when it was pressed, and not the one of a line removed meanwhile', async () => {
    const [first, second, third] = [line(1), line(2), line(3)];
    let state = open([first, second], ok(second), ok(second, third));
    await cart.removeLine(CODE, first, 0);
    await cart.addToCart(3, { code: CODE });
    assert.deepEqual((await rows(state)).map((row) => [row.name, row.undo]), [['Notebook 2', false], ['Notebook 3', false]]);

    // The add is on its way when the line is taken out: its answer comes first and knows nothing of that removal.
    state = open([first, second], ok(first, second, third), ok(second, third));
    await Promise.all([cart.addToCart(3, { code: CODE }), cart.removeLine(CODE, first, 0)]);
    assert.deepEqual((await rows(state)).map((row) => [row.name, row.undo]), [['Notebook 1', true], ['Notebook 2', false], ['Notebook 3', false]]);
});

test('an «undo» that succeeded leaves another refused row its reason', async () => {
    const [first, second] = [line(1), line(2)];
    const state = open([first, second], ok(second), no('gone', [second]), ok(), ok(second));
    await cart.removeLine(CODE, first, 0);
    await Promise.all([cart.undoRemove(CODE, 1), cart.removeLine(CODE, second, 0)]);
    await cart.undoRemove(CODE, 2);
    assert.deepEqual((await rows(state)).map((row) => [row.name, row.undo, row.note]), [['Notebook 1', true, t('cart.gone')], ['Notebook 2', false, '']]);
});

test('what was said of a failure goes with the success that follows it', async () => {
    const [first, second] = [line(1), line(2)];
    const later = {
        'the quantity changed': () => cart.setQuantity(CODE, 1, 2),
        '«undo»': () => cart.undoRemove(CODE, 1),
        'the same offer added': () => cart.addToCart(1, { code: CODE }),
        'the removal pressed again': () => cart.removeLine(CODE, first, 0),
    };
    // Each is pressed before the removal is answered, so it cannot clear beforehand what the failure will say.
    for (const [name, change] of Object.entries(later)) {
        const removed = name === 'the removal pressed again';
        const state = open([first, second], offline, removed ? ok(second) : ok(first, second));
        await Promise.all([cart.removeLine(CODE, first, 0), change()]);
        assert.deepEqual((await rows(state)).map((row) => [row.name, row.undo, row.note]), [['Notebook 1', removed, ''], ['Notebook 2', false, '']], name);
    }
});

test('a line removed before its new quantity was answered comes back with the quantity the visitor saw', async () => {
    const first = line(1);
    const three = line(1, { quantity: 3, counted: 3 });
    open([first], ok(line(1, { quantity: 2, counted: 2 })), ok(three), ok(), ok(three));
    // Two presses of «one more», then «remove»: the line at hand still says one.
    await Promise.all([cart.setQuantity(CODE, 1, 2), cart.setQuantity(CODE, 1, 3), cart.removeLine(CODE, first, 0)]);
    await cart.undoRemove(CODE, 1);
    assert.deepEqual(asked.map((one) => [one.method, one.data?.quantity]), [['put', 3], ['delete', undefined], ['put', 3]]);
});

test('the page that knows its cart and not its lines says that they are coming', async () => {
    const Show = (await vite.ssrLoadModule('/resources/js/Pages/Cart/Show.vue')).default;
    const page = (current) => renderToString(createSSRApp({ render: () => h(App, { initialComponent: Show, resolveComponent: () => Show, titleCallback: (title) => title, onHeadUpdate: () => {},
        initialPage: { component: 'Cart/Show', url: '/cart', version: null, props: { errors: {}, shown: null, missing: false, others: [], missed: 0, cart: { pieces: 0, offers: {}, read_at: ++clock, ...current } } } }) }));
    const waiting = await page({ code: 'notreadyet', lines: 1 });
    assert.ok(waiting.includes(t('cart.loading')) && !waiting.includes(t('cart.empty')), 'neither blank nor «empty»');
    const none = await page({ code: null, lines: 0 });
    assert.ok(none.includes(t('cart.empty')) && !none.includes(t('cart.loading')));
});
