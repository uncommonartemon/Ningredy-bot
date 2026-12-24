// The photo of the card a visitor pressed, for the page it leads to (decision of 2026-12-24). The card shows a small copy
// and the gallery asks for the original, so without this the photo would fly from the card onto an empty frame: the copy
// that is on the screen already stands there until the original has come.

/** A press older than this belongs to something else: a later Enter in the search, say. */
export const FRESH = 5000;

let pressed;

/** Remembers what the card's `<img>` shows; a picture that has not arrived shows nothing to hand over. */
export const rememberPhoto = (image, at = performance.now()) => {
    pressed = image?.complete && image.naturalWidth > 0 ? { original: image.getAttribute('src'), shown: image.currentSrc, at } : undefined;
};

/** The address the pressed card showed this very photo by, or null. */
export const shownOnCard = (original, now = performance.now()) => (pressed && pressed.original === original && now - pressed.at < FRESH ? pressed.shown : null);
