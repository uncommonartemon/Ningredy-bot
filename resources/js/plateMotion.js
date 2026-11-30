// The arithmetic of the start page's product plates under a mouse: how a plate sways and how its
// price counts itself again. Kept apart from the page so it can be checked without a browser.

/**
 * One step of a plate's sway: a spring that pulls it back to rest and loses its swing on the way.
 * @param {{angle: number, velocity: number}} state degrees and degrees per second
 * @param {number} push what the pointer added since the last step
 * @param {number} seconds the length of the step
 * @returns {{angle: number, velocity: number}}
 */
export function swayStep(state, push, seconds, stiffness = 46, damping = 6.5) {
    const velocity = state.velocity + push + (-stiffness * state.angle - damping * state.velocity) * seconds;
    const angle = Math.max(-6, Math.min(6, state.angle + velocity * seconds));

    return { angle, velocity: Math.abs(angle) === 6 ? 0 : velocity };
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
