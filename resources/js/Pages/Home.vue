<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { gsap } from 'gsap';
import { ScrollTrigger } from 'gsap/ScrollTrigger';
import Lenis from 'lenis';
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import AccountLink from '../Components/AccountLink.vue';
import CategoryIcon from '../Components/CategoryIcon.vue';
import DecodeText from '../Components/DecodeText.vue';
import HomeSearch from '../Components/Home/HomeSearch.vue';
import LaptopWire from '../Components/Home/LaptopWire.vue';
import StoreContacts from '../Components/StoreContacts.vue';
import StoreMasthead from '../Components/StoreMasthead.vue';
import { cardAttributes } from '../attributeGroups';
import { railState } from '../depthField';
import { attachScreen, inspectRow } from '../heroScreen';
import { dragRow } from '../dragRow';
import { useI18n } from '../i18n';
import { usePrice } from '../price';
import '../../css/home.css';

gsap.registerPlugin(ScrollTrigger);

// The start page (decisions of 2026-11-23, 2026-11-25 and 2026-11-27): a scene tied to the
// scroll whose one job is to open the catalog, and its hook is the price. A laptop drawn in lines
// stays behind the page; scrolling opens it, takes it apart and closes it again. Every number and
// price shown comes from the catalog as it is; nothing is promised that the shop did not decide.
// Around the laptop the page has depth (decision of 2026-11-28): registration marks far behind,
// loose parts in flight at their own pace, a rail beside the page that follows the scroll, and a
// scroll that glides under a mouse wheel. All of it is tied to the scroll; nothing runs by itself.
// The laptop's screen is the shop's showcase (decision of 2026-12-05): lit, with the three products
// the shop chose, laid onto the drawing so it opens with the lid and leaves with the scroll.
const props = defineProps({
    screen: { type: Array, required: true },
    arrivals: { type: Array, required: true },
    ways: { type: Array, required: true },
    categories: { type: Array, required: true },
    brands: { type: Array, required: true },
    budgets: { type: Object, default: null },
    stats: { type: Object, required: true },
});
const { t, locale, localeTag, categoryName, productCount, translatedText, attributeLabel, attributeValue, attributeUnit } = useI18n();
const { formatPrice, priceFrom, cardPrice } = usePrice();
const root = ref(null);
const wire = ref(null);
const track = ref(null);
const dock = ref(null);
// The rail beside the page: a tick where each section begins and a mark that follows the scroll.
const railLine = ref(null);
const rail = reactive({ ticks: [], index: 0 });
// The tape down the left edge: what the catalog holds, set on its side and running against the
// scroll (decision of 2026-11-30). It is written out twice, so the run has no end.
const tapeRun = ref(null);
const tape = computed(() => {
    const items = props.arrivals.slice(0, 8).map((product) => ({ title: titleOf(product), price: product.price === null ? null : cardPrice(product) }));
    if (!items.length) return [];
    const once = Array.from({ length: Math.ceil(8 / items.length) }, () => items).flat();

    return [...once, ...once];
});
const number = (value) => new Intl.NumberFormat(localeTag.value).format(value);
const padded = (value) => String(value).padStart(2, '0');
const updated = computed(() => (props.stats.updated_at
    ? new Intl.DateTimeFormat(localeTag.value, { day: 'numeric', month: 'long' }).format(new Date(props.stats.updated_at))
    : null));
const titleOf = (item) => translatedText(item.translations, 'title') || item.title;
// What a product on the screen is, in a line: whose it is and in what condition.
const kindOf = (product) => [product.brand || categoryName(product.category), t(`condition.${product.condition}`, '')].filter(Boolean).join(' · ');
// What the open row says under the name (decision of 2026-12-11): the characteristics the product's
// catalog card shows, in the card's order. A row of the screen has room for the values only; the
// name of each is still there for a reader of the screen.
const specs = computed(() => props.screen.map((product) => cardAttributes(product.attributes || [], product.card_keys || []).slice(0, 4)
    .map((attribute) => ({ key: attribute.key, name: attributeLabel(attribute), value: [attributeValue(attribute), attributeUnit(attribute)].filter(Boolean).join(' ') }))
    .filter((spec) => spec.value)));
