import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { chromium } from 'playwright-core';

const source = await readFile(new URL('../../resources/js/goneAbove.js', import.meta.url), 'utf8');

// The price of a product keeps in reach once it has gone up off the screen, whichever way the page came past it.
test('an element is gone once it is above the window, also after one jump over it, and is back when the page returns', async () => {
    const browser = await chromium.launch({ headless: true });
    try {
        const page = await browser.newPage({ viewport: { width: 740, height: 360 } });
        await page.setContent('<div style="height:400px"></div><p id="price" style="height:100px;margin:0">1</p><div style="height:3000px"></div>');
        await page.evaluate(async (code) => {
            const { watchGoneAbove } = await import(URL.createObjectURL(new Blob([code], { type: 'text/javascript' })));
            window.stop = watchGoneAbove(document.getElementById('price'), (gone) => { window.gone = gone; });
        }, source);
        const becomes = async (gone, top) => {
            await page.evaluate((y) => window.scrollTo(0, y), top);
            await page.waitForFunction((expected) => window.gone === expected, gone, { timeout: 5000 });
        };
        await becomes(false, 0); // Below the window: not reached yet, so not gone.
        await becomes(true, 2000); // Over it in one step.
        await becomes(false, 0);
        await becomes(false, 450);
        await becomes(true, 600);
        assert.equal(await page.evaluate(() => { window.stop(); return window.gone; }), true);
    } finally {
        await browser.close();
    }
});
