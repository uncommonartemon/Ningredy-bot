---
name: web-design
description: Design system and motion rules for the Ningredy storefront (Vue 3 + Inertia + Tailwind 4). Use when building or restyling any page, component, or transition in resources/js.
---

# Ningredy storefront design

The catalog sells laptops and components. The product photography is the
product: every search in this project exists to obtain clean, high-resolution
frames, so the interface's job is to get out of their way and make them look
expensive. Chrome competes with photos; restraint sells them.

## The mood, in one line

**Precision instrument, not a shop.** Dark, quiet, technical — closer to a
hardware configurator or a trading terminal than to a marketplace. Cyan is the
only loud colour and it is used like a laser pointer: rarely, and always to
mean "this, here".

Naming the mood matters more than any single rule below. When a choice is
ambiguous, ask which option a precision instrument would make.

## Tokens

Defined in `resources/css/app.css` on `:root`. Never hardcode a hex that
duplicates one of these; add a token instead.

| token | role |
| --- | --- |
| `--bg` `#080a10` | page ground, near-black with a blue cast |
| `--panel` / `--panel-solid` / `--panel-soft` | raised surfaces, in that order of elevation |
| `--line` / `--line-bright` | hairlines; the bright one only on focus/active |
| `--text` / `--muted` | body text and everything secondary |
| `--accent` `#52f6da` | the laser: one accent per screen region, never two competing |
| `--violet` `#9277ff` / `--blue` `#50a8ff` | ambient gradients and data accents only, never CTAs |

Type: **Space Grotesk** (`--display`) for headings, numbers and anything that
should read as machined; **Manrope** for body. Space Grotesk has no Cyrillic, so it
must not carry text that is translated into Ukrainian. The start page sets its poster
type in **Sofia Sans Extra Condensed** (Latin, Czech and Cyrillic; files in
`resources/fonts`); its lowercase Cyrillic uses Bulgarian letterforms, so use it in
capitals only.

## Rules that are not negotiable

1. **Photos get the light.** A product image sits on the darkest available
   surface with no border and no overlay tint. Gradients, glows and blurs
   belong behind panels, never on top of a photograph.
2. **One accent per region.** A card may glow, or its button may glow. Not
   both.
3. **Hairlines, not boxes.** Separation comes from a 1px `--line` and a change
   of elevation, not from heavy borders or drop shadows.
4. **Numbers are typeset.** Prices, specs and counts use `--display` with
   tabular figures so columns line up while filtering.
5. **Nothing moves without a reason.** In the catalog and on product pages motion
   explains a change of state — a filter applied, a portion joined, a card coming
   into view, a card opened.
   The start page is the exception by decision of 2026-11-25: it is a scene the
   visitor's scroll drives (see "The start page" below). Its first screen moves by itself until the visitor's first
   sign, to show that its tiles are things to press (decision of 2026-12-23).
6. **Empty states carry the same weight as full ones.** A catalog with no
   matches still shows structure, not a bare sentence.

## Motion

The library is GSAP (already a dependency) for in-page choreography, and the
browser's **View Transitions API** for anything that crosses a page boundary.

- Durations: 180–260ms for state, 420–520ms for entrance, never above 700ms.
- Easing: `power3.out` for entrances, `power2.out` for exits. Nothing bounces.
- Stagger between siblings: 40–50ms, capped so a 50-card grid does not take two
  seconds to appear.
- Respect `prefers-reduced-motion`: transitions collapse to a plain fade, and
  ambient loops stop entirely.
- A product card is shown the first time it enters the window (decision of 2026-12-05;
  `resources/js/cardReveal.js`, the `v-card-reveal` directive; the motion is `.card-reveal`
  in `app.css`): it rises from the side the scroll brings it from and its photo settles,
  once. Cards that came in together queue by rows, left to right. Give a list of cards this
  instead of animating the whole list on load: an entrance nobody sees is no entrance. The
  classes come off when the card has arrived, so they never meet the list's own moves, and
  while one page gives way to another the cards stand as they are.

### The start page's scroll scene

Below its first screen the start page is the one place where the scroll is the clock (decisions of 2026-11-25 and
2026-11-28). Its rules replace the durations above there:

- Everything behind the content lives on one canvas and is tied to the scroll: the line
  laptop, registration marks far behind it, and parts in flight. Depth is said three ways at
  once: pace (far is slower than the page, near is faster), size and line weight (near is
  larger and heavier), and strength (near is fainter). Nothing there runs by itself.
