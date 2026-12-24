import './bootstrap';
import '../css/app.css';
import '@fontsource-variable/manrope';
import '@fontsource-variable/space-grotesk';

import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createApp, h } from 'vue';
import { BRAND } from './brand';
import { startCart } from './cart';
import { startHoverIntent } from './hoverIntent';
import { navigationVisitOptions } from './navigationTransitions';
import { configureCatalogLocales } from './i18n';

createInertiaApp({
    defaults: { visitOptions: navigationVisitOptions },
    title: (title) => (title ? `${title} — ${BRAND.name}` : BRAND.name),
    resolve: (name) => resolvePageComponent(`./Pages/${name}.vue`, import.meta.glob('./Pages/**/*.vue')),
    setup({ el, App, props, plugin }) {
        configureCatalogLocales(props.initialPage?.props?.catalogLocales);
        startCart(props.initialPage);
        startHoverIntent();
        createApp({ render: () => h(App, props) }).use(plugin).mount(el);
    },
    progress: {
        color: '#5eead4',
        showSpinner: false,
    },
});
