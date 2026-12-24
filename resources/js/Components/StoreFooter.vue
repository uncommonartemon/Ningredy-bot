<script setup>
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AccountLink from './AccountLink.vue';
import LocaleSwitcher from './LocaleSwitcher.vue';
import StoreContacts from './StoreContacts.vue';
import { BRAND } from '../brand';
import { useI18n } from '../i18n';

// The foot of every storefront page (decision of 2026-12-24): how to reach the shop, when it filled that in; its name; the
// kinds of goods the header's menu lists, all of them in sight; the language; the door to the accounts.
const { t, categoryName } = useI18n();
const page = usePage();
const kinds = computed(() => page.props.board?.kinds || []);
const href = (kind) => `/catalog?${new URLSearchParams({ category: kind.slug })}`;
</script>

<template>
    <StoreContacts />
    <footer class="catalog-footer">
        <div class="catalog-footer__shop">
            <Link href="/" class="catalog-footer__name">{{ BRAND.name }}</Link>
            <LocaleSwitcher />
            <AccountLink />
        </div>
        <nav class="catalog-footer__kinds" :aria-label="t('home.categories')">
            <ul>
                <li v-for="kind in kinds" :key="kind.slug"><Link :href="href(kind)">{{ categoryName(kind) }}</Link></li>
                <li><Link href="/catalog" class="catalog-footer__all">{{ t('header.wholeCatalog') }}</Link></li>
            </ul>
        </nav>
    </footer>
</template>
