import { categoryIcon } from './categoryIcons.js';

// The troupe of the start page's first screen (decision of 2026-12-23): one flat paper cut-out for every kind of goods,
// and what it does when the light is on it. This file is drawings and timelines only; it knows neither Vue nor GSAP -
// the timeline is handed in - so a test can read every drawing.
//
// One hand for all of them: corners are cut, never rounded (a body by 10, a part by 4); four papers and no lines -
// a the body, b the second sheet, c the quiet sheet behind, h a hole through to the ground. The colours of the papers
// belong to the ground a drawing lies on (first-screen.css), so one drawing is light on dark on the board and
// the stage, and ink on the light plate of a photo.
//
// An actor is { box, draw, act }. Everything that moves is a part: data-p names it, data-at is the point it turns or
// scales around, data-hide marks what is not seen at rest. The rest pose is always "no transform", so an act can be
// broken off at any moment and every part simply goes back to nothing. act(timeline, parts) starts from wherever the
// parts are, never from a set pose, and is over well before the light walks on. draw(id) wants an id no other drawing
// on the page has: a drawing seen through a hole names its hole by it.
const cut = (x, y, w, h, c = 0) => {
    const [a, b, d, e] = Array.isArray(c) ? c : [c, c, c, c];
    return `M${x + a} ${y}H${x + w - b}l${b} ${b}V${y + h - d}l${-d} ${d}H${x + e}l${-e} ${-e}V${y + a}z`;
};
const paper = (sheet, d) => `<path class="${sheet}" d="${d}"/>`;
const disc = (sheet, x, y, r) => `<circle class="${sheet}" cx="${x}" cy="${y}" r="${r}"/>`;
const part = (name, at, inside, more = '') => `<g data-p="${name}" data-at="${at}"${more}>${inside}</g>`;
const hidden = ' data-hide';
const polar = (x, y, r, degrees) => { const t = degrees * Math.PI / 180; return `${(x + r * Math.cos(t)).toFixed(1)} ${(y + r * Math.sin(t)).toFixed(1)}`; };
const row = (count, make) => Array.from({ length: count }, (_, i) => make(i)).join('');
const NARROW = '0 0 240 180';
const row8 = [0, 1, 2, 3, 4, 5, 6, 7];

const blade = (x, y, r, t) => `M${polar(x, y, r * .3, t)}Q${polar(x, y, r * .62, t - 6)} ${polar(x, y, r * .93, t + 14)}A${r * .93} ${r * .93} 0 0 1 ${polar(x, y, r * .93, t + 46)}Q${polar(x, y, r * .6, t + 22)} ${polar(x, y, r * .3, t + 36)}z`;
const fan = (name, x, y, r) => disc('h', x, y, r) + part(name, `${x} ${y}`, row(7, (i) => paper('a', blade(x, y, r, i * 360 / 7))) + disc('a', x, y, r * .34) + disc('h', x, y, r * .12));

const laptop = {
    box: '0 0 320 180',
    draw: (id) => `<clipPath id="${id}"><path d="${cut(57, 21, 206, 126, 3)}"/></clipPath>`
        + part('lid', '160 162', paper('a', cut(46, 10, 228, 152, [12, 12, 0, 0])) + paper('h', cut(57, 21, 206, 126, 3))
            + `<g clip-path="url(#${id})">`
            + part('sun', '204 72', disc('b', 204, 72, 27))
            + part('far', '160 147', paper('c', 'M57 150V96L98 62L150 114L176 92L263 138V150z'))
            + part('near', '160 147', paper('a', 'M57 150V130L112 102L158 134L212 108L263 128V150z'))
            + part('top', '160 21', paper('a', 'M56 20H264V85H56z'), hidden) + part('low', '160 147', paper('a', 'M56 84H264V148H56z'), hidden)
            + '</g>')
        + paper('b', cut(104, 158, 112, 10, 0))
        + paper('a', 'M16 164H304V172L294 180H26L16 172z') + paper('h', 'M134 164H186L180 171H140z'),
    act: (tl, p) => tl
        .to(p.lid, { scaleY: .035, duration: .2, ease: 'power2.in' }, 0)
        .set([p.top, p.low], { opacity: 1, scaleY: 1 }, .2).set(p.sun, { y: 78 }, .2).set(p.near, { y: 40 }, .2).set(p.far, { y: 70 }, .2)
        .to(p.lid, { scaleY: 1, duration: .62, ease: 'back.out(1.5)' }, .3)
        .to([p.top, p.low], { scaleY: 0, duration: .32, ease: 'power3.inOut' }, .78)
        .to(p.near, { y: 0, duration: .5, ease: 'power3.out' }, .92).to(p.far, { y: 0, duration: .6, ease: 'power3.out' }, .98)
        .to(p.sun, { y: 0, duration: .85, ease: 'power3.out' }, 1.06),
};

