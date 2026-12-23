// Draws the still pictures of the buyout page (public/vykup/art/) from the scenes its line draws (resources/buyout/scenes.js):
// they stand in for the line where scripts are off, and one of them is on the page's 404.
//
// Usage: node scripts/buyout-art.mjs     after a scene was changed
import { writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { INK, pointsOf, SCENES } from '../resources/buyout/scenes.js';

const folder = fileURLToPath(new URL('../public/vykup/art/', import.meta.url));
const round = (value) => Math.round(value * 10) / 10;

export function picture(name) {
    const scene = pointsOf(SCENES[name]);
    const [width, height] = scene.box;
    const small = width < 200;
    // Room for the stroke and for the flat fields, which lie a little aside of it: top, right, bottom, left.
    const [top, right, bottom, left] = small ? [0, 6, 0, 2] : name === 'lost' ? [0, 20, 0, 12] : [12, 22, 12, 12];
    const aside = small ? 4 : 7;
    const fields = (scene.fills || []).map(([, colour, corners]) => {
        const points = corners.split(' ').map((point) => point.split(',').map((value) => round(+value + aside)).join(' '));

        return `<path fill="${colour}" d="M${points.join('L')}z"/>`;
    }).join('');
    const word = scene.word
        ? `<text x="${scene.word[2]}" y="${scene.word[3]}" font-family="Onest,Arial,sans-serif" font-weight="700" font-size="${scene.word[4]}" text-anchor="middle" fill="#161b33">${scene.word[1]}</text>`
        : '';
    const stroke = `<path fill="none" stroke="${INK}" stroke-width="${small ? 2.6 : 3.4}" stroke-linecap="round" stroke-linejoin="round" d="M${scene.points.map((point) => point.map(round).join(' ')).join('L')}"/>`;
    const drawn = fields + word + stroke;

    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="${-left} ${-top} ${width + right + left} ${height + bottom + top}">${scene.tilt ? `<g transform="rotate(${scene.tilt} ${width / 2} ${height / 2})">${drawn}</g>` : drawn}</svg>\n`;
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
    Object.keys(SCENES).forEach((name) => writeFileSync(`${folder}${name}.svg`, picture(name)));
}
