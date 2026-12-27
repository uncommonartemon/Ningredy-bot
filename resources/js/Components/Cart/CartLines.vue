<script setup>
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import CartPhoto from './CartPhoto.vue';
import { removeLine, setQuantity, undoRemove, useCart } from '../../cart';
import { useI18n } from '../../i18n';
import { usePrice } from '../../price';
import '../../../css/cart.css';

// A cart's lines, the same in the panel and on the page (decision of 2026-12-17): the photo, the name as a link, the
// condition, the configuration's own name unless it is the base one, the colour; the price, the quantity, the sum and
// a way to take the line out. A line says what is true of it now: fewer left than asked, or no longer sold - an offer
// that lost its price is one no longer sold, and shows that its price is not stated (decision of 2026-12-19).
const props = defineProps({ sheet: { type: Object, required: true }, compact: { type: Boolean, default: false } });
const { t, translatedText, variantText } = useI18n();
const { formatPrice } = usePrice();
const { state } = useCart();

const code = computed(() => props.sheet.code);
// A removed line keeps its place as «removed · undo» until the next change, and says why when it cannot come back.
const rows = computed(() => {
    const rows = props.sheet.lines.map((line) => ({ removed: false, line }));
    const removed = state.removed[code.value] ?? {};
    for (const [variantId, slot] of Object.entries(removed)) {
        if (rows.some((row) => row.line.variant_id === Number(variantId))) continue;
        rows.splice(Math.min(slot.index, rows.length), 0, { removed: true, line: slot.line });
    }

    return rows;
});
const title = (line) => translatedText(line.translations, 'title') || line.title;
const words = (line) => [
    line.condition ? t(`condition.${line.condition}`, line.condition) : null,
    line.variant?.is_base_configuration ? null : variantText(line.variant, 'name'),
    variantText(line.variant, 'color'),
].filter(Boolean);
const key = (line) => `${code.value}:${line.variant_id}`;
// A line asking for more than is left shows what is left; the number asked stays with the shop.
const shownQuantity = (line) => state.pending[key(line)] ?? (line.state === 'short' ? line.counted : line.quantity);
const noteOf = (line) => {
    const note = state.notes[key(line)];
    if (!note) return '';
    if (note.reason === 'stock') return t('cart.less').replace('{n}', note.left ?? 0);
    if (note.reason === 'gone') return t('cart.gone');
    if (note.reason === 'full') return t('cart.full').replace('{n}', note.limit ?? props.sheet.limit);

    return t('cart.failed');
};
const set = (line, quantity) => setQuantity(code.value, line.variant_id, quantity);
const remove = (line) => removeLine(code.value, line, props.sheet.lines.findIndex((one) => one.variant_id === line.variant_id));
</script>

<template>
    <ol :class="['cart-lines', { 'cart-lines--compact': compact }]">
        <template v-for="row in rows" :key="`${row.removed ? 'removed' : 'line'}-${row.line.variant_id}`">
            <li v-if="row.removed" class="cart-line cart-line--removed">
                <div class="cart-line__info">
                    <p class="cart-line__removed"><b>{{ t('cart.removed') }}</b> · {{ [title(row.line), ...words(row.line)].join(' · ') }}</p>
                    <p v-if="noteOf(row.line)" class="cart-line__note" role="status">{{ noteOf(row.line) }}</p>
                </div>
                <button type="button" class="cart-line__undo" @click="undoRemove(code, row.line.variant_id)">{{ t('cart.undo') }}</button>
            </li>
            <li v-else :class="['cart-line', `cart-line--${row.line.state}`, { 'cart-line--busy': state.pending[key(row.line)] !== undefined }]">
                <component :is="row.line.url ? Link : 'span'" :href="row.line.url || undefined" class="cart-line__photo" tabindex="-1" aria-hidden="true">
                    <CartPhoto :item="row.line" />
                </component>
                <div class="cart-line__info">
                    <p v-if="row.line.brand" class="cart-line__brand">{{ row.line.brand }}</p>
                    <h3 class="cart-line__title"><Link v-if="row.line.url" :href="row.line.url">{{ title(row.line) }}</Link><span v-else>{{ title(row.line) }}</span></h3>
                    <p v-if="words(row.line).length" class="cart-line__words"><span v-for="word in words(row.line)" :key="word">{{ word }}</span></p>
                    <p v-if="compact" class="cart-line__unit">
                        <span>{{ formatPrice(row.line.price, row.line.currency) }}</span>
                        <del v-if="row.line.price !== null && Number(row.line.compare_at_price) > Number(row.line.price)">{{ formatPrice(row.line.compare_at_price, row.line.currency) }}</del>
                        <small v-if="row.line.own_price" class="own-price">{{ t('account.yourPrice') }}</small>
                    </p>
                    <p v-if="row.line.state === 'short'" class="cart-line__note">{{ t('cart.less').replace('{n}', row.line.left) }}</p>
                    <p v-else-if="row.line.state === 'gone'" class="cart-line__note cart-line__note--gone">
                        {{ t('cart.gone') }}<Link v-if="row.line.others_url" :href="row.line.others_url">{{ t('cart.otherOffers') }} <span aria-hidden="true">→</span></Link>
                    </p>
                    <p v-if="noteOf(row.line)" class="cart-line__note" role="status">{{ noteOf(row.line) }}</p>
                </div>
                <div v-if="!compact" class="cart-line__price">
                    <span>{{ formatPrice(row.line.price, row.line.currency) }}</span>
                    <del v-if="row.line.price !== null && Number(row.line.compare_at_price) > Number(row.line.price)">{{ formatPrice(row.line.compare_at_price, row.line.currency) }}</del>
                    <small v-if="row.line.own_price" class="own-price">{{ t('account.yourPrice') }}</small>
                </div>
                <div v-if="row.line.state !== 'gone'" class="cart-line__quantity" role="group" :aria-label="`${t('cart.quantity')}: ${title(row.line)}`">
                    <button type="button" :aria-label="t('cart.fewer')" :disabled="shownQuantity(row.line) <= 1" @click="set(row.line, shownQuantity(row.line) - 1)">
                        <svg viewBox="0 0 20 20" aria-hidden="true"><path d="M5 10h10" /></svg>
                    </button>
                    <output>{{ shownQuantity(row.line) }}</output>
                    <button type="button" :aria-label="t('cart.more')" :disabled="shownQuantity(row.line) >= row.line.most" @click="set(row.line, shownQuantity(row.line) + 1)">
                        <svg viewBox="0 0 20 20" aria-hidden="true"><path d="M10 5v10M5 10h10" /></svg>
                    </button>
                </div>
                <span v-else class="cart-line__asked">{{ row.line.quantity }} {{ t('cart.pieces') }}</span>
                <strong class="cart-line__sum">{{ row.line.sum !== null ? formatPrice(row.line.sum, row.line.currency) : '' }}</strong>
                <button type="button" class="cart-line__remove" :aria-label="`${t('cart.remove')}: ${title(row.line)}`" @click="remove(row.line)">
                    <svg viewBox="0 0 20 20" aria-hidden="true"><path d="m5.5 5.5 9 9M14.5 5.5l-9 9" /></svg>
                </button>
            </li>
        </template>
    </ol>
</template>