// The showcase: which product's row is open. A mouse pointing at a row opens it, and so does
// reaching it with the keyboard; a touch goes straight to the product, because a row that
// changed size under a finger would send the press to its neighbour.
const plate = ref(null);
const opened = ref(0);
const openRow = (index, event) => {
    if (opened.value === index) return;
    if (event.type === 'pointerenter' ? event.pointerType !== 'mouse' : !event.target.matches?.(':focus-visible')) return;
    opened.value = index;
    if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) inspectRow(plate.value, event.currentTarget);
};
const catalogUrl = (query) => `/catalog?${new URLSearchParams(query)}`;
// "from 390 Kč" wherever the catalog has prices; nothing at all where it has none.
const fromPrice = (lowest) => (lowest ? `${t('from')} ${formatPrice(lowest.price, lowest.currency)}` : null);
const words = computed(() => t('home.words', []));
const manifesto = computed(() => t('home.manifesto').split(' '));
const arrivalWords = computed(() => t('home.arrivals').split(' '));
const catalogNote = computed(() => (props.stats.products
    ? [productCount(props.stats.products), fromPrice(props.stats.lowest)].filter(Boolean).join(' · ')
    : null));
const ways = computed(() => props.ways.map((way) => ({ ...way, word: t(`home.ways.${way.key}.word`), text: t(`home.ways.${way.key}.text`), link: t(`home.ways.${way.key}.link`) })));
// The row of brands runs in a loop, so it is written out enough times to fill any screen twice.
const brandLoop = computed(() => (props.brands.length ? Array.from({ length: Math.max(2, Math.ceil(16 / props.brands.length)) * 2 }, () => props.brands).flat() : []));
const budgetLabel = (range) => {
    const currency = props.budgets.currency;
    if (range.min === null) return `${t('to')} ${formatPrice(range.max, currency)}`;
    if (range.max === null) return `${t('from')} ${formatPrice(range.min, currency)}`;
    return `${formatPrice(range.min, currency)} – ${formatPrice(range.max, currency)}`;
};
const budgetQuery = (range) => Object.fromEntries([['min_price', range.min], ['max_price', range.max]].filter(([, value]) => value !== null));

// The row of new products: where it stands, for the previous and next buttons.
const row = reactive({ start: true, end: true, progress: 0 });
let slider;

// The way to the catalog stays one press away once the first screen is gone, until the last link shows.
const heroGone = ref(false);
const endReached = ref(false);
const dockShown = computed(() => heroGone.value && !endReached.value);
let watcher;
// A focused element is never left under the fixed button: the page moves it clear.
const keepClear = (event) => {
    const button = dock.value?.$el;
    if (!dockShown.value || !button || button.contains(event.target)) return;
    const focused = event.target.getBoundingClientRect();
    const covered = button.getBoundingClientRect();
    if (focused.right > covered.left - 8 && focused.left < covered.right + 8 && focused.bottom > covered.top - 8 && focused.top < covered.bottom + 8) {
        window.scrollBy({ top: focused.bottom - covered.top + 24, behavior: 'instant' });
    }
};

// Poster lines are set as large as their rule allows and shrink until they fit their box: the
// Ukrainian and Czech words are longer than the English ones. The three first-screen lines keep
// one size; every other line is fitted on its own.
const fitLines = (lines, room, owner = null) => {
    const target = owner || lines[0];
    if (!lines.length || !target) return;
    (owner ? [owner] : lines).forEach((line) => { line.style.fontSize = ''; });
    if (!room) return;
    const widest = Math.max(...lines.map((line) => line.scrollWidth));
    if (widest > room) target.style.fontSize = `${(parseFloat(getComputedStyle(target).fontSize) * room) / widest * 0.98}px`;
};
const fitPoster = () => {
    const scope = root.value;
    if (!scope) return;
    const words = scope.querySelector('.hero__words');
    if (words) fitLines([...words.querySelectorAll('.hero__word-inner')], words.clientWidth, words);
    const head = scope.querySelector('.gallery__head h2');
    if (head) fitLines([...head.querySelectorAll('.gallery__head-line')], head.parentElement.clientWidth, head);
    scope.querySelectorAll('.way').forEach((way) => fitLines([way.querySelector('.way__outline')], way.clientWidth, way.querySelector('.way__word')));
    scope.querySelectorAll('.index__name').forEach((name) => fitLines([name], name.clientWidth));
    const outro = scope.querySelector('.outro__link');
    if (outro) fitLines([outro], scope.querySelector('.outro').clientWidth);
};
let fittedWidth = 0;
let fittedHeight = 0;
// Set while the laptop stands by the first screen's words: asks it to stand by them again.
let restand;
const refit = async () => {
    await nextTick();
    fittedWidth = window.innerWidth;
    fittedHeight = window.innerHeight;
    fitPoster();
    restand?.();
    // The safe refresh waits for a scroll in progress to end: measuring the page again under a
    // moving finger sets the scroll position and stops the swipe.
    ScrollTrigger.refresh(true);
    slider?.measure();
};
watch(locale, refit);
let resized;
// A phone hides and returns its address bar while the page is scrolled, and every time the
// window reports a new height. Under a finger nothing fitted here depends on that height, so
// only a new width (a turned phone, a resized window) fits the lines again. A window under a
// mouse has no such bar: its new height is a new first screen, and that is fitted too.
const onResize = () => {
    const taller = window.innerHeight !== fittedHeight && window.matchMedia('(hover: hover) and (pointer: fine)').matches;
    if (window.innerWidth === fittedWidth && !taller) return;
    clearTimeout(resized);
    resized = setTimeout(refit, 120);
};

