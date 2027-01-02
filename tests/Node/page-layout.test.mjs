import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium } from 'playwright-core';
import { kindCalled } from '../../resources/js/homeStoryWords.js';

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
        await assertions(show, box, page);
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

// In its longest state: the product is in the cart already.
const card = (name, price, facts) => `<div class="product-card-link"><article class="product-card"><div class="product-card__media"></div><div class="product-card__body">
    <div class="product-card__intro"><div class="product-card__meta"><p>Western Digital</p><span class="stock">Na dotaz</span></div><h2><a class="product-card__link">${name}</a></h2></div>
    <ul class="product-card__specs">${facts.map(([label, value]) => (label ? `<li><span><span>${label}</span></span><strong>${value}</strong></li>` : '<li aria-hidden="true"></li>')).join('')}</ul>
    <div class="product-card__bottom"><div class="product-card__price"><strong>${price}</strong></div><div class="cart-add cart-add--card cart-add--in"><button class="cart-add__button"><span>У кошику · 1</span><svg viewBox="0 0 20 20"></svg></button></div></div>
</div></article></div>`;
const FACTS = [['Послідовна швидкість читання', 'До 7 250 MB/s'], ['Послідовна швидкість запису', 'До 6 300 MB/s'], [null, null], ['Форм-фактор', 'M.2 2230, односторонній, з радіатором']];

layout('cards stand in one, two, three or four columns, and neighbours line up (decision of 2026-12-24)', ['app', 'header', 'cart'], async (show, box) => {
    for (const [width, columns] of [[360, 1], [690, 1], [700, 2], [1199, 2], [1200, 3], [1699, 3], [1700, 4], [1920, 4]]) {
        await show(width, `<main class="catalog-page"><div class="products-grid">${card('SSD', '152 999 CZK', FACTS)}${card('Модуль пам’яті Patriot Viper Elite 5 Ultra RGB 64 GB DDR5-6400 (комплект 2 × 32 GB) 9DE00436 з радіатором', '900 CZK', FACTS)}${card('C', '1 CZK', FACTS)}${card('D', '1 CZK', FACTS)}</div></main>`);
        const [first, second] = [await box('.product-card-link'), await box('.product-card-link:nth-child(2)')];
        const inner = Math.min(width - (width <= 600 ? 32 : 48), 1460);
        assert.equal(Math.round((inner + 18) / (first.width + 18)), columns, `${width}: a card is ${first.width}px wide`);
        assert.ok(first.right <= width && second.right <= width, `${width}: a card is wider than the window`);
        const [price, button] = [await box('.product-card__price'), await box('.cart-add__button')];
        assert.ok(price.right <= button.left && button.height <= 48, `${width}: the price ends at ${price.right}, the button begins at ${button.left}`);
        if (columns > 1) assert.equal((await box('h2')).height, (await box('.product-card-link:nth-child(2) h2')).height, `${width}: a short name keeps the room of two lines`);
        else assert.ok(first.height <= 330, `${width}: a lying card is ${first.height}px high`);
    }
});

// Until 2024 and 2025 (Chrome 129, Firefox 133, Safari 18.4) a size container also held what is positioned inside it.
const likeOlderBrowsers = (page) => page.evaluate(() => {
    const containers = [...document.querySelectorAll('body *')].filter((node) => getComputedStyle(node).containerType !== 'normal');
    for (const node of containers) node.style.contain = 'layout';
    return containers.length;
});

layout('a card is its link all over, the photograph too, in browsers of any age', ['app', 'header', 'cart'], async (show, box, page) => {
    const list = card('SSD', '900 CZK', FACTS).replace('class="product-card"', 'class="product-card product-card--list"');
    const pressed = () => page.evaluate(() => [...document.querySelectorAll('.product-card__media')].map((photo) => {
        const { left, top, width, height } = photo.getBoundingClientRect();
        return document.elementFromPoint(left + width / 2, top + height / 2)?.className;
    }));
    for (const width of [360, 700, 800, 1200, 1300, 1700, 1920]) {
        for (const [kind, one] of [['', card('SSD', '900 CZK', FACTS)], [' products-grid--four', card('SSD', '900 CZK', FACTS)], [' products-grid--list', list]]) {
            await show(width, `<main class="catalog-page"><div class="products-grid${kind}">${one}${one}</div></main>`);
            const links = ['product-card__link', 'product-card__link'];
            assert.deepEqual(await pressed(), links, `${width}${kind}`);
            const containers = await likeOlderBrowsers(page);
            if (width >= 700) assert.ok(containers > 0, `${width}${kind}: nothing to imitate`);
            assert.deepEqual(await pressed(), links, `${width}${kind}, an older browser`);
        }
    }
});

