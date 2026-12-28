<script setup>
import { useI18n } from '../i18n';

// The list did not answer: the page says so and offers the same choice again. Shown where the visitor is - over the list, or
// at the foot of the open drawer of filters. `again` is missing where asking the same would bring the same refusal.
defineProps({ message: { type: String, required: true }, again: { type: Boolean, default: false } });
defineEmits(['again']);
const { t } = useI18n();
</script>

<template>
    <div class="catalog-error" role="alert">
        <span>{{ t(message) }}</span>
        <button v-if="again" type="button" class="catalog-error__again" @click="$emit('again')">{{ t('tryAgain') }}</button>
    </div>
</template>
