// Small copies of the products' photos (decision of 2026-12-24). The server names the copies there are, each with its
// width, and the original last (`image_set`, App\Services\Photos\SmallPhotos); nothing here puts an address together.

/** The `srcset` of a card's photo; undefined when there is only the original, and `src` alone is asked for. */
export const photoSet = (item) => (item?.image_set?.length ? item.image_set.map(({ url, width }) => `${url} ${width}w`).join(', ') : undefined);

/**
 * The photo for a row or a small window, drawn at most some 200 px wide: the smallest copy is enough there. A copy that does
 * not load says nothing of the photo itself: with its address among the `failed` ones the answer is the original, and
 * nothing once that has failed too.
 */
export const rowPhoto = (item, failed = []) => [item?.image_set?.[0]?.url, item?.image].find((address) => address && !failed.includes(address)) || null;

/**
 * How wide the photo is drawn on a card, the padding inside its place left out. Measured in the page (2026-12-24) in the
 * catalog and among the others on a product's page, at window widths from 320 to 2560 px; where the two differ, the wider
 * one. Two in a row, a card keeps growing while its photo does not: it is at most 192 px high, and only a photo over twice
 * as wide as high would fill more than 400. Change the grid or the padding in app.css and measure again.
 */
export const PHOTO_SIZES = {
    grid: '(max-width: 699px) 100px, (max-width: 1199px) min(50vw - 81px, 400px), (max-width: 1699px) 339px, 304px',
    list: '(max-width: 600px) 70px, 122px',
};

/** The same for the large photo on the start page's stage, measured in the page on 2026-12-27; its two others are rows. */
export const LEAD_SIZES = '(max-width: 600px) 160px, (max-width: 1023px) 240px, 480px';
