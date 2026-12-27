import { router } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, nextTick, reactive, ref } from 'vue';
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
 * how many more there are, the totals and the address. A line the cart counts has a price (decision of 2026-12-19). The
 * words come from the visitor's language; the lines from the server, as the page shows them.
 * @param {{url: string, lines: object[], totals: {currency: string, sum: number}[]}} sheet
 * @param {{greeting: string, pieces: string, total: string, name: Function, condition: Function, price: Function, andMore: Function}} words
 * @returns {string}
 */
export function cartMessage(sheet, words) {
    const counted = sheet.lines.filter((line) => line.counted > 0);
    const lines = counted.slice(0, MESSAGE_LINES).map((line) => {
        const what = [words.name(line), words.condition(line)].filter(Boolean).join(', ');

        return `— ${what}: ${line.counted} ${words.pieces} × ${words.price(line.price, line.currency)}`;
    });
    const rest = counted.length - lines.length;
    const totals = sheet.totals.map((total) => words.price(total.sum, total.currency)).join(' + ');

    return [
        words.greeting,
        ...lines,
        rest > 0 ? words.andMore(rest) : null,
        totals ? `${words.total}: ${totals}` : null,
        sheet.url,
    ].filter(Boolean).join('\n');
}

/**
 * What a cart's page stands for. The page's own props say which cart was opened, but a page brought back by «Back», or
 * left open beside another tab, carries them as they were then; which cart the browser fills is read from the state at
 * hand. `/cart` without a cart means the browser's current one as soon as there is one, as the server answers there;
 * the page of a cart that is gone keeps saying so. A current cart without lines is no rival of the one opened, as the
 * server has it when an address is opened; one whose lines are all sold out counts no pieces and is one still.
 * @param {{shown?: object|null, missing?: boolean, current?: {code?: string|null, lines?: number}|null, sheets?: Object<string, object>}} page
 * @returns {{sheet: object|null, leadsTo: string|null, other: boolean}} the cart to show; the code of the cart whose
 *     address this page should stand at; whether the shop's buttons fill another cart, with goods, than the one opened
 */
/**
 * Where the page's own search adds: into the cart shown, else into the one the page is on its way to. Only the page of a
 * cart that is gone, with neither, starts a new one - once: the second thing added while the page is still moving, or
 * after the move failed, goes into the cart the first one made.
 */
export function searchTarget({ shown = null, goingTo = null, missing = false }) {
    const code = shown ?? goingTo ?? null;

    return { code, start: Boolean(missing) && !code };
}

export function cartPage({ shown = null, missing = false, current = null, sheets = {} }) {
    const mine = current?.code ?? null;
    const leadsTo = shown || missing ? null : mine;
    const code = shown?.code ?? leadsTo;

    return { sheet: code ? sheets[code] ?? shown : null, leadsTo, other: Boolean(shown && mine && mine !== shown.code && current.lines !== 0) };
}

/**
 * The way of a page without a cart to the address of the cart it stands for. While it lasts, and when it fails, the page
 * says so: `state` is `still`, `moving` or `failed`, `code` is the cart it goes to, and going there again is a new try.
 * @param {(url: string, options: object) => void} visit
 * @param {(listener: () => void) => () => void} nextFinish  calls back when a later visit has ended
 */
export function cartMove(visit = (url, options) => router.visit(url, options), nextFinish = (listener) => router.on('finish', listener)) {
    const state = ref('still');
    const code = ref(null);
    let latest = null;
    let stop = null;
    const forget = () => { stop?.(); stop = null; };

    return {
        state,
        code,
        go(to) {
            if (to && to === code.value && state.value === 'moving' && !stop) return;
            forget();
            const own = latest = {};
            code.value = to ?? null;
            state.value = to ? 'moving' : 'still';
            if (!to) return;
            const failed = () => { if (own === latest) state.value = 'failed'; };
            visit(`/cart/${to}`, {
                replace: true, preserveState: true, preserveScroll: true,
                onSuccess: () => { if (own === latest) state.value = 'still'; },
                // The page says it itself, with a way to try again: no error page over it.
                onHttpException: () => { failed(); return false; },
                onNetworkError: () => { failed(); return false; },
                onFinish: (ended) => {
                    if (own !== latest || state.value !== 'moving') return;
                    // The visitor went elsewhere meanwhile, which is no failure - unless that visit leaves them here.
                    if (ended?.cancelled || ended?.interrupted) stop = nextFinish(() => { forget(); failed(); });
                    else failed();
                },
            });
        },
        leave() { latest = null; forget(); },
    };
}

