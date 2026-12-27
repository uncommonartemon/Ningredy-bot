<script setup>
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import StoreFooter from '../../Components/StoreFooter.vue';
import StoreMasthead from '../../Components/StoreMasthead.vue';
import CartLines from '../../Components/Cart/CartLines.vue';
import CartSearch from '../../Components/Cart/CartSearch.vue';
import CartTotals from '../../Components/Cart/CartTotals.vue';
import { cartMessage, cartMove, cartPage, copyText, searchTarget, startFreshCart, takeAllIntoMine, useCart, useThisCart } from '../../cart';
import { useI18n } from '../../i18n';
import { usePrice } from '../../price';
import { contactHref } from '../../shopHours';
import '../../../css/cart.css';

// A cart's own page (decision of 2026-12-17): `/cart/<code>` opens in a tab of its own, is sent as it is, and is put
// together right here. On the left the search that adds and the lines; on the right what it counts, its address and the
// ways to send it to the shop. Whoever has the address sees the cart and changes it, and the page says so.
const props = defineProps({
    shown: { type: Object, default: null },
    missing: { type: Boolean, default: false },
    others: { type: Array, default: () => [] },
    missed: { type: Number, default: 0 },
});
const { t, translatedText } = useI18n();
const { formatPrice } = usePrice();
const { state, current, keep } = useCart();
const page = usePage();

