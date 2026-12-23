import test from 'node:test';
import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
import { execFile } from 'node:child_process';
import { promisify } from 'node:util';
import { mkdtemp, realpath, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, dirname, basename } from 'node:path';
import { fileURLToPath } from 'node:url';
import { PageActivity, pageHasSaidItsWord } from '../../scripts/page-activity.mjs';

const request = (type) => ({ resourceType: () => type });
const watched = () => {
    const page = new EventEmitter();
    const clock = { at: 0 };

    return { page, clock, activity: new PageActivity(page, { now: () => clock.at }) };
};

test('a page is not quiet while something that could bring a frame is on its way', () => {
    const { page, clock, activity } = watched();
    const data = request('fetch');
    page.emit('request', data);
    clock.at = 3000;
    assert.equal(activity.quietForMs(), 0);
    page.emit('requestfinished', data);
    clock.at = 3400;
    assert.equal(activity.quietForMs(), 400);
});

test('beacons, fonts and a poll that never answers do not keep a page busy', () => {
    const { page, clock, activity } = watched();
    clock.at = 1000;
    for (const type of ['ping', 'font', 'media', 'websocket', 'eventsource', 'other']) page.emit('request', request(type));
    assert.equal(activity.quietForMs(), 1000);
    page.emit('request', request('xhr'));
    clock.at = 5900;
    assert.equal(activity.quietForMs(), 0);
    clock.at = 6000;
    assert.equal(activity.quietForMs(), 5000);
});

test('a request that failed has ended too', () => {
    const { page, clock, activity } = watched();
    const image = request('image');
    page.emit('request', image);
    clock.at = 700;
    page.emit('requestfailed', image);
    clock.at = 900;
    assert.equal(activity.quietForMs(), 200);
});

test('a page has said its word when it is quiet, unchanged and was given its time; an empty one is given twice as much', () => {
    const page = { waitedMs: 2500, unchangedMs: 2500, quietMs: 1000, somethingFound: true };
    assert.equal(pageHasSaidItsWord(page), true);
    assert.equal(pageHasSaidItsWord({ ...page, waitedMs: 2400 }), false);
    assert.equal(pageHasSaidItsWord({ ...page, unchangedMs: 1400 }), false);
    assert.equal(pageHasSaidItsWord({ ...page, quietMs: 900 }), false);
    assert.equal(pageHasSaidItsWord({ ...page, somethingFound: false }), false);
    assert.equal(pageHasSaidItsWord({ ...page, somethingFound: false, waitedMs: 5000 }), true);
});

// The production browser CLI with the wait it has on a live page.
const script = fileURLToPath(new URL('../../scripts/extract-product-gallery.mjs', import.meta.url));
const preload = new URL('./fixtures/gallery-runner-preload.mjs', import.meta.url).href;
const visit = async (mode, count, actions = []) => {
    const work = await mkdtemp(join(tmpdir(), 'ningredy-page-activity-'));
    try {
        const { stdout } = await promisify(execFile)(process.execPath, ['--import', preload, script, 'https://8.8.8.8/product', '10'], {
            cwd: work, timeout: 80000, maxBuffer: 5_000_000,
            env: { ...process.env, FIXTURE_GALLERY_MODE: mode, FIXTURE_GALLERY_COUNT: String(count),
                PRODUCT_GALLERY_RECIPE: JSON.stringify({ gallery_present: true, content_confirmed_product: true, frame_selectors: [],
                    active_image_selector: '#active', position_selector: '#position', gallery_scope_selector: '#media', actions,
                    collect_selectors: ['#media img'], attributes: ['src'], pre_click_selectors: [], open_selectors: [],
                    thumbnail_selectors: [], next_selectors: [], exclude_selectors: [], max_thumbnail_clicks: 0, max_next_clicks: 0 }),
                PRODUCT_IMAGE_BROWSER_PROFILE: 'false', PRODUCT_IMAGE_SHARED_BROWSER: 'false', PRODUCT_IMAGE_BROWSER_HEADLESS: 'true',
                PRODUCT_GALLERY_SCOUT_ONLY: '0', PRODUCT_GALLERY_DEADLINE_MS: '60000', PRODUCT_GALLERY_DOM_WAIT_MS: '12000',
                PRODUCT_GALLERY_MINIMUM_WIDTH: '700', PRODUCT_GALLERY_MINIMUM_HEIGHT: '0', PRODUCT_GALLERY_TRANSFER_DIR: '' },
        });

        return JSON.parse(stdout);
    } finally {
        const resolved = await realpath(work);
        if (dirname(resolved).toLowerCase() === (await realpath(tmpdir())).toLowerCase() && basename(resolved).startsWith('ningredy-page-activity-')) {
            await rm(resolved, { recursive: true, force: true, maxRetries: 5, retryDelay: 100 });
        }
    }
};

test('a page with one photograph is left as soon as it is quiet, and is not waited for again', { timeout: 90000 }, async () => {
    const { images, diagnostics } = await visit('static', 1);
    assert.equal(images.length, 1);
    assert.equal(diagnostics.gallery_wait_ended_by, 'quiet');
    assert.equal(diagnostics.gallery_wait_timed_out, false);
    assert.ok(diagnostics.gallery_waited_ms < 8000, String(diagnostics.gallery_waited_ms));
    assert.ok(diagnostics.stage_timings_ms.interaction < 1500, JSON.stringify(diagnostics.stage_timings_ms));
});

test('a gallery still being fetched when the page has loaded is waited for', { timeout: 90000 }, async () => {
    const { images, diagnostics } = await visit('late-gallery', 4);
    assert.equal(images.length, 4, JSON.stringify(diagnostics));
});

test('a page whose advertising never stops does not hold the visit to its ceiling', { timeout: 90000 }, async () => {
    const { images, diagnostics } = await visit('noisy-page', 1);
    assert.equal(images.length, 1);
    assert.equal(diagnostics.gallery_wait_ended_by, 'quiet');
});

const zoom = { kind: 'click', selector: '#zoom', index: 0, limit: 1, wait_after_ms: 100, when: 'always', purpose: 'product media', frame_selectors: [] };

test('a page that loads again once its consent wall is closed is looked at anew before it is pressed', { timeout: 90000 }, async () => {
    const { images, action_trace: trace, scout } = await visit('late-consent', 3, [zoom]);
    assert.equal(scout.dismissed_overlays.length, 1);
    assert.equal(images.length, 3, JSON.stringify(trace));
    assert.ok(trace.some((item) => item.selector === '#zoom' && item.clicked), JSON.stringify(trace));
});

test('a page that was pressed is waited for again', { timeout: 90000 }, async () => {
    const { diagnostics } = await visit('slider', 1, [zoom]);
    assert.ok(diagnostics.stage_timings_ms.interaction >= 2500, JSON.stringify(diagnostics.stage_timings_ms));
});
