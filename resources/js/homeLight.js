// When the blocks of the start page light up (decision of 2026-12-23). A block comes in dim at the
// window's lower edge and brightens with the scroll. What is read or pressed is at its full light
// while it still stands in the lower part of the window: the eye never meets a dim price, and a
// visitor who scrolls fast does not pass a block before it is lit.

/** The place of a block's top, as a share of the window's height, by which the block is fully lit. */
export const LIT_BY = 0.78;

/** The way a block goes while it lights up, in ScrollTrigger's words. */
export const LIGHT = { start: 'top 100%', end: `top ${LIT_BY * 100}%` };