const phonePage = (x) => [[85, 52, 'a'], [125, 52, 'b'], [85, 92, 'b'], [125, 92, 'a'], [85, 132, 'a'], [125, 132, 'c']].map(([left, top, sheet]) => paper(sheet, cut(x + left, top, 30, 30, 5))).join('') + paper('b', cut(x + 85, 172, 70, 20, 4));
const phone = {
    box: NARROW,
    draw: (id) => `<clipPath id="${id}"><path d="${cut(78, 14, 84, 190, 8)}"/></clipPath>`
        + paper('b', cut(171, 44, 6, 26, [0, 2, 2, 0])) + paper('a', cut(68, 4, 104, 210, 14)) + paper('h', cut(78, 14, 84, 190, 8)) + disc('a', 120, 30, 5)
        + `<g clip-path="url(#${id})">` + part('pages', '120 100', phonePage(0)
            + paper('b', cut(169, 52, 70, 58, 5)) + disc('h', 218, 70, 9) + paper('c', 'M169 110V96L190 74L210 94L222 84L239 100V105L234 110z') + paper('a', cut(169, 120, 70, 9, 0)) + paper('a', cut(169, 137, 46, 9, 0)) + paper('c', cut(169, 154, 58, 9, 0))
            + phonePage(168)) + '</g>'
        + part('tip', '142 128', disc('h', 142, 128, 19) + disc('a', 142, 128, 14), hidden),
    act: (tl, p) => {
        [[.0, -84], [.86, -168]].forEach(([t, x]) => tl
            .fromTo(p.tip, { x: 0, scale: 1.6, opacity: 0 }, { scale: 1, opacity: 1, duration: .16, ease: 'power2.out', immediateRender: false }, t)
            .to(p.tip, { x: -50, duration: .3, ease: 'power2.inOut' }, t + .16)
            .to(p.pages, { x, duration: .46, ease: 'power3.inOut' }, t + .18)
            .to(p.tip, { opacity: 0, scale: 1.4, duration: .14 }, t + .5));
        return tl.set(p.pages, { x: 0 }, 1.6);
    },
};

// On the monitor a ball is played between two bats: it has to be seen at once that this is a screen, not one more slab.
const monitor = {
    box: NARROW,
    draw: () => paper('b', cut(104, 138, 32, 32, 0)) + paper('a', cut(66, 166, 108, 14, [8, 8, 0, 0])) + paper('a', cut(10, 6, 220, 136, 8)) + paper('h', cut(20, 16, 200, 112, 2)) + paper('h', cut(204, 133, 12, 4, 0))
        + row(5, (i) => paper('c', cut(117, 22 + i * 22, 6, 12, 0)))
        + part('left', '37 74', paper('a', cut(32, 62, 10, 36, 0))) + part('right', '203 74', paper('a', cut(198, 34, 10, 36, 0))) + part('ball', '162 52', paper('b', cut(154, 44, 16, 16, 0))),
    act: (tl, p) => tl
        .to(p.ball, { x: 28, y: 14, duration: .2, ease: 'none' }, 0).to(p.right, { y: 16, duration: .2, ease: 'power2.out' }, 0)
        .to(p.ball, { x: -112, y: 54, duration: .46, ease: 'none' }, .2).to(p.left, { y: 18, duration: .4, ease: 'power2.out' }, .22)
        .to(p.ball, { x: 28, y: -20, duration: .46, ease: 'none' }, .66).to(p.right, { y: -14, duration: .4, ease: 'power2.out' }, .7)
        .to(p.ball, { x: -112, y: 22, duration: .46, ease: 'none' }, 1.12).to(p.left, { y: -12, duration: .4, ease: 'power2.out' }, 1.14)
        .to(p.ball, { x: 0, y: 0, duration: .37, ease: 'none' }, 1.58).to([p.left, p.right], { y: 0, duration: .37, ease: 'power2.inOut' }, 1.58),
};