let media;
onMounted(async () => {
    await nextTick();
    const scope = root.value;
    const pose = wire.value.pose;
    const field = wire.value.field;
    const render = wire.value.render;
    const find = (selector) => scope.querySelector(selector);
    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    fitPoster();
    fittedWidth = window.innerWidth;
    fittedHeight = window.innerHeight;
    document.fonts?.ready.then(refit);
    window.addEventListener('resize', onResize);

    if (track.value) slider = dragRow(track.value, { reduced, onScroll: (state) => Object.assign(row, state) });

    watcher = new IntersectionObserver((entries) => entries.forEach((entry) => {
        if (entry.target.classList.contains('hero')) heroGone.value = !entry.isIntersecting && entry.boundingClientRect.top < 0;
        else endReached.value = entry.isIntersecting || entry.boundingClientRect.top < 0;
    }));
    [find('.hero'), find('.outro__link')].filter(Boolean).forEach((element) => watcher.observe(element));
    document.addEventListener('focusin', keepClear);

    media = gsap.matchMedia(scope);
    // "roomy" is a window with room beside the words for the laptop's screen (the same rule as in home.css).
    media.add({ motion: '(prefers-reduced-motion: no-preference)', wide: '(min-width: 900px)', mouse: '(hover: hover) and (pointer: fine)', roomy: '(min-width: 1000px) and (min-height: 620px)' }, (context) => {
        const { motion, wide, mouse, roomy } = context.conditions;
        const lit = roomy && plate.value ? find('.hero') : null;
        // The laptop at rest on the first screen: how far its lid is open, how it is turned and
        // where it stands. Carrying the showcase it faces the page more squarely, and it stands
        // where its screen fills the room the words leave (resources/js/heroScreen.js).
        const stance = lit ? { open: 104, yaw: -0.5, pitch: 0.32 } : { open: 106, yaw: -0.62, pitch: 0.36 };
        const rest = wide ? { x: 0.2, y: -0.03, scale: 1.3 } : { x: 0, y: -0.2, scale: 0.9 };
        // The plate stays with the drawing while the page is scrolled; on a still page it leaves with the first screen.
        const stage = lit ? attachScreen(lit, wire.value, { stance, pinned: motion, moved: () => restand?.() }) : null;
        const stand = () => Object.assign(rest, stage?.stand());
        stand();
        Object.assign(pose, { open: stance.open, close: 0, explode: 0, yaw: stance.yaw, pitch: stance.pitch, alpha: 1, fade: 1, lookX: 0, lookY: 0, ...rest });
        Object.assign(field, { scroll: 0, max: 1, power: 0, parts: true });
        if (!motion) {
            // A still page: the laptop stands open and faint behind the first screen, on its marks;
            // nothing flies, because nothing may follow the scroll.
            pose.alpha = 0.45;
            Object.assign(field, { power: 0.6, parts: false });
            restand = () => {
                stand();
                Object.assign(pose, rest);
                render();
            };
            render();
            return () => {
                restand = undefined;
                stage?.detach();
            };
        }

        // A mouse wheel moves the page in steps; gliding between them is what lets the layers
        // behind keep their distance. A finger already scrolls smoothly and is left alone.
        let glide;
        let glideTick;
        if (mouse) {
            glide = new Lenis({ lerp: 0.12 });
            glide.on('scroll', ScrollTrigger.update);
            glideTick = (time) => glide.raf(time * 1000);
            gsap.ticker.add(glideTick);
            gsap.ticker.lagSmoothing(0);
        }
        // The glide already eases the scroll; easing each scene again on top of it would smear them.
        const scrub = (seconds) => (glide ? true : seconds);

        // The one entrance: the lid opens while the three lines rise into place and the depth comes up.
        pose.open = 0;
        pose.fade = 0;
        const entrance = gsap.timeline({ defaults: { ease: 'power3.out' }, onUpdate: render })
            .to(pose, { fade: 1, duration: 0.6 }, 0)
            .to(field, { power: 1, duration: 1.4, ease: 'power2.out' }, 0.2)
            .to(pose, { open: stance.open, duration: 1.5, ease: 'power2.inOut' }, 0.05)
            .from('.hero__word-inner', { yPercent: 108, duration: 0.9, stagger: 0.1 }, 0.05)
            .from('.hero__foot > *', { autoAlpha: 0, y: 18, duration: 0.5, stagger: 0.08 }, 0.6);
        // The screen comes on while the lid is still opening, and its rows are read in one after another.
        if (stage) {
            entrance.from('.hero__screen-face', { autoAlpha: 0, duration: 0.5, ease: 'power2.out' }, 0.85)
                .from('.hero__pane', { autoAlpha: 0, y: 14, duration: 0.45, stagger: 0.07, clearProps: 'transform' }, 1);
        } else if (plate.value) entrance.from('.hero__screen', { autoAlpha: 0, y: 24, duration: 0.7 }, 0.55);

        // From here on the scroll is the clock. No scene holds the page in place: every section is
        // passed like any other, so each one below is measured where it stands.
        // The depth follows the scroll over the whole page: the parts in flight, the marks behind
        // them, the rail beside the page, and a slight lean of the poster words with the scroll's speed.
        let tops = [];
        let tapeLoop = 0;
        const runTape = () => {
            if (tapeRun.value && tapeLoop > 0) tapeRun.value.style.transform = `translate3d(0, ${(((field.scroll * 0.5) % tapeLoop) - tapeLoop).toFixed(1)}px, 0)`;
        };
        const measure = () => {
            field.max = Math.max(1, ScrollTrigger.maxScroll(window));
            tops = gsap.utils.toArray(':scope > section', scope).map((section) => section.getBoundingClientRect().top + window.scrollY);
            Object.assign(rail, railState(tops, field.max, window.scrollY));
            tapeLoop = tapeRun.value ? tapeRun.value.scrollHeight / 2 : 0;
            runTape();
        };
        const lean = gsap.quickTo(gsap.utils.toArray('.way__word, .gallery__head h2, .outro__link > span', scope), 'skewY', { duration: 0.6, ease: 'power3.out' });
        const settle = () => lean(0);
        ScrollTrigger.create({ start: 0, end: 'max',
            onUpdate: (self) => {
                field.scroll = self.scroll();
                const { index } = railState(tops, field.max, field.scroll);
                if (index !== rail.index) rail.index = index;
                railLine.value?.style.setProperty('--at', (field.scroll / field.max).toFixed(4));
                lean(gsap.utils.clamp(-1.6, 1.6, self.getVelocity() / -900));
                runTape();
                render();
            } });
        ScrollTrigger.addEventListener('refresh', measure);
        ScrollTrigger.addEventListener('scrollEnd', settle);
        measure();

        // On a narrow screen the drawing lies under the text itself, so it is kept fainter there.
        const dim = wide ? 1 : 0.6;
        const leaving = gsap.timeline({ defaults: { ease: 'none' }, scrollTrigger: { trigger: '.hero', start: 'top top', end: 'bottom top', scrub: scrub(0.6) } })
            .to('.hero__word--0', { xPercent: -5 }, 0)
            .to('.hero__word--1', { xPercent: 6 }, 0)
            .to('.hero__word--2', { xPercent: -3 }, 0)
            .to('.hero__foot', { autoAlpha: 0, y: -50 }, 0);
        // The screen goes dark first, on the laptop as it turns away.
        if (stage) leaving.to('.hero__screen', { autoAlpha: 0, duration: 0.16 }, 0);

        const turn = (trigger, start, end, from, to) => {
            if (!find(trigger)) return;
            gsap.fromTo(pose, from, { ...to, ease: 'none', immediateRender: false, onUpdate: render, scrollTrigger: { trigger, start, end, scrub: scrub(0.8) } });
        };
        const side = wide ? 0.27 : 0;
        // The laptop leaves its place by the words for the middle of the page. Where it rests is
        // measured, so its way from there is counted from the rest as it is now, and it is over
        // exactly where the next scene takes the laptop: two scenes turning it at once would
        // hand it over with a jerk.
        const away = { part: 0 };
        const leave = () => {
            const along = (from, to) => from + (to - from) * away.part;
            Object.assign(pose, { yaw: along(stance.yaw, -1.05), pitch: along(stance.pitch, 0.52), alpha: along(1, 0.5 * dim), x: along(rest.x, 0), y: along(rest.y, 0), scale: along(rest.scale, 1) });
            render();
        };
        gsap.to(away, { part: 1, ease: 'none', onUpdate: leave, scrollTrigger: { trigger: '.hero', start: 'top top', endTrigger: '.manifesto', end: 'top 50%', scrub: scrub(0.8) } });
        restand = () => {
            stand();
            if (away.part < 1) leave();
        };
        turn('.manifesto', 'top 50%', 'bottom 40%', { explode: 0, yaw: -1.05 }, { explode: 1, yaw: -0.25 });
        turn('.ways', 'top 70%', 'bottom 30%', { yaw: -0.25, pitch: 0.52, alpha: 0.5 * dim }, { yaw: 0.85, pitch: 0.3, alpha: 0.3 * dim });
        turn('.gallery', 'top 90%', 'top 20%', { alpha: 0.3 * dim }, { alpha: 0.05 });
        turn('.index', 'top 90%', 'top 30%', { alpha: 0.05, x: 0, yaw: 0.85 }, { alpha: 0.32 * dim, x: side, yaw: 1.5 });
        turn('.outro', 'top 95%', 'bottom bottom', { explode: 1, close: 0, x: side, yaw: 1.5, pitch: 0.3, alpha: 0.32 * dim, scale: 1 },
            { explode: 0, close: 1, x: 0, yaw: Math.PI * 2 - 0.62, pitch: 0.44, alpha: 0.75, scale: 1.25 });

        gsap.fromTo('.manifesto__word', { opacity: 0.14 }, { opacity: 1, stagger: 0.1, ease: 'none',
            scrollTrigger: { trigger: '.manifesto', start: 'top 72%', end: 'bottom 58%', scrub: true } });

        gsap.utils.toArray('.way', scope).forEach((way, index) => {
            gsap.timeline({ defaults: { ease: 'none' }, scrollTrigger: { trigger: way, start: 'top 88%', end: 'top 28%', scrub: scrub(0.5) } })
                .fromTo(way.querySelector('.way__fill'), { clipPath: 'inset(-20% 100% -20% 0)' }, { clipPath: 'inset(-20% 0% -20% 0)' }, 0)
                .fromTo(way.querySelector('.way__word'), { xPercent: (index % 2 ? 1 : -1) * (wide ? 5 : 2) }, { xPercent: 0 }, 0)
                .fromTo(way.querySelector('.way__body'), { autoAlpha: 0.12, y: 26 }, { autoAlpha: 1, y: 0 }, 0.35);
        });

        // The newest products come up one after another as their row arrives: each card grows
        // from its foot, so the row never needs more room than it has.
        if (find('.gallery__item')) {
            gsap.timeline({ scrollTrigger: { trigger: '.gallery', start: 'top 92%', end: 'top 34%', scrub: scrub(0.6) } })
                .fromTo('.gallery__item', { scale: 0.86, autoAlpha: 0.2, transformOrigin: '50% 100%' }, { scale: 1, autoAlpha: 1, ease: 'none', stagger: 0.14 }, 0);
        }

        gsap.utils.toArray('.index__row', scope).forEach((row, index) => {
            gsap.fromTo(row, { xPercent: index % 2 ? 7 : 3, autoAlpha: 0.2 }, { xPercent: 0, autoAlpha: 1, ease: 'none',
                scrollTrigger: { trigger: row, start: 'top 96%', end: 'top 62%', scrub: scrub(0.5) } });
            // The category's icon is drawn as its row comes in, by the same scroll.
            const strokes = row.querySelectorAll('.category-icon path');
            if (strokes.length) {
                gsap.fromTo(strokes, { strokeDashoffset: 1 }, { strokeDashoffset: 0, ease: 'none',
                    scrollTrigger: { trigger: row, start: 'top 94%', end: 'top 56%', scrub: scrub(0.5) } });
            }
        });

        // The brands run by themselves and take their speed and direction from the scroll.
        const rows = gsap.utils.toArray('.brands__row', scope);
        const runs = rows.map((line, index) => gsap.fromTo(line, { xPercent: index % 2 ? -50 : 0 }, { xPercent: index % 2 ? 0 : -50, duration: 46, ease: 'none', repeat: -1 }));
        if (runs.length) {
            ScrollTrigger.create({ trigger: '.brands', start: 'top bottom', end: 'bottom top',
                onUpdate: (self) => {
                    const speed = gsap.utils.clamp(-7, 7, self.getVelocity() / 240);
                    const pace = (Math.abs(speed) < 1 ? 1 : Math.abs(speed)) * (self.direction < 0 ? -1 : 1);
                    runs.forEach((run) => gsap.to(run, { timeScale: pace, duration: 0.35, overwrite: true }));
                } });
        }

        if (find('.outro__link')) {
            gsap.fromTo('.outro__link', { yPercent: 28, autoAlpha: 0.2 }, { yPercent: 0, autoAlpha: 1, ease: 'none',
                scrollTrigger: { trigger: '.outro', start: 'top 92%', end: 'top 38%', scrub: scrub(0.5) } });
        }

        // The pointer turns the whole scene a little, each layer by its distance: the marks, the
        // parts and the laptop on the canvas, and with the laptop the showcase on its screen.
        let look;
        if (wide && mouse) {
            look = (event) => {
                const lookX = event.clientX / window.innerWidth - 0.5;
                const lookY = event.clientY / window.innerHeight - 0.5;
                gsap.to(pose, { lookX, lookY, duration: 0.9, ease: 'power2.out', overwrite: 'auto', onUpdate: render });
            };
            window.addEventListener('pointermove', look, { passive: true });
        }

        return () => {
            if (look) window.removeEventListener('pointermove', look);
            restand = undefined;
            stage?.detach();
            ScrollTrigger.removeEventListener('refresh', measure);
            ScrollTrigger.removeEventListener('scrollEnd', settle);
            if (glide) {
                gsap.ticker.remove(glideTick);
                gsap.ticker.lagSmoothing(500, 33);
                glide.destroy();
            }
        };
    });
    // Photos change the page's height as they load; the scroll positions are measured again then.
    window.addEventListener('load', ScrollTrigger.refresh);
});
onBeforeUnmount(() => {
    window.removeEventListener('load', ScrollTrigger.refresh);
    window.removeEventListener('resize', onResize);
    document.removeEventListener('focusin', keepClear);
    clearTimeout(resized);
    watcher?.disconnect();
    slider?.stop();
    media?.revert();
});
</script>

