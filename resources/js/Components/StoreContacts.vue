<script setup>
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from '../i18n';
import { hoursLines } from '../shopHours';

// How to reach the shop, at the foot of every page (decision of 2026-11-29). It shows what the
// shop filled in and is not there at all while the shop filled in nothing.
const { t, localeTag } = useI18n();
const page = usePage();
const shop = computed(() => page.props.shop || null);
const hours = computed(() => hoursLines(shop.value?.hours || [], localeTag.value));
const legal = computed(() => {
    const seller = shop.value?.legal;
    return seller ? [seller.name, seller.company_id && `IČO ${seller.company_id}`, seller.vat_id && `DIČ ${seller.vat_id}`, seller.note].filter(Boolean) : [];
});
const outside = (channel) => (channel.kind === 'telegram' || channel.kind === 'whatsapp' ? '_blank' : undefined);
</script>

<template>
    <section v-if="shop" class="store-contacts" :aria-label="t('contact.title')">
        <h2 class="store-contacts__title">{{ t('contact.title') }}</h2>
        <ul v-if="shop.channels.length" class="store-contacts__channels">
            <li v-for="channel in shop.channels" :key="channel.kind">
                <a :href="channel.href" :target="outside(channel)" rel="noopener"><small>{{ t(`contact.${channel.kind}`) }}</small><strong>{{ channel.text }}</strong></a>
            </li>
        </ul>
        <div v-if="shop.address || hours.length" class="store-contacts__place">
            <p v-if="shop.address"><small>{{ t('contact.address') }}</small>
                <a v-if="shop.map_url" :href="shop.map_url" target="_blank" rel="noopener">{{ shop.address }}</a><span v-else>{{ shop.address }}</span>
            </p>
            <div v-if="hours.length"><small>{{ t('contact.hours') }}</small>
                <dl><div v-for="line in hours" :key="line.days"><dt>{{ line.days }}</dt><dd>{{ line.time }}</dd></div></dl>
            </div>
        </div>
        <p v-if="legal.length" class="store-contacts__legal">{{ legal.join(' · ') }}</p>
    </section>
</template>