const ram = {
    box: NARROW,
    draw: () => paper('c', cut(0, 170, 240, 10, 0))
        + part('stick', '120 150', paper('a', 'M35 44H205L212 51V84H206V98H212V152H28V98H34V84H28V51z')
            + row(8, (i) => part(`chip${i}`, `${(i < 4 ? 47 : 59) + i * 20} 76`, paper('h', cut((i < 4 ? 39 : 51) + i * 20, 56, 16, 40, 0))))
            + row(21, (i) => (i === 11 || i === 12 ? '' : paper('h', cut(36 + i * 8.1, 112, 3.6, 40, 0)))) + paper('h', cut(127, 106, 9, 46, 0)))
        + part('slot', '120 170', paper('b', cut(14, 134, 212, 38, 0)) + paper('h', cut(28, 134, 184, 4, 0)))
        + part('latchL', '20 164', paper('b', 'M12 168V84L16 80H34V90H24V168z')) + part('latchR', '220 164', paper('b', 'M228 168V84L224 80H206V90H216V168z')),
    act: (tl, p) => tl
        .to(p.latchL, { rotation: -24, duration: .16, ease: 'power2.out' }, 0).to(p.latchR, { rotation: 24, duration: .16, ease: 'power2.out' }, 0)
        .to(p.stick, { y: -42, rotation: -4, duration: .3, ease: 'power3.out' }, .06)
        .to(p.stick, { y: 0, rotation: 0, duration: .22, ease: 'power3.in' }, .42)
        .to(p.slot, { y: 4, duration: .05, ease: 'power2.out' }, .63).to(p.slot, { y: 0, duration: .16, ease: 'power2.out' }, .68)
        .to(p.latchL, { rotation: 0, duration: .26, ease: 'back.out(3)' }, .66).to(p.latchR, { rotation: 0, duration: .26, ease: 'back.out(3)' }, .7)
        .fromTo(row8.map((i) => p[`chip${i}`]), { scaleY: 1 }, { keyframes: [{ scaleY: .12, duration: .1, ease: 'power2.in' }, { scaleY: 1, duration: .24, ease: 'power3.out' }], stagger: .045, immediateRender: false }, .84),
};

const ssd = {
    box: NARROW,
    draw: () => paper('c', cut(4, 56, 236, 124, [10, 10, 0, 0])) + row(3, (i) => paper('h', cut(66 + i * 52, 160, 34, 5, 0)))
        + disc('h', 216, 108, 20)
        + part('stick', '34 108', paper('a', 'M44 78H206L214 86V98A12 12 0 0 0 214 120V130L206 138H44V128H30V88H44z') + row(4, (i) => paper('h', cut(29, 92 + i * 9, 12, 4, 0)))
            + paper('h', cut(58, 94, 28, 28, 4)) + paper('h', cut(98, 88, 42, 40, 4)) + paper('h', cut(150, 88, 42, 40, 4)) + part('led', '72 108', paper('a', cut(67, 103, 10, 10, 0))))
        + part('socket', '26 108', paper('b', cut(14, 70, 22, 76, 4)))
        + part('screw', '216 108', disc('b', 216, 108, 14) + paper('h', cut(207, 106, 18, 5, 0)) + paper('h', cut(213.5, 99, 5, 18, 0))),
    act: (tl, p) => tl
        .to(p.screw, { rotation: -200, scale: 1.7, opacity: 0, duration: .22, ease: 'power2.in' }, 0)
        .to(p.stick, { x: 36, rotation: -9, duration: .28, ease: 'power3.out' }, .1)
        .to(p.stick, { x: 0, duration: .22, ease: 'power3.in' }, .44)
        .to(p.socket, { x: -4, duration: .05 }, .65).to(p.socket, { x: 0, duration: .16, ease: 'power2.out' }, .7)
        .to(p.stick, { rotation: 0, duration: .2, ease: 'power3.in' }, .72)
        .to(p.screw, { opacity: 1, duration: .1 }, .9).to(p.screw, { rotation: 360, scale: 1, duration: .62, ease: 'power3.out' }, .9)
        .to(p.led, { opacity: 0, duration: .08, repeat: 5, yoyo: true, ease: 'none' }, 1.44),
};

