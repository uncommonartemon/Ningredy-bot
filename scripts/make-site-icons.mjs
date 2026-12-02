// Draws the files of the site's icon from the one drawing, public/favicon.svg:
// favicon.ico (16, 32 and 48 px, for a browser that asks for that address by itself)
// and apple-touch-icon.png (180 px, a full square: the phone rounds the corners).
// Usage: node scripts/make-site-icons.mjs        Run it again after changing the drawing.
import { readFileSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const drawing = readFileSync(path.join(root, 'public/favicon.svg'), 'utf8');
// The touch icon has no corners of its own: the tile fills the square.
const square = drawing.replace(/ rx="[^"]*"/, '');

const browser = await chromium.launch({ headless: true });
const page = await browser.newPage();
const png = async (svg, size) => {
    await page.setViewportSize({ width: size, height: size });
    await page.setContent(`<body style="margin:0;background:transparent">${svg.replace('<svg ', `<svg width="${size}" height="${size}" style="display:block" `)}</body>`);

    return page.screenshot({ omitBackground: true, clip: { x: 0, y: 0, width: size, height: size } });
};

// An .ico file is a list of pictures; each may be a whole PNG file.
const sizes = [16, 32, 48];
const pictures = [];
for (const size of sizes) {
    pictures.push(await png(drawing, size));
}
const header = Buffer.alloc(6 + 16 * sizes.length);
header.writeUInt16LE(1, 2);
header.writeUInt16LE(sizes.length, 4);
let offset = header.length;
sizes.forEach((size, index) => {
    const entry = 6 + 16 * index;
    header.writeUInt8(size, entry);
    header.writeUInt8(size, entry + 1);
    header.writeUInt16LE(1, entry + 4);
    header.writeUInt16LE(32, entry + 6);
    header.writeUInt32LE(pictures[index].length, entry + 8);
    header.writeUInt32LE(offset, entry + 12);
    offset += pictures[index].length;
});
writeFileSync(path.join(root, 'public/favicon.ico'), Buffer.concat([header, ...pictures]));
writeFileSync(path.join(root, 'public/apple-touch-icon.png'), await png(square, 180));
await browser.close();
console.log('favicon.ico (16, 32, 48) and apple-touch-icon.png (180) written from public/favicon.svg');
