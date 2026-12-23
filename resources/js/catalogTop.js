// What stands at the top of the catalog's page (decision of 2026-12-23).

/**
 * The one step back a phone shows in place of the whole path. The words of a search are the last step of the path: from
 * an answer it leads to what was searched. From a kind it leads to the shelf it stands on, from a top kind to the whole
 * catalog, from the catalog to the start page.
 *
 * @param {Array<{slug: string}>} trail the path from the top category to the page's own, itself last
 * @param {string} words what the shown list was searched for
 * @returns {{to: 'home'|'catalog'|'category', href: string, category: object|null}}
 */
export function stepBack(trail = [], words = '') {
    const searched = words.trim() !== '';
    if (!searched && trail.length === 0) return { to: 'home', href: '/', category: null };
    const category = trail.at(searched ? -1 : -2) || null;

    return category
        ? { to: 'category', href: `/catalog?${new URLSearchParams({ category: category.slug })}`, category }
        : { to: 'catalog', href: '/catalog', category: null };
}

/** The page's heading: a list that answers a search says what was asked, any other what it holds. */
export function pageHeading(words, searchLabel, name) {
    const asked = String(words ?? '').trim();

    return asked ? `${searchLabel}: ${asked}` : name;
}
