// A run that has no browser says so with NINGREDY_TESTS_WITHOUT_BROWSER=1, as GitHub's jobs do (npm run test:without-browser).
export const withoutBrowser = process.env.NINGREDY_TESTS_WITHOUT_BROWSER === '1';
export const NO_BROWSER_HERE = 'needs a browser, and this run has none';

/** A reporter beside the ordinary one: how many tests this run left out for want of a browser. */
export default async function* (events) {
    let left = 0;
    for await (const { type, data } of events) {
        if (type === 'test:pass' && data.skip === NO_BROWSER_HERE) left++;
    }

    yield `\nSkipped for want of a browser: ${left}. «npm test» on a machine with Chromium runs them.\n`;
}
