---
paths:
  - "database/migrations/**"
  - "database/seeders/**"
---

# Migrations and seeders

Every bot runs every migration on its own database when it updates. A migration that worked on a scratch database still has to be right for a catalog that has months of real data in it.

- Never edit a migration that has reached `main`. Another machine may have run it; add a new one.
- The database is SQLite. Changing a column or a foreign key rebuilds the table; put `dropForeign` in its own `Schema::table()` call, and check the result with `select sql from sqlite_master` on an in-memory database before relying on it.
- A column that refers to another table leads an index: `->index()` beside `->constrained()` (decision of 2026-12-22). MySQL makes one for a foreign key by itself, SQLite does not, and «the rows of this product» is then a walk through the whole table, once for every product of a list. `EveryReferenceHasAnIndexTest` refuses a table without one.
- Write data with plain queries (`DB::table()`), not models: a model's hooks and fields change later, the migration must not.
- A backfill states its condition narrowly and leaves alone what somebody stated. Example: only positions on sale whose stock nobody ever set become one item in stock.
- `down()` restores the structure. Where data cannot be told apart again, say so in a comment and leave it.
- Starter data comes from seeders that only add what is missing and change no row somebody edited (`StarterCatalogSeeder`). Missing is judged by the identifying field: a row that was deleted, or whose slug or brand (for a characteristic: key and English name) was changed, comes with the next update as a new one, switched on; a characteristic taken out of an existing category's form does not. A category and a brand catalog can be switched off instead, a characteristic and a site's hint cannot. Which of them an update runs is listed in one place, `TopUpReferenceDataCommand::SEEDERS` (decision of 2026-12-31): every way of updating and of installing calls `catalog:top-up` after the migrations and names no seeder itself (`DatabaseSeeder` runs the same list). A new seeder of reference data goes into that list; one whose deleted rows must stay deleted does not (`ReferenceSiteSeeder` runs once, from its migration).
- A new table or setting also goes into the chat's data tools in the same change (see `assistant-and-telegram.md`).
- A test may run a migration's `up()` by hand after dropping its table. If a later migration alters that table, the test must run it too.
