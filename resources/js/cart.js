import { router } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, nextTick, reactive } from 'vue';
import { useI18n } from './i18n.js';

// The cart with an address of its own (decision of 2026-12-17), as every part of the storefront reads it: the header's
// number and panel, the shop's buttons, the cart's page. The server decides everything - which carts the browser has,
// what a line counts, today's prices - and every change answers with the whole cart. This module keeps the newest
// answer it has seen, tells the other tabs of this browser, and sends the changes one after another.

/** How many lines the message to the shop names; the rest are counted. */
export const MESSAGE_LINES = 8;

/**
 * Whether a state the server read is newer than the one at hand. Each carries the moment the server read it (`read_at`,
 * its clock in microseconds): a page brought back by «Back», or prefetched before a change, carries an older one and
 * must not undo what the visitor did since. A state nobody has read yet (`read_at` 0) is never newer.
 * @param {{read_at?: number}|null|undefined} incoming
 * @param {{read_at?: number}|null|undefined} known
 * @returns {boolean}
 */
export function newer(incoming, known) {
    if (!incoming || !Number(incoming.read_at)) return false;

    return !known || Number(incoming.read_at) > Number(known.read_at || 0);
}

/**
 * One change after another: each waits for the one before it, so that two quick presses in a browser without a cart
 * make one cart, the second press finding the cart the first one made. A change that failed does not stop the next.
 * @returns {(change: () => Promise<any>) => Promise<any>}
 */
export function serial() {
    let last = Promise.resolve();

    return (change) => {
        const next = last.then(change, change);
        last = next.catch(() => {});

        return next;
    };
}

/**
 * The message a cart goes to the shop with: the greeting, the first lines it counts - name, condition, pieces, price -
 * how many more there are, the totals, the pieces without a price, and the address. The words come from the visitor's
 * language; the lines from the server, as the page shows them.
 * @param {{url: string, lines: object[], totals: {currency: string, sum: number}[], unpriced: number}} sheet
 * @param {{greeting: string, pieces: string, total: string, name: Function, condition: Function, price: Function, andMore: Function, unpriced: Function}} words
 * @returns {string}
 */
export function cartMessage(sheet, words) {
    const counted = sheet.lines.filter((line) => line.counted > 0);
    const lines = counted.slice(0, MESSAGE_LINES).map((line) => {
        const what = [words.name(line), words.condition(line)].filter(Boolean).join(', ');
        const price = line.price === null || line.price === undefined ? '' : ` × ${words.price(line.price, line.currency)}`;

        return `— ${what}: ${line.counted} ${words.pieces}${price}`;
    });
    const rest = counted.length - lines.length;
    const totals = sheet.totals.map((total) => words.price(total.sum, total.currency)).join(' + ');

    return [
        words.greeting,
        ...lines,
        rest > 0 ? words.andMore(rest) : null,
        totals ? `${words.total}: ${totals}` : null,
        sheet.unpriced > 0 ? words.unpriced(sheet.unpriced) : null,
        sheet.url,
    ].filter(Boolean).join('\n');
}

const state = reactive({
    // The browser's current cart as the header reads it: code, pieces, offers, read_at.
    current: null,
    // Carts in full, by code, as the panel and the pages read them.
    sheets: {},
    panel: false,
    // How many times the shop's buttons added something: the header comes back into view.
    added: 0,
    // What a screen reader hears after a change.
    said: '',
    // Lines removed and not given back yet, by cart: «removed · undo» stays in their place until the next change.
    removed: {},
    // Quantities asked for and not answered yet, by `code:variant`: the page shows them at once.
    pending: {},
    // What the server said about a line or a button, by `code:variant` or `add:variant`.
    notes: {},
});

const queue = serial();
let channel = null;
let started = false;
let lastRefresh = 0;

/** Keeps what is newer than what is known, and tells the other tabs of this browser. */
function keep(answer, tell = true) {
    const fresh = {};
    if (answer?.current && newer(answer.current, state.current)) {
        state.current = answer.current;
        fresh.current = answer.current;
    }
    const sheet = answer?.cart;
    if (sheet?.code && newer(sheet, state.sheets[sheet.code])) {
        state.sheets[sheet.code] = sheet;
        fresh.cart = sheet;
    }
    if (tell && channel && (fresh.current || fresh.cart)) {
        try { channel.postMessage(JSON.parse(JSON.stringify(fresh))); } catch { /* another tab simply reads it when it is shown */ }
    }
}

const ask = (method, url, data, params) => axios({ method, url, data, params, headers: { Accept: 'application/json' } }).then((response) => response.data);

/** A refusal or a failure: the answer still says how the cart stands, and the reason is a word of the dictionary. */
function refused(error) {
    const answer = error?.response?.data;
    if (answer && typeof answer === 'object') keep(answer);
    const reason = ['gone', 'stock', 'full', 'quantity', 'missing'].includes(answer?.reason) ? answer.reason : 'failed';

    return { ok: false, reason, left: answer?.left ?? null, limit: answer?.limit ?? null };
}

function say(text) {
    state.said = '';
    nextTick(() => { state.said = text; });
}

/** «Removed · undo» lasts until the next change of that cart. */
function changed(code) {
    if (code && state.removed[code]) delete state.removed[code];
}

/**
 * Reads the browser's current cart, and the cart named when a page shows one. A tab shown again reads them too: the
 * same address may have been changed in another browser meanwhile.
 */
export function refreshCart(code = null) {
    lastRefresh = Date.now();

    return ask('get', '/cart/state', undefined, code ? { code } : undefined)
        .then((answer) => { keep(answer); return answer; })
        .catch((error) => { refused(error); return null; });
}

