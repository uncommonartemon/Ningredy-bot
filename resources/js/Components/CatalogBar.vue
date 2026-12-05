<script setup>
import { usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { nextHeaderState } from '../headerScroll';
import { useI18n } from '../i18n';

// The bar at the foot of the catalog's window (decision of 2026-12-05). The list is long and
// grows as it is read, so the foot of the page is far away. While the visitor moves down the
// list - the header is gone then - this bar says how much of what was found is on the page and
// gives the two ways out of the list: back to its top and down to the shop's contacts. Any real
// move up sends it away, as it brings the header back, and so does the foot of the page coming
// into view. It follows the header's own rule of what a real move is (headerScroll.js), so the
// two are never on the screen for the same reason.
const props = defineProps({
    shown: { type: Number, required: true },
    total: { type: Number, required: true },
    // Something lies over the page (the filters' drawer): the bar keeps out of its way.
    covered: { type: Boolean, default: false },
});
const emit = defineEmits(['leave']);
const { t, shownOf, localeTag } = useI18n();
const number = (value) => new Intl.NumberFormat(localeTag.value).format(value);
const page = usePage();
const hasContacts = computed(() => Boolean(page.props.shop));
const movingDown = ref(false);
const footInView = ref(false);
const visible = computed(() => movingDown.value && !footInView.value && !props.covered && props.total > 0);
const share = computed(() => (props.total > 0 ? Math.min(1, props.shown / props.total) : 0));
let state = { y: 0, travel: 0, hidden: false };
let frame = 0;
let observer;

const follow = () => {
    frame = 0;
    state = nextHeaderState(state, window.scrollY, 0);
    movingDown.value = state.hidden;
};
const onScroll = () => { if (!frame) frame = requestAnimationFrame(follow); };
const pace = () => (window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth');
const toTop = () => window.scrollTo({ top: 0, behavior: pace() });
const toContacts = () => {
    // The visitor leaves the list for the foot of the page: the page is told, so that nothing
    // more joins the list by itself and moves the foot away again.
    emit('leave');
    document.querySelector('.store-contacts')?.scrollIntoView({ behavior: pace(), block: 'start' });
};

onMounted(() => {
    state = { y: window.scrollY, travel: 0, hidden: false };
    window.addEventListener('scroll', onScroll, { passive: true });
    const foot = document.querySelector('.store-contacts') || document.querySelector('.catalog-footer');
    if (!foot) return;
    observer = new IntersectionObserver(([entry]) => { footInView.value = entry.isIntersecting; });
    observer.observe(foot);
});
onBeforeUnmount(() => {
    window.removeEventListener('scroll', onScroll);
    cancelAnimationFrame(frame);
    observer?.disconnect();
});
</script>

<template>
    <aside class="catalog-bar" :class="{ 'catalog-bar--shown': visible }" :inert="!visible" :aria-label="t('catalogProgress')">
        <p class="catalog-bar__count" :aria-label="shownOf(shown, total)"><strong>{{ number(shown) }}</strong> / {{ number(total) }}</p>
        <i class="catalog-bar__line" :style="{ '--share': share }" aria-hidden="true"></i>
        <button v-if="hasContacts" type="button" class="catalog-bar__way" @click="toContacts">{{ t('contact.title') }}<svg viewBox="0 0 20 20" aria-hidden="true"><path d="M10 3v13m-5-5 5 5 5-5" /></svg></button>
        <button type="button" class="catalog-bar__way" @click="toTop">{{ t('toTop') }}<svg viewBox="0 0 20 20" aria-hidden="true"><path d="M10 17V4m-5 5 5-5 5 5" /></svg></button>
    </aside>
</template>
