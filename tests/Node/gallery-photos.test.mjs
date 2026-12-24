import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { FRESH, rememberPhoto, shownOnCard } from '../../resources/js/clickedPhoto.js';

// Decision of 2026-12-24: the frame of the gallery is never empty while its photo is on the way, and a photo is asked for
// only when its slide is near.
const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');
const gallery = read('resources/js/Components/ProductGallery.vue');
const image = (name) => gallery.match(new RegExp(`<img [^>]*class="product-gallery__${name}"[^>]*>`))[0];
const card = (state = {}) => ({ complete: true, naturalWidth: 480, currentSrc: 'https://shop.example/storage/small/480/s/products/1/a.webp',
    getAttribute: (name) => (name === 'src' ? '/storage/products/1/a.webp' : null), ...state });

test('the picture of the pressed card is handed over for the same photo only', () => {
    rememberPhoto(card(), 1000);
    assert.equal(shownOnCard('/storage/products/1/a.webp', 1200), 'https://shop.example/storage/small/480/s/products/1/a.webp');
    assert.equal(shownOnCard('/storage/products/1/b.webp', 1200), null);
});

test('an old press, a press elsewhere and a card whose picture has not come hand nothing over', () => {
    rememberPhoto(card(), 1000);
    assert.equal(shownOnCard('/storage/products/1/a.webp', 1000 + FRESH), null);
    for (const pressed of [undefined, null, card({ complete: false }), card({ naturalWidth: 0 })]) {
        rememberPhoto(card(), 1000);
        rememberPhoto(pressed, 1100);
        assert.equal(shownOnCard('/storage/products/1/a.webp', 1200), null);
    }
});

test('the main photo of the first slide is the original, asked for at once and first', () => {
    const main = image('main');
    assert.match(main, /:src="image\.url"/);
    assert.match(main, /:fetchpriority="index === 0 \? 'high' : 'low'"/);
    assert.match(main, /:loading="index === 0 \? 'eager' : 'lazy'"/);
});

test('a slide has no main photo until it is the one shown or stands beside it', () => {
    assert.match(image('main'), /v-if="asked\.has\(image\.id\)"/);
    assert.match(gallery, /props\.media\.slice\(Math\.max\(0, selected\.value - 1\), selected\.value \+ 2\)/);
    assert.match(gallery, /new Set\(\[\.\.\.asked\.value, /, 'a photo once asked for is kept');
});

test('the copy under a photo is quiet: it hurries nothing and is read by nobody', () => {
    const underlay = image('underlay');
    assert.match(underlay, / fetchpriority="low"/);
    assert.match(underlay, / alt="" aria-hidden="true"/);
    assert.doesNotMatch(underlay, /high|image\.url/);
});

test('the photo and its copy are blended onto the plate as one', () => {
    const css = read('resources/css/product.css');
    assert.match(css, /\.product-gallery__photo \{[^}]*mix-blend-mode: multiply;/);
    assert.doesNotMatch(css.match(/\.product-gallery__photo img \{[^}]*\}/)[0], /mix-blend-mode/);
});
