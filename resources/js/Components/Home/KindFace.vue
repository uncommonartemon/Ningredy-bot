<script setup>
import { ACTORS } from '../../kindActors';

// What a tile of the board shows: the kind's name, how many products and from what price, its drawing, and the
// light: a frame with a small tab, seen while the kind is on. A tile without an actor is the whole
// catalog: its number stands there like a thing, and its count is said to a screen reader only.
const props = defineProps({
    name: { type: String, required: true }, count: { type: String, default: null }, price: { type: String, default: null },
    actor: { type: String, default: null }, number: { type: String, default: null }, drawing: { type: String, required: true },
});
const actor = ACTORS[props.actor];
// Written once: the drawing's parts are moved by the board itself, so Vue is not to touch them again.
const paths = actor?.draw(props.drawing);
</script>

<template>
    <span class="kind__name">{{ name }}</span>
    <span class="kind__facts"><span v-if="price" class="kind__price">{{ price }}</span><span v-if="count" :class="actor ? 'kind__count' : 'sr-only'">{{ count }}</span></span>
    <svg v-if="actor" class="kind__drawing" :viewBox="actor.box" preserveAspectRatio="xMaxYMax meet" aria-hidden="true" v-html="paths"></svg>
    <span v-else class="kind__number" aria-hidden="true"><span v-for="(digit, index) in number" :key="index"><i data-p="digit">{{ digit }}</i></span></span>
    <span class="kind__frame" aria-hidden="true"><svg viewBox="0 0 20 14"><path d="M12 0l8 7-8 7V9H0V5h12z" /></svg></span>
</template>
