<script setup>
import { Head, InfiniteScroll, Link, router, usePage } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import CatalogBar from '../../Components/CatalogBar.vue';
import CatalogFilters from '../../Components/CatalogFilters.vue';
import CatalogToolbar from '../../Components/CatalogToolbar.vue';
import CategoryTiles from '../../Components/CategoryTiles.vue';
import ListNotice from '../../Components/ListNotice.vue';
import ProductCard from '../../Components/ProductCard.vue';
import StoreFooter from '../../Components/StoreFooter.vue';
import StoreMasthead from '../../Components/StoreMasthead.vue';
import { factPlaces, nameLengths } from '../../cardFacts';
import { DRAWER, TYPING_PAUSE, drawerEntry, forgotten, hasDrawerOpen, keepPlace, leavePlace, markPortion, sameList } from '../../catalogHistory';
import { pageHeading, stepBack } from '../../catalogTop';
import { rememberView, savedView } from '../../catalogView';
import { useI18n } from '../../i18n';
import { endResultsTransition } from '../../navigationTransitions';
import { usePrice } from '../../price';

const props = defineProps({ products: { type: Object, required: true }, filters: { type: Object, required: true }, facets: { type: Object, required: true } });
const { t, locale, attributeLabel, categoryName, localeTag, facetLabel, facetOptionLabel, shownOf, productCount } = useI18n();
const { formatPrice } = usePrice();
const COLUMNS = ['brands', 'types', 'countries', 'colors', 'stock', 'condition'];
const NAMED_VALUES = ['types', 'stock', 'condition'];
const defaults = () => ({ search: '', category: '', brands: [], types: [], countries: [], colors: [], stock: [], condition: [], attributes: {}, min_price: null, max_price: null, sort: 'newest' });
const normalizedFilters = () => {
    const state = defaults();
    for (const key of Object.keys(state)) {
        const value = props.filters[key];
        if (value === undefined || value === null) continue;
        // The shape is the page's own, whatever the server wrote: nothing chosen by name comes as an empty array, and a list
        // with a gap in its numbers as an object. A name put on an array is lost to whoever counts or copies it.
        if (key === 'attributes') state[key] = Object.fromEntries(Object.entries(value).map(([name, values]) => [name, Object.values(values)]));
        else state[key] = Array.isArray(state[key]) ? Object.values(value) : value;
    }
    // Preserve selections even when their facet disappears from the returned options.
    for (const facet of props.facets.attributes) state.attributes[facet.key] ??= [];
    return state;
};
// Every filter of the page with nothing ticked in it.
const noAttributes = () => Object.fromEntries(props.facets.attributes.map((facet) => [facet.key, []]));
const form = reactive(normalizedFilters());
// Tiles or a list: the visitor's choice (resources/js/catalogView.js). The same cards take the other shape behind a short
// fade. Made anew for each shape, the list was gone for a moment and the page jumped to its top (decision of 2026-12-23).
const chosenView = ref(savedView());
const view = ref(chosenView.value);
const switching = ref(false);
let switched;
const changeView = (next) => {
    if (next === chosenView.value) return;
    chosenView.value = next;
    rememberView(next);
    clearTimeout(switched);
    switching.value = true;
    switched = setTimeout(async () => {
        view.value = chosenView.value;
        await nextTick();
        switching.value = false;
    }, window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 130);
};
// The list comes in portions of the shop's size (decision of 2026-12-05, in place of numbered
// pages): the first with the page, the next two by themselves as the visitor nears the end of
// the list, the rest by a button - so the foot of the page can always be reached. Inertia's
// infinite scroll does the joining, remembers what is loaded for the way back from a product
// and keeps the portion being read in the address.
const AUTO_PORTIONS = 2;
// How far before the end of the list the next portion is asked for, in pixels.
const AHEAD = 600;
const scroller = ref(null);
const grid = ref(null);
// Inertia writes down which card came with which portion a quarter of a second after the list changed, into the entry that is
// current then. Whoever went Back meanwhile stands on another catalog's list, or on a page that has none.
const cards = () => grid.value?.$el ?? document.querySelector('.products-grid') ?? document.createElement('div');
// The visitor left the list for the foot of the page: nothing more joins it by itself.
const settled = ref(false);
// A portion is being put before the ones on the page. Inertia keeps the window on the card that
// was being read; cards gliding to their new places at the same time would fight that.
const joiningEarlier = ref(false);
const showEarlier = () => {
    if (joiningEarlier.value) return;
    joiningEarlier.value = true;
    scroller.value?.fetchPrevious({ ...portionFailing(showEarlier), onFinish: () => nextTick(() => { joiningEarlier.value = false; }) });
};
// The request for one more portion that is under way: a list that starts again does not wait for it.
let portion = null;
// What the page says when an answer did not come or was no list: the name of the words, and how to ask for the same again.
const failure = ref(null);
// A choice that failed is still not applied when a portion comes or fails: its notice stays until it is asked again.
// False: Inertia neither opens the server's error page over this one nor leaves an error nobody caught.
const portionFailing = (again) => {
    const failed = () => {
        if (!loading.value && (!failure.value || failure.value.ofPortion)) failure.value = { message: 'listNotUpdated', again, ofPortion: true };
        return false;
    };
    return { onHttpException: failed, onNetworkError: failed, onSuccess: () => { if (failure.value?.ofPortion) failure.value = null; } };
};
const portionVisit = { onCancelToken: (token) => { portion = token; }, ...portionFailing(() => scroller.value?.fetchNext()) };
const mobileFiltersOpen = ref(false);
const filtersPanel = ref(null);
const loading = ref(false);
const searchPending = ref(false);
const facetsBusy = computed(() => loading.value || searchPending.value);
let searchTimer;
let syncing = false;
let requestId = 0;
// The request whose answer is on the page. While a newer one is under way the page shows what was chosen, not the answer.
let answered = 0;
// The current entry of the history was made by words still being typed: the next ones take its place.
let typedEntry = false;
let lastTyped = 0;
// The filters of the current entry and of the one under it, as far as this page made them. Two entries side by side never
// hold the same list: a press of Back would change nothing.
let entryList = props.filters;
let listUnder = null;
// Another list takes the place of this one: the window stays where it is. Left to itself, the browser would follow a card
// that is in both lists, however far down the new one it stands.
let replacing = false;
let replaced;
const followCards = () => {
    window.removeEventListener('scroll', followCards);
    replacing = false;
    document.documentElement.style.overflowAnchor = '';
};
const startReplacing = () => {
    clearTimeout(replaced);
    window.removeEventListener('scroll', followCards);
    replacing = true;
    document.documentElement.style.overflowAnchor = 'none';
};
// The cards of the old list are gone only when they have faded, however long a busy machine takes to it. Even then the
// browser still holds the card it chose in the old list and would go after it: it chooses anew when the visitor scrolls.
const endReplacing = () => {
    clearTimeout(replaced);
    replaced = setTimeout(() => {
        if (grid.value?.$el.querySelector('.catalog-cards-leave-active')) endReplacing();
        else window.addEventListener('scroll', followCards);
    }, 300);
};
const results = ref(null);
// How far the page above the list has moved the window since this list came. The chips change at the press, before the answer,
// and the browser holds the cards where they were: the list as it will be shown on the way back stands that much elsewhere.
let shift = 0;
let before = null;
let measuring;
const readPlace = () => ({ window: window.scrollY, list: results.value.getBoundingClientRect().top + window.scrollY });
const measureShift = () => {
    cancelAnimationFrame(measuring);
    const from = before;
    before = null;
    if (!from || replacing || !results.value) return;
    const now = readPlace();
    const [moved, grown] = [now.window - from.window, now.list - from.list];
    // Not every browser holds the cards, nor does it when what changed was in sight.
    if (Math.abs(moved - grown) < Math.abs(moved)) shift += grown;
};
const followShift = () => {
    if (replacing || !results.value) return;
    before ??= readPlace();
    cancelAnimationFrame(measuring);
    // The browser moves the window as it draws the next frame.
    measuring = requestAnimationFrame(() => { measuring = requestAnimationFrame(measureShift); });
};
// The category is the page: its path from the catalog is the breadcrumbs, its name the heading. A list that answers a
// search says so in the heading instead (decision of 2026-12-23): the words are the ones the shown list was asked, not
// the ones being typed.
const trail = computed(() => props.facets.trail || []);
const current = computed(() => trail.value.at(-1) || null);
const words = computed(() => String(props.filters.search || '').trim());
const pageName = computed(() => categoryName(current.value) || t('catalog'));
const heading = computed(() => pageHeading(words.value, t('searchLabel'), pageName.value));
const back = computed(() => {
    const step = stepBack(trail.value, words.value);
    return { href: step.href, name: { home: t('home.link'), catalog: t('catalog') }[step.to] || categoryName(step.category) };
});
const title = ref(null);
// The cross leaves with the words it cleared: whoever pressed it from the keyboard goes on from the heading.
const toHeading = () => title.value?.focus({ preventScroll: true });
const clearSearch = () => {
    form.search = '';
    toHeading();
};
const facts = computed(() => factPlaces(props.products.data));
const factNames = computed(() => nameLengths(props.products.data, facts.value, attributeLabel));
const categoryHref = (step) => `/catalog?${new URLSearchParams({ category: step.slug })}`;
const hasValue = (value) => value !== '' && value !== null && value !== undefined;
const money = (value) => (props.facets.price.currency ? formatPrice(value, props.facets.price.currency) : new Intl.NumberFormat(localeTag.value).format(value));
const priceText = () => {
    if (hasValue(form.min_price) && hasValue(form.max_price)) return `${money(form.min_price)} – ${money(form.max_price)}`;
    return hasValue(form.min_price) ? `${t('from')} ${money(form.min_price)}` : `${t('to')} ${money(form.max_price)}`;
};
// What is chosen, one group per filter in the order of the panel: "Brand: Lenovo × ASUS ×".
const chipGroups = computed(() => {
    const groups = [];
    if (form.search) groups.push({ key: 'search', label: t('searchLabel'), chips: [{ key: 'search', value: form.search, label: form.search }] });
    if (hasValue(form.min_price) || hasValue(form.max_price)) groups.push({ key: 'price', label: t('price'), chips: [{ key: 'price', value: 'price', label: priceText() }] });
    const column = (key) => {
        if (!form[key]?.length) return;
        const facet = props.facets.columns.find((item) => item.key === key);
        groups.push({ key, label: t(`facets.${key}`, facet?.label || key), chips: form[key].map((value) => {
            const option = facet?.options.find((item) => item.value === value);
            const label = option ? facetOptionLabel(option) : value;
            return { key, value, label: NAMED_VALUES.includes(key) ? t(`${key}.${value}`, label) : label };
        }) });
    };
    const columnOrder = [...props.facets.columns.map((facet) => facet.key), ...COLUMNS].filter((key, index, keys) => keys.indexOf(key) === index);
    const leading = new Set(props.facets.columns.filter((facet) => facet.leading).map((facet) => facet.key));
    columnOrder.filter((key) => leading.has(key)).forEach(column);
    const attributeOrder = [...props.facets.attributes.map((facet) => facet.key), ...Object.keys(form.attributes)].filter((key, index, keys) => keys.indexOf(key) === index);
    for (const key of attributeOrder) {
        const values = form.attributes[key] || [];
        if (!values.length) continue;
        const facet = props.facets.attributes.find((item) => item.key === key);
        groups.push({ key: `attribute-${key}`, label: facet ? facetLabel(facet) : t(`attributes.${key}`, key), chips: values.map((value) => {
            const option = facet?.options.find((item) => item.value === value);
            return { key: 'attributes', attribute: key, value, label: option ? facetOptionLabel(option) : value };
        }) });
    }
    columnOrder.filter((key) => !leading.has(key)).forEach(column);
    return groups;
});
// The heading says the words already: alone they give no chip.
const hasChips = computed(() => chipGroups.value.some((group) => group.key !== 'search'));
watch([chipGroups, failure], followShift);
const activeCount = computed(() => chipGroups.value.filter((group) => group.key !== 'search').reduce((total, group) => total + group.chips.length, 0));
// The sorting nobody chose is not said: the whole catalog has one address, the one the links to it have.
const query = () => Object.fromEntries(Object.entries(form).flatMap(([key, value]) => {
    if (key === 'sort' && value === defaults().sort) return [];
    if (key === 'attributes') {
        const attributes = Object.fromEntries(Object.entries(value).filter(([, values]) => values.length));
        return Object.keys(attributes).length ? [[key, attributes]] : [];
    }
    if (Array.isArray(value)) return value.length ? [[key, [...value]]] : [];
    return hasValue(value) ? [[key, value]] : [];
}));
const page = usePage();
// The controls say what the list on the page says; only words still being typed stay.
const followList = () => {
    syncing = true;
    const pendingSearch = searchPending.value ? form.search : null;
    if (pendingSearch === null) clearTimeout(searchTimer);
    Object.assign(form, normalizedFilters());
    if (pendingSearch !== null) form.search = pendingSearch;
    syncing = false;
};
const load = ({ typed = false } = {}) => {
    clearTimeout(searchTimer);
    searchPending.value = false;
    failure.value = null;
    const currentRequest = ++requestId;
    loading.value = true;
    settled.value = false;
    // The search stands in the header of every page, so its words are asked of the whole shop (decision of 2026-12-23): a
    // category, and what was ticked inside it, stay on the page left behind, and the way back opens that page again.
    const leaving = typed && form.category !== '' && form.search.trim() !== '';
    if (leaving) {
        syncing = true;
        Object.assign(form, defaults(), { search: form.search, sort: form.sort, attributes: noAttributes() });
        syncing = false;
    }
    const asked = JSON.stringify(form);
    const failed = () => {
        if (requestId !== currentRequest) return false;
        failure.value = { message: 'listNotUpdated', again: () => {
            syncing = true;
            Object.assign(form, JSON.parse(asked));
            syncing = false;
            load({ typed });
        } };
        followList();
        return false;
    };
    const unchanged = sameList(form, entryList);
    // Words that go on from the ones just typed take their place. Emptying the field is a choice of its own, however soon.
    const goesOn = typed && typedEntry && !leaving && form.search.trim() !== '' && !sameList(form, listUnder);
    const replace = unchanged || goesOn || drawer.isLast();
    router.get('/catalog', query(), {
        // Another choice of filters is another list: it starts again and does not join the one shown. Whoever typed in the
        // header may be anywhere on the page: the answer is read from its top. It is an entry of the history of its own, but
        // for the list already shown, for words that go on from the ones just typed, and for the drawer's entry, which moves
        // on top of the new list.
        preserveState: true, preserveScroll: !typed, replace, only: ['products', 'filters', 'facets'], reset: ['products'],
        onBeforeUpdate: (next) => {
            answered = currentRequest;
            measureShift();
            startReplacing();
            if (!replace) leavePlace(entryList, Math.max(0, window.scrollY - shift));
            if (!unchanged && !goesOn) listUnder = entryList;
            entryList = next.props.filters;
            // One more portion of the list before must not join this one.
            portion?.cancel();
            next.rememberedState = forgotten(next.rememberedState);
        },
        onSuccess: (next) => {
            nextTick(() => markPortion(grid.value?.$el.children, next.props.products.current_page));
            if (unchanged) {
                drawer.keep();
                return;
            }
            typedEntry = typed;
            shift = 0;
            // The words' list is read from its top, which an entry without a place means already.
            if (!typed) keepPlace(next.props.filters);
            drawer.givenAway();
            if (mobileFiltersOpen.value) drawer.add();
        },
        onError: () => {
            if (requestId !== currentRequest) return;
            failure.value = { message: 'filterError' };
            followList();
        },
        onHttpException: failed,
        onNetworkError: failed,
        onFinish: () => {
            endReplacing();
            if (requestId !== currentRequest) return;
            loading.value = false;
            if (!mobileFiltersOpen.value) drawer.leave();
        },
    });
};
// The drawer has an entry of the history while it is open (resources/js/catalogHistory.js). An answer still on its way takes
// that entry for its own list; closed before the answer, the drawer waits for it and then has nothing to go back from.
const drawer = drawerEntry(router, {
    filters: () => page.props.filters,
    close: (asked) => {
        // Closed by its button, it may have been opened again meanwhile.
        if (asked && mobileFiltersOpen.value) drawer.add();
        else mobileFiltersOpen.value = false;
        // The answer on its way was to take the entry just left: it is asked for again, for an entry of its own.
        if (loading.value) load();
    },
});
const openFilters = () => {
    endResultsTransition();
    mobileFiltersOpen.value = true;
    drawer.add();
};
const closeFilters = () => {
    mobileFiltersOpen.value = false;
    if (!loading.value) drawer.leave();
};
onMounted(() => {
    drawer.listen();
    if (!hasDrawerOpen(page)) return;
    drawer.resume();
    // A window that has become wide meanwhile has no drawer to close, and nothing to stand on its entry for.
    if (window.matchMedia(DRAWER).matches) mobileFiltersOpen.value = true;
    else drawer.leave();
});
onBeforeUnmount(() => drawer.stop());
const applyFilters = () => load();
const applySearch = () => load({ typed: true });
const changeFilters = (callback) => {
    syncing = true;
    clearTimeout(searchTimer);
    searchPending.value = false;
    callback();
    syncing = false;
    applyFilters();
};
// Resetting clears what was chosen on this page; the category and the sorting stay.
const resetFilters = (kept = {}) => {
    filtersPanel.value?.forgetPrice();
    changeFilters(() => {
        Object.assign(form, defaults(), { category: form.category, sort: form.sort, attributes: noAttributes(), ...kept });
    });
};
// The button leaves with what it cleared, as the cross beside the heading does.
const resetFromList = () => {
    resetFilters();
    toHeading();
};
// The page that found nothing offers the filters and the words apart: each button clears what it names and keeps the other.
const clearFiltersOnly = () => {
    resetFilters({ search: form.search });
    toHeading();
};
// The button leaves with the notice it stands in: the keyboard goes on from the drawer's beginning, or from the heading.
const tryAgain = () => {
    if (mobileFiltersOpen.value) filtersPanel.value?.toStart();
    else toHeading();
    const { again } = failure.value;
    failure.value = null;
    again();
};
// The words stand in the row of chips beside the filters, and its button clears them too: it says so.
const chipsHoldWords = computed(() => chipGroups.value.some((group) => group.key === 'search'));
const chips = ref(null);
const removeFilter = (chip, event) => {
    const place = [...chips.value.querySelectorAll('.filter-chip')].indexOf(event.currentTarget);
    dropFilter(chip);
    // Whoever removes them from the keyboard goes on with the chip that took this one's place.
    nextTick(() => {
        const left = chips.value?.querySelectorAll('.filter-chip') ?? [];
        if (left.length) left[Math.min(place, left.length - 1)].focus({ preventScroll: true });
        else toHeading();
    });
};
const dropFilter = (chip) => changeFilters(() => {
    if (chip.attribute) form.attributes[chip.attribute] = form.attributes[chip.attribute].filter((value) => value !== chip.value);
    else if (chip.key === 'price') Object.assign(form, { min_price: null, max_price: null });
    else if (Array.isArray(form[chip.key])) form[chip.key] = form[chip.key].filter((value) => value !== chip.value);
    else form[chip.key] = '';
});
// Names are ordered in the language they are read in: another language, another order.
watch(locale, () => { if (form.sort === 'title') applyFilters(); });
watch(() => form.search, () => {
    if (syncing) return;
    if (Date.now() - lastTyped > TYPING_PAUSE) typedEntry = false;
    lastTyped = Date.now();
    clearTimeout(searchTimer);
    searchPending.value = true;
    // A cleared field is a finished thought; words are waited for.
    searchTimer = setTimeout(applySearch, form.search ? 350 : 0);
}, { flush: 'sync' });
watch(() => [props.filters, props.facets], () => {
    if (loading.value && answered !== requestId) {
        for (const facet of props.facets.attributes) form.attributes[facet.key] ??= [];
        return;
    }
    followList();
}, { flush: 'sync' });
onBeforeUnmount(() => { clearTimeout(searchTimer); clearTimeout(switched); clearTimeout(replaced); if (replacing) followCards(); });
</script>

