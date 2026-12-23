// What stands in front of a page: consent walls, their dark backdrops, subscription windows.
//
// Until 2026-12-22 a wall was closed only when its button was inside the very element that covered the page, and
// said so in one of a few words. The two consent platforms most shops use draw the backdrop and the banner as two
// elements, and a Czech shop says «Souhlasím»: of 477 pages scouted since November 135 kept something in front of
// them and 41 were cleared. A third of those reports were not walls at all - a menu parked beside the screen, a
// transparent layer that lets every press through.

// What a button says to agree, to close and to decline: whole words, in the languages of the shops a search visits.
export const WALL_WORDS = {
    agree: [
        'accept', 'agree', 'allow', 'ok', 'okay', 'got it', 'understood', 'i understand', 'continue',
        'souhlas', 'souhlasím', 'přijmout', 'přijímám', 'povolit', 'rozumím', 'v pořádku', 'pokračovat', 'beru na vědomí',
        'súhlasím', 'prijať', 'prijímam', 'povoliť', 'rozumiem', 'pokračovať',
        'akzeptieren', 'annehmen', 'zustimmen', 'einverstanden', 'erlauben', 'zulassen', 'verstanden', 'bestätigen',
        'zaakceptuj', 'akceptuj', 'akceptuję', 'akceptuje', 'zgadzam', 'zezwól', 'zezwalam', 'potwierdzam', 'zgoda',
        'aceptar', 'acepto', 'permitir', 'entendido', 'de acuerdo', 'aceitar', 'aceito', 'concordo', 'entendi',
        'accepter', 'j\'accepte', 'autoriser', 'd\'accord', 'compris',
        'accetta', 'accetto', 'consenti', 'acconsento', 'ho capito',
        'akkoord', 'accepteren', 'toestaan', 'begrepen',
        'elfogadom', 'elfogadás', 'elfogadása', 'elfogad', 'engedélyezése', 'engedélyezem', 'rendben', 'megértettem',
        'acceptă', 'accepta', 'permite', 'de acord', 'am înțeles',
        'godkänn', 'acceptera', 'tillåt', 'jag förstår', 'tillad', 'godkend', 'godta', 'aksepter', 'tillat', 'jeg forstår',
        'hyväksy', 'salli', 'ymmärrän', 'nõustun', 'luba', 'piekrītu', 'apstiprināt', 'atļaut', 'sutinku', 'priimti', 'leisti',
        'prihvaćam', 'prihvati', 'slažem se', 'sprejmi', 'strinjam se', 'dozvoli', 'dovoli', 'razumem',
        'αποδοχή', 'αποδέχομαι', 'συμφωνώ', 'kabul et', 'kabul ediyorum', 'izin ver', 'terima', 'setuju',
        'принять', 'принимаю', 'согласен', 'соглашаюсь', 'разрешить', 'хорошо', 'понятно', 'продолжить', 'ок',
        'прийняти', 'приймаю', 'погоджуюсь', 'погоджуюся', 'згоден', 'дозволити', 'зрозуміло', 'продовжити',
        'приемам', 'съгласен', 'разреши', 'разбрах',
    ],
    close: [
        'close', 'dismiss', 'no thanks', 'not now', 'zavřít', 'zavrieť', 'zatvoriť', 'schließen', 'zamknij', 'cerrar', 'fechar',
        'fermer', 'chiudi', 'sluiten', 'bezárás', 'închide', 'stäng', 'luk', 'lukk', 'sulje', 'sulge', 'aizvērt', 'uždaryti',
        'zatvori', 'zapri', 'κλείσιμο', 'kapat', 'tutup', 'закрыть', 'закрити', 'затвори',
    ],
    decline: [
        'reject', 'decline', 'deny', 'refuse', 'odmítnout', 'odmietnuť', 'ablehnen', 'odrzuć', 'odrzucam', 'rechazar', 'rejeitar', 'refuser',
        'rifiuta', 'weigeren', 'elutasítom', 'elutasítás', 'refuz', 'avvisa', 'afvis', 'avvis', 'hylkää', 'keeldu', 'noraidīt',
        'atmesti', 'odbij', 'zavrni', 'tolak', 'отклонить', 'відхилити', 'отказвам',
    ],
    // Of two ways to agree the one that says «all»: some shops load their pictures only then.
    all: [
        'all', 'alle', 'alles', 'vše', 'všechny', 'všetky', 'všetko', 'wszystkie', 'wszystko', 'todas', 'todos', 'todo', 'tout', 'tous',
        'toutes', 'tutti', 'tutte', 'összes', 'toate', 'alla', 'kaikki', 'kõik', 'visus', 'visas', 'viss', 'sve', 'vse', 'semua',
        'все', 'всё', 'всі', 'усі', 'всички',
    ],
};
// What the same button is called in the shop's code, where most languages write English.
const WALL_NAMES = {
    agree: '(?:^|[^a-z])(?:accept|agree|allow|allowall|confirm|optin)(?:[^a-z]|$)',
    close: 'close|dismiss|✕|×',
    decline: '(?:^|[^a-z])(?:reject|decline|deny|refuse)(?:[^a-z]|$)',
};
// A window that speaks of this is a consent window, wherever on the screen it stands.
const CONSENT_WORDS = 'cookie|consent|gdpr|dsgvo|privacy|datenschutz|privatsph|soukrom|súkrom|privacidad|confidentialit|prywatno|ciastecz'
    + '|süti|adatvéd|confidențial|evästei|küpsis|sīkdat|slapuk|kolačić|piškot|çerez|куки|кукі|конфиденц|конфіденц|приватн|персональн|бисквитк';

