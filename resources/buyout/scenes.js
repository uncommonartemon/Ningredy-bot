/* What the line of the buyout page draws.
   Every scene is path data in its own small box [w, h]; the last row of the box is the ground the line travels on.
   Words of the data:  x,y  a point of a run of straight strokes;  Rn  corners from here on are rounded by n;
   C x,y x,y x,y  a curve;  O x,y r a b  a turn round x,y from angle a to b (degrees);  =name  a flat field may appear now. */
/* One pen, two lights: on the dark desk the line is chalk with a faint glow about it, on whatever is lit it is ink.
   LIT is what shines or is paper, PLATE is what only stands in the dark. */
export const CHALK = '#9db0ff', INK = '#2338c9', GLOW = [[2.8, .2], [6, .08]], TEXT = '#161b33', TAPE = '#f0dcb8';
export const PLATE = '#303c80';
export const KRAFT = '#cfae82';
const LIT = '#f7f3e9', RED = '#d92d21';
const n = (v) => Math.round(v * 10) / 10;
const scribble = (x0, x1, y, size, loops) => { let s = ''; const N = loops * 16, gap = (x1 - x0) / loops; for (let i = 0; i <= N; i++) { const t = i / N, a = t * loops * Math.PI * 2; s += n(x0 + (x1 - x0) * t + Math.sin(a) * gap * .34) + ',' + n(y - (1 - Math.cos(a)) * size * (.5 + .2 * Math.sin(i / 23))) + ' '; } return s; };
const chip = () => { // a processor: a square with legs on every side, standing on the ground
  const a = 40, b = 120, y0 = 38, leg = 12, N = 5, st = (b - a) / (N * 2 + 1); const p = [];
  const side = (f) => { for (let i = 0; i < N; i++) { const u = st * (1 + i * 2); p.push(f(u, 0), f(u, leg), f(u + st, leg), f(u + st, 0)); } };
  const Y = y0 + (b - a);
  side((u, o) => [a - o, Y - u]); p.push([a, y0]); side((u, o) => [a + u, y0 - o]); p.push([b, y0]); side((u, o) => [b + o, y0 + u]); p.push([b, Y]); side((u, o) => [b - u, Y + o]); p.push([a, Y]);
  return p.map(([x, y]) => n(x) + ',' + n(y)).join(' ');
};
/* the border of Czechia from its western corner: north and east to the southern tip of Moravia, then back along the south */
const land = '14,137 10,130 0,111 1,101 8,101 20,112 21,122 28,105 36,92 54,89 73,89 83,75 98,75 112,60 129,48 156,45 173,34 191,25 202,22 193,11 196,1 213,3 222,18 224,27 240,26 242,18 255,7 272,5 282,23 290,37 319,44 330,42 344,52 354,55 365,55 376,55 385,66 375,77 364,88 377,93 394,114 408,132 422,118 434,115 425,86 434,89 451,93 465,101 465,108 487,108 498,101 500,116 487,123 501,132 511,148 527,138 552,153 571,156 578,184 598,211 571,215 558,229 538,244 531,271 512,292 483,307 452,300 429,334', landBack = '399,312 354,316 324,301 284,285 259,279 255,314 231,337 198,344 173,334 154,314 125,289 98,266 83,241 50,223 27,178 36,156 14,137';

