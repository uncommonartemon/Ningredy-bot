import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { readdirSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { NO_BROWSER_HERE } from './without-browser.mjs';

// GitHub runs these tests on machines where a test with a browser is left out (decision of 2027-01-02). Which ones those
// are is known only if every browser comes through browser.mjs; a test going around it would fail there or need a list.
const folder = (path) => new URL(path, import.meta.url);
const files = (path, ending) => readdirSync(folder(path)).filter((name) => name.endsWith(ending))
    .map((name) => ({ name, text: readFileSync(folder(path + name), 'utf8') }));
const library = /['"](?:playwright|puppeteer)[\w/-]*['"]/;
const tests = files('./', '.mjs');

test('a test gets a browser from browser.mjs and from nowhere else', () => {
    assert.deepEqual(tests.filter(({ name, text }) => name !== 'browser-way.test.mjs' && library.test(text)).map(({ name }) => name), ['browser.mjs'],
        'Take the browser from browserTest() of browser.mjs instead of opening one.');
});

test('a file that starts a program with a browser of its own holds only tests that say so', () => {
    const programs = [...files('../../scripts/', '.mjs'), ...files('./fixtures/', '.mjs')].filter(({ text }) => library.test(text)).map(({ name }) => name);
    assert.ok(programs.includes('extract-product-gallery.mjs') && programs.includes('gallery-runner-preload.mjs'), programs.join(', '));
    const starting = tests.filter(({ name, text }) => name !== 'browser-way.test.mjs' && text.includes('node:child_process') && programs.some((program) => text.includes(program)));
    assert.ok(starting.length > 0);
    for (const { name, text } of starting) {
        assert.match(text, /\bbrowserProgramTest\(/, name);
        assert.doesNotMatch(text, /from ['"]node:test['"]/, `${name}: use browserProgramTest() of browser.mjs, and keep tests without a browser in a file of their own.`);
    }
});

test('a run without a browser skips the test that needs one and says why', () => {
    const { NODE_TEST_CONTEXT, NODE_OPTIONS, ...environment } = process.env;
    const run = spawnSync(process.execPath, ['--test', '--test-reporter=tap', '--test-reporter-destination=stdout', `--test-reporter=${folder('./without-browser.mjs').href}`, '--test-reporter-destination=stdout',
        fileURLToPath(folder('./gone-above.test.mjs'))], { env: { ...environment, NINGREDY_TESTS_WITHOUT_BROWSER: '1' }, encoding: 'utf8' });
    assert.equal(run.status, 0, run.stdout + run.stderr);
    assert.ok(run.stdout.includes(`# SKIP ${NO_BROWSER_HERE}`), run.stdout);
    assert.match(run.stdout, /Skipped for want of a browser: 1\./);
});
