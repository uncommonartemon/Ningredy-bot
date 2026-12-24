<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import BuyBar from '../../Components/BuyBar.vue';
import StoreFooter from '../../Components/StoreFooter.vue';
import StoreMasthead from '../../Components/StoreMasthead.vue';
import CartAdd from '../../Components/Cart/CartAdd.vue';
import ProductCard from '../../Components/ProductCard.vue';
import ProductGallery from '../../Components/ProductGallery.vue';
import ProductName from '../../Components/ProductName.vue';
import { useI18n } from '../../i18n';
import { importantAttributes, orderedAttributes, specificationBlocks, tellingName } from '../../attributeGroups';
import { factPlaces } from '../../cardFacts';
import { barInReach, NARROW_BAR, watchGoneAbove } from '../../goneAbove';
import { backToCatalog } from '../../navigationTransitions';
import { contactHref } from '../../shopHours';
import '../../../css/product.css';

const props = defineProps({
    product: { type: Object, required: true },
    // Which characteristics matter for this kind of thing, in their order: the card's own and the form of its category.
    facts: { type: Object, default: () => ({ card: [], form: [] }) },
    // What the shop says itself about VAT, conditions and delivery; a place it has not filled is not on the page.
    buyer: { type: Object, default: () => ({}) },
    // Whether the kind has other goods in stock to offer in place of a sold-out one.
    similar: { type: Boolean, default: false },
    // Up to four other products of the kind that can be bought, nearest in price, as the catalog's own cards.
    more: { type: Array, default: () => [] },
});
const { localeTag, t, categoryName, translatedText, attributeLabel, attributeValue, attributeUnit, attributeGroupName, variantText, countryName, shopText, stockLine } = useI18n();
const requestedVariant = props.product.variants.findIndex((item) => item.id === props.product.selected_variant_id);
const selectedVariant = ref(requestedVariant >= 0 ? requestedVariant : Math.max(0, props.product.variants.findIndex((item) => item.is_default)));
const copy = computed(() => t('product'));
const variant = computed(() => props.product.variants[selectedVariant.value] || null);
// The visitor's language from the variant or the product, then the main shop language
// from either, then the English source.
const title = computed(() => translatedText([variant.value?.translations, props.product.translations], 'title') || props.product.title);
// The ways to reach the shop about this product (decision of 2026-11-29); none while the shop has set no contacts.
const page = usePage();
const channels = computed(() => page.props.shop?.channels || []);
// Of a product with several offers, the message names the one chosen: its condition and its price (decision of 2026-12-14).
const chosenOffer = () => (props.product.variants.length > 1 && variant.value
    ? ` — ${[conditionWord(variant.value), formatPrice(variant.value.price ?? null, variant.value.currency)].filter(Boolean).join(', ')}` : '');
const writeTo = (channel) => contactHref(channel,
    `${t('contact.interest')} ${title.value}${variant.value?.sku ? ` (${variant.value.sku})` : ''}${chosenOffer()} — ${window.location.href}`, title.value);
const description = computed(() => translatedText([variant.value?.translations, props.product.translations], 'description') || props.product.description);
// A single offer's name, where it says more than «base» or the colour (decision of 2026-12-23); a card's own words,
// translated like its title.
const variantName = computed(() => (props.product.variants.length > 1 ? null
    : tellingName(variant.value, { name: variantText(variant.value, 'name'), color: color.value })));
const color = computed(() => variantText(variant.value, 'color'));
const paragraphs = computed(() => (description.value || '').split(/\n\s*\n/).filter((part) => part.trim()));
const conditionWord = (item) => (item?.condition ? t(`condition.${item.condition}`, item.condition) : null);
const conditionLabel = computed(() => conditionWord(variant.value));
const conditionMeans = computed(() => shopText(props.buyer?.conditions?.[variant.value?.condition]));
const delivery = computed(() => shopText(props.buyer?.delivery));
const buyable = computed(() => Boolean(variant.value) && variant.value.stock_status !== 'out_of_stock');
// The goods of the same kind that can be bought: the catalog with «in stock» ticked.
const similarHref = computed(() => (props.similar && props.product.category
    ? `/catalog?category=${encodeURIComponent(props.product.category.slug)}&stock[]=in_stock` : null));
