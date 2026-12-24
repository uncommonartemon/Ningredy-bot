// Turns the solid models behind the start page into the line drawings the page draws
// (decision of 2026-12-14). The models are Sculta scripts in resources/models/, in millimetres;
// Sculta exports each as OBJ, one object per named part, and this script keeps the edges a
// drawing needs: where two faces meet at an angle (a crease) and where a surface ends (a boundary).
// Edges inside a flat face and between the facets of a curved one are dropped; points closer than
// a weld are one point, so a relief thinner than the weld (a key cap, a screen set into its lid)
// is drawn as one outline; pieces of one straight line are joined. The result is written to
// resources/js/modelLines.js, which the build reads: the build itself never needs Sculta.
//
// Usage: npm run models
//   SCULTA   the command that runs Sculta, `sculta` by default; split on spaces, so a script
//            run by Node is given as `node <path to sculta.mjs>`
// The OBJ files Sculta writes are kept in node_modules/.cache/sculta-models/.
import { spawnSync } from 'node:child_process';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

// What is drawn, from which script. `space` says how a part is placed in the page's space:
//   laptop  the laptop's own space, 1 unit = 100 mm, every part where its model has it
//   own     each part centred on itself and sized to `span` units across (the parts in flight)
const SETS = [
    { name: 'LAPTOP', script: 'resources/models/laptop.sculta', space: 'laptop' },
    { name: 'PARTS', script: 'resources/models/parts.sculta', space: 'own', span: 2.4 },
    { name: 'FIGURES', script: 'resources/models/figures.sculta', space: 'laptop' },
];
// Faces meeting at less than this many degrees are one surface: a curve drawn as a few facets
// keeps its outline, not the lines between its facets.
const CREASE = 40;
// Millimetres: points nearer than this are one point.
const WELD = 0.25;
// The numbers written are whole thousandths of a unit of the page's space.
const GRID = 1000;

const sub = (a, b) => [a[0] - b[0], a[1] - b[1], a[2] - b[2]];
const dot = (a, b) => a[0] * b[0] + a[1] * b[1] + a[2] * b[2];
const times = (a, k) => [a[0] * k, a[1] * k, a[2] * k];
const length = (a) => Math.sqrt(dot(a, a));

/**
 * The objects of an OBJ file: its points, and the faces of each object as lists of point indices.
 * @param {string} text
 * @returns {{points: number[][], objects: {name: string, faces: number[][]}[]}}
 */
export function parseObj(text) {
    const points = [];
    const objects = [];
    let current = null;
    for (const raw of text.split(/\r?\n/)) {
        const line = raw.trim();
        if (line.startsWith('v ')) {
            points.push(line.split(/\s+/).slice(1, 4).map(Number));
        } else if (line.startsWith('o ')) {
            current = { name: line.slice(2).trim(), faces: [] };
            objects.push(current);
        } else if (line.startsWith('f ')) {
            if (!current) {
                current = { name: 'result', faces: [] };
                objects.push(current);
            }
            current.faces.push(line.split(/\s+/).slice(1).map((token) => {
                const index = parseInt(token, 10);
                return index < 0 ? points.length + index : index - 1;
            }));
        }
    }

    return { points, objects };
}

// A face's normal by Newell's method: right for any flat polygon, convex or not.
const normalOf = (polygon) => {
    const normal = [0, 0, 0];
    polygon.forEach((point, index) => {
        const next = polygon[(index + 1) % polygon.length];
        normal[0] += (point[1] - next[1]) * (point[2] + next[2]);
        normal[1] += (point[2] - next[2]) * (point[0] + next[0]);
        normal[2] += (point[0] - next[0]) * (point[1] + next[1]);
    });
    const size = length(normal);

    return size > 1e-12 ? times(normal, 1 / size) : null;
};

/**
 * The edges of a solid that a drawing keeps: a boundary (one face), a crease (two faces whose
 * planes meet at more than the angle given) or a meeting of more than two faces.
 * @param {number[][]} points
 * @param {number[][]} faces point indices, in order round each face
 * @param {number} crease degrees
 * @returns {number[][][]} pairs of points
 */
