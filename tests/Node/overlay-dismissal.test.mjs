import test from 'node:test';
import assert from 'node:assert/strict';
import { browserTest } from './browser.mjs';
import { clearBlockingOverlays } from '../../scripts/page-walls.mjs';

// A real browser with no network: setContent gives the exact document each case
// needs, so these assert behaviour rather than a guess about how some shop is
// built today.
const withPage = async (browser, html, assertions) => {
    const page = await browser.newPage();

    try {
        await page.setContent(html);
        await assertions(page);
    } finally {
        await page.close();
    }
};

const overlay = (inner) => `<!doctype html><html><body>
    <main><h1>Product</h1><img id="hero" src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" width="600" height="600"></main>
    <div id="consent" style="position:fixed;inset:0;background:#fff;z-index:9999">${inner}</div>
</body></html>`;

browserTest('a consent wall is dismissed before the page is read', async (t, browser) => {
    await withPage(browser, overlay('<p>We use cookies</p><button id="ok" onclick="consent.remove()">Accept all</button>'), async (page) => {
        const result = await clearBlockingOverlays(page);

        assert.equal(result.dismissed.length, 1);
        assert.match(result.dismissed[0].label, /Accept/i);
        assert.deepEqual(result.still_blocking, []);
    });
});

browserTest('a consent wall in another language is dismissed too', async (t, browser) => {
    // These shops are European; an English-only label list would leave every
    // one of them behind its own banner.
    await withPage(browser, overlay('<p>Cookies</p><button>Akzeptieren</button>'), async (page) => {
        const result = await clearBlockingOverlays(page);

        assert.equal(result.dismissed.length, 1);
    });
});

browserTest('a gallery viewer is never mistaken for an obstacle', async (t, browser) => {
    // The expanded gallery is a full-screen dialog with a close button - the
    // one overlay that must survive, because it holds what we came for.
    await withPage(browser, `<!doctype html><html><body>
        <dialog open id="viewer" style="position:fixed;inset:0;z-index:9999">
            <button aria-label="Close">x</button>
            <img src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" width="900" height="900">
        </dialog>
    </body></html>`, async (page) => {
        const result = await clearBlockingOverlays(page);

        assert.deepEqual(result.dismissed, []);
        assert.deepEqual(result.still_blocking, []);
    });
});

browserTest('an overlay with no way out is reported instead of hidden', async (t, browser) => {
    // Silence here would leave the agent planning a recipe for a document it
    // cannot actually see.
    await withPage(browser, overlay('<p>Subscribe to our newsletter</p>'), async (page) => {
        const result = await clearBlockingOverlays(page);

        assert.deepEqual(result.dismissed, []);
        assert.equal(result.still_blocking.length, 1);
    });
});

browserTest('ordinary page furniture is left alone', async (t, browser) => {
    // A sticky header is pinned and visible but blocks nothing; treating it as
    // an obstacle would have the runner clicking through the site menu.
    await withPage(browser, `<!doctype html><html><body>
        <header style="position:sticky;top:0;height:60px"><a href="/menu">Menu</a></header>
        <main><img src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" width="600" height="600"></main>
    </body></html>`, async (page) => {
        const result = await clearBlockingOverlays(page);

        assert.deepEqual(result.dismissed, []);
        assert.deepEqual(result.still_blocking, []);
    });
});

browserTest('a cookie wall carrying a brand logo is still dismissed', async (t, browser) => {
    // Requiring no image at all was too strict: every consent banner has a
    // logo, and one 32px image made the whole wall untouchable.
    await withPage(browser, overlay('<img src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" width="32" height="32">'
        + '<p>We use cookies</p><button>Accept all</button>'), async (page) => {
        const result = await clearBlockingOverlays(page);

        assert.equal(result.dismissed.length, 1);
    });
});

browserTest('a settings button is not mistaken for an accept button', async (t, browser) => {
    // "Cookie settings" contains "ok", so substring matching clicked the button
    // that opens preferences instead of the one that closes the wall.
    await withPage(browser, overlay('<p>Cookies</p><button id="prefs">Cookie settings</button>'), async (page) => {
        const result = await clearBlockingOverlays(page);

        assert.deepEqual(result.dismissed, []);
        assert.equal(result.still_blocking.length, 1);
    });
});

const picture = '<img id="hero" src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" width="600" height="600">';
const inPage = (inner) => `<!doctype html><html><body><main><h1>Product</h1>${picture}</main>${inner}</body></html>`;
const gone = "document.querySelectorAll('.wall').forEach((element) => element.remove());window.pressed=(window.pressed||[]).concat(this.textContent)";
const pressed = (page) => page.evaluate(() => window.pressed || []);

