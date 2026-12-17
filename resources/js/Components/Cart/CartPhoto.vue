<script setup>
import { ref, watch } from 'vue';

// The photo of a cart's line and of a row its search found; without one, or with one that does not load, the mark of a
// parcel instead of the browser's broken picture.
const props = defineProps({ src: { type: String, default: null } });
const failed = ref(false);
watch(() => props.src, () => { failed.value = false; });
</script>

<template>
    <img v-if="src && !failed" :src="src" alt="" loading="lazy" decoding="async" @error="failed = true" />
    <svg v-else viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8l8-4 8 4v8l-8 4-8-4z" /><path d="M4 8l8 4 8-4" /><path d="M12 12v8" /></svg>
</template>
