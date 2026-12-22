<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import AccountLink from '../../Components/AccountLink.vue';
import StoreContacts from '../../Components/StoreContacts.vue';
import StoreMasthead from '../../Components/StoreMasthead.vue';
import CartAdd from '../../Components/Cart/CartAdd.vue';
import ProductGallery from '../../Components/ProductGallery.vue';
import { useI18n } from '../../i18n';
import { groupAttributeBlocks, orderedAttributes } from '../../attributeGroups';
import { backToCatalog } from '../../navigationTransitions';
import { contactHref } from '../../shopHours';
import '../../../css/product.css';

const props = defineProps({ product: { type: Object, required: true } });
const { locale, localeTag, t, categoryName, translatedText, attributeLabel, attributeValue, attributeUnit, attributeGroupName, variantText, countryName } = useI18n();
const requestedVariant = props.product.variants.findIndex((item) => item.id === props.product.selected_variant_id);
const selectedVariant = ref(requestedVariant >= 0 ? requestedVariant : Math.max(0, props.product.variants.findIndex((item) => item.is_default)));
const productCopy = {
    uk: {
        back: 'До каталогу', details: 'Дані товару', specifications: 'Характеристики', description: 'Про товар',
        model: 'Модель', category: 'Категорія', type: 'Тип', country: 'Країна бренду', color: 'Колір',
        condition: 'Стан', warranty: 'Гарантія', months: 'міс.', quantity: 'Кількість',
        configuration: 'Комплектація', baseConfiguration: 'Базова комплектація', highlights: 'Коротко про головне', allSpecs: 'Усі характеристики',
        onPage: 'На цій сторінці', skip: 'До інформації про товар', choose: 'Оберіть', pieces: 'шт.',
    },
    cs: {
        back: 'Zpět do katalogu', details: 'Údaje o produktu', specifications: 'Specifikace', description: 'O produktu',
        model: 'Model', category: 'Kategorie', type: 'Typ', country: 'Země značky', color: 'Barva',
        condition: 'Stav', warranty: 'Záruka', months: 'měs.', quantity: 'Množství',
        configuration: 'Konfigurace', baseConfiguration: 'Základní konfigurace', highlights: 'To nejdůležitější', allSpecs: 'Všechny specifikace',
        onPage: 'Na této stránce', skip: 'Přejít k informacím o produktu', choose: 'Vyberte si', pieces: 'ks',
    },
    en: {
        back: 'Back to catalog', details: 'Product details', specifications: 'Specifications', description: 'About this product',
        model: 'Model', category: 'Category', type: 'Type', country: 'Brand country', color: 'Color',
        condition: 'Condition', warranty: 'Warranty', months: 'months', quantity: 'Quantity',
        configuration: 'Configuration', baseConfiguration: 'Base configuration', highlights: 'At a glance', allSpecs: 'All specifications',
        onPage: 'On this page', skip: 'Skip to product information', choose: 'Choose one', pieces: 'pcs',
    },
};
const copy = computed(() => productCopy[locale.value] || productCopy.en);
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
// The default configuration has no name of its own: it is named in the visitor's language;
// any other name and the colour are a card's own words, translated like its title.
const variantName = (item) => (item?.is_base_configuration ? copy.value.baseConfiguration : variantText(item, 'name'));
const color = computed(() => variantText(variant.value, 'color'));
const paragraphs = computed(() => (description.value || '').split(/\n\s*\n/).filter((part) => part.trim()));
const conditionWord = (item) => (item?.condition ? t(`condition.${item.condition}`, item.condition) : null);
const conditionLabel = computed(() => conditionWord(variant.value));
// Whose photos an offer shows is the server's answer (`media_variant_id`: its own, the shared ones, or those of the
// configuration standing for the model), so an offer split off for another condition never shows an empty gallery.
const photoSource = computed(() => variant.value?.media_variant_id ?? null);
const gallery = computed(() => props.product.media.filter((media) => (media.variant_id ?? null) === photoSource.value));
const hasValue = (value) => value !== null && value !== undefined && value !== '';
// What tells the offers apart (decision of 2026-12-14): the condition always; the name and the colour, and up to two
// of their own characteristics in the page's order, only where the offers shown differ in them.
const ownName = (item) => (item.is_base_configuration ? null : variantText(item, 'name'));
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
const attributeBlocks = computed(() => groupAttributeBlocks(allAttributes.value));
// The most important ones, unless they are all there is: the same rows would stand right below.
const HIGHLIGHTS = 4;
const highlights = computed(() => {
    if (allAttributes.value.length <= HIGHLIGHTS) return [];
    const core = ['cpu', 'processor', 'gpu', 'graphics', 'ram', 'memory', 'storage', 'display'];
    const rank = (item) => core.includes(item.key) ? core.indexOf(item.key) : core.length;
    return orderedAttributes([...allAttributes.value].sort((a, b) => rank(a) - rank(b)).slice(0, HIGHLIGHTS));
});
// The SKU and the warranty stand beside the price, and are not repeated here; nor is a code that is one of the others.
const facts = computed(() => [
    [copy.value.model, variant.value?.codes.model], ['MPN', variant.value?.codes.mpn], ['GTIN', variant.value?.codes.gtin],
    [copy.value.category, categoryName(props.product.category)], [copy.value.type, t(`types.${props.product.type}`, props.product.type)],
    [copy.value.color, color.value], [copy.value.condition, conditionLabel.value],
    [copy.value.quantity, variant.value?.quantity],
    [copy.value.country, countryName(props.product.brand)],
].filter(([, value]) => hasValue(value)));
const hasDiscount = computed(() => hasValue(variant.value?.price) && Number(variant.value?.compare_at_price) > Number(variant.value.price));
// Every offer the page lists has a price (decision of 2026-12-19): a product without one has no page.
const formatPrice = (value, currency) => {
    try {
        return new Intl.NumberFormat(localeTag.value, { style: 'currency', currency: currency || 'CZK', maximumFractionDigits: 0 }).format(value);
    } catch {
        return `${new Intl.NumberFormat(localeTag.value).format(value)} ${currency || 'CZK'}`;
    }
};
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
                <h1>{{ title }}</h1>
                <div class="product-show__badges">
                    <span :class="['stock', `stock--${variant?.stock_status || 'unknown'}`]">{{ t(`stock.${variant?.stock_status || 'unknown'}`) }}</span>
                    <span v-if="conditionLabel" class="product-show__condition">{{ conditionLabel }}</span>
                    <span v-if="color" class="product-show__color">{{ color }}</span>
                </div>
            </header>
            <ProductGallery :key="`${product.id}-${photoSource ?? 'shared'}`" class="product-show__gallery" :media="gallery" :title="title" />
            <div id="product-information" class="product-show__information" tabindex="-1">
                <section class="product-show__offer" :aria-label="copy.configuration">
                    <div class="product-show__price"><span>{{ t('price') }}</span><div><strong>{{ formatPrice(variant?.price ?? null, variant?.currency) }}</strong><del v-if="hasDiscount">{{ formatPrice(variant.compare_at_price, variant.currency) }}</del><span v-if="variant?.own_price" class="own-price">{{ t('account.yourPrice') }}</span></div></div>
                    <fieldset v-if="product.variants.length > 1" class="product-show__variant-picker">
                        <legend>{{ copy.choose }}</legend>
                        <label v-for="(item, index) in product.variants" :key="item.id" :class="{ active: selectedVariant === index }">
                            <input v-model="selectedVariant" type="radio" name="product-variant" :value="index" @change="selectVariant" />
                            <span class="product-show__variant-words"><span>
                                <b v-if="offerWords[item.id].condition">{{ offerWords[item.id].condition }}</b>
                                <span v-for="(name, place) in offerWords[item.id].names" :key="place">{{ name }}</span>
                                <span v-for="detail in offerWords[item.id].characteristics" :key="detail.key"><i>{{ detail.label }}</i> {{ detail.value }}</span>
                            </span></span>
                            <span v-if="item.quantity > 0" class="product-show__variant-stock">{{ item.quantity }} {{ copy.pieces }}</span>
                            <strong class="product-show__variant-price">{{ formatPrice(item.price ?? null, item.currency) }}</strong>
                            <span class="product-show__variant-check" aria-hidden="true">✓</span>
                        </label>
                    </fieldset>
                    <div v-else-if="variantName(variant)" class="product-show__configuration"><span>{{ copy.configuration }}</span><strong>{{ variantName(variant) }}</strong></div>
                    <div v-if="variant?.sku || variant?.warranty_months" class="product-show__offer-meta"><span v-if="variant?.sku">SKU <b>{{ variant.sku }}</b></span><span v-if="variant?.warranty_months">{{ copy.warranty }} <b>{{ variant.warranty_months }} {{ copy.months }}</b></span></div>
                    <!-- The chosen offer into the cart (decision of 2026-12-17); a sold-out one has no button. -->
                    <CartAdd v-if="variant && variant.stock_status !== 'out_of_stock'" :key="variant.id" :variant-id="variant.id" look="page" />
                </section>
                <section v-if="highlights.length" class="product-show__highlights" :aria-label="copy.highlights">
                    <div class="product-show__section-heading"><h2>{{ copy.highlights }}</h2><button type="button" @click="jumpTo('product-specifications')">{{ copy.allSpecs }} <span aria-hidden="true">↗</span></button></div>
                    <dl><div v-for="attribute in highlights" :key="attribute.key"><dt>{{ attributeLabel(attribute) }}</dt><dd>{{ attributeValue(attribute) }}<small v-if="attributeUnit(attribute)"> {{ attributeUnit(attribute) }}</small></dd></div></dl>
                </section>
                <div v-if="channels.length" class="product-show__contact">
                    <p>{{ t('contact.ask') }}</p>
                    <div class="product-show__contact-links">
                        <a v-for="(channel, index) in channels" :key="channel.kind" :href="writeTo(channel)" :class="{ primary: index === 0 }"
                            :target="channel.kind === 'telegram' || channel.kind === 'whatsapp' ? '_blank' : undefined" rel="noopener">{{ t(`contact.by.${channel.kind}`) }}</a>
                    </div>
                </div>
                <nav v-if="[description, allAttributes.length, facts.length].filter(Boolean).length > 1" class="product-show__section-nav" :aria-label="copy.onPage">
                    <button v-if="description" type="button" @click="jumpTo('product-description')">{{ copy.description }} <span aria-hidden="true">↓</span></button>
                    <button v-if="allAttributes.length" type="button" @click="jumpTo('product-specifications')">{{ copy.specifications }} <span aria-hidden="true">↓</span></button>
                    <button v-if="facts.length" type="button" @click="jumpTo('product-details')">{{ copy.details }} <span aria-hidden="true">↓</span></button>
                </nav>
                <section v-if="description" id="product-description" class="product-show__section" tabindex="-1">
                    <div class="product-show__section-heading"><h2>{{ copy.description }}</h2></div>
                    <div class="product-show__description"><p v-for="(paragraph, index) in paragraphs" :key="index">{{ paragraph }}</p></div>
                </section>
                <section v-if="allAttributes.length" id="product-specifications" class="product-show__section" tabindex="-1">
                    <div class="product-show__section-heading"><h2>{{ copy.specifications }}</h2><span class="product-show__attribute-count">{{ allAttributes.length }}</span></div>
                    <div v-for="block in attributeBlocks" :key="block.key" class="product-show__spec-group" :role="block.group ? 'group' : undefined" :aria-labelledby="block.group ? `product-specs-${block.key}` : undefined">
                        <h3 v-if="block.group" :id="`product-specs-${block.key}`">{{ attributeGroupName(block.group) }}</h3>
                        <dl class="product-show__specs"><div v-for="attribute in block.attributes" :key="attribute.key"><dt>{{ attributeLabel(attribute) }}</dt><dd>{{ attributeValue(attribute) }}<small v-if="attributeUnit(attribute)"> {{ attributeUnit(attribute) }}</small></dd></div></dl>
                    </div>
                </section>
                <section v-if="facts.length" id="product-details" class="product-show__section" tabindex="-1">
                    <div class="product-show__section-heading"><h2>{{ copy.details }}</h2></div>
                    <dl class="product-show__specs"><div v-for="[label, value] in facts" :key="label"><dt>{{ label }}</dt><dd>{{ value }}</dd></div></dl>
                </section>
            </div>
        </div>
        <StoreContacts />
        <footer class="catalog-footer"><Link href="/catalog">{{ copy.back }} <span aria-hidden="true">↗</span></Link><AccountLink /></footer>
    </main>
</template>
