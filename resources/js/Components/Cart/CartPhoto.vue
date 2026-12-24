<script setup>
import RowPhoto from '../RowPhoto.vue';

// The photo of a cart's line and of a row its search found; without one, or with one that does not load, the mark of a
// parcel instead of the browser's broken picture.
defineProps({ item: { type: Object, required: true } });
</script>

<template>
    <RowPhoto :item="item" loading="lazy">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8l8-4 8 4v8l-8 4-8-4z" /><path d="M4 8l8 4 8-4" /><path d="M12 12v8" /></svg>
    </RowPhoto>
</template>
