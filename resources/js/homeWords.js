// The words of the start page that depend on what the catalog holds: it names a condition only while an offer on the
// site is in it. The conditions come from the server (App\Services\Catalog\OfferFacts), each with its count, in the
// catalog's own order; `t` is the dictionary's reader. The title and the line are said by the server too, for a reader
// that does not run the page (StorefrontHead): StorefrontHeadTest and home-words.test.mjs read one list of examples.
import { capital, listed } from './i18n.js';

export const conditionNames = (t, conditions) => listed(conditions.map(({ key }) => t(`home.conditions.${key}`)), t('home.and'));

/**
 * What the shop sells, in the heading: laptops and components where the catalog holds both, else what it does hold.
 * @param {string[]} goods of 'laptop', 'component' and 'other', in this order (App\Services\Catalog\HomeGoods)
 */
export const goodsTitle = (t, goods) => (goods.includes('laptop') && goods.includes('component') ? t('home.title') : t(`home.titles.${goods.join('_') || 'other'}`));

/** As many parts as the page's title names, the laptops beside them: `TITLED` in StorefrontHead. */
const TITLED = 3;

/**
 * «Paměti, SSD, procesory a notebooky»: the parts the shop has most of, then the laptops while it has any. A catalog with none
 * of the parts the page has words for is named by its sorts of goods.
 * @param {string[]} words the kinds with the most products, by the keys of `home.sorts`, the largest first
 */
export const sellsTitle = (t, goods, words) => {
    const parts = words.filter((word) => word !== 'laptop').slice(0, TITLED);
    if (!parts.length) return goodsTitle(t, goods);

    return capital(listed([...parts, ...(words.includes('laptop') ? ['laptop'] : [])].map((word) => t(`home.sorts.${word}`)), t('home.sortsAnd')));
};

/** The conditions a title names: an opened box is left to the description where there are new and used goods. */
export const titled = (conditions) => (['new', 'used'].every((key) => conditions.some((condition) => condition.key === key))
    ? conditions.filter(({ key }) => key !== 'open_box') : conditions);

/** «Paměti, SSD, procesory a notebooky: nové i použité»: the page's title. */
export const homeTitle = (t, goods, words, conditions) => [sellsTitle(t, goods, words), conditionNames(t, titled(conditions))].filter(Boolean).join(': ');

/** «Nové, rozbalené i použité.»: the line under the heading; nothing while the catalog is empty. */
export const conditionsLine = (t, conditions) => (conditions.length ? `${capital(conditionNames(t, conditions))}.` : '');
