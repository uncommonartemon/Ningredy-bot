<script setup>
import { ACTORS } from '../../kindActors';

// What a tile of the board shows: the kind's name, how many products and from what price, and its drawing. The board
// draws every tile twice - light on dark, and ink on mint for the plate of light - so both are this one component and
// cannot drift apart. A tile without an actor is the whole catalog: its number stands there like a thing.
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
    <span class="kind__facts"><span v-if="price" class="kind__price">{{ price }}</span><span v-if="count" class="kind__count">{{ count }}</span></span>
    <svg v-if="actor" class="kind__stage" :viewBox="actor.box" preserveAspectRatio="xMaxYMax meet" aria-hidden="true" v-html="paths"></svg>
    <span v-else class="kind__number" aria-hidden="true"><span v-for="(digit, index) in number" :key="index"><i data-p="digit">{{ digit }}</i></span></span>
</template>
