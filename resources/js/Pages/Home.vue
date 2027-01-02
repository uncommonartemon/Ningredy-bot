<script>
import { defineAsyncComponent } from 'vue';

// Once fetched it is kept: whoever comes back to the page finds it whole at once.
const fetchStory = () => import('../Components/Home/HomeStory.vue');
const HomeStory = defineAsyncComponent(fetchStory);
</script>

<script setup>
import { Head } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import FirstScreen from '../Components/Home/FirstScreen.vue';
import StoreMasthead from '../Components/StoreMasthead.vue';
import { homeTitle } from '../homeWords';
import { useI18n } from '../i18n';

// The start page. Its first screen is things to press (decision of 2026-12-23), light and drawn at once. All that the
// page told by its scroll before stands below it and is fetched when the first screen has been drawn and the browser
// has nothing better to do - or at once, when the visitor scrolls or comes back to a place further down.
defineProps({
    picks: { type: [Object, Array], default: () => ({}) },
    arrivals: { type: Array, required: true },
    // The conditions the offers on the site are in, in the catalog's order: the page names no others (homeWords.js).
    conditions: { type: Array, default: () => [] },
    // What the shop sells: laptops, components, other things - those the catalog holds.
    goods: { type: Array, default: () => [] },
    // The kinds it has most of, by the keys of the page's own words for them.
    words: { type: Array, default: () => [] },
    // The ways into the catalog by what a part is chosen by, and a new offer beside a used one that is alike.
    doors: { type: Object, default: () => ({ kinds: [], server: null }) },
    pairs: { type: Array, default: () => [] },
    brands: { type: Array, required: true },
    budgets: { type: Object, default: null },
    stats: { type: Object, required: true },
    board: { type: Object, default: () => ({ products: 0, kinds: [] }) },
});
const { t } = useI18n();

// The browser puts the scroll back as soon as the page is drawn: the lower part must be as long by then as it was when
// the visitor left it, or they land higher than they were.
const LENGTH = 'home-story-length';
const remembered = () => { try { return Number(window.sessionStorage.getItem(LENGTH)) || 0; } catch { return 0; } };
const remember = (length) => { try { window.sessionStorage.setItem(LENGTH, String(length)); } catch { /* a private window: the scroll may land higher */ } };
const returning = (window.history.state?.documentScrollPosition?.top ?? 0) > 0;
const wanted = ref(returning);
const room = ref(returning ? remembered() : 0);
const below = ref(null);
let idle;
let timer;

const want = () => {
    window.removeEventListener('scroll', want);
    wanted.value = true;
};
const drawn = () => { room.value = 0; };
onMounted(() => {
    if (wanted.value) return;
    window.addEventListener('scroll', want, { passive: true });
    // After the first screen's own entrance: fetched first, and drawn in a quiet moment of its own.
    const quiet = (then) => { idle = window.requestIdleCallback ? window.requestIdleCallback(then, { timeout: 2000 }) : setTimeout(then, 200); };
    timer = setTimeout(() => quiet(() => fetchStory().then(() => quiet(want), () => {})), 900);
});
onBeforeUnmount(() => {
    remember(below.value?.offsetHeight ?? 0);
    window.removeEventListener('scroll', want);
    clearTimeout(timer);
    if (window.cancelIdleCallback) window.cancelIdleCallback(idle);
    else clearTimeout(idle);
});
</script>

<template>
    <Head :title="homeTitle(t, goods, words, conditions)" />
    <main class="catalog-page home-page">
        <StoreMasthead />
        <FirstScreen :board="board" :picks="picks" :arrivals="arrivals" :goods="goods" :conditions="conditions" :stats="stats" />
        <!-- A screen of empty ground stands in for the lower part until it is there: it begins where that part begins, so nothing jumps. -->
        <div ref="below" class="home-below" :style="{ minHeight: room ? `${room}px` : undefined }">
            <HomeStory v-if="wanted" :arrivals="arrivals" :conditions="conditions" :doors="doors" :pairs="pairs" :brands="brands" :budgets="budgets" :stats="stats" @drawn="drawn" />
        </div>
    </main>
</template>
