<script setup>
import { Link } from '@inertiajs/vue3';
import { gsap } from 'gsap';
import { ScrollTrigger } from 'gsap/ScrollTrigger';
import Lenis from 'lenis';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import CatalogDock from './CatalogDock.vue';
import HomeRail from './HomeRail.vue';
import LaptopWire from './LaptopWire.vue';
import AccountLink from '../AccountLink.vue';
import DecodeText from '../DecodeText.vue';
import StoreContacts from '../StoreContacts.vue';
import { LIGHT } from '../../homeLight';
import { useI18n } from '../../i18n';
import { fitIn } from '../../laptopWire';
import { OPEN, showPlaces, standAt } from '../../laptopShow';
import { usePrice } from '../../price';
import '../../../css/home.css';

// The start page below its first screen (decisions of 2026-11-23, 2026-11-25 and 2026-11-27): a scene tied to the
// scroll whose one job is to open the catalog, and its hook is the price. A laptop drawn in lines
// stays behind the page; scrolling opens it, takes it apart and closes it again. Every number and
// price shown comes from the catalog as it is; nothing is promised that the shop did not decide.
// Around the laptop the page has depth (decision of 2026-11-28): registration marks far behind,
// loose parts in flight at their own pace, a rail beside the page that follows the scroll, and a
// scroll that glides under a mouse wheel. All of it is tied to the scroll; nothing runs by itself.
// The laptop is a background and its coming apart is what there is to watch (decision of 2026-12-24): nothing of the page is
// laid onto it, and two stretches of the page are left to it alone (resources/js/laptopShow.js).
// Until 2026-12-23 this was the whole page. Now a screen of things to press stands above it (FirstScreen.vue), and this
// part is fetched and drawn after it. Its scroll is counted from `lead`, the scroll at which its own first scene stands
// where it stood when it was the top of the page: under the header.
const props = defineProps({
    arrivals: { type: Array, required: true },
    ways: { type: Array, required: true },
    brands: { type: Array, required: true },
    budgets: { type: Object, default: null },
    stats: { type: Object, required: true },
});
const emit = defineEmits(['drawn']);
const { t, locale, localeTag, productCount, translatedText } = useI18n();
const { formatPrice, cardPrice } = usePrice();
const root = ref(null);
// What is fixed to the window - the drawing, the tape, the rail - is not drawn while the first screen fills it.
const away = ref(true);
// The numbers of the first scene are read in when it comes into view.
const entered = ref(false);
const wire = ref(null);
// What changes while the page is scrolled is drawn by parts of its own (decision of 2026-12-23): the rail beside the
// page, the fixed button. Kept here, each change would draw the whole page again.
const dock = ref(null);
const rail = ref(null);
// The tape down the left edge: what the catalog holds, set on its side and running against the
// scroll (decision of 2026-11-30). It is written out twice, so the run has no end.
const tapeRun = ref(null);
const tape = computed(() => {
    const items = props.arrivals.slice(0, 8).map((product) => ({ title: titleOf(product), price: cardPrice(product) }));
    if (!items.length) return [];
    const once = Array.from({ length: Math.ceil(8 / items.length) }, () => items).flat();

    return [...once, ...once];
});
const number = (value) => new Intl.NumberFormat(localeTag.value).format(value);
const updated = computed(() => (props.stats.updated_at
    ? new Intl.DateTimeFormat(localeTag.value, { day: 'numeric', month: 'long' }).format(new Date(props.stats.updated_at))
    : null));
