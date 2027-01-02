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
| `--on-accent` / `--accent-bright` | dark words on the accent; the accent under the pointer |
| `--plate` | the light plate a photograph lies on |
| `--line-hover` | a hairline under the pointer, where the accent would be too loud |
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

- Everything behind the content lives on one canvas and is tied to the scroll: the line scene and registration marks far
  behind it. Where parts fly, depth is said three ways at once: pace (far is slower than the page, near is faster), size
  and line weight (near is larger and heavier), and strength (far is fainter). Nothing there runs by itself.
- Every line of the drawing is a stroke of its own with a flat end (decision of 2026-12-23): browsers hand a lone line
  to the graphics card as a rectangle and cut a path of many lines into triangles first, which took three times longer
  than the rest of the page. What changes on every frame of the scroll is moved directly (a `transform` on the element
  itself, no custom property others inherit) and lives in a small component, never in the state of the whole page;
  what is out of sight stands still.
- What is read or pressed is fully lit while it still stands in the lower quarter of the window, and a card beyond the
  screen's edge is never dim (`resources/js/homeLight.js`).
- A part in flight is added to `FIELD` in `resources/js/lineFigures.js` as data, not as a new animation: a place across the
  window, a depth, a size and a turn.
- A mouse wheel gets a gliding scroll (Lenis); a finger keeps the browser's own. With the
  glide on, a scene is scrubbed directly (`scrub: true`): easing it again smears it.
- The scene stands behind the text in full light (decision of 2026-12-24): bright lines, dark surfaces that hide what lies
  behind them, a wider outline over two wide faint strokes instead of a blur. Small text over it brings a ground of its own
  (`--veil` in `home.css`), which keeps it at 4.5 to 1 against the strongest line; poster words need none. A new small text
  on this page joins that rule and its test (`tests/Node/line-show.test.mjs`).
- The letters of the big words move with the scroll: they settle one after another as their part comes in, the lines of a
  headline slide against each other, and what stands on the screen leans with the scroll's speed.
- `prefers-reduced-motion` gets a still page: one figure stands drawn at each part of it, and nothing flies or turns.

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
Its height (`--header`, on `:root` in `header.css`) is the window's scroll padding at the top while the keyboard is on the page
(decision of 2026-12-30): what it reaches on the way up stops under the header, and no link needs a margin of its own for that.
The shop's name comes from `resources/js/brand.js`. Its mark for a browser tab and a phone's home
screen is the letter N in the accent on the ground colour (decision of 2026-12-02): one drawing,
`public/favicon.svg`; after changing it run `node scripts/make-site-icons.mjs`, which makes the
`.ico` and the touch icon from it.

Names must be unique per document, so derive them from the product id
(`view-transition-name: product-photo-42`), and clear them once the transition
ends or the next navigation will find two elements claiming one name.

## Layout patterns

- Content max width 1460px with gutters of 24px, 16px on a phone (`.catalog-page` in `app.css`). A page takes its width from there: a narrower width of its own sets it beside the edges of the header and the footer (decision of 2026-12-24, `tests/Node/page-layout.test.mjs`).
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
  above the photo, on a wide window in one panel with the button. The price is white and the largest thing there; the one button has
  the accent (decision of 2026-12-24). `Components/BuyBar.vue` keeps the price and the cart's button in reach at the foot of
  the window: on a narrow one whenever the button is off the screen, the first screen included, on a wide one once the
  price has gone up as well (`barInReach` in `goneAbove.js`). A condition other than
  «new» wears `.condition-mark` with a light outline and full text, never a colour. A phone cuts the name at three
  lines, and a cut name has a button that opens it (`Components/ProductName.vue`).
- Its layout (decision of 2026-12-24): from 1024 px the photos stand beside the name, the panel and the main facts, and stay
  in view only while that part goes by. Everything after it takes the whole width: the text with the codes beside it, the
  characteristics in two columns (three from 1700 px, a group is never cut), then up to four neighbours in price drawn
  with the catalog's card. Up to 480 px the name of a characteristic stands above its value.
- The foot of every page is `Components/StoreFooter.vue` (decision of 2026-12-24): the contacts the shop filled in, its name,
  every kind the header's menu lists, the language, the partners' door. No page writes a footer of its own.
- Home: what the shop has, as things to press, above the fold (decision of 2026-12-23); then the statement and the
  proof (real products, real counts). No carousel of banners.