- Every line of the drawing is a stroke of its own with a flat end (decision of 2026-12-23): browsers hand a lone line
  to the graphics card as a rectangle and cut a path of many lines into triangles first, which took three times longer
  than the rest of the page. What changes on every frame of the scroll is moved directly (a `transform` on the element
  itself, no custom property others inherit) and lives in a small component, never in the state of the whole page;
  what is out of sight stands still.
- What is read or pressed is fully lit while it still stands in the lower quarter of the window, and a card beyond the
  screen's edge is never dim (`resources/js/homeLight.js`).
- A layer is added to `resources/js/depthField.js` as data (the flight plan), not as a new
  animation: a part has a place in the scroll, a place across the screen and a depth.
- A mouse wheel gets a gliding scroll (Lenis); a finger keeps the browser's own. With the
  glide on, a scene is scrubbed directly (`scrub: true`): easing it again smears it.
- The background stays behind the text: thin lines, never fills; fainter on a narrow screen,
  where it lies under the text itself.
- `prefers-reduced-motion` gets a still page: the marks stay, nothing follows the scroll.

### View transitions

Inertia swaps the page component in place, so wrap navigation in
`document.startViewTransition` and give the elements that persist across pages a
shared `view-transition-name`. The product image is the anchor: it should fly
from its card into the product page rather than fade out and back in.

A change of page shows both pages at once (decision of 2026-11-30): going deeper, the page
being left sinks back and dims while the new one rises over it like a sheet; going back, the
sheet slides off the page under it. The choreography lives in
`resources/css/navigation-transitions.css` as keyframes on `::view-transition-old(root)` and
`::view-transition-new(root)`; the kind of the change (`forward`, `back`, `results`, …) is set
on `<html data-page-transition>` by `resources/js/navigationTransitions.js`. Do not mount two
live pages for this (a Vue `<Transition>` around the page): each page owns the scroll, its
ScrollTriggers and the glide, and two of them at once fight over one window.

The header is captured apart (`view-transition-name: store-header`) and stays in place.

### The header

