<script setup>
import { Link } from '@inertiajs/vue3';
import { useI18n } from '../../i18n';
import { ACTORS } from '../../kindActors';
import { usePrice } from '../../price';
import { rowPhoto } from '../../smallPhotos';

// The window beside the board (decision of 2026-12-23): three real products of the kind that is on, and the way to all
// of that kind. Another kind brings a sheet of its own over the old one: a link never changes where it leads, and the
// sheet that leaves cannot be pressed any more.
defineProps({ kind: { type: Object, required: true } });
const { t, translatedText } = useI18n();
const { formatPrice, priceFrom } = usePrice();
const titleOf = (product) => translatedText(product.translations, 'title') || product.title;
const retire = (sheet) => { sheet.inert = true; };
</script>

<template>
    <section class="window" :aria-label="t('home.options')">
        <Transition name="window" @before-leave="retire">
            <div :key="kind.key" class="window__sheet">
                <Link :href="kind.href" class="window__all"><strong>{{ kind.name }}</strong><span>{{ t('home.showAll') }} ({{ kind.number }})</span><svg viewBox="0 0 20 14" aria-hidden="true"><path d="M12 0l8 7-8 7V9H0V5h12z" /></svg></Link>
                <ul v-if="kind.options.length" class="window__options">
                    <li v-for="product in kind.options" :key="product.id">
                        <Link :href="product.url" class="option" data-transition-scope>
                            <span class="option__photo" data-transition-photo><img :src="rowPhoto(product)" alt="" decoding="async" /></span>
                            <span class="option__text">
                                <span class="option__name">{{ titleOf(product) }}</span>
                                <span class="option__price"><small v-if="priceFrom(product)">{{ priceFrom(product) }}</small> {{ formatPrice(product.price, product.currency) }}</span>
                                <small v-if="product.own_price" class="option__note">{{ t('account.yourPrice') }}</small>
                                <small v-else-if="product.stock_status !== 'in_stock'" class="option__note">{{ t(`stock.${product.stock_status}`, '') }}</small>
                            </span>
                        </Link>
                    </li>
                </ul>
                <!-- No product of the kind has a photo yet: its drawing stands in, and the way to all of them above. -->
                <svg v-else-if="kind.actor" class="window__actor" :viewBox="ACTORS[kind.actor].box" aria-hidden="true" v-html="ACTORS[kind.actor].draw(`window-${kind.key}`)"></svg>
            </div>
        </Transition>
    </section>
</template>
