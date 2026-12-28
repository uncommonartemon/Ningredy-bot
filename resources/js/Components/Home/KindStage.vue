<script setup>
import { Link } from '@inertiajs/vue3';
import { useI18n } from '../../i18n';
import { ACTORS } from '../../kindActors';
import { usePrice } from '../../price';
import { LEAD_SIZES } from '../../smallPhotos';
import RowPhoto from '../RowPhoto.vue';

// The stage beside the board (decisions of 2026-12-27 and 2026-12-28): a dark sheet with the name of the kind that is on, the
// way to all of it and three real products, the first of them large. Only the plate under each photo is light, and toned
// down: product photos have a white ground and are multiplied onto it. Another kind brings a sheet of its own over the old
// one: a link never changes where it leads, and the sheet that leaves cannot be pressed any more. The stage keeps its size
// for any kind.
defineProps({
    kind: { type: Object, required: true },
    // Whether photos are asked for yet: on a phone the stage stands below the screen's edge. Until then the kind's drawing
    // has the place of the large one.
    photos: { type: Boolean, default: true },
});
const { t, translatedText } = useI18n();
const { formatPrice, priceFrom } = usePrice();
const titleOf = (product) => translatedText(product.translations, 'title') || product.title;
// What is said of the offer beside its price: its condition, then whose price it is or that it is not at hand.
const notesOf = (product) => [
    product.condition && t(`condition.${product.condition}`, ''),
    product.own_price ? t('account.yourPrice') : product.stock_status !== 'in_stock' && t(`stock.${product.stock_status}`, ''),
].filter(Boolean);
const retire = (sheet) => { sheet.inert = true; };
</script>

<template>
    <section class="onstage" :aria-label="t('home.options')">
        <Transition name="onstage" @before-leave="retire">
            <div :key="kind.key" class="onstage__sheet">
                <Link :href="kind.href" class="onstage__all" :style="{ '--length': Math.max(9, kind.name.length), '--said': t('home.showAll').length + kind.number.length + 3 }"><strong>{{ kind.name }}</strong>{{ ' ' }}<span>{{ t('home.showAll') }} ({{ kind.number }})<svg viewBox="0 0 20 14" aria-hidden="true"><path d="M12 0l8 7-8 7V9H0V5h12z" /></svg></span></Link>
                <ul v-if="kind.options.length" class="onstage__offers" :data-count="kind.options.length">
                    <li v-for="(product, index) in kind.options" :key="product.id" :class="{ 'onstage__lead': index === 0 }">
                        <Link :href="product.url" class="offer" data-transition-scope>
                            <span class="offer__photo" data-transition-photo><RowPhoto v-if="photos" :item="product" :sizes="index ? undefined : LEAD_SIZES" /><svg v-else-if="!index && kind.actor" class="onstage__actor" :viewBox="ACTORS[kind.actor].box" aria-hidden="true" v-html="ACTORS[kind.actor].draw(`lead-${kind.key}`)"></svg></span>
                            <span class="offer__text">
                                <span class="offer__name">{{ titleOf(product) }}</span>
                                <span class="offer__notes"><template v-for="note in notesOf(product)" :key="note"><span>{{ note }}</span>{{ ' ' }}</template></span>
                                <span class="offer__price"><small v-if="priceFrom(product)">{{ priceFrom(product) }}</small> {{ formatPrice(product.price, product.currency) }}</span>
                            </span>
                        </Link>
                    </li>
                </ul>
                <!-- No product of the kind has a photo yet: its drawing stands in, and the way to all of them above. -->
                <svg v-else-if="kind.actor" class="onstage__actor" :viewBox="ACTORS[kind.actor].box" aria-hidden="true" v-html="ACTORS[kind.actor].draw(`stage-${kind.key}`)"></svg>
            </div>
        </Transition>
    </section>
</template>