The way around the site is one button and one search (decision of 2026-12-23): `CatalogMenu.vue`
unfolds every kind of goods, `StoreSearch.vue` is the storefront's only search. No page puts a
search or a list of links of its own beside them. Their left edge is the products' left edge: the
width of the filter rail is the page's own (`--rail`, `--rail-gap`), and both the header and the
catalog's layout read it. What hangs from the header (the menu's sheet, the answers of the search)
is placed against the bar, so nothing between them and the bar may keep a transform: an entrance
animation clears its own. The answers of the search are never narrower than a product's name needs:
up to 900 px they hang from the bar as wide as the page, above that they keep 420 px at least
(`tests/Node/page-layout.test.mjs` lays such places out in a real browser with the shop's own faces).

`StoreMasthead.vue` is on every storefront page. It comes in once per tab (GSAP timeline,
`sessionStorage`), then follows the scroll by the rule in `resources/js/headerScroll.js`:
compact once the page has moved, gone on a real move down, back on any real move up. Its
place in the page keeps one height - the bar inside it changes, the page below never jumps.
The shop's name comes from `resources/js/brand.js`. Its mark for a browser tab and a phone's home
screen is the letter N in the accent on the ground colour (decision of 2026-12-02): one drawing,
`public/favicon.svg`; after changing it run `node scripts/make-site-icons.mjs`, which makes the
`.ico` and the touch icon from it.

Names must be unique per document, so derive them from the product id
(`view-transition-name: product-photo-42`), and clear them once the transition
ends or the next navigation will find two elements claiming one name.

## Layout patterns

- Content max width 1540px, gutters `clamp(18px, 3.5vw, 54px)`.
- Catalog: the filter rail stands beside the list above 900px (decision of 2026-12-05): it sticks under the header and scrolls by itself when it is longer than the window, its title and «reset» pinned at its top; a drawer at 900px and below. A rail in the page's flow ran far below a short list, and a value ticked low in it left the list above the window.
- An option of the colour filter carries a 12px sample of the colour before its name (decision of 2026-12-22; `.colour-dot`, the
  value comes from the server). It is data, not decoration: nothing else in the rail takes a colour of its own.
- The catalog's list comes in portions (decision of 2026-12-05): Inertia's `<InfiniteScroll>`
  joins two by themselves, then a «show more» button takes over, so the foot of the page stays
  reachable. Its items are the direct children of the grid; keep it that way, or the address
  stops following the portion being read. While the visitor moves down, a bar at the foot of
  the window (`Components/CatalogBar.vue`) says how much is shown and leads to the top and to
  the contacts. It follows the header's own rule (`headerScroll.js`): the header and the bar
  are never on screen for the same reason. A new fixed element on that page joins the rule
  instead of bringing scroll logic of its own.
- The product's page (decision of 2026-12-23): condition, stock and price stand together, on a phone under the name and
  above the photo, on a wide window in one panel with the button. `Components/BuyBar.vue` keeps the price and the
  cart's button in reach: at the foot of a narrow window whenever the button is off the screen, the first screen
  included, and under the photos of a wide window once the price has gone up as well (`barInReach` in `goneAbove.js`). Its place is kept, so nothing moves; it shares it with the note about the photos. A condition other than
  «new» wears `.condition-mark` with a light outline and full text, never a colour. A phone cuts the name at three
  lines, and a cut name has a button that opens it (`Components/ProductName.vue`).
- Home: what the shop has, as things to press, above the fold (decision of 2026-12-23); then the statement and the
  proof (real products, real counts). No carousel of banners.
- Grid: cards are equal height with the photo in a box of one shape (lower on a phone, so a card
  and its price fit one screen); text never pushes the image out of alignment between neighbours.
  Facts are compared across cards (decision of 2026-12-23): four places, one line each, right above
  the price; equal facts of a kind stand in the same place (`resources/js/cardFacts.js`), an unknown
  one leaves its place empty, and the name is cut before the value. The list is the view for
  comparing: the column of names is as wide as the longest name of the kind, the facts stand two in a row
  only where the values have room beside it, else one under another; on a phone, compact rows with the
  values in two lines at most and a button of words alone.
- The condition is one mark everywhere, `.condition-mark` with `.condition-mark--{condition}`
  (decision of 2026-12-23): «new» quiet, anything else in full light inside a ring, no new colour.
  Its look is in `app.css` alone; a page's own file only says where the mark stands and how tight it is.

## Checklist before calling a screen done

- [ ] Reads correctly at 360px, 768px and 1920px.
- [ ] Nothing scrolls horizontally.
- [ ] Keyboard focus is visible on every interactive element, using
      `--line-bright`.
- [ ] `prefers-reduced-motion` produces a still, usable page.
- [ ] No text below 13px, no contrast below WCAG AA on `--bg`.
- [ ] A screen with one product and a screen with fifty both look deliberate.

## The start page

Decision of 2026-11-25: the start page is expressive where the catalog is restrained.
Decision of 2026-11-27: its one job is to open the catalog, and the hook is the price. Prices
and counts on it are the catalog's own (`StorefrontHome`), every way in opens the catalog
already filtered to exactly what it counted, and it promises nothing the shop did not decide.

- The first screen does not rely on the scroll (decision of 2026-12-23; `Components/Home/FirstScreen.vue`,
  `resources/css/first-screen.css`): a question, a board of every kind the shop has (`CategoryBoard`) and last the whole
  catalog, and a window with three real products of the kind that is on (`picks`: the cheapest, the middle, the dearest).
  It is exactly as high as the window leaves. The rules of the grid are in `resources/js/boardGrid.js` (no hole for any
  number of kinds), those of the light in `resources/js/boardGuide.js`; both are tested.
- One kind is always on. A mint plate - the board once more, ink on mint, cut by one `clip-path` - walks from tile to
  tile until the visitor's first sign, then belongs to the pointer or the focus. Mint marks only what is on: the tile and
  the head of the window. Nothing moves away from under a pointer, and a link never changes where it leads: another kind
  brings links of its own. Only `transform`, `opacity` and `clip-path` move there, and at rest nothing runs.
- The kinds are drawn there as flat paper cut-outs (`resources/js/kindActors.js`): cut corners, four papers, no lines.
  Each acts itself out when the light is on it, starts from "no transform" and is over before the light walks on. A
  new kind joins in the same hand; until then it is a box.
- On a phone the first screen is the question and all the kinds in two columns; the window is left out.
- The rest of the page (`Components/Home/HomeStory.vue`, `home.css`) is fetched after the first screen has been drawn.
  What only it needs - ScrollTrigger, Lenis, the line models - is imported there and nowhere above it. Its scroll is
  counted from `lead`, the scroll at which its first scene stands under the header; the drawing comes up with the scene.
- Below the first screen the scroll is the clock. Scenes are GSAP ScrollTrigger timelines with `scrub`; the only
  things that move by themselves are the entrance, the row of brands (which takes its speed
  and direction from the scroll) and the product row while a pointer rests near its edge.
- One drawing runs behind everything below the first screen: the line laptop (`resources/js/laptopWire.js`,
  `Components/Home/LaptopWire.vue`). `HomeStory.vue` owns its pose and ties it to the scroll.
  It is plain canvas; do not add a 3D library for it.
- No scene holds the page in place (decision of 2026-11-27): every section is scrolled past
  like any other, so each scene below is measured where it stands. The row of new products is
  an ordinary slider in the flow (`resources/js/dragRow.js`): swiped, dragged with the mouse
  (a drag never opens a card, a click does), moved slowly toward a side while the pointer rests
  in its outer eighth, reached by the keyboard and by previous/next buttons. Should a pinned
  scene ever come back, create it before the scenes below it, or they fire early.
- Poster type is huge (10-25vw), capitals, one family. Each line is shrunk until it fits its
  box (`fitPoster` in `Components/Home/HomeStory.vue`): Ukrainian and Czech words are longer than English
  ones. Outline text filling with colour as it crosses the screen is the page's one repeated
  device; do not add a second.
- Photos still sit on a light plate and nothing is laid over them.
- The showcase of the first scene below is the screen of the line laptop (decision of 2026-12-05, in place
  of the three plates of 2026-11-30 and their lean of 2026-12-02). One light plate holds the
  shop's three products, a row each, and is laid onto the drawn screen by a projective
  `matrix3d()` computed from the screen's four corners in the frame the canvas draws them
  (`resources/js/screenStage.js`, tested; `resources/js/heroScreen.js`). It opens with the lid,
  turns with the pointer and leaves with the scroll because it is the drawing's own screen: do
  not animate the plate's transform apart from the drawing, and give it no `will-change` (it
  must be drawn at the size it is seen at, not scaled from a small picture).
