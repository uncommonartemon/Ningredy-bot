<script setup>
import { usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';
import CategoryIcon from './CategoryIcon.vue';
import { useI18n } from '../i18n';
import { PHOTO_SIZES, photoSet } from '../smallPhotos';

// A product's photograph on a card (decision of 2026-12-24). Until it has arrived its place is a quiet dark ground with
// the icon of its kind, never an empty white box; then the light plate comes in together with the photograph on it. The
// place has its shape from the card, so nothing moves when the picture comes.
const props = defineProps({ product: { type: Object, required: true }, title: { type: String, default: '' }, view: { type: String, default: 'grid' } });
const { t } = useI18n();
const page = usePage();
const picture = ref(null);
const failed = ref(false);
// A browser does not turn to `src` when the copy it chose from the set does not load. That says nothing of the photo
// itself: the set that failed is left out, and the original is asked for.
const failedSet = ref(null);
const photos = computed(() => {
    const set = photoSet(props.product);
    return set === failedSet.value ? undefined : set;
});
const photoFailed = () => {
    if (photos.value) failedSet.value = photos.value;
    else failed.value = true;
};
const loaded = ref(false);
// A picture the browser has already is there at once, without a fade.
const atOnce = ref(false);
const missing = computed(() => !props.product.image || failed.value);
const icons = computed(() => {
    const slug = props.product.category?.slug;
    return page.props.board?.kinds?.find((kind) => kind.slug === slug)?.icons || [slug];
});
const seen = () => {
    if (!picture.value?.complete || !picture.value.naturalWidth) return;
    atOnce.value = true;
    loaded.value = true;
};
// The plate comes in with a photograph that is ready to be drawn: one that has only arrived would leave it white for a moment.
const show = async () => {
    const shown = props.product.image;
    try { await picture.value?.decode(); } catch { /* It is drawn as soon as it can be. */ }
    if (shown === props.product.image) loaded.value = true;
};
onMounted(seen);
watch(() => props.product.image, () => {
    failed.value = false;
    loaded.value = false;
    atOnce.value = false;
});
</script>
<template>
    <div class="product-visual" :class="{ 'product-visual--missing': missing, 'product-visual--loaded': loaded && !missing, 'product-visual--at-once': atOnce }">
        <div class="product-visual__ground"><CategoryIcon :names="icons" /><span v-if="missing">{{ t('photoUnavailable') }}</span></div>
        <div v-if="!missing" class="product-visual__plate">
            <!-- The address stands last: a browser that has read it before the rest may ask for the original too. -->
            <img ref="picture" loading="lazy" decoding="async" :sizes="PHOTO_SIZES[view]" :srcset="photos" :src="product.image" :alt="title || product.title" @load="show" @error="photoFailed" />
        </div>
    </div>
</template>
