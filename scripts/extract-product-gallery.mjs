import { createPublicProductUrlCheck, installProductNetworkGuard, downloadPublicProductImage, clearStoredProductServiceWorkers } from './public-product-http.mjs';
import { captureGalleryScoutInPage } from './gallery-focus.mjs';
import { GalleryTraversalProgress, readTraversalMediaInDocument, traversalMediaState, waitForTraversalMedia, resolveGalleryDocument, embeddedProductConflicts } from './gallery-traversal.mjs';
import { evaluateWithRecipeSelectors } from './recipe-dom-selectors.mjs';
import { PageActivity, pageHasSaidItsWord } from './page-activity.mjs';
import { clearBlockingOverlays } from './page-walls.mjs';
import { existsSync } from 'node:fs';
import { mkdir, readdir, readFile, realpath, rm, stat, writeFile } from 'node:fs/promises';
import { dirname, join } from 'node:path';
import { chromium } from 'playwright-core';
import { closeWithin, saveGalleryCheckpoint } from './gallery-checkpoint.mjs';
import { observedGalleryRenditions, rememberGalleryLayer, selectGalleryFrames, unresolvedGalleryImageProbes } from './gallery-observation.mjs';
import {
    browserServerEndpointFile,
    capturePageTextInPage,
    captureObservedControlsInPage,
    revealedCandidatesVisibilityInPage,
    revealedContainerTextInPage,
    controlLooksDisabled,
    renditionGuessRounds,
    controlNamesGallery,
    EXCLUDED_GALLERY_CONTEXT_PATTERN_SOURCE,
    galleryCollectionTarget,
    imageAssetKey,
    isAllowedProductNavigation,
    largerRenditions,
    normalizeImageCandidate,
    normalizeRecipeActions,
    prioritizeCandidateRenditions,
    recipeActionOpensGallery,
    recipeActionPlanStatus,
    recipeActionRequestedIndex,
    recipeActionIteratesElements,
    pickVariantOption,
    readProductIdentityInPage,
    recipeActionTraversesGallery,
    resolveRecipeActionTargetIndex,
    sameProductIdentity,
    setRenditionRules,
    settleLikeAReader,
    urlQualityScore,
    TRAVERSAL_CEILING,
    traversalCeiling,
} from './product-gallery-utils.mjs';

const sourceUrl = process.argv[2];
const limit = Math.max(1, Math.min(60, Number.parseInt(process.argv[3] || '20', 10)));
const scoutOnly = process.env.PRODUCT_GALLERY_SCOUT_ONLY === '1';
const observationFocusSelector = (process.env.PRODUCT_GALLERY_OBSERVATION_FOCUS || '').trim();
// The colour the operator asked for: a select_variant action picks the picker option that names it.
const requestedColor = (process.env.PRODUCT_GALLERY_REQUESTED_COLOR || '').trim();
// Opt-in only (empty by default): confines main-frame document navigation -
// the page itself moving to a different address, the initial load included
// - to this one host. Never applied to sub-resource requests (images,
// scripts, stylesheets, XHR/fetch, fonts): a CDN on a different host from
// the page is normal and must keep loading regardless of this setting.
const confineNavigationToHost = (process.env.PRODUCT_GALLERY_CONFINE_HOST || '').trim().toLowerCase();
const domWaitMs = Math.max(1000, Math.min(30000, Number.parseInt(
    process.env.PRODUCT_GALLERY_DOM_WAIT_MS || '12000',
    10,
)));
const probeTimeoutMs = Math.max(1000, Math.min(10000, Number.parseInt(
    process.env.PRODUCT_GALLERY_PROBE_TIMEOUT_MS || '5000',
    10,
)));
const minimumWidth = Math.max(100, Math.min(4000, Number.parseInt(
    process.env.PRODUCT_GALLERY_MINIMUM_WIDTH || '700',
    10,
)));
const minimumHeight = Math.max(0, Math.min(4000, Number.parseInt(
    process.env.PRODUCT_GALLERY_MINIMUM_HEIGHT ?? '0',
    10,
)));
// The rendition rules the server holds (seeds, rules learned for a site, per-host stops);
// without the file the seeds that ship with the code apply.
const renditionRulesFile = String(process.env.PRODUCT_GALLERY_RENDITION_RULES_FILE || '').trim();
if (renditionRulesFile && existsSync(renditionRulesFile)) {
    try {
        setRenditionRules(JSON.parse(await readFile(renditionRulesFile, 'utf8')));
    } catch {
        // The seeds stay; a rule file the server could not write is no reason to stop.
    }
}
// PHP kills this process at its own timeout, and on Windows that kill is a
const transferDirectory = String(process.env.PRODUCT_GALLERY_TRANSFER_DIR || '').trim();
// hard TerminateProcess with no chance to run a signal handler - so the only
// reliable way to keep already-gathered photos is to stop interacting and
// probing early enough to serialize the partial result before the kill lands.
const softDeadline = Date.now() + Math.max(10000, Number.parseInt(
    process.env.PRODUCT_GALLERY_DEADLINE_MS || '90000',
    10,
));
const outOfTime = () => Date.now() >= softDeadline;
// Measuring frames is the last thing before their transfer: it stops early
// enough for the frames already measured to leave the browser (live #255:
// 81 frames, 17.7 s of probing, and the deadline cut the round at image_probe).
const transferReserveMs = Math.max(4000, Math.min(15000, Number.parseInt(
    process.env.PRODUCT_GALLERY_TRANSFER_RESERVE_MS || '12000',
    10,
)));
const probingOutOfTime = () => Date.now() >= softDeadline - transferReserveMs;
const probeTimeoutLeft = (ceiling) => Math.max(500, Math.min(ceiling, softDeadline - transferReserveMs - Date.now()));
let recipe = {};

try {
    recipe = JSON.parse(process.env.PRODUCT_GALLERY_RECIPE || '{}');
} catch {
    recipe = {};
}

const recipeSelectors = (key) => Array.isArray(recipe[key])
    ? recipe[key].filter((selector) => typeof selector === 'string'
        && selector.length <= 300
        && !/(?:javascript:|https?:|file:|xpath|script\b|iframe\b)/i.test(selector))
    : [];
const recipeNumber = (key, fallback, max) => Number.isInteger(recipe[key])
    ? Math.max(0, Math.min(max, recipe[key]))
    : fallback;
const recipeAttributes = Array.isArray(recipe.attributes)
    ? recipe.attributes
        .filter((attribute) => typeof attribute === 'string'
            && /^(?:src|href|srcset|data-[a-z0-9_-]+)$/i.test(attribute))
        .slice(0, 12)
    : [];
const recipeExcludeSelectors = recipeSelectors('exclude_selectors');
const recipeActions = normalizeRecipeActions(recipe.actions);

if (!sourceUrl) {
    process.stderr.write('A product URL is required.\n');
    process.exit(2);
}

const publicHttpUrl = createPublicProductUrlCheck();

if (!await publicHttpUrl(sourceUrl)) {
    process.stderr.write('The product URL is not public.\n');
    process.exit(2);
}

let browser;

let launchedChannel = null;
// One browser for the whole bot, kept alive by browser-server.mjs. Launching a
// fresh one per page meant a shop saw four or five first-time visitors on the
// same URL within a couple of minutes during training - a bot's signature, and
// the reason challenges appeared. Connecting keeps one window open across every
// round instead. A shared browser must never be closed by whoever borrowed it.
let sharedBrowser = false;
// Whether this run got a real profile directory rather than a fresh browser
// handed some cookies. Reported in the result so a session that fell back to a
// throwaway context is visible rather than assumed.
let usingProfile = false;

// A profile is a real Chromium directory - around 30 MB with its cache - and a
// catalog that learns a hundred shops would quietly take three gigabytes. The
// least recently used ones go: a shop not visited in weeks has a stale cache
// anyway, and losing it costs one ordinary first visit.
const PROFILE_LIMIT = 40;

const pruneOldBrowserProfiles = async (root, keepDirectory) => {
    try {
        const entries = await readdir(root, { withFileTypes: true });
        const directories = entries.filter((entry) => entry.isDirectory());

        if (directories.length <= PROFILE_LIMIT) {
            return;
        }

        const dated = await Promise.all(directories.map(async (entry) => {
            const path = join(root, entry.name);

            return { path, at: (await stat(path).catch(() => null))?.mtimeMs || 0 };
        }));

        await Promise.all(dated
            .filter((entry) => entry.path !== keepDirectory)
            .sort((left, right) => left.at - right.at)
            .slice(0, Math.max(0, dated.length - PROFILE_LIMIT))
            .map((entry) => rm(entry.path, { recursive: true, force: true }).catch(() => {})));
    } catch {
        // Pruning is housekeeping: never let it stop an extraction.
    }
};

// A real browser window that never appears over the operator's work.
//
// Headless is detectable at the browser level whatever the headers claim, so
// the window has to exist - but it does not have to be on screen. Moved far
// off the desktop it renders exactly as a visible one does, which is the whole
// point, while nothing pops up in front of whatever you were doing.
//
// Chromium throttles windows it believes nobody is looking at - timers slow
// down, rendering pauses - and a throttled page loads its gallery slowly or
// not at all, so the three flags after the position are not optional.
// PRODUCT_IMAGE_BROWSER_OFFSCREEN=false brings it back on screen when you want
// to watch what it does.
// Chromium pauses rendering in a window it thinks nobody is looking at, and a
// throttled page loads its gallery slowly or not at all, so these three are not
// optional. None of them is visible from inside the page.
//
// The window position is a different matter and used to be here. A window at
// -2400,-2400 reports window.screenX === -2400, and no person's window is two
// thousand pixels to the left of their screen - it is a one-line check, and we
// were handing it over to hide a window the operator had already said they did
// not mind seeing. PRODUCT_IMAGE_BROWSER_OFFSCREEN=true brings it back for
// anyone who would rather be hidden from themselves than from the shop.
const offscreenArgs = [
    '--disable-backgrounding-occluded-windows',
    '--disable-renderer-backgrounding',
    '--disable-background-timer-throttling',
    ...(process.env.PRODUCT_IMAGE_BROWSER_OFFSCREEN === 'true' ? ['--window-position=-2400,-2400'] : []),
];
// Off by default, but no longer because it is broken.
//
// It was: on 2026-09-04 every extraction ran past the 120s process timeout
// against 34 seconds on a private browser. The cause is now known and fixed at
// the bottom of this file - the process finished its work and then never
// exited, because the websocket to the shared browser kept the event loop
// alive. Re-measured afterwards: 14.8s shared against 17.0s private on the
// same page, so it is faster, as it always should have been.
//
// It stays off because of a trade it cannot win. A shared browser can only
// hand out ordinary contexts, while launching privately allows a persistent
// per-host profile - a real cache, history and local state, which is what a
// shop looking at behaviour rather than at headers actually reads. The profile
// is the stronger defence against being blocked; the shared browser saves
// startup time, which is not the problem we have.
//
// PRODUCT_IMAGE_SHARED_BROWSER=true switches it on, and the server has to be
// running (node scripts/browser-server.mjs).
try {
    if (process.env.PRODUCT_IMAGE_SHARED_BROWSER !== 'true') {
        throw new Error('shared browser disabled');
    }

    const endpoint = JSON.parse(await readFile(browserServerEndpointFile(process.cwd()), 'utf8'));

    if (typeof endpoint.ws_endpoint === 'string' && endpoint.ws_endpoint !== '') {
        browser = await chromium.connect(endpoint.ws_endpoint, { timeout: 5000 });
        sharedBrowser = true;
    }
} catch {
    // Not running, or gone: fall through and launch a private one below, so
    // nothing here depends on the shared browser being up.
}

for (const channel of browser ? [] : [process.env.PRODUCT_IMAGE_BROWSER_CHANNEL || 'msedge', 'chrome', null]) {
    try {
        browser = await chromium.launch({
            // Visible by default. Headless is detectable at the browser level
            // whatever the headers claim - it has no window, no plugins, a
            // different WebGL path and a dozen other tells. The PHP runner
            // passes the AI settings' "Headless browser" switch here; a server
            // without a display draws the window on a virtual one
            // (deploy/systemd/ningredy-display.service).
            headless: process.env.PRODUCT_IMAGE_BROWSER_HEADLESS === 'true',
            // Some servers negotiate HTTP/2 and then break the stream, and
            // Chromium reports ERR_HTTP2_PROTOCOL_ERROR without ever showing a
            // page - a whole manufacturer lost three seconds into training,
            // with no page ever loaded (hp.com, 2026-09-05). The same site
            // serves fine over HTTP/1.1, which the browser falls back to when
            // it does not offer h2. The caller re-runs once with this set
            // rather than paying for the downgrade on every extraction.
            args: [
                '--disable-blink-features=AutomationControlled',
                ...offscreenArgs,
                ...(process.env.PRODUCT_IMAGE_DISABLE_HTTP2 === 'true' ? ['--disable-http2'] : []),
            ],
            ...(channel ? { channel } : {}),
        });
        launchedChannel = channel;
        break;
    } catch {
        // Try the next locally available Chromium channel.
    }
}

if (!browser) {
    process.stderr.write('No compatible Chromium browser is installed.\n');
    process.exit(3);
}

// A real Edge/Chrome install already sends a legitimate User-Agent, and its
// Client Hints (sec-ch-ua, navigator.userAgentData) report the true build. An
// override claiming a version that install does not have contradicts those
// hints, which is a stronger bot signal than the honest header would be - the
// previous default claimed Chrome/Edg 150 while no such build exists. Only the
// bundled Chromium needs a rewrite, because its own agent says HeadlessChrome.
const overrideUserAgent = process.env.PRODUCT_IMAGE_BROWSER_USER_AGENT
    || (launchedChannel === null
        ? 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/138.0.0.0 Safari/537.36'
        : null);
// Every extraction ran in a browser the world had never seen: no cookies, no
// history, arriving straight on a product page and leaving. Training repeats
// that four or five times on one page within a couple of minutes, so a shop saw
// five separate first-time visitors hammering the same URL - which is what a
// bot looks like, and why the challenges started. Keeping the session on disk
// per host makes the second visit a returning visitor instead of another
// stranger, exactly as an ordinary browser behaves. It stores nothing but what
// the site itself set - though that is the whole storageState, cookies and the
// origin's localStorage alike, which is deliberate: a consent choice a shop
// keeps in localStorage is exactly the one worth not asking about twice. One
// file per host, never shared between domains.
const sessionFile = (() => {
    try {
        const host = new URL(sourceUrl).hostname.replace(/[^a-z0-9.-]/gi, '');

        return host ? join(process.cwd(), 'storage', 'app', 'browser-sessions', `${host}.json`) : null;
    } catch {
        return null;
    }
})();
const savedSession = sessionFile && existsSync(sessionFile) ? sessionFile : undefined;
const contextOptions = {
    serviceWorkers: 'block',
    viewport: { width: 1440, height: 1100 },
    locale: 'en-US',
    // A locale without a matching timezone is its own small inconsistency.
    timezoneId: process.env.PRODUCT_IMAGE_BROWSER_TIMEZONE || 'America/New_York',
    ...(overrideUserAgent ? { userAgent: overrideUserAgent } : {}),
};

