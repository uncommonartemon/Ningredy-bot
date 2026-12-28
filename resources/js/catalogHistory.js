// The catalog's page and the browser's history (decision of 2026-12-24). An applied filter, sorting or search is one entry:
// Back undoes it and stays in the catalog. On a phone the open drawer of filters is an entry of its own, always the last
// one, so Back closes the drawer first and keeps what was chosen in it.

/** Below this width the filters are a drawer over the page. */
export const DRAWER = '(max-width: 900px)';

/** Words typed with shorter pauses than this are one search and one entry. */
export const TYPING_PAUSE = 3000;

// What was asked, written one way: the order of the ticks, a space more in the words, a characteristic with nothing ticked
// and a number that came as text make no other list. The server writes a set of names with nothing in it as an empty array,
// and a list with a gap as an object: what is held says which it is, not the brackets it came in.
const written = (value) => {
    if (value && typeof value === 'object') {
        const held = Object.entries(value).map(([key, item]) => [key, written(item)]).filter(([, item]) => item.length);
        if (held.every(([key, item]) => /^\d+$/.test(key) && typeof item === 'string')) return held.map(([, item]) => item).sort();
        return held.sort(([one], [other]) => (one < other ? -1 : 1));
    }
    return String(value ?? '').trim().replace(/\s+/g, ' ');
};

/** Whether two sets of filters ask for the same list, whichever portions of it are on the page. */
export const sameList = (one, other) => Boolean(one && other) && JSON.stringify(written(one)) === JSON.stringify(written(other));

const DRAWER_MARK = 'catalog:filters-open';

/** Whether an entry (the page Inertia keeps in it) was left with the drawer open. */
export const hasDrawerOpen = (page) => page?.rememberedState?.[DRAWER_MARK] === true;

/**
 * What an entry remembers of the list before must not be read for the list after it: Inertia carries it over, and the
 * infinite scroll would go on from the old list's portions. An empty value, not a missing one: for a missing one it
 * reads what the first page of the visit remembered.
 */
export const forgotten = (remembered) => Object.fromEntries(Object.keys(remembered ?? {}).map((key) => [key, null]));

/**
 * Writes where the window stands into the current entry, in Inertia's own words for it. Inertia does so only when the window
 * scrolls next: an entry just made holds no place, and the way back from a product would open the list at its top. `filters`
 * are those of the list on the page: whoever pressed Back meanwhile stands on another list's entry, which keeps its own place.
 */
export function keepPlace(filters, browser = window, top = browser.scrollY) {
    const { state } = browser.history;
    if (!sameList(state?.page?.props?.filters, filters)) return;
    try {
        browser.history.replaceState({ ...state, documentScrollPosition: { top, left: browser.scrollX } }, '');
    } catch {
        // The browser takes no more changes for now: the next scroll writes the place.
    }
}

/** The last word on the place of a list that is being left: until the next one has its entry, no late scroll writes another. */
export function leavePlace(filters, top, browser = window) {
    placeKept = false;
    keepPlace(filters, browser, top);
    placeKept = true;
}

/**
 * A page loaded again starts with nothing remembered, but the browser still stands on the drawer's entry. Called with the
 * page Inertia is about to start with, before it empties the entry: the drawer is open again, and Back closes it.
 */
export function carryDrawerOver(page, browser = window) {
    if (hasDrawerOpen(browser.history.state?.page)) page.rememberedState = { ...page.rememberedState, [DRAWER_MARK]: true };
}

/**
 * A page loaded by the browser's own Back or Forward shows what its entry holds, not what the server just answered, and so
 * goes by the entry's address. The two may be spelled apart (`512+gb` by Inertia's infinite scroll, `512%20gb` by the
 * server); the list, as it is mounted, may write the server's spelling into the entry, and Inertia then takes the entry's own
 * page for another one and adds an entry - at every Back, which so never got past it. Called before Inertia starts.
 */
export function keepAddress(page, browser = window) {
    const held = browser.history.state?.page?.url;
    if (held && browser.performance.getEntriesByType('navigation')[0]?.type === 'back_forward') page.url = held;
}

let returned = null;
let placeKept = false;

/**
 * Called once, before Inertia starts: a window calls its listeners in the order they were added, capturing or not, and the
 * drawer has to see a return first (see drawerEntry).
 *
 * After Back or Forward the browser stands on the other entry at once, and Inertia holds the page before it for some
 * milliseconds more. What Inertia puts off (the portions of the list by 250 ms, the place of the window by 100) and writes in
 * that time would put the old page, with its address, or its place into the entry just returned to. Until Inertia has taken
 * the entry over, only that entry's own page may be written; until the window stands where the entry says, no place.
 *
 * `beingPutIn()` is the promise of the page a view transition has asked for and not put in yet, or null.
 */
