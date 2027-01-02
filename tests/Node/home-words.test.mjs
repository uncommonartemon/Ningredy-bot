import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { compareLead, compareWords, doorNames, doorsLead, kindCalled, rangeName, sellerLine, statesWords, takesCart } from '../../resources/js/homeStoryWords.js';
import { conditionsLine, homeTitle } from '../../resources/js/homeWords.js';
import { configureCatalogLocales, useI18n } from '../../resources/js/i18n.js';

configureCatalogLocales({ storefront: ['cs', 'uk', 'en'], content: ['cs', 'uk'] });
const { locale, t, productCount } = useI18n();
const held = (...keys) => keys.map((key, index) => ({ key, count: 10 - index }));
const say = (code, what) => { locale.value = code; return what(); };

// StorefrontHeadTest reads the same examples: what a search engine is told is what the page says.
const examples = JSON.parse(readFileSync(new URL('./fixtures/home-words.json', import.meta.url), 'utf8'));

test('the title and the line under the heading name the goods and the conditions the catalog holds, and no others', () => {
    for (const { locale: code, goods, words, conditions, title, line } of examples.sentences) {
        assert.equal(say(code, () => homeTitle(t, goods, words, held(...conditions))), title);
        assert.equal(conditionsLine(t, held(...conditions)), line);
    }
    for (const [code, counts] of Object.entries(examples.counts)) {
        for (const [count, words] of Object.entries(counts)) assert.equal(say(code, () => productCount(Number(count))), words);
    }
});

test('without a pair the big lines offer a choice only where the catalog has one', () => {
    const lines = (code, ...keys) => say(code, () => compareWords(t, held(...keys)).join(' '));
    assert.equal(lines('cs', 'new', 'open_box', 'used'), 'Nové, nebo použité? Vyberte si.');
    assert.equal(lines('uk', 'new', 'used'), 'Нове чи вживане? Обирайте.');
    assert.equal(lines('en', 'new', 'used'), 'New or used? You choose.');
    // No used goods: the line does not ask about them.
    assert.equal(lines('cs', 'new', 'open_box'), 'Nové, nebo rozbalené? Vyberte si.');
    assert.equal(lines('cs', 'new'), 'Stav, cena, dostupnost.');
    assert.equal(lines('uk', 'used', 'open_box'), 'Стан, ціна, наявність.');
    assert.equal(lines('en'), 'Condition, price, stock.');
});

test('the big lines over the pairs name the conditions that stand in them', () => {
    const pairs = (...sides) => sides.map((conditions) => ({ offers: conditions.map((condition) => ({ condition })) }));
    const all = held('new', 'open_box', 'used');
    const said = (code, shown) => say(code, () => [compareWords(t, all, shown).join(' '), compareLead(t, shown)]);
    assert.equal(said('cs', pairs(['new', 'used']))[0], 'Nové, nebo použité? Porovnejte.');
    assert.equal(said('uk', pairs(['new', 'used']))[0], 'Нове чи вживане? Порівняйте.');
    // Only opened boxes stand beside the new goods: nothing is said of used ones.
    assert.equal(said('cs', pairs(['new', 'open_box']))[0], 'Nové, nebo rozbalené? Porovnejte.');
    assert.doesNotMatch(said('cs', pairs(['new', 'open_box'])).join(' '), /použit/i);
    assert.equal(said('cs', pairs(['open_box', 'used']))[0], 'Rozbalené, nebo použité? Porovnejte.');
    // A condition of several words takes two lines: on one it would make all of them small.
    // Of several pairs the first is named, the one whose goods are drawn beside the words: no pair compares what two of them hold together.
    assert.equal(said('cs', pairs(['open_box', 'used'], ['new', 'open_box']))[0], 'Rozbalené, nebo použité? Porovnejte.');
    assert.equal(said('cs', pairs(['new', 'open_box'], ['open_box', 'used']))[0], 'Nové, nebo rozbalené? Porovnejte.');
    assert.equal(said('en', pairs(['new', 'used']))[1], 'We show items with the same key specs side by side, so you can see the price difference at a glance.');
    assert.deepEqual(say('uk', () => compareWords(t, all, pairs(['open_box', 'used']))), ['З\u00a0відкритої', 'упаковки', 'чи вживане?', 'Порівняйте.']);
    assert.deepEqual(say('uk', () => compareWords(t, all, pairs(['new', 'open_box']))), ['Нове', 'чи з\u00a0відкритої', 'упаковки?', 'Порівняйте.']);
    // One sentence stands under every choice: it says what is seen there, and nothing of what is always so.
    for (const [code, lead] of Object.entries({ cs: 'Zboží se stejnými hlavními parametry ukazujeme vedle sebe, ať hned vidíte rozdíl v\u00a0ceně.',
        uk: 'Показуємо поруч товари з\u00a0однаковими основними характеристиками, щоб різницю в\u00a0ціні було видно одразу.' })) {
        for (const sides of [['new', 'used'], ['new', 'open_box'], ['open_box', 'used']]) assert.equal(said(code, pairs(sides))[1], lead);
    }
});

