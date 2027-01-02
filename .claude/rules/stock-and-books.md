---
paths:
  - "app/Services/Catalog/**"
  - "app/Models/StockUnit.php"
  - "app/Models/Supplier.php"
  - "app/Models/ProductVariant.php"
  - "app/Models/Product.php"
  - "app/Filament/Resources/StockUnits/**"
  - "app/Filament/Resources/Suppliers/**"
  - "app/Filament/Widgets/Accounting/**"
---

# Stock by the item, and the books

The shop sells one-off items, and the same products come in again. The books are a history: they must stay true after a product is renamed, taken off sale or deleted.

## Invariants

- A configuration's quantity equals the number of its units in stock, whoever changed either. `StockUnits` is the only place that keeps them equal.
- A unit has a number of its own, given by a counter (`StockUnits::nextCode()`), never given twice. The form shows the number the moment a row appears, so numbers are taken before saving; an unused one is a gap and that is fine.
- A unit's number is read from what a person types or a scanner sends in one place, `UnitNumber` (decision of 2026-12-23): «u642», «№642», «г-000642», «642». With its letter it is a unit wherever it is typed; bare digits are one only where the place says so (the lists of the stock, `unit:642` in the chat).
- In the admin «#12» and «№12» name one row: the row with number 12 of the list they are typed into, and nothing else (decision of 2026-12-30; it replaces the rule that the search of products showed two products). A picker of products reads them as the products list does, and the search above every page gives one row of each kind that has the number. `RowNumber` is the one reader: its map says which column a list shows as its number, and a list that is not in it has no numbers and says so. Bare digits stay words, with the row of that number first and an offer above the rows to leave only it. An empty list says that there is no such row, and names the unit with that number when there is one. In the chat «#12» is still both a product and a unit: a tool that writes names both and the person is asked when both exist.
- A unit keeps its product's name, its currency and its supplier's name itself. It outlives its product: sold and written-off units stay, a described unit in stock is written off, a blank row goes.
- A position is one item in stock unless told otherwise. A card exists because the item does.
- Sold without a price is sold at the configuration's price; sold without a sale gets a sale of its own, dated now unless a day was given. Any other state forgets the sale and leaves it. Written off without a day is written off now; without a reason it is refused, whoever writes it (decision of 2026-12-30; a write-off older than the rule stays without one); any other state forgets the day and the reason. This is the unit's own rule (`StockUnit::saving`).
- A sold unit belongs to a sale, and a sale has at least one unit. A sale's lines are its units, each with its own price: there is no table of lines to keep in step, and the books go on reading the units. `Sales` is the only place that writes a deal (`record`, `cancel`); units leaving in one step share one sale (`Sales::together`); a sale goes with its last unit.
- A deal has one day: changed on the sale or on one of its units, it changes on all of them.
- A sale keeps its buyer's name itself and outlives the customer and the products.
- A supplier is one of the list; a name written by any path joins the list in one spelling (`Supplier::named()`).
- An action started on the product's page that changes the stock - a sale, a purchase, a write-off - writes past the open form, so it first writes what the form's rows say about the items in stock (`StockUnits::describe()`, decision of 2026-12-12): a purchase price typed and not saved yet must reach the sale, not go with the row of the item sold. Wrap every such action in `ProductForm::followingStock()`.
- A configuration is an offer: one condition, one price, the items sold so (decisions of 2026-12-13 and 2026-12-14). Items of one model sold otherwise move, in one step, through `Offers::sellAs()`: into the product's configuration with that condition and price, into a copy of their own, or - all of them - by changing the configuration itself. Units move between configurations only through `StockUnits::move()`, never to another product. Prices for customer groups are given, never copied. Items of several configurations told in one step go through `Offers::sellEachAs()`: one transaction, a configuration already sold so is left alone and named. One SKU or EAN in one condition belongs to one product (`ProductVariant::saving`); inside a product it may repeat.
- What happens to items is an operation of its own, written in one step for as many items as it is about (decision of 2026-12-12): items that came are `StockUnits::receive()` - how many, what each was bought for, and the serial numbers when known; one purchase for many units already in the books is `StockUnits::describePurchase()`. Nobody should have to type the same price into every row.

