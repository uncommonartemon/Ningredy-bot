// The arithmetic of the start page's product plates under a mouse: how a plate leans and how its
// price counts itself again. Kept apart from the page so it can be checked without a browser.

/** The most a plate ever leans, in degrees. */
export const LEAN_LIMIT = 3;

/**
 * One step of a plate's lean (decision of 2026-12-02, in place of the swinging tag of 2026-11-30):
 * the pointer's movement leans the plate the way it goes, and the plate comes back to rest in one
 * move. The spring is damped past the point where it could swing, so it never crosses to the other
 * side by itself.
 * @param {{angle: number, velocity: number}} state degrees and degrees per second
 * @param {number} push what the pointer added since the last step
 * @param {number} seconds the length of the step
 * @returns {{angle: number, velocity: number}}
 */
export function swayStep(state, push, seconds, stiffness = 60, damping = 19) {
    const velocity = state.velocity + push + (-stiffness * state.angle - damping * state.velocity) * seconds;
    const angle = Math.max(-LEAN_LIMIT, Math.min(LEAN_LIMIT, state.angle + velocity * seconds));

    return { angle, velocity: Math.abs(angle) === LEAN_LIMIT ? 0 : velocity };
}

/**
 * A price on its way back to itself: the digits not yet settled are any digits, everything else
 * (spaces, the currency) stands as written.
 * @param {string} text the price as it reads
 * @param {number} settled the share already settled, from 0 to 1, left to right
 * @param {() => number} random
 */
export function recounted(text, settled, random = Math.random) {
    const from = Math.floor(text.length * Math.max(0, Math.min(1, settled)));

    return [...text].map((character, index) => (index >= from && /\d/.test(character) ? String(Math.floor(random() * 10)) : character)).join('');
}
