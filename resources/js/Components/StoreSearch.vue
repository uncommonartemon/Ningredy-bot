<script setup>
import { router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from '../i18n';
import { usePrice } from '../price';
import { useSearchLauncher } from '../searchLauncher';
import { rowPhoto } from '../smallPhotos';

// The storefront's one search (decision of 2026-12-23): it stands in the header, in the same place on every page.
// It works like a launcher - answers while typing, arrows to move, Enter opens the highlighted product or the whole
// list for the same words. On the catalog's own page the list itself is the answer: the page binds its words
// (v-model) and filters as they are typed, and nothing unfolds over it.
const props = defineProps({ modelValue: { type: String, default: null } });
const emit = defineEmits(['update:modelValue', 'submit']);
const { t, translatedText } = useI18n();
const { formatPrice, priceFrom } = usePrice();
const { query, items, total, open, busy, active, term, showList, move, close } = useSearchLauncher();
const input = ref(null);
const bound = computed(() => props.modelValue !== null);
const words = computed({
    get: () => (bound.value ? props.modelValue : query.value),
    set: (value) => { if (bound.value) emit('update:modelValue', value); else query.value = value; },
});

const titleOf = (item) => translatedText(item.translations, 'title') || item.title;
const openList = () => router.get('/catalog', term.value ? { search: term.value } : {});
const submit = () => {
    if (bound.value) {
        emit('submit');
        input.value?.blur(); // The keyboard of a phone leaves, and the list under it is seen.
        return;
    }
    const item = items.value[active.value];
    if (item) router.visit(item.url);
    else openList();
    close();
};
const clear = () => {
    words.value = '';
    input.value?.focus();
};

// "/" anywhere on the page puts the cursor here, unless the visitor is already typing.
const focusOnSlash = (event) => {
    if (event.key !== '/' || event.metaKey || event.ctrlKey || event.altKey) return;
    if (event.target.closest?.('input, textarea, select, [contenteditable="true"]')) return;
    event.preventDefault();
    input.value?.focus();
};
onMounted(() => window.addEventListener('keydown', focusOnSlash));
onBeforeUnmount(() => window.removeEventListener('keydown', focusOnSlash));
</script>

<template>
    <form class="store-search" role="search" @submit.prevent="submit" @focusout="(event) => !event.currentTarget.contains(event.relatedTarget) && close()">
        <label class="store-search__field">
            <span class="sr-only">{{ t('searchLabel') }}</span>
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6.5" /><path d="m15.5 15.5 5 5" /></svg>
            <input ref="input" v-model="words" type="search" autocomplete="off" spellcheck="false" maxlength="120" enterkeyhint="search"
                :placeholder="t('header.search')" :role="bound ? undefined : 'combobox'" :aria-autocomplete="bound ? undefined : 'list'" :aria-controls="bound ? undefined : 'store-search-results'"
                :aria-expanded="bound ? undefined : showList" :aria-activedescendant="!bound && active >= 0 ? `store-search-${active}` : undefined"
                @focus="open = true" @keydown.down.prevent="move(1)" @keydown.up.prevent="move(-1)" @keydown.esc="close" />
        </label>
        <button v-if="words" type="button" class="store-search__clear" :aria-label="t('header.clearSearch')" @click="clear"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m7 7 10 10M17 7 7 17" /></svg></button>
        <kbd v-else class="store-search__key" :title="t('header.searchHint')" aria-hidden="true">/</kbd>
        <div v-if="!bound" v-show="showList" id="store-search-results" class="store-search__results" role="listbox" :aria-label="t('searchLabel')" :aria-busy="busy">
            <p v-if="busy && !items.length" class="store-search__note" role="status">{{ t('header.searching') }}</p>
            <p v-else-if="!items.length" class="store-search__note" role="status">{{ t('header.searchNone') }}</p>
            <a v-for="(item, index) in items" :id="`store-search-${index}`" :key="item.id" :href="item.url" role="option" :aria-selected="index === active"
                class="store-search__item" :class="{ active: index === active }" @mouseenter="active = index" @click.prevent="router.visit(item.url)">
                <span class="store-search__thumb"><img v-if="item.image" :src="rowPhoto(item)" alt="" loading="lazy" decoding="async" /></span>
                <span class="store-search__name"><small>{{ item.brand }}</small>{{ titleOf(item) }}</span>
                <strong><small v-if="priceFrom(item)" class="price-from">{{ priceFrom(item) }}</small> {{ formatPrice(item.price, item.currency) }}</strong>
            </a>
            <!-- Not a submit button: Enter in the field would press it, and the highlighted product would not open. -->
            <button v-if="total > items.length" type="button" class="store-search__all" @mousedown.prevent @click="openList(); close();">{{ t('header.searchAll') }} ({{ total }})</button>
        </div>
    </form>
</template>
