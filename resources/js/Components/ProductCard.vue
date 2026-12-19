<script setup>
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import ProductVisual from './ProductVisual.vue';
import CartAdd from './Cart/CartAdd.vue';
import { useI18n } from '../i18n';
import { usePrice } from '../price';
import { cardAttributes } from '../attributeGroups';
import { vCardReveal } from '../cardReveal';
const props = defineProps({ product: { type: Object, required: true }, view: { type: String, default: 'grid' } });
const { t, categoryName, translatedText, attributeLabel, attributeValue, attributeUnit } = useI18n();
const title = computed(() => translatedText(props.product.translations, 'title') || props.product.title);
const highlights = computed(() => cardAttributes(props.product.attributes || [], props.product.card_keys || []).slice(0, 4));
const { formatPrice, priceFrom } = usePrice();
const discount = computed(() => props.product.price !== null && Number(props.product.compare_at_price) > Number(props.product.price));
// A card standing for one offer that can be bought puts it into the cart (decision of 2026-12-17); a card standing for
// several says to choose one on the product's page, and a sold-out one stays a way to its page. The rest of the card is
// one link: its name, stretched over the card, so the button is not inside a link.
const buyable = computed(() => props.product.offers === 1 && props.product.variant_id && props.product.stock_status !== 'out_of_stock');
const cta = computed(() => (props.product.offers > 1 ? t('cart.choose') : t('viewProduct')));
</script>
<template>
    <div v-card-reveal class="product-card-link" data-transition-scope>
        <article class="product-card" :class="{ 'product-card--list': view === 'list' }">
            <div class="product-card__media" data-transition-photo><ProductVisual :product="product" :title="title" /><span v-if="product.condition" class="product-card__condition">{{ t(`condition.${product.condition}`, product.condition) }}</span></div>
            <div class="product-card__body">
                <div class="product-card__intro"><div class="product-card__meta"><p>{{ product.brand || categoryName(product.category) || t('tech') }}</p><span :class="`stock stock--${product.stock_status}`">{{ t(`stock.${product.stock_status}`, product.stock_status) }}</span></div><h2><Link :href="product.url || `/products/${product.slug}`" class="product-card__link" prefetch>{{ title }}</Link></h2></div>
                <ul v-if="highlights.length" class="product-card__specs"><li v-for="attribute in highlights" :key="attribute.key || attribute.label"><span>{{ attributeLabel(attribute) }}</span><strong>{{ attributeValue(attribute) }}<template v-if="attributeUnit(attribute)"> {{ attributeUnit(attribute) }}</template></strong></li></ul>
                <div class="product-card__bottom">
                    <div class="product-card__price"><strong><small v-if="priceFrom(product)" class="price-from">{{ priceFrom(product) }}</small> {{ formatPrice(product.price, product.currency) }}</strong><del v-if="discount">{{ formatPrice(product.compare_at_price, product.currency) }}</del><span v-if="product.own_price" class="own-price">{{ t('account.yourPrice') }}</span></div>
                    <CartAdd v-if="buyable" :variant-id="product.variant_id" look="card" />
                    <span v-else class="product-card__cta" aria-hidden="true">{{ cta }}<svg viewBox="0 0 20 20" aria-hidden="true"><path d="M3 10h13m-5-5 5 5-5 5" /></svg></span>
                </div>
            </div>
        </article>
    </div>
</template>
