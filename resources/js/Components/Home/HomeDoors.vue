<script setup>
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { doorNames, kindCalled } from '../../homeStoryWords';
import { useI18n } from '../../i18n';
import { usePrice } from '../../price';

// The doors into the catalog by what a part is chosen by (decision of 2026-12-28): each opens the catalog with exactly the
// products it counted. The heading of a kind leads to all of it: a kind has more than its largest doors.
const props = defineProps({
    kinds: { type: Array, required: true },
    // Memory for servers has a line of its own: it fits no computer the question is about.
    server: { type: Object, default: null },
});
const { t, localeTag, categoryName, facetOptionLabel, productCount } = useI18n();
const { formatPrice } = usePrice();
const number = (value) => new Intl.NumberFormat(localeTag.value).format(value);
const groups = computed(() => props.kinds.map((kind) => {
    const name = categoryName(kind);
    const names = doorNames(t, kind, name, facetOptionLabel);

    const wide = Math.ceil(kind.doors.length / 2);

    // An odd door out is as wide as the place left beside it: no hole in the rows.
    return { ...kind, name: kindCalled(kind, name), wide, last: Math.min(wide, 1 + (kind.doors.length % 2)), doors: kind.doors.map((door, index) => ({ ...door, name: names[index] })) };
}));
const wide = computed(() => groups.value.reduce((sum, kind) => sum + kind.wide, 0));
</script>

<template>
    <div class="doors" :style="{ '--columns': wide }">
        <section v-for="kind in groups" :key="kind.slug" class="doors__kind" :style="{ '--wide': kind.wide, '--last': kind.last }">
            <h3 class="doors__head"><Link :href="kind.href" class="doors__all"><strong>{{ kind.name }}</strong> <span>{{ t('home.showAll') }} ({{ number(kind.count) }})</span></Link></h3>
            <ul class="doors__list">
                <li v-for="door in kind.doors" :key="door.href">
                    <Link :href="door.href" class="door">
                        <strong class="door__name">{{ door.name }}</strong>
                        <span class="door__count">{{ productCount(door.count) }}</span>
                        <span v-if="door.lowest" class="door__price"><small>{{ t('from') }}</small> {{ formatPrice(door.lowest.price, door.lowest.currency) }}</span>
                    </Link>
                </li>
            </ul>
        </section>
        <p v-if="server" class="doors__server">{{ t('home.doors.server') }} <Link :href="server.href">{{ t('home.doors.serverLink') }} ({{ number(server.count) }})</Link></p>
    </div>
</template>