// Runs in the page over the elements that could be a wall, those of open shadow roots included. Says what is in
// front of the page and marks the one button to press next.
const readWallInPage = (elements, { words, names, consent, mark }) => {
    const spoken = (control) => `${control.innerText || ''} ${control.value || ''} ${control.getAttribute('aria-label') || ''}`.trim().toLowerCase();
    const called = (control) => `${control.id} ${control.getAttribute('class') || ''} ${control.getAttribute('aria-label') || ''} ${control.innerText || ''}`
        .replace(/([a-z])([A-Z])/g, '$1 $2').toLowerCase();
    const says = (text, list) => text !== '' && text.length <= 60 && list.some((word) => new RegExp(
        // Whole words: "Cookie settings" is not «ok».
        `(?:^|[^\\p{L}])${word.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}(?:[^\\p{L}]|$)`, 'u',
    ).test(text));
    const drawn = (element) => {
        const style = getComputedStyle(element);
        const box = element.getBoundingClientRect();

        return style.visibility !== 'hidden' && style.display !== 'none' && Number.parseFloat(style.opacity || '1') > 0.05 && box.width > 4 && box.height > 4;
    };
    const onScreen = (element) => {
        const box = element.getBoundingClientRect();

        return Math.min(box.right, innerWidth) - Math.max(box.left, 0) > 4 && Math.min(box.bottom, innerHeight) - Math.max(box.top, 0) > 4;
    };
    // What a press at a point of the screen would meet. A layer that lets presses through and a menu parked beside
    // the screen are met nowhere.
    const metAt = (x, y) => {
        let at = document.elementFromPoint(x, y);
        for (let inner = at?.shadowRoot?.elementFromPoint(x, y); inner && inner !== at; inner = at.shadowRoot?.elementFromPoint(x, y)) at = inner;

        return at;
    };
    const met = [0.25, 0.5, 0.75].flatMap((x) => [0.25, 0.5, 0.75].map((y) => metAt(innerWidth * x, innerHeight * y)));
    const holds = (element, node) => {
        for (let at = node; at; at = at.parentNode || at.host) if (at === element) return true;

        return false;
    };
    const inFront = (element) => {
        const hits = met.map((node) => node !== null && holds(element, node));

        return hits[4] || hits.filter(Boolean).length >= 3;
    };
    const onTop = (element) => {
        const box = element.getBoundingClientRect();

        return holds(element, metAt((Math.max(box.left, 0) + Math.min(box.right, innerWidth)) / 2, (Math.max(box.top, 0) + Math.min(box.bottom, innerHeight)) / 2));
    };
    const overThePage = (element) => (getComputedStyle(element).position === 'fixed'
        || element.matches('dialog[open],[role=dialog],[aria-modal=true]')) && drawn(element) && onScreen(element);
    // The gallery viewer is a dialog too: what holds a photograph is the content, never the obstacle. A logo is not
    // a photograph, and a window that asks for an e-mail address is a subscription whatever picture it carries.
    const holdsPhotograph = (element) => !element.querySelector('input[type=email]')
        && [...element.querySelectorAll('img,picture,source')].some((media) => {
            const bounds = media.getBoundingClientRect?.() || { width: 0, height: 0 };

            return Math.min(bounds.width, bounds.height) >= 180;
        });
    const aboutConsent = (element) => new RegExp(consent, 'i').test(element.innerText || '');
    // A link to another page is not a button, whatever it says.
    const leadsAway = (link) => link.matches('a[href]') && link.protocol !== 'javascript:'
        && (link.origin !== location.origin || link.pathname !== location.pathname);
    const buttons = (element) => [...element.querySelectorAll('button,a,input[type=button],input[type=submit],[role=button]')]
        .filter((control) => !leadsAway(control));
    // Some shops build the button of a plain block, and the pointer over it is all that says so.
    const blocks = (element) => [...element.querySelectorAll('div,span,p')].filter((block) => getComputedStyle(block).cursor === 'pointer'
        && getComputedStyle(block.parentElement).cursor !== 'pointer');
    // The button that takes a window away: a consent window is agreed to, any other is closed. A tab that is called
    // «Consent» is not a button, and one lower in the window is as good as one in sight.
    const way = (element) => {
        const asks = aboutConsent(element);
        for (const built of [buttons, blocks]) {
            const controls = built(element)
                .filter((control) => !control.matches('[role=tab]') && !control.hasAttribute(`${mark}-pressed`) && drawn(control))
                .sort((left, right) => Number(onScreen(right)) - Number(onScreen(left)));
            for (const kind of asks ? ['agree', 'close', 'decline'] : ['close', 'agree', 'decline']) {
                const able = controls.filter((control) => says(spoken(control), words[kind])
                    || ((asks || kind === 'close') && new RegExp(names[kind]).test(called(control))));
                if (able.length > 0) return able.find((control) => says(spoken(control), words.all)) || able[0];
            }
        }

        return undefined;
    };
    const name = (element) => (element.id ? `#${element.id}` : (element.getAttribute('class') || '').trim().split(/\s+/)[0] || 'overlay').slice(0, 60);

    // An application drawn in a fixed box is the page itself.
    const windows = elements.filter(overThePage).filter((element) => !holdsPhotograph(element) && element.querySelector('main') === null);
    const walls = windows.filter(inFront);
    // Consent is given wherever on the screen it is asked for: a strip along the bottom covers no picture, but the
    // viewer a recipe opens has its dots and thumbnails under it. One press each - a strip that stays is no wall.
    const strips = windows.filter((element) => !walls.includes(element) && aboutConsent(element) && !element.querySelector(`[${mark}-pressed]`));
    for (const wall of [...walls, ...strips]) {
        // A backdrop has no button of its own: the window it belongs to is another element, drawn above it. What it
        // covers as well - the shop's header, a parked basket - is not.
        const control = way(wall) || (walls.includes(wall) ? windows : []).filter((element) => element !== wall && onTop(element))
            .sort((left, right) => Number(aboutConsent(right)) - Number(aboutConsent(left))).map(way).find(Boolean);

        if (control) {
            control.setAttribute(`${mark}-control`, '1');

            return { walls: walls.map(name), found: { label: (control.innerText || control.getAttribute('aria-label') || control.value || '').trim().slice(0, 60), overlay: name(wall) } };
        }
    }

    return { walls: walls.map(name), found: null };
};

