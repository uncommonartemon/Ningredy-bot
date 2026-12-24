// How the catalog shows its products - tiles or a list - is the visitor's own choice, kept by their
// browser as their language is (decision of 2026-12-23). Kept with a page of the browser's history, as
// it was before, the choice was lost at the next category, on a reload and on every new visit.
export const VIEWS = ['grid', 'list'];
const KEY = 'catalog_view';

const browserStorage = () => (typeof window === 'undefined' ? null : window.localStorage);

/** @returns {'grid'|'list'} the way the visitor chose last; tiles for one who never chose */
export function savedView(storage = browserStorage) {
    try {
        const view = storage()?.getItem(KEY);
        return VIEWS.includes(view) ? view : VIEWS[0];
    } catch {
        return VIEWS[0]; // The browser keeps nothing for this site: every visit starts with tiles.
    }
}

/** @param {'grid'|'list'} view */
export function rememberView(view, storage = browserStorage) {
    try {
        if (VIEWS.includes(view)) storage()?.setItem(KEY, view);
    } catch { /* Nothing to keep it in: the choice lasts as long as the page. */ }
}