layout('a narrow tile\'s button goes without its icon, a wider one\'s and a phone\'s keep it', ['app', 'header', 'cart'], async (show, box, page) => {
    // The row of the price has 290 px or less in the narrow ones.
    for (const [tile, icon] of [[324, false], [325, true]]) {
        await show(1440, `<main class="catalog-page"><div style="width: ${tile}px">${card('SSD', '900 CZK', FACTS)}</div></main>`);
        assert.equal((await box('.product-card__bottom')).width, tile - 34);
        assert.equal(await page.locator('.cart-add__button svg').isVisible(), icon, `${tile}`);
    }
    await show(320, `<main class="catalog-page"><div class="products-grid">${card('SSD', '900 CZK', FACTS)}</div></main>`);
    assert.equal(await page.locator('.cart-add__button svg').isVisible(), true);
});

layout('the everyday names of facts are whole on every tile, and the value beside them still begins', ['app', 'header', 'cart'], async (show, box, page) => {
    const value = 'NVIDIA GeForce RTX 5070 Ti Laptop GPU, 12 GB GDDR7';
    const names = ['Grafická karta', 'Operační paměť', 'Úložiště', 'Procesor', 'Накопичувач', 'Оперативна пам’ять', 'Відеокарта', 'Процесор'];
    const facts = () => page.evaluate(() => [...document.querySelectorAll('.product-card__specs li')].map((fact) => {
        const [name, value, words] = [fact.querySelector('span'), fact.querySelector('strong'), document.createRange()];
        words.selectNodeContents(name.querySelector('span').firstChild);
        const width = name.getBoundingClientRect().width;
        return { name: name.textContent, cut: Math.round(words.getBoundingClientRect().width - width), width, value: value.getBoundingClientRect().width, valueCut: value.scrollWidth > value.clientWidth };
    }));
    for (const width of [700, 768, 900, 1200, 1300, 1440, 1700, 1920]) {
        for (const kind of ['', ' products-grid--four']) {
            const cards = [names.slice(0, 4), names.slice(4), ['Послідовна швидкість читання']].map((some) => card('SSD', '900 CZK', some.map((name) => [name, value]))).join('');
            await show(width, `<main class="catalog-page"><div class="products-grid${kind}">${cards}</div></main>`);
            const shown = await facts();
            const long = shown.pop();
            for (const fact of shown) {
                assert.ok(fact.cut <= 0, `${width}${kind}: «${fact.name}» is cut by ${fact.cut}px`);
                assert.ok(fact.value >= 90, `${width}${kind}: the value beside «${fact.name}» has ${fact.value}px`);
            }
            const short = shown.find((fact) => fact.name === 'Procesor');
            assert.ok(short.width < 70 || !short.valueCut, `${width}${kind}: a short name holds ${short.width}px it does not need`);
            if (width >= 1200) assert.ok(long.cut > 0 && long.value > 90, `${width}${kind}: a longer name gives way to its value`);
        }
    }
});

layout('on a phone the names of a card\'s facts are read to the end, and a fact keeps its place beside an unknown one', ['app', 'header', 'cart'], async (show, box) => {
    await show(360, `<main class="catalog-page"><div class="products-grid">${card('SSD', '900 CZK', FACTS)}</div></main>`);
    for (const place of [1, 2]) {
        const name = await box(`.product-card__specs li:nth-child(${place}) span`);
        assert.ok(name.textRight <= name.right + 1, `fact ${place}: the text ends at ${name.textRight}, its place at ${name.right}`);
    }
    const [second, last] = [await box('.product-card__specs li:nth-child(2)'), await box('.product-card__specs li:nth-child(4)')];
    assert.equal(last.left, second.left);
});

layout('a phone sets the name of a characteristic above its value, a wide window beside it', ['app', 'header', 'product'], async (show, box) => {
    for (const [width, above] of [[360, true], [480, true], [768, false], [1440, false]]) {
        await show(width, `<main class="catalog-page product-show"><dl class="product-show__specs"><div><dt>Максимальна тактова частота</dt><dd>4,5 GHz</dd></div></dl></main>`);
        const [name, value] = [await box('dt'), await box('dd')];
        assert.equal(value.left === name.left, above, `${width}: the name begins at ${name.left}, the value at ${value.left}`);
        if (above) assert.ok(name.height < 30, `${width}: the name takes ${name.height}px`);
    }
});

