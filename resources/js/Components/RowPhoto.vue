<script setup>
import { computed, ref } from 'vue';
import { rowPhoto } from '../smallPhotos';

// The photo of a product in a row or a small window: its smallest copy, the original when the copy does not load, and
// what stands in the slot - or nothing, never the browser's broken picture - when there is no photo to show.
defineOptions({ inheritAttrs: false });
const props = defineProps({ item: { type: Object, required: true } });
const failed = ref([]);
const src = computed(() => rowPhoto(props.item, failed.value));
</script>

<template>
    <img v-if="src" v-bind="$attrs" :src="src" alt="" decoding="async" @error="failed = [...failed, src]" />
    <slot v-else />
</template>
