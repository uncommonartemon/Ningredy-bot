<script setup>
import { onUpdated, reactive, ref } from 'vue';
import { useI18n } from '../../i18n';

// Under the row of new products: how far along it stands, and the way to its previous and next
// cards. The row tells it on every frame it moves; the line is moved directly, so dragging the row
// never draws the page again (decision of 2026-12-23).
const emit = defineEmits(['page']);
const { t } = useI18n();
const ends = reactive({ start: true, end: true });
const line = ref(null);
let progress = 0;

const place = () => {
    if (line.value) line.value.style.transform = `scaleX(${Math.max(0.04, progress)})`;
};
const show = (state) => {
    ends.start = state.start;
    ends.end = state.end;
    progress = state.progress;
    place();
};
onUpdated(place);
defineExpose({ show });
</script>

<template>
    <div v-if="!(ends.start && ends.end)" class="gallery__bar">
        <span class="gallery__progress" aria-hidden="true"><i ref="line"></i></span>
        <button type="button" :aria-label="t('home.previous')" :disabled="ends.start" @click="emit('page', -1)"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M17 10H4m5-5-5 5 5 5" /></svg></button>
        <button type="button" :aria-label="t('home.next')" :disabled="ends.end" @click="emit('page', 1)"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M3 10h13m-5-5 5 5-5 5" /></svg></button>
    </div>
</template>