layout('the cart stands on the edges of the header and the footer, with goods in it and without', ['app', 'header', 'cart'], async (show, box) => {
    for (const width of [360, 768, 1440, 1920]) {
        for (const filled of [false, true]) {
            await show(width, `<main class="catalog-page cart-page"><header class="store-header"><div class="store-header__bar"></div></header>
                <div class="cart-page__body"><div class="cart-page__layout${filled ? '' : ' cart-page__layout--alone'}">
                    <section class="cart-page__main"><div class="cart-search__field"><input></div></section>${filled ? '<aside class="cart-page__side"><div class="cart-side"></div></aside>' : ''}
                </div></div><footer class="catalog-footer"></footer></main>`);
            const [header, footer, search] = [await box('.store-header__bar'), await box('.catalog-footer'), await box('.cart-search__field')];
            const last = filled ? await box('.cart-side') : search;
            const place = `${width}, ${filled ? 'filled' : 'empty'}: the cart stands from ${search.left} to ${last.right}`;
            assert.deepEqual([search.left, last.right], [header.left, header.right], place);
            assert.deepEqual([search.left, last.right], [footer.left, footer.right], place);
        }
    }
});

layout('a removed line with a long name keeps the cart inside the window, and «undo» and the other lines in reach', ['app', 'header', 'cart'], async (show, box, page) => {
    const name = 'Модуль пам’яті Patriot Viper Elite 5 Ultra RGB 64 GB DDR5-6400 (комплект 2 × 32 GB) з радіатором, новий';
    for (const width of [320, 360, 390, 600, 768, 1024, 1440, 1920]) {
        await show(width, `<main class="catalog-page cart-page"><div class="cart-page__body"><div class="cart-page__layout"><section class="cart-page__main"><ol class="cart-lines">
            <li class="cart-line cart-line--removed"><div class="cart-line__info"><p class="cart-line__removed"><b>Прибрано</b> · ${name}</p><p class="cart-line__note">Уже не продається</p></div><button class="cart-line__undo">Повернути</button></li>
            <li class="cart-line"><a class="cart-line__photo"></a><div class="cart-line__info"><h3 class="cart-line__title"><a>${name}</a></h3></div><div class="cart-line__price"><span>152 999 CZK</span></div>
                <div class="cart-line__quantity"><button></button><output>1</output><button></button></div><strong class="cart-line__sum">152 999 CZK</strong><button class="cart-line__remove"></button></li>
            </ol></section><aside class="cart-page__side"><div class="cart-side"></div></aside></div></div></main>`);
        const [list, undo, remove, sum, note] = [await box('.cart-lines'), await box('.cart-line__undo'), await box('.cart-line__remove'), await box('.cart-line__sum'), await box('.cart-line__note')];
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth) <= width, `${width}: the page is wider than the window`);
        assert.equal(undo.right, list.right, `${width}: «undo» ends at ${undo.right}, the list at ${list.right}`);
        // On a phone the remove button's own edge reaches a little over the list, as its cross stands on the edge.
        assert.ok(remove.right <= Math.min(width, list.right + 8) && sum.right <= list.right, `${width}: the next line's button ends at ${remove.right}, its sum at ${sum.right}`);
        assert.ok(note.textRight <= undo.left, `${width}: the reason runs under «undo»`);
    }
});

layout('the first block of the cart\'s side has no line and no gap above it', ['app', 'header', 'cart'], async (show, box) => {
    // A cart with nothing in it has no totals: the block with its link is then the first one, and a dividing line above
    // it would divide it from nothing.
    await show(1440, `<main class="catalog-page cart-page"><div class="cart-page__body"><div class="cart-page__layout"><section class="cart-page__main"></section>
        <aside class="cart-page__side"><div class="cart-side"><div class="cart-side__block cart-side__block--first"><span class="cart-side__label">Link</span></div>
        <div class="cart-side__block" id="second"><span class="cart-side__label">Next</span></div></div></aside></div></div></main>`);
    const [first, second, label] = [await box('.cart-side__block--first'), await box('#second'), await box('.cart-side__label')];
    assert.equal(first.height, label.height);
    assert.equal(second.height, label.height + 21);
});

test('the ring of a card reached by the keyboard is drawn inside the card, where it is not cut off', () => {
    // The card cuts off what is drawn beyond its edge (its photograph has square corners), so a ring set outside the
    // card's link was never seen at all.
    const [app, cart] = ['app', 'cart'].map((name) => read(`resources/css/${name}.css`).toString());
    assert.match(app, /\.product-card \{[^}]*overflow: hidden/);
    const offset = cart.match(/\.product-card__link:focus-visible::after \{[^}]*outline-offset: (-?\d+)px/);
    assert.ok(offset && Number(offset[1]) < 0, 'the ring of a card stands outside it');
});

