<script setup>
import { computed, ref } from 'vue';
import { addToCart, openCartPanel, useCart } from '../../cart';
import { useI18n } from '../../i18n';
import '../../../css/cart.css';

// The shop's button for one offer (decision of 2026-12-17): «add to cart», then «in cart · 2», which opens the panel.
// Only an offer that can be bought gets one; when the server refuses all the same - sold meanwhile, a full cart - the
// button says why.
const props = defineProps({
    variantId: { type: Number, required: true },
    // `card`: the foot of a product card; `page`: the product page's main button; `bar`: the same button kept in reach.
    look: { type: String, default: 'card' },
});
const { t } = useI18n();
const { state, inCart } = useCart();
const busy = ref(false);
const count = computed(() => inCart(props.variantId));
const note = computed(() => state.notes[`add:${props.variantId}`] ?? null);
const gone = computed(() => note.value?.reason === 'gone' && count.value === 0);
const label = computed(() => {
    if (gone.value) return t('cart.gone');
    return count.value > 0 ? `${t('cart.inCart')} · ${count.value}` : t('cart.add');
});
const noteText = computed(() => {
    const reason = note.value?.reason;
    if (!reason || reason === 'gone') return '';
    if (reason === 'stock') return t('cart.less').replace('{n}', note.value.left ?? 0);
    if (reason === 'full') return t('cart.full').replace('{n}', note.value.limit ?? 50);

    return t('cart.failed');
});

const press = async () => {
    if (busy.value || gone.value) return;
    if (count.value > 0) {
        openCartPanel();
        return;
    }
    busy.value = true;
    await addToCart(props.variantId);
    busy.value = false;
};
</script>

<template>
    <div :class="['cart-add', `cart-add--${look}`, { 'cart-add--in': count > 0, 'cart-add--gone': gone }]">
        <button type="button" class="cart-add__button" :disabled="gone" :aria-busy="busy" :aria-haspopup="count > 0 ? 'dialog' : undefined" @click.stop.prevent="press">
            <span class="cart-add__label">{{ label }}</span>
            <svg v-if="count > 0" viewBox="0 0 20 20" aria-hidden="true"><path d="m4.5 10.5 3.5 3.5 7.5-8" /></svg>
            <svg v-else-if="!gone" viewBox="0 0 20 20" aria-hidden="true"><path d="M10 4v12M4 10h12" /></svg>
        </button>
        <small v-if="noteText" class="cart-add__note" role="status">{{ noteText }}</small>
    </div>
</template>