export const clearBlockingOverlays = async (target) => {
    const mark = 'data-ningredy-wall';
    const dismissed = [];
    // Playwright's locators pierce open shadow roots; document.querySelectorAll missed the consent widgets there, and
    // the next press of the gallery hit the wall.
    const read = () => target.locator('div,section,aside,form,article,dialog,[role=dialog],[aria-modal=true]')
        .evaluateAll(readWallInPage, { words: WALL_WORDS, names: WALL_NAMES, consent: CONSENT_WORDS, mark }).catch(() => ({ walls: [], found: null }));
    let seen = await read();

    for (let pass = 0; pass < 4 && seen.found; pass++) {
        const control = target.locator(`[${mark}-control="1"]`).first();
        // A real click, not a synthetic one: consent frameworks routinely listen for trusted events and ignore others.
        const clicked = await control.click({ timeout: 2_000 }).then(() => true).catch(() => false);
        await target.locator(`[${mark}-control]`).evaluateAll((elements, { mark: name, pass: at }) => elements.forEach((element) => {
            element.removeAttribute(`${name}-control`);
            // Not pressed twice: when the wall stays, the next look takes another way.
            element.setAttribute(`${name}-pressed`, String(at));
        }), { mark, pass }).catch(() => {});
        // Most walls fade away; one still fading is not a second wall.
        if (clicked) {
            dismissed.push(seen.found);
            await target.locator(`[${mark}-pressed="${pass}"]`).first().waitFor({ state: 'hidden', timeout: 2_500 }).catch(() => {});
        }
        await target.waitForLoadState('domcontentloaded', { timeout: 8_000 }).catch(() => {});
        seen = await read();
    }

    // Said, not hidden: the agent would otherwise plan a recipe for a page it cannot see.
    return { dismissed, still_blocking: [...new Set(seen.walls)].slice(0, 3) };
};