layout('what scrolls in the filters passes under their heading and their foot, the thumbs of the price too', ['app', 'header'], async (show, box, page) => {
    const rows = '<label class="check-row"><input type="checkbox"><span>Samsung</span><small>(5)</small></label>'.repeat(30);
    const section = (body) => `<section class="filter-section filter-section--open"><div class="filter-section__motion"><div class="filter-section__content">${body}</div></div></section>`;
    const thumb = (which, active = '') => `<input type="range" class="price-range__input price-range__input--${which} ${active}" min="0" max="100" value="${which === 'min' ? 0 : 100}">`;
    // Which of the two thumbs was taken last changes their order, and either may be the one that comes out on top.
    for (const [width, active] of [[1440, 'min'], [1440, 'max'], [390, 'min'], [390, 'max']]) {
        await show(width, `<main class="catalog-page"><div class="catalog-layout"><div class="catalog-filters-root"><aside class="filters-panel filters-panel--open" style="transition: none"><header><strong>Фільтри</strong></header>
            ${section(rows)}${section(`<div class="price-range"><div class="price-range__control">${['min', 'max'].map((which) => thumb(which, which === active ? 'price-range__input--active' : '')).join('')}</div></div>`)}${section(rows)}
            <footer class="filters-mobile-footer"><button>Показати</button></footer></aside></div></div></main>`);
        for (const bar of width > 900 ? ['header'] : ['header', 'footer']) {
            for (const which of ['min', 'max']) {
                const { apart, met } = await page.evaluate(([bar, which]) => {
                    const panel = document.querySelector('.filters-panel');
                    const [stays, moves] = [panel.querySelector(`:scope > ${bar}`), panel.querySelector(`.price-range__input--${which}`)];
                    const middle = (node) => { const { top, height } = node.getBoundingClientRect(); return top + height / 2; };
                    panel.scrollTop += middle(moves) - middle(stays);
                    const { left, right } = moves.getBoundingClientRect();
                    const met = document.elementFromPoint(which === 'min' ? left + 20 : right - 20, middle(moves));
                    return { apart: Math.abs(middle(moves) - middle(stays)), met: stays.contains(met) ? bar : met?.className };
                }, [bar, which]);
                assert.ok(apart < 2, `${width}: the ${which} thumb is ${apart}px away from the ${bar} and the test says nothing`);
                assert.equal(met, bar, `${width}, ${active} taken last: the ${which} thumb lies over the ${bar}`);
            }
        }
    }
});

layout('a maker\'s code in a pair of offers stays in one line on a phone', ['app', 'first-screen', 'home'], async (show, box) => {
    for (const width of [360, 390, 412]) {
        const offer = '<a class="pair__offer"><span class="pair__photo"></span><span class="pair__text"><span class="pair__name">Example 32GB DDR4-3200 SODIMM <span class="code">AB32C4SFD832A.C16FF</span></span></span></a>';
        await show(width, `<main class="catalog-page home-page"><div class="home-story"><section class="ask"><ul class="pairs" data-count="1"><li class="pair"><dl class="pair__same"></dl>${offer}${offer}</li></ul></section></div></main>`);
        const [code, name] = [await box('.code'), await box('.pair__name')];
        assert.ok(code.textHeight < 25, `${width}: the code takes ${code.textHeight}px`);
        assert.ok(code.textRight <= name.right + 1, `${width}: the code ends at ${code.textRight}, its place at ${name.right}`);
    }
});

layout('the heading over the doors of drives stands beside its link in a column of one', ['app', 'first-screen', 'home'], async (show, box) => {
    for (const width of [1440, 1920]) {
        const kind = (name, wide) => `<section class="doors__kind" style="--wide: ${wide}; --last: 1"><h3 class="doors__head"><a class="doors__all"><strong>${name}</strong> <span>Показати всі (36)</span></a></h3><ul class="doors__list"></ul></section>`;
        await show(width, `<main class="catalog-page home-page"><div class="home-story"><div class="doors" style="--columns: 5">${kind(kindCalled({ word: 'ssd' }, 'SSD-накопичувачі'), 1)}${kind('Оперативна пам’ять', 2)}${kind('Процесори', 2)}</div></div></main>`);
        assert.ok((await box('.doors__all')).textHeight < 36, `${width}: ${(await box('.doors__all')).textHeight}px`);
    }
});
