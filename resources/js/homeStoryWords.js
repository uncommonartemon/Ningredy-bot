import { capital, listed } from './i18n.js';

// The words below the first screen that depend on what the catalog holds, as homeWords.js has the first screen's. A file of
// its own: what the first screen and this part shared would be built into the first screen's file, and that file would
// lose the name the page's head finds it by (StorefrontBuildAddressesTest).

/**
 * The three big lines under the first screen: a choice between new and not new while there is one, else what every
 * offer states. The second line says «used» while the shop has used goods, else the condition most of the others are in.
 */
export const bigWords = (t, conditions) => {
    const others = conditions.filter(({ key }) => key !== 'new').sort((a, b) => b.count - a.count).map(({ key }) => key);
    if (!others.length || others.length === conditions.length) return t('home.facts', []);

    return [t('home.choice.first'), t(`home.choice.or.${others.includes('used') ? 'used' : others[0]}`), t('home.choice.last')];
};

/** How to buy, in sentences. The last one, to send the cart, stands only when the shop has set a way to be written to: a phone number takes no cart. */
export const howToBuy = (t, shop) => [t('home.manifesto'), shop?.channels?.some(({ kind }) => kind !== 'phone') ? t('home.manifestoSend') : ''].filter(Boolean).join(' ');

/**
 * A way's heading, text and link. It names only what is behind its link: the conditions, or the goods, the server found
 * there. The way to what is not new is named after the most numerous condition in it.
 */
export const wayWords = (t, { key, conditions = [], goods = [] }) => {
    const words = (from, names) => listed(names.map((name) => t(`${from}.${name}`)), t(`home.ways.${key}.and`));
    if (key === 'not_new') {
        return {
            word: capital(t(`home.conditions.${conditions[0]}`)),
            text: t('home.ways.not_new.text').replace('{goods}', capital(words('home.conditions', conditions))),
            link: t(`home.ways.not_new.link.${conditions[0]}`),
        };
    }
    // The Ukrainian «й» stands after a vowel only: «процесори й відеокарти», but «пам’ять і процесори».
    const named = words(`home.ways.${key}.goods`, goods).replace(/(?<![аеєиіїоуюя]) й /, ' і ');
    const text = key === 'parts' ? [named && `${capital(named)}.`, t('home.ways.parts.text')].filter(Boolean).join(' ')
        // «Other electronics» is said beside something.
        : goods.some((name) => name !== 'other') ? t('home.ways.new.text').replace('{goods}', named) : t('home.ways.new.alone');

    return { word: t(`home.ways.${key}.word`), text, link: t(`home.ways.${key}.link`) };
};
