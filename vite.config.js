import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';

// The buyout page is another site on another domain: its files stand in a folder of their own (build/vykup), the only one
// the web server gives out there (deploy/nginx/buyout.conf). It imports nothing of the shop.
const ofBuyout = (path) => (path ?? '').replaceAll('\\', '/').includes('resources/buyout/');

export default defineConfig({
    build: {
        // The buyout page's policy takes files only: a small font written into the style sheet as data: would be refused.
        assetsInlineLimit: (path) => (ofBuyout(path) ? false : undefined),
        rollupOptions: {
            output: {
                entryFileNames: (chunk) => (ofBuyout(chunk.facadeModuleId) ? 'vykup/[name]-[hash].js' : 'assets/[name]-[hash].js'),
                chunkFileNames: (chunk) => (chunk.moduleIds.some(ofBuyout) ? 'vykup/[name]-[hash].js' : 'assets/[name]-[hash].js'),
                assetFileNames: (asset) => (asset.originalFileNames.some(ofBuyout) ? 'vykup/[name]-[hash][extname]' : 'assets/[name]-[hash][extname]'),
            },
        },
    },
    plugins: [
        laravel({
            input: ['resources/js/app.js', 'resources/buyout/app.js'],
            refresh: true,
        }),
        tailwindcss(),
        vue(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
