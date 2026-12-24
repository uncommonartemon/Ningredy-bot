<script setup>
import { Link } from '@inertiajs/vue3';
import { gsap } from 'gsap';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';
import KindFace from './KindFace.vue';
import KindWindow from './KindWindow.vue';
import { boardSpans, walkPath } from '../../boardGrid';
import { STAND, headsFor, nextGuide, paceOf, plateMove, startGuide, walks } from '../../boardGuide';
import { useI18n } from '../../i18n';
import { ACTORS, actorFor } from '../../kindActors';
import { usePrice } from '../../price';
import { rowPhoto } from '../../smallPhotos';
import '../../../css/first-screen.css';

// The first screen of the start page (decision of 2026-12-23): it is made of things to press. A question, a board with
// every kind of goods the shop has, and beside it a window with three real products of the kind that is on. One kind is
// always on: a plate of mint light walks over the board by itself, the drawing it stands on acts itself out and the
// window follows - until the visitor's first sign, from which on the light belongs to their pointer or focus
// (resources/js/boardGuide.js). Everything is on the one screen: nothing here waits for a scroll.
const props = defineProps({
    board: { type: Object, required: true },
    picks: { type: [Object, Array], default: () => ({}) },
    arrivals: { type: Array, default: () => [] },
    stats: { type: Object, required: true },
});
const { t, localeTag, categoryName, productCount } = useI18n();
const { formatPrice } = usePrice();
const number = (value) => new Intl.NumberFormat(localeTag.value).format(value);
const from = (lowest) => (lowest ? `${t('from')} ${formatPrice(lowest.price, lowest.currency)}` : null);

// The kinds, and last the whole catalog: it opens everything, and its window shows what came last.
const cells = computed(() => [
    ...props.board.kinds.map((kind) => ({
        key: kind.slug, href: `/catalog?${new URLSearchParams({ category: kind.slug })}`, name: categoryName(kind), number: number(kind.count),
        count: productCount(kind.count), price: from(kind.lowest), actor: actorFor(kind.icons), options: props.picks[kind.slug] ?? [],
    })),
    {
        key: 'whole-catalog', href: '/catalog', name: t('header.wholeCatalog'), number: number(props.board.products), count: null, price: from(props.stats.lowest),
        actor: null, options: props.arrivals.filter((product) => product.image).slice(0, 3),
    },
]);
const facts = computed(() => [
    productCount(props.stats.products),
    props.stats.in_stock ? `${number(props.stats.in_stock)} ${t('home.factInStock')}` : null,
    props.stats.lowest ? `${t('home.factPrices')} ${formatPrice(props.stats.lowest.price, props.stats.lowest.currency)}` : null,
].filter(Boolean));
const question = computed(() => t('home.question', []));
// One size for every name, taken from the longest: a board set in ten sizes reads as noise. Only a name beyond the
// ordinary length is set smaller, by itself (KindFace.vue), and not all the others with it.
const longest = computed(() => Math.min(18, Math.max(8, ...cells.value.map((cell) => cell.name.length))));
// The drawings leave the prices as much room as the longest of them takes.
const figures = computed(() => Math.max(9, ...cells.value.map((cell) => cell.price?.length ?? 0)));
const spans = computed(() => ({ wide: boardSpans(cells.value.length, 3), phone: boardSpans(cells.value.length, 2) }));

const root = ref(null);
const tiles = ref(null);
const light = ref(null);
// A phone has two columns and no window: a touch there goes straight to the catalog.
const phone = ref(false);
const path = () => (phone.value ? walkPath(spans.value.phone, 2) : walkPath(spans.value.wide, 3));
const guide = shallowRef(startGuide(path()));
const focused = ref(null);
// The window follows the light a moment later: a pointer that only passes over tiles does not turn its pages.
const shown = ref(guide.value.on ?? 0);
// Before the visitor's first sign everything goes at the guide's calm pace, after it at the pace of an answer.
const pace = computed(() => paceOf(guide.value));
const kindShown = computed(() => cells.value[shown.value] ?? cells.value.at(-1));