const titleOf = (item) => translatedText(item.translations, 'title') || item.title;
const catalogUrl = (query) => `/catalog?${new URLSearchParams(query)}`;
// "from 390 Kč" wherever the catalog has prices; nothing at all where it has none.
const fromPrice = (lowest) => (lowest ? `${t('from')} ${formatPrice(lowest.price, lowest.currency)}` : null);
const words = computed(() => t('home.words', []));
const manifesto = computed(() => t('home.manifesto').split(' '));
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
    scope.querySelectorAll('.way').forEach((way) => fitLines([way.querySelector('.way__outline')], way.clientWidth, way.querySelector('.way__word')));
    const outro = scope.querySelector('.outro__link');
    if (outro) fitLines([outro], scope.querySelector('.outro').clientWidth);
};
let fittedWidth = 0;
let fittedHeight = 0;
// On a still page: stands the laptop in its room again. With motion the scenes measure it with everything else.
let restand;
// ScrollTrigger keeps asking for frames from the moment it is registered, so a still page, which has no scene for it,
// does not register it.
let scenes = false;
// The safe refresh waits for a scroll in progress to end: measuring the page again under a
// moving finger sets the scroll position and stops the swipe.
const remeasure = () => { if (scenes) ScrollTrigger.refresh(true); };
const refit = async () => {
    await nextTick();
    fittedWidth = window.innerWidth;
    fittedHeight = window.innerHeight;
    fitPoster();
    restand?.();
    remeasure();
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
let threshold;
// The scroll at which the first scene stands under the header, and how far below that place it stands now, as a share
// of the window: the drawing is fixed to the window and comes up with the scene until then.
let lead = 0;
let header = 0;
const findLead = () => {
    header = parseFloat(getComputedStyle(root.value).getPropertyValue('--header')) || 0;
    lead = root.value.getBoundingClientRect().top + window.scrollY - header;
};
const liftAt = (scroll) => (lead - scroll) / window.innerHeight;
// Where the page leaves the laptop room, in the window's pixels: by the first scene's words once that scene stands under the
// header, beside the text about the shop, and on its own stretch of the page. On a narrow window the first scene keeps a
// place for it under the words (`.hero__room`), and the text has nothing beside it. The first scene is measured by its
// layout, not by where its lines and its foot stand at the moment: the scroll has moved those.
const roomsOf = (wide) => {
    const find = (selector) => root.value.querySelector(selector);
    const [across, down, page] = [document.documentElement.clientWidth, window.innerHeight, find('.hero').getBoundingClientRect()];
    const space = (left, top, right, bottom) => ({ left, top, width: Math.max(0, right - left), height: Math.max(0, bottom - top) });
    const margin = down * 0.045;
    const alone = space(wide ? page.left : 8, header + margin, wide ? page.right : across - 8, down - margin);
    if (!wide) {
        const slot = find('.hero__room');
        return { rest: space(page.left, header + slot.offsetTop, page.right, header + slot.offsetTop + slot.offsetHeight), beside: alone, stage: alone };
    }
    const words = page.left + Math.max(...[...root.value.querySelectorAll('.hero__word-inner')].map((line) => line.offsetWidth));

    return {
        // The frame of the lid is a line and may pass behind the ends of the words.
        rest: space(words - across * 0.06, header + margin * 0.5, page.right, header + find('.hero__foot').offsetTop + margin),
        beside: space(find('.manifesto p').getBoundingClientRect().right - across * 0.02, header + margin, page.right, down - margin),
        stage: alone,
    };
};
onMounted(async () => {
    emit('drawn');
    await nextTick();
    if (!root.value) return;
    const scope = root.value;
    findLead();
    const pose = wire.value.pose;
    const field = wire.value.field;
    const render = wire.value.render;
    const find = (selector) => scope.querySelector(selector);
    fitPoster();
    fittedWidth = window.innerWidth;
    fittedHeight = window.innerHeight;
    document.fonts?.ready.then(refit);
    window.addEventListener('resize', onResize);

    dock.value.between(find('.hero'), find('.outro__link'));
    threshold = new IntersectionObserver(([entry]) => {
        away.value = !entry.isIntersecting;
        wire.value?.rest(away.value);
    }, { rootMargin: '0px 0px -1px' });
    threshold.observe(scope);

    media = gsap.matchMedia(scope);
    // `any` is always true: a page where nothing else is - a phone that asked for less motion - would not be set up at all.
    media.add({ any: 'all', motion: '(prefers-reduced-motion: no-preference)', wide: '(min-width: 900px)', mouse: '(hover: hover) and (pointer: fine)' }, (context) => {
        const { motion, wide, mouse } = context.conditions;
        Object.assign(pose, { open: OPEN, close: 0, fade: 1, lift: liftAt(window.scrollY), lookX: 0, lookY: 0 });
        Object.assign(field, { scroll: 0, max: 1, power: 0, parts: true });
        if (!motion) {
            // A still page: the laptop stands taken apart, a drawing in the first scene, on its marks; nothing flies, because
            // nothing may follow the scroll. It is part of the scene and passes with it.
            entered.value = true;
            Object.assign(pose, { explode: 1, yaw: -0.42, pitch: 0.34, alpha: 0.9 });
            Object.assign(field, { power: 0.6, parts: false });
            restand = () => {
                findLead();
                Object.assign(pose, fitIn(pose, roomsOf(wide).rest));
                render();
            };
            restand();
            const pass = () => {
                findLead();
                const lift = gsap.utils.clamp(-1.5, 1.5, liftAt(window.scrollY));
                if (lift === pose.lift) return;
                pose.lift = lift;
                render();
            };
            window.addEventListener('scroll', pass, { passive: true });
            return () => {
                window.removeEventListener('scroll', pass);
                restand = undefined;
            };
        }

        gsap.registerPlugin(ScrollTrigger);
        scenes = true;

        // A mouse wheel moves the page in steps; gliding between them is what lets the layers
        // behind keep their distance. A finger already scrolls smoothly and is left alone.
        let glide;
        let glideTick;
        if (mouse) {
            glide = new Lenis({ lerp: 0.12 });
            glide.on('scroll', ScrollTrigger.update);
            glideTick = (time) => glide.raf(time * 1000);
            // First in the frame: the page moves before anything on it is written, so moving it measures nothing anew.
            gsap.ticker.add(glideTick, false, true);
            gsap.ticker.lagSmoothing(0);
        }
        // The glide already eases the scroll; easing each scene again on top of it would smear them.
        const scrub = (seconds) => (glide ? true : seconds);

        // The one entrance: the lid opens while the three lines rise into place and the depth comes up. It waits for the
        // scene to come into view.
        pose.open = 0;
        pose.fade = 0;
        const entrance = gsap.timeline({ paused: true, defaults: { ease: 'power3.out' }, onUpdate: render })
            .to(pose, { fade: 1, duration: 0.6 }, 0)
            .to(field, { power: 1, duration: 1.4, ease: 'power2.out' }, 0.2)
            .to(pose, { open: OPEN, duration: 1.5, ease: 'power2.inOut' }, 0.05)
            .from('.hero__word-inner', { yPercent: 108, duration: 0.9, stagger: 0.1 }, 0.05)
            .from('.hero__foot > *', { autoAlpha: 0, y: 18, duration: 0.5, stagger: 0.08 }, 0.6);

        ScrollTrigger.create({ trigger: '.hero', start: 'top 72%', once: true, onEnter: () => { entered.value = true; entrance.play(); } });

        // From here on the scroll is the clock. No scene holds the page in place: every section is
        // passed like any other, so each one below is measured where it stands.
        // The depth follows the scroll over the whole page: the parts in flight, the marks behind
        // them, the rail beside the page, and a slight lean of the poster words with the scroll's speed.
        let tapeLoop = 0;
        const runTape = () => {
            if (tapeRun.value && tapeLoop > 0) tapeRun.value.style.transform = `translate3d(0, ${(((field.scroll * 0.5) % tapeLoop) - tapeLoop).toFixed(1)}px, 0)`;
        };
        // The laptop's places in the scroll, measured with the page: where it is follows from the scroll alone.
        let places = [];
        const measure = () => {
            findLead();
            const stretch = (selector) => {
                const { top, bottom } = find(selector).getBoundingClientRect();
                return { top: top + window.scrollY - lead, bottom: bottom + window.scrollY - lead };
            };
            field.scroll = window.scrollY - lead;
            field.max = Math.max(1, ScrollTrigger.maxScroll(window) - lead);
            pose.lift = Math.max(0, liftAt(window.scrollY));
            rail.value?.measure(gsap.utils.toArray(':scope > section', scope).map((section) => section.getBoundingClientRect().top + window.scrollY - lead), field.max, Math.max(0, field.scroll));
            tapeLoop = tapeRun.value ? tapeRun.value.scrollHeight / 2 : 0;
            places = showPlaces({ wide, header, height: window.innerHeight, max: field.max, manifesto: stretch('.manifesto'), stage: stretch('.stage--apart'), ways: stretch(find('.ways') ? '.ways' : '.stage--foot'), foot: stretch('.stage--foot'), outro: stretch('.outro'), rooms: roomsOf(wide) });
            standAt(places, field.scroll, pose);
            runTape();
            render();
        };
        // Only the words on the screen lean; one that leaves it straightens up.
        const leaning = gsap.utils.toArray('.way__word, .outro__link > span', scope).map((word) => {
            const lean = gsap.quickTo(word, 'skewY', { duration: 0.6, ease: 'power3.out' });
            const straighten = () => lean(0);
            return { lean, seen: ScrollTrigger.create({ trigger: word, start: 'top bottom', end: 'bottom top', onLeave: straighten, onLeaveBack: straighten }) };
        });
        const leanAll = (angle) => leaning.forEach(({ lean, seen }) => { if (seen.isActive) lean(angle); });
        const settle = () => leanAll(0);
        ScrollTrigger.create({ start: 0, end: 'max',
            onUpdate: (self) => {
                field.scroll = self.scroll() - lead;
                pose.lift = Math.max(0, liftAt(self.scroll()));
                standAt(places, field.scroll, pose);
                rail.value?.follow(Math.max(0, field.scroll));
                leanAll(gsap.utils.clamp(-1.6, 1.6, self.getVelocity() / -900));
                runTape();
                render();
            } });
        ScrollTrigger.addEventListener('refresh', measure);
        ScrollTrigger.addEventListener('scrollEnd', settle);
        measure();

        const leaving = gsap.timeline({ defaults: { ease: 'none' }, scrollTrigger: { trigger: '.hero', start: 'top top', end: 'bottom top', scrub: scrub(0.6) } })
            .to('.hero__word--0', { xPercent: -5 }, 0)
            .to('.hero__word--1', { xPercent: 6 }, 0)
            .to('.hero__word--2', { xPercent: -3 }, 0)
            .to('.hero__foot', { autoAlpha: 0, y: -50 }, 0);
        // In a wide window the figures pass over the laptop: they are gone before they stand in the middle of it.
        if (wide) leaving.to('.hero__stats', { autoAlpha: 0, duration: 0.18 }, 0.12);

        gsap.fromTo('.manifesto__word', { opacity: 0.14 }, { opacity: 1, stagger: 0.1, ease: 'none',
            scrollTrigger: { trigger: '.manifesto', start: 'top 72%', end: 'bottom 58%', scrub: true } });

        gsap.utils.toArray('.way', scope).forEach((way, index) => {
            gsap.timeline({ defaults: { ease: 'none' }, scrollTrigger: { trigger: way, start: 'top 88%', end: 'top 52%', scrub: scrub(0.5) } })
                .fromTo(way.querySelector('.way__fill'), { clipPath: 'inset(-20% 100% -20% 0)' }, { clipPath: 'inset(-20% 0% -20% 0)' }, 0)
                .fromTo(way.querySelector('.way__word'), { xPercent: (index % 2 ? 1 : -1) * (wide ? 5 : 2) }, { xPercent: 0 }, 0);
            // What the way says, costs and leads to is lit by its own place, not by its word's (resources/js/homeLight.js).
            const body = way.querySelector('.way__body');
            gsap.fromTo(body, { autoAlpha: 0.12, y: 26 }, { autoAlpha: 1, y: 0, ease: 'none', scrollTrigger: { trigger: body, ...LIGHT, scrub: scrub(0.25) } });
        });

        // The brands run by themselves and take their speed and direction from the scroll.
        const rows = gsap.utils.toArray('.brands__row', scope);
        // They stand still while nobody sees them: a row that ran out of sight kept the whole page drawing itself, even
        // left alone at its top. Each starts deep in its loop, so a scroll back up never runs it to its beginning.
        const runs = rows.map((line, index) => gsap.fromTo(line, { xPercent: index % 2 ? -50 : 0 }, { xPercent: index % 2 ? 0 : -50, duration: 46, ease: 'none', repeat: -1, paused: true }).totalTime(46 * 100));
        if (runs.length) {
            ScrollTrigger.create({ trigger: '.brands', start: 'top bottom', end: 'bottom top',
                onToggle: (self) => runs.forEach((run) => run.paused(!self.isActive)),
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
        // parts and the laptop on the canvas.
        let look;
        if (wide && mouse) {
            look = (event) => {
                if (away.value) return;
                const lookX = event.clientX / window.innerWidth - 0.5;
                const lookY = event.clientY / window.innerHeight - 0.5;
                gsap.to(pose, { lookX, lookY, duration: 0.9, ease: 'power2.out', overwrite: 'auto', onUpdate: render });
            };
            window.addEventListener('pointermove', look, { passive: true });
        }

        return () => {
            if (look) window.removeEventListener('pointermove', look);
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
    window.addEventListener('load', remeasure);
});
onBeforeUnmount(() => {
    window.removeEventListener('load', remeasure);
    window.removeEventListener('resize', onResize);
    clearTimeout(resized);
    threshold?.disconnect();
    media?.revert();
});
</script>

<template>
    <div ref="root" :class="['home-story', { 'home-story--away': away }]">
        <LaptopWire ref="wire" />

        <section class="hero">
            <h2 class="hero__words" :aria-label="t('home.headline')">
                <span v-for="(word, index) in words" :key="index" :class="['hero__word', `hero__word--${index}`]" aria-hidden="true"><span class="hero__word-inner">{{ word }}</span>{{ ' ' }}</span>
            </h2>
            <div class="hero__room" aria-hidden="true"></div>
            <div class="hero__foot">
                <div class="hero__copy">
                    <p>{{ t('home.lead') }}</p>
                    <div class="hero__actions">
                        <Link href="/catalog" class="hero__cta">
                            <span class="hero__cta-label">{{ t('home.openCatalog') }}<svg viewBox="0 0 20 20" aria-hidden="true"><path d="M3 10h13m-5-5 5 5-5 5" /></svg></span>
                            <small v-if="catalogNote">{{ catalogNote }}</small>
                        </Link>
                    </div>
                </div>
                <dl class="hero__stats">
                    <div v-if="stats.lowest"><dt>{{ t('home.statLowest') }}</dt><dd><DecodeText :text="formatPrice(stats.lowest.price, stats.lowest.currency)" :delay="900" :ready="entered" /></dd></div>
                    <div><dt>{{ t('home.statProducts') }}</dt><dd><DecodeText :text="number(stats.products)" :delay="980" :ready="entered" /></dd></div>
                    <div><dt>{{ t('home.statInStock') }}</dt><dd><DecodeText :text="number(stats.in_stock)" :delay="1060" :ready="entered" /></dd></div>
                    <div v-if="updated"><dt>{{ t('home.statUpdated') }}</dt><dd>{{ updated }}</dd></div>
                </dl>
            </div>
        </section>

        <section class="manifesto">
            <p :aria-label="t('home.manifesto')"><span v-for="(word, index) in manifesto" :key="index" class="manifesto__word" aria-hidden="true">{{ word }}</span></p>
        </section>

        <!-- A stretch of the page that is the laptop's own: it stands here taken apart, with nothing over it. -->
        <div class="stage stage--apart" aria-hidden="true"></div>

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

        <section v-if="brands.length" class="brands" :aria-label="t('home.brands')">
            <h2 class="home-label">{{ t('home.brands') }}</h2>
            <div v-for="line in 2" :key="line" class="brands__line" :aria-hidden="line === 2 ? 'true' : undefined">
                <div class="brands__row">
                    <Link v-for="(brand, index) in brandLoop" :key="`${line}-${index}`" :href="catalogUrl({ 'brands[]': brand.name })"
                        :tabindex="line === 2 || index >= brands.length ? -1 : undefined" :aria-hidden="index >= brands.length ? 'true' : undefined">{{ brand.name }}<sup>{{ number(brand.count) }}</sup></Link>
                </div>
            </div>
        </section>

        <!-- And another, where it goes back together. -->
        <div class="stage stage--foot" aria-hidden="true"></div>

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
            <div ref="tapeRun" class="home-tape__run"><span v-for="(item, index) in tape" :key="index" class="home-tape__item">{{ item.title }}<b>{{ item.price }}</b></span></div>
        </div>

        <HomeRail ref="rail" />
        <CatalogDock ref="dock" />
    </div>
</template>
