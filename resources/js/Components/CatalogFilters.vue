<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import FilterSection from './FilterSection.vue';
import AttributeFilterSection from './AttributeFilterSection.vue';
import PriceRange from './PriceRange.vue';
import { useI18n } from '../i18n';
import { filterBlocks } from '../attributeGroups';
import { DRAWER } from '../catalogHistory';
const props = defineProps({ facets: { type: Object, required: true }, mobileOpen: { type: Boolean, default: false }, hasActive: { type: Boolean, default: false }, total: { type: Number, default: 0 }, busy: { type: Boolean, default: false } });
const model = defineModel({ type: Object, required: true });
const emit = defineEmits(['apply', 'reset', 'close']);
const { t, productCount, attributeGroupName, facetOptionLabel } = useI18n();
const panel = ref(null);
const isMobile = ref(false);
let viewport;
let previousFocus;
let previousOverflow;
let focusFrame;
const facetTitle = (facet) => t(`facets.${facet.key}`, facet.label);
// The server decides which sections there are and where each stands: the leading column filters
// (brand, availability) above the characteristics, the others (colour, type, country) below them.
const leadingColumns = computed(() => props.facets.columns.filter((facet) => facet.leading));
const trailingColumns = computed(() => props.facets.columns.filter((facet) => !facet.leading));
// The server orders the characteristics (the category's form first) and says which its form
// names: those stand open, the rest closed until asked for.
const attributeBlocks = computed(() => filterBlocks(props.facets.attributes.filter((facet) => facet.options?.length)));
const groupSelectedCount = (block) => block.attributes.reduce((total, facet) => total + (model.value.attributes[facet.key]?.length || 0), 0);
const groupSelectionKey = (block) => JSON.stringify(block.attributes.map((facet) => [facet.key, model.value.attributes[facet.key] || []]));
// States are the interface's own words; a colour or a brand's country comes with its translations.
const optionLabel = (key, option) => ['types', 'stock', 'condition'].includes(key) ? t(`${key}.${option.value}`, option.label) : facetOptionLabel(option);
const hasPrice = (value) => value !== '' && value !== null && value !== undefined;
const priceDraft = reactive({ min: model.value.min_price ?? '', max: model.value.max_price ?? '' });
const priceActive = computed(() => hasPrice(model.value.min_price) || hasPrice(model.value.max_price));
const priceDirty = computed(() => String(priceDraft.min ?? '') !== String(model.value.min_price ?? '') || String(priceDraft.max ?? '') !== String(model.value.max_price ?? ''));
const priceTitle = computed(() => props.facets.price.currency ? `${t('price')} · ${props.facets.price.currency}` : t('price'));
const priceForm = ref(null);
const priceButton = ref(null);
// Moves a typed price into the filters. Whatever is applied takes it along: a price typed and not sent is never dropped
// by the next tick, and the drawer's main button means everything chosen in the drawer. False: there was nothing to take,
// or the fields hold no price.
const takePrice = () => {
    if (!priceDirty.value || !priceForm.value?.checkValidity()) return false;
    let min = hasPrice(priceDraft.min) ? Number(priceDraft.min) : null;
    let max = hasPrice(priceDraft.max) ? Number(priceDraft.max) : null;
    if (min !== null && max !== null && min > max) [min, max] = [max, min];
    model.value.min_price = min;
    model.value.max_price = max;
    priceDraft.min = min ?? '';
    priceDraft.max = max ?? '';
    return true;
};
const applyPrice = () => { if (takePrice()) emit('apply'); };
const applyChoice = () => {
    takePrice();
    emit('apply');
};
const showResults = () => {
    if (takePrice()) emit('apply');
    else if (priceDirty.value && priceForm.value.getClientRects().length) {
        priceForm.value.reportValidity();
        return;
    }
    emit('close');
};
const clearPrice = () => {
    priceDraft.min = '';
    priceDraft.max = '';
    // The button leaves with what it cleared; the one beside it stays.
    priceButton.value?.focus({ preventScroll: true });
    if (!priceActive.value) return;
    model.value.min_price = null;
    model.value.max_price = null;
    emit('apply');
};
// The fields follow the price in force when it changes; an answer that leaves it as it was does not touch what is being typed.
const forgetPrice = () => {
    priceDraft.min = model.value.min_price ?? '';
    priceDraft.max = model.value.max_price ?? '';
};
watch(() => `${model.value.min_price ?? ''}|${model.value.max_price ?? ''}`, forgetPrice);
// The button leaves with what it cleared: the keyboard goes on from the panel's beginning.
const toStart = () => panel.value?.focus({ preventScroll: true });
const reset = () => {
    forgetPrice();
    toStart();
    emit('reset');
};
defineExpose({ forgetPrice, toStart });
const releaseFocus = () => {
    cancelAnimationFrame(focusFrame);
    if (previousOverflow !== undefined) document.body.style.overflow = previousOverflow;
    previousOverflow = undefined;
    if (previousFocus?.isConnected) previousFocus.focus();
    previousFocus = null;
};
const keydown = (event) => {
    if (!props.mobileOpen || !isMobile.value) return;
    if (event.key === 'Escape') { event.preventDefault(); emit('close'); return; }
    if (event.key !== 'Tab') return;
    const controls = [...panel.value.querySelectorAll('button, input, select, a[href], [tabindex="0"]')].filter((item) => !item.disabled && item.getClientRects().length);
    const first = controls[0];
    const last = controls.at(-1);
    if (!panel.value.contains(document.activeElement)) { event.preventDefault(); (event.shiftKey ? last : first)?.focus(); }
    else if (event.shiftKey && (document.activeElement === first || document.activeElement === panel.value)) { event.preventDefault(); last?.focus(); }
    else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); }
};
const resize = () => {
    isMobile.value = viewport.matches;
    if (!isMobile.value && props.mobileOpen) emit('close');
};
watch(() => props.mobileOpen, async (open) => {
    if (open && isMobile.value) {
        previousFocus = document.activeElement;
        previousOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        await nextTick();
        // Let the drawer become visible before moving focus into it.
        focusFrame = requestAnimationFrame(() => {
            focusFrame = requestAnimationFrame(() => {
                if (props.mobileOpen && isMobile.value) panel.value?.querySelector('.filters-close')?.focus();
            });
        });
    } else {
        releaseFocus();
        // Closed without applying: the drawer opens next time with the price in force, not with one that never was.
        if (!open) forgetPrice();
    }
});
onMounted(() => { viewport = window.matchMedia(DRAWER); resize(); viewport.addEventListener('change', resize); document.addEventListener('keydown', keydown); });
onBeforeUnmount(() => { viewport?.removeEventListener('change', resize); document.removeEventListener('keydown', keydown); releaseFocus(); });
</script>
<template>
    <div class="catalog-filters-root">
        <div v-if="mobileOpen && isMobile" class="filter-backdrop" aria-hidden="true" @click="$emit('close')" />
        <aside id="catalog-filters" ref="panel" class="filters-panel" :class="{ 'filters-panel--open': mobileOpen }" :role="mobileOpen && isMobile ? 'dialog' : undefined" :aria-modal="mobileOpen && isMobile ? true : undefined" :aria-busy="busy" aria-labelledby="filters-title" :inert="isMobile && !mobileOpen" tabindex="-1">
            <header><strong id="filters-title">{{ t('filters') }}</strong><button v-if="hasActive" type="button" class="filters-reset" @click="reset">{{ t('reset') }}</button><button type="button" class="filters-close" :aria-label="t('closeFilters')" @click="$emit('close')">×</button></header>
            <FilterSection :title="priceTitle" :open-by-default="true" :selected-count="priceActive ? 1 : 0">
                <form ref="priceForm" @submit.prevent="applyPrice">
                    <PriceRange v-model:min="priceDraft.min" v-model:max="priceDraft.max" :min-bound="facets.price.min" :max-bound="facets.price.max" @apply="applyPrice" />
                    <div class="price-fields">
                        <label><span>{{ t('from') }}</span><input v-model="priceDraft.min" type="number" min="0" step="any" inputmode="decimal" :placeholder="facets.price.min === null ? '0' : String(facets.price.min)" :aria-label="t('minimumPrice')" /></label>
                        <label><span>{{ t('to') }}</span><input v-model="priceDraft.max" type="number" min="0" step="any" inputmode="decimal" :placeholder="facets.price.max === null ? '—' : String(facets.price.max)" :aria-label="t('maximumPrice')" /></label>
                    </div>
                    <div class="price-actions"><button type="submit" ref="priceButton" class="filter-apply" :aria-disabled="!priceDirty">{{ t('apply') }}</button><button v-if="priceActive || priceDirty" type="button" class="filter-price-clear" @click="clearPrice">{{ t('clearPrice') }}</button></div>
                </form>
            </FilterSection>
            <AttributeFilterSection v-for="facet in leadingColumns" :key="facet.key" v-model="model[facet.key]" :facet="facet" :title="facetTitle(facet)" :option-label="(option) => optionLabel(facet.key, option)" :open-by-default="true" :busy="busy" @apply="applyChoice" />
            <template v-for="block in attributeBlocks" :key="block.key">
                <FilterSection v-if="block.group" class="filter-section--attribute-group" :title="attributeGroupName(block.group)" :open-by-default="block.attributes.some((facet) => facet.in_form)" :selected-count="groupSelectedCount(block)" :selected-label="t('selectedOptions')" :selection-key="groupSelectionKey(block)">
                    <AttributeFilterSection v-for="facet in block.attributes" :key="facet.key" v-model="model.attributes[facet.key]" :facet="facet" :open-by-default="facet.in_form" :busy="busy" :heading-level="4" @apply="applyChoice" />
                </FilterSection>
                <template v-else><AttributeFilterSection v-for="facet in block.attributes" :key="facet.key" v-model="model.attributes[facet.key]" :facet="facet" :open-by-default="facet.in_form" :busy="busy" @apply="applyChoice" /></template>
            </template>
            <AttributeFilterSection v-for="facet in trailingColumns" :key="facet.key" v-model="model[facet.key]" :facet="facet" :title="facetTitle(facet)" :option-label="(option) => optionLabel(facet.key, option)" :busy="busy" @apply="applyChoice" />
            <p class="filters-count-hint" role="status">{{ busy ? t('updatingFilters') : t('filterCountsHint') }}</p>
            <!-- A price not sent yet makes the number of another list: it is not said then. -->
            <footer class="filters-mobile-footer"><slot name="notice" /><button type="button" @click="showResults">{{ busy ? t('updating') : priceDirty ? t('showResults') : `${t('showResults')} · ${productCount(total)}` }}</button></footer>
        </aside>
    </div>
</template>