const TRACES = ['M60 60H46L32 46H16', 'M60 84H16', 'M60 112H16', 'M60 136H46L32 150H16', 'M180 60H194L208 46H224', 'M180 84H224', 'M180 112H224', 'M180 136H194L208 150H224', 'M96 38V14', 'M144 38V14', 'M84 158V196', 'M108 158V196', 'M132 158V196', 'M156 158V196'];
const PADS = [[14, 46], [14, 84], [14, 112], [14, 150], [226, 46], [226, 84], [226, 112], [226, 150], [96, 12], [144, 12]];
const traces = (sheet) => `<path class="line-${sheet}" d="${TRACES.join('')}"/>` + PADS.map(([x, y]) => disc(sheet, x, y, 7)).join('');
const cpu = {
    box: NARROW,
    draw: (id) => `<clipPath id="${id}"><circle data-p="ray" cx="120" cy="98" r="190"/></clipPath>` + traces('c')
        + `<g clip-path="url(#${id})">` + part('lit', '120 98', traces('a'), hidden) + '</g>'
        + part('socket', '120 98', paper('b', cut(56, 34, 128, 128, 10)) + paper('h', cut(64, 42, 112, 112, 6)) + row(25, (i) => paper('c', cut(77 + (i % 5) * 19, 55 + Math.floor(i / 5) * 19, 9, 9, 0))))
        + part('chip', '120 98', paper('a', cut(68, 46, 104, 104, 8)) + paper('h', cut(82, 60, 76, 76, 10)) + paper('a', cut(87, 65, 66, 66, 8)) + paper('h', cut(100, 86, 40, 6, 0)) + paper('h', cut(100, 99, 26, 6, 0)) + paper('h', 'M72 132V146H86z')),
    act: (tl, p) => tl
        .set(p.lit, { opacity: 0 }, 0)
        .to(p.chip, { scale: 1.2, y: -12, rotation: -8, duration: .26, ease: 'power3.out' }, 0)
        .to(p.chip, { scale: 1, y: 0, rotation: 0, duration: .2, ease: 'power3.in' }, .34)
        .to(p.socket, { scale: .97, duration: .05 }, .53).to(p.socket, { scale: 1, duration: .2, ease: 'power2.out' }, .58)
        .set(p.lit, { opacity: 1 }, .54).fromTo(p.ray, { attr: { r: 60 } }, { attr: { r: 190 }, duration: .8, ease: 'power2.out', immediateRender: false }, .54),
};

const gpu = {
    box: NARROW,
    draw: () => paper('b', cut(56, 168, 124, 12, [4, 4, 0, 0])) + part('card', '120 170',
        paper('b', 'M6 42H20V172H12V52H6z') + row(9, (i) => paper('h', cut(64 + i * 12, 160, 4, 14, 0))) + paper('a', 'M60 150H172V170H60z') + row(9, (i) => paper('h', cut(66 + i * 12, 158, 4, 12, 0)))
        + paper('a', cut(22, 48, 210, 108, [4, 14, 14, 4])) + paper('h', 'M118 48H136L130 62H124z') + paper('h', 'M118 156H136L130 142H124z')
        + fan('fanL', 75, 102, 44) + fan('fanR', 179, 102, 44)),
    act: (tl, p) => tl
        .to(p.card, { y: -3, duration: .3, ease: 'power2.out' }, .1)
        .to(p.fanL, { rotation: '+=1440', duration: 2.3, ease: 'power2.inOut' }, 0).to(p.fanR, { rotation: '+=1440', duration: 2.3, ease: 'power2.inOut' }, .1)
        .to(p.card, { y: 0, duration: .4, ease: 'power2.inOut' }, 1.9),
};