let still = false;
let clock;
let opening;
let turning;
let held;
let pointer = null;
let small;
let calm;
let watcher;
let context;

/* The light: one plate over the whole board, seen only where its clip lets it. */
const plate = { top: 0, right: 0, bottom: 0, left: 0 };
let lit = null;
const show = () => { if (light.value) light.value.style.clipPath = `inset(${plate.top}px ${plate.right}px ${plate.bottom}px ${plate.left}px)`; };
const placeOf = (cell) => {
    const tile = tiles.value?.children[cell];
    const board = tiles.value;
    return tile ? { top: tile.offsetTop, left: tile.offsetLeft, right: board.offsetWidth - tile.offsetLeft - tile.offsetWidth, bottom: board.offsetHeight - tile.offsetTop - tile.offsetHeight } : null;
};
const stand = (cell) => {
    const place = placeOf(cell);
    gsap.killTweensOf(plate);
    lit = place ? cell : null;
    if (place) Object.assign(plate, place);
    show();
};
const go = (cell) => {
    const place = placeOf(cell);
    if (!place || still) return stand(cell);
    // The first tile the light ever stands on is opened from its left edge. A light called away before it has arrived
    // goes on from the tile it was called to: from where it was, still over two tiles, it would sweep half the board.
    const { start, leading, trailing } = lit === null
        ? { start: { ...place, right: tiles.value.offsetWidth - place.left }, leading: ['right'], trailing: [] }
        : plateMove(placeOf(lit), place, { width: tiles.value.offsetWidth, height: tiles.value.offsetHeight });
    gsap.killTweensOf(plate);
    Object.assign(plate, start);
    lit = cell;
    const only = (sides) => Object.fromEntries(sides.map((side) => [side, place[side]]));
    if (leading.length) gsap.to(plate, { ...only(leading), duration: pace.value.lead, ease: 'power3.out', onUpdate: show });
    if (trailing.length) gsap.to(plate, { ...only(trailing), duration: pace.value.follow, delay: pace.value.after, ease: 'power3.inOut', onUpdate: show });
};

/* The actor: the drawing the light stands on. Whoever is left goes back to its place at once and in any case. */
let scene = null;
const rest = () => {
    if (!scene) return;
    const { parts, timeline } = scene;
    scene = null;
    timeline.kill();
    gsap.killTweensOf(parts);
    // What is not seen at rest is gone at once: on its way back it would flash.
    const hidden = parts.filter((part) => 'hide' in part.dataset);
    if (hidden.length) gsap.set(hidden, { opacity: 0 });
    gsap.to(parts, {
        x: 0, y: 0, yPercent: 0, scaleX: 1, scaleY: 1, rotation: (_, part) => Math.round(Number(gsap.getProperty(part, 'rotation')) / 360) * 360,
        opacity: (_, part) => ('hide' in part.dataset ? 0 : 1), duration: pace.value.back, ease: 'power2.out',
    });
};
const act = (cell) => {
    rest();
    const face = light.value?.children[cell];
    if (still || !face) return;
    const parts = [...face.querySelectorAll('[data-p]')];
    gsap.killTweensOf(parts);
    const named = Object.fromEntries(parts.map((part) => [part.dataset.p, part]));
    parts.forEach((part) => { if (part.dataset.at) gsap.set(part, { svgOrigin: part.dataset.at }); });
    const timeline = gsap.timeline({ delay: pace.value.act }).timeScale(pace.value.tempo);
    const actor = ACTORS[cells.value[cell]?.actor];
    if (actor) actor.act(timeline, named);
    // The number of the whole catalog is counted up into its place, a digit after another.
    else timeline.fromTo(parts, { yPercent: 0 }, { keyframes: [{ yPercent: -100, duration: 0.24, ease: 'power2.in' }, { yPercent: 100, duration: 0 }, { yPercent: 0, duration: 0.42, ease: 'power3.out' }], stagger: 0.07 });
    scene = { parts, timeline };
};