export function creaseEdges(points, faces, crease = CREASE) {
    // Faces that share a corner may name it by different indices: one place is one corner.
    const corner = new Map();
    const at = (index) => {
        const key = points[index].map((value) => Math.round(value * 1e6)).join(',');
        if (!corner.has(key)) corner.set(key, points[index]);
        return key;
    };
    const rings = faces.map((face) => face.map(at).filter((key, index, list) => key !== list[(index + 1) % list.length]));
    const normals = rings.map((ring) => (ring.length >= 3 ? normalOf(ring.map((key) => corner.get(key))) : null));
    const edges = new Map();
    rings.forEach((ring, face) => ring.forEach((key, index) => {
        const next = ring[(index + 1) % ring.length];
        const id = key < next ? `${key}|${next}` : `${next}|${key}`;
        if (!edges.has(id)) edges.set(id, { ends: [key, next], faces: [] });
        edges.get(id).faces.push(face);
    }));
    const flat = Math.cos((crease * Math.PI) / 180);
    const kept = [];
    for (const { ends, faces: sides } of edges.values()) {
        if (sides.length === 2) {
            const [first, second] = sides.map((face) => normals[face]);
            if (first && second && dot(first, second) > flat) continue;
        }
        kept.push(ends.map((key) => corner.get(key)));
    }

    return kept;
}

/**
 * Points nearer than the weld become one point, the lowest of them (a relief collapses onto the
 * face it stands on or is cut into); segments left with no length are dropped.
 * @param {number[][][]} segments
 * @param {number} weld
 * @returns {number[][][]}
 */
export function weldSegments(segments, weld = WELD) {
    const ends = segments.flat();
    const order = ends.map((point, index) => index).sort((a, b) => ends[a][2] - ends[b][2] || a - b);
    const cell = (value) => Math.floor(value / weld);
    const grid = new Map();
    const into = new Array(ends.length);
    for (const index of order) {
        const point = ends[index];
        const [cx, cy, cz] = point.map(cell);
        let found = null;
        for (let dx = -1; dx <= 1 && !found; dx++) {
            for (let dy = -1; dy <= 1 && !found; dy++) {
                for (let dz = -1; dz <= 1 && !found; dz++) {
                    for (const kept of grid.get(`${cx + dx},${cy + dy},${cz + dz}`) ?? []) {
                        if (length(sub(kept, point)) <= weld) {
                            found = kept;
                            break;
                        }
                    }
                }
            }
        }
        if (!found) {
            found = point;
            const key = `${cx},${cy},${cz}`;
            if (!grid.has(key)) grid.set(key, []);
            grid.get(key).push(point);
        }
        into[index] = found;
    }

    return segments.map((_, index) => [into[index * 2], into[index * 2 + 1]]).filter(([a, b]) => a !== b);
}

/**
 * Segments on one straight line that overlap or touch become one segment; the same segment
 * twice is kept once.
 * @param {number[][][]} segments
 * @returns {number[][][]}
 */
export function joinLines(segments) {
    const lines = new Map();
    for (const [a, b] of segments) {
        const along = sub(b, a);
        const size = length(along);
        if (size < 1e-9) continue;
        let direction = times(along, 1 / size);
        const first = direction.find((value) => Math.abs(value) > 1e-9);
        if (first < 0) direction = times(direction, -1);
        const ta = dot(a, direction);
        const tb = dot(b, direction);
        const foot = sub(a, times(direction, ta));
        const key = [...direction.map((value) => Math.round(value * 1e5)), ...foot.map((value) => Math.round(value * 1e3))].join(',');
        if (!lines.has(key)) lines.set(key, { direction, foot, spans: [] });
        lines.get(key).spans.push([Math.min(ta, tb), Math.max(ta, tb)]);
    }
    const joined = [];
    for (const { direction, foot, spans } of lines.values()) {
        const point = (t) => [0, 1, 2].map((axis) => foot[axis] + direction[axis] * t);
        spans.sort((a, b) => a[0] - b[0]);
        let [from, to] = spans[0];
        for (const [start, end] of spans.slice(1)) {
            if (start <= to + 1e-6) {
                to = Math.max(to, end);
                continue;
            }
            joined.push([point(from), point(to)]);
            [from, to] = [start, end];
        }
        joined.push([point(from), point(to)]);
    }

    return joined;
}

/**
 * One object of a model as a line drawing in millimetres, in the model's own axes.
 * @param {number[][]} points
 * @param {number[][]} faces
 * @param {{crease?: number, weld?: number}} options
 * @returns {number[][][]}
 */
export function linesOf(points, faces, { crease = CREASE, weld = WELD } = {}) {
    return joinLines(weldSegments(creaseEdges(points, faces, crease), weld));
}

/**
 * A drawing in the numbers the page reads: the model's millimetres (Z up, the front toward -Y)
 * turned into the page's axes (Y up, the front toward +Z), placed, rounded to the grid and
 * written as a list of points and a list of point pairs.
 * @param {number[][][]} segments
 * @param {(point: number[]) => number[]} place from the page's axes to its units
 * @returns {{points: number[], edges: number[]}}
 */
