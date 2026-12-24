---
paths:
  - "resources/buyout/**"
  - "resources/views/buyout/**"
  - "app/Services/Buyout/**"
  - "app/Http/Controllers/Buyout/**"
  - "app/Http/Middleware/KeepBuyoutApart.php"
  - "app/Filament/Resources/BuyoutRequests/**"
---

# The buyout page (a second site in the same application)

- It has nothing in common with the shop (decision of 2026-12-23): no name, face, colour, file, link, cookie or package name of the shop on its pages or in its answers. `BuyoutSiteApartTest` holds the list of what would give the neighbour away; a new address, header or file of the page is added to that test.
- Which site a request belongs to is decided once, in `KeepBuyoutApart`, from the `Host` the web server was asked for. A forwarded host is believed only when `Host` is this machine itself, or a visitor's header would show one site on the other's domain.
- Its files live in `resources/buyout/` (built to `public/build/vykup/`) and in `public/vykup/`. A font or picture imported from an npm package lands in `build/assets/`, which the web server refuses on this domain: copy it into `resources/buyout/`.
- No inline script and no `style=""` attribute: the content policy allows only the site's own files. Styles set from a script are fine. The Vite dev server is blocked by the policy, so look at the page after `npm run build`.
- The page works with scripts off and stands still under `prefers-reduced-motion`. The line is drawn on a 2D canvas; no 3D here. The first screen draws itself once per load (`pace.js` holds its pace, the swing of the tag and the order of the outlines as pure functions with tests); the outlines of what is bought are `GLANCES` in `scenes.js`, drawn by `screen.js` on a small canvas of its own for the kinds named in `data-kinds`: a new kind needs an outline there or it is passed over. Nothing may ask for frames at rest. It is chalk on the dark ground and ink on whatever is lit (`PLATE` in `scenes.js` is a field that does not count as lit); after a change of a scene or its colours run `node scripts/buyout-art.mjs`, and after a change of the first screen's words or look `node scripts/buyout-og.mjs`, which makes the three link previews.
- One look, dark (decision of 2026-12-24): no light variant and no `prefers-color-scheme`. `.label` sets the paper values of the text and pen variables for everything inside it.
- Every text is in `lang/{cs,uk,en}/buyout.php`, the same keys in the three; the three files nginx shows by itself (`public/vykup/heavy.html`, `away.html`, `lost.html`) repeat their sentences, and a test compares them.
- The terms are settings and the page says nothing a setting does not hold (decision of 2026-12-24): the time of the reply, how long an offer holds, who pays the postage, how and when the money is paid, the kinds not bought, the messengers, past purchases. `BuyoutSite` keeps and checks them, `BuyoutTerms` turns them into sentences with their plural forms. Never write a deadline, a free delivery or a way of paying into the dictionaries as a fact, and no price calculator: a person names the price.
- A seller's name, phone and mail never leave the admin: not into the tables the chat reads, a Telegram notice, a log line or the diagnostic report. A new field of a request is added to those places or kept out of them on purpose, with a test, and the page's privacy text says what is true.
- A seller follows a request by a secret link (decision of 2026-12-24; `BuyoutLink`, `FollowController`). The key is a password: it never goes into a log, a notice, the chat's tables, the diagnostic report or a link preview, and the page names no person. A new address that carries a key is added to `BuyoutLink::isIn` (no-store, noindex, no-referrer on every answer) and to the location of `deploy/nginx/buyout.conf` that keeps no log. What the seller does is written only by `SellerAnswer`, in one conditional UPDATE against the state the page showed; opening the page changes nothing. Tests in `BuyoutFollowTest`, one per attack.
- The form sets no cookie and asks no outside service. Machines are kept away by the trap field, the signed time (`BuyoutStamp`) and the limiter `buyout`, which counts every send by the visitor's address, IPv6 by its /64 (`VisitorNetwork`, as every limit of the shop).
- To look at it locally put `BUYOUT_HOST=vykup.localhost` into the worktree's `.env`: the page is `http://vykup.localhost:<port>/` on the copy of the `look-at-pages` skill, the admin's preview is `/admin/buyout-preview/{cs|uk|en}`. PHP's own server gives out every file of `public/`, so the separation of files shows only behind nginx.
