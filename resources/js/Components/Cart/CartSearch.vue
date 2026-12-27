<script setup>
import { computed, ref } from 'vue';
import CartPhoto from './CartPhoto.vue';
import { addToCart, useCart } from '../../cart';
import { useI18n } from '../../i18n';
import '../../../css/cart.css';
import { usePrice } from '../../price';
import { useSearchLauncher } from '../../searchLauncher';

// The search on a cart's page (decision of 2026-12-17) lists offers, not products: a model in two conditions is two
// rows, each with its condition and price, put into the cart as it is. Adding keeps the list open and marks the row;
// the arrows move through the rows and Enter adds the one highlighted.
const props = defineProps({
    // The cart the rows go into; without one the browser's current cart, made by the first row.
    code: { type: String, default: null },
    // The page of a cart that is gone starts a new one.
    start: { type: Boolean, default: false },
});
const emit = defineEmits(['added']);
const { t, translatedText, variantText } = useI18n();
const { formatPrice } = usePrice();
const { sheetOf } = useCart();
const { query, items, open, busy, active, showList, field, list, move, point, close, escape } = useSearchLauncher({ offers: 1 });
const notes = ref({});
const adding = ref(null);

const inCart = computed(() => Object.fromEntries((sheetOf(props.code)?.lines ?? []).map((line) => [line.variant_id, line.quantity])));
const titleOf = (item) => translatedText(item.translations, 'title') || item.title;
const wordsOf = (item) => [
    item.condition ? t(`condition.${item.condition}`, item.condition) : null,
    item.variant?.is_base_configuration ? null : variantText(item.variant, 'name'),
    variantText(item.variant, 'color'),
].filter(Boolean);
const noteText = (note) => {
    if (note.reason === 'stock') return t('cart.less').replace('{n}', note.left ?? 0);
    if (note.reason === 'gone') return t('cart.gone');
    if (note.reason === 'full') return t('cart.full').replace('{n}', note.limit ?? 50);

    return t('cart.failed');
};

const add = async (item) => {
    if (!item || adding.value) return;
    adding.value = item.variant_id;
    const result = await addToCart(item.variant_id, { code: props.code, start: props.start && !props.code });
    adding.value = null;
    notes.value = { ...notes.value, [item.variant_id]: result.ok ? null : result };
    if (result.ok) emit('added', result.cart);
};
// Enter adds the row highlighted; with none highlighted it adds the only row, or highlights the first.
const enter = () => {
    if (active.value >= 0) add(items.value[active.value]);
    else if (items.value.length === 1) add(items.value[0]);
    else move(1);
};
</script>

<template>
    <form class="cart-search" role="search" @submit.prevent="enter" @keydown.esc="escape" @focusout="(event) => !event.currentTarget.contains(event.relatedTarget) && close()">
        <label class="cart-search__field">
            <span class="sr-only">{{ t('cart.search') }}</span>
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6.5" /><path d="m15.5 15.5 5 5" /></svg>
            <input ref="field" v-model="query" type="search" autocomplete="off" spellcheck="false" maxlength="120" enterkeyhint="done"
                :placeholder="t('cart.search')" role="combobox" aria-autocomplete="list" aria-controls="cart-search-results"
                :aria-expanded="showList" :aria-activedescendant="active >= 0 ? `cart-search-${active}` : undefined"
                @focus="open = true" @keydown.down.prevent="move(1)" @keydown.up.prevent="move(-1)" />
        </label>
        <div v-show="showList" id="cart-search-results" ref="list" class="cart-search__results" role="listbox" :aria-label="t('cart.search')" :aria-busy="busy">
            <p v-if="busy && !items.length" class="cart-search__note" role="status">{{ t('header.searching') }}</p>
            <p v-else-if="!items.length" class="cart-search__note" role="status">{{ t('header.searchNone') }}</p>
            <div v-for="(item, index) in items" :id="`cart-search-${index}`" :key="item.variant_id" role="option" :aria-selected="index === active"
                :class="['cart-search__item', { active: index === active, 'cart-search__item--in': inCart[item.variant_id] }]"
                @mousemove="point($event, index)" @mousedown.prevent @click="add(item)">
                <span class="cart-search__thumb">
                    <CartPhoto :item="item" />
                </span>
                <span class="cart-search__name">
                    <small v-if="item.brand">{{ item.brand }}</small>
                    <span>{{ titleOf(item) }}</span>
                    <em v-if="wordsOf(item).length">{{ wordsOf(item).join(' · ') }}</em>
                    <b v-if="notes[item.variant_id]" class="cart-search__refusal" role="status">{{ noteText(notes[item.variant_id]) }}</b>
                </span>
                <strong class="cart-search__price">{{ formatPrice(item.price, item.currency) }}</strong>
                <span class="cart-search__add" :aria-busy="adding === item.variant_id">
                    <template v-if="inCart[item.variant_id]">{{ t('cart.inCart') }} · {{ inCart[item.variant_id] }}</template>
                    <svg v-else viewBox="0 0 20 20" :aria-label="t('cart.add')" role="img"><path d="M10 4v12M4 10h12" /></svg>
                </span>
            </div>
        </div>
    </form>
</template>