const kindName = computed(() => categoryName(props.product.category));
const moreFacts = computed(() => factPlaces(props.more));
// The product in a few letters, for the line that keeps the price in reach.
const shortName = computed(() => {
    const { brand, model } = props.product;
    if (!model) return title.value;

    return brand?.name && !model.toLowerCase().startsWith(brand.name.toLowerCase()) ? `${brand.name} ${model}` : model;
});
// Whose photos an offer shows is the server's answer (`media_variant_id`: its own, the shared ones, or those of the
// configuration standing for the model), so an offer split off for another condition never shows an empty gallery.
const photoSource = computed(() => variant.value?.media_variant_id ?? null);
const gallery = computed(() => props.product.media.filter((media) => (media.variant_id ?? null) === photoSource.value));
const hasValue = (value) => value !== null && value !== undefined && value !== '';
// What tells the offers apart (decision of 2026-12-14): the condition always; the name and the colour, and up to two
// of their own characteristics in the page's order, only where the offers shown differ in them.
const ownName = (item) => tellingName(item, { name: variantText(item, 'name'), color: variantText(item, 'color') });
const characteristic = (item, key) => {
    const attribute = item.attributes.find((one) => one.key === key);
    const value = attribute ? attributeValue(attribute) : null;
    // A value never leaves its unit at the start of the next line.
    return hasValue(value) ? { key, label: attributeLabel(attribute), value: [value, attributeUnit(attribute)].filter(Boolean).join('\u00a0') } : null;
};
const offerWords = computed(() => {
    const offers = props.product.variants;
    if (offers.length < 2) return {};
    const differ = (read) => new Set(offers.map((item) => read(item) ?? '')).size > 1;
    const showName = differ(ownName);
    const showColor = differ((item) => variantText(item, 'color'));
    const names = (item) => [showName ? ownName(item) : null, showColor ? variantText(item, 'color') : null].filter(Boolean);
    const own = [...new Map(offers.flatMap((item) => item.attributes).map((attribute) => [attribute.key, attribute])).values()];
    const differing = orderedAttributes(own).map((attribute) => attribute.key).filter((key) => differ((item) => characteristic(item, key)?.value));
    // A code the page says from a column tells offers apart only when nothing else does.
    const said = new Set(offers.flatMap((item) => item.said || []));
    const telling = differing.filter((key) => !said.has(key));
    const alike = new Set(offers.map((item) => [conditionWord(item), ...names(item)].join())).size < offers.length;
    const keys = (telling.length || !alike ? telling : differing).slice(0, 2);
    return Object.fromEntries(offers.map((item) => [item.id, {
        condition: conditionWord(item),
        names: names(item),
        characteristics: keys.map((key) => characteristic(item, key)).filter(Boolean),
    }]));
});
// A fact is said once on the page (decision of 2026-12-18): what the offer chosen says from the shop's own columns -
// the brand, the codes, the colour, the condition - is not listed among the characteristics. The server decides it.
const allAttributes = computed(() => {
    const values = [...props.product.attributes, ...(variant.value?.attributes || [])];
    const said = variant.value?.said || [];
    return [...new Map(values.map((item) => [item.key, item])).values()].filter((item) => !said.includes(item.key) && hasValue(attributeValue(item)));
});
const attributeBlocks = computed(() => specificationBlocks(allAttributes.value, props.facts?.form || [], { heading: attributeGroupName, label: attributeLabel }));
// The gathered rows are «other» only beside something they are other than.
const heading = (block) => (block.group ? attributeGroupName(block.group) : attributeBlocks.value.length > 1 ? copy.value.otherSpecs : null);
const highlights = computed(() => importantAttributes(allAttributes.value, props.facts || {}));
// The SKU, the warranty, the condition, the colour and how many there are stand beside the price, and are not repeated
// here; nor is a code that is one of the others.
const details = computed(() => [
    [copy.value.model, variant.value?.codes.model], ['MPN', variant.value?.codes.mpn], ['GTIN', variant.value?.codes.gtin],
    [copy.value.category, categoryName(props.product.category)], [copy.value.type, t(`types.${props.product.type}`, props.product.type)],
    [copy.value.country, countryName(props.product.brand)],
].filter(([, value]) => hasValue(value)));
// The colour is said once: by the offers to choose from where it tells them apart, else in the line under the price.
const ownColor = computed(() => (offerWords.value[variant.value?.id]?.names.includes(color.value) ? null : color.value));
const hasDiscount = computed(() => hasValue(variant.value?.price) && Number(variant.value?.compare_at_price) > Number(variant.value.price));
// Every offer the page lists has a price (decision of 2026-12-19): a product without one has no page.
const formatPrice = (value, currency) => {
    try {
        return new Intl.NumberFormat(localeTag.value, { style: 'currency', currency: currency || 'CZK', maximumFractionDigits: 0 }).format(value);
    } catch {
        return `${new Intl.NumberFormat(localeTag.value).format(value)} ${currency || 'CZK'}`;
    }
};
const priceText = computed(() => formatPrice(variant.value?.price ?? null, variant.value?.currency));
// The price and the button stay in reach (decision of 2026-12-23): the bar says both whenever the button is off the
// screen of a narrow window, and once the price has gone up as well on a wide one (`barInReach`).
const priceBlock = ref(null);
const buyBlock = ref(null);
const away = reactive({ price: false, button: false, narrow: false });
const barShown = computed(() => barInReach({ narrow: away.narrow, priceGone: away.price, buttonAway: away.button }));
let observer;
let stopWatchingPrice;
let narrowWindow;
const readWindow = () => { away.narrow = narrowWindow.matches; };
onMounted(() => {
    narrowWindow = window.matchMedia(NARROW_BAR);
    readWindow();
    narrowWindow.addEventListener('change', readWindow);
    stopWatchingPrice = watchGoneAbove(priceBlock.value, (gone) => { away.price = gone; });
    observer = new IntersectionObserver((entries) => { away.button = !entries.at(-1).isIntersecting; });
    observer.observe(buyBlock.value);
});
onBeforeUnmount(() => {
    stopWatchingPrice?.();
    observer?.disconnect();
    narrowWindow?.removeEventListener('change', readWindow);
});
const selectVariant = () => {
    const url = new URL(window.location.href);
    url.searchParams.set('variant', variant.value.id);
    router.replace({
        url: `${url.pathname}${url.search}${url.hash}`, preserveState: true, preserveScroll: true,
        props: (page) => ({ ...page, product: { ...page.product, selected_variant_id: variant.value.id } }),
    });
};
watch(() => [props.product.id, props.product.selected_variant_id], () => {
    const index = props.product.variants.findIndex((item) => item.id === props.product.selected_variant_id);
    selectedVariant.value = index >= 0 ? index : Math.max(0, props.product.variants.findIndex((item) => item.is_default));
});
const goBack = () => {
    const navigation = window.navigation;
    const previous = navigation?.entries().find((entry) => entry.index === navigation.currentEntry?.index - 1);
    const url = previous?.url ? new URL(previous.url) : null;
    if (url?.origin === window.location.origin && url.pathname === '/catalog') backToCatalog();
    else router.visit('/catalog');
};
const jumpTo = (id) => {
    const section = document.getElementById(id);
    section?.focus({ preventScroll: true });
    section?.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth', block: 'start' });
};
</script>

