---
paths:
  - "resources/js/**"
  - "resources/css/**"
---

# Storefront (Vue 3, Inertia)

- Look and motion follow the `web-design` skill; load it before building or restyling a page or component.
- Every name the storefront shows has a value in each shop language. Pick it with `pickName()` / `attributeName()` from `resources/js/i18n.js`, which fall back from the visitor's language to the shop's main one and then to English. Do not read a translation field directly.
- A buyer reads a card only in the shop's languages (decision of 2026-11-27). Every stored string the page shows comes with its translations and is read through `i18n.js` (`translatedText`, `variantText`, `attributeValue`, `facetOptionLabel`, `countryName`). A stored string with no translation field is not rendered: give it one, and add it to `CardTranslationState` (what a card lacks) or `CatalogNames` (shared names), or leave it out, as the photos' stored `alt` is.
- A signed-in customer of a group sees the group's price where one is set; the ordinary price stays the base for filters and sorting. Prices come ready from the server (`own_price`); the page does not compute them.
- The storefront never shows stock units, purchase prices or suppliers. Those are the shop's own books.
- A page a search engine or a link preview should read gets its head from `StorefrontHead` (`withViewData('head', ...)` on the Inertia response): the pages are drawn in the browser, and without it the HTML carries the shop's name and nothing else. Its words are the dictionary's own (`i18n.js`, `brand.js`); `StorefrontHeadTest` keeps them equal.
- The start page's laptop and loose parts are generated (decision of 2026-12-14): `resources/js/modelLines.js` comes from the models in `resources/models/*.sculta` through `scripts/models-to-lines.mjs` (`npm run models`, with the Sculta command in `SCULTA` or on the path). Change the model and regenerate; never edit the generated file. The drawing stays lines on a canvas with no 3D library, within the budgets `tests/Node/laptop-wire.test.mjs` and `depth-field.test.mjs` hold.
- A buyer sees a product's offers, not all of its configurations (decision of 2026-12-14): what lists, prices or counts configurations for the storefront goes through `ProductVariant::offered()` and `cheapestFirst()`, or `offeredAmong()` for loaded ones. Whose photos an offer shows is `OfferPhotos`' answer: load `media` through `OfferPhotos::shown()`.
- The cart (decision of 2026-12-17): the server counts it, `App\Services\Catalog\Carts` decides it, and every component reads one state, `resources/js/cart.js`. A page never sums lines, never keeps its own copy of the cart and never replaces a newer state with an older one (`read_at`). Nothing the shop keeps for itself - whose cart it is, its note - reaches a page. A visit that ends on the address it started from fires no Inertia `navigate`: what must follow every page is read on `success` too.
- A button never stands inside a link (decision of 2026-12-17). A product card is a block with one link, its name, stretched over the card; the button of the cart lies above it.
- A page a search engine should find is listed in `StorefrontSitemap` (`/sitemap.xml`), and what it states of itself in schema.org words (`StorefrontHead`: `Product` with its offers, `BreadcrumbList`, the shop) is never more than the page shows: the ordinary price, no group's price, no offer without a price (decision of 2026-12-11). `robots.txt` is the application's own route; no file of that name goes into `public/`.
- After changing anything here, build (`npm run build`) and look at the page; `look-at-pages` says how.
