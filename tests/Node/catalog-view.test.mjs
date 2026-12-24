import test from 'node:test';
import assert from 'node:assert/strict';
import { rememberView, savedView } from '../../resources/js/catalogView.js';

const browser = (kept = {}) => ({ getItem: (key) => kept[key] ?? null, setItem: (key, value) => { kept[key] = String(value); } });

test('the way the catalog is shown is kept for the next page and the next visit', () => {
    const storage = browser();
    assert.equal(savedView(() => storage), 'grid', 'who never chose gets tiles');
    rememberView('list', () => storage);
    assert.equal(savedView(() => storage), 'list');
    rememberView('grid', () => storage);
    assert.equal(savedView(() => storage), 'grid');
});

test('a word that is no way of showing the catalog is neither kept nor used', () => {
    const storage = browser({ catalog_view: 'table' });
    assert.equal(savedView(() => storage), 'grid');
    rememberView('list', () => storage);
    rememberView('table', () => storage);
    assert.equal(savedView(() => storage), 'list');
});

test('a browser that keeps nothing still shows the catalog', () => {
    const closed = () => { throw new Error('denied'); };
    assert.equal(savedView(closed), 'grid');
    assert.doesNotThrow(() => rememberView('list', closed));
    assert.equal(savedView(() => null), 'grid');
});
