import axios from 'axios';
import { computed, onBeforeUnmount, ref, watch } from 'vue';

/**
 * The search that answers while the visitor types, as a launcher does: the catalog's own search behind
 * /search/suggest, asked a moment after the last key, an earlier question dropped when a newer one goes, and a
 * highlight the arrows move through the answers and back to the field (-1). The start page lists products with it;
 * a cart's page lists offers (`{ offers: 1 }`, decision of 2026-12-17).
 * @param {Record<string, string|number>} params what the search is asked besides the words
 */
export function useSearchLauncher(params = {}) {
    const query = ref('');
    const items = ref([]);
    const total = ref(0);
    const open = ref(false);
    const busy = ref(false);
    const active = ref(-1);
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

    // The highlight runs through the answers and back to the field itself (-1).
    const move = (step) => {
        const count = items.value.length;
        if (!count) return;
        open.value = true;
        const next = active.value + step;
        active.value = next < -1 ? count - 1 : next >= count ? -1 : next;
    };
    const close = () => { open.value = false; active.value = -1; };

    onBeforeUnmount(() => { clearTimeout(timer); controller?.abort(); });

    return { query, items, total, open, busy, active, term, showList, move, close };
}