<template>
    <Head :title="heading" />
    <main class="catalog-page">
        <a class="skip-link" href="#catalog-results">{{ t('skipToProducts') }}</a>
        <StoreMasthead v-model:search="form.search" @search="applySearch" />
        <nav class="catalog-breadcrumbs" :aria-label="t('breadcrumbs')">
            <ol>
                <li><Link href="/">{{ t('home.link') }}</Link></li>
                <li v-if="!current"><span aria-current="page">{{ t('catalog') }}</span></li>
                <template v-else>
                    <li><Link href="/catalog">{{ t('catalog') }}</Link></li>
                    <li v-for="step in trail.slice(0, -1)" :key="step.slug"><Link :href="categoryHref(step)">{{ categoryName(step) }}</Link></li>
                    <li><span aria-current="page">{{ pageName }}</span></li>
                </template>
            </ol>
        </nav>
        <nav class="catalog-back" :aria-label="t('breadcrumbs')"><Link :href="back.href"><span aria-hidden="true">←</span> {{ back.name }}</Link></nav>
        <div class="catalog-layout">
            <CatalogFilters ref="filtersPanel" v-model="form" :facets="facets" :mobile-open="mobileFiltersOpen" :has-active="hasChips" :total="products.total" :busy="facetsBusy" @apply="applyFilters" @reset="resetFilters()" @close="closeFilters">
                <template #notice><ListNotice v-if="failure && mobileFiltersOpen" :message="failure.message" :again="Boolean(failure.again)" @again="tryAgain" /></template>
            </CatalogFilters>
            <div class="catalog-main">
                <div class="catalog-title" :class="{ 'catalog-title--search': words }">
                    <h1 ref="title" class="catalog-heading" tabindex="-1">{{ heading }}</h1>
                    <button v-if="words" type="button" class="catalog-title__clear" :aria-label="t('header.clearSearch')" @click="clearSearch"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m7 7 10 10M17 7 7 17" /></svg></button>
                    <p class="catalog-title__count" role="status">{{ productCount(products.total) }}</p>
                </div>
                <div v-if="hasChips" ref="chips" class="active-filters" role="group" :aria-label="t('selectedFilters')">
                    <div v-for="group in chipGroups" :key="group.key" class="chip-group">
                        <span class="chip-group__label">{{ group.label }}:</span>
                        <button v-for="chip in group.chips" :key="`${chip.key}-${chip.attribute || ''}-${chip.value}`" type="button" class="filter-chip" :aria-label="`${t('removeFilter')}: ${group.label}: ${chip.label}`" @click="removeFilter(chip, $event)">{{ chip.label }} <span aria-hidden="true">×</span></button>
                    </div>
                    <button type="button" class="clear-filters" @click="resetFromList">{{ t(chipsHoldWords ? 'clearAll' : 'resetFilters') }}</button>
                </div>
                <CategoryTiles v-if="facets.tiles?.length" :key="current?.slug || ''" :tiles="facets.tiles" :search="filters.search || ''" />
                <ListNotice v-if="failure && !mobileFiltersOpen" :message="failure.message" :again="Boolean(failure.again)" @again="tryAgain" />
                <section id="catalog-results" ref="results" class="products-stage" :class="{ loading }" :aria-label="t('catalog')" :aria-busy="loading" tabindex="-1">
                    <CatalogToolbar v-model="form" :view="chosenView" :total="products.total" :counted="!words" :active-count="activeCount" :filters-open="mobileFiltersOpen" @apply="applyFilters" @change-view="changeView" @open-filters="openFilters" />
                    <div class="products-stage__results">
                        <span v-if="loading" class="catalog-updating" role="status">{{ t('updating') }}</span>
                        <!-- An empty list stays on the page out of sight: Inertia reads its cards a moment after the answer. -->
                        <div v-show="products.data.length" class="products-list">
                            <InfiniteScroll ref="scroller" data="products" only-next :manual="settled" :manual-after="AUTO_PORTIONS" :buffer="AHEAD" :items-element="cards" :params="portionVisit">
                                <template #previous="{ hasMore, loading: joining }">
                                    <div v-if="hasMore" class="catalog-more catalog-more--earlier">
                                        <button type="button" class="catalog-more__button" :aria-disabled="joining" @click="showEarlier">{{ joining ? t('loadingMore') : t('showEarlier') }}</button>
                                    </div>
                                </template>
                                <TransitionGroup ref="grid" name="catalog-cards" tag="div" :move-class="joiningEarlier || switching ? 'catalog-cards-still' : undefined" :class="['products-grid', `products-grid--${view}`, { 'products-grid--switching': switching }]">
                                    <ProductCard v-for="product in products.data" :key="product.id" :product="product" :view="view" :facts="facts.get(product.id)" :style="{ '--fact-name': factNames.get(product.category?.slug || '') }" />
                                </TransitionGroup>
                                <template #next="{ hasMore, manualMode, loading: joining, fetch }">
                                    <div v-if="products.total > products.per_page" class="catalog-more">
                                        <p class="catalog-more__count" role="status">{{ shownOf(products.data.length, products.total) }}</p>
                                        <i class="catalog-more__line" :style="{ '--share': products.data.length / products.total }" aria-hidden="true"></i>
                                        <button v-if="hasMore && (manualMode || joining)" type="button" class="catalog-more__button" :aria-disabled="joining" @click="fetch()">{{ joining ? t('loadingMore') : t('showMore') }}</button>
                                    </div>
                                </template>
                            </InfiniteScroll>
                        </div>
                        <div v-if="!products.data.length" class="empty-state">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10" cy="10" r="6" /><path d="m15 15 6 6M7 10h6" /></svg>
                            <h2>{{ t('emptyTitle') }}</h2>
                            <p v-if="hasChips">{{ t('emptyText') }}</p>
                            <p v-else-if="words">{{ t('emptySearch') }}</p>
                            <div class="empty-state__ways">
                                <button v-if="hasChips" type="button" @click="clearFiltersOnly">{{ t('resetFilters') }}</button>
                                <button v-if="words" type="button" @click="clearSearch">{{ t('header.clearSearch') }}</button>
                            </div>
                        </div>
                    </div>
                </section>
            </div>
        </div>
        <StoreFooter />
        <CatalogBar :shown="products.data.length" :total="products.total" :covered="mobileFiltersOpen" @leave="settled = true" />
    </main>
</template>
