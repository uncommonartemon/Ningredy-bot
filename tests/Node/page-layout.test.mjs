import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium } from 'playwright-core';

// What only a laid out page can show: the shop's own stylesheets over a few lines of its markup, in a real browser with no
// network. Both faces the shop draws with are put into the page itself, so the letters are as wide on every machine.
const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url));
const embedded = (path) => `url(data:font/woff2;base64,${read(path).toString('base64')})`;
const bodyFace = [['latin', 'U+0000-02FF, U+2000-20CF'], ['cyrillic', 'U+0400-04FF']].map(([part, range]) => `@font-face { font-family: 'Manrope Variable';
    font-weight: 200 800; src: ${embedded(`node_modules/@fontsource-variable/manrope/files/manrope-${part}-wght-normal.woff2`)}; unicode-range: ${range}; }`).join('\n');
const css = (...names) => names.map((name) => read(`resources/css/${name}.css`).toString()
    .replace(/url\('\.\.\/(fonts\/[^']+)'\)/g, (_, font) => embedded(`resources/${font}`))).join('\n') + bodyFace;

const layout = (name, sheets, assertions) => test(name, async (t) => {
    let browser = null;
    for (const channel of ['msedge', 'chrome', null]) {
        try {
            browser = await chromium.launch({ headless: true, ...(channel ? { channel } : {}) });
            break;
        } catch {
            // Try the next locally available Chromium channel.
        }
    }
    if (!browser) {
        t.skip('No Chromium available on this machine.');
        return;
    }
    try {
        const page = await browser.newPage();
        const show = async (width, html) => {
            await page.setViewportSize({ width, height: 900 });
            await page.setContent(`<!doctype html><html lang="uk"><head><style>${css(...sheets)}</style></head><body>${html}</body></html>`);
            // A face is asked for by the first letters set in it; the page is measured once every face it asked for is there.
            await page.evaluate(async () => { document.body.getBoundingClientRect(); await document.fonts.ready; });
        };
        const box = (selector) => page.locator(selector).first().evaluate((node) => {
            const range = document.createRange();
            range.selectNodeContents(node);
            const [own, text] = [node.getBoundingClientRect(), range.getBoundingClientRect()];
            return { left: own.left, right: own.right, width: own.width, height: own.height, textRight: text.right, textHeight: text.height };
        });
        await assertions(show, box);
    } finally {
        await browser.close();
    }
});

layout('what the header\'s search finds has room for a product\'s name at every width', ['app', 'header'], async (show, box) => {
    for (const width of [390, 620, 768, 900, 920, 1024, 1440]) {
        await show(width, `<main class="catalog-page"><header class="store-header"><div class="store-header__bar">
            <a class="store-header__brand"><span class="store-header__word">NINGREADY</span></a>
            <div class="store-header__ways"><div class="catalog-menu"><button class="catalog-menu__button">Каталог</button></div>
                <div class="store-search"><label class="store-search__field"><input></label><div class="store-search__results"><a class="store-search__item">
                    <span class="store-search__thumb"></span><span class="store-search__name">Samsung Galaxy A57 5G 8GB/256GB Awesome Lilac</span><strong>11 240 CZK</strong></a></div></div></div>
            <div class="store-header__side"><div style="width: 142px"></div></div></div></header></main>`);
        const [name, list] = [await box('.store-search__name'), await box('.store-search__results')];
        assert.ok(name.width >= 190, `${width}: the name has ${name.width}px`);
        assert.ok(list.left >= 0 && list.right <= width, `${width}: the list stands from ${list.left} to ${list.right}`);
    }
});

layout('the not-found page names every kind whole on a phone', ['app', 'account'], async (show, box) => {
    await show(390, `<main class="catalog-page"><section class="account-panel account-panel--wide"><ul class="category-tiles__grid">
        ${['Оперативна пам’ять', 'SSD-накопичувачі', 'Ноутбуки'].map((name) => `<li><a class="category-tile"><svg class="category-icon"></svg><span class="category-tile__name">${name} і ще кілька слів</span><span class="category-tile__count">53</span></a></li>`).join('')}
        </ul></section></main>`);
    for (const place of [1, 2, 3]) {
        const name = await box(`li:nth-child(${place}) .category-tile__name`);
        // Letters reach a little over their line; a line that is cut off is more than that.
        assert.ok(name.textHeight < name.height + 8, `tile ${place}: ${name.textHeight}px of text in ${name.height}px`);
        assert.ok(name.textRight <= name.right + 1, `tile ${place}: the text ends at ${name.textRight}, its place at ${name.right}`);
    }
});
