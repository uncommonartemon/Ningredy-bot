---
paths:
  - "app/Models/Attribute*.php"
  - "app/Services/Catalog/Attribute*.php"
  - "app/Services/Catalog/Catalog*.php"
  - "app/Services/Catalog/Category*.php"
  - "app/Services/Catalog/Characteristic*.php"
  - "app/Services/Catalog/ProductAttributeFilters.php"
  - "app/Services/Catalog/RepeatedColumns.php"
  - "app/Models/Brand.php"
  - "app/Services/Catalog/YesNo.php"
  - "app/Ai/Agents/Attribute*.php"
---

# Characteristics and their values

- One characteristic is one property. Every path that brings a name asks `AttributeDictionary` first; a name it does not know goes to `AttributeKeeper` before the card is added. Do not create a definition past them.
- One value of a characteristic is written one way within a category (`AttributeValueKeeper`, decision of 2026-12-02). A filter row is a distinct `normalized_value`, so a spelling of its own is a row of its own. When in doubt two spellings are not joined: a wrong join takes a fact off a card.
- «Да» and «Нет» are answers, not text (decision of 2026-12-14), and `YesNo` is the only place that reads them. `AttributeValue::saving` writes the cell and the answer whoever saves; a plain query that writes `value` past the model has to write `normalized_value` and `boolean_value` too. The word of an answer comes from `YesNo::word()`, never from `__('Нет')`: in the admin's dictionary that means «not in stock».
- What a join may not do: lose a card's note, or carry one card's note to another. A value joined into an answer keeps its words as the note.
- A characteristic that repeats a column the shop keeps itself (`RepeatedColumns::KEYS`: brand, condition, colour) never says otherwise than the column, and the condition is never a characteristic (decision of 2026-12-19). `AttributeValue::saving` throws `CharacteristicRepeatsAColumnException`; a writer of many rows asks `RepeatedColumns::refusal()` first and leaves that row out, so one old row does not take a whole save down.
- Whoever names a brand asks `Brand::named()`; do not look one up by name or address, or the shop gets the same maker twice (decision of 2026-12-19).
- Stored catalog data is corrected by a reviewed list (`catalog:corrections`, `docs/catalog-corrections.md`), never by a one-off script against the database. A new kind of correction is a new list there, with its line checked against the catalog and its test in `CatalogCorrectionsTest`. The lists run in the order of `CatalogCorrections::LISTS`; one that others depend on stands before them.
- One text has one translation (decision of 2026-12-19): `CatalogTextTranslator` takes the shop's own before it asks the model. A new kind of translated text joins `fromTheShop()` when the same words can stand on several cards.
- Which characteristics a page may be filtered by is the form of its kind of goods (decision of 2026-12-17). `FilterableAttributes::ofKinds()` answers for a set of categories: the form's keys, `null` when there is no form anywhere up the path (the older rule, every useful one), an empty list for several kinds (none). The storefront's panel and the admin's list both ask it; a new place that lists filters asks it too and never decides from the values the products carry alone. What stands in a form is `Category::inForm()`. A test that expects a characteristic among the filters puts it into the form of the product's kind in its own helper.