- Grid (decision of 2026-12-24): one card a row up to 699 px, two from 700, three from 1200, four from 1700. Cards are equal
  height with the photo in a box of one shape; a name has two lines and keeps the room of two; the price and a compact
  button share the last row at every width. A single card a row lies down: the photo beside the name, the facts in two
  columns under both, the name of a fact above its value. Until a photo is ready its box is dark with the icon of the kind
  (`ProductVisual.vue`), never an empty white one. Under the pointer only the card's hairline lightens: the photograph is blended into its
  plate, and a blended picture that moves is drawn anew in every frame for every card that passes under the pointer.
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

- The first screen does not rely on the scroll (decisions of 2026-12-23 and 2026-12-27; `Components/Home/FirstScreen.vue`,
  `resources/css/first-screen.css`): a heading that names the goods, a board of every kind the shop has (`CategoryBoard`)
  and last the whole catalog, and a stage with three real products of the kind that is on (`KindStage.vue`; `picks`: the
  cheapest, large, then the middle and the dearest). On a wide window it is exactly as high as the window leaves. The rules
  of the grid are in `resources/js/boardGrid.js` (every kind one size, the whole catalog takes what is left of its row),
  those of the light in `resources/js/boardGuide.js`; both are tested, and `tests/Node/first-screen.test.mjs` points at the
  screen in a browser. A visitor is answered at once (`PACE.answer`), the guide's own walk is calmer (`PACE.walk`): a new
  motion of the board takes its times from `PACE`, not from a number of its own.
- One kind is always on. The light is a mint frame inside its tile with a small tab in the corner; the tile keeps its size,
  its colours and its drawing, and the frame comes on in its place and travels nowhere. It walks by itself until the
  visitor's first sign, then belongs to the pointer, the finger or the focus. Mint marks only what is on: the tile, its price
  and the button on the stage. A link never changes where it leads: another kind brings links of its own. Only `transform`
  and `opacity` move there, and at rest nothing runs.
- The stage takes the page's dark surface, one step lighter than its ground, with cut corners and a hairline (decision of
  2026-12-28). Only the plate under each photo is light, and toned down (`--plate` of `.onstage`): product photos have a white
  ground and are laid on it with multiply. The stage keeps its size for any kind; with two offers, one or none it has no hole. Its large photo is asked for by `LEAD_SIZES`: change its size and measure that again.
- The kinds are drawn there as flat paper cut-outs (`resources/js/kindActors.js`): cut corners, four papers, no lines.
  Each acts itself out when the light is on it, starts from "no transform" and is over before the light walks on. A
  new kind joins in the same hand; until then it is a box.
- On a phone the heading and all the kinds in two columns come first and the stage stands under them; its photos are asked
  for once it is on the screen.
- The rest of the page (`Components/Home/HomeStory.vue`, `home.css`) is fetched after the first screen has been drawn.
  What only it needs - ScrollTrigger, Lenis, the line models - is imported there and nowhere above it. Its scroll is
  counted from `lead`, the scroll at which its first scene stands under the header; the drawing comes up with the scene.
- Below the first screen the page answers a buyer's questions in this order (decision of 2026-12-28): which part fits my
  computer (`HomeDoors`), what a used one costs beside a new one (`HomePairs`), what conditions there are, who sells, what my
  money buys. Each has a large line, one sentence and something to press. All of it is composed from the catalog and the
  settings at request; what has no fact behind it is absent and nothing takes its place. The characteristics that make a door
  are named in `HomeDoors::CHOSEN_BY` only, the words of memory formats in `ModuleFormat` only, those of memory types, sockets
  and drive sizes in `PlainPart` only: one thing spelled in several ways is one door that ticks all its cells. A count is that
  of the list its link opens; a «from» price is that of what can be bought. A pair is two offers of the same goods, in as many
  pieces (`PieceCount`): both state, alike, what the form of the kind marks as required, and no other main characteristic both
  state differs; one that a single card states neither parts them nor is named (decision of 2026-12-30). A form that requires
  nothing asks for all that either states. Two offers of one maker whose part numbers are both stated and differ are never a
  pair, and a pair is on the page only when its older offer costs less than the newer one, both prices taken as they are shown
  (`ShownPrice`, the one place that writes a price on the server, as `price.js` does in the browser). A pair with an opened box
  stands in where no new and used one make a pair. No pair is shown beside an offer of the same goods in a newer condition that costs
  no more than its older side, and its newer side is the cheapest of those goods in its condition (`HomePairs::outdone()`). The comparison section is on the page only while it holds a pair (decision of 2026-12-31), and its heading names
  the two conditions of the first one. Memory for servers is no door and stands in no pair. Nothing is said of two prices beside the prices themselves.
