---
paths:
  - "app/Services/Products/**"
  - "app/Services/ProductSearch/**"
  - "app/Jobs/**"
  - "scripts/*.mjs"
---

# Product and photo search

This is the oldest and most tuned part of the code. Read `docs/failure-modes.md` before changing it: most rules here exist because of a named live failure.

## How to change it

- A fix is general. No special case by host or domain name; if one site needs it, find the class of sites.
- What stands in front of a page is found by asking what a press would meet (`scripts/page-walls.mjs`), not by an element's size and position: a third of the windows reported to the agent were menus parked beside the screen and layers that let presses through. A shop whose window stays gets its word, or the name its button has in the code, added to the lists of that file, never a case of its own.
- Prefer giving an agent a tool and letting it decide over a hand-written heuristic. Rules learned from examples are data (`image_rendition_rules`), not code.
- When the operator accepts what a rule forbade, delete the rule and all its code. No fallback branch around it.
- A strict rule needs a last resort. Zero photos is a failure; a card with photos that is not fully reconciled is not.

## How to judge a change

- Success: the search ends, and it ends with photos. A hang or zero photos is the only failure.
- Judge a rule about a model's verdict by the model's raw answers next to the server's verdict, not by the final card. Replay real answers from `ai_runs`; a test that fakes the answer can keep a branch green that the live model never enters.
- The limit of a model's answer counts its thinking. When answers come back empty, cut or poor, put the reasoning tokens of `ai_runs.usage` next to the limit before touching the prompt: half of the Google searches had been cut that way for weeks, and the journal only said that nothing was found.
- One query without an answer is not a dead service. It goes back to the agent (`GoogleSearchUnanswered`); asking the whole answer again with another provider pays for it twice.
- The watcher's «finish» is asked wherever a cycle could start: the search tool, the continuation, the reply (`SearchProgressSupervisor::deliverNowReason()`). The place that forgot it answered three searches with nothing. A new place that starts a cycle asks it too.
- A mark on a request (stopped, finished) belongs to that request. Work on its draft for a later request is judged by the later one.
- When a call fails on one machine only, compare every database-derived input of the request first (schema enums built from categories, instructions built from tables), then the prompt, key and code.
- The categories research reads are `CatalogMap` (the tree) and its forms block (hints, forms, notes by slug); the placement of its answer is `CatalogPlacement`. Change those, not a list of its own.
- After a live run, open every page the search visited and compare with the journal. A mismatch is a fix candidate.

## Time

- The floor of a search is research plus card assembly, about two minutes. A slow search is many shops in a row.
- A model asks for several tool calls in one step, and a loop runs them one after another. A tool of ours that waits for the network implements `AnswersTogether`, so they leave at once. Laravel's async requests are lazy (`LazyPromise`): a list of them that is only settled goes out one by one, and a fake that answers at once does not show it. Hold the answers in the test.
- A wait in the browser ends on what the page does, not on the clock (`PageActivity`): quiet, unchanged and given its time. A fixed wait was paid in full on 100 of 124 pages and brought nothing on any. Before changing a wait, replay pages from `product_source_attempts` with their recipes and compare what the page shows at the early end and at the ceiling of the same visit; it costs no model.
- Do not add a model call per page without measuring what it costs across a search; `read-a-search` has the script that sums time per stage.

## Identity of parts

- A part is proven by the code on its own label, read by a reader that was not told the wanted code.
- A long code read with two neighbouring characters swapped is the same code (`ReadingSlip`); a code with or without a short tail is the same part at page level (`PartNumberSuffix`). Both hold only for long codes, so `i5-13400F` never becomes `i5-12400F`.
- A box is an ordinary photo. A series name on a box is not a marking.

## Descriptions

- A description is read by a buyer (decision of 2026-12-17). Whoever writes one reads `ProductPublicDescription::RULE` as it is; do not paraphrase it in an agent or a tool.
- A draft's description is the search's or a person's (`description_by_person`, set by the draft itself). Text the search made is written only inside `ProductDraft::withSearchText()`; any other write counts as a person's and is published as written. The default errs on that side: it never cuts a person's words.
- The guard holds phrases in which the writer speaks of its sources or of the item's condition, never words that products use. A new phrase goes into the table of `ProductPublicDescriptionTest` together with an example of what must stay, and is tried on the whole catalog, reading only, before it ships.

## Live runs

- No real-model searches without the operator's word: bots may share one API key.
- A request for a product that already has a pending draft only shows that draft; a rerun must ask to search again.
