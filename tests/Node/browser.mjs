import test, { after } from 'node:test';
import { chromium } from 'playwright-core';
import { NO_BROWSER_HERE, withoutBrowser } from './without-browser.mjs';

// The one way a test gets a browser. In a run that has none (without-browser.mjs) the tests that need one are skipped
// under their own names with the reason, and everything else runs; otherwise nothing is skipped. browser-way.test.mjs
// holds that no test goes around this file.
export { withoutBrowser };

let opened = null;
after(async () => (await opened)?.close());

/** A test that drives a browser of its own accord: `run(t, browser)`. A file has one browser; closed by a test, it is opened anew. */
export function browserTest(name, ...rest) {
    const run = rest.pop();

    browserProgramTest(name, rest[0] ?? {}, async (t) => {
        if (!(await opened)?.isConnected()) opened = launch();
        const browser = await opened;
        if (!browser) return t.skip('No Chromium available on this machine.');

        await run(t, browser);
    });
}

/** A test of a program that opens its browser itself. A file with one holds no other kind of test. */
export function browserProgramTest(name, options, run) {
    test(name, { ...options, skip: withoutBrowser ? NO_BROWSER_HERE : options.skip }, run);
}

async function launch() {
    for (const channel of ['msedge', 'chrome', null]) {
        try {
            return await chromium.launch({ headless: true, ...(channel ? { channel } : {}) });
        } catch {
            // Try the next locally available Chromium.
        }
    }

    return null;
}
