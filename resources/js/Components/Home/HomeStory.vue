<script setup>
import { Link, usePage } from '@inertiajs/vue3';
import { gsap } from 'gsap';
import { ScrollTrigger } from 'gsap/ScrollTrigger';
import Lenis from 'lenis';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import CatalogDock from './CatalogDock.vue';
import HomeRail from './HomeRail.vue';
import LineScene from './LineScene.vue';
import DecodeText from '../DecodeText.vue';
import StoreFooter from '../StoreFooter.vue';
import { LIGHT } from '../../homeLight';
import { bigWords, howToBuy, wayWords } from '../../homeStoryWords';
import { useI18n } from '../../i18n';
import { shiftIntoSight } from '../../keepInSight';
import { showActs, stillFigures } from '../../lineShow';
import { usePrice } from '../../price';
import '../../../css/home.css';

// The start page below its first screen (decisions of 2026-11-23, 2026-11-25 and 2026-11-27): a scene tied to the
// scroll whose one job is to open the catalog. Every number, price and condition named comes from the catalog as it is
// (resources/js/homeStoryWords.js); nothing is promised that the shop did not decide.
// One scene of lines runs behind all of it (decision of 2026-12-24; resources/js/lineShow.js): the scroll draws a laptop,
// takes it apart and turns its lines into one figure for every part of the page, and back into the laptop. The page keeps a
// place for each figure beside or over its text; where words cross the scene they have a quiet ground of their own
// (`--veil` in home.css). The letters of the big words take part: they settle, slide and lean with the scroll.
// Around it the page has depth (decision of 2026-11-28): registration marks far behind, a rail beside the page that follows
// the scroll, and a scroll that glides under a mouse wheel. All of it is tied to the scroll; nothing runs by itself.
// Until 2026-12-23 this was the whole page. Now a screen of things to press stands above it (FirstScreen.vue), and this
// part is fetched and drawn after it. Its scroll is counted from `lead`, the scroll at which its own first scene stands
// where it stood when it was the top of the page: under the header.
const props = defineProps({
    arrivals: { type: Array, required: true },
    conditions: { type: Array, default: () => [] },
    ways: { type: Array, required: true },
    brands: { type: Array, required: true },
    budgets: { type: Object, default: null },
    stats: { type: Object, required: true },
});
const emit = defineEmits(['drawn']);
const { t, locale, localeTag, productCount, translatedText } = useI18n();
const { formatPrice, cardPrice } = usePrice();
const visit = usePage();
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
const words = computed(() => bigWords(t, props.conditions));
// A big word in letters, each of which moves by itself. One letter with its mark is one letter.
const lettersOf = (word) => [...word.normalize('NFC')];
// Word by word, a dash with the word before it: a line does not begin with one.
const manifesto = computed(() => howToBuy(t, visit.props.shop).split(/ (?!–)/));
const catalogNote = computed(() => (props.stats.products
    ? [productCount(props.stats.products), fromPrice(props.stats.lowest)].filter(Boolean).join(' · ')
    : null));