- Below the first screen the scroll is the clock. Scenes are GSAP ScrollTrigger timelines with `scrub`; the only
  things that move by themselves are the entrance and the row of brands (which takes its speed
  and direction from the scroll).
- One scene of lines runs behind everything below the first screen (decision of 2026-12-24;
  `Components/Home/LineScene.vue`). It is only a background: nothing of the page is fitted onto it, it has no labels and
  takes no pointer. The scroll draws a laptop beside the first words, takes it apart below the doors, turns its lines
  into the goods of the first pair beside the comparison (`KIND_FIGURES`; no figure where that kind is not drawn), a carton with a new one, a machine with a tag for the conditions (neighbours of
  one figure share it, `figureParts`) and into a field of parts behind the brands, and puts the laptop together again, which shuts under the last words. The acts and their
  places are one pure list (`resources/js/lineShow.js`), the figures are data and poses (`lineFigures.js`), and how the lines
  of one become the lines of the next is worked out once (`lineMorph.js`); all three are tested. Between two figures the same
  lines travel: no cross-fade, nothing pops in, and a part both have flies as a whole. The laptop's parts leave in an order
  in which none passes through its neighbour; a new part joins that order and its test. A figure and a way between two are
  at most 2500 lines, 1600 on a phone. It is plain canvas; do not add a 3D library for it.
- No line of the scene crosses the heading over the conditions or its sentence (decision of 2026-12-30): the first condition's
  figure has a room of the page under that sentence (`after` in `lineShow.js`), comes up from below the window with it, and the
  lines are there before the heading comes in. Without a comparison before it the laptop's pieces go up with the page over that
  heading and go out just before the figure comes (decision of 2026-12-31). The carton is shut while new goods are read of and opens when «Rozbalené» is.
- No line of the comparison's heading nor its sentence lies over the goods drawn beside it (decision of 2026-12-30): in a wide
  window they have a column of their own (`.ask--compare .ask__head`), the lines are fitted to that column, and the goods have
  the page past the longest of them. A condition of several words takes two lines and not one small one.
- What the keyboard focuses is never under the fixed catalog button (decision of 2026-12-31): while the focus is in the part
  below the first screen the page keeps the button's place clear (`scroll-padding-bottom` in `home.css`), shown or not, since
  the scroll of that very focus may bring the button in.
- No scene holds the page in place (decision of 2026-11-27): every section is scrolled past
  like any other, so each scene below is measured where it stands. The page has no row of products
  (decision of 2026-12-24): what is new is shown in one place, the first screen's stage for the whole catalog. Should a pinned
  scene ever come back, create it before the scenes below it, or they fire early.
- Poster type is huge (10-25vw), capitals, one family. Each line is shrunk until it fits its
  box (`fitPoster` in `Components/Home/HomeStory.vue`): Ukrainian and Czech words are longer than English
  ones. Outline text filling with colour as it crosses the screen is the page's one repeated
  device; do not add a second. A word that moves is set in letters, both copies of a letter moving as one.
- Photos still sit on a light plate and nothing is laid over them.
- The laptop's screen shows nothing of the shop (decision of 2026-12-24, in place of the showcase on the screen of
  2026-12-05): no products and no plate laid onto the drawing. Do not bring one back; what the shop chose is shown on
  the first screen.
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
- The catalog is one press away: a fixed «Catalog» button appears once the first question's words are
  gone and leaves when the last link is on screen (a bar across the bottom on a phone).
- In menus and lists categories are shown by icons, not photos: one set of line icons on a 24-unit grid
  (`resources/js/categoryIcons.js`, `Components/CategoryIcon.vue`). A new icon joins that
  set in the same hand: one stroke, round joins, no fill. Do not mix in another icon style.
- `prefers-reduced-motion` gets a still page: no scrub, no running row; each figure stands at its own part of the page
  and leaves with it, and every condition has its own: new goods in a shut carton, an opened box open.
- An entrance moves and fades, it never hides (`opacity`, not `autoAlpha`): what is not visible the keyboard passes by. A block
  the focus enters is shown at once. `tests/Node/keyboard-way.test.mjs` walks the page with motion on.
- All motion is set up inside `gsap.matchMedia` and reverted when the page is left.

## References

Ideas borrowed from other sites, with their sources, are in [references.md](references.md).
To collect new ones, screenshot the sites with `scripts/shoot-refs.mjs` and look before borrowing.
