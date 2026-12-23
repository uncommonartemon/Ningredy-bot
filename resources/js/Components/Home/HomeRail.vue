<script setup>
import { onUpdated, ref } from 'vue';
import { railState } from '../../depthField';

// The rail beside the page: a tick where each section begins and a mark that follows the scroll
// (decision of 2026-11-28). It keeps what it shows to itself (decision of 2026-12-23): passing a
// section draws these few lines again and not the whole page, and the mark is moved without asking
// the page to style anything else.
const ticks = ref([]);
const index = ref(0);
const mark = ref(null);
let tops = [];
let max = 1;
let scroll = 0;
const padded = (value) => String(value).padStart(2, '0');

const place = () => {
    if (mark.value) mark.value.style.transform = `translateY(calc(${(scroll / max).toFixed(4)} * var(--rail)))`;
};
const follow = (now) => {
    scroll = now;
    index.value = railState(tops, max, scroll).index;
    place();
};
const measure = (sections, length, now) => {
    tops = sections;
    max = Math.max(1, length);
    ticks.value = railState(tops, max, now).ticks;
    follow(now);
};
// The rail is there once the page has been measured: its mark takes its place then.
onUpdated(place);
defineExpose({ measure, follow });
</script>

<template>
    <aside v-if="ticks.length > 2" class="home-rail" aria-hidden="true">
        <span class="home-rail__count">{{ padded(index + 1) }}<i>/</i>{{ padded(ticks.length) }}</span>
        <span class="home-rail__track"><i v-for="(tick, position) in ticks" :key="position" :class="{ passed: position <= index }" :style="{ top: `${tick * 100}%` }"></i><b ref="mark"></b></span>
    </aside>
</template>
