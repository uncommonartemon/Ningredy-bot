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
  - "app/Services/Catalog/Measure.php"
  - "app/Services/Catalog/LocalNumbers.php"
  - "app/Services/Catalog/PlainColour.php"
  - "app/Services/Catalog/SearchWord.php"
  - "app/Services/Catalog/ProductSearch.php"
  - "app/Ai/Agents/Attribute*.php"
---

# Characteristics and their values

- One characteristic is one property. Every path that brings a name asks `AttributeDictionary` first; a name it does not know goes to `AttributeKeeper` before the card is added. Do not create a definition past them.
- One value of a characteristic is written one way within a category (`AttributeValueKeeper`, decision of 2026-12-02). A filter row is a distinct `normalized_value`, so a spelling of its own is a row of its own, except for answers and numbers (below). When in doubt two spellings are not joined: a wrong join takes a fact off a card. What is already stored is put in order by `ValuesPass` (decision of 2026-12-22): it looks first and writes later, exactly what was shown, through `AttributeValueKeeper::joinShown()`, which finds each change on the shelf as it is now. Do not write a list of agreed values any other way.
- «Да» and «Нет» are answers, not text (decision of 2026-12-14), and `YesNo` is the only place that reads them. `AttributeValue::saving` writes the cell and the answer whoever saves; a plain query that writes `value` past the model has to write `normalized_value` and `boolean_value` too. The word of an answer comes from `YesNo::word()`, never from `__('Нет')`: in the admin's dictionary that means «not in stock».
- A number is a number, not text (decision of 2026-12-17), and `Measure` is the only place that reads numbers and units. `AttributeValue::read()` applies it on every save, after `YesNo`; `AttributeDefinition::readValuesAgain()` does when the type or the unit changes. A plain query past the models has to write `normalized_value` and `numeric_value` too. A new notation goes into `Measure::UNITS`; the migration of 2026-12-20 keeps its own frozen copy and is not changed with it.
- What is in doubt is not read as a number: a wrong number puts a product under a filter row it does not belong to, a text row only stands apart. A row's `unit` is no evidence, it is copied from the characteristic. A year, a ratio or a version stays text.
- `FilterCell` is the only way to a filter cell (`normalized_value`; decision of 2026-12-27): the saving of a value, the storefront's facets, the admin's filter and the reading of a ticked or addressed value all ask it, so a row that is offered can be ticked, and old addresses and saved filters keep working. It asks `YesNo`, `Measure` and `TextValue`; do not call them for a cell yourself. A value of a number or yes/no characteristic that is not read keeps its whole text, a text loses its final note. The migration of 2026-12-27 keeps its own frozen copy and is not changed with it. A unit is put after a bare number by `CategoryStandard::written()` only (`attributeUnit()` on the page).
- What a join may not do: lose a card's note, or carry one card's note to another. A value joined into an answer keeps its words as the note.
- A characteristic that repeats a column the shop keeps itself (`RepeatedColumns::KEYS`: brand, condition, colour) never says otherwise than the column, and the condition is never a characteristic (decision of 2026-12-19). `AttributeValue::saving` throws `CharacteristicRepeatsAColumnException`; a writer of many rows asks `RepeatedColumns::refusal()` first and leaves that row out, so one old row does not take a whole save down.
- The colour is stored in the maker's words and filtered by plain ones (decision of 2026-12-22): `PlainColour` is the only place that reads colour words. A word or a language it misses goes into its table; a list, a filter or a tool that groups by colour asks `rows()` and `under()`, never `product_variants.color` itself. Whether a photo or a found product has the colour asked for is still judged by the words as written.
- What is one word of a search is `SearchWord`'s answer (decision of 2026-12-22): the storefront, the admin's products and its dictionaries look with its expression (`in()`), and the admin says by the same expression what a product was found by (`matches()`). A search that compares in its own way finds other products by the same words. A notation of a unit goes into `Measure::UNITS`, an ending or a letter into `SearchWord`, a pair of typed and written into `SearchWordTest`, on both sides: what must be found, and what must not.
- «An offer's own value, or its product's» is two joins united (`CatalogFacetBuilder::carried()`, decision of 2026-12-22), never one join with an «or»: no index answers that, and the database walks through the values of the whole shop for every offer.
- Whoever names a brand asks `Brand::named()`; do not look one up by name or address, or the shop gets the same maker twice (decision of 2026-12-19).
- Stored catalog data is corrected by a reviewed list (`catalog:corrections`, `docs/catalog-corrections.md`), never by a one-off script against the database. A new kind of correction is a new list there, with its line checked against the catalog and its test in `CatalogCorrectionsTest`. The lists run in the order of `CatalogCorrections::LISTS`; one that others depend on stands before them.
- One text has one translation (decision of 2026-12-19): `CatalogTextTranslator` takes the shop's own before it asks the model. A new kind of translated text joins `fromTheShop()` when the same words can stand on several cards.
- Which characteristics a page may be filtered by is the form of its kind of goods (decision of 2026-12-17). `FilterableAttributes::ofKinds()` answers for a set of categories: the form's keys, `null` when there is no form anywhere up the path (the older rule, every useful one), an empty list for several kinds (none). The storefront's panel and the admin's list both ask it; a new place that lists filters asks it too and never decides from the values the products carry alone. What stands in a form is `Category::inForm()`. A test that expects a characteristic among the filters puts it into the form of the product's kind in its own helper.