// The page starts the cart the module keeps; from then on the newest answer is shown, whichever tab gave it.
watch(() => props.shown, (shown) => { if (shown) keep({ cart: shown }, false); }, { immediate: true });
// The browser's current cart comes with the same answer and is taken in the same step: after «new cart» the page must not
// go by the former one for a moment.
watch(() => page.props.cart, (cart) => keep({ current: cart }), { immediate: true });
const standing = computed(() => cartPage({ shown: props.shown, missing: props.missing, current: current.value, sheets: state.sheets }));
const sheet = computed(() => standing.value.sheet);
const lines = computed(() => sheet.value?.lines.length ?? 0);
// The cart opened is not the one the browser fills with goods: the page says so and offers both ways.
const other = computed(() => standing.value.other);
const heading = computed(() => (props.missing ? t('cart.missing') : t('cart.title')));
const address = computed(() => (sheet.value?.url || '').replace(/^https?:\/\//, ''));
const channels = computed(() => page.props.shop?.channels || []);
const copied = ref(false);
const canShare = typeof navigator !== 'undefined' && typeof navigator.share === 'function';

const message = computed(() => (sheet.value?.pieces ? cartMessage(sheet.value, {
    greeting: t('cart.message'),
    pieces: t('cart.pieces'),
    total: t('cart.total'),
    name: (line) => translatedText(line.translations, 'title') || line.title,
    condition: (line) => (line.condition ? t(`condition.${line.condition}`, line.condition) : null),
    price: (value, currency) => formatPrice(value, currency),
    andMore: (count) => t('cart.andMore').replace('{n}', count),
}) : ''));
const writeTo = (channel) => contactHref(channel, message.value, `${t('cart.title')} ${sheet.value.code}`);

const copy = async () => {
    copied.value = await copyText(sheet.value.url);
    setTimeout(() => { copied.value = false; }, 2000);
};
const share = () => navigator.share({ title: `${t('cart.title')} — ${sheet.value.pieces} ${t('cart.pieces')}`, url: sheet.value.url }).catch(() => {});
// A page without a cart goes to the address of the one it stands for and keeps the search open: the first item added
// here, or in the shop before «Back», or in another tab made that cart.
const move = cartMove();
const { state: moving, code: goingTo } = move;
onMounted(() => { if (standing.value.leadsTo) move.go(standing.value.leadsTo); });
watch(() => standing.value.leadsTo, (code) => move.go(code));
onBeforeUnmount(() => move.leave());
const added = (cart) => { if (cart?.code && cart.code !== props.shown?.code) move.go(cart.code); };
const searchInto = computed(() => searchTarget({ shown: sheet.value?.code, goingTo: goingTo.value, missing: props.missing }));
// The cart is known and its lines are not here yet: the page says that they are coming, or that they did not come.
const waiting = computed(() => !sheet.value && Boolean(standing.value.leadsTo || moving.value !== 'still'));
const again = ref(false);
const tryAgain = () => { again.value = true; move.go(goingTo.value ?? standing.value.leadsTo); };
const hostOf = (url) => url.replace(/^https?:\/\//, '').replace(/\/cart\/.*$/, '');
const totalsOf = (cart) => cart.totals.map((total) => formatPrice(total.sum, total.currency)).join(' + ') || '—';
</script>

<template>
    <Head :title="heading" />
    <main class="catalog-page cart-page">
        <StoreMasthead />
        <div class="cart-page__body">
            <header class="cart-page__intro">
                <div class="cart-page__heading">
                    <h1>{{ heading }}</h1>
                    <span v-if="sheet && sheet.pieces" class="cart-page__count">{{ sheet.pieces }} {{ t('cart.pieces') }}</span>
                </div>
                <p v-if="missing" class="cart-page__lead">{{ t('cart.missingLead') }}</p>
            </header>
            <div v-if="other" class="cart-page__notice" role="note">
                <p>{{ t('cart.other').replace('{n}', current.pieces) }}</p>
                <div>
                    <button type="button" class="primary" @click="useThisCart(sheet.code)">{{ t('cart.use') }}</button>
                    <button v-if="sheet.pieces" type="button" @click="takeAllIntoMine(sheet.code)">{{ t('cart.takeAll') }}</button>
                </div>
            </div>
            <p v-if="missed" class="cart-page__notice cart-page__notice--plain" role="status">{{ t('cart.full').replace('{n}', sheet?.limit ?? 50) }}</p>
            <div :class="['cart-page__layout', { 'cart-page__layout--alone': !sheet }]">
                <section class="cart-page__main" :aria-label="heading">
                    <CartSearch :code="searchInto.code" :start="searchInto.start" @added="added" />
                    <CartLines v-if="sheet && (lines || state.removed[sheet.code])" :sheet="sheet" />
                    <div v-else-if="waiting" class="cart-page__empty">
                        <h2 role="status">{{ moving === 'failed' ? t('cart.notLoaded') : t('cart.loading') }}</h2>
                        <!-- It stays through the next try, so that the keyboard does not lose its place. -->
                        <button v-if="moving === 'failed' || again" type="button" class="cart-page__again" :aria-disabled="moving !== 'failed'" @click="tryAgain">{{ t('cart.again') }}</button>
                    </div>
                    <div v-else class="cart-page__empty">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 4.5h2.2l2.2 10.3h10.8" /><path d="M6 7.6h14.4l-1.7 5.2H7" /><path d="M9.2 17.6a1.3 1.3 0 1 0 0 2.6 1.3 1.3 0 0 0 0-2.6zM16.4 17.6a1.3 1.3 0 1 0 0 2.6 1.3 1.3 0 0 0 0-2.6z" /></svg>
                        <h2>{{ missing ? t('cart.fresh') : t('cart.empty') }}</h2>
                        <p>{{ t('cart.emptyLead') }}</p>
                        <Link href="/catalog">{{ t('home.openCatalog') }} <span aria-hidden="true">→</span></Link>
                    </div>
                </section>
                <aside v-if="sheet" class="cart-page__side">
                    <div class="cart-side">
                        <CartTotals v-if="lines" :sheet="sheet" />
                        <div :class="['cart-side__block', { 'cart-side__block--first': !lines }]">
                            <span class="cart-side__label">{{ t('cart.link') }}</span>
                            <p class="cart-side__address">{{ address }}</p>
                            <p class="cart-side__lead">{{ t('cart.linkLead') }}</p>
                            <div class="cart-side__buttons">
                                <button type="button" :class="{ primary: !channels.length || !message }" @click="copy"><span aria-live="polite">{{ copied ? t('cart.copied') : t('cart.copy') }}</span></button>
                                <button v-if="canShare" type="button" @click="share">{{ t('cart.share') }}</button>
                            </div>
                        </div>
                        <div v-if="channels.length && message" class="cart-side__block cart-side__send">
                            <p>{{ t('cart.send') }}</p>
                            <div class="cart-side__channels">
                                <a v-for="(channel, index) in channels" :key="channel.kind" :href="writeTo(channel)" :class="{ primary: index === 0 }"
                                    :target="channel.kind === 'telegram' || channel.kind === 'whatsapp' ? '_blank' : undefined" rel="noopener">{{ t(`contact.by.${channel.kind}`) }}</a>
                            </div>
                        </div>
                        <div v-if="current?.code" class="cart-side__block">
                            <button type="button" class="cart-side__fresh" @click="startFreshCart">{{ t('cart.fresh') }}</button>
                        </div>
                    </div>
                    <p class="cart-side__note">{{ t('cart.notReserved') }}</p>
                </aside>
            </div>
            <section v-if="others.length" class="cart-others" :aria-label="t('cart.others')">
                <h2>{{ t('cart.others') }}</h2>
                <ul>
                    <li v-for="cart in others" :key="cart.code">
                        <Link :href="`/cart/${cart.code}`">
                            <span class="cart-others__address">{{ hostOf(cart.url) }}<wbr>/cart/{{ cart.code }}</span>
                            <span class="cart-others__meta">
                                <span class="cart-others__pieces">{{ cart.pieces }} {{ t('cart.pieces') }}<em v-if="cart.current" class="cart-others__current">{{ t('cart.current') }}</em></span>
                                <strong class="cart-others__sum">{{ totalsOf(cart) }}</strong>
                            </span>
                        </Link>
                    </li>
                </ul>
            </section>
        </div>
        <StoreFooter />
    </main>
</template>