const sector = (x, y, r1, r2, a, b) => `M${polar(x, y, r1, a)}L${polar(x, y, r2, a)}A${r2} ${r2} 0 0 1 ${polar(x, y, r2, b)}L${polar(x, y, r1, b)}A${r1} ${r1} 0 0 0 ${polar(x, y, r1, a)}z`;
const hdd = {
    box: NARROW,
    draw: () => paper('a', cut(14, 16, 212, 164, [10, 10, 0, 0])) + [[28, 30], [212, 30], [28, 166]].map(([x, y]) => disc('h', x, y, 5)).join('')
        + disc('h', 106, 98, 72) + part('platter', '106 98', disc('b', 106, 98, 66) + paper('h', sector(106, 98, 26, 60, 200, 232)) + paper('h', sector(106, 98, 26, 60, 20, 52)) + disc('h', 106, 98, 24) + disc('a', 106, 98, 18) + row(3, (i) => { const [x, y] = polar(106, 98, 10, i * 120 - 90).split(' '); return disc('h', x, y, 3); }))
        + part('arm', '196 146', paper('h', 'M196 168A22 22 0 0 0 218 146L206 122L150 58L138 66L180 132L174 146A22 22 0 0 0 196 168z') + paper('a', 'M188 134L144 68L149 64L202 130z') + disc('a', 196, 146, 17) + disc('h', 196, 146, 6)),
    act: (tl, p) => tl
        .to(p.platter, { rotation: '+=1080', duration: 2.1, ease: 'power2.inOut' }, 0)
        .to(p.arm, { rotation: -34, duration: .3, ease: 'power3.inOut' }, .3).to(p.arm, { rotation: -12, duration: .22, ease: 'power3.inOut' }, .68)
        .to(p.arm, { rotation: -40, duration: .26, ease: 'power3.inOut' }, .98).to(p.arm, { rotation: -22, duration: .2, ease: 'power3.inOut' }, 1.32)
        .to(p.arm, { rotation: 0, duration: .34, ease: 'power3.inOut' }, 1.7),
};

const component = {
    box: NARROW,
    draw: () => part('board', '120 176', paper('b', cut(34, 4, 172, 176, [10, 10, 0, 0])) + [[46, 16], [194, 16], [46, 168], [194, 168]].map(([x, y]) => disc('h', x, y, 4.5)).join('')
            + paper('h', cut(64, 26, 60, 60, 0)) + paper('h', cut(138, 20, 16, 78, 0)) + paper('h', cut(162, 20, 16, 78, 0)) + paper('h', cut(56, 134, 128, 7, 0)) + paper('h', cut(64, 150, 88, 16, 0)))
        + part('io', '34 58', paper('a', cut(24, 30, 28, 62, 4)) + paper('h', cut(30, 40, 16, 8, 0)) + paper('h', cut(30, 56, 16, 8, 0)) + paper('h', cut(30, 72, 16, 8, 0)))
        + part('cpu', '94 56', paper('a', cut(69, 31, 50, 50, 5)) + paper('h', cut(80, 42, 28, 28, 3)) + paper('a', cut(85, 47, 18, 18, 2)))
        + part('ramL', '146 59', paper('a', cut(141, 15, 10, 88, 2))) + part('ramR', '170 59', paper('a', cut(165, 15, 10, 88, 2)))
        + part('card', '120 122', paper('a', cut(44, 106, 154, 30, [3, 7, 7, 3])) + row(8, (i) => paper('h', cut(56 + i * 9, 112, 4, 18, 0))) + disc('h', 164, 121, 11) + disc('a', 164, 121, 4))
        + part('ssd', '106 158', paper('a', cut(62, 152, 84, 12, 2)) + paper('h', cut(70, 156, 18, 4, 0)) + paper('h', cut(96, 156, 40, 4, 0))),
    act: (tl, p) => {
        const crew = [[p.io, -22, -4, -6], [p.cpu, -14, -22, -10], [p.ramL, 8, -30, 4], [p.ramR, 24, -24, 8], [p.card, 22, 14, 5], [p.ssd, -26, 12, -8]];
        crew.forEach(([element, x, y, rotation], i) => tl
            .to(element, { x, y, rotation, scale: 1.12, duration: .3, ease: 'power3.out' }, i * .02)
            .to(element, { x: 0, y: 0, rotation: 0, scale: 1, duration: .2, ease: 'power3.in' }, .44 + i * .16)
            .to(p.board, { y: 2.5, duration: .04, ease: 'none' }, .63 + i * .16).to(p.board, { y: 0, duration: .1, ease: 'power2.out' }, .67 + i * .16));
        return tl;
    },
};

