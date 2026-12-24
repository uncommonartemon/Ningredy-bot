import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { PHOTO_SIZES, photoSet, rowPhoto } from '../../resources/js/smallPhotos.js';

const js = new URL('../../resources/js/', import.meta.url);
const read = (path) => readFileSync(new URL(path, js), 'utf8');
const small = { image: '/storage/products/1/a.webp', image_set: [
    { url: '/storage/small/480/s/products/1/a.webp', width: 480 }, { url: '/storage/small/960/s/products/1/a.webp', width: 960 },
    { url: '/storage/products/1/a.webp', width: 1600 }] };
const plain = { image: 'https://shop.example/a.webp', image_set: [] };

test('a card names every width of its photo, the original last, and nothing when there is only the original', () => {
    assert.equal(photoSet(small), '/storage/small/480/s/products/1/a.webp 480w, /storage/small/960/s/products/1/a.webp 960w, /storage/products/1/a.webp 1600w');
    assert.equal(photoSet(plain), undefined);
    assert.equal(photoSet({ image: null }), undefined);
});

test('a row shows the smallest copy, else the photo itself, else nothing', () => {
    assert.equal(rowPhoto(small), '/storage/small/480/s/products/1/a.webp');
    assert.equal(rowPhoto(plain), plain.image);
    assert.equal(rowPhoto({ image: null, image_set: [] }), null);
    assert.equal(rowPhoto(undefined), null);
});

test('the photo of a card is asked for by its widths, with the original as the plain address', () => {
    const image = read('Components/ProductVisual.vue').match(/<img [^>]*>/)[0];
    assert.match(image, /:sizes="PHOTO_SIZES\[view\]" :srcset="photoSet\(product\)" :src="product\.image"/);
    assert.deepEqual(Object.keys(PHOTO_SIZES), ['grid', 'list']);
    assert.match(read('Components/ProductCard.vue'), /<ProductVisual [^>]*:view="view"/);
});

test('only the large pictures of a product are drawn from the original', () => {
    const drawn = readdirSync(js, { recursive: true }).map((file) => String(file).replaceAll('\\', '/')).filter((file) => file.endsWith('.vue')).sort()
        .flatMap((file) => [...read(file).matchAll(/<(?:img|CartPhoto) [^>]*?:src="([^"]+)"/g)].map((found) => `${file}: ${found[1]}`));
    assert.deepEqual(drawn, [
        // Handed the address by the rows below.
        'Components/Cart/CartLines.vue: rowPhoto(row.line)',
        'Components/Cart/CartPhoto.vue: src',
        'Components/Cart/CartSearch.vue: rowPhoto(item)',
        'Components/Home/KindWindow.vue: rowPhoto(product)',
        // The small copy under a main photo; the main photos, the first of which the head preloads by this address; the
        // thumbnails; the enlarged photo.
        'Components/ProductGallery.vue: underlayOf(image, index)',
        'Components/ProductGallery.vue: image.url',
        'Components/ProductGallery.vue: thumbOf(image)',
        'Components/ProductGallery.vue: current.url',
        'Components/ProductVisual.vue: product.image',
        'Components/StoreSearch.vue: rowPhoto(item)',
    ]);
    // Photos fetched ahead for the start page's window are the ones the window shows.
    assert.match(read('Components/Home/FirstScreen.vue'), /photo\.src = rowPhoto\(product\);/);
});