export const SCENES = {
  // the 480 of the screen: it lights up over that much of the line; `swing`: what hangs right of and below the first point turns about the second
  laptop: { box: [600, 396], glance: 'notebook', swing: { crest: [506, 5.5], pin: [546, 4], rigid: 58, fill: 'tag' }, fills: [['screen', LIT, '108,40 452,40 452,270 108,270', 480], ['tag', KRAFT, '534,60 562,60 588,92 588,176 508,176 508,92']], word: ['tag', 'Kč', 548, 143, 32],
    d: `0,396 R2 30,396 24,384 92,288 468,288 456,288 R7 464,304 100,304 92,318 474,318 482,332 82,332 72,348 R0 228,348 R3 224,372 338,372 334,348 R0 228,348 510,348 468,288 R14 468,24
        C 500,-14 552,8 548,74 O 548,80 6 -90 270 R4 548,60 562,60 588,92 588,176 508,176 508,92 534,60 R0 548,60 =tag 548,74 C 552,8 500,-14 468,24 R14 92,24 R0 92,270 108,270 R4 108,40 452,40 452,270 R0 108,270 =screen 92,270 92,288 24,384 536,384 510,348 536,384 530,396 30,396 600,396` },
  cracked: { box: [220, 400], tilt: -7, fills: [['body', LIT, '20,16 200,16 200,384 20,384']],
    d: `200,60 R24 200,384 20,384 20,16 R4 76,16 82,32 138,32 144,16 R24 200,16 R0 200,96 152,122 166,152 112,176 92,138 58,126 92,138 112,176 122,216 162,238 200,246 162,238 122,216 70,234 78,272 20,300 =body R24 20,384 R0 60,384 -20,384` },
  notebook: { box: [160, 130], d: '0,130 8,130 8,121 30,121 R6 30,34 130,34 R0 130,121 30,121 152,121 152,130 8,130 160,130', fills: [['end', LIT, '30,34 130,34 130,121 30,121']] },
  phone: { box: [160, 130], d: '0,130 R0 52,130 R9 52,16 R2 70,16 72,23 88,23 90,16 R9 108,16 R0 108,116 52,116 108,116 108,130 52,130 160,130', fills: [['end', LIT, '52,16 108,16 108,130 52,130']] },
  tablet: { box: [160, 130], d: '0,130 34,130 R9 34,8 126,8 R0 126,130 34,130 80,130 80,125 O 80,121 4 90 450 R3 80,125 80,112 43,112 43,18 117,18 117,112 R0 80,112 80,130 160,130', fills: [['end', LIT, '34,8 126,8 126,130 34,130']] },
  computer: { box: [160, 130], d: '0,130 R4 46,130 46,2 114,2 R0 114,20 58,20 58,32 114,32 114,46 58,46 114,46 114,88 100,88 O 80,88 20 0 360 88,88 O 80,88 8 0 360 114,88 114,130 160,130', fills: [['end', PLATE, '46,2 114,2 114,130 46,130']] },
  monitor: { box: [160, 130], d: '0,130 50,130 70,122 70,100 R5 8,100 8,12 152,12 152,100 R0 152,86 8,86 8,100 152,100 90,100 90,122 110,130 50,130 160,130', fills: [['end', LIT, '8,12 152,12 152,100 8,100']] },
  component: { box: [160, 130], d: `0,130 40,130 40,118 R0 ${chip()} 56,102 R3 56,54 104,54 104,102 56,102 R0 40,118 40,130 160,130`, fills: [['end', PLATE, '40,38 120,38 120,118 40,118'], ['end', KRAFT, '56,54 104,54 104,102 56,102']] },
  sheet: { box: [300, 240], fills: [['paper', LIT, '70,10 200,10 236,46 236,240 70,240']],
    d: `0,240 R0 70,240 R3 70,10 200,10 200,46 236,46 200,10 R0 236,46 236,240 =paper 70,240 70,78 ${scribble(92, 176, 78, 18, 6)} C 214,78 216,112 200,118 ${scribble(202, 100, 120, 18, 8)} C 78,120 78,162 96,164 ${scribble(98, 206, 164, 18, 8)} C 230,164 226,206 206,208 150,208 C 120,208 120,240 150,240 300,240` },
  open: { box: [300, 290], fills: [['back', '#b89668', '30,110 150,50 270,110 150,170'], ['front', KRAFT, '30,110 150,170 270,110 270,230 150,290 30,230']],
    d: `-10,230 R0 30,230 30,166 -10,146 30,110 150,170 110,206 30,166 110,206 150,170 190,206 270,166 310,146 270,110 150,170 =front 270,110 306,54 186,-6 150,50 150,118 150,50 270,110 150,50 30,110 =back -6,54 114,-6 150,50 30,110 150,170 150,290 30,230 150,290 270,230 270,166 270,230 310,230` },
  closed: { box: [300, 290], fills: [['box', KRAFT, '30,110 150,50 270,110 270,230 150,290 30,230'], ['tape', TAPE, '76,133 196,73 222,86 102,146 102,184 76,171'], ['tape', LIT, '182,196 244,165 244,206 182,237'], ['tape', RED, '222,182 238,174 238,190 222,198']],
    d: `-10,230 R0 30,230 30,110 150,50 270,110 270,230 150,290 30,230 150,290 150,170 30,110 =box 150,170 270,110 150,170 102,146 102,184 95,174 89,184 83,168 76,171 76,133 196,73 222,86 102,146 =tape 150,170 270,110 270,230 310,230` },
  van: { box: [330, 190], fills: [['van', PLATE, '22,46 214,46 246,46 278,108 308,122 308,166 22,166'], ['van', KRAFT, '78,88 122,88 122,132 78,132'], ['van', RED, '94,88 106,88 106,132 94,132']],
    d: `0,190 R0 84,190 244,190 O 244,168 22 90 450 O 244,168 22 90 0 R5 308,168 308,122 278,108 246,46 R0 214,46 214,108 278,108 214,108 214,46 R5 22,46 22,168 R0 62,168 =van O 84,168 22 180 540 O 84,168 22 180 0 222,168 O 244,168 22 180 90 330,190` },
  map: { box: [600, 345], fills: [['land', PLATE, `${land} ${landBack}`]],
    d: `R3 ${land} ${landBack} =land C 60,160 96,130 142,150 C 214,184 150,226 226,234 C 316,240 238,100 332,112 C 430,124 330,226 392,246 C 446,264 429,300 429,334` }
};
/* before a thing is sent: a telephone with its SIM taken out */
SCENES.sim = { box: [300, 250], fills: [['phone', LIT, '62,14 178,14 178,250 62,250'], ['card', TAPE, '210,66 262,66 284,88 284,166 210,166']],
  d: `0,250 R0 62,250 R20 62,14 R3 98,14 104,26 136,26 142,14 R20 178,14 R0 178,116 210,116 R6 210,66 262,66 284,88 284,166 210,166 R0 210,116 R4 226,116 226,96 268,96 268,140 226,140 226,116 R0 268,116 247,116 247,96 247,140 247,116 210,116 =card 178,116 R20 178,250 R0 62,250 =phone 300,250` };
