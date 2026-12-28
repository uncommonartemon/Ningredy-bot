<script setup>
import { computed, ref } from 'vue';
import FilterSection from './FilterSection.vue';
import { useI18n } from '../i18n';
import { foldedOptions, waitingOptions } from '../filterOptions';

// One section of checkboxes: a characteristic, or a column filter (brand, colour, availability)
// that brings its own title and option names.
const props = defineProps({ facet: { type: Object, required: true }, busy: { type: Boolean, default: false }, headingLevel: { type: Number, default: 3 }, title: { type: String, default: '' }, optionLabel: { type: Function, default: null }, openByDefault: { type: Boolean, default: false } });
const values = defineModel({ type: Array, required: true });
const emit = defineEmits(['apply']);
const { t, productCount, moreCount, facetLabel, facetOptionLabel } = useI18n();
const heading = computed(() => props.title || facetLabel(props.facet));
const optionName = (option) => props.optionLabel ? props.optionLabel(option) : facetOptionLabel(option);
const selected = (value) => values.value?.includes(value) || false;
const unavailable = (option) => !selected(option.value) && Number(option.count) === 0;
const countHint = (count) => props.busy ? t('updatingFilters') : `${t('afterFilterChange')}: ${productCount(count ?? 0)}`;
// The control the visitor is on is never disabled: it would lose the focus, and the next key would go to the page. That holds
// while the list is being asked for (the panel's aria-busy says it) and when the answer leaves nothing behind the option.
const visited = ref(null);
const used = ref(null);
const choose = (option) => {
    visited.value = option.value;
    used.value = option.value;
    emit('apply');
};
const closedToChoice = (option) => unavailable(option) && ![visited.value, used.value].includes(option.value);
// Which options a folded section shows is decided in filterOptions.js. The one just unticked stays in its place as a ticked
// one does, until another is chosen: it can be ticked again.
const expanded = ref(false);
const closed = computed(() => foldedOptions(props.facet.options, (value) => selected(value) || value === used.value, unavailable));
const folded = computed(() => waitingOptions(props.facet.options, closed.value, unavailable));
const shown = computed(() => (expanded.value && folded.value > 0 ? props.facet.options : closed.value));
</script>

<template>
    <FilterSection :title="heading" :open-by-default="openByDefault" :selected-count="values?.length || 0" :selection-key="JSON.stringify(values || [])" :heading-level="headingLevel">
        <label v-for="option in shown" :key="option.value" class="check-row" :class="{ 'filter-option--unavailable': unavailable(option) }">
            <input v-model="values" type="checkbox" :value="option.value" :disabled="closedToChoice(option)" @focus="visited = option.value" @change="choose(option)" />
            <span><i v-if="option.dot" class="colour-dot" :style="{ backgroundColor: option.dot }" aria-hidden="true" />{{ optionName(option) }}</span>
            <small v-if="!selected(option.value)" :aria-label="countHint(option.count)" :title="countHint(option.count)">({{ busy ? '…' : (option.count ?? 0) }})</small>
        </label>
        <button v-if="folded > 0" type="button" class="filter-more" :aria-expanded="expanded" @click="expanded = !expanded">
            {{ expanded ? t('showLess') : moreCount(folded) }}<svg viewBox="0 0 20 20" aria-hidden="true"><path :d="expanded ? 'm5 12.5 5-5 5 5' : 'm5 7.5 5 5 5-5'" /></svg>
        </button>
    </FilterSection>
</template>