/**
 * How many pieces of each offer a cart counts, as its lines and its total do: of a line asking for more than is left,
 * what is left.
 * @param {{lines: object[]}|null|undefined} sheet
 * @returns {Object<number, number>}
 */
export const piecesIn = (sheet) => Object.fromEntries((sheet?.lines ?? []).map((line) => [line.variant_id, line.counted]));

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

/** «Removed · undo» lasts until the next change of that cart, and what was said in such a row goes with it. */
function changed(code) {
    for (const variantId of Object.keys(state.removed[code] ?? {})) delete state.notes[`${code}:${variantId}`];
    if (code) delete state.removed[code];
}

/** One removed row answered: it goes, unless its line was removed anew since; the rows of other lines keep their «undo». */
function answered(code, slot) {
    const { [slot.line.variant_id]: own, ...others } = state.removed[code] ?? {};
    if (own !== slot) return;
    if (Object.keys(others).length) state.removed[code] = others;
    else delete state.removed[code];
}

/** A removed row ended by a later change of its cart: it goes with what was said in it, unless its line was removed anew since. */
function ended(code, slot) {
    if (state.removed[code]?.[slot.line.variant_id] !== slot) return;
    delete state.notes[`${code}:${slot.line.variant_id}`];
    answered(code, slot);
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
    // «Removed · undo» ends with this change. The rows that stand now, that is: a line taken out while the answer is on
    // its way was removed after this change and keeps its own.
    const into = start ? null : code ?? state.current?.code ?? null;
    const stood = Object.values(state.removed[into] ?? {});

    return queue(async () => {
        try {
            const answer = await ask('post', code ? `/cart/${code}/items` : '/cart/items', { variant_id: variantId, quantity, start });
            if (answer.cart?.code === into) stood.forEach((slot) => ended(into, slot));
            keep(answer);
            // What was said before of this button, or of the line it raised, is over.
            delete state.notes[key];
            delete state.notes[`${answer.cart?.code}:${variantId}`];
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
                // A failure of an earlier change may have come while this one waited.
                delete state.notes[key];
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

/**
 * A line taken out; «removed · undo» stands in its place until the next change, and gives back the quantity the visitor
 * saw: one still on its way to the shop is newer than the line's own.
 */
export function removeLine(code, line, index) {
    const key = `${code}:${line.variant_id}`;
    changed(code);
    delete state.notes[key];
    const quantity = state.pending[key] ?? line.quantity;
    state.removed[code] = { [line.variant_id]: { line: { ...JSON.parse(JSON.stringify(line)), quantity }, index } };
    const slot = state.removed[code][line.variant_id];

    return queue(async () => {
        try {
            keep(await ask('delete', `/cart/${code}/items/${line.variant_id}`));
            delete state.notes[key];

            return { ok: true };
        } catch (error) {
            const result = refused(error);
            // The line is still there: it says so itself.
            answered(code, slot);
            state.notes[key] = result;

            return result;
        }
    });
}

/**
 * The removed line back where it stood, with its quantity - or with what is left of it, and then the line says so. While
 * it is refused, the removed row stays with the reason in it and «undo» can be pressed again: a line never goes
 * without a word.
 */
export function undoRemove(code, variantId) {
    const slot = state.removed[code]?.[variantId];
    // Pressed twice, it is asked for once.
    if (!slot || slot.asked) return Promise.resolve({ ok: false, reason: 'failed' });
    slot.asked = true;
    const key = `${code}:${variantId}`;
    const page = state.removed;
    delete state.notes[key];

    return queue(async () => {
        try {
            const answer = await ask('put', `/cart/${code}/items/${variantId}`, { quantity: slot.line.quantity, added_at: slot.line.added_at });
            answered(code, slot);
            keep(answer);
            // A removal that failed before this may have left its word.
            delete state.notes[key];
            const back = answer.cart?.lines.find((line) => line.variant_id === Number(variantId));
            if (back && back.quantity < slot.line.quantity) state.notes[key] = { ok: false, reason: 'stock', left: back.quantity, limit: null };

            return { ok: true };
        } catch (error) {
            const result = refused(error);
            // Another change may have cleared the row while this one waited; a page left took it for good.
            if (state.removed === page) {
                state.removed[code] = { ...state.removed[code], [variantId]: { ...slot, asked: false } };
                state.notes[key] = result;
            }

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
