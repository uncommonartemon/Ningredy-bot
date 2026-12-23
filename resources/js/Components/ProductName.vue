<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from '../i18n';

// The product's name. A phone cuts it at three lines, and the end of a name can be what sets the offer apart («without
// charger», «refurbished»): where something was cut, a button under it opens the whole name (decision of 2026-12-23).
// A name that fits has no button; a wide window never cuts one.
const props = defineProps({ name: { type: String, required: true } });
const { t } = useI18n();
const heading = ref(null);
const cut = ref(false);
const open = ref(false);
// An open name says nothing about whether it would be cut, so it is measured only while closed. Half a line is more
// than the letters' tails that stick out of a name that fits.
const measure = () => {
    if (!heading.value || open.value) return;
    cut.value = heading.value.scrollHeight - heading.value.clientHeight > parseFloat(getComputedStyle(heading.value).lineHeight) / 2;
};
let observer;
onMounted(() => {
    observer = new ResizeObserver(measure);
    observer.observe(heading.value);
    // The shop's own typeface may arrive later and be wider than the one before it, with the box keeping its size.
    document.fonts?.ready.then(measure);
});
onBeforeUnmount(() => observer?.disconnect());
watch(() => props.name, async () => {
    open.value = false;
    await nextTick();
    measure();
});
</script>

<template>
    <h1 id="product-name" ref="heading" :class="{ 'product-show__name--open': open }">{{ name }}</h1>
    <button v-if="cut" type="button" class="product-show__name-more" :aria-expanded="open" aria-controls="product-name" @click="open = !open">{{ t('product.fullName') }} <span aria-hidden="true">↓</span></button>
</template>
