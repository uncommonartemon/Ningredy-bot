<script setup>
import { Link } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from '../../i18n';

// The way to the catalog stays one press away once the first screen is gone, until the page's own
// last link shows. A component of its own: coming and going, it does not draw the page again.
const { t } = useI18n();
const dock = ref(null);
const heroGone = ref(false);
const endReached = ref(false);
const shown = computed(() => heroGone.value && !endReached.value);
let watchers = [];
const unwatch = () => watchers.splice(0).forEach((watcher) => watcher.disconnect());

/** @param {Element|null} hero the first screen @param {Element|null} last the page's last link */
const between = (hero, last) => {
    unwatch();
    // An observer tells of a crossing only. Tab or a link takes the page past the first screen in one jump that never shows it,
    // so each edge is watched with the whole page on its far side: under the window's top, and over its foot.
    const watch = (element, rootMargin, tell) => {
        if (!element) return;
        const watcher = new IntersectionObserver((entries) => tell(entries.at(-1).isIntersecting), { rootMargin });
        watcher.observe(element);
        watchers.push(watcher);
    };
    watch(hero, '0px 0px 1000000px', (ahead) => { heroGone.value = !ahead; });
    watch(last, '1000000px 0px 0px', (reached) => { endReached.value = reached; });
};
// A focused element is never left under the fixed button: the page moves it clear.
const keepClear = (event) => {
    const button = dock.value?.$el;
    if (!shown.value || !button || button.contains(event.target)) return;
    const focused = event.target.getBoundingClientRect();
    const covered = button.getBoundingClientRect();
    if (focused.right > covered.left - 8 && focused.left < covered.right + 8 && focused.bottom > covered.top - 8 && focused.top < covered.bottom + 8) {
        window.scrollBy({ top: focused.bottom - covered.top + 24, behavior: 'instant' });
    }
};
onMounted(() => document.addEventListener('focusin', keepClear));
onBeforeUnmount(() => {
    document.removeEventListener('focusin', keepClear);
    unwatch();
});
defineExpose({ between });
</script>

<template>
    <Link ref="dock" href="/catalog" :class="['home-dock', { 'home-dock--shown': shown }]" :aria-hidden="shown ? undefined : 'true'" :tabindex="shown ? undefined : -1">
        <span>{{ t('home.catalogWord') }}</span><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M3 10h13m-5-5 5 5-5 5" /></svg>
    </Link>
</template>