// A profile directory rather than a fresh browser handed some cookies.
//
// The session file made the second visit a returning visitor, but everything
// else about the browser was still newborn: no cache, no history, no local
// state, a fresh fingerprint each time. A profile is what an ordinary browser
// actually has, and it is what a shop looking at behaviour rather than at the
// address is reading.
//
// One profile per host, never shared between domains - the same isolation the
// session file had. Chromium locks a profile while it is open, so a second
// extraction on the same host at the same time cannot have it; that falls back
// to the ordinary context, which is exactly what ran before this existed.
const profileDirectory = (() => {
    try {
        const host = new URL(sourceUrl).hostname.replace(/[^a-z0-9.-]/gi, '');

        return host ? join(process.cwd(), 'storage', 'app', 'browser-profiles', host) : null;
    } catch {
        return null;
    }
})();
let context = null;
// Asked before the directory is created, because creating it is what makes the
// answer no. A host we have never opened is one we have to arrive at somehow.
const firstEverVisitToHost = profileDirectory ? !existsSync(profileDirectory) : true;

if (profileDirectory && !sharedBrowser && process.env.PRODUCT_IMAGE_BROWSER_PROFILE !== 'false') {
    try {
        await mkdir(profileDirectory, { recursive: true });
        await pruneOldBrowserProfiles(dirname(profileDirectory), profileDirectory);
        await clearStoredProductServiceWorkers(profileDirectory,
            join(await realpath(process.cwd()), 'storage', 'app', 'browser-profiles'));
        context = await chromium.launchPersistentContext(profileDirectory, {
            ...contextOptions,
            headless: process.env.PRODUCT_IMAGE_BROWSER_HEADLESS === 'true',
            args: [
                '--disable-blink-features=AutomationControlled',
                ...offscreenArgs,
                ...(process.env.PRODUCT_IMAGE_DISABLE_HTTP2 === 'true' ? ['--disable-http2'] : []),
            ],
            ...(launchedChannel ? { channel: launchedChannel } : {}),
        });
        await browser.close().catch(() => {});
        browser = context.browser() || browser;
        usingProfile = true;
    } catch {
        // Locked by another extraction, or unusable: the ordinary context below
        // is the behaviour that shipped before profiles existed.
        context = null;
    }
}

context ??= await browser.newContext({
    ...contextOptions,
    ...(savedSession ? { storageState: savedSession } : {}),
});
await installProductNetworkGuard(context, publicHttpUrl, confineNavigationToHost);
// There was an init script here that redefined navigator.webdriver to
// undefined. It made things worse. A real Chrome reports false, and
// --disable-blink-features=AutomationControlled above already produces exactly
// that - so the override replaced an ordinary value with one no browser has,
// and left an own-property descriptor on navigator where a native getter
// belongs. Both are cheaper to detect than the flag it was hiding.
const page = await context.newPage();
const activity = new PageActivity(page);
const networkImages = [];
const imageLoadEvidence = new Map();
const rememberImageRequest = (request, evidence) => {
    if (request.resourceType() !== 'image') return;
    // A CDN redirect reports its status on the final URL, while <img>.onerror
    // still belongs to the originally requested URL. Keep that relationship.
    for (let current = request; current; current = current.redirectedFrom()) {
        imageLoadEvidence.set(current.url(), evidence);
    }
};
const payloadImages = [];
const pendingPayloads = new Set();
const gathered = [];
const excludedGalleryContexts = [];
const collectionErrors = [];
const recipeSelectorErrors = new Map();
const recordRecipeSelectorErrors = (errors) => {
    for (const error of errors) {
        if (!recipeSelectorErrors.has(error.selector)) {
            collectionErrors.push(error.reason + ': ' + error.selector + ': ' + error.detail);
        }
        recipeSelectorErrors.set(error.selector, error);
    }
};
const priorityImages = [];
let learnedRecipe = {};
let scout = {};
let postInteractionScout = {};
let layerObservations = [];
const actionTrace = [];
let navigationStatus = null;
let screenshotPath = null;
let dismissedOverlays = { dismissed: [], still_blocking: [] };
let galleryReadiness = {};
let browserStage = 'page_created';
// Milliseconds spent in each stage so far: a round that ends at its deadline
// says where the time went (live #181: two ASUS rounds hit the deadline at
// "interaction" and "gallery_dom" with nothing but the stage name to go on).
const stageTimings = {};
let stageStartedAt = Date.now();
const stageTimingsSoFar = () => ({ ...stageTimings, [browserStage]: (stageTimings[browserStage] || 0) + (Date.now() - stageStartedAt) });
// Click targets that resolved in the DOM but stayed hidden, and the controls
// that name a gallery: computed the same way for the finished result and for
// the one the deadline cuts short (live #193: three rounds on ASUS ended at
// the deadline with the hidden zoom as the only evidence, and the trainer
// replayed the plan each time because a deadline reads as a chance failure).
const hiddenClickTargetsOf = (trace) => [...new Set(trace
    .filter((item) => item.clicked === false && /not visible/i.test(String(item.interaction_error || '')))
    .map((item) => item.selector).filter(Boolean))];
const galleryControlsOf = (observation) => [...new Map([...(Array.isArray(observation?.observed_controls) ? observation.observed_controls : []),
    ...(Array.isArray(observation?.action_candidates) ? observation.action_candidates : [])]
    .filter((control) => control?.selector && controlNamesGallery(`${control.text || ''} ${control.aria_label || ''}`))
    .map((control) => [control.selector, { selector: control.selector, text: control.text || control.aria_label || '' }])).values()].slice(0, 6);
const hiddenTargetFeedback = (hidden, controls, framesCollected, networkNote) => (hidden.length === 0 ? null
    : `Every click target of the plan resolved in the DOM but was hidden (${hidden.join(', ')}): the gallery is not open on this page as loaded, and repeating these clicks cannot open it. ${framesCollected} frame(s) were still collected from its DOM${networkNote}. The next plan needs the control that reveals the gallery before these clicks - or no clicks at all when the DOM already lists every frame.${controls.length ? ` Controls on this page that name photos or a gallery: ${controls.map((control) => `${control.selector} ("${control.text}")`).join(', ')}.` : ''}`);
const checkpoint = (stage = browserStage) => {
    if (stage !== browserStage) {
        stageTimings[browserStage] = (stageTimings[browserStage] || 0) + (Date.now() - stageStartedAt);
        stageStartedAt = Date.now();
    }
    browserStage = stage;
    saveGalleryCheckpoint(transferDirectory, {
        images: [], // Observations are not validated photographs.
        scout: { ...scout, network_image_samples: [...new Set([...networkImages, ...payloadImages])].slice(0, 30) },
        post_interaction_scout: postInteractionScout,
        action_trace: actionTrace,
        diagnostics: { partial: true, stopped_early: true, browser_stage: stage, stage_timings_ms: stageTimingsSoFar() },
    });
};
checkpoint();

// A gallery click can trigger a real page navigation instead of an in-page
// DOM update (a different product's page, a category listing, ...). Nothing
// downstream re-checks the URL, so without this guard the script would
// silently keep collecting - and shipping - photos of a different product.
let productPageUrl = sourceUrl;
let leftProductPage = false;
let productIdentity = null;
// Set when a navigation left us somewhere neither page could identify. The
// shape of a URL is enough to keep exploring - the agent chose this control and
// deserves to see where it leads - and is not enough to accept a photograph
// from. Reported so the decision is made downstream, where Vision is.
let identityUnconfirmed = false;

/**
 * What the page says it is about, in its own words.
 *
 * Read from the markup a shop publishes for search engines and price
 * comparison, which is the same everywhere and in no language: the canonical
 * link, og:url, and the Product entry of JSON-LD. A gallery tab and its product
 * page agree on all of these; two different laptops disagree on every one.
 */
const readProductIdentity = async () => await page.evaluate(readProductIdentityInPage);
/**
 * Whether the page we are on now is still the product we came for.
 *
 * This used to be a question about the shape of the URL, which cannot answer
 * it: /store/laptops/model-a and /store/laptops/model-b differ exactly as much
 * as /product/spec and /product/gallery do. It was propped up by a list of
 * English tab names, which refused a real gallery link on 2026-09-07 because
 * the shop spelled the tab "spec".
 *
 * So it is answered with evidence instead, strongest first, and the shape of
 * the URL is only the fallback for a page that publishes none.
 */
const onProductPage = async () => {
    let identity = null;

    try {
        identity = await readProductIdentity();
    } catch {
        identity = null;
    }

    const verdict = sameProductIdentity(productIdentity, identity);

    if (verdict !== null) {
        return verdict;
    }

    // No comparable evidence on either page. Falling through to the URL is how
    // exploration continues on a shop that publishes no metadata, but it is a
    // guess, and calling it confirmation is exactly the mistake the tab-name
    // list made. It is recorded as a guess instead.
    let allowedByShape = false;

    try {
        allowedByShape = isAllowedProductNavigation(productPageUrl, page.url());
    } catch {
        allowedByShape = false;
    }

    const changedName = productIdentity?.name && identity?.name && productIdentity.name !== identity.name;
    if (allowedByShape && (page.url() !== productPageUrl || changedName)) {
        identityUnconfirmed = true;
    }

    return allowedByShape;
};

// Any unhandled error anywhere below (a click triggering a navigation that
// tears down the execution context mid-evaluate, a selector timing out in an
// unexpected way, ...) used to crash the whole process, discarding every
// photo already gathered. The PHP side only needs valid JSON on stdout plus
// exit code 0 to accept a result - even a partial one - so emit whatever was
// collected so far instead of losing it to a raw stack trace.
let crashResultEmitted = false;
const emitCrashResult = (error, failureKind = 'browser_crash') => {
    if (crashResultEmitted) {
        return;
    }

    crashResultEmitted = true;

    const partialImages = [...new Set(
        [...gathered, ...priorityImages, ...networkImages, ...payloadImages]
            .map((url) => normalizeImageCandidate(url, sourceUrl))
            .filter(Boolean),
    )];

    process.stdout.write(JSON.stringify({
        images: partialImages,
        scout,
        post_interaction_scout: postInteractionScout,
        action_trace: actionTrace,
        product_page_url: productPageUrl,
        product_identity: productIdentity,
        learned_recipe: learnedRecipe,
        error: String(error?.stack || error).slice(0, 1000),
        failure_kind: failureKind,
        diagnostics: {
            partial: true,
            stopped_early: true,
            browser_stage: browserStage,
            stage_timings_ms: stageTimingsSoFar(),
            dom_candidates: gathered.length,
            network_candidates: networkImages.length,
            action_plan: recipeActionPlanStatus({ actions: recipeActions, actionTrace }),
            hidden_click_targets: hiddenClickTargetsOf(actionTrace),
            gallery_controls: galleryControlsOf(scout),
            collection_capability_feedback: actionTrace.some((item) => item.clicked === true) ? null
                : hiddenTargetFeedback(hiddenClickTargetsOf(actionTrace), galleryControlsOf(scout), partialImages.length, ''),
        },
    }));

    closeWithin(() => sharedBrowser ? context.close() : browser.close()).finally(() => process.exit(0));
};

process.on('uncaughtException', (error) => emitCrashResult(error));
process.on('unhandledRejection', (error) => emitCrashResult(error));
// The event loop stays responsive while a browser/CDP call is stuck. Flush
// observations before PHP's hard kill; the disk checkpoint covers a blocked
// Node event loop as well. This timer never turns an interruption into success.
setTimeout(() => emitCrashResult(new Error(`Browser deadline at ${browserStage}`), 'browser_timeout'),
    Math.max(1, softDeadline - Date.now())).unref();
