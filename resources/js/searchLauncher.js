import axios from 'axios';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { showRow } from './keepInSight.js';

/**
 * The search that answers while the visitor types, as a launcher does: the catalog's own search behind
 * /search/suggest, asked a moment after the last key, an earlier question dropped when a newer one goes, and a
 * highlight the arrows move through the answers and back to the field (-1). The start page lists products with it;
 * a cart's page lists offers (`{ offers: 1 }`, decision of 2026-12-17).
 * The component gives its field and its list the refs `field` and `list`: the focus stays in the field while the arrows
 * move the highlight, so no browser scrolls the list after it, and Enter would act on a row nobody sees.
 * @param {Record<string, string|number>} params what the search is asked besides the words
 */
export function useSearchLauncher(params = {}) {
    const query = ref('');
    const items = ref([]);
    const total = ref(0);
    const open = ref(false);
    const busy = ref(false);
    const active = ref(-1);
    const field = ref(null);
    const list = ref(null);
    let timer;
    let controller;

    const term = computed(() => query.value.trim());
    const showList = computed(() => open.value && term.value.length >= 2);

    const fetchSuggestions = async () => {
        controller?.abort();
        if (term.value.length < 2) { items.value = []; total.value = 0; busy.value = false; return; }
        controller = new AbortController();
        busy.value = true;
        try {
            const { data } = await axios.get('/search/suggest', { params: { q: term.value, ...params }, signal: controller.signal });
            items.value = data.items;
            total.value = data.total;
            active.value = -1;
            if (list.value) list.value.scrollTop = 0; // New answers are read from the first.
        } catch (error) {
            if (axios.isCancel(error)) return;
            items.value = [];
            total.value = 0;
        }
        busy.value = false;
    };

    watch(query, () => {
        open.value = true;
        clearTimeout(timer);
        timer = setTimeout(fetchSuggestions, 180);
    });

    // A list that hangs lower than the window reaches ends with the window, or its last rows could not be scrolled to. Where
    // it hangs changes with the window, with the page scrolled under it and with what comes to stand above it, so the room
    // is measured at each of these while the list is shown; a value kept from before would leave it cut with room below.
    const fit = () => list.value?.style.setProperty('--room', `${window.innerHeight - list.value.getBoundingClientRect().top - 12}px`);
    const showActive = () => {
        const row = list.value?.querySelector('[aria-selected="true"]');
        if (row) showRow(list.value, row);
    };
    const refit = () => { fit(); showActive(); };
    let page;
    const unwatch = () => {
        page?.disconnect();
        window.removeEventListener('scroll', fit);
        window.removeEventListener('resize', refit);
    };
    watch(showList, (shown) => {
        unwatch();
        if (!shown || !list.value) return;
        page = new ResizeObserver(fit); // It tells at once as well, before the list is drawn.
        page.observe(document.body);
        window.addEventListener('scroll', fit, { passive: true });
        window.addEventListener('resize', refit);
    }, { flush: 'post' });

    // The highlight runs through the answers and back to the field itself (-1).
    const move = async (step) => {
        const count = items.value.length;
        if (!count) return;
        open.value = true;
        const next = active.value + step;
        active.value = next < -1 ? count - 1 : next >= count ? -1 : next;
        await nextTick();
        refit();
    };
    // Only the pointer's own movement highlights a row: one the arrows bring under a resting pointer stays as it is.
    const point = (event, index) => { if (event.movementX || event.movementY) active.value = index; };
    const close = () => { open.value = false; active.value = -1; };
    // Escape closes the list from an answer as well as from the field, and the visitor is back at their words.
    const escape = () => {
        if (!showList.value) return;
        field.value?.focus(); // The focus opens the list, so it is closed after that.
        close();
    };

    onBeforeUnmount(() => { unwatch(); clearTimeout(timer); controller?.abort(); });

    return { query, items, total, open, busy, active, term, showList, field, list, move, point, close, escape };
}
