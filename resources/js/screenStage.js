// The arithmetic of the start page's showcase (decision of 2026-12-05): the screen of the laptop
// drawn behind the page is the shop's showcase. A flat plate with the products is laid onto the
// screen exactly as the drawing shows it, and the laptop is stood where its screen fills the room
// the first screen's words leave. Kept apart from the page so it can be checked without a browser.

/**
 * How a flat box of the page must be transformed to lie on four points of the screen. Seen in
 * perspective, a flat rectangle is carried to its picture by one projective map; this returns
 * that map as the sixteen numbers of a CSS `matrix3d()` for a box whose origin is its top left.
 * @param {number} width the box's own width
 * @param {number} height the box's own height
 * @param {number[][]} quad where its corners must land: top left, top right, bottom right, bottom left
 * @returns {number[]|null} null when the four points do not show the face of a plate: seen from
 *   its edge, from behind, or folded
 */
export function quadMatrix(width, height, quad) {
    if (!(width > 0 && height > 0) || !Array.isArray(quad) || quad.length !== 4) return null;
    const [[x0, y0], [x1, y1], [x2, y2], [x3, y3]] = quad;
    if (![x0, y0, x1, y1, x2, y2, x3, y3].every(Number.isFinite)) return null;
    // Every corner must turn the same way round: a face seen from the front, not from behind.
    const corners = [[x0, y0], [x1, y1], [x2, y2], [x3, y3]];
    let area = 0;
    for (let index = 0; index < 4; index++) {
        const [ax, ay] = corners[index];
        const [bx, by] = corners[(index + 1) % 4];
        const [cx, cy] = corners[(index + 2) % 4];
        const turn = (bx - ax) * (cy - by) - (by - ay) * (cx - bx);
        if (!(turn > 0)) return null;
        area += ax * by - bx * ay;
    }
    // A sliver has no room for anything and makes the numbers below run away.
    if (area / 2 < 16) return null;

    const dx1 = x1 - x2;
    const dx2 = x3 - x2;
    const dx3 = x0 - x1 + x2 - x3;
    const dy1 = y1 - y2;
    const dy2 = y3 - y2;
    const dy3 = y0 - y1 + y2 - y3;
    const base = dx1 * dy2 - dx2 * dy1;
    if (Math.abs(base) < 1e-9) return null;
    const g = (dx3 * dy2 - dx2 * dy3) / base;
    const h = (dx1 * dy3 - dx3 * dy1) / base;
    const a = x1 - x0 + g * x1;
    const b = x3 - x0 + h * x3;
    const d = y1 - y0 + g * y1;
    const e = y3 - y0 + h * y3;

    return [
        a / width, d / width, 0, g / width,
        b / height, e / height, 0, h / height,
        0, 0, 1, 0,
        x0, y0, 0, 1,
    ];
}

/**
 * Where the matrix above puts a point of the box: for checks, and for anything that must know
 * where something on the plate is on the screen.
 * @param {number[]} matrix sixteen numbers from quadMatrix
 * @param {number} x
 * @param {number} y
 * @returns {[number, number]}
 */
export function carried(matrix, x, y) {
    const w = matrix[3] * x + matrix[7] * y + matrix[15];

    return [(matrix[0] * x + matrix[4] * y + matrix[12]) / w, (matrix[1] * x + matrix[5] * y + matrix[13]) / w];
}

// Whether a flat shape with straight sides and no dents shares any ground with an upright box:
// two such shapes are apart exactly when some side of one of them has the other wholly beyond it.
const touches = (points, box) => {
    const corners = [[box.left, box.top], [box.left + box.width, box.top], [box.left + box.width, box.top + box.height], [box.left, box.top + box.height]];
    const sides = points.map(([x, y], index) => {
        const [nextX, nextY] = points[(index + 1) % points.length];
        return [nextY - y, x - nextX];
    });

    return [[1, 0], [0, 1], ...sides].every(([ax, ay]) => {
        const reach = (list) => list.map(([x, y]) => x * ax + y * ay);
        const shape = reach(points);
        const other = reach(corners);
        return Math.min(...shape) < Math.max(...other) && Math.min(...other) < Math.max(...shape);
    });
};

/**
 * Where a drawing must stand, and how large, for a part of it to fill a room of the page as far
 * as it can. Two shapes of the drawing are given, as it shows them at one pixel per unit around
 * its own centre: an outline that must stay inside the room, and a face that must not touch
 * anything it is to keep clear of (the face lies inside the outline). The drawing keeps to the
 * room's top right corner and grows from it: what it stands beside is to the left and below.
 * @param {number[][]} face the points that keep clear, in order round the face
 * @param {number[][]} outline the points that stay inside the room
 * @param {{left: number, top: number, width: number, height: number}} room
 * @param {{left: number, top: number, width: number, height: number}[]} keepClear
 * @returns {{size: number, cx: number, cy: number}|null} pixels per unit and the centre's place;
 *   null when there is no room at all
 */
export function standIn(face, outline, room, keepClear = []) {
    const xs = outline.map(([x]) => x);
    const ys = outline.map(([, y]) => y);
    const across = Math.max(...xs) - Math.min(...xs);
    const down = Math.max(...ys) - Math.min(...ys);
    if (!(across > 0 && down > 0 && room.width > 0 && room.height > 0)) return null;
    const at = (size) => ({ size, cx: room.left + room.width - Math.max(...xs) * size, cy: room.top - Math.min(...ys) * size });
    const clear = (stand) => {
        const placed = face.map(([x, y]) => [stand.cx + x * stand.size, stand.cy + y * stand.size]);
        return !keepClear.some((box) => touches(placed, box));
    };
    const whole = at(Math.min(room.width / across, room.height / down));
    if (clear(whole)) return whole;
    // Halving the doubt twenty times finds the largest clear size to a hair.
    let fits = 0;
    let tooLarge = whole.size;
    for (let step = 0; step < 20; step++) {
        const size = (fits + tooLarge) / 2;
        if (clear(at(size))) fits = size;
        else tooLarge = size;
    }

    return fits > 0 ? at(fits) : null;
}

/**
 * The size a plate should have of its own to lie on four points without being stretched: the
 * mean length of the two sides across and of the two sides down.
 * @param {number[][]} quad top left, top right, bottom right, bottom left
 * @returns {{width: number, height: number}}
 */
export function plateSize(quad) {
    const between = ([ax, ay], [bx, by]) => Math.hypot(bx - ax, by - ay);

    return {
        width: (between(quad[0], quad[1]) + between(quad[3], quad[2])) / 2,
        height: (between(quad[0], quad[3]) + between(quad[1], quad[2])) / 2,
    };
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