const imageUrlsFromText = (text) => {
    const decoded = text
        .replaceAll('\\u002F', '/')
        .replaceAll('\\/', '/')
        .replaceAll('&amp;', '&');

    return decoded.match(/https?:\/\/[^\s"'<>]+?\.(?:jpe?g|png|webp)(?:\?[^\s"'<>]*)?/gi) || [];
};

page.on('requestfailed', (request) => rememberImageRequest(request, {
    ...(imageLoadEvidence.get(request.url()) || {}),
    network_error: request.failure()?.errorText || 'request_failed',
}));
page.on('response', (response) => {
    rememberImageRequest(response.request(), {
        http_status: response.status(),
        content_type: response.headers()['content-type'] || null,
        response_url: response.url(),
    });
    const pending = (async () => {
        const contentType = (await response.headerValue('content-type') || '').toLowerCase();

        if (contentType.startsWith('image/')) {
            networkImages.push(response.url());
            return;
        }

        if (contentType.includes('application/json')) {
            const body = await response.text().catch(() => '');

            if (body.length <= 2_000_000) {
                payloadImages.push(...imageUrlsFromText(body));
            }
        }
    })().finally(() => pendingPayloads.delete(pending));

    pendingPayloads.add(pending);
});

const genericGallerySelectors = [
    '[data-old-hires]',
    '[data-selenium*="thumbnail" i] img',
    '[data-selenium*="mainimage" i]',
    '[data-selenium*="main-image" i]',
    '[class*="thumbnail" i] img',
    '[class*="thumbnail" i] button',
    '[class*="gallery" i] img',
    '[class*="gallery" i] button',
    '[data-selenium*="media" i]',
    '[class*="slider" i] img',
    '[class*="carousel" i] img',
    '[class*="swiper" i] img',
    '[class*="product-image" i] img',
    '[class*="product-media" i] img',
    'img[itemprop="image"]',
];
const expandedGalleryContainers = [
    `[role='dialog']`,
    `[aria-modal='true']`,
    'dialog[open]',
    `[class*='lightbox' i]`,
    `[class*='fullscreen' i]`,
    `[class*='media-viewer' i]`,
    `[class*='image-viewer' i]`,
    `[class*='zoom' i]`,
];
const expandedGallerySelectors = expandedGalleryContainers.flatMap((container) => [
    `${container} img`,
    `${container} picture`,
    `${container} source`,
    `${container} [data-old-hires]`,
    `${container} [data-zoom-image]`,
    `${container} [data-large_image]`,
    `${container} [data-full]`,
    `${container} [data-full-src]`,
]);
const mainGalleryImageSelectors = [
    `[data-selenium*='mainimage' i]`,
    `[data-selenium*='main-image' i]`,
    `img[itemprop='image']`,
    `[class*='product-image' i] img`,
    `[class*='product-media' i] img`,
    `[class*='gallery' i] img`,
    `[class*='slider' i] img`,
    `[class*='carousel' i] img`,
    `[class*='swiper' i] img`,
];
const strictRecipe = Object.keys(recipe).length > 0 && !scoutOnly;
const readOnlyRecipe = strictRecipe && recipeActions.length === 0
    && recipe.max_thumbnail_clicks === 0 && recipe.max_next_clicks === 0
    && ['pre_click_selectors', 'open_selectors', 'thumbnail_selectors', 'next_selectors']
        .every((key) => recipeSelectors(key).length === 0);
const preClickSelectors = recipeActions.length > 0
    ? []
    : [...new Set(recipeSelectors('pre_click_selectors'))];
const gallerySelectors = [...new Set([
    ...recipeSelectors('collect_selectors'),
    ...(strictRecipe ? [] : [...expandedGallerySelectors, ...genericGallerySelectors]),
])];
const thumbnailSelectors = [...new Set([
    ...recipeSelectors('thumbnail_selectors'),
    ...(strictRecipe ? [] : genericGallerySelectors.slice(0, 10)),
])];
const openSelectors = [...new Set([
    ...recipeSelectors('open_selectors'),
    ...(strictRecipe ? [] : [
    'button[data-selenium*="media" i]',
    'button[class*="openmedia" i]',
    'button[class*="gallery" i]',
    'button[class*="thumbnail" i]',
        '[role="button"][class*="media" i]',
    ]),
])];
const nextSelectors = [...new Set([
    ...recipeSelectors('next_selectors'),
    ...(strictRecipe ? [] : [
        'button[aria-label*="next" i]',
        'button[data-selenium*="next" i]',
        'button[class*="next" i]',
    ]),
])];

const galleryStateSelectors = [...new Set([
    ...(strictRecipe ? [] : genericGallerySelectors),
    ...gallerySelectors,
    ...thumbnailSelectors,
    ...recipeActions.flatMap((action) => [action.selector, action.after_each_selector].filter(Boolean)),
    '[data-type=image][data-image-id]',
    'button[data-type=image]',
    '[class*=thumbnail i] li',
    '[class*=thumbs i] > li',
])];
// A gallery click on some sites triggers a real page navigation instead of an
// in-page DOM update. If that navigation lands while this evaluate is polling,
// Playwright throws "Execution context was destroyed" - an unhandled rejection
// from that would crash the whole Node process mid-run, discarding everything
// already gathered. Recoverable: wait for the new document to settle and
// re-read the (now different) gallery state instead of dying.
const isTornDownContextError = (error) => /execution context was destroyed|context or browser has been closed/i
    .test(String(error?.message ?? error ?? ''));
const mediaDocument = async () => {
    const document = await resolveGalleryDocument(page, recipe.frame_selectors || []);
    if (document !== page && embeddedProductConflicts(productIdentity, await document.evaluate(readProductIdentityInPage))) {
        throw new Error('frame_product_identifier_mismatch');
    }
    return document;
};
const readGalleryStateOnce = async () => evaluateWithRecipeSelectors(await mediaDocument().catch(() => page), galleryStateSelectors, ({
    selectors,
    excludedContextPatternSource,
    resolvedSelectors,
}) => {
    const excludedContextPattern = new RegExp(excludedContextPatternSource.replaceAll('\\\\', '\\'), 'i');
    const semanticContext = (element) => {
        const parts = [];
        let current = element;

        for (let depth = 0; current && depth < 8; depth++, current = current.parentElement) {
            for (const attribute of [
                'id', 'class', 'role', 'aria-label', 'title', 'data-testid',
                'data-component-type', 'data-feature-name', 'data-cel-widget',
            ]) {
                const value = current.getAttribute?.(attribute);
                if (value) parts.push(value);
            }

            if (current.matches?.('section,aside,[role="region"],[role="dialog"],dialog')) {
                const heading = current.querySelector?.('h1,h2,h3,h4,[role="heading"]');
                if (heading?.textContent) parts.push(heading.textContent.slice(0, 240));
            }
        }

        return parts.join(' ').replace(/([a-z])([A-Z])/g, '$1 $2');
    };
    const excludedContext = (element) => excludedContextPattern.test(semanticContext(element));
    const safeElements = (selector) => {
        try {
            const matches = Object.hasOwn(resolvedSelectors.elements, selector)
                ? resolvedSelectors.elements[selector] : [...document.querySelectorAll(selector)];
            return matches.filter((element) => !excludedContext(element));
        } catch {
            return [];
        }
    };
    const safeCount = (selector) => {
        try {
            return safeElements(selector).length;
        } catch {
            return 0;
        }
    };
    const selectorCounts = Object.fromEntries(selectors.map((selector) => [selector, safeCount(selector)]));
    const thumbnailStrategies = [
        '[data-type=image][data-image-id]',
        'button[data-type=image]',
        '[class*=thumbnail i] button',
        '[class*=thumbnail i] li',
        '[class*=thumbs i] > li',
        '[data-selenium*=thumbnail i]:not(img)',
    ];
    const imageThumbnailCount = (selector) => {
        try {
            const frames = new Set();
            for (const node of safeElements(selector)) {
                const marker = [
                    node.getAttribute('class'),
                    node.getAttribute('data-type'),
                    node.getAttribute('data-selenium'),
                    node.getAttribute('aria-label'),
                    node.getAttribute('title'),
                    node.textContent,
                ].filter(Boolean).join(' ');
                const video = node.matches?.('video,[data-type="video"],[class*="video" i],[class*="360" i]')
                    || node.querySelector?.('video,[data-type="video"],[class*="video" i],[class*="360" i]')
                    || /(?:^|\W)(?:video|360)(?:\W|$)/i.test(marker);

                if (video || !(
                    node.matches?.('img,picture,[data-type=image]')
                    || node.querySelector?.('img,picture,[data-type=image]')
                )) continue;
                // A rail can be rendered twice, and nested list items can
                // address the same thumbnail. Count photographs, not controls.
                const image = node.matches?.('img') ? node : node.querySelector?.('img');
                const source = image?.currentSrc || image?.getAttribute('src');
                let key = node;
                if (source) {
                    try {
                        const asset = new URL(source, document.baseURI);
                        for (const parameter of ['width', 'height', 'w', 'h']) asset.searchParams.delete(parameter);
                        asset.hash = '';
                        key = asset.href;
                    } catch { key = source; }
                }
                frames.add(key);
            }
            return frames.size;
        } catch {
            return 0;
        }
    };
    const thumbnailCount = Math.max(0, ...thumbnailStrategies.map(imageThumbnailCount));
    const dataImageValues = new Set(safeElements([
        '[class*="gallery" i] [data-image]',
        '[class*="swiper" i] .swiper-slide[data-image]',
        '[class*="product-media" i] [data-image]',
    ].join(','))
        .map((node) => node.getAttribute('data-image'))
        .filter(Boolean));
    const dataImageCount = dataImageValues.size;
    const declaredImageCount = Math.max(0, ...safeElements('[data-image-count]')
        .filter((node) => {
            const context = semanticContext(node);
            return /gallery|swiper|product[\s_-]*(?:image|media)/i.test(context);
        })
        .map((node) => {
            const value = Number.parseInt(node.getAttribute('data-image-count') || '', 10);

            return Number.isInteger(value) && value >= 2 && value <= 20 ? value : 0;
        }));
    let explicitCount = 0;
    const imageOrdinals = new Set();
    const nonImageOrdinals = new Set();
    const evidence = [];
    const evidenceNodes = new Set();

    for (const selector of selectors) {
        try {
            for (const element of safeElements(selector)) {
                evidenceNodes.add(element);

                for (const child of element.querySelectorAll('[alt],[aria-label],[title]')) {
                    evidenceNodes.add(child);
                }
            }
        } catch {
            // Invalid selectors are already excluded from the learned recipe.
        }
    }

    const nodes = [...evidenceNodes].slice(0, 1000);

    for (const node of nodes) {
        const text = [
            node.getAttribute('alt'),
            node.getAttribute('aria-label'),
            node.getAttribute('title'),
            node.textContent,
        ].filter(Boolean).join(' ').slice(0, 500);

        // Product labels also contain slash-separated specifications, such as
        // "2880x1620 / 16GB". Units are not counters; include digits in the
        // boundary check so the regexp cannot backtrack from "16GB" to "1".
        for (const match of text.matchAll(/(\d+)\s*(?:of|\/)\s*(\d+)(?![\p{L}\p{N}])/giu)) {
            const ordinal = Number.parseInt(match[1], 10);
            const count = Number.parseInt(match[2], 10);
            if (ordinal < 1 || ordinal > count) continue;

            const mediaMarker = [
                node.getAttribute('class'),
                node.getAttribute('data-type'),
                node.getAttribute('data-selenium'),
                text,
            ].filter(Boolean).join(' ');
            const containsImage = node.matches?.('img,picture')
                || node.querySelector?.('img,picture');
            const containsNonImageMedia = node.matches?.('video,[data-type="video"],[class*="video" i],[class*="360" i]')
                || node.querySelector?.('video,[data-type="video"],[class*="video" i],[class*="360" i]')
                || /(?:^|\W)(?:video|360(?:°|\s*degree)?)(?:\W|$)/i.test(mediaMarker);

            if (ordinal > 0 && ordinal <= count) {
                if (containsNonImageMedia && !containsImage) {
                    nonImageOrdinals.add(ordinal);
                } else if (containsImage) {
                    imageOrdinals.add(ordinal);
                }
            }

            if (count > explicitCount && count <= 100) {
                explicitCount = count;
                evidence.splice(0, evidence.length, match[0]);
            }
        }
    }

    for (const ordinal of nonImageOrdinals) {
        imageOrdinals.delete(ordinal);
    }

    const selectorMax = Math.max(0, ...Object.values(selectorCounts));
    const explicitImageCount = imageOrdinals.size > 0
        ? imageOrdinals.size
        : Math.max(0, explicitCount - nonImageOrdinals.size);
    const observedCount = Math.min(20, Math.max(
        explicitImageCount, thumbnailCount, dataImageCount, declaredImageCount,
    ));
    // What this page shows, and nothing a recipe remembers about another
    // product. A stored count raised the bar on a page with fewer photographs
    // and capped collection on a page with more.
    const targetCount = Math.min(20, observedCount);
    const signature = JSON.stringify({
        selectorCounts,
        thumbnailCount,
        dataImageCount,
        declaredImageCount,
        explicitCount,
        explicitImageCount,
    });

    return {
        selector_counts: selectorCounts,
        selector_max_count: selectorMax,
        thumbnail_count: thumbnailCount,
        data_image_count: dataImageCount,
        declared_image_count: declaredImageCount,
        explicit_image_count: explicitImageCount,
        observed_count: observedCount,
        target_count: targetCount,
        evidence,
        signature,
    };
}, {
    selectors: galleryStateSelectors,
    excludedContextPatternSource: EXCLUDED_GALLERY_CONTEXT_PATTERN_SOURCE,
}, recordRecipeSelectorErrors);
const readGalleryState = async () => {
    for (let attempt = 0; ; attempt++) {
        try {
            return await readGalleryStateOnce();
        } catch (error) {
            if (attempt >= 2 || !isTornDownContextError(error)) {
                throw error;
            }

            await page.waitForLoadState('domcontentloaded', { timeout: 5000 }).catch(() => {});
            await page.waitForTimeout(200);
        }
    }
};
const waitForStableGallery = async () => {
    const startedAt = Date.now();
    const deadline = startedAt + domWaitMs;
    let previousSignature = null;
    let stableSamples = 0;
    let stableSince = startedAt;
    let endedBy = 'deadline';
    let state = await readGalleryState();
    let lazyScrollTriggered = false;

    while (Date.now() < deadline) {
        if (state.signature === previousSignature) {
            stableSamples++;
        } else {
            previousSignature = state.signature;
            stableSamples = 0;
            stableSince = Date.now();
        }

        const enoughItems = state.observed_count >= Math.max(2, state.target_count);

        if (enoughItems && stableSamples >= 3) {
            endedBy = 'enough';
            break;
        }

        if (pageHasSaidItsWord({
            waitedMs: Date.now() - startedAt,
            unchangedMs: Date.now() - stableSince,
            quietMs: activity.quietForMs(),
            somethingFound: state.selector_max_count > 0 || state.observed_count > 0,
        })) {
            endedBy = 'quiet';
            break;
        }

        if (!lazyScrollTriggered && Date.now() - startedAt >= 1500 && state.observed_count < 2) {
            lazyScrollTriggered = true;
            await page.evaluate(() => window.scrollTo(0, Math.min(document.body.scrollHeight / 3, 900))).catch(() => {});
        }

        await page.waitForTimeout(250);
        state = await readGalleryState();
    }

    return {
        ...state,
        waited_ms: Date.now() - startedAt,
        stable_samples: stableSamples,
        timed_out: endedBy === 'deadline',
        ended_by: endedBy,
    };
};

const collectDomImages = async () => evaluateWithRecipeSelectors(await mediaDocument(),
    [...new Set([...gallerySelectors, ...thumbnailSelectors, ...recipeExcludeSelectors])], ({
    selectors,
    extraAttributes,
    includePageFallbacks,
    excludedContextPatternSource,
    excludeSelectors,
    resolvedSelectors,
}) => {
    const excludedContextPattern = new RegExp(excludedContextPatternSource.replaceAll('\\\\', '\\'), 'i');
    // Explicit exclusions apply to the selected node AND its descendants.
    // An empty result asks the agent to repair the plan, not undo exclusions.
    if (resolvedSelectors.errors.some((error) => excludeSelectors.includes(error.selector))) {
        return { urls: [], excluded_contexts: [] };
    }
    const excludedRoots = excludeSelectors.flatMap((selector) => resolvedSelectors.elements[selector] || []);
    const matchesRecipeExclusion = (element) => {
        return Boolean(element && excludedRoots.some((root) => root === element || root.contains(element)));
    };
    const semanticContext = (element) => {
        const parts = [];
        let current = element;

        for (let depth = 0; current && depth < 8; depth++, current = current.parentElement) {
            for (const attribute of [
                'id', 'class', 'role', 'aria-label', 'title', 'data-testid',
                'data-component-type', 'data-feature-name', 'data-cel-widget',
            ]) {
                const value = current.getAttribute?.(attribute);
                if (value) parts.push(value);
            }

            if (current.matches?.('section,aside,[role="region"],[role="dialog"],dialog')) {
                const heading = current.querySelector?.('h1,h2,h3,h4,[role="heading"]');
                if (heading?.textContent) parts.push(heading.textContent.slice(0, 240));
            }
        }

        return parts.join(' ').replace(/([a-z])([A-Z])/g, '$1 $2');
    };
    const excludedContext = (element) => excludedContextPattern.test(semanticContext(element));
    const urls = [];
    const excludedContexts = [];
    const add = (value) => {
        if (typeof value === 'string' && value.trim() !== '') {
            // data-full/srcset/href can be relative to an embedded document
            // (or its <base>), not to the outer product page.
            try { urls.push(new URL(value.trim(), document.baseURI).href); } catch {}
        }
    };
    let excludedByRecipe = 0;
    const addSrcset = (value) => {
        if (typeof value !== 'string') {
            return;
        }

        for (const item of value.split(',')) {
            add(item.trim().split(/\s+/)[0]);
        }
    };
    const isNonPhotoMedia = (element) => {
        if (!element) {
            return false;
        }

        const marker = [
            element.getAttribute?.('class'),
            element.getAttribute?.('data-type'),
            element.getAttribute?.('data-media-type'),
            element.getAttribute?.('aria-label'),
            element.getAttribute?.('title'),
        ].filter(Boolean).join(' ');
        const mediaItem = element.closest?.('video,[data-type],[data-media-type],li,figure,[role="option"]');
        const mediaItemMarker = mediaItem ? [
            mediaItem.getAttribute?.('class'),
            mediaItem.getAttribute?.('data-type'),
            mediaItem.getAttribute?.('data-media-type'),
            mediaItem.getAttribute?.('aria-label'),
            mediaItem.getAttribute?.('title'),
        ].filter(Boolean).join(' ') : '';


        return element.matches?.('video,[data-type="video"],[data-media-type="video"]')
            || mediaItem?.matches?.('video,[data-type="video"],[data-media-type="video"],[class*="video" i],[class*="360" i]')
            || /(?:^|\W)(?:video|360)(?:\W|$)/i.test(`${marker} ${mediaItemMarker}`);
    };
    const addNode = (element, applyRecipeExclusions = true) => {
        if (!element) {
            return;
        }
        if (applyRecipeExclusions && matchesRecipeExclusion(element)) {
            excludedByRecipe += 1;
            return;
        }

        for (const attribute of [...new Set([
            ...extraAttributes,
            'data-old-hires',
            'data-zoom-image',
            'data-large_image',
            'data-full',
            'data-full-src',
            'data-hires',
            'data-original',
            'data-lazy-src',
            'data-src',
            'src',
            'href',
        ])]) {
            // A srcset is a comma-separated list, not one URL. It is parsed
            // immediately below; treating the complete value as a scalar URL
            // produced malformed source URLs containing every rendition.
            if (['srcset', 'data-srcset'].includes(attribute.toLowerCase())) {
                continue;
            }

            add(element.getAttribute?.(attribute));
        }

        add(element.currentSrc);
        addSrcset(element.getAttribute?.('srcset'));
        addSrcset(element.getAttribute?.('data-srcset'));

        const background = getComputedStyle(element).backgroundImage;

        for (const match of background.matchAll(/url\((['"]?)(.*?)\1\)/g)) {
            add(match[2]);
        }

        // Same reasoning as srcset/data-src above, applied to an inline
        // onclick image-swap handler (real case: onclick="window.change
        // MainImage('.../02.png', this)") - domain-agnostic: any quoted,
        // image-extension-ending string inside onclick is a candidate,
        // regardless of the handler function's name.
        const onclick = element.getAttribute?.('onclick');

        if (typeof onclick === 'string') {
            for (const match of onclick.matchAll(/['"]([^'"\s]+\.(?:jpe?g|png|webp|gif|avif)(?:\?[^'"\s]*)?)['"]/gi)) {
                add(match[1]);
            }
        }

        add(element.closest?.('a[href]')?.href);
    };
    const addElement = (element, applyRecipeExclusions = true) => {
        if (applyRecipeExclusions && matchesRecipeExclusion(element)) {
            excludedByRecipe += 1;
            return;
        }

        if (excludedContext(element)) {
            excludedContexts.push(semanticContext(element).slice(0, 700));
            return;
        }

        if (isNonPhotoMedia(element)) {
            return;
        }

        addNode(element, applyRecipeExclusions);
        addNode(element?.parentElement, applyRecipeExclusions);

        for (const child of element?.querySelectorAll?.([
            'img',
            'source',
            '[data-old-hires]',
            '[data-zoom-image]',
            '[data-large_image]',
            '[data-full]',
            '[data-full-src]',
            '[data-hires]',
        ].join(',')) || []) {
            if (isNonPhotoMedia(child)) {
                continue;
            }
            if (applyRecipeExclusions && matchesRecipeExclusion(child)) {
                excludedByRecipe += 1;
                continue;
            }

            addNode(child, applyRecipeExclusions);
            addNode(child.parentElement, applyRecipeExclusions);
        }
    };

    for (const selector of selectors) {
        try {
            for (const element of resolvedSelectors.elements[selector] || []) {
                addElement(element);
            }
        } catch {
            // Detached nodes can disappear between resolution and collection.
            // Invalid syntax was already diagnosed by the shared resolver.
        }
    }

    if (includePageFallbacks) {
    for (const element of document.querySelectorAll(
        'meta[property="og:image"], meta[property="og:image:url"], meta[property="og:image:secure_url"], '
        + 'meta[name="twitter:image"], meta[itemprop="image"], link[rel="image_src"]',
    )) {
        add(element.getAttribute('content') || element.getAttribute('href'));
    }

    for (const script of document.querySelectorAll('script[type="application/json"], script[type="application/ld+json"]')) {
        const text = (script.textContent || '')
            .replaceAll('\\u002F', '/')
            .replaceAll('\\/', '/')
            .replaceAll('&amp;', '&');

        if (text.length > 2_000_000) {
            continue;
        }

        for (const match of text.matchAll(/https?:\/\/[^\s"'<>]+?\.(?:jpe?g|png|webp)(?:\?[^\s"'<>]*)?/gi)) {
            add(match[0]);
        }
    }

    }

    return {
        urls,
        excluded_contexts: excludedContexts,
        excluded_by_recipe: excludedByRecipe,
    };
}, {
    selectors: [...new Set([...gallerySelectors, ...thumbnailSelectors])],
    extraAttributes: recipeAttributes,
    includePageFallbacks: !strictRecipe,
    excludedContextPatternSource: EXCLUDED_GALLERY_CONTEXT_PATTERN_SOURCE,
    excludeSelectors: recipeExcludeSelectors,
}, recordRecipeSelectorErrors);

// The only ceiling on collection is the caller's limit. It used to be the
// smaller of that and the recipe's remembered count, which quietly stopped a
// twelve-photograph gallery at whatever the training product had.
const collectionTarget = strictRecipe ? Number.POSITIVE_INFINITY : galleryCollectionTarget(limit, 0);
const enoughCollected = () => new Set(
    gathered
        .map((url) => normalizeImageCandidate(url, sourceUrl))
        .filter(Boolean)
        .map(imageAssetKey),
).size >= collectionTarget;
const collect = async () => {
    checkpoint('collection');
    const collection = await collectDomImages().catch((error) => {
        collectionErrors.push(String(error?.message || error || 'unknown collection error').slice(0, 1000));
        return { urls: [], excluded_contexts: [] };
    });
    gathered.push(...(collection.urls || []));
    excludedGalleryContexts.push(...(collection.excluded_contexts || []));
    if (!collection.urls?.length && collection.excluded_by_recipe > 0) {
        collectionErrors.push('Recipe exclusions removed all matched photo candidates; exclusions were preserved.');
    }
    if (!strictRecipe) {
    priorityImages.push(...await page.locator('[data-old-hires]').evaluateAll(
        (elements) => elements
            .filter((element) => !element.closest('video,[data-type="video"],[data-media-type="video"],[class*="video" i],[class*="360" i]'))
            .map((element) => element.getAttribute('data-old-hires'))
            .filter(Boolean),
    ).catch(() => []));
    }
    checkpoint('interaction');
};
const collectionSignature = async () => evaluateWithRecipeSelectors(await mediaDocument().catch(() => page), gallerySelectors, ({ selectors, attributes, resolvedSelectors }) => {
    const values = [];

    for (const selector of selectors) {
        try {
            for (const element of resolvedSelectors.elements[selector] || []) {
                values.push([
                    selector,
                    element.getAttribute('class') || '',
                    ...attributes.map((attribute) => element.getAttribute(attribute) || ''),
                    element.currentSrc || '',
                ].join('|'));
            }
        } catch {
            // Detached nodes do not prove progress. Syntax errors are recorded
            // by the shared resolver before this DOM evaluation.
        }
    }

    return values.join('\n');
}, {
    selectors: gallerySelectors,
    attributes: [...new Set([...recipeAttributes, 'src', 'href', 'srcset'])],
}, recordRecipeSelectorErrors).catch(() => '');
const readTraversalMedia = () => mediaDocument().then((document) => readTraversalMediaInDocument(document, {
    selectors: recipe.active_image_selector ? [recipe.active_image_selector] : gallerySelectors,
    positionSelector: recipe.position_selector || '',
}, recordRecipeSelectorErrors)).catch((error) => ({ images: [], busy: false, error: String(error.message) }));
const settleTraversalMedia = () => waitForTraversalMedia(readTraversalMedia, {
    deadline: Math.min(softDeadline, Date.now() + probeTimeoutMs),
});
const clickAndWaitForGalleryChange = async (locator, meta = {}) => {
    const startedAt = Date.now();
    const targetHandle = await locator.elementHandle().catch(() => null);
    const targetFrame = await targetHandle?.ownerFrame();
    await targetHandle?.dispose();
    const beforeState = await readGalleryState();
    const beforeSignature = await collectionSignature();
    const beforeNetworkCount = networkImages.length;
    // after_each is a click even when its parent operation only scrolls/observes.
    const observationOnly = !meta.after_each && ['hover', 'scroll_into_view', 'scroll_each'].includes(meta.action);
    const href = observationOnly ? null : await locator.getAttribute('href').catch(() => null);
    let navigatedByHref = false;

    if (href && !isAllowedProductNavigation(productPageUrl, href)) {
        actionTrace.push({
            ...meta,
            clicked: false,
            changed: false,
            navigation_blocked: true,
            navigation_target: href,
            // Said out loud, because the agent could not tell this apart from
            // the shop refusing. On 2026-09-07 it asked to open the gallery tab
            // of the product it was already on, was refused here, read that as
            // a bad link, and spent three rounds looking for another one.
            navigation_blocked_by: 'this extractor, not the site',
            navigation_blocked_reason: 'The link leaves this product: its path is not '
                + 'the product page you are on plus a gallery section. Pick a control that stays on '
                + 'this product, or if you believe this link is the same product\'s gallery, say so in '
                + 'reason - the rule, not the link, would then be what is wrong.',
            navigation_source_path: (() => {
                try {
                    return new URL(productPageUrl).pathname;
                } catch {
                    return productPageUrl;
                }
            })(),
            before_images: beforeState.observed_count || 0,
            after_images: beforeState.observed_count || 0,
            network_delta: 0,
            duration_ms: Date.now() - startedAt,
        });

        return false;
    }
    const navigateAllowedHref = async () => {
        if (!href) {
            return false;
        }

        let targetUrl;

        try {
            targetUrl = new URL(href, page.url()).href;
        } catch {
            return false;
        }

        if (!isAllowedProductNavigation(productPageUrl, targetUrl) || targetUrl === page.url()) {
            return false;
        }

        const previousUrl = page.url();
        const navigation = await page.goto(targetUrl, {
            waitUntil: 'domcontentloaded',
            timeout: 10_000,
        }).catch(() => null);

        await page.waitForLoadState('load', { timeout: 5_000 }).catch(() => {});
        navigatedByHref = Boolean(navigation)
            && page.url() !== previousUrl
            && isAllowedProductNavigation(productPageUrl, page.url());

        return navigatedByHref;
    };
    let interactionError = null;
    const clicked = observationOnly
        ? await (meta.action === 'hover' ? locator.hover({ timeout: 2000 })
            : locator.scrollIntoViewIfNeeded({ timeout: 2000 })).then(() => true).catch(() => false)
        : await locator.click({ timeout: 2000 })
        .then(() => true)
        .catch(error => { interactionError = String(error.message).slice(0, 4000); return false; });

    if (!clicked && !await navigateAllowedHref()) {
        actionTrace.push({
            ...meta,
            clicked: false,
            changed: false,
            interaction_error: interactionError,
            before_images: beforeState.observed_count || 0,
            after_images: beforeState.observed_count || 0,
            network_delta: 0,
            duration_ms: Date.now() - startedAt,
        });
        return false;
    }

    // Navigation can also land a beat after the click resolves (still inside
    // the poll below) rather than immediately - readGalleryState/
    // collectionSignature would then read the new page's DOM without
    // throwing, misreported as "the gallery changed". Checked both here and
    // on every poll iteration below for that reason.
    const bailIfNavigatedAway = async () => {
        const frameIdentity = targetFrame && targetFrame !== page.mainFrame()
            ? await targetFrame.evaluate(readProductIdentityInPage).catch(() => null) : null;
        const conflictingFrame = frameIdentity !== null && embeddedProductConflicts(productIdentity, frameIdentity);
        if (await onProductPage() && !conflictingFrame) {
            return false;
        }

        leftProductPage = true;
        const landedOn = conflictingFrame ? targetFrame.url() : page.url();
        const landedIdentity = conflictingFrame ? frameIdentity : await readProductIdentity().catch(() => null);
        // Returning a document does not restore viewer/zoom/scroll state.
        const restored = conflictingFrame ? false : await page.goBack({ waitUntil: 'domcontentloaded', timeout: 5000 })
            .then(() => true).catch(() => false);
        actionTrace.push({
            ...meta,
            clicked: true,
            changed: false,
            navigated_away: true,
            // Said in full, because "navigated away" alone reads as a bad
            // selector when it may be a perfectly good link to another product.
            navigated_away_to: landedOn,
            recovery: { document_returned: restored, gallery_state_restored: false,
                next_step: 'Replay the complete opening path from the original URL; do not resume mid-slider.' },
            navigated_away_reason: 'The page this opened is a different product from the one being '
                + 'trained, so nothing was collected from it and we came back. Compare the identities '
                + 'below: they are what the two pages published about themselves.',
            expected_product_identity: productIdentity,
            landed_product_identity: landedIdentity,
            before_images: beforeState.observed_count || 0,
            after_images: beforeState.observed_count || 0,
            network_delta: 0,
            duration_ms: Date.now() - startedAt,
        });

        return true;
    };

    if (await bailIfNavigatedAway()) {
        return false;
    }

    const actionWaitMs = Number.isInteger(meta.wait_after_ms)
        ? Math.max(50, Math.min(1500, meta.wait_after_ms))
        : recipeNumber('wait_after_click_ms', 250, 3000);
    const deadline = Date.now() + Math.max(
        500,
        Math.min(6000, actionWaitMs * 4),
    );

    while (Date.now() < deadline) {
        if (await bailIfNavigatedAway()) {
            return false;
        }

        if (networkImages.length > beforeNetworkCount || await collectionSignature() !== beforeSignature) {
            const afterState = await readGalleryState();
            actionTrace.push({
                ...meta,
                clicked: true,
                changed: true,
                navigated_by_href: navigatedByHref,
                before_images: beforeState.observed_count || 0,
                after_images: afterState.observed_count || 0,
                network_delta: Math.max(0, networkImages.length - beforeNetworkCount),
                duration_ms: Date.now() - startedAt,
            });
            return true;
        }

        await page.waitForTimeout(100);
    }

    if (await navigateAllowedHref()) {
        const afterState = await readGalleryState();
        actionTrace.push({
            ...meta,
            clicked,
            changed: true,
            navigated_by_href: true,
            navigation_target: page.url(),
            before_images: beforeState.observed_count || 0,
            after_images: afterState.observed_count || 0,
            network_delta: Math.max(0, networkImages.length - beforeNetworkCount),
            duration_ms: Date.now() - startedAt,
        });

        return true;
    }

    const afterState = await readGalleryState();
    actionTrace.push({
        ...meta,
        clicked: true,
        changed: false,
        before_images: beforeState.observed_count || 0,
        after_images: afterState.observed_count || 0,
        network_delta: Math.max(0, networkImages.length - beforeNetworkCount),
        duration_ms: Date.now() - startedAt,
    });

    return true;
};

let expandedGalleryAttempted = false;
const expandedGalleryVisible = async () => page.locator(expandedGalleryContainers.join(',')).evaluateAll((elements) => {
    const viewportArea = Math.max(1, innerWidth * innerHeight);

    return elements.some((element) => {
        const rect = element.getBoundingClientRect();
        const style = getComputedStyle(element);
        const visible = rect.width > 2
            && rect.height > 2
            && style.display !== 'none'
            && style.visibility !== 'hidden'
            && Number.parseFloat(style.opacity || '1') > 0;
        const modalSignal = element.matches(`[role='dialog'],[aria-modal='true'],dialog[open]`)
            || ['fixed', 'sticky'].includes(style.position)
            || (rect.width * rect.height) / viewportArea >= 0.35;

        return visible && modalSignal && Boolean(element.querySelector('img,picture,source'));
    });
}).catch(() => false);
const actionOpensExpandedGallery = (action) => openSelectors.includes(action.selector)
    || recipeActionOpensGallery(action);
const actionTraversesGallery = recipeActionTraversesGallery;
const attemptExpandedGallery = async (skipExplicitSelectors = false) => {
    if (expandedGalleryAttempted || leftProductPage || outOfTime()) {
        return expandedGalleryVisible();
    }

    expandedGalleryAttempted = true;

    if (recipe.gallery_present !== true) {
        return false;
    }

    if (await expandedGalleryVisible()) {
        await collect();
        return true;
    }

    if (!skipExplicitSelectors) {
        for (const selector of openSelectors) {
            const controls = page.locator(selector);
            const count = Math.min(await controls.count().catch(() => 0), 5);

            for (let index = 0; index < count && !leftProductPage && !outOfTime(); index++) {
                const control = controls.nth(index);

                if (!await control.isVisible().catch(() => false)) {
                    continue;
                }

                await control.scrollIntoViewIfNeeded({ timeout: 700 }).catch(() => {});
                const clicked = await clickAndWaitForGalleryChange(control, {
                    phase: 'open_expanded_gallery',
                    selector,
                    index,
                });
                await collect();
                const trace = actionTrace.at(-1) || {};

                if (clicked && (trace.changed === true || await expandedGalleryVisible())) {
                    return true;
                }
            }
        }
    }

    const scoutMediaControls = (Array.isArray(scout.action_candidates) ? scout.action_candidates : [])
        .filter((candidate) => candidate
            && candidate.contains_image === true
            && candidate.in_viewport === true
            && typeof candidate.selector === 'string'
            && candidate.selector !== ''
            && !candidate.href
            && Number(candidate.rect?.width || 0) >= 160
            && Number(candidate.rect?.height || 0) >= 160
            && !/(?:buy|cart|checkout|account|sign.?in|wishlist|share|review|recommend|related)/i.test(
                `${candidate.text || ''} ${candidate.aria_label || ''} ${candidate.title || ''}`,
            ))
        .sort((left, right) => (
            Number(right.rect?.width || 0) * Number(right.rect?.height || 0)
        ) - (
            Number(left.rect?.width || 0) * Number(left.rect?.height || 0)
        ));

    for (const candidate of scoutMediaControls.slice(0, 3)) {
        const controls = page.locator(candidate.selector);
        const count = await controls.count().catch(() => 0);

        if (count < 1) {
            continue;
        }

        const index = Math.min(Math.max(0, Number(candidate.selector_index || 0)), count - 1);
        const control = controls.nth(index);

        if (!await control.isVisible().catch(() => false)) {
            continue;
        }

        await control.scrollIntoViewIfNeeded({ timeout: 700 }).catch(() => {});
        const clicked = await clickAndWaitForGalleryChange(control, {
            phase: 'open_scout_media_control',
            selector: candidate.selector,
            index,
        });
        await collect();
        const trace = actionTrace.at(-1) || {};

        if (clicked && (trace.changed === true || await expandedGalleryVisible())) {
            return true;
        }
    }

    const mainImages = page.locator(mainGalleryImageSelectors.join(','));
    const bestIndex = await mainImages.evaluateAll((elements) => {
        let selected = -1;
        let selectedScore = 0;

        elements.forEach((element, index) => {
            const rect = element.getBoundingClientRect();
            const style = getComputedStyle(element);
            const excluded = element.closest([
                `[class*='thumbnail' i]`, `[class*='thumbs' i]`, `[role='option']`,
                `[aria-label*='thumbnail' i]`, `[class*='recommend' i]`, `[class*='related' i]`,
                `[class*='review' i]`, `[class*='video' i]`, `[class*='360' i]`,
            ].join(','));
            const visible = rect.width >= 160
                && rect.height >= 160
                && style.display !== 'none'
                && style.visibility !== 'hidden'
                && Number.parseFloat(style.opacity || '1') > 0;
            const naturalArea = Math.max(0, element.naturalWidth || 0) * Math.max(0, element.naturalHeight || 0);
            const score = rect.width * rect.height + Math.min(naturalArea, 4_000_000) / 10;

            if (!excluded && visible && score > selectedScore) {
                selected = index;
                selectedScore = score;
            }
        });

        return selected;
    }).catch(() => -1);

    if (bestIndex < 0) {
        actionTrace.push({
            phase: 'open_main_image_fallback',
            clicked: false,
            changed: false,
            selector_missing: true,
        });
        return false;
    }

    const mainImage = mainImages.nth(bestIndex);
    await mainImage.scrollIntoViewIfNeeded({ timeout: 700 }).catch(() => {});
    const clicked = await clickAndWaitForGalleryChange(mainImage, {
        phase: 'open_main_image_fallback',
        selector: mainGalleryImageSelectors.join(','),
        index: bestIndex,
    });
    await collect();
    const trace = actionTrace.at(-1) || {};

    return clicked && (trace.changed === true || await expandedGalleryVisible());
};

const captureInteractionScout = async (afterInteraction = false) => {
    const args = { excludedContextPatternSource: EXCLUDED_GALLERY_CONTEXT_PATTERN_SOURCE };
    const wide = await page.evaluate(captureGalleryScoutInPage, {
        ...args, rememberState: !afterInteraction || !observationFocusSelector,
    });
    // A modal in the parent DOM and a document inside an iframe are different
    // contexts. Expose observed frame paths, never make the agent guess them.
    wide.frame_observations = [];
    const visitFrames = async (parent, path = []) => {
        for (const frame of parent.childFrames()) {
            if (outOfTime()) return;
            try {
                const handle = await frame.frameElement();
                const selector = await handle.evaluate((node) => node.id ? '#' + CSS.escape(node.id)
                    : 'iframe,frame >> nth=' + [...document.querySelectorAll('iframe,frame')].indexOf(node));
                await handle.dispose();
                const framePath = [...path, selector];
                const snapshot = await frame.evaluate(captureGalleryScoutInPage, args);
                wide.frame_observations.push({ frame_selectors: framePath, ...snapshot });
                await visitFrames(frame, framePath);
            } catch (error) {
                wide.frame_observations.push({ frame_selectors: path, error: String(error.message).slice(0, 200) });
            }
        }
    };
    await visitFrames(page.mainFrame());
    if (!afterInteraction || !observationFocusSelector) return wide;
    const focused = await page.evaluate(captureGalleryScoutInPage, {
        ...args, focusSelector: observationFocusSelector, initialUrl: sourceUrl,
    });
    return { ...focused, frame_observations: wide.frame_observations, full_page_observation: wide };
};
const observeGalleryLayer = async (action) => {
    const observation = await captureInteractionScout(true).catch(() => null);
    if (!observation) return;
    layerObservations = rememberGalleryLayer(layerObservations, observation, action);
    postInteractionScout = { ...observation, layer_observations: layerObservations };
    checkpoint();
};

try {
    // Every visit used to begin on a deep product URL with an empty Referer, in
    // a browser with no history - a shopper who materialised on page nine of a
    // catalogue. On the first visit to a host we open its front page first, so
    // the arrival at the product is a real navigation from a real referrer and
    // the site's own consent and session cookies are set the way it sets them.
    // One extra request, once per host, and only while the profile is new.
    let referer;

    if (firstEverVisitToHost) {
        try {
            const origin = new URL(sourceUrl).origin;
            checkpoint('homepage_navigation');
            await page.goto(origin, { waitUntil: 'domcontentloaded', timeout: 12_000 });
            await settleLikeAReader(page);
            referer = origin;
        } catch {
            // The front page is a courtesy, not a requirement: if it will not
            // open, go straight to the product as before.
        }
    }

    checkpoint('product_navigation');
    const navigation = await page.goto(sourceUrl, {
        waitUntil: 'domcontentloaded',
        timeout: 20_000,
        ...(referer ? { referer } : {}),
    });
    navigationStatus = navigation?.status() ?? null;
    checkpoint('initial_dom');
    scout = await captureInteractionScout().catch(() => ({}));
    checkpoint('page_settling');
    await page.waitForLoadState('load', { timeout: 5_000 }).catch(() => {});

    checkpoint('overlay_handling');
    dismissedOverlays = await clearBlockingOverlays(page);
    // Landing, reading the whole DOM in forty milliseconds and leaving is not a
    // reading pattern. This also does the one thing a gallery needs anyway:
    // lazy-loaded frames below the fold are fetched by scrolling past them.
    checkpoint('lazy_loading');
    await settleLikeAReader(page);

    // Use the browser's final product URL after redirects/interstitials as the
    // logical root for later same-product Gallery/Media navigation checks.
    productPageUrl = page.url();
    // Taken here, on the page we were sent to, so every later "is this still
    // that product?" is answered against what this page itself declared rather
    // than against the shape of its address.
    checkpoint('product_identity');
    productIdentity = await readProductIdentity().catch(() => null);

    let openedSelector = null;
    let openedBeforeVisibility = null;

    for (const selector of preClickSelectors) {
        if (leftProductPage) {
            break;
        }

        const control = page.locator(selector).first();

        if (await control.count().catch(() => 0)) {
            // Snapshotted before the click, not just read as "visible" after
            // it: a candidate that was already visible beforehand (a
            // sibling tab button, sitting right next to the panel this
            // click actually reveals) must never be mistaken for the
            // revealed content just because it happens to be non-empty and
            // on-screen - only something that changed from hidden to
            // visible is evidence this specific click actually did anything.
            const beforeVisibility = await control.evaluate(revealedCandidatesVisibilityInPage).catch(() => null);
            const opened = await clickAndWaitForGalleryChange(control, { phase: 'pre_click', selector });

            // true only for a genuine click that did not navigate away
            // (see clickAndWaitForGalleryChange's own return points) - the
            // one case worth reading the revealed area for specifically.
            if (opened) {
                openedSelector = selector;
                openedBeforeVisibility = beforeVisibility;
            }
        } else {
            // A caller reading action_trace for this selector needs to tell
            // "asked for something that never existed" apart from "existed
            // but the click failed" - both looked identical (no trace entry
            // at all) before this, which read as silence rather than a fact.
            actionTrace.push({
                phase: 'pre_click',
                selector,
                clicked: false,
                changed: false,
                selector_missing: true,
            });
        }
    }

    checkpoint('gallery_readiness');
    galleryReadiness = await waitForStableGallery();
    // Consent widgets often arrive after the document's load event. Recheck
    // the settled page before taking the observation that the agent will use.
    const lateOverlays = await clearBlockingOverlays(page);
    dismissedOverlays = {
        dismissed: [...(dismissedOverlays.dismissed || []), ...lateOverlays.dismissed],
        still_blocking: lateOverlays.still_blocking,
    };
    // Agreeing reloads some shops and lets others fetch their pictures at last. Without a second look the plan's
    // presses and the collection fall on a document that is going away (eaf-gmbh.de, 2026-12-22).
    if (lateOverlays.dismissed.length > 0) galleryReadiness = await waitForStableGallery();
    const tracedBeforeActions = actionTrace.length;

    checkpoint('gallery_dom');
    scout = await captureInteractionScout();
    // capturePageTextInPage/captureObservedControlsInPage are shared,
    // independently-tested functions (scripts/product-gallery-utils.mjs) -
    // this is the same code a Node test drives directly against a fixture
    // page, not a copy kept in sync by hand.
    // Locator.evaluate() hands the already-resolved element to the
    // callback - required here because openedSelector can be Playwright's
    // own `>> nth=N` chaining syntax (captureObservedControlsInPage()'s own
    // disambiguation for controls that share a selector), which
    // document.querySelector() inside the page does not understand.
    let revealedText = '';

    if (openedSelector) {
        try {
            revealedText = await page.locator(openedSelector).first()
                .evaluate(revealedContainerTextInPage, openedBeforeVisibility);
        } catch {
            // Selector no longer resolvable - fall through to whole-page text only.
        }
    }

    const pageText = await page.evaluate(capturePageTextInPage, revealedText);
    const accessSignals = [
        ['captcha', /captcha|verify you are human|are you a robot|robot or human/i],
        ['waf', /access denied|request blocked|security check|press\s*(?:and|&)\s*hold|cf-chl-/i],
        ['traffic', /unusual traffic|automated requests|temporarily blocked/i],
    ];
    const matchedSignal = accessSignals.find(([, pattern]) => pattern.test(pageText));
    const accessGateReason = navigationStatus === 403
        ? 'http_403'
        : (matchedSignal?.[0] || null);
    const observedControls = accessGateReason === null
        ? await page.evaluate(captureObservedControlsInPage)
        : [];
    const accessState = {
        http_status: navigationStatus,
        access_gate: accessGateReason !== null,
        access_gate_reason: accessGateReason,
        rate_limited: navigationStatus === 429,
        // The page actually rendered to Chromium, unlike a static HTML
        // fetch of the same URL - captured here (not returned separately
        // later) because this is the one place the page is already open
        // and pageText is already computed for the access-gate check
        // above. Empty on a gate page: that text is a challenge screen,
        // not product content, and must not be handed to a later step as
        // if it were.
        specification_text: accessGateReason === null ? pageText.slice(0, 12_000) : '',
        observed_controls: observedControls,
    };
    scout = { ...scout, ...accessState };
    scout.gallery_readiness = galleryReadiness;
    scout.observed_gallery_count = galleryReadiness.observed_count || 0;
    scout.expected_count_evidence = galleryReadiness.evidence || [];
    // What was in the way, and what still is. Without this the agent cannot
    // tell a page that never had a gallery from one it is looking at through a
    // consent wall - and would plan a recipe for the wrong document.
    scout.dismissed_overlays = dismissedOverlays.dismissed || [];
    scout.blocking_overlays = dismissedOverlays.still_blocking || [];
    checkpoint('collection');

    await collect();

    const selectorCounts = {};
    for (const selector of [...new Set([
        ...gallerySelectors,
        ...thumbnailSelectors,
        ...openSelectors,
        ...nextSelectors,
        ...recipeActions.flatMap((action) => [action.selector, action.after_each_selector].filter(Boolean)),
    ])]) {
        selectorCounts[selector] = await (await mediaDocument().catch(() => page)).locator(selector).count().catch(() => 0);
    }
    learnedRecipe = {
        collect_selectors: gallerySelectors.filter((selector) => selectorCounts[selector] > 0),
        thumbnail_selectors: thumbnailSelectors.filter((selector) => selectorCounts[selector] > 1),
        open_selectors: openSelectors.filter((selector) => selectorCounts[selector] > 0),
        next_selectors: nextSelectors.filter((selector) => selectorCounts[selector] > 0),
        actions: recipeActions.filter((action) => selectorCounts[action.selector] > 0),
    };

    if (!scoutOnly) {
    if (recipeActions.length > 0) {
        for (let actionIndex = 0; actionIndex < recipeActions.length && !leftProductPage && !outOfTime(); actionIndex++) {
            const action = recipeActions[actionIndex];
            const repeatedAction = ['click_each', 'click_until_no_change', 'scroll_each'].includes(action.kind);
            const priorViewerOpenAction = recipeActions
                .slice(0, actionIndex)
                .some(actionOpensExpandedGallery);

            if (!expandedGalleryAttempted && priorViewerOpenAction && actionTraversesGallery(action)) {
                await attemptExpandedGallery(priorViewerOpenAction);
            }

            let actionDocument;
            try { actionDocument = await resolveGalleryDocument(page, action.frame_selectors || []); }
            catch (error) {
                actionTrace.push({ action: action.kind, action_index: actionIndex, clicked: false,
                    context_error: String(error.message), frame_selectors: action.frame_selectors,
                    traversal_complete: false, traversal_stop_reason: 'frame_context_unavailable' });
                await observeGalleryLayer({ action_index: actionIndex, phase: 'frame_context_unavailable' });
                break;
            }
            const locator = actionDocument.locator(action.selector);
            const matched = await locator.count().catch(() => 0);

            if (matched < 1) {
                // A step declared if_present describes an obstacle the page
                // raises only sometimes - a consent wall a returning visitor no
                // longer sees, a region or age gate. Absent means there was
                // nothing to clear, which is a pass, not a broken recipe. It is
                // still traced, so the agent and the operator see which of the
                // two states this run met.
                const optional = action.kind !== 'scroll_each' && action.when === 'if_present';

                actionTrace.push({
                    action: action.kind,
                    phase: 'ai_action',
                    selector: action.selector,
                    action_index: actionIndex,
                    purpose: action.purpose,
                    clicked: false,
                    changed: false,
                    selector_missing: !optional,
                    optional_absent: optional,
                    selector_match_count: 0,
                });
                continue;
            }

            // A variant picker: the option to press is chosen here, per product, by the
            // requested colour - the recipe names the picker, never the colour (live #140).
            if (action.kind === 'select_variant') {
                const optionTexts = await locator.evaluateAll((elements) => elements.map((element) => [
                    element.getAttribute('aria-label'), element.getAttribute('title'), element.getAttribute('data-value'),
                    element.getAttribute('data-color'), element.getAttribute('data-option-value'), element.getAttribute('value'),
                    element.querySelector('img')?.getAttribute('alt'), element.textContent,
                ].filter(Boolean).join(' ').replace(/\s+/g, ' ').trim().slice(0, 200))).catch(() => []);
                const optionIndex = requestedColor === '' ? null : pickVariantOption(optionTexts, requestedColor);
                const trace = { action: action.kind, phase: 'ai_action', selector: action.selector, action_index: actionIndex,
                    purpose: action.purpose, requested_color: requestedColor, selector_match_count: matched,
                    option_texts: optionTexts.slice(0, 12), clicked: false, changed: false };
                if (optionIndex === null) {
                    actionTrace.push({ ...trace, variant_not_found: requestedColor !== '', no_requested_color: requestedColor === '' });
                    continue;
                }
                const before = await readTraversalMedia().catch(() => []);
                const clicked = await locator.nth(optionIndex).click({ timeout: 2000 }).then(() => true).catch(() => false);
                await page.waitForTimeout(Math.max(50, Math.min(1500, action.wait_after_ms || 300)));
                const after = await readTraversalMedia().catch(() => []);
                actionTrace.push({ ...trace, clicked, matched_option: optionTexts[optionIndex] ?? null,
                    changed: JSON.stringify(before) !== JSON.stringify(after) });
                await observeGalleryLayer({ action_index: actionIndex, phase: 'variant_selected' });
                continue;
            }

            // New recipes declare element enumeration versus repeated control
            // presses. Neither carries the training product's photo count.
            // Legacy recipes without a mode retain the old count-based split.
            // The ceiling only guards resources; reaching it is not completion.
            const ceiling = Math.max(action.limit, TRAVERSAL_CEILING);
            const traversal = new GalleryTraversalProgress(repeatedAction && action.kind !== 'scroll_each' ? await settleTraversalMedia()
                : traversalMediaState(await readTraversalMedia()), gathered);
            let lastPrimaryTrace = null;
            const repetitions = repeatedAction ? ceiling : 1;
            // Keep DOM references privately in this document. Appending lazy
            // items is fine; reordering/removing previous matches invalidates
            // nth enumeration and must not be mistaken for a shorter gallery.
            const scrollElements = action.kind === 'scroll_each'
                ? await actionDocument.evaluateHandle(() => []) : null;
            const inspectScrollElements = () => locator.evaluateAll((elements, previous) => {
                const stable = previous.every((element, index) => element === elements[index]);
                if (stable) previous.push(...elements.slice(previous.length));
                return { stable, count: elements.length };
            }, scrollElements).catch(() => ({ stable: false, count: 0 }));

            for (let repetition = 0; repetition < repetitions && !leftProductPage && !outOfTime(); repetition++) {
                const currentCount = await locator.count().catch(() => 0);

                if (scrollElements && !(await inspectScrollElements()).stable) {
                    actionTrace.push({ action: action.kind, action_index: actionIndex, selector: action.selector,
                        clicked: false, traversal_complete: false, traversal_stop_reason: 'traversal_elements_changed' });
                    break;
                }

                if (currentCount < 1) {
                    if (lastPrimaryTrace) Object.assign(lastPrimaryTrace, {
                        traversal_complete: false, traversal_stop_reason: 'control_disappeared',
                    });
                    break;
                }

                // Enumeration includes a one-element strip; repeat keeps the
                // selected control even when its selector has several matches.
                const iteratesElements = recipeActionIteratesElements(action, currentCount);
                if (iteratesElements && action.index + repetition >= currentCount && lastPrimaryTrace) {
                    if (lastPrimaryTrace) Object.assign(lastPrimaryTrace, {
                        traversal_complete: true, traversal_stop_reason: 'all_current_controls_visited',
                    });
                    break;
                }

                // index addresses ONE specific element among currentCount
                // matches - a request for an element that does not exist is
                // reported as that fact, never silently redirected onto
                // whichever element happens to be last (real case,
                // 2026-09-14: techbuy.com.au asked for a selector's 46th
                // match on a page that only had, say, 12 - clamping used to
                // click the 12th, a control the recipe never named).
                //
                // The declared iteration mode determines whether repetition
                // advances this address. Only legacy auto infers it from count.
                const requestedIndex = recipeActionRequestedIndex(action, repetition, currentCount);
                const targetIndex = resolveRecipeActionTargetIndex(requestedIndex, currentCount);

                if (targetIndex === null) {
                    actionTrace.push({
                        action: action.kind,
                        phase: 'ai_action',
                        selector: action.selector,
                        action_index: actionIndex,
                        repetition,
                        purpose: action.purpose,
                        clicked: false,
                        changed: false,
                        index_out_of_range: true,
                        requested_index: requestedIndex,
                        selector_match_count: currentCount,
                    });
                    break;
                }

                const target = locator.nth(targetIndex);
                const controlState = repeatedAction && !iteratesElements ? await target.evaluate((element) => ({
                    disabled: element.disabled === true || element.hasAttribute('disabled') || Boolean(element.closest('fieldset[disabled]')),
                    ariaDisabled: element.getAttribute('aria-disabled'),
                    ancestorAriaDisabled: Boolean(element.parentElement?.closest('[aria-disabled="true"]')),
                    className: String(element.getAttribute('class') || ''),
                    pointerEvents: getComputedStyle(element).pointerEvents,
                })).catch(() => null) : null;
                if (repeatedAction && !iteratesElements && (await target.isDisabled().catch(() => false)
                    || controlLooksDisabled(controlState, { afterProgress: Boolean(lastPrimaryTrace) }))) {
                    const endTrace = lastPrimaryTrace || { action: action.kind, action_index: actionIndex,
                        phase: 'ai_action', selector: action.selector, clicked: false, selector_match_count: currentCount };
                    const media = await settleTraversalMedia();
                    Object.assign(endTrace, { traversal_complete: media.ready,
                        traversal_stop_reason: media.ready ? 'control_disabled' : media.status });
                    if (!lastPrimaryTrace) actionTrace.push(endTrace);
                    break;
                }
                // The scope is a Playwright address too, including scout nth
                // suffixes. Pass the resolved element, not syntax to querySelector.
                let scopeHandle = null;
                if (recipe.gallery_scope_selector) {
                    const scopeLocator = actionDocument.locator(recipe.gallery_scope_selector);
                    try {
                        if (await scopeLocator.count()) scopeHandle = await scopeLocator.first().elementHandle();
                    } catch (error) {
                        recordRecipeSelectorErrors([{ selector: recipe.gallery_scope_selector,
                            reason: 'invalid_recipe_selector', detail: String(error.message).slice(0, 300) }]);
                    }
                }
                const controlSafety = await target.evaluate((element, { purpose, excludedContextPatternSource, declaredScope }) => {
                    const signal = [
                        element.getAttribute('id'),
                        element.getAttribute('class'),
                        element.getAttribute('aria-label'),
                        element.getAttribute('title'),
                        element.getAttribute('data-selenium'),
                        element.getAttribute('href'),
                        element.textContent,
                    ].filter(Boolean).join(' ');
                    const contextParts = [];
                    let current = element;
                    for (let depth = 0; current && depth < 8; depth++, current = current.parentElement) {
                        for (const attribute of [
                            'id', 'class', 'role', 'aria-label', 'title', 'data-testid',
                            'data-component-type', 'data-feature-name', 'data-cel-widget',
                        ]) {
                            const value = current.getAttribute?.(attribute);
                            if (value) contextParts.push(value);
                        }

                        if (current.matches?.('section,aside,[role="region"],[role="dialog"],dialog')) {
                            const heading = current.querySelector?.('h1,h2,h3,h4,[role="heading"]');
                            if (heading?.textContent) contextParts.push(heading.textContent.slice(0, 240));
                        }
                    }
                    const contextSignal = contextParts.join(' ').replace(/([a-z])([A-Z])/g, '$1 $2');
                    const excludedContext = new RegExp(
                        excludedContextPatternSource.replaceAll('\\\\', '\\'),
                        'i',
                    ).test(contextSignal);
                    const forbidden = excludedContext || /(buy|add.?to.?cart|checkout|place.?order|account|sign.?in|log.?in|wishlist|share|review|compare|subscribe|submit)/i.test(signal);
                    const insideDeclaredScope = declaredScope && declaredScope !== document.body
                        && declaredScope !== document.documentElement && declaredScope.contains(element)
                        && declaredScope.querySelector('img,picture,canvas');
                    const mediaContainer = element.closest([
                        '[class*=gallery i]', '[class*=thumbnail i]', '[class*=slider i]',
                        '[class*=carousel i]', '[class*=swiper i]', '[class*=zoom i]',
                        '[class*=product-image i]', '[class*=product-media i]', '[data-selenium*=media i]',
                    ].join(','));
                    const dialogWithImages = element.closest('[role=dialog],dialog')?.querySelector('img,picture');
                    const mediaSignal = /\b(gallery|media|image|photo|thumbnail|carousel|slider|zoom|next|prev|previous|more|view.?all|continue.?shopping|cookie)\b/i.test(signal);
                    const consentSignal = /(?:cookie|consent|continue.?shopping)/i.test(purpose || '')
                        && /(?:accept|agree|allow|essential|continue|cookie|consent)/i.test(signal);

                    return {
                        safe: !forbidden && Boolean(
                            consentSignal
                            || insideDeclaredScope
                            || mediaContainer
                            || dialogWithImages
                            || element.matches('img,picture') || element.querySelector('img,picture')
                            || mediaSignal
                        ),
                        forbidden,
                        excluded_context: excludedContext,
                        media_signal: mediaSignal,
                        consent_signal: consentSignal,
                    };
                }, {
                    purpose: action.purpose,
                    declaredScope: scopeHandle,
                    excludedContextPatternSource: EXCLUDED_GALLERY_CONTEXT_PATTERN_SOURCE,
                }).catch(() => ({ safe: false }));
                await scopeHandle?.dispose().catch(() => {});

                if (controlSafety.safe !== true) {
                    actionTrace.push({
                        action: action.kind,
                        phase: 'ai_action',
                        selector: action.selector,
                        index: targetIndex,
                        action_index: actionIndex,
                        repetition,
                        purpose: action.purpose,
                        clicked: false,
                        changed: false,
                        unsafe_control: true,
                        control_safety: controlSafety,
                        selector_match_count: currentCount,
                    });
                    break;
                }

                await target.scrollIntoViewIfNeeded({ timeout: 700 }).catch(() => {});
                const clicked = await clickAndWaitForGalleryChange(target, {
                    action: action.kind,
                    phase: 'ai_action',
                    selector: action.selector,
                    index: targetIndex,
                    action_index: actionIndex,
                    repetition,
                    purpose: action.purpose,
                    wait_after_ms: action.wait_after_ms,
                    selector_match_count: currentCount,
                    iteration_mode: action.iteration_mode || 'auto',
                });
                await collect();
                const trace = actionTrace.at(-1) || {};
                lastPrimaryTrace = trace;
                trace.expanded_gallery_visible_after = await expandedGalleryVisible();
                if (clicked && !repeatedAction && !leftProductPage && !outOfTime()) {
                    await observeGalleryLayer({ action_index: actionIndex, phase: 'click', selector: action.selector });
                }

                // Finish the per-frame sequence before interpreting progress.
                // Improving an existing thumbnail is useful even without a new asset key.
                if (clicked && action.after_each_selector) {
                    const followupLocator = actionDocument.locator(action.after_each_selector);
                    // Zoom is a finite action, not traversal of an unknown
                    // number of photos. Execute the agent's requested count.
                    const followupLimit = Math.max(1, Math.min(20, action.after_each_limit || 1));

                    for (let followupRepetition = 0; followupRepetition < followupLimit && !leftProductPage && !outOfTime(); followupRepetition++) {
                        const followupCount = await followupLocator.count().catch(() => 0);

                        if (followupCount < 1) {
                            actionTrace.push({
                                action: action.kind,
                                phase: 'ai_action_followup',
                                selector: action.after_each_selector,
                                action_index: actionIndex,
                                parent_repetition: repetition,
                                followup_repetition: followupRepetition,
                                purpose: action.purpose,
                                clicked: false,
                                changed: false,
                                selector_missing: true,
                                selector_match_count: 0,
                                after_each: true,
                            });
                            break;
                        }

                        const followupTarget = followupLocator.first();
                        const followupSafety = await followupTarget.evaluate((element) => {
                            const signal = [
                                element.id, element.className, element.getAttribute('aria-label'),
                                element.getAttribute('title'), element.getAttribute('data-selenium'),
                                element.getAttribute('href'), element.textContent,
                            ].filter(Boolean).join(' ');
                            const forbidden = /(buy|add.?to.?cart|checkout|place.?order|account|sign.?in|log.?in|wishlist|share|review|compare|subscribe|submit)/i.test(signal);
                            const media = element.closest('[class*=gallery i],[class*=media i],[class*=image i],[class*=zoom i],[data-selenium*=media i],[data-selenium*=zoom i]');

                            return { safe: !forbidden && Boolean(media || /zoom|enlarge|magnif|maximi[sz]e/i.test(signal)) };
                        }).catch(() => ({ safe: false }));
                        if (followupSafety.safe !== true) {
                            actionTrace.push({
                                action: action.kind, phase: 'ai_action_followup',
                                selector: action.after_each_selector, action_index: actionIndex,
                                parent_repetition: repetition, followup_repetition: followupRepetition,
                                clicked: false, changed: false, unsafe_control: true,
                                selector_match_count: followupCount, after_each: true,
                            });
                            break;
                        }
                        await followupTarget.scrollIntoViewIfNeeded({ timeout: 700 }).catch(() => {});
                        const followupClicked = await clickAndWaitForGalleryChange(followupTarget, {
                            action: action.kind,
                            phase: 'ai_action_followup',
                            selector: action.after_each_selector,
                            index: 0,
                            action_index: actionIndex,
                            repetition: followupRepetition,
                            parent_repetition: repetition,
                            followup_repetition: followupRepetition,
                            purpose: action.purpose,
                            wait_after_ms: action.after_each_wait_after_ms,
                            selector_match_count: followupCount,
                            after_each: true,
                        });
                        await collect();
                        const followupTrace = actionTrace.at(-1) || {};
                        followupTrace.after_each = true;
                        followupTrace.parent_repetition = repetition;
                        followupTrace.followup_repetition = followupRepetition;
                        followupTrace.expanded_gallery_visible_after = await expandedGalleryVisible();
                        if (followupClicked && repetition === 0 && !leftProductPage && !outOfTime()) {
                            await observeGalleryLayer({
                                action_index: actionIndex, phase: 'after_each',
                                selector: action.after_each_selector, followup_repetition: followupRepetition,
                            });
                        }

                        if (!followupClicked || followupTrace.changed !== true) {
                            break;
                        }

                        if (followupRepetition === followupLimit - 1) {
                            // Completing the requested zoom count is not proof
                            // that another zoom is required or even available.
                            followupTrace.after_each_limit_reached = true;
                        }
                    }
                }

                if (repeatedAction) {
                    const scrollSnapshot = scrollElements ? await inspectScrollElements() : null;
                    if (scrollSnapshot && !scrollSnapshot.stable) {
                        Object.assign(trace, { traversal_complete: false, traversal_stop_reason: 'traversal_elements_changed' });
                        break;
                    }
                    // Evaluate only AFTER follow-up zoom and actual media loading.
                    // Native loading=lazy images elsewhere in the list have not
                    // been visited yet. Waiting for them now deadlocks scrolling.
                    const media = action.kind === 'scroll_each'
                        ? await waitForTraversalMedia(() => readTraversalMediaInDocument(actionDocument, {
                            selectors: [`${action.selector} >> nth=${targetIndex}`],
                        }, recordRecipeSelectorErrors), { deadline: Math.min(softDeadline, Date.now() + probeTimeoutMs) })
                        : await settleTraversalMedia();
                    await collect();
                    trace.media_status = media.status;
                    if (!clicked || leftProductPage) {
                        Object.assign(trace, { traversal_complete: false, traversal_stop_reason: 'action_failed' });
                        break;
                    }
                    if (!iteratesElements) {
                        const outcome = traversal.advance(media, gathered, {
                            disabled: await target.isDisabled().catch(() => false),
                        });
                        trace.traversal_stop_reason = outcome.reason;
                        if (outcome.stop) {
                            trace.traversal_complete = outcome.complete;
                            break;
                        }
                    } else if (!media.ready && !media.signature) {
                        Object.assign(trace, { traversal_complete: false, traversal_stop_reason: media.status });
                        break;
                    } else {
                        const afterWait = scrollElements ? await inspectScrollElements() : null;
                        if (afterWait && !afterWait.stable) {
                            Object.assign(trace, { traversal_complete: false, traversal_stop_reason: 'traversal_elements_changed' });
                            break;
                        }
                        const remainingCount = afterWait?.count ?? await locator.count().catch(() => 0);
                        if (remainingCount < 1) {
                            Object.assign(trace, { traversal_complete: false, traversal_stop_reason: 'control_disappeared' });
                            break;
                        }
                        if (action.index + repetition + 1 >= remainingCount) {
                            Object.assign(trace, { traversal_complete: true,
                                traversal_match_count: remainingCount,
                                traversal_stop_reason: 'all_current_controls_visited' });
                            break;
                        }
                    }
                    if (repetition === repetitions - 1) Object.assign(trace, {
                        traversal_complete: false, traversal_stop_reason: 'safety_ceiling_reached',
                    });
                } else {
                    break;
                }
            }
            await scrollElements?.dispose().catch(() => {});
            if (repeatedAction && lastPrimaryTrace && typeof lastPrimaryTrace.traversal_complete !== 'boolean') {
                Object.assign(lastPrimaryTrace, { traversal_complete: false,
                    traversal_stop_reason: outOfTime() ? 'time_budget' : 'traversal_interrupted' });
            }
        }
    } else if (!readOnlyRecipe) {
        await attemptExpandedGallery();
        await collect();
        const thumbnails = thumbnailSelectors.length ? page.locator(thumbnailSelectors.join(',')) : null;
    const thumbnailCount = thumbnails
        ? Math.min(await thumbnails.count(), traversalCeiling(recipe.max_thumbnail_clicks, 20))
        : 0;

    let thumbnailClicks = 0;
    for (let index = 0; index < thumbnailCount && !leftProductPage && !outOfTime(); index++) {
        const thumbnail = thumbnails.nth(index);
        await thumbnail.scrollIntoViewIfNeeded({ timeout: 500 }).catch(() => {});
        const clicked = await clickAndWaitForGalleryChange(thumbnail, {
            phase: 'thumbnail',
            selector: thumbnailSelectors.join(','),
            index,
        });
        await collect();
        thumbnailClicks += clicked ? 1 : 0;
    }

    const nextButtons = nextSelectors.length ? page.locator(nextSelectors.join(',')) : null;
    const seenNextSignatures = new Set([await collectionSignature()]);

    if (nextButtons && await nextButtons.count()) {
        for (let index = 0; index < traversalCeiling(recipe.max_next_clicks, 15) && !leftProductPage && !outOfTime(); index++) {
            const clicked = await clickAndWaitForGalleryChange(nextButtons.first(), {
                phase: 'next',
                selector: nextSelectors.join(','),
                index,
            });
            await collect();
            const trace = actionTrace.at(-1) || {};
            const signature = await collectionSignature();
            const repeatedState = seenNextSignatures.has(signature);
            seenNextSignatures.add(signature);

            if (!clicked || trace.changed !== true || repeatedState) {
                break;
            }
        }
    }
    }

    if (!outOfTime()) {
        if (!enoughCollected()) {
            // A page that had gone quiet and was not touched since has nothing new to wait for.
            const touched = actionTrace.slice(tracedBeforeActions).some((item) => !item.selector_missing && !item.optional_absent);
            if (touched || galleryReadiness.ended_by !== 'quiet') {
                galleryReadiness = await waitForStableGallery();
            }
            await collect();
        }
        postInteractionScout = await captureInteractionScout(true).catch(() => ({}));
        postInteractionScout.layer_observations = layerObservations;
        await collect();
        postInteractionScout.gallery_readiness = galleryReadiness;
        postInteractionScout.observed_gallery_count = galleryReadiness.observed_count || 0;
        postInteractionScout.expected_count_evidence = galleryReadiness.evidence || [];
    }
    }
} finally {
    checkpoint('pending_payloads');
    await closeWithin(() => Promise.allSettled([...pendingPayloads]));
    if (scout && typeof scout === 'object') {
        scout.network_image_samples = [...new Set([
            ...networkImages,
            ...payloadImages,
        ])].slice(0, 30);
    }
    if (postInteractionScout && typeof postInteractionScout === 'object') {
        postInteractionScout.network_image_samples = [...new Set([
            ...networkImages,
            ...payloadImages,
        ])].slice(0, 50);
    }
}

const excludedNonPhotoUrls = await page.evaluate(() => {
    const urls = [];
    const add = (value) => typeof value === 'string' && value.trim() !== '' && urls.push(value.trim());
    const media = document.querySelectorAll([
        'video',
        '[data-type="video"]',
        '[data-media-type="video"]',
        'li[class*="video" i],figure[class*="video" i],[role="option"][class*="video" i],button[class*="video" i]',
        'li[class*="360" i],figure[class*="360" i],[role="option"][class*="360" i],button[class*="360" i]',
    ].join(','));

    for (const element of media) {
        add(element.getAttribute?.('poster'));

        for (const child of element.querySelectorAll?.('img,source,[src],[data-src],[data-old-hires]') || []) {
            add(child.currentSrc);
            add(child.getAttribute?.('src'));
            add(child.getAttribute?.('data-src'));
            add(child.getAttribute?.('data-old-hires'));
        }
    }

    return urls;
}).catch(() => []);
const normalize = (rawUrl) => normalizeImageCandidate(rawUrl, sourceUrl);
const excludedNonPhotoKeys = new Set(excludedNonPhotoUrls.map(normalize).filter(Boolean).map(imageAssetKey));
const photoOnly = (url) => !excludedNonPhotoKeys.has(imageAssetKey(url));
const domImages = gathered.map(normalize).filter(Boolean).filter(photoOnly);
const priorityDomImages = [...new Set(priorityImages.map(normalize).filter(Boolean).filter(photoOnly))];
const requestedImages = networkImages.map(normalize).filter(Boolean).filter(photoOnly);
const embeddedImages = payloadImages.map(normalize).filter(Boolean).filter(photoOnly);
const allCandidates = [...new Set([...domImages, ...embeddedImages, ...requestedImages])];
const actionPlanStatus = recipeActionPlanStatus({ actions: recipeActions, actionTrace });
const interruptedTraversal = actionTrace.find((item) => ['media_wait_timeout', 'image_load_failed'].includes(item.media_status)
    || (item.traversal_complete === false && item.traversal_stop_reason === 'time_budget'));
const distinctDomAssetCount = new Set(domImages.map(imageAssetKey)).size;
const structurallyCompletedRecipe = strictRecipe
    && recipe.gallery_present === true
    && distinctDomAssetCount >= 2
    && actionPlanStatus.required === true
    && actionPlanStatus.complete === true;
const galleryGoalReached = structurallyCompletedRecipe;
const hasDirectBhImages = allCandidates.some((url) => new URL(url).hostname === 'static.bhphoto.com');
const domKeys = new Set(domImages.map(imageAssetKey));
const candidates = strictRecipe
    ? observedGalleryRenditions(domImages, allCandidates)
    : (priorityDomImages.length >= 2
        ? priorityDomImages
        : (domImages.length >= 2
            ? allCandidates.filter((candidate) => domKeys.has(imageAssetKey(candidate)))
            : allCandidates));
const probeImage = async (candidate, timeout = probeTimeoutMs, ceiling = timeout) => {
    if (!await publicHttpUrl(candidate)) {
        return { ok: false, url: candidate, reason: 'non_public_url' };
    }

    const result = await page.evaluate(({ url, timeout, minWidth, minHeight }) => new Promise((resolve) => {
        const image = new Image();
        const timer = setTimeout(
            () => resolve({ ok: false, url, reason: 'probe_timeout' }),
            timeout,
        );
        const finish = (result) => {
            clearTimeout(timer);
            resolve(result);
        };

        image.onload = () => {
            const width = image.naturalWidth || 0;
            const height = image.naturalHeight || 0;
            const ok = width >= minWidth && height >= minHeight;

            finish({
                ok,
                url: image.currentSrc || url,
                width,
                height,
                reason: ok ? null : 'dimensions_below_minimum',
            });
        };
        image.onerror = () => finish({ ok: false, url, reason: 'image_load_failed' });
        image.src = url;
    }), {
        url: candidate,
        timeout,
        minWidth: minimumWidth,
        minHeight: minimumHeight,
    }).catch(() => ({ ok: false, url: candidate, reason: 'probe_failed' }));
    if (result.ok) return result;
    const failed = { ...result, ...(imageLoadEvidence.get(candidate) || {}) };
    // Cut short to leave time for the transfer: our limit, not the image failing.
    return failed.reason === 'probe_timeout' && timeout < ceiling ? { ...failed, reason: 'probe_cut_for_transfer' } : failed;
};
const orderedCandidates = prioritizeCandidateRenditions(candidates);
const candidatesToProbe = selectGalleryFrames(orderedCandidates, strictRecipe, Math.max(30, limit * 3));
const probes = [];

checkpoint('image_probe');
if (!scoutOnly) {
    for (let index = 0; index < candidatesToProbe.length && !probingOutOfTime(); index += 4) {
        probes.push(...await Promise.all(candidatesToProbe.slice(index, index + 4).map((candidate) => probeImage(candidate, probeTimeoutLeft(probeTimeoutMs), probeTimeoutMs))));
    }
}

// Where the page's own frames fell short of the size floor and their addresses
// name the rendition, the same frames are asked for large (live #187: a 16-frame
// gallery at 461 px on a VTEX shop, the 1600 px frames one token away, and the
// page abandoned as "thumbnails only"). A guess that loads is attributed to the
// frame it enlarges - same gallery provenance, same asset - and measured like
// any other candidate; one that does not is only a request that failed.
const probedCandidateCount = probes.length;
const enlargedFrom = new Map();
const renditionProbe = { undersized_frames: 0, guesses: 0, tried: 0, found: 0, budget_exhausted: false, examples: [] };
if (!scoutOnly) {
    checkpoint('rendition_probe');
    const probed = new Set(probes.map((probe) => probe.url));
    const frames = [];
    for (const probe of probes) {
        if (probe.reason !== 'dimensions_below_minimum' || (probe.width || 0) < 48) continue;
        renditionProbe.undersized_frames++;
        const own = [];
        for (const guess of largerRenditions(probe.url, 6, { width: probe.width, height: probe.height })) {
            if (probed.has(guess)) continue;
            probed.add(guess);
            own.push(guess);
        }
        frames.push({ original: probe.url, guesses: own });
    }
    const guesses = renditionGuessRounds(frames);
    renditionProbe.guesses = guesses.length;
    // A third of the time left, at most fifteen seconds: the photos found so far
    // still have to be transferred before the deadline (live #237).
    const budgetEnd = Date.now() + Math.min(15000, Math.max(0, Math.floor((softDeadline - Date.now()) / 3)));
    const enlargedOriginals = new Set();
    const pending = [...guesses];
    while (pending.length > 0 && !probingOutOfTime()) {
        if (Date.now() >= budgetEnd) { renditionProbe.budget_exhausted = true; break; }
        const batch = [];
        while (pending.length > 0 && batch.length < 4) {
            const next = pending.shift();
            if (!enlargedOriginals.has(next.original)) batch.push(next);
        }
        if (batch.length === 0) break;
        renditionProbe.tried += batch.length;
        const results = await Promise.all(batch.map(({ guess }) => probeImage(guess, probeTimeoutLeft(Math.min(probeTimeoutMs, 3000)), Math.min(probeTimeoutMs, 3000))));
        results.forEach((result, offset) => { if (result.ok) enlargedOriginals.add(batch[offset].original); });
        results.forEach((result, offset) => {
            if (!result.ok) return;
            enlargedFrom.set(result.url, batch[offset].original);
            probes.push(result);
            if (renditionProbe.examples.length < 3) renditionProbe.examples.push({ frame: batch[offset].original, larger: result.url });
        });
    }
    renditionProbe.found = new Set(enlargedFrom.values()).size;
}

const bestImages = new Map();
const validationFailures = [];
const unresolvedImageProbes = unresolvedGalleryImageProbes(probes, domKeys);

for (const probe of probes) {
    if (!probe.ok) {
        validationFailures.push({
            url: probe.url, reason: probe.reason,
            ...(probe.http_status !== undefined ? { http_status: probe.http_status } : {}),
            ...(probe.content_type ? { content_type: probe.content_type } : {}),
            ...(probe.response_url ? { response_url: probe.response_url } : {}),
            ...(probe.network_error ? { network_error: probe.network_error } : {}),
            width: probe.width ?? null, height: probe.height ?? null,
            minimum_width: minimumWidth, minimum_height: minimumHeight,
            source: domKeys.has(imageAssetKey(normalize(probe.url) || probe.url)) ? 'recipe_dom' : 'network_or_payload',
        });
        continue;
    }

    // Keep the exact URL that the browser fetched and decoded.
    const candidate = normalize(probe.url);

    if (!candidate) {
        validationFailures.push({ url: probe.url, reason: 'normalization_failed' });
        continue;
    }

    if (hasDirectBhImages && candidate.includes('bhphotovideo.com/cdn-cgi/image/')) {
        continue;
    }

    // An enlarged frame is the frame it enlarges: its slot, its provenance.
    const enlarges = enlargedFrom.get(probe.url) ?? null;
    const key = imageAssetKey(enlarges ?? candidate);
    const existing = bestImages.get(key);
    const score = Math.max(
        urlQualityScore(candidate),
        (probe.width || 0) * (probe.height || 0),
    );

    if (!existing || score > existing.score) {
        bestImages.set(key, {
            url: candidate,
            score,
            width: probe.width || 0,
            height: probe.height || 0,
            source: domKeys.has(key) ? 'recipe_dom' : 'network_or_payload',
            ...(enlarges ? { rendition_of: enlarges } : {}),
        });
    }
}

const selectedImages = selectGalleryFrames([...bestImages.values()], strictRecipe, limit);
const images = selectedImages.map((item) => item.url);
const transferredImages = [];
const transferFailures = [];

// Reuse the same BrowserContext (cookies, referer and anti-bot session) that
// opened the gallery. PHP may be unable to download these protected CDN URLs
// independently, so validated bytes are handed off through private temp files.
// A picture of the page costs a fraction of the DOM text describing it, and
// answers what the text cannot: whether the gallery is a strip or a grid,
// whether a click actually opened a viewer, whether something is still sitting
// on top of the page. The agent has been reasoning about a layout it could
// never see - which is a strange handicap for work that is entirely visual.
if (transferDirectory !== '') {
    checkpoint('screenshot');
    try {
        const path = join(transferDirectory, 'page.png');
        const clip = postInteractionScout?.observation_focus?.screenshot_clip;
        await page.screenshot({ path, timeout: 5_000, ...(clip ? { clip } : {}) });
        screenshotPath = path;
    } catch {
        // A screenshot is evidence, never a requirement.
    }
}

if (!scoutOnly && transferDirectory !== '') {
    checkpoint('image_transfer');
    const selected = selectedImages;
    const transferUserAgent = await page.evaluate(() => navigator.userAgent).catch(() => '');

    for (let index = 0; index < selected.length; index += 4) {
        const batch = selected.slice(index, index + 4);
        const results = await Promise.all(batch.map(async (item, batchIndex) => {
            const ordinal = index + batchIndex;

            try {
                if (!await publicHttpUrl(item.url)) return null;
                const response = await downloadPublicProductImage(item.url, {
                    context, timeout: 5000, referer: page.url(), userAgent: transferUserAgent,
                });
                const body = response.body;
                const path = join(transferDirectory, `image-${ordinal}.bin`);
                await writeFile(path, body);

                return { url: item.url, final_url: response.url, path, bytes: body.length };
            } catch (error) {
                transferFailures.push({ url: item.url, reason: String(error?.message || error).slice(0, 200) });
                return null;
            }
        }));
        transferredImages.push(...results.filter(Boolean));
    }
}
// Saved before closing, and never allowed to fail the run: a session that
// cannot be written only costs the next visit its continuity.
// A profile keeps its own cookies on disk, so the session file is only for the
// runs that fell back to a throwaway context - writing it from a profile run
// would keep a second, staler copy of the same state.
if (sessionFile && !usingProfile) {
    checkpoint('session_save');
    try {
        await mkdir(dirname(sessionFile), { recursive: true });
        await closeWithin(() => context.storageState({ path: sessionFile }));
    } catch {
        // Continuity is an optimisation, not a requirement.
    }
}

// Closing a browser that belongs to the whole bot would take the window down
// for everyone; only the borrowed context is released.
checkpoint('browser_close');
await closeWithin(() => sharedBrowser ? context.close() : browser.close());

// This is why the shared browser appeared to hang every extraction.
//
// Closing a private browser drops its last handle and node ends by itself, so
// nothing here ever needed to say so. A shared browser is reached over a
// websocket that stays open after the borrowed context is closed - the work
// finished, the JSON was written, and the process then sat there holding a
// live socket until PHP killed it at the two-minute timeout. Measured on
// 2026-09-04 as "past 120 seconds connected, 34 seconds private", and read as
// Playwright being broken by the shared browser. It was not: the same
// connection does connect in 0.04s and navigate in 0.18s. Only the ending was
// missing.
//
// The callback runs after stdout is flushed, which matters because stdout is a
// pipe here and a bare exit can truncate the last write.
// A click target that resolved in the DOM but stayed hidden is a gallery that is
// not open on the page as loaded (live #181: ASUS mounts its thumbnails and zoom
// button hidden; two rounds clicked them until the deadline). Named here so the
// next round starts from the control that reveals the gallery - or from no
// clicks at all, when the hidden DOM already lists the frames.
const hiddenClickTargets = hiddenClickTargetsOf(actionTrace);
const nothingClicked = !actionTrace.some((item) => item.clicked === true);
// Controls the scout saw that name photos or a gallery: the likeliest opener of
// a hidden one (ASUS keeps its gallery behind a "Photos" tab).
const galleryControls = galleryControlsOf(scout);

if (!crashResultEmitted) process.stdout.write(JSON.stringify({
    images,
    transferred_images: transferredImages,
    screenshot_path: screenshotPath,
    scout,
    post_interaction_scout: postInteractionScout,
    action_trace: actionTrace,
    product_page_url: productPageUrl,
    product_identity: productIdentity,
    learned_recipe: learnedRecipe,
    diagnostics: {
        dom_candidates: domImages.length,
        raw_dom_candidates: gathered.length,
        raw_dom_samples: [...new Set(gathered)].slice(0, 20),
        strict_recipe: strictRecipe,
        partial: outOfTime() || Boolean(interruptedTraversal) || recipeSelectorErrors.size > 0 || unresolvedImageProbes.length > 0,
        interruption_reason: recipeSelectorErrors.size ? 'invalid_recipe_selector'
            : interruptedTraversal?.media_status || interruptedTraversal?.traversal_stop_reason
                || (unresolvedImageProbes.length > 0 ? 'image_load_failed' : null),
        selector_errors: [...recipeSelectorErrors.values()],
        excluded_gallery_contexts: [...new Set(excludedGalleryContexts)].slice(0, 20),
        payload_candidates: embeddedImages.length,
        network_candidates: requestedImages.length,
        unique_candidates: allCandidates.length,
        distinct_dom_assets: new Set(domImages.map(imageAssetKey)).size,
        // The hidden-target finding comes first: on live #192 (ASUS) the generic
        // "DOM-bound assets only" text hid it, and read like a canvas viewer.
        collection_capability_feedback: hiddenClickTargets.length > 0 && nothingClicked
            ? hiddenTargetFeedback(hiddenClickTargets, galleryControls, images.length,
                strictRecipe && domImages.length === 0 && requestedImages.length > 0 ? ` (${requestedImages.length} network image candidates were observed, none with DOM gallery provenance)` : '')
            : (strictRecipe && domImages.length === 0 && requestedImages.length > 0
                ? `Strict recipe accepts DOM-bound image assets only. ${requestedImages.length} network candidates were observed, but none have DOM gallery provenance. A canvas/WebGL viewer cannot yield images through this DOM-only recipe. Inspect an alternative image-backed viewer or another exact product source; repeating canvas clicks does not remove this provenance restriction.`
                : null),
        hidden_click_targets: hiddenClickTargets,
        gallery_controls: galleryControls,
        collection_errors: [...new Set(collectionErrors)].slice(0, 10),
        distinct_candidate_assets: new Set(candidates.map(imageAssetKey)).size,
        probed_candidates: probes.length,
        validated_candidates: images.length,
        validated_image_evidence: selectedImages.map(({ url, width, height, source, rendition_of }) => ({
            url,
            width,
            height,
            source,
            ...(rendition_of ? { rendition_of } : {}),
        })),
        rejected_candidates: strictRecipe ? validationFailures : validationFailures.slice(0, 20),
        rendition_probe: renditionProbe,
        unprobed_candidates: Math.max(0, candidatesToProbe.length - probedCandidateCount),
        observed_gallery_count: galleryReadiness.observed_count || 0,
        gallery_readiness: {
            thumbnail_count: galleryReadiness.thumbnail_count || 0,
            data_image_count: galleryReadiness.data_image_count || 0,
            declared_image_count: galleryReadiness.declared_image_count || 0,
            explicit_image_count: galleryReadiness.explicit_image_count || 0,
            evidence: galleryReadiness.evidence || [],
        },
        gallery_waited_ms: galleryReadiness.waited_ms || 0,
        gallery_stable_samples: galleryReadiness.stable_samples || 0,
        gallery_wait_timed_out: galleryReadiness.timed_out || false,
        gallery_wait_ended_by: galleryReadiness.ended_by || null,
        gallery_goal_reached: galleryGoalReached,
        effective_minimum_width: minimumWidth,
        effective_minimum_height: minimumHeight,
        stopped_early: outOfTime(),
        // Where the round's time went, on every run - not only the ones the
        // deadline ended: a heavy page shows its cost before it costs a round.
        stage_timings_ms: stageTimingsSoFar(),
        // True when frames were collected from a page whose identity could not be
        // compared with the product page - unknown, not wrong. Whatever accepts
        // photographs has to weigh this rather than assume.
        identity_unconfirmed: identityUnconfirmed,
        action_plan: actionPlanStatus,
        browser_transfer_failures: transferFailures.slice(0, 20),
    },
}), () => process.exit(0));
