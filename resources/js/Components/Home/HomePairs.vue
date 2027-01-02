<script setup>
import { Link } from '@inertiajs/vue3';
import { useI18n } from '../../i18n';
import { usePrice } from '../../price';
import RowPhoto from '../RowPhoto.vue';

// A new offer beside a used one that is alike (decision of 2026-12-28): what both have in common stands over them, and each
// has its photo, its condition and its ordinary price. The two prices say what is saved; the page adds no word to them.
defineProps({ pairs: { type: Array, required: true } });
const { t, translatedText, attributeLabel, attributeValue } = useI18n();
const { formatPrice } = usePrice();
const titleOf = (offer) => translatedText(offer.translations, 'title') || offer.title;
/** How wide the photo is drawn: half of a pair at most, in a pair as wide as the page beside the words. */
const SIZES = '(max-width: 899px) 45vw, 300px';
</script>

<template>
    <ul class="pairs" :data-count="pairs.length">
        <li v-for="pair in pairs" :key="pair.offers.map(({ url }) => url).join()" class="pair">
            <dl class="pair__same">
                <div v-for="fact in pair.same" :key="fact.key"><dt>{{ attributeLabel(fact) }}</dt><dd>{{ attributeValue(fact) }}</dd></div>
            </dl>
            <Link v-for="offer in pair.offers" :key="offer.url" :href="offer.url" class="pair__offer">
                <span class="pair__photo"><RowPhoto :item="offer" :sizes="SIZES" loading="lazy" /></span>
                <span class="pair__text">
                    <span><span :class="['condition-mark', `condition-mark--${offer.condition}`]">{{ t(`condition.${offer.condition}`) }}</span></span>
                    <span class="pair__name">{{ titleOf(offer) }}</span>
                    <span class="pair__price">{{ formatPrice(offer.price, offer.currency) }}</span>
                </span>
            </Link>
        </li>
    </ul>
</template>
