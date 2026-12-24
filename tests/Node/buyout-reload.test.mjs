import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

// What keeps a reloaded page where the visitor was (decision of 2026-12-24): a browser puts the page back by itself, and two
// things of the page's own used to spoil that - a glide that was on from the start, and the moving canvas taken for an anchor.
const read = (name) => readFileSync(new URL(`../../resources/buyout/${name}`, import.meta.url), 'utf8');
const css = read('page.css').replace(/\/\*[\s\S]*?\*\//g, '');
const rules = [...css.matchAll(/([^{}]+)\{([^{}]*)\}/g)].map(([, selector, body]) => ({ selector: selector.trim(), body }));

test('a jump glides only after the visitor has pressed something', () => {
    const smooth = rules.filter((rule) => /scroll-behavior\s*:\s*smooth/.test(rule.body));
    assert.ok(smooth.length > 0, 'the glide is gone altogether');
    for (const rule of smooth) {
        assert.match(rule.selector, /\.moves\b/, `"${rule.selector}" glides from the start`);
    }
    const app = read('app.js');
    for (const press of ['pointerdown', 'keydown']) {
        assert.ok(app.includes(`'${press}'`), `${press} does not start the glide`);
    }
    assert.match(app, /classList\.add\('moves'\)/);
});

test('the moving canvas is never the anchor of the scroll', () => {
    const paper = rules.filter((rule) => rule.selector.split(',').some((one) => one.trim() === '.paper'));
    assert.ok(paper.some((rule) => /overflow-anchor\s*:\s*none/.test(rule.body)));
});

test('a page brought back by the browser shows the lines of the kind it puts back', () => {
    assert.match(read('form.js'), /addEventListener\('pageshow',\s*\(\)\s*=>\s*follow\(/);
});