const tell = (event) => { guide.value = nextGuide(guide.value, event); };
// The clock is wound anew after every step and never runs for nobody: not after a sign, not in a hidden tab.
const wind = () => {
    clearTimeout(clock);
    if (walks(guide.value, { hidden: document.hidden, still })) clock = setTimeout(() => { tell({ type: 'tick' }); wind(); }, STAND);
};
watch(() => guide.value.on, (cell) => {
    if (cell === null) return;
    go(cell);
    act(cell);
    clearTimeout(turning);
    if (still) shown.value = cell;
    else turning = setTimeout(() => { shown.value = cell; }, pace.value.pause * 1000);
});

const point = (cell) => {
    clearTimeout(held);
    held = undefined;
    tell({ type: 'point', cell });
};
const cellOf = (target) => {
    const tile = target.closest?.('[data-cell]');
    return tile ? Number(tile.dataset.cell) : null;
};
// The kind under the pointer is on - unless the pointer is only passing over it on its way to the window: then the
// light waits until the pointer comes to rest or turns.
const follow = (event) => {
    if (event.pointerType === 'touch') return;
    const at = { x: event.clientX, y: event.clientY };
    if (held && pointer && at.x === pointer.x && at.y === pointer.y) return;
    const passing = pointer && headsFor(pointer, at, root.value.querySelector('.window')?.getBoundingClientRect() ?? null);
    pointer = at;
    clearTimeout(held);
    held = undefined;
    const cell = cellOf(event.target);
    if (cell === null || cell === guide.value.on) return;
    if (passing) held = setTimeout(() => point(cell), 80);
    else point(cell);
};
const leave = () => {
    clearTimeout(held);
    held = undefined;
    pointer = null;
};
const focus = (event) => {
    const cell = cellOf(event.target);
    if (cell === null) return;
    focused.value = event.target.matches(':focus-visible') ? cell : null;
    point(cell);
};

const SIGNS = ['pointermove', 'pointerdown', 'pointerover', 'touchstart', 'wheel', 'scroll', 'keydown', 'focusin'];
const sign = () => {
    SIGNS.forEach((name) => window.removeEventListener(name, sign, { capture: true }));
    tell({ type: 'sign' });
    clearTimeout(clock);
};
const layOut = () => {
    phone.value = small.matches;
    tell({ type: 'path', path: path() });
};
const calmed = () => {
    still = calm.matches;
    if (still) { rest(); stand(guide.value.on); }
    wind();
};
watch(() => cells.value.length, () => nextTick(layOut));

// The photos of the kinds not shown yet are fetched one after another once the page has nothing better to do, so a
// press on a tile is answered at once. Not on a phone, which has no window, and not on a counted connection.
let fetching = true;
const fetchPhotos = async () => {
    if (phone.value || navigator.connection?.saveData) return;
    for (const product of cells.value.flatMap((cell) => cell.options)) {
        if (!fetching) return;
        const photo = new Image();
        photo.fetchPriority = 'low';
        // The very address the window asks for (KindWindow), or the photo is loaded twice.
        photo.src = rowPhoto(product);
        await photo.decode().catch(() => {});
    }
};
let resting;

