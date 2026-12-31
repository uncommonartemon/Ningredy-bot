<script setup>
import { Link, router } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import CartLines from './CartLines.vue';
import CartTotals from './CartTotals.vue';
import { closeCartPanel, copyText, useCart } from '../../cart';
import { useI18n } from '../../i18n';
import '../../../css/cart.css';

// The header's panel (decision of 2026-12-17): it slides in from the right, the whole width on a phone, with the
// browser's current cart - its lines, the total, the cart's page in a tab of its own and its address to copy. A native
// modal dialog, as the product gallery's: the page under it stays still, Escape and a press outside close it, and so
// does going to another page.
const { t } = useI18n();
const { state, current, sheetOf } = useCart();
const dialog = ref(null);
const closer = ref(null);
const copied = ref(false);
// The lines are drawn while the panel is open: on a cart's own page they would stand twice in the document.
const shown = ref(false);
const sheet = computed(() => sheetOf(current.value?.code));
const lines = computed(() => sheet.value?.lines.length ?? 0);
let opener = null;
let overflow = null;
let timer = 0;
let stop = null;

const still = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

const show = () => {
    const element = dialog.value;
    if (!element || element.open) return;
    opener = document.activeElement;
    overflow = document.documentElement.style.overflow;
    document.documentElement.style.overflow = 'hidden';
    clearTimeout(timer);
    shown.value = true;
    element.showModal();
    closer.value?.focus();
    requestAnimationFrame(() => element.classList.add('cart-panel--in'));
};
const hide = () => {
    const element = dialog.value;
    if (!element?.open) return;
    element.classList.remove('cart-panel--in');
    clearTimeout(timer);
    timer = setTimeout(() => element.close(), still() ? 0 : 260);
};
const afterClose = () => {
    shown.value = false;
    document.documentElement.style.overflow = overflow ?? '';
    closeCartPanel();
    if (opener?.isConnected) opener.focus({ preventScroll: true });
};
const copy = async () => {
    if (!sheet.value) return;
    copied.value = await copyText(sheet.value.url);
    setTimeout(() => { copied.value = false; }, 2000);
};

watch(() => state.panel, (open) => (open ? nextTick(show) : hide()));
onMounted(() => {
    if (state.panel) nextTick(show);
    // Another page closes it: a visit that changes the page, not a portion joining a list.
    stop = router.on('start', (event) => {
        if (!(event.detail.visit?.only?.length) && state.panel) closeCartPanel();
    });
});
onBeforeUnmount(() => {
    stop?.();
    clearTimeout(timer);
    if (dialog.value?.open) document.documentElement.style.overflow = overflow ?? '';
});
</script>

<template>
    <dialog ref="dialog" class="cart-panel" :aria-label="t('cart.title')" data-lenis-prevent
        @cancel.prevent="closeCartPanel()" @close="afterClose" @click="(event) => event.target === dialog && closeCartPanel()">
        <div class="cart-panel__box">
            <header class="cart-panel__head">
                <h2>{{ t('cart.title') }}<span v-if="sheet?.pieces" class="cart-panel__pieces">{{ sheet.pieces }} {{ t('cart.pieces') }}</span></h2>
                <button ref="closer" type="button" class="cart-panel__close" :aria-label="t('cart.close')" @click="closeCartPanel()">
                    <svg viewBox="0 0 20 20" aria-hidden="true"><path d="m5 5 10 10M15 5 5 15" /></svg>
                </button>
            </header>
            <div v-if="shown" class="cart-panel__body">
                <CartLines v-if="sheet && (lines || state.removed[sheet.code])" :sheet="sheet" compact />
                <div v-else-if="!current?.code || sheet" class="cart-panel__empty">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 4.5h2.2l2.2 10.3h10.8" /><path d="M6 7.6h14.4l-1.7 5.2H7" /><path d="M9.2 17.6a1.3 1.3 0 1 0 0 2.6 1.3 1.3 0 0 0 0-2.6zM16.4 17.6a1.3 1.3 0 1 0 0 2.6 1.3 1.3 0 0 0 0-2.6z" /></svg>
                    <p>{{ t('cart.empty') }}</p>
                    <small>{{ t('cart.emptyLead') }}</small>
                    <Link href="/catalog" class="cart-panel__catalog">{{ t('home.openCatalog') }} <span aria-hidden="true">→</span></Link>
                </div>
                <div v-else class="cart-panel__loading" aria-busy="true"><i></i><i></i><i></i></div>
            </div>
            <footer v-if="shown && sheet && lines" class="cart-panel__foot">
                <CartTotals :sheet="sheet" />
                <div class="cart-panel__actions">
                    <a class="cart-panel__open" :href="`/cart/${sheet.code}`" target="_blank" rel="noopener" :title="t('cart.newTab')">
                        {{ t('cart.open') }}<svg viewBox="0 0 20 20" aria-hidden="true"><path d="M7 5h8v8M15 5 5 15" /></svg>
                    </a>
                    <button type="button" class="cart-panel__copy" @click="copy">
                        <span aria-live="polite">{{ copied ? t('cart.copied') : t('cart.copy') }}</span>
                    </button>
                </div>
                <p class="cart-panel__note">{{ t('cart.notReserved') }}</p>
            </footer>
        </div>
    </dialog>
</template>
