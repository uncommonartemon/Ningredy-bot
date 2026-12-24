<script setup>
import { Head, InfiniteScroll, Link, router } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue';
import AccountLink from '../../Components/AccountLink.vue';
import CatalogBar from '../../Components/CatalogBar.vue';
import CatalogFilters from '../../Components/CatalogFilters.vue';
import CatalogToolbar from '../../Components/CatalogToolbar.vue';
import CategoryTiles from '../../Components/CategoryTiles.vue';
import ProductCard from '../../Components/ProductCard.vue';
import StoreContacts from '../../Components/StoreContacts.vue';
import StoreMasthead from '../../Components/StoreMasthead.vue';
import { factPlaces, nameLengths } from '../../cardFacts';
import { pageHeading, stepBack } from '../../catalogTop';
import { rememberView, savedView } from '../../catalogView';
import { useI18n } from '../../i18n';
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
        if (value !== undefined && value !== null) state[key] = JSON.parse(JSON.stringify(value));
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
// The visitor left the list for the foot of the page: nothing more joins it by itself.
const settled = ref(false);
// A portion is being put before the ones on the page. Inertia keeps the window on the card that
// was being read; cards gliding to their new places at the same time would fight that.
const joiningEarlier = ref(false);
const showEarlier = () => {
    joiningEarlier.value = true;
    scroller.value?.fetchPrevious({ onFinish: () => nextTick(() => { joiningEarlier.value = false; }) });
};
const mobileFiltersOpen = ref(false);
const loading = ref(false);
const searchPending = ref(false);
const facetsBusy = computed(() => loading.value || searchPending.value);
const requestError = ref('');
let searchTimer;
let syncing = false;
let requestId = 0;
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
const clearSearch = () => {
    form.search = '';
    title.value?.focus({ preventScroll: true });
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
const hasActiveFilters = computed(() => chipGroups.value.length > 0);
// The heading says the words already: alone they give no chip.
const hasChips = computed(() => chipGroups.value.some((group) => group.key !== 'search'));
const activeCount = computed(() => chipGroups.value.filter((group) => group.key !== 'search').reduce((total, group) => total + group.chips.length, 0));
const query = () => Object.fromEntries(Object.entries(form).flatMap(([key, value]) => {
    if (key === 'attributes') {
        const attributes = Object.fromEntries(Object.entries(value).filter(([, values]) => values.length));
        return Object.keys(attributes).length ? [[key, attributes]] : [];
    }
    if (Array.isArray(value)) return value.length ? [[key, [...value]]] : [];
    return hasValue(value) ? [[key, value]] : [];
}));
const load = ({ typed = false } = {}) => {
    clearTimeout(searchTimer);
    searchPending.value = false;
    requestError.value = '';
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
    router.get('/catalog', query(), {
        // Another choice of filters is another list: it starts again and does not join the one shown. Whoever typed in the
        // header may be anywhere on the page: the answer is read from its top.
        preserveState: true, preserveScroll: !typed, replace: !leaving, only: ['products', 'filters', 'facets'], reset: ['products'],
        onError: () => {
            if (requestId !== currentRequest) return;
            requestError.value = t('filterError');
            syncing = true;
            const pendingSearch = searchPending.value ? form.search : null;
            Object.assign(form, normalizedFilters());
            if (pendingSearch !== null) form.search = pendingSearch;
            syncing = false;
        },
        onFinish: () => { if (requestId === currentRequest) loading.value = false; },
    });
};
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
const resetFilters = () => changeFilters(() => {
    Object.assign(form, defaults(), { category: form.category, sort: form.sort, attributes: noAttributes() });
});
const removeFilter = (chip) => changeFilters(() => {
    if (chip.attribute) form.attributes[chip.attribute] = form.attributes[chip.attribute].filter((value) => value !== chip.value);
    else if (chip.key === 'price') Object.assign(form, { min_price: null, max_price: null });
    else if (Array.isArray(form[chip.key])) form[chip.key] = form[chip.key].filter((value) => value !== chip.value);
    else form[chip.key] = '';
});
// Names are ordered in the language they are read in: another language, another order.
watch(locale, () => { if (form.sort === 'title') applyFilters(); });
watch(() => form.search, () => {
    if (syncing) return;
    clearTimeout(searchTimer);
    searchPending.value = true;
    // A cleared field is a finished thought; words are waited for.
    searchTimer = setTimeout(applySearch, form.search ? 350 : 0);
}, { flush: 'sync' });
watch(() => [props.filters, props.facets], () => {
    syncing = true;
    // A response to the previous search must not discard text typed in the meantime.
    const pendingSearch = searchPending.value ? form.search : null;
    if (pendingSearch === null) clearTimeout(searchTimer);
    Object.assign(form, normalizedFilters());
    if (pendingSearch !== null) form.search = pendingSearch;
    syncing = false;
}, { flush: 'sync' });
onBeforeUnmount(() => { clearTimeout(searchTimer); clearTimeout(switched); });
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
            <CatalogFilters v-model="form" :facets="facets" :mobile-open="mobileFiltersOpen" :has-active="hasActiveFilters" :total="products.total" :busy="facetsBusy" @apply="applyFilters" @reset="resetFilters" @close="mobileFiltersOpen = false" />
            <div class="catalog-main">
                <div class="catalog-title" :class="{ 'catalog-title--search': words }">
                    <h1 ref="title" class="catalog-heading" tabindex="-1">{{ heading }}</h1>
                    <button v-if="words" type="button" class="catalog-title__clear" :aria-label="t('header.clearSearch')" @click="clearSearch"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m7 7 10 10M17 7 7 17" /></svg></button>
                    <p class="catalog-title__count" role="status">{{ productCount(products.total) }}</p>
                </div>
                <div v-if="hasChips" class="active-filters" role="group" :aria-label="t('selectedFilters')">
                    <div v-for="group in chipGroups" :key="group.key" class="chip-group">
                        <span class="chip-group__label">{{ group.label }}:</span>
                        <button v-for="chip in group.chips" :key="`${chip.key}-${chip.attribute || ''}-${chip.value}`" type="button" class="filter-chip" :aria-label="`${t('removeFilter')}: ${group.label}: ${chip.label}`" @click="removeFilter(chip)">{{ chip.label }} <span aria-hidden="true">×</span></button>
                    </div>
                    <button type="button" class="clear-filters" @click="resetFilters">{{ t('resetFilters') }}</button>
                </div>
                <CategoryTiles v-if="facets.tiles?.length" :key="current?.slug || ''" :tiles="facets.tiles" :search="filters.search || ''" />
                <p v-if="requestError" class="catalog-error" role="alert">{{ requestError }}</p>
                <section id="catalog-results" class="products-stage" :class="{ loading }" :aria-label="t('catalog')" :aria-busy="loading" tabindex="-1">
                    <CatalogToolbar v-model="form" :view="chosenView" :total="products.total" :counted="!words" :active-count="activeCount" :filters-open="mobileFiltersOpen" @apply="applyFilters" @change-view="changeView" @open-filters="mobileFiltersOpen = true" />
                    <div class="products-stage__results">
                        <span v-if="loading" class="catalog-updating" role="status">{{ t('updating') }}</span>
                        <div v-if="products.data.length" class="products-list">
                            <InfiniteScroll ref="scroller" data="products" only-next :manual="settled" :manual-after="AUTO_PORTIONS" :buffer="AHEAD" :items-element="() => grid?.$el">
                                <template #previous="{ hasMore, loading: joining }">
                                    <div v-if="hasMore" class="catalog-more catalog-more--earlier">
                                        <button type="button" class="catalog-more__button" :disabled="joining" @click="showEarlier">{{ joining ? t('loadingMore') : t('showEarlier') }}</button>
                                    </div>
                                </template>
                                <TransitionGroup ref="grid" name="catalog-cards" tag="div" :move-class="joiningEarlier || switching ? 'catalog-cards-still' : undefined" :class="['products-grid', `products-grid--${view}`, { 'products-grid--switching': switching }]">
                                    <ProductCard v-for="product in products.data" :key="product.id" :product="product" :view="view" :facts="facts.get(product.id)" :style="{ '--fact-name': factNames.get(product.category?.slug || '') }" />
                                </TransitionGroup>
                                <template #next="{ hasMore, manualMode, loading: joining, fetch }">
                                    <div v-if="products.total > products.per_page" class="catalog-more">
                                        <p class="catalog-more__count" role="status">{{ shownOf(products.data.length, products.total) }}</p>
                                        <i class="catalog-more__line" :style="{ '--share': products.data.length / products.total }" aria-hidden="true"></i>
                                        <button v-if="hasMore && (manualMode || joining)" type="button" class="catalog-more__button" :disabled="joining" @click="fetch">{{ joining ? t('loadingMore') : t('showMore') }}</button>
                                    </div>
                                </template>
                            </InfiniteScroll>
                        </div>
                        <div v-if="!products.data.length" class="empty-state">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10" cy="10" r="6" /><path d="m15 15 6 6M7 10h6" /></svg>
                            <h2>{{ t('emptyTitle') }}</h2><p>{{ t('emptyText') }}</p><button v-if="hasActiveFilters" type="button" @click="resetFilters">{{ t('resetFilters') }}</button>
                        </div>
                    </div>
                </section>
            </div>
        </div>
        <StoreContacts />
        <footer class="catalog-footer"><span>{{ t('catalog') }}</span><AccountLink /></footer>
        <CatalogBar :shown="products.data.length" :total="products.total" :covered="mobileFiltersOpen" @leave="settled = true" />
    </main>
</template>