<template>
    <Head :title="t('home.title')" />
    <main ref="root" class="catalog-page home-page">
        <LaptopWire ref="wire" />
        <StoreMasthead />

        <section :class="['hero', { 'hero--screen': screen.length }]">
            <h1 class="hero__words" :aria-label="t('home.headline')">
                <span v-for="(word, index) in words" :key="index" :class="['hero__word', `hero__word--${index}`]" aria-hidden="true"><span class="hero__word-inner">{{ word }}</span>{{ ' ' }}</span>
            </h1>
            <div v-if="screen.length" ref="plate" class="hero__screen">
                <div class="hero__screen-face">
                    <ul class="hero__panes" :aria-label="t('home.showcase')">
                        <li v-for="(product, index) in screen" :key="product.id" :class="['hero__pane', { 'is-open': index === opened, 'hero__pane--specs': specs[index].length }]" @pointerenter="openRow(index, $event)" @focusin="openRow(index, $event)">
                            <Link :href="product.url" data-transition-scope>
                                <span class="hero__pane-photo" data-transition-photo><img v-if="product.image" :src="product.image" alt="" decoding="async" /></span>
                                <span class="hero__pane-body">
                                    <span class="hero__pane-no" aria-hidden="true">{{ padded(index + 1) }}</span>
                                    <span class="hero__pane-kind">{{ kindOf(product) }}</span>
                                    <strong class="hero__pane-title">{{ titleOf(product) }}</strong>
                                    <span v-if="specs[index].length" class="hero__pane-specs">
                                        <span v-for="spec in specs[index]" :key="spec.key"><span class="sr-only">{{ spec.name }}: </span>{{ spec.value }}</span>
                                    </span>
                                    <em v-if="product.price !== null" class="hero__pane-price"><small v-if="priceFrom(product)" class="price-from">{{ priceFrom(product) }}</small> {{ formatPrice(product.price, product.currency) }}</em>
                                    <svg class="hero__pane-go" viewBox="0 0 20 20" aria-hidden="true"><path d="M3 10h13m-5-5 5 5-5 5" /></svg>
                                </span>
                            </Link>
                        </li>
                    </ul>
                    <i class="hero__screen-scan" aria-hidden="true"></i>
                </div>
            </div>
            <div class="hero__foot">
                <div class="hero__copy">
                    <p>{{ t('home.lead') }}</p>
                    <div class="hero__actions">
                        <Link href="/catalog" class="hero__cta">
                            <span class="hero__cta-label">{{ t('home.openCatalog') }}<svg viewBox="0 0 20 20" aria-hidden="true"><path d="M3 10h13m-5-5 5 5-5 5" /></svg></span>
                            <small v-if="catalogNote">{{ catalogNote }}</small>
                        </Link>
                        <HomeSearch />
                    </div>
                </div>
                <dl class="hero__stats">
                    <div v-if="stats.lowest"><dt>{{ t('home.statLowest') }}</dt><dd><DecodeText :text="formatPrice(stats.lowest.price, stats.lowest.currency)" :delay="900" /></dd></div>
                    <div><dt>{{ t('home.statProducts') }}</dt><dd><DecodeText :text="number(stats.products)" :delay="980" /></dd></div>
                    <div><dt>{{ t('home.statInStock') }}</dt><dd><DecodeText :text="number(stats.in_stock)" :delay="1060" /></dd></div>
                    <div v-if="updated"><dt>{{ t('home.statUpdated') }}</dt><dd>{{ updated }}</dd></div>
                </dl>
            </div>
        </section>

        <section class="manifesto">
            <p :aria-label="t('home.manifesto')"><span v-for="(word, index) in manifesto" :key="index" class="manifesto__word" aria-hidden="true">{{ word }}</span></p>
        </section>

        <section v-if="ways.length" class="ways">
            <article v-for="way in ways" :key="way.key" :class="['way', `way--${way.key}`]">
                <h2 class="way__word" :aria-label="way.word"><span class="way__outline" aria-hidden="true">{{ way.word }}</span><span class="way__fill" aria-hidden="true">{{ way.word }}</span></h2>
                <div class="way__body">
                    <p class="way__text">{{ way.text }}</p>
                    <p v-if="way.lowest" class="way__price"><small>{{ t('from') }}</small><span>{{ formatPrice(way.lowest.price, way.lowest.currency) }}</span></p>
                    <div class="way__go">
                        <span class="way__count">{{ productCount(way.count) }}</span>
                        <Link :href="way.href" class="way__link">{{ way.link }}<svg viewBox="0 0 20 20" aria-hidden="true"><path d="M3 10h13m-5-5 5 5-5 5" /></svg></Link>
                    </div>
                </div>
            </article>
        </section>

        <section v-if="arrivals.length" class="gallery" :aria-label="t('home.arrivals')">
            <div ref="track" class="gallery__track">
                <header class="gallery__head">
                    <h2><span v-for="(word, index) in arrivalWords" :key="index" class="gallery__head-line">{{ word }}</span></h2>
                    <Link href="/catalog">{{ t('home.openCatalog') }}</Link>
                </header>
                <Link v-for="(product, index) in arrivals" :key="product.id" :href="product.url" class="gallery__item" data-transition-scope>
                    <span class="gallery__photo" data-transition-photo><img v-if="product.image" :src="product.image" :alt="titleOf(product)" loading="lazy" decoding="async" /></span>
                    <span class="gallery__meta"><span>{{ padded(index + 1) }}</span><span>{{ product.brand || categoryName(product.category) }}</span><span :class="`stock stock--${product.stock_status}`">{{ t(`stock.${product.stock_status}`, product.stock_status) }}</span></span>
                    <strong class="gallery__title">{{ titleOf(product) }}</strong>
                    <span class="gallery__price" :class="{ 'gallery__price--none': product.price === null }"><small v-if="priceFrom(product)" class="price-from">{{ priceFrom(product) }}</small> {{ formatPrice(product.price, product.currency) }}</span>
                </Link>
                <Link href="/catalog" class="gallery__more"><span>{{ t('home.catalogWord') }}</span><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M3 10h13m-5-5 5 5-5 5" /></svg><small>{{ productCount(stats.products) }}</small></Link>
            </div>
            <div v-if="!(row.start && row.end)" class="gallery__bar">
                <span class="gallery__progress" aria-hidden="true"><i :style="{ transform: `scaleX(${Math.max(0.04, row.progress)})` }"></i></span>
                <button type="button" :aria-label="t('home.previous')" :disabled="row.start" @click="slider?.page(-1)"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M17 10H4m5-5-5 5 5 5" /></svg></button>
                <button type="button" :aria-label="t('home.next')" :disabled="row.end" @click="slider?.page(1)"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M3 10h13m-5-5 5 5-5 5" /></svg></button>
            </div>
        </section>
        <section v-else class="gallery gallery--empty"><p>{{ t('home.emptyBench') }}</p></section>

        <section v-if="categories.length" class="index">
            <h2 class="home-label">{{ t('home.categories') }}</h2>
            <Link v-for="category in categories" :key="category.slug" :href="catalogUrl({ category: category.slug })" class="index__row">
                <CategoryIcon :names="category.icons" />
                <span class="index__name">{{ categoryName(category) }}<sup>{{ number(category.count) }}</sup></span>
                <span v-if="category.lowest" class="index__price">{{ fromPrice(category.lowest) }}</span>
                <svg class="index__arrow" viewBox="0 0 20 20" aria-hidden="true"><path d="M3 10h13m-5-5 5 5-5 5" /></svg>
            </Link>
        </section>

        <section v-if="brands.length" class="brands" :aria-label="t('home.brands')">
            <h2 class="home-label">{{ t('home.brands') }}</h2>
            <div v-for="line in 2" :key="line" class="brands__line" :aria-hidden="line === 2 ? 'true' : undefined">
                <div class="brands__row">
                    <Link v-for="(brand, index) in brandLoop" :key="`${line}-${index}`" :href="catalogUrl({ 'brands[]': brand.name })"
                        :tabindex="line === 2 || index >= brands.length ? -1 : undefined" :aria-hidden="index >= brands.length ? 'true' : undefined">{{ brand.name }}<sup>{{ number(brand.count) }}</sup></Link>
                </div>
            </div>
        </section>

        <section class="outro">
            <ul v-if="budgets" class="outro__budgets" :aria-label="t('home.budgets')">
                <li v-for="range in budgets.ranges" :key="`${range.min}-${range.max}`">
                    <Link :href="catalogUrl(budgetQuery(range))"><strong>{{ budgetLabel(range) }}</strong><span>{{ productCount(range.count) }}</span></Link>
                </li>
            </ul>
            <p class="outro__lead">{{ t('home.justLook') }}</p>
            <Link href="/catalog" class="outro__link" :aria-label="t('home.openCatalog')"><span>{{ t('home.catalogWord') }}</span><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M3 10h13m-5-5 5 5-5 5" /></svg></Link>
            <p v-if="catalogNote" class="outro__count">{{ catalogNote }}</p>
        </section>

        <StoreContacts />
        <footer class="catalog-footer"><Link href="/catalog">{{ t('home.openCatalog') }}</Link><AccountLink /></footer>

        <div v-if="tape.length" class="home-tape" aria-hidden="true">
            <div ref="tapeRun" class="home-tape__run"><span v-for="(item, index) in tape" :key="index" class="home-tape__item">{{ item.title }}<b v-if="item.price">{{ item.price }}</b></span></div>
        </div>

        <aside v-if="rail.ticks.length > 2" ref="railLine" class="home-rail" aria-hidden="true">            <span class="home-rail__count">{{ padded(rail.index + 1) }}<i>/</i>{{ padded(rail.ticks.length) }}</span>
            <span class="home-rail__track"><i v-for="(tick, index) in rail.ticks" :key="index" :class="{ passed: index <= rail.index }" :style="{ top: `${tick * 100}%` }"></i><b></b></span>
        </aside>

        <Link ref="dock" href="/catalog" :class="['home-dock', { 'home-dock--shown': dockShown }]" :aria-hidden="dockShown ? undefined : 'true'" :tabindex="dockShown ? undefined : -1">
            <span>{{ t('home.catalogWord') }}</span><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M3 10h13m-5-5 5 5-5 5" /></svg>
        </Link>
    </main>
</template>
