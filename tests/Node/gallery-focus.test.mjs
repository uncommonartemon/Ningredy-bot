import assert from 'node:assert/strict';
import { browserTest } from './browser.mjs';
import { captureGalleryScoutInPage } from '../../scripts/gallery-focus.mjs';
import { clearBlockingOverlays } from '../../scripts/page-walls.mjs';
import { EXCLUDED_GALLERY_CONTEXT_PATTERN_SOURCE } from '../../scripts/product-gallery-utils.mjs';

const args = { excludedContextPatternSource: EXCLUDED_GALLERY_CONTEXT_PATTERN_SOURCE };
const pixel = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=';

browserTest('shadow consent controls reach agent observations and can be dismissed', (t, browser) => fixture(browser, async (page) => {
    await page.evaluate(() => {
        const host = document.createElement('consent-widget');
        document.body.append(host);
        const root = host.attachShadow({ mode: 'open' });
        root.innerHTML = '<div role="dialog" style="position:fixed;inset:0;background:white;z-index:99999"><h2>Privacy settings</h2><button data-testid="accept-consent">Accept all</button></div>';
        root.querySelector('button').onclick = () => host.remove();
    });
    const scout = await capture(page);
    const control = scout.action_candidates.find(item => item.selector.includes('accept-consent'));
    assert.ok(control, 'The agent must see the real control behind the shadow host.');
    assert.equal(control.selector_match_count, 1);
    const outcome = await clearBlockingOverlays(page);
    assert.equal(outcome.dismissed.length, 1);
    assert.equal(await page.locator('consent-widget').count(), 0);
}));

browserTest('visible product heading survives a generic title and a focused gallery observation', (t, browser) => fixture(browser, async (page) => {
    await page.evaluate(() => {
        document.title = 'Store';
        document.body.insertAdjacentHTML('afterbegin', '<h1>Nitro 16 Gaming Laptop - AN16-41-R3ZV</h1><h1 hidden>Unrelated hidden product</h1>');
    });
    for (const selector of ['', '#x7']) {
        const scout = await capture(page, selector);
        assert.equal(scout.title, 'Store');
        assert.deepEqual(scout.product_headings, ['Nitro 16 Gaming Laptop - AN16-41-R3ZV']);
    }
}));

browserTest('focused screenshot clip matches the actual selected area after scrolling', (t, browser) => fixture(browser, async (page) => {
    await page.locator('#x7').evaluate((node) => { node.style.marginTop = '1600px'; node.style.background = 'red'; });
    await page.locator('#x7').scrollIntoViewIfNeeded();
    const scoped = await capture(page);
    const clip = scoped.observation_focus.screenshot_clip;
    assert.ok(clip);
    const actual = await page.screenshot({ clip });
    const expected = await page.locator('#x7').screenshot();
    assert.deepEqual(actual, expected);
}));

async function fixture(browser, fn) {
    const page = await browser.newPage();
    try {
        await page.setContent(`<style>img{width:100px;height:80px} #x7{width:320px;height:220px}
            button{width:100px;height:30px}</style>
            <div id="x7"><img src="${pixel}"><button id="next">Advance</button></div>
            <div id="other" class="slider"><img src="${pixel}"><button id="foreign">Different set</button></div>
            <footer><button id="footer">Contact</button></footer>`);
        await page.evaluate(captureGalleryScoutInPage, args);
        await fn(page);
    } finally { await page.close(); }
}
const capture = (page, focusSelector = '#x7', extra = {}) =>
    page.evaluate(captureGalleryScoutInPage, { ...args, focusSelector, ...extra });

browserTest('arbitrarily named container is discoverable and focus excludes unrelated sliders/footer', (t, browser) => fixture(browser, async (page) => {
    const wide = await capture(page, '');
    assert.ok(wide.container_candidates.some((c) => c.selector === '#x7'));
    assert.ok(wide.action_candidates.some((c) => c.selector === '#footer'));
    const scoped = await capture(page);
    assert.equal(scoped.observation_focus.mode, 'focused');
    assert.deepEqual(scoped.action_candidates.map((c) => c.selector), ['#next']);
    assert.equal(scoped.image_candidates.length, 1);
    assert.ok(scoped.observation_focus.screenshot_clip);
    assert.ok(JSON.stringify(scoped).length < JSON.stringify(wide).length);
}));