browserTest('a dark backdrop goes with the banner that stands beside it', async (t, browser) => {
    // How OneTrust and Cookiebot draw it: what covers the page has no button, what has the button covers nothing.
    await withPage(browser, inPage(`<div class="basket" style="position:fixed;top:0;left:0;right:0;height:60px;z-index:20"><button onclick="${gone}">Continue shopping</button></div>
        <div class="wall filter" style="position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:9"></div>
        <div class="wall banner" style="position:fixed;bottom:0;left:0;right:0;height:90px;background:#fff;z-index:10">
            This site uses cookies <a href="#policy">Cookie policy</a><button>Cookie settings</button><button onclick="${gone}">Reject all</button><button onclick="${gone}">Accept cookies</button></div>`), async (page) => {
        const result = await clearBlockingOverlays(page);

        assert.deepEqual(await pressed(page), ['Accept cookies']);
        assert.deepEqual(result.still_blocking, []);
    });
});

for (const [language, text, label] of [
    ['Czech', 'Používáme cookies', 'Souhlasím a pokračovat'], ['Czech', 'Nastavení soukromí', 'Povolit vše'], ['German', 'Deine Privatsphäre', 'Annehmen'],
    ['Hungarian', 'Sütiket használunk', 'Összes süti elfogadása'], ['Spanish', 'Tu privacidad es importante', 'Permitir cookies'],
    ['Polish', 'Pliki cookies', 'Akceptuję wszystkie'], ['Lithuanian', 'Ši svetainė naudoja slapukus', 'Leisti visus'], ['Finnish', 'Evästeistä', 'Hyväksy ja sulje'],
    ['Ukrainian', 'Ми використовуємо файли кукі', 'Прийняти всі'],
]) browserTest(`a ${language} shop is agreed with in its own words: ${label}`, async (t, browser) => {
    await withPage(browser, inPage(`<div class="wall" style="position:fixed;inset:0;background:#fff;z-index:9"><p>${text}</p><button onclick="${gone}">${label}</button></div>`), async (page) => {
        const result = await clearBlockingOverlays(page);

        assert.deepEqual(await pressed(page), [label]);
        assert.deepEqual(result.still_blocking, []);
    });
});

browserTest('a button in words nobody listed is known by its name in the code', async (t, browser) => {
    await withPage(browser, inPage(`<div class="wall" style="position:fixed;inset:0;background:#fff;z-index:9"><p>cookie</p>
        <button id="rejectAll" onclick="${gone}">უარყოფა</button><button id="acceptAll" onclick="${gone}">დადასტურება</button></div>`), async (page) => {
        await clearBlockingOverlays(page);

        assert.deepEqual(await pressed(page), ['დადასტურება']);
    });
});

browserTest('a tab that is called «Consent» is not a way out', async (t, browser) => {
    await withPage(browser, inPage(`<div class="wall" style="position:fixed;inset:0;background:#fff;z-index:9"><a role="tab" href="#" onclick="window.pressed=['tab']">Souhlas</a><p>Cookies</p>
        <button onclick="${gone}">Povolit</button></div>`), async (page) => {
        await clearBlockingOverlays(page);

        assert.deepEqual(await pressed(page), ['Povolit']);
    });
});

browserTest('of two ways to agree the one for everything is taken', async (t, browser) => {
    await withPage(browser, inPage(`<div class="wall" style="position:fixed;inset:0;background:#fff;z-index:9"><p>Cookies</p>
        <button onclick="${gone}">Auswahl erlauben</button><button onclick="${gone}">Alle zulassen</button></div>`), async (page) => {
        await clearBlockingOverlays(page);

        assert.deepEqual(await pressed(page), ['Alle zulassen']);
    });
});

browserTest('a plain block that works as a button is pressed, a real button before it', async (t, browser) => {
    const choice = `<div style="cursor:pointer" onclick="${gone}"><span>Allow marketing</span></div>`;
    const wall = (inner) => inPage(`<div class="wall" style="position:fixed;inset:0;background:#fff;z-index:9"><p>Cookies</p>${choice}${inner}</div>`);

    await withPage(browser, wall(`<span style="cursor:pointer" onclick="${gone}">Zaakceptuj wszystkie</span>`), async (page) => {
        const result = await clearBlockingOverlays(page);

        assert.deepEqual(await pressed(page), ['Zaakceptuj wszystkie']);
        assert.deepEqual(result.still_blocking, []);
    });
    await withPage(browser, wall(`<button onclick="${gone}">Accept</button>`), async (page) => {
        await clearBlockingOverlays(page);

        assert.deepEqual(await pressed(page), ['Accept']);
    });
});

