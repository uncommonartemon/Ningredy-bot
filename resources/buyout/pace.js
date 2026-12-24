/* The pace of the first screen, apart from anything a browser gives, so that it can be tested: how the pen runs through the
   opening, how the price tag swings, what the pen draws on the laptop's screen and when. Times are milliseconds. */
export const OPENING = 2500; // the pen's way from the edge of the page to the end of the desk
export const SWING = 1700;   // the tag, from the moment it hangs to the moment it is still
const clamp = (t) => Math.min(1, Math.max(0, t));

/* How much of the way is done at t (0 to 1). A hand takes up its speed, keeps it and lets it go: the speed grows over the first
   part GET, falls over the last part LET, and is the same in between. */
const GET = .24, LET = .32, ramp = (u) => u ** 3 - u ** 4 / 2;
export const pace = (t) => { t = clamp(t); const whole = 1 - (GET + LET) / 2; return (t < GET ? GET * ramp(t / GET) : t <= 1 - LET ? t - GET / 2 : whole - LET * ramp((1 - t) / LET)) / whole; };

/* The angle of the tag in degrees: it begins at rest and ends at rest, two swings and no more. */
export const swing = (ms) => { const t = ms / SWING; return t <= 0 || t >= 1 ? 0 : 13 * Math.sin(t * Math.PI * 4) * (1 - t) ** 2; };

/* One outline on the laptop's screen. Only `draw` and `wipe` need frames; `hold` and `rest` are one timer each. */
export const STAGES = [['draw', 900], ['hold', 2800], ['wipe', 480], ['rest', 420]];
export const moves = (stage) => stage % 2 === 0;
/* which part of the outline is on the screen: the pen draws it from its beginning, and it runs out the same way */
export const reach = (stage, ms) => { const part = pace(ms / STAGES[stage][1]); return [[0, part], [0, 1], [part, 1], [1, 1]][stage]; };
/* what follows a stage; null when nothing does: a single outline is drawn once and stays */
export const after = ({ kind, stage }, count) => (count < 2 ? null : stage < STAGES.length - 1 ? { kind, stage: stage + 1 } : { kind: (kind + 1) % count, stage: 0 });
/* the kinds named in data-kinds, in their order; a name there is no outline for is passed over */
export const chosen = (list, known) => [...new Set((list || '').split(/[\s,]+/))].filter((kind) => Object.hasOwn(known, kind));

/* the hand: a stroke is swayed by about a pixel */
export const sway = (l) => Math.sin(l / 47) * .5 + Math.sin(l / 19 + 1.3) * .32 + Math.sin(l / 101 + 4) * .5;
