---
paths:
  - "app/Filament/**"
---

# Admin panel (Filament)

The admin is built from Filament's own parts, on purpose (decision of 2026-11-11): no hand-made markup or styles where a native component exists. The compact product tables are the one older exception.

## Shape

- A resource extends `App\Filament\Resources\LocalizedResource`: it writes a page title with one capital letter, as Russian does, instead of capitalising every word.
- Labels are Russian strings passed through `__()`. Every new string needs its English, Czech and Ukrainian line in `lang/en.json`, `lang/cs.json`, `lang/uk.json`; `ship-module` has a script that adds them without touching existing lines.
- Lists that have natural states open on tabs with counts (`getTabs()`), not on a status filter.
- What is drawn with every page does not read the whole catalog into objects (decision of 2026-12-22): a count on a tab reads plain rows (`CardTranslationState::pendingProductIds()`), and choices that every row of a repeater shares are read once (`AttributeDictionary::inGroups()`), not once per row.
- One definition per repeated control. A field or action used in several forms lives in `app/Filament/Support/` or `app/Filament/Schemas/` and is called from each place (`SupplierSelect`, `ProductSaleActions`, `ProductCommercialAction`).

## What the operator expects

- A feature is found on the screen it belongs to. Units are inside the product, with a button of their own; a separate page is an addition, never the only way in.
- Two different outcomes are two different buttons, side by side: take off sale and delete, sell and write off.
- A destructive action says what goes and what stays before it runs. A reversible one runs at once.

## Traps met in this codebase

