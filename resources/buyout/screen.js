/* What the pen draws on the screen of the first laptop: outlines of what is bought, one after another. A small canvas of its own
   lies over the lit field, so the page's large one is not touched. Frames are asked for only while a stroke is being drawn or
   wiped; between them there is one timer, and nothing at all while the laptop is out of sight or the tab is hidden. */
import { after, chosen, moves, reach, STAGES, sway } from './pace.js';
import { glance, GLANCES, INK } from './scenes.js';

export function screen(host, art) {
  const kinds = chosen(art.dataset.kinds, GLANCES); if (!kinds.length) return { place() {}, wake() {} };
  const canvas = host.appendChild(document.createElement('canvas')), g = canvas.getContext('2d'), still = matchMedia('(prefers-reduced-motion: reduce)'); canvas.className = 'glance';
  let box = null, strokes = [], total = 0, at = { kind: 0, stage: 0 }, spent = 0, awake = false, seen = false, over = false, asked = 0, timer = 0, last = 0;

  /* the strokes of the outline in the layer's own pixels, cut short and swayed like the line of the page */
  function lay() { strokes = []; total = 0; const { l, t, r, b, k } = box;
    for (const points of glance(kinds[at.kind], [0, 0, r - l, b - t], k)) { const out = []; points.forEach(([x, y], i) => { const [px, py] = points[i - 1] || [x, y], d = Math.hypot(x - px, y - py), steps = Math.max(1, Math.ceil(d / 14)); if (i && d < .05) return;
      for (let s = i ? 1 : steps; s <= steps; s++) { const u = px + (x - px) * s / steps, v = py + (y - py) * s / steps; out.push([u + sway((v + t) * 1.3 + (u + l) * .21), v + sway((u + l) * 1.1 + (v + t) * .17 + 50), total + d * s / steps]); } total += d; }); strokes.push(out); } }
  function draw() { g.clearRect(0, 0, box.r - box.l, box.b - box.t); const [from, to] = reach(at.stage, spent).map((part) => part * total); if (to <= from) return; g.beginPath();
    for (const points of strokes) for (let i = 1; i < points.length; i++) { const [x0, y0, l0] = points[i - 1], [x1, y1, l1] = points[i]; if (l1 <= from || l0 >= to) continue; const a = Math.max(0, (from - l0) / (l1 - l0)), b = Math.min(1, (to - l0) / (l1 - l0)); if (i === 1 || a > 0) g.moveTo(x0 + (x1 - x0) * a, y0 + (y1 - y0) * a); g.lineTo(x0 + (x1 - x0) * b, y0 + (y1 - y0) * b); }
    g.stroke(); }

  function frame(now) { asked = 0; spent += Math.min(50, now - last || 16); last = now; if (spent < STAGES[at.stage][1]) { draw(); run(); } else { spent = STAGES[at.stage][1]; draw(); next(); } }
  function next() { timer = last = 0; const then = after(at, kinds.length); if (!then) { over = true; return; } const other = then.kind !== at.kind; at = then; spent = 0; if (other) lay(); run(); }
  function run() { if (asked || timer || over || !box || !awake || !seen || document.hidden || still.matches) return; if (moves(at.stage)) asked = requestAnimationFrame(frame); else timer = setTimeout(next, STAGES[at.stage][1]); }
  function stop() { cancelAnimationFrame(asked); clearTimeout(timer); asked = timer = last = 0; }
  /* asked to stand still: the first outline, whole */
  const calm = () => { if (still.matches) { stop(); at = { kind: 0, stage: 1 }; spent = 0; if (box) { lay(); draw(); } } else run(); };

  new IntersectionObserver(([e]) => { seen = e.isIntersecting; seen ? run() : stop(); }, { threshold: .25 }).observe(art);
  document.addEventListener('visibilitychange', () => (document.hidden ? stop() : run())); still.addEventListener('change', calm); calm();
  return {
    /* called whenever the line is laid anew: the lit field in the page's pixels, the scale of the scene and the
       weight of the line. The layer stands on whole pixels, or its strokes would be softer than the line's. */
    place(given) { const field = { ...given, l: Math.round(given.l), t: Math.round(given.t), r: Math.floor(given.r), b: Math.floor(given.b) }, dpr = Math.min(2, devicePixelRatio || 1), same = box && dpr === box.dpr && ['l', 't', 'r', 'b', 'thick'].every((side) => box[side] === field[side]); if (same) return; box = { ...field, dpr }; const w = box.r - box.l, h = box.b - box.t; canvas.width = Math.round(w * dpr); canvas.height = Math.round(h * dpr);
      Object.assign(canvas.style, { left: box.l + 'px', top: box.t + 'px', width: w + 'px', height: h + 'px' }); g.setTransform(dpr, 0, 0, dpr, 0, 0); g.strokeStyle = INK; g.lineWidth = box.thick; g.lineCap = g.lineJoin = 'round'; lay(); draw(); run(); },
    /* the first screen is drawn and the line is at rest: from here on the outlines may come */
    wake() { if (!awake) { awake = true; run(); } },
  };
}
