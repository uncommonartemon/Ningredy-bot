/* The one line of the page, drawn on a canvas as the page is scrolled: where it goes between the scenes of scenes.js, how much of
   it is due at a place of the page, and one redraw. The canvas is as large as the window and moves with the scroll; nothing runs at rest. */
import { OPENING, pace, SWING, sway, swing } from './pace.js';
import { CHALK, corners, curve, GLOW, INK, KRAFT, PLATE, pointsOf, SCENES, TAPE, TEXT } from './scenes.js';
import { screen } from './screen.js';

const root = document.documentElement; root.classList.add('js'); // first: the look with scripts is another one, and the line is laid by measured places
const $ = (s, e = document) => e.querySelector(s), $$ = (s, e = document) => [...e.querySelectorAll(s)];

export const line = (() => {
  const host = $('#paper'); if (!host) return { sign() {}, unsign() {} };
  const canvas = host.appendChild(document.createElement('canvas')), g = canvas.getContext('2d'); const still = matchMedia('(prefers-reduced-motion: reduce)');
  const SPARE = 160; // the canvas is this much taller than the window at both ends, so a fast flick never shows its edge
  let W = 0, H = 0, X = [], Y = [], L = [], total = 0, fills = [], words = [], stations = [], rides = [], bounds = [], shown = 0, signed = false, frameEnd = 0, thick = 3, kraft = null, inkFrom = 0, inkTo = 0, lifts = [], hung = null, glass = null, litFrom = 0, lit = false;
  /* The first screen draws itself once, and only for a visitor who comes in at the top of the page: 'wait' until it can be seen, then
     the time the pen has been on its way, null when the pen follows the scroll. `swung` is the same for the tag: 0 until it hangs. */
  let opening = still.matches || scrollY > 0 || location.hash.length > 1 ? null : 'wait', swung = opening && 0;

  const place = (e) => { const r = e.getBoundingClientRect(); return { l: r.left + scrollX, t: r.top + scrollY, r: r.right + scrollX, b: r.bottom + scrollY, w: r.width, h: r.height }; };

  const art = (name) => $(`[data-scene="${name}"]`);

  function build() {
    if ($$('[data-scene]').some((e) => !e.offsetWidth || !e.offsetHeight)) return; // a page that is not laid out has no places to measure: the line stays as it was, and the observer below calls again when the page has a size
    W = root.clientWidth; H = innerHeight; X = []; Y = []; L = []; total = 0; fills = []; words = []; stations = []; rides = []; lifts = []; const wide = W >= 900, side = wide ? 34 : 0; thick = wide ? 3 : 2.4;
    let dir = [1, 0];
    const put = (x, y) => { const i = X.length; if (i) { x = Math.min(W - 7, Math.max(7, x)); const d = Math.hypot(x - X[i - 1], y - Y[i - 1]); if (d < .05) return; total += d; dir = [(x - X[i - 1]) / d, (y - Y[i - 1]) / d]; } X.push(x); Y.push(y); L.push(total); };
    const lift = (x, y) => { total += .01; lifts.push(X.length); X.push(x); Y.push(y); L.push(total); dir = [0, 1]; }; // the pen is taken up and set down elsewhere; the hair of length keeps it resting at the end of what it drew before
    const at = (y) => { const last = stations[stations.length - 1]; stations.push([total, last ? Math.max(y, last[1] + 1) : y]); };
    const here = () => [X[X.length - 1], Y[Y.length - 1]];
    const route = (pts, r) => { const out = []; corners([[...here(), 0], ...pts.map((p) => [...p, r])], out); out.forEach((p) => put(...p)); };
    const sweep = (x, y, dx, dy, k = .5, k2 = k) => { const p = here(), d = Math.hypot(x - p[0], y - p[1]), out = []; curve(p, [p[0] + dir[0] * d * k, p[1] + dir[1] * d * k], [x - dx * d * k2, y - dy * d * k2], [x, y], out); out.forEach((q) => put(...q)); };
    const scene = (name, e, flip) => { // where a scene's points fall on the page: as large as its box allows, standing on the box's floor
      const s = pointsOf(SCENES[name]), r = place(e), [w, h] = s.box, k = Math.min(r.w / w, r.h / h), ox = r.l + (r.w - w * k) / 2, oy = r.b - h * k, a = (s.tilt || 0) * Math.PI / 180, ca = Math.cos(a), sa = Math.sin(a);
      const map = ([x, y]) => { if (flip) x = w - x; const cx = (x - w / 2) * k, cy = (y - h / 2) * k; return [ox + w * k / 2 + cx * ca - cy * sa, oy + h * k / 2 + cx * sa + cy * ca]; };
      const pts = s.points.map(map), first = pts[0]; const next = pts.find((p) => Math.hypot(p[0] - first[0], p[1] - first[1]) > 4), d = Math.hypot(next[0] - first[0], next[1] - first[1]);
      return { r, k, map, first, dir: [(next[0] - first[0]) / d, (next[1] - first[1]) / d], floor: r.b, draw() { const marks = {}; pts.forEach((p, i) => { put(...p); for (const m in s.marks) if (s.marks[m] === i) marks[m] = total; });
        (s.fills || []).forEach(([m, colour, poly, over = 160]) => { const q = poly.split(' ').map((p) => map(p.split(',').map(Number))); fills.push({ name: m, over, from: marks[m], colour, q, dx: 7 * Math.sqrt(k), dy: 7 * Math.sqrt(k), top: Math.min(...q.map((p) => p[1])), foot: Math.max(...q.map((p) => p[1])) + 10 }); });
        if (s.word) { const [m, text, x, y, size] = s.word, p = map([x, y]); words.push({ from: marks[m], text, x: p[0], y: p[1], size: size * k }); } } };
    };
    const hero = art('laptop'); if (!hero) return;

    // 1. the desk runs in from the left edge, under the words, and rises into the laptop
    const laptop = scene('laptop', hero); put(-20, laptop.floor); at(-1e5); route([laptop.first], 0); const before = total; laptop.draw(); const after = total; const desk = Math.min(W - 24, here()[0] + (wide ? 40 : 0)); at(H * .78);

    { const f = fills.find((e) => e.name === 'screen'), [l, t] = f.q[0], [r, b] = f.q[2]; litFrom = f.from; glass ||= screen(host, hero); glass.place({ l: l + f.dx, t: t + f.dy, r: r - thick, b: b - thick, k: laptop.k, thick }); } // the field without the strip the outline runs on

    // 2. it leaves the desk and becomes a telephone with a cracked display
    const phone = scene('cracked', art('cracked'));
    if (wide) { route([[Math.max(here()[0], desk)  , laptop.floor]], 0); const [px, py] = phone.first; const reach = Math.min(W - 16, Math.max(here()[0] + 70, px + 70)); sweep(reach, (laptop.floor + py) / 2 - 20, 0, 1, .45); sweep(px, py, ...phone.dir, .42); }
    else route([[W - 9, laptop.floor], [W - 9, phone.first[1] - 34], [phone.first[0] + 4, phone.first[1] - 34], phone.first], 22);
    at(phone.r.t + 20); phone.draw(); at(phone.r.b + (wide ? 40 : 10));

    // 3. the shelf: one stroke through everything one may sell, row by row, there and back
    const cells = $$('.shelf .art'); const rows = []; cells.forEach((e) => { const r = place(e); const row = rows.find((q) => Math.abs(q.t - r.t) < 8); row ? row.e.push(e) : rows.push({ t: r.t, b: r.b, e: [e] }); });
    const shelf = place($('.shelf')); const left = wide ? Math.max(10, shelf.l - side) : 9, right = wide ? Math.min(W - 10, shelf.r + side) : W - 9;
    if (wide) { const start = scene(cells[0].dataset.scene, cells[0]); const low = rows[0].t + 10; const gap = phone.r.b + 46; sweep(left + 150, gap, -1, 0, .45, .4); sweep(left, (gap + start.floor) / 2 + 10, 0, 1, .55, .4); sweep(...start.first, 1, 0, .5, .5); }
    else route([[9, here()[1]], [9, rows[0].b], [shelf.l + 2, rows[0].b]], 22);
    rows.forEach((row, i) => { const back = i % 2 === 1, list = back ? [...row.e].reverse() : row.e; at(row.t + 30);
      list.forEach((e) => { const s = scene(e.dataset.scene, e, back); put(...s.first); s.draw(); }); at(row.b + (wide ? 250 : 70));
      if (rows[i + 1]) { const edge = back ? left : right; route([[edge, row.b], [edge, rows[i + 1].b], [back ? shelf.l : shelf.r, rows[i + 1].b]], wide ? 60 : 22); } });

    // 4. a sheet of paper, an open box, a taped box, the van: beside the four steps, there and back
    const stages = $$('.stages .art'), bow = W < 1100 ? 36 : 60; let back = rows.length % 2 === 0; const seam = place($('.steps')).t + (wide ? 46 : 26);
    { const s = scene(stages[0].dataset.scene, stages[0]); const near = wide ? Math.max(10, s.r.l - bow) : 9;
      if (wide && !back) { sweep(right, (here()[1] + seam) / 2, 0, 1, .6, .4); sweep(right - 130, seam, -1, 0, .5, .5); sweep(near + 150, seam, -1, 0, .3); sweep(near, seam + 150, 0, 1, .6, .5); sweep(near, s.first[1] - 70, 0, 1, .3, .3); sweep(...s.first, ...s.dir, .55, .55); } else if (!back) route([[right, here()[1]], [right, seam], [near, seam], [near, s.first[1]], s.first], 22); else route([[near, here()[1]], [near, s.first[1]], s.first], wide ? 60 : 22); }
    stages.forEach((e, i) => { const flip = i % 2 === 1, s = scene(e.dataset.scene, e, flip); if (i) { const edge = flip ? (wide ? s.r.r + bow : W - 9) : (wide ? Math.max(10, s.r.l - bow) : 9); if (wide) { sweep(edge, (here()[1] + s.first[1]) / 2, 0, 1, .6, .4); sweep(...s.first, ...s.dir, .4, .6); } else route([[edge, here()[1]], [edge, s.first[1]], s.first], 22); }
      at(s.r.t + 20); if (i === 3) rides.push([total]); s.draw(); at(s.r.b + 30); });

    // 5. the road round the whole country, across it, and out
    const map = scene('map', art('map')); { const edge = wide ? place(stages[3]).l - 44 : 9; if (wide) { sweep(Math.max(10, Math.min(edge, map.first[0] - 70)), map.first[1] - 60, 0, 1, .45, .4); sweep(...map.first, 1, 0, .6, .5); } else route([[edge, here()[1]], [edge, map.first[1] - 4], map.first], 22); }
    at(map.r.t + 20); map.draw(); at(map.r.b + 30);

    // 6. what was paid: the line is the string the price tags hang on, row by row, there and back
    const tags = $$('.tags li').map(place); let side6 = 0;
    if (tags.length) { const strung = []; tags.forEach((r) => { const row = strung.find((q) => Math.abs(q.t - r.t) < 8); row ? row.e.push(r) : strung.push({ t: r.t, b: r.b, e: [r] }); });
      const rack = place($('.tags')), l6 = wide ? Math.max(10, rack.l - side) : 9, r6 = wide ? Math.min(W - 10, rack.r + side) : W - 9; const low = strung[0].t - 26; let back6 = !wide;
      if (wide) { sweep(l6, (here()[1] + low) / 2, 0, 1, .5, .4); route([[l6, low], [l6 + 60, low]], 50); } else route([[here()[0], map.r.b + 15], [r6, map.r.b + 15], [r6, low], [r6 - 12, low]], 16);
      strung.forEach((row, i) => { const y = row.t - 26; at(y - 30); (back6 ? [...row.e].reverse() : row.e).forEach((r) => { const cx = (r.l + r.r) / 2; route([[cx, y], [cx, r.t + 17]], 0);
        fills.push({ from: total, over: 160, colour: KRAFT, dx: 0, dy: 0, top: r.t, foot: r.b, q: [[r.l, r.t + 24], [r.l + 24, r.t], [r.r - 24, r.t], [r.r, r.t + 24], [r.r, r.b], [r.l, r.b]] }); put(cx, y); });
        at(row.b); const edge = back6 ? l6 : r6; if (strung[i + 1]) { const next = strung[i + 1].t - 26; route([[edge, y], [edge, next], [edge + (back6 ? 12 : -12), next]], wide ? 26 : 12); back6 = !back6; } else side6 = edge; }); }

    // 7. it lands on the label and rules its frame, one field after another
    const label = $$('.label').find((e) => !e.hidden); const box = place(label), inset = 0; const lx = box.l + inset, rx = box.r - inset;
    if (side6) { const seam6 = place($('.parcel')).t - 34, turn = wide ? Math.max(10, lx - 46) : lx, way = [[side6, here()[1]], [side6, seam6]]; if (Math.abs(side6 - turn) > 4) way.push([turn, seam6]); route([...way, [turn, box.t], [lx + 20, box.t]], wide ? 34 : 9); } else if (wide) { const turn = Math.max(10, lx - 46); sweep(turn, (here()[1] + box.t) / 2 + 40, 0, 1, .5, .4); route([[turn, box.t], [lx + 20, box.t]], 40); } else route([[here()[0], map.r.b + 15], [W - 9, map.r.b + 15], [W - 9, box.t - 30], [lx, box.t - 30], [lx, box.t]], 16);
    rides[0].push(total); kraft = place($('.parcel'));
    const parts = $$('.cell', label); let atLeft = true;
    parts.forEach((cell, i) => { const c = place(cell), top = c.t, foot = i === parts.length - 1 ? box.b : c.b; at(Math.min(top + 40, box.b)); const x0 = atLeft ? lx : rx, x1 = atLeft ? rx : lx; const split = cell.classList.contains('cell-two') && cell.children.length === 2 && wide ? place(cell.children[1]).l - 28 : 0; const last = i === parts.length - 1, r0 = i ? 0 : 4, r1 = last ? 4 : 0;
      const pts = [[...here(), 0]]; if (!i && !wide) pts[0][2] = 0; pts.push([x1, top, r0], [x1, foot, r1]); if (split) pts.push([split, foot, 0], [split, top, 0], [split, foot, 0]); pts.push([x0, foot, r1], [x0, top, r0]); if (!i) pts.push([x0 + (atLeft ? 20 : -20), top, 0], [x0, top, 0]); if (!last) pts.push([x0, foot, 0]);
      const out = []; corners(pts, out); out.forEach((p) => put(...p)); at(foot); });
    frameEnd = total;

    // 8. sent: the line signs the label off with a tick
    const sign = $('.sign', label);
    if (sign) { const r = place(sign), cx = (f) => r.l + r.w * f, cy = (f) => r.t + r.h * f; route([[lx, box.b], [r.l - 10, box.b]], 0); sweep(cx(.12), cy(.5), .55, .83, .4, .3); route([[cx(.36), cy(.94)], [cx(.98), cy(.04)]], 6); stations[stations.length - 1] = [total, Math.max(stations[stations.length - 2][1] + 1, box.b - H * .3)]; }

    // 9. it leaves the parcel and goes on in the dark: the telephone with its card out, and the question
    const sim = art('sim'), ask = art('ask');
    if (sim && ask) { const s = scene('sim', sim), q = scene('ask', ask), gutter = wide ? Math.max(10, place($('.prepare .wrap')).l - 44) : 9; lift(lx, box.b); at(Math.max(stations[stations.length - 1][1] + 1, box.b + 20));
      if (wide) { route([[lx, box.b + 50]], 0); sweep(gutter, (box.b + s.first[1]) / 2, 0, 1, .5, .4); sweep(...s.first, ...s.dir, .5, .5); }
      else route([[lx, box.b + 20], [gutter, box.b + 20], [gutter, s.first[1]], s.first], 9);
      at(s.r.t + 20); s.draw(); at(s.r.b + 30); const top = place($('.ask')).t + (wide ? 40 : 26);
      if (wide) { const turn = here()[0] + 40; sweep(turn, here()[1] + 44, 0, 1, .55); route([[turn, top], [gutter, top], [gutter, q.first[1] - 30]], 44); sweep(...q.first, 0, -1, .8, .8); }
      else route([[W - 9, here()[1]], [W - 9, top], [gutter, top], [gutter, q.first[1] + 50], [q.first[0], q.first[1] + 50], q.first], 18);
      at(q.r.t + 30); q.draw(); at(q.r.b + 20); }

    wobble(); hang(laptop, before, after); const N = X.length; inkFrom = N - 1; for (let i = N - 1; i > 0 && Y[i] > kraft.t; i--) inkFrom = i; // from the parcel's edge on it runs on paper
    inkTo = N; for (let i = N - 1; i > 0 && Y[i] > kraft.b; i--) inkTo = i; // and below the parcel in the dark again
    bounds = []; for (let i = 0; i < N; i += 32) { let a = Infinity, b = -Infinity; for (let k = i; k <= Math.min(N - 1, i + 32); k++) { a = Math.min(a, Y[k]); b = Math.max(b, Y[k]); } bounds.push([i, a, b]); }
  }
  /* the hand: long strokes are cut into short ones and swayed by less than a pixel */
  function wobble() { const nx = [], ny = [], nl = [], up = new Set(lifts); lifts = [];
    for (let i = 0; i < X.length; i++) { const steps = i && !up.has(i) ? Math.max(1, Math.ceil((L[i] - L[i - 1]) / 14)) : 1; for (let k = 1; k <= steps; k++) { const t = i ? k / steps : 1, j = i ? i - 1 : 0; if (up.has(i)) lifts.push(nx.length); const x = X[j] + (X[i] - X[j]) * t, y = Y[j] + (Y[i] - Y[j]) * t, l = L[j] + (L[i] - L[j]) * t; nx.push(x + sway(y * 1.3 + x * .21)); ny.push(y + sway(x * 1.1 + y * .17 + 50)); nl.push(l); } } X = nx; Y = ny; L = nl; }

  /* The tag on its string: which points of the line hang, and how far each follows. The string gives way from its crest down, the tag is stiff. */
  function hang({ map }, from, to) { const { crest, pin, rigid, fill } = SCENES.laptop.swing, [cx, cy] = map(crest), [px, py] = map(pin), stiff = map([0, rigid])[1], floor = map([0, 200])[1]; hung = { px, py, turn: 0, points: [], fill: fills.find((f) => f.name === fill) };
    for (let i = 0; i < X.length && L[i] <= to; i++) if (L[i] >= from && X[i] > cx && Y[i] > cy && Y[i] < floor) hung.points.push([i, X[i], Y[i], Math.min(1, (Y[i] - cy) / (stiff - cy))]); }
  function turn(degrees) { if (!hung || degrees === hung.turn) return; hung.turn = degrees; const a = degrees * Math.PI / 180; for (const [i, x, y, share] of hung.points) { const s = Math.sin(a * share), c = Math.cos(a * share), dx = x - hung.px, dy = y - hung.py; X[i] = hung.px + dx * c - dy * s; Y[i] = hung.py + dx * s + dy * c; } }
  /* paper and word of the tag turn as one: the canvas is turned for them */
  const tilted = (paint) => { if (!hung?.turn) return paint(); g.save(); g.translate(hung.px, hung.py); g.rotate(hung.turn * Math.PI / 180); g.translate(-hung.px, -hung.py); paint(); g.restore(); };

  /* how much of the line belongs to this place of the page: the pen keeps to about three quarters of the window's height */
  function due() { if (still.matches) return total; const y = scrollY + H * .78; if (signed && y >= stations[stations.length - 1][1] - H * .3) return total;
    for (let i = 1; i < stations.length; i++) if (y < stations[i][1]) { const [l0, y0] = stations[i - 1], [l1, y1] = stations[i]; return i === 1 ? l1 : l0 + (l1 - l0) * (y - y0) / (y1 - y0); } return stations.length ? stations[stations.length - 1][0] : 0; }

  function draw() {
    if (!kraft) return; if (!lit && shown > litFrom) { lit = true; art('laptop').classList.add('lit'); } const top = Math.max(0, scrollY - SPARE), view = canvas.height / dpr; canvas.style.transform = `translateY(${top}px)`; g.setTransform(dpr, 0, 0, dpr, 0, -top * dpr); g.clearRect(0, top, W, view); const foot = top + view;
    const flat = (dark) => { for (const f of fills) { if ((f.colour === PLATE) !== dark || f.from > shown || f.foot < top || f.top > foot) continue; g.globalAlpha = Math.min(1, (shown - f.from) / f.over + .001); g.fillStyle = f.colour; const paint = () => { g.beginPath(); f.q.forEach((p, i) => (i ? g.lineTo(p[0] + f.dx, p[1] + f.dy) : g.moveTo(p[0] + f.dx, p[1] + f.dy))); g.fill(); }; f === hung?.fill ? tilted(paint) : paint(); } g.globalAlpha = 1; };
    flat(false);
    for (const w of words) if (w.from < shown && w.y > top && w.y < foot + 40) { g.globalAlpha = Math.min(1, (shown - w.from) / 160); g.fillStyle = TEXT; g.font = `700 ${w.size}px Onest, sans-serif`; g.textAlign = 'center'; tilted(() => g.fillText(w.text, w.x, w.y)); g.globalAlpha = 1; }
    let a = 0, b = L.length - 1; while (a < b) { const m = (a + b + 1) >> 1; L[m] <= shown ? a = m : b = m - 1; } const end = a;
    let x = X[end], y = Y[end]; if (end < L.length - 1 && !lifts.includes(end + 1)) { const t = (shown - L[end]) / (L[end + 1] - L[end] || 1); x += (X[end + 1] - x) * t; y += (Y[end + 1] - y) * t; }
    const trace = (from, to) => { const path = new Path2D(); let pen = -1; for (const [i, lo, hi] of bounds) { const p = Math.max(i, from), z = Math.min(to, i + 32); if (p > to) break; if (z < p || hi < top - 12 || lo > foot + 12) continue; if (pen !== p) path.moveTo(X[p], Y[p]); for (let k = p + 1; k <= z; k++) lifts.includes(k) ? path.moveTo(X[k], Y[k]) : path.lineTo(X[k], Y[k]); pen = z; } if (to === end) { if (pen !== end) path.moveTo(X[end], Y[end]); path.lineTo(x, y); } return path; };
    const stroke = (path, colour, wide, how = 'source-over', faint = 1) => { g.globalCompositeOperation = how; g.globalAlpha = faint; g.strokeStyle = colour; g.lineWidth = wide; g.stroke(path); };
    const dot = (colour, wide, how = 'source-over', faint = 1) => { g.globalCompositeOperation = how; g.globalAlpha = faint; g.fillStyle = colour; g.beginPath(); g.arc(x, y, wide, 0, 7); g.fill(); };
    const pen = !still.matches && x > -10, ride = pen && rides[0] && shown > rides[0][0] && shown < rides[0][1], tip = pen && !ride, dark = end <= inkFrom || end >= inkTo; g.lineJoin = g.lineCap = 'round';
    /* Ink where the canvas already holds a lit thing, chalk where it is still empty: the canvas itself tells the two apart, so
       nothing is clipped or measured. The glow is two wide faint strokes under the chalk: a blur would cost every frame. */
    if (top < kraft.t || foot > kraft.b) { const path = trace(0, Math.min(end, inkFrom)), on = 'source-atop', under = 'destination-over'; if (end >= inkTo) path.addPath(trace(inkTo, end)); stroke(path, INK, thick, on); if (tip && dark) dot(INK, thick * 2, on); stroke(path, CHALK, thick, under); if (tip && dark) { dot(CHALK, thick * 2, under); dot(CHALK, thick * 4.5, under, .22); } GLOW.forEach(([wide, faint]) => stroke(path, CHALK, thick * wide, under, faint)); g.globalCompositeOperation = under; flat(true); }
    if (end > inkFrom && foot > kraft.t) { stroke(trace(inkFrom, Math.min(end, inkTo)), INK, thick); if (tip && !dark) dot(INK, thick * 2); }
    if (ride) { const s = W >= 900 ? 11 : 8, box = new Path2D(); box.rect(x - s, y - s, s * 2, s * 2); g.globalCompositeOperation = 'source-over'; g.globalAlpha = 1; g.fillStyle = TAPE; g.fill(box); box.moveTo(x, y - s); box.lineTo(x, y + s); stroke(box, INK, thick * .8); }
    g.globalCompositeOperation = 'source-over'; g.globalAlpha = 1;
  }
  let dpr = 1, asked = 0, last = 0, slow = true;
  function size() { dpr = Math.min(2, devicePixelRatio || 1); const w = Math.round(W * dpr), h = Math.round((innerHeight + SPARE * 2) * dpr); if (canvas.width !== w || canvas.height < h || canvas.height > h + 200 * dpr) { canvas.width = w; canvas.height = h; canvas.style.width = W + 'px'; canvas.style.height = h / dpr + 'px'; } }
  /* One frame. In the opening the pen goes at its own pace; otherwise it hurries after the place it is due at. When it is there and the tag hangs still, nothing runs any more. */
  function frame(now) { asked = 0; if (still.matches) opening = swung = null; if (opening === 'wait') { last = 0; return; } const dt = Math.min(50, now - last || 16); last = now; const goal = due(), gap = goal - shown;
    if (opening !== null) { opening += dt; shown = goal * pace(opening / OPENING); if (opening >= OPENING) { opening = null; slow = false; } }
    else { shown = still.matches || Math.abs(gap) < 1 ? goal : shown + gap * (1 - Math.exp(-dt / (slow ? 420 : signed && goal === total ? 260 : 110))); if (slow && Math.abs(gap) < 30) slow = false; }
    if (swung !== null && hung?.fill && shown > hung.fill.from) { swung += dt; if (swung >= SWING) swung = null; } turn(swing(swung || 0)); draw(); if (opening !== null || swung || shown !== goal) ask(); else { last = 0; glass?.wake(); } }
  const ask = () => { asked ||= requestAnimationFrame(frame); };
  const rebuild = () => { build(); size(); if (opening > 0) shown = due() * pace(opening / OPENING); if (shown > total) shown = total; turn(swing(swung || 0)); draw(); ask(); }; // drawn at once: a canvas of a new size is empty, and a frame without the line is a blink
  const follow = () => { slow = false; if (opening === 'wait') swung = null; opening = null; ask(); }; // the visitor does something: the pen follows the page from where it is
  let late = 0; const later = () => { cancelAnimationFrame(late); late = requestAnimationFrame(rebuild); };
  addEventListener('scroll', follow, { passive: true }); addEventListener('resize', later); still.addEventListener('change', ask); new ResizeObserver(later).observe(document.body); rebuild(); document.fonts?.ready.then(later);
  /* The opening waits for the faces of the words (not for long: a slow one may come while the pen is on its way), for the first paint and
     for the words to rise. A hidden tab gives no frames, so it waits there by itself. */
  if (opening && kraft) { addEventListener('keydown', () => opening !== null && follow()); $('.hero .button')?.addEventListener('pointerdown', () => opening !== null && follow());
    const face = Promise.race([document.fonts?.ready, new Promise((go) => setTimeout(go, 1200))]); face.then(() => requestAnimationFrame(() => requestAnimationFrame(() => setTimeout(() => { if (opening === 'wait') { opening = 0; ask(); } }, 260)))); }
  return { sign() { signed = true; rebuild(); }, unsign() { signed = false; rebuild(); } };
})();
