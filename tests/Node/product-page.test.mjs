import assert from 'node:assert/strict';
import test from 'node:test';
import { cardAttributes, importantAttributes, specificationBlocks, tellingName } from '../../resources/js/attributeGroups.js';
import { barInReach } from '../../resources/js/goneAbove.js';
import { configureCatalogLocales, useI18n } from '../../resources/js/i18n.js';

// Decision of 2026-12-23: the product's page answers, in the order a buyer asks: what matters first about this kind of
// thing, how many there are, what the offer is called.
const group = (id, name) => ({ id, name, sort_order: 0 });
const row = (key, of = null, label = key) => ({ key, label, sort_order: 0, group: of });
const keys = (attributes) => attributes.map((attribute) => attribute.key);
const words = { heading: (of) => of.name, label: (attribute) => attribute.label };

test('the important facts are the card\'s, then the form\'s in its order, eight at most', () => {
    const attributes = ['audio', 'bus', 'cache', 'cores', 'socket', 'tdp', 'threads', 'turbo', 'type', 'width', 'year'].map((key) => row(key));
    const card = ['cores', 'turbo', 'socket', 'cache'];
    const form = ['cores', 'threads', 'missing', 'socket', 'type', 'tdp', 'turbo', 'cache', 'width', 'bus'];

    const important = keys(importantAttributes(attributes, { card, form }));

    assert.deepEqual(important, ['cores', 'turbo', 'socket', 'cache', 'threads', 'type', 'tdp', 'width']);
    assert.deepEqual(important.slice(0, 4), keys(cardAttributes(attributes, card).slice(0, 4)));
});

test('without a card\'s choice and without a form the block says what a card would', () => {
    const attributes = ['a', 'b', 'c', 'd', 'e', 'f'].map((key) => row(key));

    assert.deepEqual(keys(importantAttributes(attributes)), ['a', 'b', 'c', 'd']);
    assert.deepEqual(keys(importantAttributes(attributes, { card: ['e'], form: [] })), ['e', 'a', 'b', 'c']);
});

test('the block never repeats the whole list and never leaves a hole in its two columns', () => {
    const attributes = ['a', 'b', 'c', 'd', 'e', 'f', 'g'].map((key) => row(key));
    const form = keys(attributes);

    assert.deepEqual(importantAttributes(attributes.slice(0, 4), { form }), []);
    assert.equal(importantAttributes(attributes.slice(0, 6), { form }).length, 4);
    assert.equal(importantAttributes(attributes, { form }).length, 6);
});

test('groups and their rows follow the form, and what it does not name keeps the usual order', () => {
    const audio = group(1, 'Audio');
    const memory = group(2, 'Memory');
    const processor = group(3, 'Processor');
    const attributes = [row('jack', audio), row('speakers', audio), row('ram', memory), row('slots', memory), row('cache', processor), row('cpu', processor)];

    const blocks = specificationBlocks(attributes, ['cpu', 'ram'], words);

    assert.deepEqual(blocks.map((block) => block.group.name), ['Processor', 'Memory', 'Audio']);
    assert.deepEqual(keys(blocks[0].attributes), ['cpu', 'cache']);
    assert.deepEqual(specificationBlocks(attributes, [], words).map((block) => block.group.name), ['Audio', 'Memory', 'Processor']);
});

test('single rows whose heading only repeats them are gathered at the end with those without a group', () => {
    const attributes = [row('camera', group(1, 'Camera'), 'camera'), row('vram', group(2, 'Graphics'), 'Video memory'), row('system', null, 'System'),
        row('audio', group(3, 'Audio'), 'Audio')];

    const blocks = specificationBlocks(attributes, ['system'], words);

    assert.deepEqual(blocks.map((block) => [block.group?.name ?? null, keys(block.attributes)]), [['Graphics', ['vram']], [null, ['system', 'audio', 'camera']]]);
    assert.equal(blocks[1].rest, true);
    assert.deepEqual(specificationBlocks([], [], words), []);
});

test('a single offer is named only when its name says something', () => {
    assert.equal(tellingName({ is_base_configuration: true, name: 'Base' }, { name: 'Base', color: null }), null);
    assert.equal(tellingName({ name: 'Silver', color: 'silver' }, { name: 'Stříbrná', color: 'Stříbrná' }), null);
    // One of the two translated, the other not: they are the same word all the same.
    assert.equal(tellingName({ name: 'Silver', color: 'Silver' }, { name: 'Silver', color: 'Stříbrná' }), null);
    assert.equal(tellingName({ name: 'One module of a kit', color: 'Black' }, { name: 'Jeden modul ze sady', color: 'Černá' }), 'Jeden modul ze sady');
    assert.equal(tellingName(null, { name: null, color: null }), null);
});

test('the stock line says how many there are, the last one, or the state alone', () => {
    configureCatalogLocales({ storefront: ['cs', 'uk', 'en'], content: ['cs', 'uk'] });
    const { locale, stockLine } = useI18n();
    const said = (code) => { locale.value = code; return [stockLine('in_stock', 2), stockLine('in_stock', 1), stockLine('in_stock', 0), stockLine('out_of_stock', 3), stockLine(null, null)]; };

    assert.deepEqual(said('cs'), ['Skladem 2 ks', 'Skladem poslední kus', 'Skladem', 'Není skladem', 'Na dotaz']);
    assert.deepEqual(said('uk').slice(0, 2), ['У наявності 2 шт.', 'У наявності останній']);
    assert.deepEqual(said('en').slice(0, 2), ['In stock: 2 pcs', 'Last one in stock']);
    // The number stands nowhere else on the page, so goods to ask about say it too.
    locale.value = 'cs';
    assert.deepEqual([stockLine('unknown', 3), stockLine('unknown', 0), stockLine(null, 1)], ['Na dotaz · 3 ks', 'Na dotaz', 'Na dotaz · 1 ks']);
    locale.value = 'uk';
    assert.equal(stockLine('unknown', 3), 'Уточнити наявність · 3 шт.');
});

test('the shop\'s sentence is read in the visitor\'s language, else in the main one, and is not there while nobody wrote it', () => {
    configureCatalogLocales({ storefront: ['cs', 'uk'], content: ['cs', 'uk'] });
    const { locale, shopText } = useI18n();
    locale.value = 'uk';
    assert.equal(shopText({ cs: 'Česky', uk: 'Українською' }), 'Українською');
    assert.equal(shopText({ cs: 'Česky' }), 'Česky');
    assert.equal(shopText(undefined), '');
    assert.equal(shopText([]), '');
});

test('the bar is the button of a narrow window\'s first screen, and waits for the price to go on a wide one', () => {
    // A phone at the top of the page: the price is on the screen, the button is under the photos.
    assert.equal(barInReach({ narrow: true, priceGone: false, buttonAway: true }), true);
    assert.equal(barInReach({ narrow: true, priceGone: true, buttonAway: true }), true);
    // The button itself is on the screen: one button is enough.
    assert.equal(barInReach({ narrow: true, priceGone: false, buttonAway: false }), false);
    assert.equal(barInReach({ narrow: false, priceGone: true, buttonAway: false }), false);
    // A wide window scrolled to the photos' end, the panel still in view: nothing to repeat.
    assert.equal(barInReach({ narrow: false, priceGone: false, buttonAway: true }), false);
    assert.equal(barInReach({ narrow: false, priceGone: true, buttonAway: true }), true);
});
