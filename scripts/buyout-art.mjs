// Draws the still pictures of the buyout page (public/vykup/art/) from the scenes its line draws (resources/buyout/scenes.js):
// they stand in for the line where scripts are off, and one of them is on the page's 404.
//
// Usage: node scripts/buyout-art.mjs     after a scene was changed
import { writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { CHALK, glance, GLOW, INK, PLATE, pointsOf, SCENES, TEXT } from '../resources/buyout/scenes.js';

const folder = fileURLToPath(new URL('../public/vykup/art/', import.meta.url));
const round = (value) => Math.round(value * 10) / 10;

export function picture(name) {
    const scene = pointsOf(SCENES[name]);
    const [width, height] = scene.box;
    const small = width < 200;
    // Room for the stroke and for the flat fields, which lie a little aside of it: top, right, bottom, left.
    const [top, right, bottom, left] = small ? [0, 6, 0, 2] : name === 'lost' ? [0, 20, 0, 12] : [12, 22, 12, 12];
    const aside = small ? 4 : 7;
    const flat = (scene.fills || []).map(([, colour, corners]) => {
        const points = corners.split(' ').map((point) => point.split(',').map((value) => round(+value + aside)).join(' '));

        return [colour, `M${points.join('L')}z`];
    });
    const lit = flat.filter(([colour]) => colour !== PLATE);
    const fields = (list) => list.map(([colour, shape]) => `<path fill="${colour}" d="${shape}"/>`).join('');
    const word = scene.word
        ? `<text x="${scene.word[2]}" y="${scene.word[3]}" font-family="Onest,Arial,sans-serif" font-weight="700" font-size="${scene.word[4]}" text-anchor="middle" fill="${TEXT}">${scene.word[1]}</text>`
        : '';
    const wide = small ? 2.6 : 3.4;
    // As on the canvas: chalk with its glow on the dark, and ink where the line runs over something lit.
    const defs = `<defs><path id="l" d="M${scene.points.map((point) => point.map(round).join(' ')).join('L')}"/><clipPath id="f"><path d="${lit.map(([, shape]) => shape).join('')}"/></clipPath></defs>`;
    const glow = GLOW.map(([times, faint]) => `<use href="#l" stroke="${CHALK}" stroke-width="${round(wide * times)}" stroke-opacity="${faint}"/>`).reverse().join('');
    const chalk = `${glow}<use href="#l" stroke="${CHALK}" stroke-width="${wide}"/>`;
    const ink = `<g clip-path="url(#f)"><use href="#l" stroke="${INK}" stroke-width="${wide}"/></g>`;
    // The first of the outlines the line draws on the laptop's screen stands there, in the lit field between its edge and the frame.
    const outline = scene.glance ? glance(scene.glance, [108 + aside, 40 + aside, 452, 270], 1).map((points) => `M${points.map((point) => point.map(round).join(' ')).join('L')}`).join('') : '';
    const shown = outline ? `<path d="${outline}" stroke="${INK}" stroke-width="${wide}"/>` : '';
    const drawn = `${defs}${fields(flat.filter(([colour]) => colour === PLATE))}<g fill="none" stroke-linecap="round" stroke-linejoin="round">${chalk}</g>${fields(lit)}${word}<g fill="none" stroke-linecap="round" stroke-linejoin="round">${ink}${shown}</g>`;

    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="${-left} ${-top} ${width + right + left} ${height + bottom + top}">${scene.tilt ? `<g transform="rotate(${scene.tilt} ${width / 2} ${height / 2})">${drawn}</g>` : drawn}</svg>\n`;
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
    Object.keys(SCENES).forEach((name) => writeFileSync(`${folder}${name}.svg`, picture(name)));
}
