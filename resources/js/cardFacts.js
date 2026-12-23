import { cardAttributes } from './attributeGroups.js';

// The facts of the catalog's cards, made to be compared (decision of 2026-12-23). Which facts a card shows is the shop's
// choice and the server's answer; here is decided only where each one stands.
export const PLACES = 4;
const SHORTEST_NAME = 10;
const LONGEST_NAME = 28;

/**
 * Equal facts of one kind of goods stand in the same place on every card: the first card to name a fact gives it its
 * place, a later card puts there what it knows of it and leaves the place empty when it knows nothing. Read in the order
 * of the list, so a portion joining at its end never moves the facts of the cards already on the page.
 *
 * @param {Array<{id: number, category?: {slug?: string}, attributes?: object[], card_keys?: string[]}>} products
 * @returns {Map<number, Array<object|null>>} product id => its facts by place, null for an empty one
 */
export function factPlaces(products = []) {
    const kinds = new Map();
    const placed = new Map();
    for (const product of products) {
        const kind = product.category?.slug || '';
        if (!kinds.has(kind)) kinds.set(kind, new Map());
        const known = kinds.get(kind);
        const places = Array(PLACES).fill(null);
        const waiting = [];
        for (const fact of cardAttributes(product.attributes || [], product.card_keys || []).slice(0, PLACES)) {
            const place = known.get(fact.key);
            if (place !== undefined && places[place] === null) places[place] = fact;
            else waiting.push(fact);
        }
        for (const fact of waiting) {
            const place = places.indexOf(null);
            places[place] = fact;
            if (!known.has(fact.key)) known.set(fact.key, place);
        }
        placed.set(product.id, places);
    }

    return placed;
}

/**
 * How long the names of one kind's facts are, in characters: the list view gives them one width, so that their values
 * stand under each other, and two names that differ only in their last word (reading speed, writing speed) are both
 * read to the end. A name longer than any reasonable column does not set the width for the others.
 *
 * @param {Map<number, Array<object|null>>} placed what factPlaces() answered for these products
 * @param {(fact: object) => string} nameOf the name in the visitor's language
 * @returns {Map<string, number>} kind => characters
 */
export function nameLengths(products, placed, nameOf) {
    const lengths = new Map();
    for (const product of products) {
        const kind = product.category?.slug || '';
        const names = (placed.get(product.id) || []).filter(Boolean).map((fact) => String(nameOf(fact) ?? '').length);
        lengths.set(kind, Math.min(LONGEST_NAME, Math.max(lengths.get(kind) ?? SHORTEST_NAME, ...names)));
    }

    return lengths;
}

// About as many characters as the two lines of a 390 px phone's row hold. One line was used up by a laptop's processor
// and graphics before its memory and storage were said.
const LINE = 88;

/**
 * The same facts as the two lines of a phone's list: the values only. When they do not fit, the notes in brackets go
 * first, so that the last fact is not the one that pays for them; the whole of it stands on the product's page.
 *
 * @param {string[]} values
 */
export function factsLine(values, room = LINE) {
    const said = values.map((value) => String(value ?? '').trim()).filter(Boolean);
    const whole = said.join(' · ');

    return whole.length <= room ? whole : said.map((value) => value.replace(/\s*\([^()]*\)/g, '').trim() || value).join(' · ');
}
