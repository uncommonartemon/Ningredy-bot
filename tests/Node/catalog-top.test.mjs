import assert from 'node:assert/strict';
import test from 'node:test';
import { pageHeading, stepBack } from '../../resources/js/catalogTop.js';

const shelf = { slug: 'components' };
const kind = { slug: 'ram' };

test('one step back leads to the shelf, then to the catalog, then to the start page', () => {
    assert.deepEqual(stepBack([shelf, kind]), { to: 'category', href: '/catalog?category=components', category: shelf });
    assert.deepEqual(stepBack([shelf]), { to: 'catalog', href: '/catalog', category: null });
    assert.deepEqual(stepBack([]), { to: 'home', href: '/', category: null });
});

test('from the answer to a search one step back leads to what was searched', () => {
    assert.deepEqual(stepBack([], 'samsung'), { to: 'catalog', href: '/catalog', category: null });
    assert.deepEqual(stepBack([shelf, kind], 'samsung'), { to: 'category', href: '/catalog?category=ram', category: kind });
    assert.equal(stepBack([shelf], '  ').to, 'catalog', 'spaces are no search');
});

test('the heading of a search says what was asked', () => {
    assert.equal(pageHeading(' samsung ', 'Hledání', 'Katalog'), 'Hledání: samsung');
    assert.equal(pageHeading('', 'Hledání', 'Katalog'), 'Katalog');
    assert.equal(pageHeading(null, 'Hledání', 'Katalog'), 'Katalog');
});
