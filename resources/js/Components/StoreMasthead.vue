<script setup>
import { Link, router, usePage } from '@inertiajs/vue3';
import { gsap } from 'gsap';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import CatalogMenu from './CatalogMenu.vue';
import LocaleSwitcher from './LocaleSwitcher.vue';
import StoreSearch from './StoreSearch.vue';
import CartPanel from './Cart/CartPanel.vue';
import { BRAND } from '../brand';
import { openCartPanel, useCart } from '../cart';
import { nextHeaderState } from '../headerScroll';
import { useI18n } from '../i18n';
import '../../css/header.css';

// The header every storefront page shares (decision of 2026-11-30, replacing the header without a
// logo of 2026-10-11): the wordmark, the way around the site, how to reach the shop, the language.
// The way around is one button with everything the shop sells and one search, in the same place on
// every page (decision of 2026-12-23, replacing the links «Home» and «Catalog» and the search each
// page kept for itself). The catalog's page binds the search to its own list (v-model:search).
// It comes in once, on the first page opened in a tab, like a device switching on: a line is drawn,
// the letters rise, READY fills and its light goes on. After that it follows the scroll: compact
// once the page has moved, gone on the way down, back on any way up. At its end the cart (decision of 2026-12-17):
// a real link to the cart's page - a middle click opens it in a tab - which a plain click turns into the panel.
const search = defineModel('search', { type: String, default: null });
const emit = defineEmits(['search']);
const { t } = useI18n();
const cart = useCart();
const cartHref = computed(() => (cart.current.value?.code ? `/cart/${cart.current.value.code}` : '/cart'));
const cartLabel = computed(() => (cart.pieces.value > 0 ? `${t('cart.title')}: ${cart.pieces.value} ${t('cart.pieces')}` : t('cart.title')));
const bump = ref(false);
const page = usePage();
const path = computed(() => page.url.split('?')[0]);
// What the shop sells, for the menu; a page the server drew without it still leads to the catalog.
const board = computed(() => page.props.board || { products: 0, kinds: [] });
// An unfolded menu keeps the header where it is.
let unfolded = false;
// The one way to reach the shop the header has room for: the phone when there is one.
const contact = computed(() => {
    const channels = page.props.shop?.channels || [];
    return channels.find((channel) => channel.kind === 'phone') || channels[0] || null;
});
const head = BRAND.head.toUpperCase().split('');
const tail = BRAND.tail.toUpperCase().split('');
const root = ref(null);
const bar = ref(null);
const passed = ref(null);
const compact = ref(false);
const busy = ref(false);
let state = { y: 0, travel: 0, hidden: false };
let still = false;
let stops = [];
let entrance = null;

const SEEN = 'store-header-seen';
const seen = () => { try { return window.sessionStorage.getItem(SEEN) === '1'; } catch { return true; } };
const remember = () => { try { window.sessionStorage.setItem(SEEN, '1'); } catch { /* a private window: the header simply comes in again */ } };

const move = (hidden) => {
    if (still) gsap.set(bar.value, { yPercent: hidden ? -100 : 0 });
    else gsap.to(bar.value, { yPercent: hidden ? -100 : 0, duration: hidden ? 0.4 : 0.55, ease: hidden ? 'power3.in' : 'power3.out', overwrite: true });
};
// Runs on the scroll event itself, which comes once a frame and before anything of that frame is written: asked later,
// where the page stands would have to be measured anew. The line is moved directly, not through a property every part
// of the header would inherit (decision of 2026-12-23).
const follow = () => {
    if (!root.value) return;
    const next = nextHeaderState(state, window.scrollY, document.documentElement.scrollHeight - window.innerHeight);
    if (unfolded) next.hidden = false;
    if (next.hidden !== state.hidden) move(next.hidden);
    compact.value = next.compact;
    passed.value.style.transform = `scaleX(${next.progress.toFixed(4)})`;
    state = next;
};
// Whoever walks the page with a keyboard, or goes on typing a search, finds the header where it is.
const onFocus = () => {
    entrance?.progress(1);
    if (!state.hidden) return;
    state = { ...state, hidden: false, travel: 0 };
    move(false);
};
const openCart = (event) => {
    if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    // On the page of the current cart the panel would only repeat the page.
    if (path.value !== cartHref.value || !cart.current.value?.code) openCartPanel();
};
// Something went into the cart: the header comes back into view and its number takes the light for a moment.
watch(() => cart.state.added, () => {
    if (root.value && state.hidden) onFocus();
});
watch(cart.pieces, (now, before) => {
    if (now === before || still) return;
    bump.value = false;
    requestAnimationFrame(() => { bump.value = true; });
});
// READY fills again under the pointer: the mark of the shop is that things here are made ready.
const charge = () => {
    if (still) return;
    gsap.fromTo(root.value.querySelector('.store-header__fill'), { clipPath: 'inset(0 100% 0 0)' }, { clipPath: 'inset(0 0% 0 0)', duration: 0.5, ease: 'power2.inOut', overwrite: true });
};