browserTest('what covers nothing is neither pressed nor reported', async (t, browser) => {
    // Every one of these was reported to the agent as a wall: a menu parked beside the screen, a layer that lets
    // every press through, a column of the page that stays in sight.
    await withPage(browser, inPage(`<div class="mobile-nav" style="position:fixed;left:-340px;top:0;width:340px;height:100vh"><button onclick="${gone}">Close</button></div>
        <div class="toasts" style="position:fixed;inset:0;pointer-events:none;z-index:99"></div>
        <div class="buy-box" style="position:sticky;top:0;width:100%;height:100vh"><button onclick="${gone}">Continue to checkout</button></div>
        <div class="buy-bar" style="position:fixed;bottom:0;left:0;right:0;height:90px"><button onclick="${gone}">Continue</button></div>`), async (page) => {
        const result = await clearBlockingOverlays(page);

        assert.deepEqual(result, { dismissed: [], still_blocking: [] });
        assert.deepEqual(await pressed(page), []);
    });
});

browserTest('consent asked for in a strip along the bottom is given too', async (t, browser) => {
    // It covers no picture, but the dots of a gallery viewer stand under it (paymore.com lost two photos of three).
    const strip = (inner) => inPage(`<div class="wall" style="position:fixed;bottom:0;left:0;right:0;height:110px;background:#fff;z-index:9">${inner}</div>`);

    await withPage(browser, strip(`Privacy settings <button onclick="${gone}">Deny</button><button onclick="${gone}">Accept All</button>`), async (page) => {
        const result = await clearBlockingOverlays(page);

        assert.deepEqual(await pressed(page), ['Accept All']);
        assert.deepEqual(result.still_blocking, []);
    });
    await withPage(browser, strip('Cookies <button onclick="window.pressed=(window.pressed||[]).concat(1)">OK</button><button onclick="window.pressed.push(2)">Close</button>'), async (page) => {
        const result = await clearBlockingOverlays(page);

        // It stayed, and it covers nothing: one press is all it is worth.
        assert.deepEqual(await pressed(page), [1]);
        assert.deepEqual(result.still_blocking, []);
    });
});

browserTest('a link to another page is not a button, whatever it says', async (t, browser) => {
    await withPage(browser, inPage(`<div id="consent" style="position:fixed;inset:0;background:#fff;z-index:9"><p>Cookies</p>
        <a href="https://shop.test/terms" onclick="window.pressed=['left'];return false">Accept our policy</a><a href="#" onclick="window.pressed=(window.pressed||[]).concat('agreed');consent.remove()">OK</a></div>`), async (page) => {
        await clearBlockingOverlays(page);

        assert.deepEqual(await pressed(page), ['agreed']);
    });
});

browserTest('a wall that stays after the press is said to be there still', async (t, browser) => {
    await withPage(browser, inPage('<div id="stubborn" style="position:fixed;inset:0;background:#fff;z-index:9"><p>Cookies</p><button>Accept all</button></div>'), async (page) => {
        const result = await clearBlockingOverlays(page);

        assert.equal(result.dismissed.length, 1);
        assert.deepEqual(result.still_blocking, ['#stubborn']);
    });
});

browserTest('a wall that takes its time to fade is pressed once', async (t, browser) => {
    await withPage(browser, inPage(`<div id="slow" style="position:fixed;inset:0;background:#fff;z-index:9"><p>Cookies</p>
        <button onclick="window.pressed=['agreed'];setTimeout(() => slow.remove(), 900)">Accept all</button><button onclick="window.pressed.push('closed')">Close</button></div>`), async (page) => {
        const result = await clearBlockingOverlays(page);

        assert.deepEqual(await pressed(page), ['agreed']);
        assert.deepEqual(result.still_blocking, []);
    });
});

browserTest('a subscription window is closed, whatever picture it carries', async (t, browser) => {
    await withPage(browser, inPage(`<div class="wall" style="position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:9"></div>
        <div class="wall" style="position:fixed;left:20%;top:20%;width:60%;height:60%;background:#fff;z-index:10"><img src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" width="300" height="200">
            <input type="email"><button onclick="${gone}">Continue</button><button aria-label="Close dialog" onclick="${gone}">x</button></div>`), async (page) => {
        const result = await clearBlockingOverlays(page);

        assert.deepEqual(await pressed(page), ['x']);
        assert.deepEqual(result.still_blocking, []);
    });
});

browserTest('an application drawn in a fixed box is the page itself', async (t, browser) => {
    await withPage(browser, `<!doctype html><html><body><div id="app" style="position:fixed;inset:0;overflow:auto"><main><h1>Product</h1>
        <button onclick="${gone}">Continue</button></main></div></body></html>`, async (page) => {
        assert.deepEqual(await clearBlockingOverlays(page), { dismissed: [], still_blocking: [] });
        assert.deepEqual(await pressed(page), []);
    });
});