<template>
    <Head :title="title" />
    <main class="catalog-page product-show">
        <a class="skip-link" href="#product-information">{{ copy.skip }}</a>
        <StoreMasthead />
        <nav class="product-show__breadcrumb" :aria-label="t('navigation')">
            <button type="button" @click="goBack"><span aria-hidden="true">←</span> {{ copy.back }}</button>
            <template v-if="product.category"><span aria-hidden="true">/</span><Link :href="`/catalog?category=${encodeURIComponent(product.category.slug)}`">{{ categoryName(product.category) }}</Link></template>
            <template v-if="product.model"><span aria-hidden="true">/</span><span class="product-show__breadcrumb-model">{{ product.model }}</span></template>
        </nav>
        <div class="product-show__layout">
            <header class="product-show__intro">
                <p class="product-show__eyebrow">{{ product.brand?.name || categoryName(product.category) }}</p>
                <ProductName :name="title" />
            </header>
            <!-- One panel on a wide window; on a narrow one its price comes before the photo and the rest after it. -->
            <section ref="priceBlock" class="product-show__pricing" :aria-label="t('price')">
                <div class="product-show__state">
                    <p v-if="conditionLabel" class="product-show__condition">{{ copy.condition }}: <span :class="['condition-mark', `condition-mark--${variant.condition}`]">{{ conditionLabel }}</span></p>
                    <span :class="['stock', `stock--${variant?.stock_status || 'unknown'}`]">{{ stockLine(variant?.stock_status, variant?.quantity) }}</span>
                    <p v-if="conditionLabel && conditionMeans" class="product-show__means">{{ conditionMeans }}</p>
                </div>
                <div class="product-show__price"><div><strong>{{ priceText }}</strong><del v-if="hasDiscount">{{ formatPrice(variant.compare_at_price, variant.currency) }}</del><span v-if="variant?.own_price" class="own-price">{{ t('account.yourPrice') }}</span></div><small v-if="buyer?.vat">{{ copy.vat[buyer.vat] }}</small></div>
            </section>
            <ProductGallery :key="`${product.id}-${photoSource ?? 'shared'}`" class="product-show__gallery" :media="gallery" :title="title" />
            <div id="product-information" class="product-show__information" tabindex="-1">
                <section class="product-show__offer" :aria-label="copy.offer">
                    <fieldset v-if="product.variants.length > 1" class="product-show__variant-picker">
                        <legend>{{ copy.choose }}</legend>
                        <label v-for="(item, index) in product.variants" :key="item.id" :class="{ active: selectedVariant === index }">
                            <input v-model="selectedVariant" type="radio" name="product-variant" :value="index" @change="selectVariant" />
                            <span class="product-show__variant-words"><span>
                                <b v-if="offerWords[item.id].condition">{{ offerWords[item.id].condition }}</b>
                                <span v-for="(name, place) in offerWords[item.id].names" :key="place">{{ name }}</span>
                                <span v-for="detail in offerWords[item.id].characteristics" :key="detail.key"><i>{{ detail.label }}</i> {{ detail.value }}</span>
                            </span></span>
                            <span v-if="item.quantity > 0" class="product-show__variant-stock">{{ item.quantity }} {{ t('cart.pieces') }}</span>
                            <strong class="product-show__variant-price">{{ formatPrice(item.price ?? null, item.currency) }}</strong>
                            <span class="product-show__variant-check" aria-hidden="true">✓</span>
                        </label>
                    </fieldset>
                    <div v-if="variantName || ownColor || variant?.sku || variant?.warranty_months" class="product-show__offer-meta">
                        <span v-if="variantName">{{ copy.variant }} <b>{{ variantName }}</b></span><span v-if="ownColor">{{ copy.color }} <b>{{ ownColor }}</b></span>
                        <span v-if="variant?.sku">SKU <b>{{ variant.sku }}</b></span><span v-if="variant?.warranty_months">{{ copy.warranty }} <b>{{ variant.warranty_months }} {{ copy.months }}</b></span>
                    </div>
                    <!-- The chosen offer into the cart (decision of 2026-12-17); a sold-out one says so and leads to what can be bought. -->
                    <div ref="buyBlock" class="product-show__buy">
                        <CartAdd v-if="buyable" :key="variant.id" :variant-id="variant.id" look="page" />
                        <p v-else class="product-show__sold-out">{{ copy.soldOut }}<Link v-if="similarHref" :href="similarHref">{{ copy.similar.replace('{kind}', categoryName(product.category)) }} <span aria-hidden="true">→</span></Link></p>
                    </div>
                    <p v-if="delivery" class="product-show__delivery">{{ delivery }}</p>
                    <div v-if="channels.length" class="product-show__contact">
                        <p>{{ t('contact.ask') }}</p>
                        <div class="product-show__contact-links">
                            <a v-for="channel in channels" :key="channel.kind" :href="writeTo(channel)"
                                :target="channel.kind === 'telegram' || channel.kind === 'whatsapp' ? '_blank' : undefined" rel="noopener">{{ t(`contact.by.${channel.kind}`) }}</a>
                        </div>
                    </div>
                </section>
                <section v-if="highlights.length" class="product-show__highlights" :aria-label="copy.highlights">
                    <div class="product-show__section-heading"><h2>{{ copy.highlights }}</h2><button type="button" @click="jumpTo('product-specifications')">{{ copy.allSpecs }} <span aria-hidden="true">↗</span></button></div>
                    <dl><div v-for="attribute in highlights" :key="attribute.key"><dt>{{ attributeLabel(attribute) }}</dt><dd>{{ attributeValue(attribute) }}<small v-if="attributeUnit(attribute)"> {{ attributeUnit(attribute) }}</small></dd></div></dl>
                </section>
            </div>
        </div>
        <!-- The top of the page ends here, and the photos with it; what follows takes the whole width (decision of 2026-12-24). -->
        <nav v-if="[description, allAttributes.length, details.length].filter(Boolean).length > 1" class="product-show__section-nav" :aria-label="copy.onPage">
            <button v-if="description" type="button" @click="jumpTo('product-description')">{{ copy.description }} <span aria-hidden="true">↓</span></button>
            <button v-if="allAttributes.length" type="button" @click="jumpTo('product-specifications')">{{ copy.specifications }} <span aria-hidden="true">↓</span></button>
            <button v-if="details.length" type="button" @click="jumpTo('product-details')">{{ copy.details }} <span aria-hidden="true">↓</span></button>
        </nav>
        <div class="product-show__sections" :class="{ 'product-show__sections--beside': description && details.length }">
            <section v-if="description" id="product-description" class="product-show__section" tabindex="-1">
                <div class="product-show__section-heading"><h2>{{ copy.description }}</h2></div>
                <div class="product-show__description"><p v-for="(paragraph, index) in paragraphs" :key="index">{{ paragraph }}</p></div>
            </section>
            <section v-if="allAttributes.length" id="product-specifications" class="product-show__section" tabindex="-1">
                <div class="product-show__section-heading"><h2>{{ copy.specifications }}</h2><span class="product-show__attribute-count">{{ allAttributes.length }}</span></div>
                <div :class="['product-show__spec-groups', { 'product-show__spec-groups--single': attributeBlocks.length === 1 }]">
                    <div v-for="block in attributeBlocks" :key="block.key" class="product-show__spec-group" :role="heading(block) ? 'group' : undefined" :aria-labelledby="heading(block) ? `product-specs-${block.key}` : undefined">
                        <h3 v-if="heading(block)" :id="`product-specs-${block.key}`">{{ heading(block) }}</h3>
                        <dl class="product-show__specs"><div v-for="attribute in block.attributes" :key="attribute.key"><dt>{{ attributeLabel(attribute) }}</dt><dd>{{ attributeValue(attribute) }}<small v-if="attributeUnit(attribute)"> {{ attributeUnit(attribute) }}</small></dd></div></dl>
                    </div>
                </div>
            </section>
            <section v-if="details.length" id="product-details" class="product-show__section" tabindex="-1">
                <div class="product-show__section-heading"><h2>{{ copy.details }}</h2></div>
                <dl class="product-show__specs"><div v-for="[label, value] in details" :key="label"><dt>{{ label }}</dt><dd>{{ value }}</dd></div></dl>
            </section>
        </div>
        <section v-if="more.length" class="product-show__section product-show__more" aria-labelledby="product-more">
            <div class="product-show__section-heading">
                <h2 id="product-more">{{ copy.more.replace('{kind}', kindName) }}</h2>
                <Link :href="`/catalog?category=${encodeURIComponent(product.category.slug)}`">{{ copy.wholeKind }} <span aria-hidden="true">→</span></Link>
            </div>
            <div class="products-grid products-grid--four"><ProductCard v-for="item in more" :key="item.id" :product="item" :facts="moreFacts.get(item.id)" /></div>
        </section>
        <StoreFooter />
        <BuyBar v-if="buyable" :shown="barShown" :name="shortName" :condition="variant.condition" :condition-name="conditionLabel || ''" :price="priceText" :variant-id="variant.id" />
    </main>
</template>
