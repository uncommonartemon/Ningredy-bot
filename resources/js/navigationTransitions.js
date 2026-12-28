import { router } from '@inertiajs/vue3';
import { FRESH, rememberPhoto } from './clickedPhoto';

const canAnimate = () => typeof document.startViewTransition === 'function'
    && document.visibilityState === 'visible'
    && !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
const isCatalog = (url) => url.pathname === '/catalog';
const isHome = (url) => url.pathname === '/';
const isStorefront = (url) => url.origin === window.location.origin
    && (isHome(url) || isCatalog(url) || url.pathname.startsWith('/products/') || url.pathname.startsWith('/account')
        || url.pathname === '/cart' || url.pathname.startsWith('/cart/'));
// The request Inertia's infinite scroll sends for one more portion names how it joins the list.
const addsPortion = (options) => Boolean(options.headers?.['X-Inertia-Infinite-Scroll-Merge-Intent']);
let activeTransition;
// The page a visit's transition has not put in yet.
let swap = null;
/** The promise of that page, or null when the page shown is the one Inertia holds. */
export const pageBeingSwapped = () => swap;
/** The drawer opens: a list still being drawn over the page is shown as it is at once. */
export const endResultsTransition = () => {
    if (activeTransition && document.documentElement.dataset.pageTransition === 'results') activeTransition.skipTransition();
};
// The photo of the product the visitor clicked: it flies into the product page's gallery
// instead of fading out and back in. Only that one element carries the shared name.
let clickedPhoto;
if (typeof document !== 'undefined') {
    document.addEventListener('click', (event) => {
        // A button inside a card (the cart's) leads nowhere: its photo stays where it is.
        const element = event.target.closest?.('button') ? undefined
            : event.target.closest?.('[data-transition-scope]')?.querySelector('[data-transition-photo]');
        clickedPhoto = element ? { element, at: performance.now() } : undefined;
        rememberPhoto(element?.querySelector('img'));
    }, true);
}

function styleTransition(transition, kind) {
    // The browser draws a transition over everything on the page. Under the open drawer of filters the list changes without
    // one, whenever the drawer was opened: the moment that counts is this one, when the answer is there.
    if (kind === 'results' && document.querySelector('.filters-panel--open')) {
        transition.skipTransition();
        return;
    }
    activeTransition = transition;
    document.documentElement.dataset.pageTransition = kind;
    const photo = kind === 'forward' && clickedPhoto && performance.now() - clickedPhoto.at < FRESH ? clickedPhoto.element : undefined;
    if (photo?.isConnected) photo.style.viewTransitionName = 'product-photo';
    // From one product to another the page being left has photos of its own; two elements must not share the name.
    const left = photo ? document.querySelector('.product-gallery__frame') : null;
    if (left) left.style.viewTransitionName = 'none';
    clickedPhoto = undefined;
    const clear = () => {
        if (photo) photo.style.viewTransitionName = '';
        if (left) left.style.viewTransitionName = '';
        if (activeTransition !== transition) return;
        delete document.documentElement.dataset.pageTransition;
        activeTransition = undefined;
    };
    transition.finished.then(clear, clear);
}

export function navigationVisitOptions(href, options) {
    const from = new URL(window.location.href);
    const to = new URL(href, from);
    if ((options.method || 'get').toLowerCase() !== 'get' || options.prefetch || !isStorefront(from) || !isStorefront(to) || !canAnimate()) {
        return { viewTransition: false };
    }
    // A portion joining the catalog's list is not a change of page: the list stays where it is
    // and the new cards come in by themselves (decision of 2026-12-05).
    if (addsPortion(options)) return { viewTransition: false };
    const updatesCatalog = isCatalog(from) && isCatalog(to) && Object.keys(options.data || {}).length > 0;
    if (from.pathname === to.pathname && from.search === to.search && !updatesCatalog) return { viewTransition: false };
    // Home is the top: going there is a return; the catalog is a return only from a product.
    let kind = isHome(to) || (isCatalog(to) && !isHome(from)) ? 'back' : 'forward';
    // A change inside the catalog - filters, sorting, another category - moves the results only.
    if (isCatalog(from) && isCatalog(to)) kind = 'results';
    return { viewTransition: (transition) => {
        const put = transition.updateCallbackDone.catch(() => {}).then(() => { if (swap === put) swap = null; });
        swap = put;
        styleTransition(transition, kind);
    } };
}

// Capture before the explicit Back action; Inertia restores filters and scroll.
export function backToCatalog() {
    if (!canAnimate()) { window.history.back(); return; }
    const transition = document.startViewTransition(() => new Promise((resolve) => {
        let timeout;
        const done = () => { stop(); window.clearTimeout(timeout); resolve(); };
        const stop = router.on('navigate', done);
        timeout = window.setTimeout(done, 2500);
        window.history.back();
    }));
    styleTransition(transition, 'back');
    transition.ready.catch(() => {});
}
