<script setup>
import CartAdd from './Cart/CartAdd.vue';
import { useI18n } from '../i18n';

// The price and the cart's button while the block they belong to is off the screen (decision of 2026-12-23), at the foot of
// the window: the photos of a wide one, which it stood under before, stay behind with the page's top (decision of
// 2026-12-24). The button is the page's own - the same component, the same offer, the same cart - so whatever one of them
// says the other says too. It lies over the page, so nothing moves when it comes or goes.
defineProps({
    shown: { type: Boolean, default: false },
    name: { type: String, required: true },
    condition: { type: String, default: null },
    conditionName: { type: String, default: '' },
    price: { type: String, required: true },
    variantId: { type: Number, required: true },
});
const { t } = useI18n();
</script>

<template>
    <aside class="buy-bar" :class="{ 'buy-bar--shown': shown }" :inert="!shown" :aria-label="t('product.inReach')">
        <p class="buy-bar__what"><strong>{{ name }}</strong><span v-if="condition" :class="['condition-mark', `condition-mark--${condition}`]">{{ conditionName }}</span></p>
        <strong class="buy-bar__price">{{ price }}</strong>
        <CartAdd :key="variantId" :variant-id="variantId" look="bar" />
    </aside>
</template>