const ways = computed(() => props.ways.map((way) => ({ ...way, ...wayWords(t, way) })));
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
// Where the page leaves the scene room, in the window's pixels: by the first scene's words once that scene stands under the
// header, beside the text about the shop, on a stretch of the page of its own, over the words of a way, and beside a short one. On a narrow window the first scene keeps a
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
        const over = space(8, header + 4, across - 8, down * 0.58);
        return { rest: space(page.left, header + slot.offsetTop, page.right, header + slot.offsetTop + slot.offsetHeight), beside: alone, stage: alone, over, corner: over };
    }
    const words = page.left + Math.max(...[...root.value.querySelectorAll('.hero__word-inner')].map((line) => line.offsetWidth));

    return {
        // The frame of the lid is a line and may pass behind the ends of the words.
        rest: space(words - across * 0.09, header + margin * 0.5, page.right, header + find('.hero__foot').offsetTop + margin),
        beside: space(find('.manifesto p').getBoundingClientRect().right - across * 0.12, header + margin, page.right, down - margin),
        stage: alone,
        over: space(page.left, header, page.right, down * 0.64),
        // The word of this way is short and stands at the right: the figure has the left and may pass behind the word's edge.
        corner: space(page.left, header, page.left + page.width * 0.7, down * 0.76),
    };
};
onMounted(async () => {
    emit('drawn');
    await nextTick();
    if (!root.value) return;
    const scope = root.value;
    findLead();
    const { show, render } = wire.value;
    const find = (selector) => scope.querySelector(selector);
    fitPoster();
    fittedWidth = window.innerWidth;
    fittedHeight = window.innerHeight;
    document.fonts?.ready.then(refit);
    window.addEventListener('resize', onResize);

    dock.value.between(find('.hero'), find('.outro__link'));
    // A busy browser hands over several changes at once, the oldest first: only the last of them says where the page is now.
    // Read by the first, a quick way down left the scene hidden for as long as the visitor stayed below.
    threshold = new IntersectionObserver((entries) => {
        away.value = !entries.at(-1).isIntersecting;
        wire.value?.rest(away.value);
    }, { rootMargin: '0px 0px -1px' });
    threshold.observe(scope);

    media = gsap.matchMedia(scope);
    // `any` is always true: a page where nothing else is - a phone that asked for less motion - would not be set up at all.
    media.add({ any: 'all', motion: '(prefers-reduced-motion: no-preference)', wide: '(min-width: 900px)', mouse: '(hover: hover) and (pointer: fine)' }, (context) => {
        const { motion, wide, mouse } = context.conditions;
        Object.assign(show, { acts: [], figures: null, plain: !wide, scroll: 0, lift: 0, lookX: 0, lookY: 0 });
        const placeOf = (element) => {
            const { top, bottom } = element.getBoundingClientRect();
            return { top: top + window.scrollY, bottom: bottom + window.scrollY };
        };
        if (!motion) {
            // A still page: one figure stands drawn at each part of it and passes with that part; nothing flies or turns.
            entered.value = true;
            restand = () => {
                findLead();
                const parts = { hero: find('.hero'), stage: find('.stage--apart'), brands: find('.brands'), outro: find('.outro') };
                show.figures = stillFigures({
                    wide, header, width: document.documentElement.clientWidth, height: window.innerHeight, rooms: roomsOf(wide),
                    ...Object.fromEntries(Object.entries(parts).map(([name, element]) => [name, element && placeOf(element)])),
                    ways: gsap.utils.toArray('.way', scope).map((way) => ({ key: way.dataset.way, ...placeOf(way) })),
                });
                show.scroll = window.scrollY;
                render();
            };
            restand();
            const pass = () => {
                show.scroll = window.scrollY;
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

        // The one entrance: the three lines rise into place letter by letter, once, when the scene comes into view. The laptop
        // beside them is drawn by the scroll.
        const entrance = gsap.timeline({ paused: true, defaults: { ease: 'power3.out' } });
        gsap.utils.toArray('.hero__word-inner', scope).forEach((word, index) => {
            entrance.from(word.children, { yPercent: 115, duration: 0.7, stagger: 0.028 }, 0.05 + index * 0.1);
        });
        entrance.from('.hero__foot > *', { autoAlpha: 0, y: 18, duration: 0.5, stagger: 0.08 }, 0.5);

        ScrollTrigger.create({ trigger: '.hero', start: 'top 72%', once: true, onEnter: () => { entered.value = true; entrance.play(); } });

        // From here on the scroll is the clock. No scene holds the page in place: every section is
        // passed like any other, so each one below is measured where it stands.
        // The scene follows the scroll over the whole page, and with it the marks behind
        // it, the rail beside the page, and a lean of the poster words with the scroll's speed.
        let tapeLoop = 0;
        const runTape = () => {
            if (tapeRun.value && tapeLoop > 0) tapeRun.value.style.transform = `translate3d(0, ${(((show.scroll * 0.5) % tapeLoop) - tapeLoop).toFixed(1)}px, 0)`;
        };
        // The acts' places in the scroll, measured with the page: what is drawn follows from the scroll alone.
        const measure = () => {
            findLead();
            const stretch = (target) => {
                const { top, bottom } = placeOf(target);
                return { top: top - lead, bottom: bottom - lead };
            };
            const max = Math.max(1, ScrollTrigger.maxScroll(window) - lead);
            show.scroll = window.scrollY - lead;
            show.lift = Math.max(0, liftAt(window.scrollY));
            rail.value?.measure(gsap.utils.toArray(':scope > section', scope).map((section) => section.getBoundingClientRect().top + window.scrollY - lead), max, Math.max(0, show.scroll));
            tapeLoop = tapeRun.value ? tapeRun.value.scrollHeight / 2 : 0;
            show.acts = showActs({
                wide, header, width: document.documentElement.clientWidth, height: window.innerHeight, max, rooms: roomsOf(wide),
                manifesto: stretch(find('.manifesto')), stage: stretch(find('.stage--apart')), foot: stretch(find('.stage--foot')), outro: stretch(find('.outro')),
                ways: gsap.utils.toArray('.way', scope).map((way) => ({ key: way.dataset.way, ...stretch(way) })), brands: find('.brands') && stretch(find('.brands')),
            });
            wire.value.prepare();
            runTape();
            render();
        };
        // Only the words on the screen lean; one that leaves it straightens up.
        const leaning = gsap.utils.toArray('.way__word, .brands__line, .outro__link > span', scope).map((word) => {
            const lean = gsap.quickTo(word, 'skewY', { duration: 0.6, ease: 'power3.out' });
            const straighten = () => lean(0);
            return { lean, seen: ScrollTrigger.create({ trigger: word, start: 'top bottom', end: 'bottom top', onLeave: straighten, onLeaveBack: straighten }) };
        });
        const leanAll = (angle) => leaning.forEach(({ lean, seen }) => { if (seen.isActive) lean(angle); });
        const settle = () => leanAll(0);
        ScrollTrigger.create({ start: 0, end: 'max',
            onUpdate: (self) => {
                show.scroll = self.scroll() - lead;
                show.lift = Math.max(0, liftAt(self.scroll()));
                rail.value?.follow(Math.max(0, show.scroll));
                leanAll(gsap.utils.clamp(-4.5, 4.5, self.getVelocity() / -520));
                runTape();
                render();
            } });
        ScrollTrigger.addEventListener('refresh', measure);
        ScrollTrigger.addEventListener('scrollEnd', settle);
        measure();

        // The lines of the headline slide against each other from the moment the scene moves on, and their letters go up out of
        // their lines one after another.
        const leaving = gsap.timeline({ defaults: { ease: 'none' }, scrollTrigger: { trigger: '.hero', start: () => lead, end: 'bottom top', scrub: scrub(0.4) } })
            .to('.hero__word--0', { xPercent: wide ? -9 : -14, duration: 1 }, 0)
            .to('.hero__word--1', { xPercent: wide ? 16 : 22, duration: 1 }, 0)
            .to('.hero__word--2', { xPercent: wide ? -6 : -10, duration: 1 }, 0)
            .to('.hero__foot', { autoAlpha: 0, y: -50, duration: 0.7 }, 0.3);
        gsap.utils.toArray('.hero__word-inner', scope).forEach((word, index) => {
            leaving.to(word.children, { y: () => -word.offsetHeight * 1.15, ease: 'power1.in', duration: 0.3, stagger: 0.25 / word.children.length }, 0.12 + index * 0.17);
        });
        // In a wide window the figures pass over the laptop: they are gone before they stand in the middle of it.
        if (wide) leaving.to('.hero__stats', { autoAlpha: 0, duration: 0.18 }, 0.12);

        gsap.fromTo('.manifesto__word', { opacity: 0.14, y: '0.55em', rotation: 5 }, { opacity: 1, y: 0, rotation: 0, duration: 0.5, stagger: 0.1, ease: 'power1.out',
            scrollTrigger: { trigger: '.manifesto', start: 'top 78%', end: 'bottom 62%', scrub: scrub(0.3) } });

        // The letters of a big word come from below and from above by turns and settle one after another. A word set twice, as an
        // outline and as its filling, moves both copies of a letter as one.
        const settleLetters = (timeline, copies, far, up) => {
            const count = copies[0].children.length;
            for (let index = 0; index < count; index++) {
                timeline.fromTo(copies.map((copy) => copy.children[index]), { yPercent: index % 2 ? up : far, rotation: index % 2 ? -7 : 9 }, { yPercent: 0, rotation: 0, ease: 'power2.out', duration: 0.5 }, (0.5 * index) / count);
            }
        };
        gsap.utils.toArray('.way', scope).forEach((way, index) => {
            const word = way.querySelector('.way__word');
            const side = index % 2 ? 1 : -1;
            const coming = gsap.timeline({ defaults: { ease: 'none' }, scrollTrigger: { trigger: word, start: 'top 104%', end: 'top 62%', scrub: scrub(0.4) } })
                .fromTo(way.querySelector('.way__fill'), { clipPath: 'inset(-80% 100% -80% 0)' }, { clipPath: 'inset(-80% 0% -80% 0)', duration: 0.75 }, 0.25);
            settleLetters(coming, [way.querySelector('.way__outline'), way.querySelector('.way__fill')], 62, -34);
            // Settled, the word goes on sideways with the page while its text stands.
            gsap.fromTo(word, { xPercent: 0 }, { xPercent: side * (wide ? -5 : -3), ease: 'none', immediateRender: false, scrollTrigger: { trigger: word, start: 'top 45%', end: 'bottom top', scrub: scrub(0.4) } });
            // What the way says, costs and leads to is lit by its own place, not by its word's (resources/js/homeLight.js).
            const body = way.querySelector('.way__body');
            gsap.fromTo(body, { autoAlpha: 0.12, y: 26 }, { autoAlpha: 1, y: 0, ease: 'none', scrollTrigger: { trigger: body, ...LIGHT, scrub: scrub(0.25) } });
        });

        // The brands run by themselves and take their speed and direction from the scroll.
        const rows = gsap.utils.toArray('.brands__row', scope);
        // They stand still while nobody sees them: a row that ran out of sight kept the whole page drawing itself, even
        // left alone at its top. Each starts deep in its loop, so a scroll back up never runs it to its beginning.
        const runs = rows.map((line, index) => gsap.fromTo(line, { xPercent: index % 2 ? -50 : 0 }, { xPercent: index % 2 ? 0 : -50, duration: 46, ease: 'none', repeat: -1, paused: true }).totalTime(46 * 100));
        let seen = false;
        let held = false;
        const rest = (run, index) => run.paused(!seen || (held && index === 0));
        // Only the first writing of the names in the first row takes the focus, and the run has mostly carried it off. While
        // a link there has the keyboard's focus the row stands, moved so that the link is in the window.
        const holdRow = (event) => {
            if (!event.target.matches(':focus-visible')) return;
            held = true;
            runs.forEach(rest);
            const { left, right } = event.target.getBoundingClientRect();
            const shift = shiftIntoSight(left, right, 24, document.documentElement.clientWidth - 24);
            gsap.to(rows[0], { x: gsap.getProperty(rows[0], 'x') + shift, duration: 0.25, ease: 'power2.out', overwrite: 'auto' });
        };
        // The row runs on from where it was moved to: both halves of the loop look the same, so nothing jumps.
        const releaseRow = (event) => {
            if (!held || rows[0].contains(event.relatedTarget)) return;
            held = false;
            gsap.killTweensOf(rows[0], 'x');
            const gone = gsap.getProperty(rows[0], 'xPercent') / 50 + gsap.getProperty(rows[0], 'x') / (rows[0].offsetWidth / 2);
            gsap.set(rows[0], { x: 0 });
            runs[0].totalTime(46 * (100 + gsap.utils.wrap(0, 1, -gone)));
            runs.forEach(rest);
        };
        if (runs.length) {
            rows[0].addEventListener('focusin', holdRow);
            rows[0].addEventListener('focusout', releaseRow);
            ScrollTrigger.create({ trigger: '.brands', start: 'top bottom', end: 'bottom top',
                onToggle: (self) => { seen = self.isActive; runs.forEach(rest); },
                onUpdate: (self) => {
                    const speed = gsap.utils.clamp(-7, 7, self.getVelocity() / 240);
                    const pace = (Math.abs(speed) < 1 ? 1 : Math.abs(speed)) * (self.direction < 0 ? -1 : 1);
                    runs.forEach((run) => gsap.to(run, { timeScale: pace, duration: 0.35, overwrite: true }));
                } });
        }

        if (find('.outro__link')) {
            const last = gsap.timeline({ defaults: { ease: 'none' }, scrollTrigger: { trigger: '.outro__link', start: 'top 104%', end: 'top 56%', scrub: scrub(0.4) } })
                .fromTo('.outro__link svg', { xPercent: -160, autoAlpha: 0 }, { xPercent: 0, autoAlpha: 1, duration: 0.4 }, 0.6);
            // Its letters all come from below: a line of text stands right above them.
            settleLetters(last, [find('.outro__link > span')], 90, 40);
        }

        // The pointer turns the whole scene a little, each layer by its distance: the marks and the figure on the canvas.
        let look;
        if (wide && mouse) {
            look = (event) => {
                if (away.value) return;
                const lookX = event.clientX / window.innerWidth - 0.5;
                const lookY = event.clientY / window.innerHeight - 0.5;
                gsap.to(show, { lookX, lookY, duration: 0.9, ease: 'power2.out', overwrite: 'auto', onUpdate: render });
            };
            window.addEventListener('pointermove', look, { passive: true });
        }

        return () => {
            if (look) window.removeEventListener('pointermove', look);
            rows[0]?.removeEventListener('focusin', holdRow);
            rows[0]?.removeEventListener('focusout', releaseRow);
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
        <LineScene ref="wire" />

        <section class="hero">
            <h2 class="hero__words" :aria-label="words.join(' ')">
                <span v-for="(word, index) in words" :key="index" :class="['hero__word', `hero__word--${index}`]" aria-hidden="true"><span class="hero__word-inner"><i v-for="(letter, place) in lettersOf(word)" :key="place" :class="{ gap: letter === ' ' }">{{ letter }}</i></span>{{ ' ' }}</span>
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
            <p><template v-for="(word, index) in manifesto" :key="index"><span class="manifesto__word">{{ word }}</span>{{ ' ' }}</template></p>
        </section>

        <!-- A stretch of the page that is the scene's own: here the laptop fills the window in pieces, with nothing over it. -->
        <div class="stage stage--apart" aria-hidden="true"></div>

        <section v-if="ways.length" class="ways">
            <article v-for="way in ways" :key="way.key" :data-way="way.key" :class="['way', `way--${way.key}`]">
                <h2 class="way__word" :aria-label="way.word"><span class="way__outline" aria-hidden="true"><i v-for="(letter, place) in lettersOf(way.word)" :key="place" :class="{ gap: letter === ' ' }">{{ letter }}</i></span><span class="way__fill" aria-hidden="true"><i v-for="(letter, place) in lettersOf(way.word)" :key="place" :class="{ gap: letter === ' ' }">{{ letter }}</i></span></h2>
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

        <!-- And another, where everything flies together into the laptop again. -->
        <div class="stage stage--foot" aria-hidden="true"></div>

        <section class="outro">
            <p v-if="budgets" class="outro__lead">{{ t('home.startWithBudget') }}</p>
            <ul v-if="budgets" class="outro__budgets" :aria-label="t('home.budgets')">
                <li v-for="range in budgets.ranges" :key="`${range.min}-${range.max}`">
                    <Link :href="catalogUrl(budgetQuery(range))"><strong>{{ budgetLabel(range) }}</strong><span>{{ productCount(range.count) }}</span></Link>
                </li>
            </ul>
            <Link href="/catalog" class="outro__link" :aria-label="t('home.openCatalog')"><span><i v-for="(letter, place) in lettersOf(t('home.catalogWord'))" :key="place">{{ letter }}</i></span><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M3 10h13m-5-5 5 5-5 5" /></svg></Link>
            <p v-if="catalogNote" class="outro__count">{{ catalogNote }}</p>
        </section>

        <StoreFooter />

        <div v-if="tape.length" class="home-tape" aria-hidden="true">
            <div ref="tapeRun" class="home-tape__run"><span v-for="(item, index) in tape" :key="index" class="home-tape__item">{{ item.title }}<b>{{ item.price }}</b></span></div>
        </div>

        <HomeRail ref="rail" />
        <CatalogDock ref="dock" />
    </div>
</template>