browserTest('external dialog and its controls/images remain visible without trusting them as gallery', (t, browser) => fixture(browser, async (page) => {
    await page.evaluate((src) => {
        const dialog = document.createElement('dialog');
        dialog.innerHTML = '<img src="' + src + '"><button id="enlarge">Enlarge</button>';
        document.body.append(dialog);
        dialog.showModal();
    }, pixel);
    const scoped = await capture(page);
    assert.ok(scoped.visible_overlays.length);
    assert.ok(scoped.action_candidates.some((c) => c.selector === '#enlarge'));
    assert.equal(scoped.observation_focus.screenshot_clip, null);
    assert.ok(scoped.observation_focus.anomalies.includes('overlay_visible'));
}));

browserTest('plain portal viewer is observed across subsequent captures until it closes', (t, browser) => fixture(browser, async (page) => {
    await page.evaluate((src) => {
        const node = document.createElement('div');
        node.id = 'plain';
        node.innerHTML = '<img src="' + src + '"><button id="portal-next">Advance</button>';
        document.body.append(node);
    }, pixel);
    const first = await capture(page);
    assert.ok(first.outside_changed_regions.length);
    assert.ok(first.action_candidates.some((c) => c.selector === '#portal-next'));
    const second = await capture(page);
    assert.ok(second.action_candidates.some((c) => c.selector === '#portal-next'));
    await page.locator('#plain').evaluate((node) => node.remove());
    assert.ok(!(await capture(page)).action_candidates.some((c) => c.selector === '#portal-next'));
}));

browserTest('unlabelled fixed cookie wall is visible outside focus and disables crop', (t, browser) => fixture(browser, async (page) => {
    await page.evaluate(() => {
        const wall = document.createElement('div');
        wall.style.cssText = 'position:fixed;inset:0;background:white;z-index:100';
        wall.innerHTML = '<button id="accept">Accept cookies</button>';
        document.body.append(wall);
    });
    const scoped = await capture(page);
    assert.ok(scoped.visible_overlays.some((html) => html.includes('Accept cookies')));
    assert.ok(scoped.action_candidates.some((c) => c.selector === '#accept'));
    assert.equal(scoped.observation_focus.screenshot_clip, null);
}));

for (const [selector, reason] of [['#missing', 'container_missing'], ['div', 'ambiguous_container'], ['[', 'invalid_focus_selector']]) {
    browserTest(reason + ' restores broad observation rather than rejecting the page', (t, browser) => fixture(browser, async (page) => {
        const scoped = await capture(page, selector);
        assert.equal(scoped.observation_focus.mode, 'page');
        assert.equal(scoped.observation_focus.reason, reason);
        assert.ok(scoped.action_candidates.some((c) => c.selector === '#footer'));
    }));
}
browserTest('hidden focus and navigation restore broad observation', (t, browser) => fixture(browser, async (page) => {
    await page.locator('#x7').evaluate((node) => { node.style.display = 'none'; });
    assert.equal((await capture(page)).observation_focus.reason, 'container_hidden');
    await page.locator('#x7').evaluate((node) => { node.style.display = ''; });
    assert.equal((await capture(page, '#x7', { initialUrl: 'https://shop.example/product' })).observation_focus.reason, 'page_navigated');
}));
browserTest('indexed focus resolves the selected element only', (t, browser) => fixture(browser, async (page) => {
    const scoped = await capture(page, 'div >> nth=1');
    assert.equal(scoped.observation_focus.mode, 'focused');
    assert.deepEqual(scoped.action_candidates.map((c) => c.selector), ['#foreign']);
}));