onMounted(async () => {
    small = window.matchMedia('(max-width: 600px)');
    calm = window.matchMedia('(prefers-reduced-motion: reduce)');
    still = calm.matches;
    layOut();
    small.addEventListener('change', layOut);
    calm.addEventListener('change', calmed);
    document.addEventListener('visibilitychange', wind);
    await nextTick();
    if (!tiles.value) return;
    // The board's size is the window's: the light is laid out again with it.
    watcher = new ResizeObserver(() => { if (lit !== null) stand(guide.value.on); });
    watcher.observe(tiles.value);
    resting = setTimeout(fetchPhotos, 1800);
    if (guide.value.on === null) return;
    // Listened to from here on, on a still page too, where the walk may be asked for later: the page's own arrival - the
    // scroll set back to the top - is no sign of the visitor's. A timer of its own: a tab hidden meanwhile winds the clock.
    opening = setTimeout(() => {
        SIGNS.forEach((name) => window.addEventListener(name, sign, { passive: true, capture: true }));
        // Whoever has pointed at a tile meanwhile has the light there already.
        if (lit === null) { go(guide.value.on); act(guide.value.on); }
        wind();
    }, 520);
    if (still) return stand(guide.value.on);

    // The one entrance: the question rises, the things step up onto their tiles, the light opens on the first of them.
    context = gsap.context(() => {
        gsap.timeline({ defaults: { ease: 'power3.out' } })
            .from('.first__line > span', { yPercent: 105, duration: 0.6, stagger: 0.07 }, 0)
            .from('.board__tiles :is(.kind__stage, .kind__number)', { yPercent: 45, autoAlpha: 0, duration: 0.5, stagger: 0.03 }, 0.05);
    }, root.value);
});
onBeforeUnmount(() => {
    fetching = false;
    [clock, opening, turning, held, resting].forEach(clearTimeout);
    SIGNS.forEach((name) => window.removeEventListener(name, sign, { capture: true }));
    small?.removeEventListener('change', layOut);
    calm?.removeEventListener('change', calmed);
    document.removeEventListener('visibilitychange', wind);
    watcher?.disconnect();
    if (scene) { scene.timeline.kill(); gsap.killTweensOf(scene.parts); }
    gsap.killTweensOf(plate);
    context?.revert();
});
</script>

<template>
    <section ref="root" class="first" :style="{ '--longest': longest, '--figures': figures, '--digits': String(board.products).length, '--turn': `${pace.turn}s` }">
        <div class="first__ask">
            <h1 class="first__question"><span v-for="(line, index) in question" :key="index" class="first__line"><span>{{ line }}</span>{{ ' ' }}</span></h1>
            <p v-if="stats.products" class="first__facts"><span v-for="fact in facts" :key="fact">{{ fact }}</span></p>
            <p v-else class="first__facts">{{ t('home.emptyBench') }}</p>
        </div>
        <nav v-if="board.kinds.length" class="board" :aria-label="t('home.categories')" @pointerover="follow" @pointermove="follow" @pointerleave="leave" @focusin="focus" @focusout="focused = null">
            <div ref="tiles" class="board__tiles">
                <Link v-for="(cell, index) in cells" :key="cell.key" :href="cell.href" :data-cell="index" class="kind" :class="{ 'kind--whole': !cell.actor }"
                    :style="{ '--wide': spans.wide[index], '--phone': spans.phone[index], '--length': cell.name.length }" :data-wide="spans.wide[index]" :data-phone="spans.phone[index]" :data-long="cell.name.length > 12 || undefined" @click="point(index)">
                    <KindFace :name="cell.name" :count="cell.count" :price="cell.price" :actor="cell.actor" :number="cell.number" :drawing="`dark${index}`" />
                </Link>
            </div>
            <!-- The same board once more, ink on mint, seen only where the light is. -->
            <div ref="light" class="board__light" aria-hidden="true" inert>
                <div v-for="(cell, index) in cells" :key="cell.key" class="kind" :class="{ 'kind--whole': !cell.actor, 'kind--focus': focused === index }"
                    :style="{ '--wide': spans.wide[index], '--phone': spans.phone[index], '--length': cell.name.length }" :data-wide="spans.wide[index]" :data-phone="spans.phone[index]" :data-long="cell.name.length > 12 || undefined">
                    <KindFace :name="cell.name" :count="cell.count" :price="cell.price" :actor="cell.actor" :number="cell.number" :drawing="`lit${index}`" />
                </div>
            </div>
        </nav>
        <KindWindow v-if="board.kinds.length && !phone" :kind="kindShown" />
    </section>
</template>
