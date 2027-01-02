// The words below the first screen that depend on what the catalog and the shop's settings hold, as homeWords.js has the
// first screen's. A file of its own: what the first screen and this part shared would be built into the first screen's
// file, and that file would lose the name the page's head finds it by (StorefrontBuildAddressesTest).

/**
 * The big lines over the pairs, three or, where a condition is named by several words, four: the two sides of the first pair,
 * the newer one first (decision of 2026-12-31). Without a pair a choice between new and not new while there is one, else what
 * every offer states. The second line says «used» while the shop has used goods, else the condition most of the others are in.
 */
export const compareWords = (t, conditions, pairs = []) => {
    if (pairs.length) {
        const [newer, older] = pairs[0].offers.map(({ condition }) => condition);

        return [t(newer === 'new' ? 'home.choice.first' : 'home.choice.opened'), t(`home.choice.or.${older}`), t('home.choice.compare')].flat();
    }
    const others = conditions.filter(({ key }) => key !== 'new').sort((a, b) => b.count - a.count).map(({ key }) => key);
    if (!others.length || others.length === conditions.length) return t('home.facts', []);

    return [t('home.choice.first'), t(`home.choice.or.${others.includes('used') ? 'used' : others[0]}`), t('home.choice.last')].flat();
};

/** The sentence under them: one for every pair, of what is seen there and of nothing else (decision of 2026-12-30). */
export const compareLead = (t, pairs = []) => t(pairs.length ? 'home.pairs.lead' : 'home.lead');

/**
 * The sentence over the doors asks: a laptop or a desktop, DDR4 or DDR5, which size, which socket. It stands where there are
 * doors to all of it, else the sentence every catalog can say.
 */
export const doorsLead = (t, kinds) => {
    const memory = kinds.filter(({ by }) => by === 'memory').flatMap(({ doors }) => doors);
    const asked = ['laptop', 'desktop'].every((at) => memory.some(({ place }) => place === at))
        && ['DDR4', 'DDR5'].every((type) => memory.some(({ values }) => values.at(-1).label === type))
        && ['size', 'socket'].every((by) => kinds.some((kind) => kind.by === by));

    return t(asked ? 'home.doors.lead' : 'home.lead');
};

/**
 * The big lines over the conditions speak of used goods: while the shop has none, the words of the conditions stand alone.
 */
export const statesWords = (t, conditions) => (conditions.some(({ key }) => key === 'used') ? t('home.states.words', []) : []);

/** What the page calls a kind over its doors and on them: a drive by the word on its box, every other kind as the shop does. */
export const kindCalled = ({ word }, name) => (word === 'ssd' ? 'SSD' : name);

/**
 * The names of a kind's doors, by what the kind is chosen by (App\Services\Catalog\HomeDoors): «Paměti do notebooku, DDR4»,
 * «SSD M.2 2280», «Procesory, patice 1700». A module whose place is not known is named by its format as the catalog writes it.
 * @param {object} kind
 * @param {string} name the kind's name
 * @param {(value: object) => string} read a value in the visitor's language
 */
export const doorNames = (t, { by, word, doors }, name, read) => {
    const called = kindCalled({ word }, name);
    const fill = (text, values) => Object.entries(values).reduce((line, [key, value]) => line.replace(`{${key}}`, () => value), text);

    return doors.map(({ place, values }) => {
        const written = values.map(read);

        return by === 'memory' ? fill(t(`home.doors.${place ?? 'other'}`), { value: written.at(-1), format: written[0] }) : fill(t(`home.doors.${by}`), { kind: called, value: written[0] });
    });
};

/**
 * Who sells, in one sentence of what the shop filled in. Nothing until the seller is named and can be reached: a name alone
 * answers nobody.
 * @param {object|null} shop the contacts every page is given (App\Services\Catalog\ShopContacts)
 */
export const sellerLine = (t, shop) => {
    if (!shop?.legal?.name || !shop.channels?.length) return '';
    const id = shop.legal.company_id;

    return `${[shop.legal.name, id && t('home.seller.company').replace('{id}', () => id), shop.address].filter(Boolean).join(', ').replace(/\.$/, '')}.`;
};

/** Whether a cart can be sent to the shop: a phone number takes none. */
export const takesCart = (shop) => Boolean(shop?.channels?.some(({ kind }) => kind !== 'phone'));

/** A range of prices with the currency once: «do 3 200 Kč», «3 200–9 100 Kč», «od 9 100 Kč». */
export const rangeName = (t, { min, max }, price, number) => {
    if (min === null) return `${t('to')} ${price(max)}`;
    if (max === null) return `${t('from')} ${price(min)}`;

    return `${number(min)}–${price(max)}`;
};