/** What every Inertia page shares about the cart; a page that could not read it asks for it itself. */
export function takePageCart(cart) {
    if (cart?.unread) refreshCart();
    else keep({ current: cart }, true);
}

/** Started once, when the storefront starts in a tab. */
export function startCart(initialPage) {
    if (started || typeof window === 'undefined') return;
    started = true;
    if (typeof window.BroadcastChannel === 'function') {
        channel = new window.BroadcastChannel('cart');
        channel.onmessage = (event) => keep(event.data, false);
    }
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState !== 'visible' || Date.now() - lastRefresh < 2000) return;
        const shown = Object.keys(state.sheets).find((code) => document.location.pathname === `/cart/${code}`);
        if (state.current?.code || shown) refreshCart(shown ?? null);
    });
    router.on('navigate', (event) => {
        // A page left takes its «undo» with it.
        state.removed = {};
        state.notes = {};
        takePageCart(event.detail.page?.props?.cart);
    });
    // A visit that ends on the address it started from («use this one») brings the page anew without `navigate`.
    router.on('success', (event) => {
        const cart = event.detail.page?.props?.cart;
        if (cart && !cart.unread) keep({ current: cart });
    });
    takePageCart(initialPage?.props?.cart);
}

/**
 * Pieces of an offer into a cart: the one named (a cart's own page), else the browser's current one, made by the first
 * item; `start` makes a new current cart (the page of a cart that is gone). Refused with the reason.
 */
export function addToCart(variantId, { code = null, quantity = 1, start = false } = {}) {
    const key = `add:${variantId}`;
    delete state.notes[key];

    return queue(async () => {
        try {
            const answer = await ask('post', code ? `/cart/${code}/items` : '/cart/items', { variant_id: variantId, quantity, start });
            changed(answer.cart?.code);
            keep(answer);
            if (!code) state.added += 1;
            const { t } = useI18n();
            say(`${t('cart.inCart')} · ${answer.current?.pieces ?? 0} ${t('cart.pieces')}`);

            return { ok: true, cart: answer.cart };
        } catch (error) {
            const result = refused(error);
            state.notes[key] = result;

            return result;
        }
    });
}

const sending = new Set();

/**
 * A line's quantity as the page's controls set it. The number shows at once; the newest wish goes when the one on its
 * way is answered, so a run of presses costs as few requests as it can.
 */
export function setQuantity(code, variantId, quantity) {
    const key = `${code}:${variantId}`;
    state.pending[key] = quantity;
    delete state.notes[key];
    changed(code);
    if (sending.has(key)) return Promise.resolve({ ok: true });
    sending.add(key);

    return queue(async () => {
        let result = { ok: true };
        for (;;) {
            const wanted = state.pending[key];
            try {
                keep(await ask('put', `/cart/${code}/items/${variantId}`, { quantity: wanted }));
            } catch (error) {
                result = refused(error);
                state.notes[key] = result;
            }
            if (!result.ok || state.pending[key] === wanted) break;
        }
        delete state.pending[key];
        sending.delete(key);

        return result;
    });
}

/** A line taken out; «removed · undo» stands in its place until the next change. */
export function removeLine(code, line, index) {
    changed(code);
    state.removed[code] = { [line.variant_id]: { line: JSON.parse(JSON.stringify(line)), index } };

    return queue(async () => {
        try {
            keep(await ask('delete', `/cart/${code}/items/${line.variant_id}`));

            return { ok: true };
        } catch (error) {
            changed(code);

            return refused(error);
        }
    });
}

/** The removed line back where it stood, with its quantity. */
export function undoRemove(code, variantId) {
    const slot = state.removed[code]?.[variantId];
    if (!slot) return Promise.resolve({ ok: false, reason: 'failed' });
    changed(code);

    return queue(async () => {
        try {
            keep(await ask('put', `/cart/${code}/items/${variantId}`, { quantity: slot.line.quantity, added_at: slot.line.added_at }));

            return { ok: true };
        } catch (error) {
            const result = refused(error);
            state.notes[`${code}:${variantId}`] = result;

            return result;
        }
    });
}

export function openCartPanel() {
    state.panel = true;
    refreshCart();
}

export function closeCartPanel() {
    state.panel = false;
}

/** «Use this one», «add everything to mine» and «new cart» change which cart the browser fills: the server answers with a page. */
export const useThisCart = (code) => router.post(`/cart/${code}/use`, {}, { preserveScroll: false });
export const takeAllIntoMine = (code) => router.post(`/cart/${code}/take`, {}, { preserveScroll: false });
export const startFreshCart = () => router.post('/cart/fresh');

export function useCart() {
    return {
        state,
        current: computed(() => state.current),
        pieces: computed(() => Number(state.current?.pieces ?? 0)),
        // How many pieces of an offer the current cart counts.
        inCart: (variantId) => Number(state.current?.offers?.[variantId] ?? 0),
        sheetOf: (code) => (code ? state.sheets[code] ?? null : null),
        keep,
    };
}

/** The cart's address into the clipboard; where the browser has no clipboard for the page, the old way. */
export async function copyText(text) {
    try {
        await navigator.clipboard.writeText(text);

        return true;
    } catch {
        const field = document.createElement('textarea');
        field.value = text;
        field.setAttribute('readonly', '');
        field.style.cssText = 'position:fixed;top:0;left:0;opacity:0';
        document.body.append(field);
        field.select();
        const done = document.execCommand('copy');
        field.remove();

        return done;
    }
}
