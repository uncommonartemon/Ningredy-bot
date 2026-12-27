import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { compile } from '@tailwindcss/node';
import { Scanner } from '@tailwindcss/oxide';

// Every page waits for this stylesheet before it draws anything. Tailwind writes a rule for each word it reads that looks
// like a class, so what it reads decides what every visitor downloads.
const styles = fileURLToPath(new URL('../../resources/css/', import.meta.url));
const project = fileURLToPath(new URL('../../', import.meta.url));

const read = async () => {
    const compiler = await compile(readFileSync(`${styles}app.css`, 'utf8'), { base: styles, onDependency: () => {} });
    const automatic = compiler.root === 'none' ? [] : [{ base: project, pattern: '**/*', negated: false }];
    const scanner = new Scanner({ sources: [...automatic, ...compiler.sources] });
    return { css: compiler.build(scanner.scan()), files: scanner.files.map((file) => file.slice(project.length).replaceAll('\\', '/')) };
};

test('the shop’s stylesheet is made from the storefront’s own templates and scripts only', async () => {
    const { files } = await read();
    assert.ok(files.includes('resources/js/Pages/Home.vue') && files.includes('resources/js/i18n.js'), 'the storefront is read');
    assert.deepEqual(files.filter((file) => !/^resources\/js\/.+\.(js|vue)$/.test(file)), []);
});

test('the stylesheet keeps the classes the templates write and none made of a word of the PHP code', async () => {
    const { css } = await read();
    assert.match(css, /\.sr-only\s*\{/);
    assert.doesNotMatch(css, /product-image-discovery/);
});
