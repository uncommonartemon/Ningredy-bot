<script setup>
import { Link, usePage } from '@inertiajs/vue3';
import { gsap } from 'gsap';
import { ScrollTrigger } from 'gsap/ScrollTrigger';
import Lenis from 'lenis';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import CatalogDock from './CatalogDock.vue';
import HomeDoors from './HomeDoors.vue';
import HomePairs from './HomePairs.vue';
import HomeRail from './HomeRail.vue';
import LineScene from './LineScene.vue';
import StoreFooter from '../StoreFooter.vue';
import { LIGHT } from '../../homeLight';
import { compareLead, compareWords, doorsLead, rangeName, sellerLine, statesWords, takesCart } from '../../homeStoryWords';
import { useI18n } from '../../i18n';
import { shiftIntoSight } from '../../keepInSight';
import { BARE, comparedFigure, figureParts, showActs, stillFigures } from '../../lineShow';
import { usePrice } from '../../price';
import '../../../css/home.css';

// The start page below its first screen answers a buyer's questions one after another (decision of 2026-12-28): which part
// fits my computer, what used saves, whether anything is hidden, who sells, what my money buys. Each has a large line, one
// sentence and something to press. Every number, price and condition named comes from the catalog and the shop's settings as
// they are (resources/js/homeStoryWords.js); a question they hold no answer to is not on the page.
// One scene of lines runs behind all of it (decision of 2026-12-24; resources/js/lineShow.js): the scroll draws a laptop,
// takes it apart and turns its lines into the figures of the parts below, and back into the laptop. The page keeps a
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
    doors: { type: Object, default: () => ({ kinds: [], server: null }) },
    pairs: { type: Array, default: () => [] },
    brands: { type: Array, required: true },
    budgets: { type: Object, default: null },
    stats: { type: Object, required: true },
});
const emit = defineEmits(['drawn']);
const { t, locale, localeTag, productCount, translatedText, shopText } = useI18n();
const { formatPrice, cardPrice } = usePrice();
const visit = usePage();
const root = ref(null);
// What is fixed to the window - the drawing, the tape, the rail - is not drawn while the first screen fills it.
const away = ref(true);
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
const titleOf = (item) => translatedText(item.translations, 'title') || item.title;
const catalogUrl = (query) => `/catalog?${new URLSearchParams(query)}`;
// "from 390 Kč" wherever the catalog has prices; nothing at all where it has none.
const fromPrice = (lowest) => (lowest ? `${t('from')} ${formatPrice(lowest.price, lowest.currency)}` : null);
// The first question is the part. A catalog with no doors begins with the next one, and the scene's first place is its.
const asksPart = computed(() => props.doors.kinds.length > 0);
const compare = computed(() => ({ words: compareWords(t, props.conditions, props.pairs), lead: compareLead(t, props.pairs) }));
const words = computed(() => (asksPart.value ? t('home.doors.words', []) : compare.value.words));
const sentence = computed(() => (asksPart.value ? doorsLead(t, props.doors.kinds) : compare.value.lead));
// A big word in letters, each of which moves by itself. One letter with its mark is one letter.
const lettersOf = (word) => [...word.normalize('NFC')];
// The figure beside the comparison is of the goods of its first pair, or there is none.
const compared = computed(() => comparedFigure(props.pairs));
const catalogNote = computed(() => (props.stats.products
    ? [productCount(props.stats.products), fromPrice(props.stats.lowest)].filter(Boolean).join(' · ')
    : null));