onMounted(() => {
    const element = root.value;
    const find = gsap.utils.selector(element);
    still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    state = { y: window.scrollY, travel: 0, hidden: false };
    follow();
    window.addEventListener('scroll', follow, { passive: true });
    element.addEventListener('focusin', onFocus);
    element.addEventListener('input', onFocus);
    // The light blinks while the next page is on its way.
    stops = [router.on('start', () => { busy.value = true; }), router.on('finish', () => { busy.value = false; })];

    if (still || seen()) return;
    remember();
    // Nothing that can be pressed is hidden while it comes in: the keyboard passes by what is not visible.
    entrance = gsap.timeline({ defaults: { ease: 'power3.out' } })
        .from(find('.store-header__line'), { scaleX: 0, duration: 0.9, ease: 'power3.inOut' }, 0)
        .from(find('.store-header__letter'), { yPercent: 118, duration: 0.7, stagger: 0.04 }, 0.1)
        .fromTo(find('.store-header__fill'), { clipPath: 'inset(0 100% 0 0)' }, { clipPath: 'inset(0 0% 0 0)', duration: 0.6, ease: 'power2.inOut' }, 0.62)
        .fromTo(find('.store-header__led'), { scale: 0, autoAlpha: 0 }, { scale: 1, autoAlpha: 1, duration: 0.3 }, 1.16)
        .fromTo(find('.store-header__led'), { boxShadow: '0 0 0 0 rgba(82, 246, 218, .9)' }, { boxShadow: '0 0 0 16px rgba(82, 246, 218, 0)', duration: 0.9, ease: 'power2.out', clearProps: 'boxShadow' }, 1.16)
        .from(find('.store-header__ways > *'), { y: -16, opacity: 0, duration: 0.5, stagger: 0.07, clearProps: 'transform' }, 0.45) // A transform left behind would hold the menu's sheet inside its button.
        .from(find('.store-header__side > *'), { y: -16, opacity: 0, duration: 0.5, stagger: 0.07 }, 0.6);
});
onBeforeUnmount(() => {
    window.removeEventListener('scroll', follow);
    root.value?.removeEventListener('focusin', onFocus);
    root.value?.removeEventListener('input', onFocus);
    stops.forEach((stop) => stop());
    gsap.killTweensOf(bar.value);
});
</script>

<template>
    <header ref="root" :class="['store-header', { 'store-header--compact': compact }]">
        <div ref="bar" class="store-header__bar">
            <Link href="/" class="store-header__brand" :aria-label="BRAND.name" @mouseenter="charge">
                <i :class="['store-header__led', { 'store-header__led--busy': busy }]" aria-hidden="true"></i>
                <span class="store-header__word" aria-hidden="true">
                    <span class="store-header__outline"><span v-for="(letter, index) in head" :key="index" class="store-header__letter">{{ letter }}</span></span>
                    <span class="store-header__ready">
                        <span class="store-header__outline"><span v-for="(letter, index) in tail" :key="index" class="store-header__letter">{{ letter }}</span></span>
                        <span class="store-header__fill"><span v-for="(letter, index) in tail" :key="index" class="store-header__letter">{{ letter }}</span></span>
                    </span>
                </span>
            </Link>
            <div class="store-header__ways">
                <CatalogMenu :kinds="board.kinds" :products="board.products" :current="path === '/catalog'" @toggle="unfolded = $event" />
                <StoreSearch v-model="search" @submit="emit('search')" />
            </div>
            <div class="store-header__side">
                <a v-if="contact" :href="contact.href" class="store-header__contact" :target="contact.kind === 'telegram' || contact.kind === 'whatsapp' ? '_blank' : undefined" rel="noopener">{{ contact.text }}</a>
                <LocaleSwitcher />
                <a :href="cartHref" class="store-header__cart" :aria-label="cartLabel" aria-haspopup="dialog" @click="openCart">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 4.5h2.2l2.2 10.3h10.8" /><path d="M6 7.6h14.4l-1.7 5.2H7" /><path d="M9.2 17.6a1.3 1.3 0 1 0 0 2.6 1.3 1.3 0 0 0 0-2.6zM16.4 17.6a1.3 1.3 0 1 0 0 2.6 1.3 1.3 0 0 0 0-2.6z" /></svg>
                    <span v-if="cart.pieces.value > 0" :class="['store-header__cart-count', { 'store-header__cart-count--bump': bump }]" aria-hidden="true" @animationend="bump = false">{{ cart.pieces.value }}</span>
                </a>
            </div>
            <i class="store-header__line" aria-hidden="true"></i>
            <i ref="passed" class="store-header__progress" aria-hidden="true"></i>
        </div>
        <CartPanel />
        <span class="sr-only" role="status">{{ cart.state.said }}</span>
    </header>
</template>
