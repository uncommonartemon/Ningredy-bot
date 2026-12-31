---
paths:
  - "app/Ai/**"
  - "app/Services/DatabaseOperator/**"
  - "app/Services/Telegram/**"
---

# The assistant in Telegram

The operator runs the shop from the chat. The bot must be able to do anything with business data on request and must never send them to the admin panel for something a tool could do.

## A new capability is three things at once

1. The data: table or setting in `DatabaseOperatorService::catalog()` with its writable fields and validation.
2. The words: a short paragraph in `ServerAssistantAgent::instructions()` saying what the table means and which phrases map to which tool.
3. The guard: anything that must hold whoever writes (a form, a button, the chat) lives in the model or its service, not in the instructions. The model forgets; a `saving` hook does not. Example: a unit marked sold without a date is sold today (`StockUnit::saving`).

## Categories

- Every agent or chat path that chooses or changes a product's category reads `CatalogMap` (`forAgents()`, with ids where it writes `category_id`) and takes its enum from `CatalogMap::slugs()`. A private list of categories drifts from the others, and the same product lands in two places.
- Where a product goes is settled by `CatalogPlacement` alone, for the search and the approval; what it settled instead of the agent is shown on the card, never applied silently.

## Tools

- A dedicated tool beats the generic database tool when the action has a meaning of its own (take off sale, prepare deletion): it records an operation for the audit and returns what the bot should say.
- A tool returns facts the answer needs (`on_sale`, `in_stock`, `shown_on_site` with `not_shown_reason`), so the model does not guess. "On sale" is the shop's switch, "shown on the site" is what a buyer finds (decision of 2026-12-19): a text or a link says "on the site" only for the second, and names the real reason otherwise (`Product::notShownReason()`, `ProductCardPresenter::notShownLine()`). The three keys mean the same in every tool, `UpdateVariant` included (read after the change); the start page has a key of its own, `shown_on_start_page`. `sold_out` is a product with nothing to sell: it returns by itself with the first unit, so it is not taken off sale for that; `left_site` and `back_on_site` say that this very change did it (`SiteChange`); `still_off_sale` says that units arrived and the product is not shown because it is off sale: the answer says so and offers to put it back on sale. The exception, shown without units, is `products.show_sold_out` through `ManageDatabase` (decision of 2026-12-23). A configuration without a price is not offered even in a product the site shows, and its card says so.
- No tool of the chat writes a configuration's quantity (decision of 2026-12-19): what came is `ReceiveStock`, what left is `RecordSale` or `WriteOffStock`, and `UpdateVariant` and `ManageDatabase` refuse a quantity and name them. A column that has a tool of its own is listed under `refused` in the table's registry (`DatabaseOperatorService::catalog()`), with the reason and the tools (decision of 2026-12-22): forbidding it in the instructions alone did not hold. Some of the items sold otherwise are `OfferUnits`, all of them `UpdateVariant`.
- `SearchCatalog` stands before every paid search: what it misses is paid for again and may become a second card. It looks with the words of the storefront and the admin (`SearchWord`, `ProductSearch`), and for codes the other way round: every code of the catalog in what was typed (`TypedCodes`, decision of 2026-12-22). It says what a card was found by and what of the query the card does not have, and leaves «is it the same item» to the model: a flag that says more than was compared makes a purchase of a missing size or a paid search for a present one. Before changing it, repeat the assistant's past queries (`agent_conversation_messages.tool_calls`) on the catalog read into a test's memory and compare the answers.
- The shop has one currency (`ShopCurrency`, decision of 2026-12-22). An agent that reads words about money gets `ShopCurrency::RULE` as it is and asks nothing about crowns.
- An operation that must not run twice is keyed by the message and what it asked (`recordOperation()`), not by what the tool found: the first run may change what the same words find the second time.
- A ref that fits several things is answered with candidates a person can tell apart - an offer by its condition, price and count (`FindsStockItems`, `TellsOffers`) - and nothing is written. A sum or a word that may mean two things («ещё один за 4500»: the purchase or the price) is asked about, never guessed.
- Telegram's limits are the constants of `TelegramClient` (`TEXT_LIMIT`, `CAPTION_LIMIT`, `CALLBACK_ANSWER_LIMIT`). A text that replaces part of a post already sent is fitted before it is sent (`finalizedReviewCaption()` shortens the body and keeps the footer): the client cuts the tail, and the tail is the source link.
- A list the bot sends by itself when a job is done is remembered in that job's own row (`ValuesPass::shownIn()`), not in `ShownChanges`: an update of the bot empties the cache. Only a message that came after the list is a word on it.
- A change of many things at once is shown first and applied in a later message (`ShownChanges`, decision of 2026-12-22): «agreed» is what was shown in an earlier message and is still the same change, so a title typed in between is not replaced unseen. A tool that cannot do what was asked throws `RefusedInTheChat` with its `problems`: nothing is written, and the same words are tried again once the reason is gone.
- Reversible actions run at once. Deletion always goes through a confirmation the application builds (`TelegramCatalogDeletion::confirmation()`), and the confirmation offers the reversible alternative.

## Texts

- A message names the real cause. A shared reason code gets a neutral, true text.
- A product's description composed by any agent follows `ProductPublicDescription::RULE`; words the operator dictates are written as said (decision of 2026-12-17).
- Nothing is reported done before the tool returned `ok`.
- No questions or notes to the operator while a search runs; only "a restart is needed" may interrupt.
- A card of a product that is off sale says so and carries no link to a page that would not open.

## Buttons

- One keyboard is built in one place and reused; two copies drift apart.
- A handled press answers the callback and closes its update (`markCommandProcessed`), otherwise the update counts as hung.
- A product that no longer exists is answered in plain words.
- Whoever shows a card shows it (decision of 2026-12-22). Only the reply to the search itself may leave the card to a search that goes on, and it says so (`sendReview(…, searchMayGoOn: true)`). A card held back anywhere else is silence: the person asks whether the bot hangs.

## Checking

- Automated tests fake the model; they prove the wiring, not the understanding.
- Whether the real model picks the right tool for a phrase is checked with the `real-model-check` skill, on the operator's word. A faked answer can keep dead code green.
