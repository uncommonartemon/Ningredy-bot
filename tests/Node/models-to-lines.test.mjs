import test from 'node:test';
import assert from 'node:assert/strict';
import { drawingsOf, joinLines, linesOf, parseObj, weldSegments } from '../../scripts/models-to-lines.mjs';

// A box as Sculta writes one: eight corners and twelve triangles, two to each face.
const boxObj = (name, [x0, y0, z0], [x1, y1, z1]) => {
    const corners = [[x0, y0, z0], [x1, y0, z0], [x1, y1, z0], [x0, y1, z0], [x0, y0, z1], [x1, y0, z1], [x1, y1, z1], [x0, y1, z1]];
    const quads = [[1, 4, 3, 2], [5, 6, 7, 8], [1, 2, 6, 5], [2, 3, 7, 6], [3, 4, 8, 7], [4, 1, 5, 8]];
    return [
        `o ${name}`,
        ...corners.map((corner) => `v ${corner.join(' ')}`),
        ...quads.flatMap(([a, b, c, d]) => [`f ${a} ${b} ${c}`, `f ${a} ${c} ${d}`]),
    ].join('\n');
};

// An upright prism round the z axis, its sides split into triangles and its ends into fans.
const prismObj = (sides, radius, height) => {
    const ring = (z) => Array.from({ length: sides }, (_, index) => {
        const angle = (index / sides) * Math.PI * 2;
        return `v ${radius * Math.cos(angle)} ${radius * Math.sin(angle)} ${z}`;
    });
    const faces = [];
    for (let index = 1; index <= sides; index++) {
        const next = (index % sides) + 1;
        faces.push(`f ${index} ${next} ${sides + next}`, `f ${index} ${sides + next} ${sides + index}`);
    }
    for (let index = 2; index < sides; index++) {
        faces.push(`f 1 ${index + 1} ${index}`, `f ${sides + 1} ${sides + index} ${sides + index + 1}`);
    }
    return ['o prism', ...ring(0), ...ring(height), ...faces].join('\n');
};

const lines = (text) => {
    const { points, objects } = parseObj(text);
    return linesOf(points, objects[0].faces);
};

test('a box is drawn by its twelve edges: the diagonals that split its faces are left out', () => {
    assert.equal(lines(boxObj('box', [0, 0, 0], [10, 6, 4])).length, 12);
});

test('a curve drawn in facets keeps its outline, not the lines between the facets', () => {
    // Twelve sides meet at 30 degrees, under the crease of 40: only the two end rings are drawn.
    assert.equal(lines(prismObj(12, 5, 8)).length, 24);
    // Eight sides meet at 45 degrees: each edge between two sides is a crease of its own.
    assert.equal(lines(prismObj(8, 5, 8)).length, 16 + 8);
});

test('a relief thinner than the weld is one outline, lying on the face it stands on', () => {
    const drawn = lines(boxObj('cap', [0, 0, 0], [15, 15, 0.2]));
    assert.equal(drawn.length, 4);
    assert.ok(drawn.flat().every((point) => point[2] === 0));
});

test('pieces of one straight line become one line, and a line drawn twice is drawn once', () => {
    const joined = joinLines([[[0, 0, 0], [2, 0, 0]], [[2, 0, 0], [5, 0, 0]], [[5, 0, 0], [0, 0, 0]], [[0, 1, 0], [5, 1, 0]]]);
    assert.equal(joined.length, 2);
    assert.ok(joined.some(([a, b]) => Math.abs(a[0] - b[0]) === 5 && a[1] === 0 && b[1] === 0));
    assert.equal(weldSegments([[[0, 0, 0], [0.1, 0, 0]]]).length, 0, 'a line shorter than the weld is no line');
});

test('a part is turned into the page\'s axes: up is up, and the front comes toward the viewer', () => {
    // A slab 100 mm across, 20 deep and 10 high, standing on the ground at the front edge.
    const { slab } = drawingsOf(boxObj('slab', [-50, -110, 0], [50, -90, 10]), { space: 'laptop' });
    const at = (index) => slab.points.slice(index * 3, index * 3 + 3);
    const all = Array.from({ length: slab.points.length / 3 }, (_, index) => at(index));
    assert.equal(slab.edges.length / 2, 12);
    assert.deepEqual([Math.min(...all.map(([x]) => x)), Math.max(...all.map(([x]) => x))], [-500, 500]);
    assert.deepEqual([Math.min(...all.map(([, y]) => y)), Math.max(...all.map(([, y]) => y))], [0, 100]);
    assert.deepEqual([Math.min(...all.map(([, , z]) => z)), Math.max(...all.map(([, , z]) => z))], [900, 1100]);
});

test('a part in flight is centred on itself and sized to the span asked for', () => {
    const { slab } = drawingsOf(boxObj('slab', [10, 10, 10], [90, 50, 30]), { space: 'own', span: 2.4 });
    const all = Array.from({ length: slab.points.length / 3 }, (_, index) => slab.points.slice(index * 3, index * 3 + 3));
    assert.deepEqual([Math.min(...all.map(([x]) => x)), Math.max(...all.map(([x]) => x))], [-1200, 1200]);
    assert.deepEqual([Math.min(...all.map(([, y]) => y)), Math.max(...all.map(([, y]) => y))], [-300, 300]);
});
