<script setup>
import { Link, router } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import CategoryIcon from './CategoryIcon.vue';
import { useI18n } from '../i18n';
import { usePrice } from '../price';

// The header's way into the catalog (decision of 2026-12-23): one button, on every page, that unfolds what the shop
// sells - each kind with its number of products and its lowest price. It is a real link to the catalog: a middle click,
// and a page without categories, open the catalog itself.
const props = defineProps({ kinds: { type: Array, default: () => [] }, products: { type: Number, default: 0 }, current: { type: Boolean, default: false } });
const emit = defineEmits(['toggle']);
const { t, categoryName, productCount, localeTag } = useI18n();
const { formatPrice } = usePrice();
const root = ref(null);
const opener = ref(null);
const open = ref(false);
let stops = [];

const number = (value) => new Intl.NumberFormat(localeTag.value).format(value);
const href = (kind) => `/catalog?${new URLSearchParams({ category: kind.slug })}`;
const from = (kind) => (kind.lowest ? `${t('from')} ${formatPrice(kind.lowest.price, kind.lowest.currency)}` : null);
const has = computed(() => props.kinds.length > 0);

const set = (value) => {
    if (open.value === value) return;
    open.value = value;
    emit('toggle', value);
};
const press = async (event) => {
    if (!has.value || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    set(!open.value);
    // Whoever pressed a key goes on by keys: the first kind takes the focus.
    if (open.value && event.detail === 0) {
        await nextTick();
        root.value?.querySelector('.catalog-menu__kind')?.focus();
    }
};
// The page behind is under the veil, which folds the menu itself; this is for the rest of the header.
const outside = (event) => { if (open.value && !root.value?.contains(event.target) && !event.target.closest?.('.catalog-veil')) set(false); };
const escape = (event) => {
    if (event.key !== 'Escape' || !open.value) return;
    set(false);
    opener.value?.$el?.focus?.() ?? opener.value?.focus?.();
};
onMounted(() => {
    document.addEventListener('pointerdown', outside);
    document.addEventListener('keydown', escape);
    stops = [router.on('start', () => set(false))];
});
onBeforeUnmount(() => {
    document.removeEventListener('pointerdown', outside);
    document.removeEventListener('keydown', escape);
    stops.forEach((stop) => stop());
});
</script>

<template>
    <div ref="root" class="catalog-menu" @focusout="(event) => event.relatedTarget && !event.currentTarget.contains(event.relatedTarget) && set(false)">
        <a ref="opener" href="/catalog" :class="['catalog-menu__button', { 'catalog-menu__button--open': open }]" :aria-expanded="has ? open : undefined" :aria-controls="has ? 'catalog-menu' : undefined" :aria-current="current ? 'page' : undefined" @click="press">
            <svg viewBox="0 0 20 20" aria-hidden="true"><path d="M3 5.5h14M3 10h14M3 14.5h14" /></svg><span>{{ t('home.catalogWord') }}</span>
        </a>
        <!-- The page steps back while the menu is open, and a press on it only folds the menu. -->
        <Teleport to="body"><Transition name="catalog-veil"><div v-if="open" class="catalog-veil" aria-hidden="true" @click="set(false)"></div></Transition></Teleport>
        <Transition name="catalog-menu">
            <nav v-if="open" id="catalog-menu" class="catalog-menu__sheet" :aria-label="t('home.categories')">
                <ul class="catalog-menu__kinds">
                    <li v-for="kind in kinds" :key="kind.slug">
                        <Link :href="href(kind)" class="catalog-menu__kind">
                            <CategoryIcon :names="kind.icons" />
                            <span class="catalog-menu__name">{{ categoryName(kind) }}</span>
                            <span class="catalog-menu__count"><span aria-hidden="true">{{ number(kind.count) }}</span><span class="sr-only">{{ productCount(kind.count) }}</span></span>
                            <span v-if="from(kind)" class="catalog-menu__from">{{ from(kind) }}</span>
                        </Link>
                    </li>
                    <li>
                        <Link href="/catalog" class="catalog-menu__kind catalog-menu__kind--all">
                            <svg viewBox="0 0 24 24" class="category-icon" aria-hidden="true"><path d="M4.5 4.5h6v6h-6zM13.5 4.5h6v6h-6zM4.5 13.5h6v6h-6zM13.5 13.5h6v6h-6z" /></svg>
                            <span class="catalog-menu__name">{{ t('header.wholeCatalog') }}</span>
                            <span class="catalog-menu__count"><span aria-hidden="true">{{ number(products) }}</span><span class="sr-only">{{ productCount(products) }}</span></span>
                        </Link>
                    </li>
                </ul>
            </nav>
        </Transition>
    </div>
</template>