## Two ways out of the storefront

- Off sale: the product sleeps. Nothing of it is lost; the same product coming in again wakes its card, with how many came and what they cost, in one step.
- Deleted: for a card that was a mistake. Sales stay in the books.
- Nothing goes to sleep by itself when the last item is sold: `is_active` is the person's switch. The site stops showing such a product all the same and shows it again with the first unit (decision of 2026-12-23): that is read from the units, not written (`Product::notShownReason()`, `sold_out`). A sale, a write-off, an arrival or a typed quantity that is reported anywhere says when the product left the site or came back: read `SiteChange` before the change, ask it after. Units that arrive at a product that is off sale are reported with that fact and never as shown (decision of 2026-12-30). What the storefront says about a configuration does follow its units (decision of 2026-12-12): the units in stock crossing zero in one operation turn `in_stock` into `out_of_stock` and back; `preorder` and `unknown` are words chosen by hand and stay when the last unit goes. Every recount ends in `StockUnits::recount()`; a new way of changing the stock must go through it, not write the quantity itself.

## When adding to this area

- Put a rule that must always hold into the model or `StockUnits`, then call it from the form, the button and the chat. Do not repeat it in each.
- The books as a file are written by `BooksFile` alone, for the admin's buttons and the chat alike (decision of 2026-12-22). Its cells are data, some of it typed by strangers: a new column goes through `line()`, which keeps a table from running it. Its sums go through `money()`, with a decimal comma: the cells are split by semicolons, and a table that splits so reads a dot as text or a date (decision of 2026-12-30).
- The day an item came in - for a period, an order, a group, a sum of what was bought - is `StockUnit::CAME_ON` in a query and `cameOn()` for a unit in hand (decisions of 2026-12-22 and 2026-12-30): the day of its purchase, or of its entry when nobody wrote one. Do not write the expression again or count by `purchased_at` alone: many units have none. A figure that stands partly on days of entry says how many (`bought_by_entry`).
- The turnover of the current calendar year stands in the books whatever period is asked (`StockBooks::summary()['year']`, decision of 2026-12-30). The threshold beside it, `YearThreshold`, is the owner's own number: the texts name no law and give no advice. The page «Учёт» and the chat (`ManageBooks`) read the same summary; a new figure goes into both.
- Money is summed in one currency: the one most units are priced in (`StockBooks`). A unit without a purchase price is counted apart, not as free.
- A migration that creates units writes them with plain queries and gives them their number, name and currency itself.
- Clearing the whole catalog clears the books too, sales included, and shows the counts before it does.
- The purchase price belongs to the purchase, not to the sale (decision of 2026-12-12). A sale shows what its items were bought for and may fill in only what nobody wrote: a line's `purchase_price` goes to the units of that line that have none, `Sales::completePurchase()` does the same for a sale already written. A form that needs to know which units a sale would take asks `Sales::leaving()`; it must not repeat the order of `nextToLeave` itself.
- An item that left without a sale is written off, never sold (decision of 2026-12-12): `StockUnits::writeOff()` for the units named, `writeOffSome()` for «this many of that configuration». Each says why: the refusal without a reason is `StockUnits::whyWrittenOff()` alone. A quantity lowered by hand records a sale at the full price, so no button, tool or instruction may lower a quantity to take a lost or broken item out. The units a line takes - a sale's or a write-off's - are chosen in one place, `StockUnits::leavingBy()`.
- A cart is neither stock nor a deal (decisions of 2026-12-17): it reserves nothing, keeps no prices, and nothing is written until a sale is. Whatever the shop does with a cart - put it together, change it, list it, sell it - goes through `Carts` (`compose()`, `change()`, `overview()`, `forSale()`), whole or not at all, and an address means one cart however it is written (`Carts::byAddress()`). A form, a list or a tool that counts a cart by itself will disagree with the page the customer sees.
- A sale written on purpose goes through `Sales::record()`: the sale form, `StockUnits::sell()`, the chat tool. It refuses a line that asks for more than is in stock and writes nothing. `sell()` refreshes the unit object it was given; any other object of that unit is stale after a sale.
