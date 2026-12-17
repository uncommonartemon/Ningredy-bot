<script setup>
import { useI18n } from '../../i18n';
import { usePrice } from '../../price';

// What a cart counts (decision of 2026-12-17): the sums by currency as the server counted them, the pieces, and how
// many pieces have no price and are left out of the sums.
defineProps({ sheet: { type: Object, required: true } });
const { t } = useI18n();
const { formatPrice } = usePrice();
</script>

<template>
    <div class="cart-totals">
        <span class="cart-totals__label">{{ t('cart.total') }}</span>
        <span class="cart-totals__pieces">{{ sheet.pieces }} {{ t('cart.pieces') }}</span>
        <div class="cart-totals__sums">
            <!-- Sums in two currencies are added, not converted: the second one says so. -->
            <strong v-for="(total, index) in sheet.totals" :key="total.currency"><span v-if="index" class="cart-totals__plus">+</span>{{ formatPrice(total.sum, total.currency) }}</strong>
            <strong v-if="!sheet.totals.length">—</strong>
        </div>
        <small v-if="sheet.unpriced" class="cart-totals__unpriced">{{ t('cart.unpriced').replace('{n}', sheet.unpriced) }}</small>
    </div>
</template>