- After a repeater's own button, Filament redraws only the repeater. A number or text in the heading of the section around it goes stale; keep such values out of headings.
- A header action that writes past an open edit form must refresh the form's fields and the page's edit revision, or the next save fails or undoes the action. See `EditProduct::saleChanged()`. An action that changes the stock from the product page - a sale, a purchase, a write-off, from the header or from inside the form - is wrapped in `ProductForm::followingStock()`: it first writes what the form's rows say about the items, afterwards reads the rows of saved items anew, and takes the write into the revision only if the form was current before it.
- An action that creates or removes a configuration cannot patch the open form: the relationship repeater would delete or duplicate it on the next save. Save the form first, run the action, fill the form again (`EditProduct::saveBeforeChange()`, `fillFormAgain()`; `OfferAction`). `EditRecord::save()` swallows `Halt`, so a refused save must be detected, not assumed.
- A column the product's form does not write - a mark set by a button, like «ждёт решения» - stays out of the form's revision (`CatalogEditRevision::BESIDE_THE_FORM`). Then a write from the list, the page's own button or the chat does not cost an open form its save, and the action needs no `saleChanged()`.
- A row's menu and the menu of a selection cut a label longer than about twenty letters. Name the action shortly, as the tab or state it leads to, and say the rest in the window's heading (`ProductAttentionActions`). A header of a page holds seven worded buttons in one line; one more is an icon with a hint.
- A report of an action that changes the stock gets its line about the site from `SiteNotice` (decision of 2026-12-23), added to the notification that is there; no notification is made for it. When units arrived at a product that is off sale, the same notification carries «Вернуть в продажу» (`SiteNotice::actions()`, decision of 2026-12-30): a page that shows such a report uses `PutsBackOnSale`, which goes through the ordinary switch. The window of an action that adds units promises nothing of the site and says `SiteNotice::offSale()`.
- A list page extends `NumberedList`, so its search reads a row's number the same way everywhere (`FindsRowByNumber`, `RowNumber`; the meaning is in `stock-and-books.md`). A table outside a list page (a widget) with a search takes the trait itself, as `RecentSearchesWidget` does; `SearchHint` names «№» only for a table that has it. What a search field takes is written in `SearchHint` only; the text of the field above every page is in `lang/vendor/filament-panels/*/global-search.php`, where Filament reads it.
- A repeater's row actions (`extraItemActions`, the bin) are drawn once per row with `['item' => key]`: `visible()` can read that row and show a button on some rows only (`SaleAction::idOfRow()`).
- A table repeater shares its width by what the cells hold. A `Select` with a button of its own shrinks to one letter in a line unless its column is given a width (`TableColumn::width()`); a second word in a row's buttons costs the same width, so the rarer action is the row's icon with a hint.
- The window «Цена и состояние» is one, for the product's page and for ticked units: its fields and its line saying what will happen are `OfferAction::offer()` and `outcomeOf()`. A new place that sells items otherwise calls them; it does not write its own.
- A product's characteristics live at two levels, and the form has a table for each (`ProductAttributeFields::forProduct()` above the configurations, `make()` inside each). A field that reads or writes characteristics must handle both, or the bot's values - nearly all of them product-level - drop out of sight again.
- `deletable()` of a relationship repeater is asked again when the form is saved, of the rows that are left (Filament 5.12): a condition that counts rows keeps the record whose row was just removed. Such a condition stands on the button, `deleteAction()` with `visible()`; `deletable(false)` is for a repeater that never deletes.
- A revealable password field is written back by the browser as an empty string when the page opens (Filament 5.11). On a page that asks before a changed form is left it starts as `''`, not as null, or the untouched form counts as changed (`CustomerResource`).
- A line Filament has in English only goes into `lang/vendor/<its namespace>/ru/`, and after an update of Filament its new lines are translated there: the dictionaries follow later than the parts. `AdminLocaleTest` reads all of them and names each that has no Russian, Czech or Ukrainian.
- `php artisan filament:upgrade` runs with every `composer install` and writes the panel's files into `public/`. They are in the repository: after an update commit the changed and the new ones, or the next update of an installation meets local changes and refuses.
- A `Select` validates its value against its options. A value typed elsewhere must be in the list first (`Supplier::named()`), also in tests.
- `fillForm()` replaces the fields' own defaults: a field left out of the array opens empty, required or not. Put every default into that array (`SaleAction::state()`).
- An action gets a repeater's rows as a plain list, while the form knows each row by its key. An error for one row must be keyed by that row's key from the raw state, or it is shown nowhere (`SaleAction`).
- A model object stays "recently created" for its whole life. Hooks that should react to the first save only need their own mark (`ProductVariant::$justInserted`).
- A plain text in a cell of a table repeater is an infolist entry (`TextEntry` with `state()`): the table gives an entry the cell's margins, while `Text` gets none and sticks to the border. Name it in Russian and hide the label: a narrow screen stacks the cells, and a screen reader reads the label (`CartAction`, `ProductAttributeFields`).
- A handler that writes a repeater back whole (`$set('lines', ...)`) reads the numbers the fields already held as numbers, and the rows it adds carry the strings they were given. Write every number of a column one way, or the column shows «14787» beside «14990,00» (`SaleAction::takeCart()`).
- A window that must stay after its action ran is an action of its own, defined on the page and put in place of the first (`replaceMountedAction()`; `CartAction::made()`, `ListProducts::cartMadeAction()`).

## Tests

- Test a page with `Livewire::test()` on the page class: visibility of each action for each state, then the action itself and what it wrote.
- `AdminEveryButtonTest` presses every button of every resource. A new resource or page is covered by it automatically; run it after adding actions, because an action that moves a record to another tab changes what later presses see.
- Read an action's modal text from the action (`getModalDescription()`), not from rendered HTML.
- The title and the body of a notification are read as HTML. Several lines go through `NoticeLines::body()`, one line of data through `e()`: a value like «< 5 ms» loses its beginning otherwise, and lines joined with a line break run together.
- Removing a filter's chip resets only the fields that are visible. A field of a filter form that can stop being offered while it holds a value stays visible and keeps that value among its options, or the value goes on filtering with no way to take it off (`CharacteristicsFilter`).
