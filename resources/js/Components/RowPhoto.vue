<script setup>
import { computed, ref } from 'vue';
import { photoSet, rowPhoto } from '../smallPhotos';

// The photo of a product in a row or a small window: its smallest copy, the original when the copy does not load, and
// what stands in the slot - or nothing, never the browser's broken picture - when there is no photo to show.
defineOptions({ inheritAttrs: false });
// `sizes`: how wide it is drawn, where it is larger than a row; the browser then picks among the copies.
const props = defineProps({ item: { type: Object, required: true }, sizes: { type: String, default: null } });
const failed = ref([]);
const src = computed(() => rowPhoto(props.item, failed.value));
const set = computed(() => (props.sizes && src.value === rowPhoto(props.item) ? photoSet(props.item) : undefined));
</script>

<template>
    <img v-if="src" v-bind="$attrs" :sizes="set && sizes" :srcset="set" :src="src" alt="" decoding="async" @error="failed = [...failed, src]" />
    <slot v-else />
</template>