export function encode(segments, place) {
    const index = new Map();
    const points = [];
    const edges = [];
    const seen = new Set();
    const id = (point) => {
        const rounded = place([point[0], point[2], -point[1]]).map((value) => Math.round(value * GRID) || 0);
        const key = rounded.join(',');
        if (!index.has(key)) {
            index.set(key, points.length / 3);
            points.push(...rounded);
        }
        return index.get(key);
    };
    for (const [a, b] of segments) {
        const [from, to] = [id(a), id(b)].sort((x, y) => x - y);
        if (from === to || seen.has(`${from},${to}`)) continue;
        seen.add(`${from},${to}`);
        edges.push(from, to);
    }

    return { points, edges };
}

// The box round a drawing, in the page's axes: [x, y, z] of its least and its greatest corner.
const boxOf = (segments) => {
    const all = segments.flat().map((point) => [point[0], point[2], -point[1]]);
    return [0, 1].map((side) => [0, 1, 2].map((axis) => (side ? Math.max : Math.min)(...all.map((point) => point[axis]))));
};

/**
 * Every named part of one OBJ file as a drawing placed in the page's space.
 * @param {string} text the OBJ file
 * @param {{space: 'laptop'|'own', span?: number}} set
 * @returns {Record<string, {points: number[], edges: number[]}>}
 */
export function drawingsOf(text, set) {
    const { points, objects } = parseObj(text);
    const drawings = {};
    for (const object of objects) {
        const segments = linesOf(points, object.faces);
        if (!segments.length) continue;
        let place = (point) => point.map((value) => value / 100);
        if (set.space === 'own') {
            const [low, high] = boxOf(segments);
            const centre = [0, 1, 2].map((axis) => (low[axis] + high[axis]) / 2);
            const across = Math.max(high[0] - low[0], high[2] - low[2]);
            place = (point) => point.map((value, axis) => ((value - centre[axis]) * set.span) / across);
        }
        drawings[object.name] = encode(segments, place);
    }

    return drawings;
}

const writeModule = (file, sets, version) => {
    const lines = [
        '// Generated by scripts/models-to-lines.mjs: do not edit by hand (decision of 2026-12-14).',
        `// The line drawings of ${sets.map((set) => set.script).join(' and ')}, exported by ${version}.`,
        '// To change a drawing, change its script and run `npm run models` with Sculta installed.',
        '// Each part is a list of points (x, y, z in thousandths of a unit, Y up, the front toward +Z)',
        '// and a list of the pairs of points its lines join.',
        '',
    ];
    for (const set of sets) {
        lines.push(`export const ${set.name} = {`);
        for (const [name, { points, edges }] of Object.entries(set.drawings)) {
            lines.push(`    ${name}: {`, `        points: [${points.join(',')}],`, `        edges: [${edges.join(',')}],`, '    },');
        }
        lines.push('};', '');
    }
    writeFileSync(file, lines.join('\n'));
};

const main = () => {
    const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
    const [command, ...prefix] = (process.env.SCULTA || 'sculta').split(/\s+/).filter(Boolean);
    const run = (args) => spawnSync(command, [...prefix, ...args], { cwd: root, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
    const version = (run(['--version']).stdout || '').trim();
    if (!version) {
        console.error('Sculta did not answer: install it or name its command in SCULTA.');
        process.exit(1);
    }
    const cache = path.join(root, 'node_modules', '.cache', 'sculta-models');
    mkdirSync(cache, { recursive: true });
    for (const set of SETS) {
        const obj = path.join(cache, `${path.basename(set.script, '.sculta')}.obj`);
        const result = run(['eval', '--strict', '--scene', '--json', '--out', obj, set.script]);
        let report;
        try {
            report = JSON.parse(result.stdout);
        } catch {
            report = null;
        }
        if (result.status !== 0 || !report?.ok) {
            console.error(`${set.script}: Sculta failed\n${result.stdout}${result.stderr}`);
            process.exit(1);
        }
        // Only a closed solid has a clear inside and outside, and so edges that mean something.
        const broken = Object.entries(report.parts).filter(([, part]) => !part.watertight || part.non_manifold_edges > 0);
        if (broken.length) {
            console.error(`${set.script}: not watertight: ${broken.map(([name]) => name).join(', ')}`);
            process.exit(1);
        }
        set.drawings = drawingsOf(readFileSync(obj, 'utf8'), set);
        for (const [name, drawing] of Object.entries(set.drawings)) console.log(`${set.name}.${name}: ${drawing.edges.length / 2} lines`);
    }
    writeModule(path.join(root, 'resources', 'js', 'modelLines.js'), SETS, version);
};

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) main();