/* the questions: the line asks one itself, and the point under it is a parcel */
SCENES.ask = { box: [220, 300], fills: [['box', KRAFT, '78,232 142,232 142,296 78,296'], ['box', TAPE, '102,232 118,232 118,254 102,254']],
  d: `24,104 C 20,44 58,10 110,10 C 164,10 198,46 198,88 C 198,146 110,146 110,204 =box R0 110,232 R3 142,232 142,296 78,296 78,232 110,232 R0 102,232 102,254 118,254 118,232` };
/* the page that is not there: the line loses its way before it finds the parcel */
SCENES.lost = { box: [1200, 290], fills: [['box', KRAFT, '830,110 950,50 1070,110 1070,230 950,290 830,230'], ['box', TAPE, '876,133 996,73 1022,86 902,146 902,184 876,171']],
  d: `-400,230 C -100,230 60,250 190,190 C 330,120 420,20 330,10 C 230,0 230,200 380,210 C 540,220 560,40 440,50 C 330,60 380,250 530,240 C 690,228 640,70 560,100 C 480,132 560,268 680,246 C 750,234 770,230 830,230 R0 830,110 950,50 1070,110 1070,230 950,290 830,230 950,290 950,170 830,110 =box 950,170 1070,110 950,170 902,146 902,184 895,174 889,184 883,168 876,171 876,133 996,73 1022,86 902,146 950,170 1070,110 1070,230 C 1200,230 1300,190 1700,200` };

/* What the pen draws on the laptop's lit screen: one outline for each kind of thing that is bought, by the same names as the shelf.
   Here the pen may lift: every string is a stroke. */
export const GLANCES = {
  notebook: ['50,86 R8 58,8 170,16 162,94 R0 50,86', '66,78 R3 72,18 160,25 153,84 66,78', '50,86 R5 12,118 128,132 162,94', '12,118 R4 12,125 128,139 162,101 162,94', '52,95 R0 146,103', '42,104 137,112', '66,115 R0 60,121 94,125 100,118 66,115'],
  phone: ['91,134 R13 57,130 75,1 143,10 125,139 91,134', '99,16 116,19', '80,122 105,125'],
  tablet: ['94,136 R10 44,136 44,4 142,4 142,136 94,136', '54,17 R0 132,17 132,116 54,116 54,17', 'O 93,126 3.5 -90 270', '158,116 R0 158,26 R4 158,16 168,16 R0 168,116 163,130 158,116 168,116'],
  computer: ['82,16 R0 46,7 46,124 82,137 82,16 154,7 154,123 82,137', '46,7 116,0 154,7', 'O 64,29 5 -90 270', '55,50 73,55', '55,61 73,66', '55,72 73,77', '94,30 R3 143,24 143,109 94,119 R0 94,30', 'O 118,55 15 -90 270', 'O 118,55 4 90 450', '94,88 R2 131,82 131,92 94,98'],
  monitor: ['100,102 R7 16,102 16,4 184,4 184,102 100,102', '16,88 184,88', '88,102 R0 85,126 R4 62,134 138,134 R0 115,126 112,102'],
  component: ['8,38 R3 192,38 R0 192,56 187,56 187,66 192,66 192,104 112,104 112,96 104,96 104,104 8,104 8,66 13,66 13,56 8,56 8,38', ...[24, 62, 112, 150].map((x) => `${x},50 R2 ${x + 26},50 ${x + 26},80 ${x},80 R0 ${x},50`), ...[18, 30, 42, 54, 66, 78, 90, 122, 134, 146, 158, 170, 182].map((x) => `${x},91 ${x},103`)]
};
/* the strokes of one outline as points in the middle of the field [left, top, right, bottom], k being the scale of the laptop */
export const glance = (kind, [l, t, r, b], k) => { const size = k * 1.2, x0 = (l + r) / 2 - 100 * size, y0 = (t + b) / 2 - 70 * size; return GLANCES[kind].map((d) => pointsOf({ d }).points.map(([x, y]) => [x0 + x * size, y0 + y * size])); };

