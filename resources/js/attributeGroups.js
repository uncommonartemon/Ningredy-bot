const order = (value) => Number.isFinite(Number(value)) ? Number(value) : 0;
const compareText = (left, right) => {
    const a = Array.from(String(left ?? ''), (character) => character.codePointAt(0));
    const b = Array.from(String(right ?? ''), (character) => character.codePointAt(0));
    for (let index = 0; index < Math.min(a.length, b.length); index++) {
        if (a[index] !== b[index]) return a[index] - b[index];
    }
    return a.length - b.length;
};
const compareAttributes = (left, right) => order(left.sort_order) - order(right.sort_order)
    || compareText(left.key, right.key);
const compareGroups = (left, right) => order(left.group.sort_order) - order(right.group.sort_order)
    || compareText(String(left.group.name).toLowerCase(), String(right.group.name).toLowerCase())
    || order(left.group.id) - order(right.group.id);

// Groups are presentation metadata, never an additional filter or a recursive
// hierarchy. Preserve the server's regular order for attributes without a group.
export const groupAttributeBlocks = (attributes = []) => {
    const groups = new Map();
    const ungrouped = [];
    for (const attribute of attributes) {
        const group = attribute.group;
        if (group?.id === null || group?.id === undefined || !String(group.name ?? '').trim()) {
            ungrouped.push(attribute);
            continue;
        }
        const key = String(group.id);
        if (!groups.has(key)) groups.set(key, { key: `group-${key}`, group, attributes: [] });
        groups.get(key).attributes.push(attribute);
    }
    const blocks = [...groups.values()].sort(compareGroups).map((block) => ({
        ...block, attributes: [...block.attributes].sort(compareAttributes),
    }));
    if (ungrouped.length) blocks.push({ key: 'ungrouped', group: null, attributes: ungrouped });
    return blocks;
};

export const orderedAttributes = (attributes = []) => groupAttributeBlocks(attributes).flatMap((block) => block.attributes);

// The catalog's filter sections in the order the server gave them (a category's form first).
// A group highlighted in the filters gathers its characteristics into one block, standing where
// the first of them stands; every other characteristic is a block of its own.
export const filterBlocks = (attributes = []) => {
    const blocks = [];
    const byGroup = new Map();
    for (const attribute of attributes) {
        const group = attribute.group;
        const highlighted = group?.highlight_in_filters && group.id !== null && group.id !== undefined && String(group.name ?? '').trim();
        if (!highlighted) {
            blocks.push({ key: `attribute-${attribute.key}`, group: null, attributes: [attribute] });
            continue;
        }
        const key = String(group.id);
        if (!byGroup.has(key)) {
            const block = { key: `group-${key}`, group, attributes: [] };
            byGroup.set(key, block);
            blocks.push(block);
        }
        byGroup.get(key).attributes.push(attribute);
    }
    return blocks;
};

// A catalog card shows the characteristics chosen for it first, in their order; the
// rest follow in the usual order, so a card is never left short by a missing key.
export const cardAttributes = (attributes = [], keys = []) => {
    const position = new Map(keys.map((key, index) => [key, index]));
    const ordered = orderedAttributes(attributes);
    const chosen = ordered.filter((attribute) => position.has(attribute.key))
        .sort((left, right) => position.get(left.key) - position.get(right.key));

    return [...chosen, ...ordered.filter((attribute) => !position.has(attribute.key))];
};

// As many characteristics as a catalog card shows.
const CARD = 4;

// Where a characteristic stands in the form of its kind of goods; one the form does not name stands after them all.
const formPlace = (form) => {
    const position = new Map(form.map((key, index) => [key, index]));

    return (attribute) => position.get(attribute.key) ?? form.length;
};

/**
 * What matters first about a thing, beside its price (decision of 2026-12-23): what its card says, in the card's order,
 * then the next characteristics of its kind's form. A thing whose card and form say too little is filled up to the
 * card's four in the usual order. The block is never the whole list: the same rows would stand right below it.
 * @param {object[]} attributes as the page lists them
 * @param {{card?: string[], form?: string[]}} keys what the card and the form name, in their orders
 * @param {number} most how many there is room for
 */
export const importantAttributes = (attributes = [], { card = [], form = [] } = {}, most = 8) => {
    const byKey = new Map(attributes.map((attribute) => [attribute.key, attribute]));
    const named = [...new Set([...card, ...form])].map((key) => byKey.get(key)).filter(Boolean);
    const chosen = named.length >= CARD ? named : [...new Set([...named, ...orderedAttributes(attributes)])].slice(0, CARD);
    if (attributes.length <= CARD) return [];
    // Two stand side by side: an odd one would leave a hole.
    const room = Math.min(most, attributes.length - 1, chosen.length);

    return chosen.slice(0, room - (room % 2));
};
const plain = (text) => String(text ?? '').toLowerCase().replace(/[^\p{L}\p{N}]+/gu, ' ').trim();

/**
 * The page's whole list of characteristics (decision of 2026-12-23): the group whose characteristic comes first in the
 * form of the kind goes first, and so do the rows in it; what the form does not name keeps the usual order. A group of
 * one row whose heading only repeats that row's name gets no heading: such rows are gathered at the end, with those that
 * have no group, in one block marked `rest`.
 * @param {object[]} attributes
 * @param {string[]} form the keys of the kind's form, in its order
 * @param {{heading: (group: object) => string, label: (attribute: object) => string}} words as the visitor reads them
 */
export const specificationBlocks = (attributes = [], form = [], { heading, label }) => {
    const place = formPlace(form);
    // The sort is stable: rows and groups the form does not tell apart stay as they stood.
    const inForm = (rows) => [...rows].sort((left, right) => place(left) - place(right));
    const blocks = [];
    const rest = [];
    for (const block of groupAttributeBlocks(attributes)) {
        const repeats = block.group && block.attributes.length === 1 && plain(heading(block.group)) === plain(label(block.attributes[0]));
        if (!block.group || repeats) rest.push(...block.attributes);
        else blocks.push({ ...block, attributes: inForm(block.attributes) });
    }
    blocks.sort((left, right) => place(left.attributes[0]) - place(right.attributes[0]));
    if (rest.length) blocks.push({ key: 'rest', group: null, rest: true, attributes: inForm(rest) });

    return blocks;
};

/**
 * What a single offer is called, when its name says something: not for the base configuration, and not when it only
 * repeats the colour the page says already, in the stored words or in the visitor's.
 * @param {?{is_base_configuration?: boolean, name?: ?string, color?: ?string}} offer
 * @param {{name: ?string, color: ?string}} read the two as the visitor reads them
 */
export const tellingName = (offer, read) => {
    if (!offer || offer.is_base_configuration || !plain(read.name)) return null;
    const repeats = plain(offer.name) === plain(offer.color) || plain(read.name) === plain(read.color);

    return repeats ? null : read.name;
};