test('a door is named by what its goods are chosen by', () => {
    const read = ({ label }) => label;
    const door = (place, ...labels) => ({ place, values: labels.map((label) => ({ label })) });
    const names = (code, by, word, name, ...doors) => say(code, () => doorNames(t, { by, word, doors }, name, read));
    assert.deepEqual(names('cs', 'memory', 'ram', 'Paměti', door('laptop', 'DDR4'), door('desktop', 'DDR5'), door(null, 'MiniDIMM', 'DDR3')),
        ['Paměti do notebooku, DDR4', 'Paměti do stolního počítače, DDR5', 'Paměti MiniDIMM, DDR3']);
    assert.deepEqual(names('cs', 'size', 'ssd', 'SSD disky', door(null, 'M.2 2280')), ['SSD M.2 2280']);
    assert.deepEqual(names('cs', 'socket', 'cpu', 'Procesory', door(null, '1700'), door(null, 'AM5')), ['Procesory, patice 1700', 'Procesory, patice AM5']);
    // The heading over the doors says the same word: a longer one takes a line of its own beside its link.
    assert.deepEqual([kindCalled({ word: 'ssd' }, 'SSD disky'), kindCalled({ word: null }, 'Monitory')], ['SSD', 'Monitory']);
    // What a value holds is written as it is, whatever it looks like to a replacement.
    assert.deepEqual(names('cs', 'size', 'ssd', 'SSD disky', door(null, "$& {kind}")), ['SSD $& {kind}']);
});

test('the sentence over the doors asks only what there are doors to', () => {
    locale.value = 'cs';
    const module = (place, label) => ({ place, values: [{ label }] });
    const both = [module('laptop', 'DDR4'), module('desktop', 'DDR5')];
    const kinds = (memory, ...by) => [{ by: 'memory', doors: memory }, ...by.map((key) => ({ by: key, doors: [] }))];
    assert.match(doorsLead(t, kinds(both, 'size', 'socket')), /patice/);
    for (const held of [kinds(both, 'size'), kinds(both, 'socket'), kinds([module('laptop', 'DDR4'), module('laptop', 'DDR5')], 'size', 'socket'),
        kinds([module('laptop', 'DDR4'), module('desktop', 'DDR4')], 'size', 'socket'), kinds([], 'size', 'socket').slice(1)]) assert.equal(doorsLead(t, held), t('home.lead'));
});

test('of used goods the big lines speak only while there are some', () => {
    assert.equal(say('cs', () => statesWords(t, held('new', 'used')).join(' ')), 'Použitému říkáme použité.');
    for (const conditions of [held('new'), held('new', 'open_box'), []]) assert.deepEqual(statesWords(t, conditions), []);
});

test('without a pair nothing is said of goods side by side', () => {
    for (const code of ['cs', 'uk', 'en']) assert.equal(say(code, () => compareLead(t, [])), t('home.lead'));
});

test('who sells is said of what the shop filled in, and of nothing while it cannot be named and reached', () => {
    const channels = [{ kind: 'email' }];
    const of = (shop) => say('cs', () => sellerLine(t, shop)).replaceAll('\u00a0', ' ');
    assert.equal(of({ legal: { name: 'Example s.r.o.', company_id: '00000000' }, address: 'Praha', channels }), 'Example s.r.o., IČO 00000000, Praha.');
    assert.equal(of({ legal: { name: 'Example s.r.o.' }, channels }), 'Example s.r.o.');
    for (const shop of [null, undefined, { channels }, { legal: { name: 'Example' }, channels: [] }]) assert.equal(of(shop), '');
    // Neither an address nor a phone number is a way to send a cart.
    assert.equal(takesCart({ channels: [{ kind: 'phone' }, ...channels] }), true);
    for (const shop of [null, undefined, { channels: [], address: 'Praha' }, { channels: [{ kind: 'phone' }] }]) assert.equal(takesCart(shop), false);
});

test('a price range names its currency once', () => {
    const name = (min, max) => say('cs', () => rangeName(t, { min, max }, (value) => `${value} Kč`, String));
    assert.deepEqual([name(null, 3000), name(3000, 9000), name(9000, null)], ['do 3000 Kč', '3000–9000 Kč', 'od 9000 Kč']);
});

test('every language has every word of the start page', () => {
    const paths = (value, at = '') => (typeof value === 'object' ? Object.entries(value).flatMap(([key, inner]) => paths(inner, `${at}.${key}`)) : [at]);
    // A big word may take two lines in one language and one in another.
    const of = (code) => say(code, () => [...new Set(paths(t('home')).map((path) => path.replace(/\.\d+$/, '')))].sort());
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
        // One sentence uses such words and claims nothing: a price range is there to look into.
        const plain = said.replace(JSON.stringify(t('home.money.lead')), '""');
        assert.doesNotMatch(plain, claim, code);
    }
});
