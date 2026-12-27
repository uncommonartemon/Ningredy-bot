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

test('a row whose copy does not load shows the photo itself, and nothing once that has failed too', () => {
    const copy = small.image_set[0].url;
    assert.equal(rowPhoto(small, [copy]), small.image);
    assert.equal(rowPhoto(small, [copy, small.image]), null);
    assert.equal(rowPhoto(plain, [plain.image]), null);
    // The address of a replaced photo is a new one, and is asked for.
    assert.equal(rowPhoto({ ...small, image_set: [{ url: '/storage/small/480/t/products/1/a.webp', width: 480 }] }, [copy, small.image]), '/storage/small/480/t/products/1/a.webp');
    const row = read('Components/RowPhoto.vue');
    assert.match(row, /const src = computed\(\(\) => rowPhoto\(props\.item, failed\.value\)\);/);
    assert.match(row, /<img v-if="src" [^>]*:src="src" [^>]*@error="failed = \[\.\.\.failed, src\]" \/>\s*<slot v-else \/>/);
});

test('a card whose copies do not load asks for the original, and says there is no photo only when that fails', () => {
    const visual = read('Components/ProductVisual.vue');
    assert.match(visual, /if \(photos\.value\) failedSet\.value = photos\.value;\s*else failed\.value = true;/);
    assert.match(visual, /return set === failedSet\.value \? undefined : set;/);
    assert.match(visual, /@error="photoFailed"/);
    assert.equal(visual.match(/failed\.value = true/g).length, 1);
});

test('the photo of a card is asked for by its widths, with the original as the plain address', () => {
    const image = read('Components/ProductVisual.vue').match(/<img [^>]*>/)[0];
    assert.match(image, /:sizes="PHOTO_SIZES\[view\]" :srcset="photos" :src="product\.image"/);
    assert.deepEqual(Object.keys(PHOTO_SIZES), ['grid', 'list']);
    assert.match(read('Components/ProductCard.vue'), /<ProductVisual [^>]*:view="view"/);
});

test('only the large pictures of a product are drawn from the original', () => {
    // A row, a line of the cart and the start page's stage draw one component: the smallest copy first.
    const drawn = readdirSync(js, { recursive: true }).map((file) => String(file).replaceAll('\\', '/')).filter((file) => file.endsWith('.vue')).sort()
        .flatMap((file) => [...read(file).matchAll(/<img [^>]*?:src="([^"]+)"/g)].map((found) => `${file}: ${found[1]}`));
    assert.deepEqual(drawn, [
        // The small copy under a main photo; the main photos, the first of which the head preloads by this address; the
        // thumbnails; the enlarged photo.
        'Components/ProductGallery.vue: underlayOf(image, index)',
        'Components/ProductGallery.vue: image.url',
        'Components/ProductGallery.vue: thumbOf(image)',
        'Components/ProductGallery.vue: current.url',
        'Components/ProductVisual.vue: product.image',
        'Components/RowPhoto.vue: src',
    ]);
    for (const [file, photo] of [['Cart/CartLines', '<CartPhoto :item="row.line" />'], ['Cart/CartSearch', '<CartPhoto :item="item" />'],
        ['Cart/CartPhoto', '<RowPhoto :item="item" '], ['Home/KindStage', '<RowPhoto v-if="photos" :item="product" :sizes="index ? undefined : LEAD_SIZES" />'], ['StoreSearch', '<RowPhoto :item="item" ']]) {
        assert.ok(read(`Components/${file}.vue`).includes(photo), file);
    }
    // Photos fetched ahead for the start page's stage are the ones the stage shows, the large one by its widths too.
    assert.match(read('Components/Home/FirstScreen.vue'), /sizes: LEAD_SIZES, srcset: set \}\);\s*photo\.src = rowPhoto\(product\);/);
});