// Which conditions begin a figure of the scene: the others stand under it.
const begins = computed(() => new Set(figureParts(props.conditions.map(({ key }) => key)).map(({ key }) => key)));
const ways = computed(() => props.conditions.map((way) => ({ ...way, lines: t(`home.states.big.${way.key}`, []), link: t(`home.states.link.${way.key}`), begins: begins.value.has(way.key) })));
const states = computed(() => statesWords(t, props.conditions));
const seller = computed(() => sellerLine(t, visit.props.shop));
const outside = ({ kind }) => (kind === 'telegram' || kind === 'whatsapp' ? '_blank' : undefined);
// The row of brands runs in a loop, so it is written out enough times to fill any screen twice.
const brandLoop = computed(() => (props.brands.length ? Array.from({ length: Math.max(2, Math.ceil(16 / props.brands.length)) * 2 }, () => props.brands).flat() : []));
const budgetLabel = (range) => rangeName(t, range, (value) => formatPrice(value, props.budgets.currency), number);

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
const POSTER = '.hero__words, .ask__words, .way__word, .outro__link';
const fitPoster = () => {
    const scope = root.value;
    if (!scope) return;
    scope.querySelectorAll('.hero__words, .ask__words').forEach((words) => fitLines([...words.querySelectorAll('.hero__word-inner, .ask__line')], words.clientWidth, words));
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
    if (!root.value) return;
    fittedWidth = window.innerWidth;
    fittedHeight = window.innerHeight;
    fitPoster();
    restand?.();
    remeasure();
};
// A line fitted in the stand-in letters is cut or too small once its own arrive (decision of 2026-12-30). The poster face
// comes in parts, one for each alphabet, and `document.fonts.ready` waits for every face of the page and may be kept before
// the part these words need was asked for. So each letter of the words is asked for by itself, and whichever part arrives,
// however late, fits the lines again: once in a frame, however many letters it brought.
let due;
const refitSoon = () => {
    cancelAnimationFrame(due);
    due = requestAnimationFrame(refit);
};
const fitInOwnLetters = async () => {
    await nextTick();
    const lines = root.value ? [...root.value.querySelectorAll(POSTER)] : [];
    if (!lines.length || !document.fonts) return;
    const { fontWeight, fontFamily } = getComputedStyle(lines[0]);
    // A part that never arrives leaves the size the stand-in gave.
    new Set(lines.map((line) => line.textContent).join('')).forEach((letter) => document.fonts.load(`${fontWeight} 16px ${fontFamily}`, letter).then(refitSoon, () => {}));
};
watch(locale, () => {
    refit();
    fitInOwnLetters();
});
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
// header, on a stretch of the page of its own, over the word of a condition, and beside the words of the comparison. On a
// narrow window the first scene keeps a place for it under the words (`.hero__room`), and the comparison one over them. The
// first scene is measured by its layout, not by where its lines stand at the moment: the scroll has moved those.
const roomsOf = (wide) => {
    const find = (selector) => root.value.querySelector(selector);
    const [across, down, page] = [document.documentElement.clientWidth, window.innerHeight, find('.hero').getBoundingClientRect()];
    const space = (left, top, right, bottom) => ({ left, top, width: Math.max(0, right - left), height: Math.max(0, bottom - top) });
    const margin = down * 0.045;
    const alone = space(wide ? page.left : 8, header + margin, wide ? page.right : across - 8, down - margin);
    if (!wide) {
        const slot = find('.hero__room');
        const over = space(8, header + 4, across - 8, down * 0.58);
        return { rest: space(page.left, header + slot.offsetTop, page.right, header + slot.offsetTop + slot.offsetHeight), stage: alone, over, aside: over };
    }
    const endOf = (lines) => page.left + Math.max(0, ...[...root.value.querySelectorAll(lines)].map((line) => line.offsetWidth));

    return {
        // The frame of the lid is a line and may pass behind the ends of the words.
        rest: space(endOf('.hero__word-inner') - across * 0.09, header + margin * 0.5, page.right, header + find('.hero__foot').offsetTop + margin),
        stage: alone,
        over: space(page.left, header, page.right, down * 0.64),
        // The words have a column of their own (`.ask--compare .ask__head` in home.css), and the goods the page past them.
        aside: space(endOf('.ask--compare :is(.ask__line, .ask__lead)') + across * 0.03, header + margin, page.right, down * 0.8),
    };
};
// The first condition stands under a heading of the page, which is read on a clear ground: its figure has the room under the
// heading's sentence, beside its own word in a wide window and over it in a narrow one. Measured by the layout: the scroll
// moves the word and what stands under it.
const underHeading = (way, place, wide) => {
    const section = way.closest('.ask--states');
    const head = section?.querySelector('.ask__head');
    if (!head || section.querySelector('.way') !== way) return {};
    const word = way.querySelector('.way__word');
    const [from, down, across] = [place(section).top, window.innerHeight, document.documentElement.clientWidth];
    const [read, page] = [head.offsetTop + head.offsetHeight + down * 0.03, root.value.querySelector('.hero').getBoundingClientRect()];
    // Beside a word almost as wide as the page the figure keeps its size, and the word's end lies over it.
    const left = wide ? Math.min(page.left + word.offsetLeft + word.offsetWidth + across * 0.03, page.right - across * 0.36) : 8;
    const foot = wide ? word.offsetTop + word.offsetHeight : word.offsetTop - down * 0.02;

    return { after: { words: from + head.offsetTop, room: { left, top: from + read, width: (wide ? page.right : across - 8) - left, height: Math.max(0, foot - read) } } };
};
// The parts of the page with a figure of the scene, by the elements that stand first and last under it.
const figured = (place, wide) => {
    const parts = [...root.value.querySelectorAll('[data-figure]')];
    const wordsOf = (head) => (head ? { words: place(head).top, read: place(head).bottom } : {});

    return figureParts(parts.map((part) => part.dataset.figure)).map(({ key, first, last }) => ({ key, ...place(parts[first]), ...wordsOf(parts[first].querySelector('.ask__head')), ...underHeading(parts[first], place, wide), last: place(parts[last]).top }));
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
    fitInOwnLetters();
    window.addEventListener('resize', onResize);

    dock.value.between(find('.hero__words'), find('.outro__link'));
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
            restand = () => {
                findLead();
                const parts = { hero: find('.hero'), stage: find('.stage--apart'), brands: find('.brands'), outro: find('.outro') };
                show.figures = stillFigures({
                    wide, header, width: document.documentElement.clientWidth, height: window.innerHeight, rooms: roomsOf(wide),
                    ...Object.fromEntries(Object.entries(parts).map(([name, element]) => [name, element && placeOf(element)])),
                    ways: [...scope.querySelectorAll('[data-figure]')].map((part) => ({ key: part.dataset.figure, ...placeOf(part), words: placeOf(part.querySelector('.ask__words') ?? part).top })),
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
        // An entrance moves and fades, it never hides: what is not visible the keyboard and a screen reader pass by. Whoever
        // comes to a block with the keyboard before its entrance has played finds it there at once (`:focus-within` in home.css
        // does it for the blocks lit by the scroll).
        entrance.from('.hero__foot > *', { opacity: 0, y: 18, duration: 0.5, stagger: 0.08 }, 0.5);
        const arrived = () => entrance.progress(1);
        find('.hero__foot').addEventListener('focusin', arrived);

        ScrollTrigger.create({ trigger: '.hero', start: 'top 72%', once: true, onEnter: () => entrance.play() });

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
                stage: stretch(find('.stage--apart')), foot: stretch(find('.stage--foot')), outro: stretch(find('.outro')),
                ways: figured(stretch, wide), brands: find('.brands') && stretch(find('.brands')),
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
        // their lines one after another. What stands under them is read and pressed: it only goes up with the page.
        const leaving = gsap.timeline({ defaults: { ease: 'none' }, scrollTrigger: { trigger: '.hero__words', start: () => lead, end: 'bottom top', scrub: scrub(0.4) } });
        gsap.utils.toArray('.hero__word', scope).forEach((line, index) => {
            const letters = line.querySelector('.hero__word-inner');
            leaving.to(line, { xPercent: (wide ? [-9, 16, -6] : [-14, 22, -10])[index] ?? 0, duration: 1 }, 0)
                .to(letters.children, { y: () => -letters.offsetHeight * 1.15, ease: 'power1.in', duration: 0.3, stagger: 0.25 / letters.children.length }, 0.12 + index * 0.17);
        });

        // The letters of a big word come from below and from above by turns and settle one after another. A word set twice, as an
        // outline and as its filling, moves both copies of a letter as one.
        const settleLetters = (timeline, copies, far, up) => {
            const letters = copies.map((copy) => copy.querySelectorAll('i'));
            const count = letters[0].length;
            for (let index = 0; index < count; index++) {
                timeline.fromTo(letters.map((copy) => copy[index]), { yPercent: index % 2 ? up : far, rotation: index % 2 ? -7 : 9 }, { yPercent: 0, rotation: 0, ease: 'power2.out', duration: 0.5 }, (0.5 * index) / count);
            }
        };
        gsap.utils.toArray('.ask__words', scope).forEach((words) => {
            settleLetters(gsap.timeline({ defaults: { ease: 'none' }, scrollTrigger: { trigger: words, start: 'top 100%', end: 'top 62%', scrub: scrub(0.4) } }), [words], 62, -34);
        });
        gsap.utils.toArray('.way', scope).forEach((way, index) => {
            const word = way.querySelector('.way__word');
            const side = index % 2 ? 1 : -1;
            const coming = gsap.timeline({ defaults: { ease: 'none' }, scrollTrigger: { trigger: word, start: 'top 104%', end: 'top 62%', scrub: scrub(0.4) } })
                .fromTo(way.querySelector('.way__fill'), { clipPath: 'inset(-80% 100% -80% 0)' }, { clipPath: 'inset(-80% -10% -80% 0)', duration: 0.75 }, 0.25);
            settleLetters(coming, [way.querySelector('.way__outline'), way.querySelector('.way__fill')], 62, -34);
            // Settled, the word goes on sideways with the page while its text stands.
            gsap.fromTo(word, { xPercent: 0 }, { xPercent: side * (wide ? -5 : -3), ease: 'none', immediateRender: false, scrollTrigger: { trigger: word, start: 'top 45%', end: 'bottom top', scrub: scrub(0.4) } });
            // What the way says, costs and leads to is lit by its own place, not by its word's (resources/js/homeLight.js).
            const body = way.querySelector('.way__body');
            gsap.fromTo(body, { opacity: 0.12, y: 26 }, { opacity: 1, y: 0, ease: 'none', scrollTrigger: { trigger: body, ...LIGHT, scrub: scrub(0.25) } });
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
                .fromTo('.outro__link svg', { xPercent: -160, opacity: 0 }, { xPercent: 0, opacity: 1, duration: 0.4 }, 0.6);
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
            scope.querySelector('.hero__foot')?.removeEventListener('focusin', arrived);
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
    cancelAnimationFrame(due);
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
                <span v-for="(line, index) in words" :key="index" :class="['hero__word', `hero__word--${index}`]" aria-hidden="true"><span class="hero__word-inner"><i v-for="(letter, place) in lettersOf(line)" :key="place" :class="{ gap: !letter.trim() }">{{ letter }}</i></span>{{ ' ' }}</span>
            </h2>
            <div class="hero__room" aria-hidden="true"></div>
            <div class="hero__foot">
                <p class="ask__lead">{{ sentence }}</p>
                <HomeDoors v-if="asksPart" v-bind="doors" />
                <HomePairs v-else-if="pairs.length" :pairs="pairs" />
                <Link v-else href="/catalog" class="hero__cta">
                    <span class="hero__cta-label">{{ t('home.openCatalog') }}<svg viewBox="0 0 20 20" aria-hidden="true"><path d="M3 10h13m-5-5 5 5-5 5" /></svg></span>
                    <small v-if="catalogNote">{{ catalogNote }}</small>
                </Link>
            </div>
        </section>

        <!-- A stretch of the page that is the scene's own: here the laptop fills the window in pieces, with nothing over it. -->
        <div class="stage stage--apart" aria-hidden="true"></div>

        <!-- Only with a pair to show (decision of 2026-12-31): without one the page goes on to the conditions. -->
        <section v-if="asksPart && pairs.length" :class="['ask ask--compare', { 'ask--bare': compared === BARE }]" :data-figure="compared">
            <div class="ask__head">
                <h2 class="ask__words" :aria-label="compare.words.join(' ')"><span v-for="line in compare.words" :key="line" class="ask__line" aria-hidden="true"><i v-for="(letter, place) in lettersOf(line)" :key="place" :class="{ gap: !letter.trim() }">{{ letter }}</i></span></h2>
                <p class="ask__lead">{{ compare.lead }}</p>
            </div>
            <HomePairs :pairs="pairs" />
        </section>

        <section v-if="ways.length" class="ask ask--states">
            <div v-if="states.length" class="ask__head">
                <h2 class="ask__words" :aria-label="states.join(' ')"><span v-for="line in states" :key="line" class="ask__line" aria-hidden="true"><i v-for="(letter, place) in lettersOf(line)" :key="place" :class="{ gap: !letter.trim() }">{{ letter }}</i></span></h2>
                <p class="ask__lead">{{ t('home.states.lead') }}</p>
            </div>
            <div class="ways">
                <article v-for="way in ways" :key="way.key" :data-figure="way.key" :class="['way', { 'way--begins': way.begins }]">
                    <component :is="states.length ? 'h3' : 'h2'" class="way__word" :aria-label="way.lines.join(' ')"><span v-for="copy in ['way__outline', 'way__fill']" :key="copy" :class="copy" aria-hidden="true"><span v-for="line in way.lines" :key="line" class="way__line"><i v-for="(letter, place) in lettersOf(line)" :key="place" :class="{ gap: !letter.trim() }">{{ letter }}</i></span></span></component>
                    <div class="way__body">
                        <p class="way__text">{{ shopText(way.meaning) }}</p>
                        <p v-if="way.lowest" class="way__price"><small>{{ t('from') }}</small><span>{{ formatPrice(way.lowest.price, way.lowest.currency) }}</span></p>
                        <div class="way__go">
                            <span class="way__count">{{ productCount(way.count) }}</span>
                            <Link :href="way.href" class="way__link">{{ way.link }}<svg viewBox="0 0 20 20" aria-hidden="true"><path d="M3 10h13m-5-5 5 5-5 5" /></svg></Link>
                        </div>
                    </div>
                </article>
            </div>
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

        <!-- Who sells: not on the page until the shop has named itself and a way to reach it. -->
        <section v-if="seller" class="ask ask--seller">
            <div class="ask__head">
                <h2 class="ask__words" :aria-label="t('home.seller.words', []).join(' ')"><span v-for="line in t('home.seller.words', [])" :key="line" class="ask__line" aria-hidden="true"><i v-for="(letter, place) in lettersOf(line)" :key="place" :class="{ gap: !letter.trim() }">{{ letter }}</i></span></h2>
                <p class="ask__lead">{{ seller }}</p>
                <p v-if="takesCart(visit.props.shop)" class="ask__lead">{{ t('home.seller.send') }}</p>
            </div>
            <ul class="seller">
                <li v-for="channel in visit.props.shop.channels" :key="channel.kind"><a :href="channel.href" :target="outside(channel)" rel="noopener" class="way__link">{{ t(`contact.by.${channel.kind}`) }}: {{ channel.text }}</a></li>
            </ul>
        </section>

        <!-- And another, where everything flies together into the laptop again. -->
        <div class="stage stage--foot" aria-hidden="true"></div>

        <section class="outro">
            <template v-if="budgets">
                <h2 class="ask__words" :aria-label="t('home.money.words', []).join(' ')"><span v-for="line in t('home.money.words', [])" :key="line" class="ask__line" aria-hidden="true"><i v-for="(letter, place) in lettersOf(line)" :key="place" :class="{ gap: !letter.trim() }">{{ letter }}</i></span></h2>
                <p class="ask__lead">{{ t('home.money.lead') }}</p>
            </template>
            <ul v-if="budgets" class="outro__budgets" :aria-label="t('home.budgets')">
                <li v-for="range in budgets.ranges" :key="`${range.min}-${range.max}`">
                    <Link :href="range.href"><strong>{{ budgetLabel(range) }}</strong><span>{{ productCount(range.count) }}</span></Link>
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