export function startCatalogHistory(beingPutIn = () => null, browser = window) {
    const { history, document } = browser;
    let arriving = null; // The page of the entry the browser returned to, until Inertia shows it.
    let placing = false; // Shown, but the window has not been moved to its place yet.
    let held = null; // A return that came while the page before it was still being put in.
    const guard = (name, isStale) => {
        const write = history[name].bind(history);
        history[name] = (state, ...rest) => {
            if (isStale(state)) return;
            write(state, ...rest);
        };
    };
    guard('pushState', () => {
        placeKept = false;
        return Boolean(arriving);
    });
    guard('replaceState', (state) => {
        // Whoever writes a place alone writes the entry's page back as it was.
        const onlyPlace = Boolean(state?.page) && state.page === history.state?.page;
        if (onlyPlace) return Boolean(arriving) || placing || placeKept;
        placeKept = false;
        return Boolean(arriving) && state?.page?.props !== arriving.props;
    });

    const pageOf = (event) => (event.state?.page?.props ? event.state.page : null);
    browser.addEventListener('popstate', (event) => {
        // A transition has asked for its page and not got it yet: put in after the return, it would stand under the address
        // returned to. Inertia is told of the return as soon as that page is in.
        const swap = beingPutIn();
        if (swap) {
            event.stopImmediatePropagation();
            arriving = pageOf(event);
            if (!held) swap.then(() => setTimeout(() => {
                const { state } = held;
                held = arriving = null;
                browser.dispatchEvent(new PopStateEvent('popstate', { state }));
            }));
            held = event;
            return;
        }
        // The page under the drawer is the one shown, unless another is on its way.
        if (!arriving && returned?.(event)) return;
        arriving = pageOf(event);
    });
    document.addEventListener('inertia:navigate', (event) => {
        if (!arriving || (event.detail.page.props !== arriving.props && event.detail.page.url !== arriving.url)) return;
        arriving = null;
        placing = true;
        // Inertia has asked for this frame before: it moves the window first.
        browser.requestAnimationFrame(() => { placing = false; });
    });
    // The entry could not be shown and Inertia asks the server for it, or the visitor has gone on: another page's turn.
    document.addEventListener('inertia:before', ({ detail: { visit } }) => { if (!visit.async && !visit.prefetch) arriving = null; });
}

/**
 * The drawer's own entry. `router` is Inertia's; `close()` is called when the visitor's Back has reached the entry under it.
 *
 * The entry is a copy of the one under it: the same list at the same address, which Inertia's own visits would write over
 * the old one. The browser's own move is never cancelled or replaced. When it returns to the entry under the drawer, the page
 * there is the one already shown: only the drawer closes, and Inertia, which would build the whole page again, is not told of
 * this one move; it is told of every other.
 */
export function drawerEntry(router, { filters, close, browser = window }) {
    let state = 'none'; // 'none' | 'last' - the current entry is the drawer's | 'leaving' - the way back from it is under way
    const mark = (open) => router.remember(open, DRAWER_MARK);

    const onPopstate = (event) => {
        if (state === 'none' || !sameList(event.state?.page?.props?.filters, filters())) return false;
        event.stopImmediatePropagation();
        const asked = state === 'leaving';
        state = 'none';
        keepPlace(filters(), browser);
        mark(false); // Writes the page as it is now, with every portion on it, into the entry it returned to.
        close(asked);
        return true;
    };

    return {
        listen() { returned = onPopstate; },
        stop() { if (returned === onPopstate) returned = null; },
        add() {
            if (state !== 'none') return;
            keepPlace(filters(), browser);
            try {
                browser.history.pushState(browser.history.state, '', browser.location.href);
            } catch {
                return; // The browser keeps no more entries: the drawer works, only Back does not close it.
            }
            state = 'last';
            mark(true);
        },
        /** The page came back to an entry left with the drawer open. */
        resume() { state = 'last'; },
        /** The current entry now holds another list: it is that list's, not the drawer's. */
        givenAway() { state = 'none'; },
        keep() { if (state === 'last') mark(true); },
        leave() {
            if (state !== 'last') return;
            state = 'leaving';
            browser.history.back();
        },
        isLast: () => state === 'last',
    };
}

/**
 * A list that starts again. Inertia's own reset (`reset: ['products']`) starts the count of portions again, but a card
 * that is in both lists keeps the portion it was marked with, and the address is read from those marks.
 */
export function markPortion(cards, portion) {
    for (const card of cards ?? []) {
        delete card.dataset.infiniteScrollIgnore;
        card.dataset.infiniteScrollPage = String(portion);
    }
}
