<script setup>
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AccountShell from '../../Components/AccountShell.vue';
import CategoryTiles from '../../Components/CategoryTiles.vue';
import { useI18n } from '../../i18n';

// An address that leads nowhere (decision of 2026-12-05): most often a product taken off sale,
// opened from an old link. The shop's own page in the visitor's language, in place of the
// framework's English page. The search stands in the header, as everywhere; the page itself
// offers everything the shop sells (decision of 2026-12-23).
const { t } = useI18n();
const page = usePage();
const kinds = computed(() => page.props.board?.kinds || []);
</script>

<template>
    <AccountShell :title="t('notFound.title')" eyebrow="404" :lead="t('notFound.lead')" wide>
        <CategoryTiles v-if="kinds.length" :tiles="kinds" />
        <div class="account-actions">
            <Link class="account-submit" href="/catalog">{{ t('header.wholeCatalog') }}</Link>
            <Link class="account-secondary" href="/">{{ t('home.link') }}</Link>
        </div>
    </AccountShell>
</template>
