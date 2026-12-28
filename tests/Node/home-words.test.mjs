import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { bigWords, howToBuy, wayWords } from '../../resources/js/homeStoryWords.js';
import { conditionsLine, homeTitle } from '../../resources/js/homeWords.js';
import { configureCatalogLocales, useI18n } from '../../resources/js/i18n.js';

configureCatalogLocales({ storefront: ['cs', 'uk', 'en'], content: ['cs', 'uk'] });
const { locale, t, productCount } = useI18n();
const held = (...keys) => keys.map((key, index) => ({ key, count: 10 - index }));
const say = (code, what) => { locale.value = code; return what(); };

// StorefrontHeadTest reads the same examples: what a search engine is told is what the page says.
const examples = JSON.parse(readFileSync(new URL('./fixtures/home-words.json', import.meta.url), 'utf8'));

test('the title and the line under the heading name the goods and the conditions the catalog holds, and no others', () => {
    for (const { locale: code, goods, conditions, title, line } of examples.sentences) {
        assert.equal(say(code, () => homeTitle(t, goods, held(...conditions))), title);
        assert.equal(conditionsLine(t, held(...conditions)), line);
    }
    for (const [code, counts] of Object.entries(examples.counts)) {
        for (const [count, words] of Object.entries(counts)) assert.equal(say(code, () => productCount(Number(count))), words);
    }
});

test('the big lines offer a choice only where the catalog has one', () => {
    const lines = (code, ...keys) => say(code, () => bigWords(t, held(...keys)).join(' '));
    assert.equal(lines('cs', 'new', 'open_box', 'used'), 'Nové, nebo použité? Vyberte si.');
    assert.equal(lines('uk', 'new', 'used'), 'Нове чи вживане? Обирайте.');
    assert.equal(lines('en', 'new', 'used'), 'New or used? You choose.');
    // No used goods: the line does not ask about them.
    assert.equal(lines('cs', 'new', 'open_box'), 'Nové, nebo rozbalené? Vyberte si.');
    assert.equal(lines('cs', 'new'), 'Stav, cena, dostupnost.');
    assert.equal(lines('uk', 'used', 'open_box'), 'Стан, ціна, наявність.');
    assert.equal(lines('en'), 'Condition, price, stock.');
});

test('the way to what is not new is named after its first condition and names the others', () => {
    const way = (code, ...conditions) => say(code, () => Object.values(wayWords(t, { key: 'not_new', conditions })));
    assert.deepEqual(way('cs', 'used', 'open_box'), ['Použité', 'Použité a rozbalené zboží. Stav je uvedený u každé nabídky.', 'Zobrazit použité']);
    assert.deepEqual(way('uk', 'used', 'open_box'), ['Вживані', 'Вживані та з відкритої упаковки. Стан указано біля кожної пропозиції.', 'Дивитися вживані']);
    assert.deepEqual(way('en', 'used', 'open_box'), ['Used', 'Used and open-box goods. Every offer states its condition.', 'See used goods']);
    assert.deepEqual(way('cs', 'refurbished'), ['Repasované', 'Repasované zboží. Stav je uvedený u každé nabídky.', 'Zobrazit repasované']);
    assert.deepEqual(way('uk', 'open_box', 'used'), ['З відкритої упаковки', 'З відкритої упаковки та вживані. Стан указано біля кожної пропозиції.', 'Дивитися товари з відкритої упаковки']);
});

test('the ways to the new goods and to the parts name only the goods behind their links', () => {
    const text = (code, key, ...goods) => say(code, () => wayWords(t, { key, goods }).text);
    assert.equal(text('cs', 'new', 'laptop', 'component', 'other'), 'Nové notebooky, komponenty a další elektronika.');
    assert.equal(text('uk', 'new', 'laptop', 'component', 'other'), 'Нові ноутбуки, комплектуючі та інша техніка.');
    assert.equal(text('en', 'new', 'laptop', 'component', 'other'), 'New laptops, components and other electronics.');
    assert.equal(text('cs', 'new', 'component'), 'Nové komponenty.');
    assert.equal(text('cs', 'new', 'other'), 'Nová elektronika.');
    assert.equal(text('cs', 'parts', 'ssd', 'ram', 'cpu', 'gpu'), 'SSD, paměti, procesory a grafické karty. Hledejte podle modelu nebo přesného kódu.');
    assert.equal(text('uk', 'parts', 'ssd', 'ram', 'cpu', 'gpu'), 'SSD, пам’ять, процесори й відеокарти. Шукайте за моделлю або точним кодом.');
    assert.equal(text('en', 'parts', 'ssd', 'ram', 'cpu', 'gpu'), 'SSDs, memory, processors and graphics cards. Search by model or exact code.');
    assert.equal(text('cs', 'parts', 'ram', 'cpu'), 'Paměti a procesory. Hledejte podle modelu nebo přesného kódu.');
    assert.equal(text('uk', 'parts', 'ram', 'cpu'), 'Пам’ять і процесори. Шукайте за моделлю або точним кодом.');
    assert.equal(text('cs', 'parts'), 'Hledejte podle modelu nebo přesného kódu.');
});

test('the page speaks of sending the cart only when the shop can be written to', () => {
    locale.value = 'cs';
    const whole = 'Hledejte podle modelu nebo kódu. Porovnejte parametry. Vybrané zboží dejte do košíku a pošlete nám odkaz na něj – domluvíme se napřímo.';
    assert.equal(howToBuy(t, { channels: [{ kind: 'phone' }, { kind: 'email' }] }), whole);
    // Neither an address nor a phone number is a way to send a cart.
    for (const shop of [null, undefined, { channels: [], address: 'Praha' }, { channels: [{ kind: 'phone' }] }]) assert.equal(howToBuy(t, shop), 'Hledejte podle modelu nebo kódu. Porovnejte parametry.');
});

test('every language has every word of the start page', () => {
    const paths = (value, at = '') => (typeof value === 'object' ? Object.entries(value).flatMap(([key, inner]) => paths(inner, `${at}.${key}`)) : [at]);
    const of = (code) => say(code, () => paths(t('home')).sort());
    assert.deepEqual(of('cs'), of('en'));
    assert.deepEqual(of('uk'), of('en'));
});

test('the start page calls a condition by the word the catalog has for it', () => {
    assert.doesNotMatch(say('uk', () => JSON.stringify(t('home'))), /розпакован/i);
    assert.doesNotMatch(say('en', () => JSON.stringify(t('home'))), /restored/i);
});

test('no language promises what neither the catalog nor a setting of the shop holds', () => {
    const claims = {
        en: /cheaper|hard to find|prices worth|we check|is checked|checked,|take (just )?a look|any shop|restores laptops|after restoration|warranty on|best price/i,
        cs: /levněj|najdete jen těžko|se vyplatí porovnat|prověřujeme|zkontrolovan|jen se podívejte|snesou srovnání|repasuje|po repasi|nejlepší cen/i,
        uk: /дешевш|важко знайти|варто (побачити|порівняти)|перевіря|перевірен|подивіться|будь-яким магазином|відновлює|після відновлення|найкращ/i,
    };
    for (const [code, claim] of Object.entries(claims)) {
        const said = say(code, () => JSON.stringify([t('home'), t('product'), t('cart'), t('header'), t('contact')]));
        assert.doesNotMatch(said, claim, code);
    }
});