- The price is what the screen is for, and every row has one: a product without a price is not
  on the storefront at all (decision of 2026-12-19, which replaces "priced first" of 2026-12-11).
- The laptop stands where its screen fills the room the words of its scene leave
  (`standFor` in `Components/Home/LaptopWire.vue`): the lit screen never touches the words, the
  frame is a line and may pass behind them. It stands again when a line changes its width.
- One row of the screen is open: large photo, whose product it is and in what condition, its name
  in two lines, the values its catalog card lists (decision of 2026-12-11), poster price. The
  values come one a line, without their names, and only as many whole lines as the row has room
  for; the list never makes a row taller (`contain: size`), so the plate keeps its size on a
  phone. A mouse pointing at a row or the keyboard reaching it opens it; a 2px scan line
  then passes once and the price counts itself again. The scan line is the only thing that ever
  crosses a photo, and only for that one pass. A touch opens nothing and goes to the product: a
  row that changed size under a finger would send the press to its neighbour.
- Where there is no room beside the words (a window under 1000px wide or 620px high) the same
  plate stands flat in the flow under them. The rule is written twice, in `home.css` and in
  `HomeStory.vue` ("roomy"): change both.
- The drawing is in true perspective (decision of 2026-12-05): the front edge is nearer and
  larger. A scene that turns the laptop begins where the one before it ends; two scenes writing
  the same value of the pose at once hand the laptop over with a jerk.
- A phone hides and returns its address bar while the page is scrolled, and the window reports
  a new height each time. The start page fits its lines again only for a new width, and asks
  ScrollTrigger for the safe refresh (`ScrollTrigger.refresh(true)`), which waits for the scroll
  to end: measuring the page under a moving finger stops the swipe (decision of 2026-12-02).
- The left field of the start page holds a tape of what the catalog sells, outline type set on
  its side, moved by the scroll only. It has the field to itself: from 1100px the page keeps a
  field of at least 76px on each side (tape left, rail right) and the header keeps the edge it
  has on other pages. A new fixed element beside the page needs a field of its own the same
  way; it does not sit on the text.
- The three lines of the scene with the laptop keep the whole height of their letters (`line-height`
  above 1): a tail of one line must not meet a caron of the next. Check Czech and Ukrainian.
- The catalog is one press away: a fixed «Catalog» button appears once the scene with the laptop, which has a button of its own, is
  gone and leaves when the last link is on screen (a bar across the bottom on a phone).
- In menus and lists categories are shown by icons, not photos: one set of line icons on a 24-unit grid
  (`resources/js/categoryIcons.js`, `Components/CategoryIcon.vue`). A new icon joins that
  set in the same hand: one stroke, round joins, no fill. Do not mix in another icon style.
- `prefers-reduced-motion` gets a still page: no scrub, no running row, and the product row
  moves only when dragged, swiped or reached by the keyboard (no glide, no edge movement).
- All motion is set up inside `gsap.matchMedia` and reverted when the page is left.

## References

Ideas borrowed from other sites, with their sources, are in [references.md](references.md).
To collect new ones, screenshot the sites with `scripts/shoot-refs.mjs` and look before borrowing.
