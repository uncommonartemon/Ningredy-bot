<script setup>
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import ProductVisual from './ProductVisual.vue';
import CartAdd from './Cart/CartAdd.vue';
import { useI18n } from '../i18n';
import { usePrice } from '../price';
import { factPlaces, factsLine } from '../cardFacts';
import { vCardReveal } from '../cardReveal';
// `facts`: the card's facts by place, as the list lays them out for all its cards (resources/js/cardFacts.js); a card
// standing alone lays out its own.
const props = defineProps({ product: { type: Object, required: true }, view: { type: String, default: 'grid' }, facts: { type: Array, default: null } });
const { t, categoryName, translatedText, attributeLabel, attributeValue, attributeUnit } = useI18n();
const title = computed(() => translatedText(props.product.translations, 'title') || props.product.title);
const places = computed(() => props.facts || factPlaces([props.product]).get(props.product.id));
const valueOf = (attribute) => [attributeValue(attribute), attributeUnit(attribute)].filter(Boolean).join(' ');
const line = computed(() => factsLine(places.value.filter(Boolean).map(valueOf)));
const condition = computed(() => (props.product.condition ? t(`condition.${props.product.condition}`, props.product.condition) : ''));
const { formatPrice, priceFrom } = usePrice();
const discount = computed(() => Number(props.product.compare_at_price) > Number(props.product.price));
// A card standing for one offer that can be bought puts it into the cart (decision of 2026-12-17); a card standing for
// several says to choose one on the product's page, and a sold-out one stays a way to its page. The rest of the card is
// one link: its name, stretched over the card, so the button is not inside a link.
const buyable = computed(() => props.product.offers === 1 && props.product.variant_id && props.product.stock_status !== 'out_of_stock');
const cta = computed(() => (props.product.offers > 1 ? t('cart.choose') : t('viewProduct')));
</script>
<template>
    <div v-card-reveal class="product-card-link" data-transition-scope>
        <article class="product-card" :class="{ 'product-card--list': view === 'list' }">
            <div class="product-card__media" data-transition-photo><ProductVisual :product="product" :title="title" :view="view" /><span v-if="condition && view === 'grid'" :class="['condition-mark', `condition-mark--${product.condition}`]">{{ condition }}</span></div>
            <div class="product-card__body">
                <div class="product-card__intro"><div class="product-card__meta"><p>{{ product.brand || categoryName(product.category) || t('tech') }}</p><span v-if="condition && view === 'list'" :class="['condition-mark', `condition-mark--${product.condition}`]">{{ condition }}</span><span :class="`stock stock--${product.stock_status}`">{{ t(`stock.${product.stock_status}`, product.stock_status) }}</span></div><h2><Link :href="product.url || `/products/${product.slug}`" class="product-card__link" :title="title" prefetch data-hover-intent>{{ title }}</Link></h2></div>
                <ul class="product-card__specs" :aria-hidden="line ? undefined : true">
                    <li v-for="(attribute, place) in places" :key="attribute ? attribute.key || attribute.label : place" :aria-hidden="attribute ? undefined : true">
                        <template v-if="attribute"><span :title="attributeLabel(attribute)"><span>{{ attributeLabel(attribute) }}</span></span><strong :title="valueOf(attribute)">{{ valueOf(attribute) }}</strong></template>
                    </li>
                </ul>
                <p v-if="line && view === 'list'" class="product-card__line">{{ line }}</p>
                <div class="product-card__bottom">
                    <div class="product-card__price"><strong><small v-if="priceFrom(product)" class="price-from">{{ priceFrom(product) }}</small> {{ formatPrice(product.price, product.currency) }}</strong><del v-if="discount">{{ formatPrice(product.compare_at_price, product.currency) }}</del><span v-if="product.own_price" class="own-price">{{ t('account.yourPrice') }}</span></div>
                    <CartAdd v-if="buyable" :variant-id="product.variant_id" look="card" />
                    <span v-else class="product-card__cta" aria-hidden="true">{{ cta }}<svg viewBox="0 0 20 20" aria-hidden="true"><path d="M3 10h13m-5-5 5 5-5 5" /></svg></span>
                </div>
            </div>
        </article>
    </div>
</template>