const watch = {
    box: NARROW,
    draw: () => paper('b', 'M90 0H150L160 48H80z') + paper('b', 'M80 128H160L150 190H90z') + row(3, (i) => paper('h', cut(114, 156 + i * 14, 12, 6, 0)))
        + part('crown', '176 74', paper('a', cut(170, 60, 14, 28, [0, 4, 4, 0]))) + paper('b', cut(170, 98, 7, 24, 0))
        + paper('a', cut(66, 28, 108, 120, 22)) + paper('h', cut(77, 39, 86, 98, 14))
        + paper('c', cut(116, 46, 8, 14, 0)) + paper('c', cut(116, 116, 8, 14, 0)) + paper('c', cut(83, 84, 13, 8, 0)) + paper('c', cut(144, 84, 13, 8, 0))
        + part('hour', '120 88', `<path class="b" transform="rotate(-58 120 88)" d="${cut(115, 58, 10, 36, 0)}"/>`) + part('minute', '120 88', `<path class="a" transform="rotate(48 120 88)" d="${cut(116, 45, 8, 50, 0)}"/>`) + disc('a', 120, 88, 8) + disc('h', 120, 88, 3),
    act: (tl, p) => tl
        .to(p.crown, { x: -5, duration: .1, ease: 'power2.in' }, 0).to(p.crown, { x: 0, duration: .3, ease: 'back.out(3)' }, .1)
        .to(p.minute, { rotation: '+=1080', duration: 1.9, ease: 'power3.inOut' }, .1).to(p.hour, { rotation: '+=360', duration: 1.9, ease: 'power3.inOut' }, .1),
};

// For a category of a kind nobody has drawn yet: a carton opens, shows that there is something in it, and closes.
const box = {
    box: NARROW,
    draw: () => part('thing', '120 180', paper('b', cut(80, 84, 80, 84, 8)) + paper('h', cut(94, 100, 52, 8, 0)) + paper('h', cut(94, 116, 34, 8, 0)))
        + paper('a', cut(46, 74, 148, 106, 0)) + paper('h', cut(113, 74, 14, 30, 0)) + paper('h', cut(62, 138, 46, 26, 4)) + paper('a', cut(69, 145, 32, 4, 0)) + paper('a', cut(69, 153, 20, 4, 0))
        + part('flapL', '46 74', paper('b', 'M42 62H116V74H46z')) + part('flapR', '194 74', paper('b', 'M198 62H124V74H194z')),
    act: (tl, p) => tl
        .to(p.flapL, { rotation: -128, duration: .34, ease: 'back.out(1.6)' }, 0).to(p.flapR, { rotation: 128, duration: .34, ease: 'back.out(1.6)' }, .05)
        .to(p.thing, { y: -52, duration: .44, ease: 'back.out(1.7)' }, .18)
        .to(p.thing, { y: 0, duration: .26, ease: 'power2.in' }, 1.05)
        .to(p.flapR, { rotation: 0, duration: .24, ease: 'power3.in' }, 1.22).to(p.flapL, { rotation: 0, duration: .24, ease: 'power3.in' }, 1.3),
};

export const ACTORS = { laptop, phone, monitor, ram, ssd, cpu, gpu, hdd, component, motherboard: component, devices: watch, box };

/**
 * Who plays a kind: found by the same names as its line icon; a kind nobody has drawn yet is a box.
 * @param {(string|null|undefined)[]} names the category's own icon and address, then its parents'
 * @returns {string} a key of ACTORS
 */
export const actorFor = (names) => {
    const key = categoryIcon(names);

    return ACTORS[key] ? key : 'box';
};
