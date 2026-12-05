<script setup>
import { Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import AccountShell from '../../Components/AccountShell.vue';
import { useI18n } from '../../i18n';

// An address that leads nowhere (decision of 2026-12-05): most often a product taken off sale,
// opened from an old link. The shop's own page in the visitor's language, with the search and
// the ways back, in place of the framework's English page.
const { t } = useI18n();
const words = ref('');
const search = () => router.get('/catalog', words.value.trim() ? { search: words.value.trim() } : {});
</script>

<template>
    <AccountShell :title="t('notFound.title')" eyebrow="404" :lead="t('notFound.lead')">
        <form class="account-form" role="search" @submit.prevent="search">
            <label class="account-field"><span>{{ t('searchLabel') }}</span>
                <input v-model="words" type="search" name="search" maxlength="120" :placeholder="t('home.searchPlaceholder')" enterkeyhint="search"></label>
            <div class="account-actions">
                <button class="account-submit" type="submit">{{ t('notFound.search') }}</button>
                <Link class="account-secondary" href="/">{{ t('home.link') }}</Link>
            </div>
        </form>
    </AccountShell>
</template>
