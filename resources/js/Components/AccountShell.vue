<script setup>
import { Head } from '@inertiajs/vue3';
import StoreFooter from './StoreFooter.vue';
import StoreMasthead from './StoreMasthead.vue';
import '../../css/account.css';

// The frame the account pages share: the catalog's own masthead and footer around one panel.
defineProps({ title: { type: String, required: true }, eyebrow: { type: String, default: '' }, lead: { type: String, default: '' }, wide: { type: Boolean, default: false } });
</script>

<template>
    <Head :title="title" />
    <main class="catalog-page account-page">
        <StoreMasthead />
        <div class="account-page__body">
            <section :class="['account-panel', { 'account-panel--wide': wide }]">
                <p v-if="eyebrow" class="account-panel__eyebrow">{{ eyebrow }}</p>
                <h1>{{ title }}</h1>
                <p v-if="lead" class="account-panel__lead">{{ lead }}</p>
                <slot />
            </section>
        </div>
        <StoreFooter />
    </main>
</template>