/* path data -> points of the scene's own box, and at which point each flat field may appear */
export const pointsOf = (scene) => {
  if (scene.points) return scene; const out = [], marks = {}; let run = [], round = 0; const words = scene.d.split(/\s+/).filter(Boolean); const pair = (w) => w.split(',').map(Number);
  const flush = () => { corners(run, out); run = run.length ? [[...run[run.length - 1].slice(0, 2), 0]] : []; };
  for (let i = 0; i < words.length; i++) { const w = words[i];
    if (w[0] === 'R') round = +w.slice(1);
    else if (w[0] === '=') { flush(); marks[w.slice(1)] = out.length - 1; }
    else if (w === 'C') { flush(); const from = out[out.length - 1], [a, b, c] = [pair(words[++i]), pair(words[++i]), pair(words[++i])]; curve(from, a, b, c, out); run = [[...c, 0]]; }
    else if (w === 'O') { flush(); const [x, y] = pair(words[++i]), r = +words[++i], a = +words[++i], b = +words[++i], N = Math.max(6, Math.ceil(Math.abs(b - a) / 12)); for (let k = 0; k <= N; k++) { const t = (a + (b - a) * k / N) * Math.PI / 180; out.push([x + Math.cos(t) * r, y + Math.sin(t) * r]); } run = [[...out[out.length - 1], 0]]; }
    else { const p = pair(w); run.push([p[0], p[1], round]); } }
  flush(); marks.end = out.length - 1; scene.points = out; scene.marks = marks; return scene;
};
/* a run of straight strokes with its corners rounded; a stroke that turns straight back keeps its end */
export const corners = (run, out) => run.forEach((p, i) => {
  const a = run[i - 1], b = run[i + 1]; if (!a || !b || !p[2]) { out.push([p[0], p[1]]); return; }
  const la = Math.hypot(a[0] - p[0], a[1] - p[1]), lb = Math.hypot(b[0] - p[0], b[1] - p[1]); const dot = ((a[0] - p[0]) * (b[0] - p[0]) + (a[1] - p[1]) * (b[1] - p[1])) / (la * lb || 1);
  if (dot > .985 || dot < -.999) { out.push([p[0], p[1]]); return; }
  const r = Math.min(p[2], la / 2, lb / 2), s = [p[0] + (a[0] - p[0]) * r / la, p[1] + (a[1] - p[1]) * r / la], e = [p[0] + (b[0] - p[0]) * r / lb, p[1] + (b[1] - p[1]) * r / lb], k = .55;
  curve(s, [s[0] + (p[0] - s[0]) * k, s[1] + (p[1] - s[1]) * k], [e[0] + (p[0] - e[0]) * k, e[1] + (p[1] - e[1]) * k], e, out, true);
});
export const curve = (p, a, b, q, out, first) => { const N = Math.max(5, Math.min(48, Math.ceil((Math.hypot(a[0] - p[0], a[1] - p[1]) + Math.hypot(b[0] - a[0], b[1] - a[1]) + Math.hypot(q[0] - b[0], q[1] - b[1])) / 9))); for (let i = first ? 0 : 1; i <= N; i++) { const t = i / N, u = 1 - t; out.push([u * u * u * p[0] + 3 * u * u * t * a[0] + 3 * u * t * t * b[0] + t * t * t * q[0], u * u * u * p[1] + 3 * u * u * t * a[1] + 3 * u * t * t * b[1] + t * t * t * q[1]]); } };
