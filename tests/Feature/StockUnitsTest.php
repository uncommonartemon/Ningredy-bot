<?php

namespace Tests\Feature;

use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Purchases\Pages\ListPurchases;
use App\Filament\Resources\Sales\Pages\ListSales;
use App\Filament\Resources\Sales\SaleResource;
use App\Filament\Resources\StockUnits\Pages\ListStockUnits;
use App\Filament\Resources\StockUnits\StockUnitResource;
use App\Filament\Resources\Suppliers\Pages\ManageSuppliers;
use App\Filament\Schemas\PurchaseAction;
use App\Filament\Widgets\Accounting\RecentSales;
use App\Models\AiOperation;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\StockUnit;
use App\Models\Supplier;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Catalog\StockBooks;
use App\Services\Catalog\StockUnits;
use App\Services\DatabaseOperator\DatabaseOperatorService;
use App\Services\Telegram\TelegramCatalogDeletion;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Text;
use Filament\Tables\Filters\Indicator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Operator, 2026-11-11: three near-identical used drives are three units, each with a number
 * of its own, a purchase price and date and a note; the rows follow the quantity.
 */
class StockUnitsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_quantity_and_the_units_in_stock_are_always_the_same_number(): void
    {
        $variant = $this->variant(quantity: 3);
        $units = $variant->stockUnits()->orderBy('id')->get();
        $this->assertCount(3, $units);
        $this->assertSame(['U-'.str_pad((string) $units[0]->id, 6, '0', STR_PAD_LEFT), StockUnit::IN_STOCK], [$units[0]->code, $units[0]->status]);
        $this->assertCount(3, $units->pluck('code')->unique());

        $variant->update(['quantity' => 5]);
        $this->assertSame(5, $variant->stockUnits()->inStock()->count());

        // Fewer items: the ones nobody described go first. They are not erased (decision of 2026-11-30):
        // every item the shop had stays in the history, sold at the price of that moment.
        $described = $units[1];
        $described->update(['purchase_price' => 900, 'purchased_at' => '2026-05-12', 'supplier' => 'Petr']);
        $variant->update(['quantity' => 1]);
        $this->assertSame([$described->id], $variant->stockUnits()->inStock()->pluck('id')->all());
        $this->assertSame(5, $variant->stockUnits()->count());
        $gone = $variant->stockUnits()->where('status', StockUnit::SOLD)->get();
        $this->assertCount(4, $gone);
        $this->assertSame(['1000.00'], $gone->pluck('sold_price')->unique()->values()->all());
        $this->assertTrue($gone->every(fn (StockUnit $unit): bool => $unit->sold_at !== null && $unit->isBlank()));

        // A described item that leaves is taken as sold, at the price of that moment.
        $variant->update(['quantity' => 0, 'price' => 1500]);
        $sold = $described->fresh();
        $this->assertSame([StockUnit::SOLD, '1500.00'], [$sold->status, $sold->sold_price]);
        $this->assertNotNull($sold->sold_at);
        $this->assertSame(0, $variant->stockUnits()->inStock()->count());
        // A change that is not about the quantity leaves the units alone.
        $variant->update(['price' => 1600]);
        $this->assertSame('1500.00', $sold->fresh()->sold_price);
    }

    public function test_a_unit_that_leaves_or_returns_moves_the_quantity(): void
    {
        $variant = $this->variant(quantity: 3, price: 2000);
        [$first, $second, $third] = $variant->stockUnits()->orderBy('id')->get()->all();
        $books = app(StockUnits::class);

        $books->sell($first, '1800', '2026-11-10 12:00:00');
        $this->assertSame(2, $variant->fresh()->quantity);
        $this->assertSame(['1800.00', '2026-11-10'], [$first->fresh()->sold_price, $first->fresh()->sold_at->toDateString()]);
        $books->sell($second);
        $this->assertSame('2000.00', $second->fresh()->sold_price);
        $books->writeOff($third, ['reason' => 'Потеряна']);
        $this->assertSame(0, $variant->fresh()->quantity);
        $this->assertNull($third->fresh()->sold_price);

        $books->restore($first);
        $this->assertSame(1, $variant->fresh()->quantity);
        $this->assertSame([StockUnit::IN_STOCK, null, null], [$first->fresh()->status, $first->fresh()->sold_at, $first->fresh()->sold_price]);
        $first->delete();
        $this->assertSame(0, $variant->fresh()->quantity);
    }

    public function test_the_product_form_has_a_row_per_unit_and_the_rows_follow_the_quantity(): void
    {
        $this->admin();
        $variant = $this->variant(quantity: 2, price: 1000);
        [$first, $second] = $variant->stockUnits()->orderBy('id')->get()->all();

        $page = Livewire::test(EditProduct::class, ['record' => $variant->product_id]);
        $key = array_key_first($page->get('data.variants'));
        $this->assertSame([$first->id, $second->id], array_column($page->get("data.variants.$key.stock_units"), 'id'));
        // The form gives its rows keys of its own; a row is found by the unit it carries.
        $rowOf = fn ($page, StockUnit $unit): string => (string) collect($page->get("data.variants.$key.stock_units"))
            ->search(fn (array $row): bool => ($row['id'] ?? null) === $unit->id);
        $this->assertSame($first->code, $page->get("data.variants.$key.stock_units.".$rowOf($page, $first).'.code'));

        // One more item: one more row, a new unit once saved, with what was written in it.
        $page->set("data.variants.$key.quantity", 3);
        $rows = $page->get("data.variants.$key.stock_units");
        $this->assertCount(3, $rows);
        $new = array_key_last($rows);
        $page->set("data.variants.$key.stock_units.".$rowOf($page, $first).'.purchase_price', '900')
            ->set("data.variants.$key.stock_units.".$rowOf($page, $first).'.purchased_at', '2026-05-12')
            ->set("data.variants.$key.stock_units.$new.serial_number", 'S02PA406523469D9BA')
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame(3, $variant->fresh()->quantity);
        $this->assertSame(['900.00', '2026-05-12'], [$first->fresh()->purchase_price, $first->fresh()->purchased_at->toDateString()]);
        $added = $variant->stockUnits()->where('serial_number', 'S02PA406523469D9BA')->sole();
        $this->assertNotNull($added->code);

        // A saved item has no bin: it leaves by a sale from its own row (decision of 2026-12-08, see SalesTest).
        // A lowered quantity still takes items out of the stock as sold, the ones nobody described first.
        $page = Livewire::test(EditProduct::class, ['record' => $variant->product_id]);
        $key = array_key_first($page->get('data.variants'));
        $page->assertActionHidden(TestAction::make('delete')->schemaComponent("variants.$key.stock_units")->arguments(['item' => $rowOf($page, $first)]));
        $page->set("data.variants.$key.quantity", 2);
        $this->assertSame([$first->id, $added->id], array_values(array_column($page->get("data.variants.$key.stock_units"), 'id')));
        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame(2, $variant->fresh()->quantity);
        $this->assertSame([StockUnit::SOLD, '1000.00'], [$second->fresh()->status, $second->fresh()->sold_price]);
        $this->assertSame(StockUnit::IN_STOCK, $first->fresh()->status);
        $this->assertSame(2, $variant->stockUnits()->inStock()->count());
    }

    /**
     * Decision of 2026-12-08: until the form is saved nothing has left the stock. A quantity lowered and
     * raised again brings back the same items with what is written about them, instead of selling them
     * and writing in new ones; only a number above what was there adds new rows.
     */
    public function test_a_quantity_lowered_and_raised_again_before_saving_keeps_the_same_items(): void
    {
        $this->admin();
        $variant = $this->variant(quantity: 2, price: 9700);
        [$first, $second] = $variant->stockUnits()->orderBy('id')->get()->all();
        $first->update(['serial_number' => 'SN-FIRST']);

        $page = Livewire::test(EditProduct::class, ['record' => $variant->product_id]);
        $key = array_key_first($page->get('data.variants'));
        $page->set("data.variants.$key.quantity", 0);
        $this->assertSame([], $page->get("data.variants.$key.stock_units"));
        $page->set("data.variants.$key.quantity", 3);
        $rows = array_values($page->get("data.variants.$key.stock_units"));
        $this->assertSame([$first->id, $second->id, null], array_column($rows, 'id'));
        $this->assertSame([$first->code, $second->code], array_column(array_slice($rows, 0, 2), 'code'));
        $this->assertSame('SN-FIRST', $rows[0]['serial_number']);

        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame(3, $variant->fresh()->quantity);
        $this->assertSame([StockUnit::IN_STOCK, StockUnit::IN_STOCK], [$first->fresh()->status, $second->fresh()->status]);
        $this->assertSame(0, StockUnit::query()->where('status', StockUnit::SOLD)->count());
        $this->assertSame(0, DB::table('sales')->count());
        $this->assertSame(3, $variant->stockUnits()->inStock()->count());
    }

    /**
     * Decision of 2026-11-30: a product is created with its item in the hand, so the form that
     * creates it opens with that item's row - the table used to stand empty beside a quantity of one.
     */
    public function test_the_form_that_creates_a_product_opens_with_a_row_for_its_item(): void
    {
        $this->admin();
        Supplier::query()->create(['name' => 'Petr']);
        $page = Livewire::test(CreateProduct::class)->set('data.category_id', Category::where('slug', 'laptops')->value('id'));
        $key = array_key_first($page->get('data.variants'));

        $rows = $page->get("data.variants.$key.stock_units");
        $this->assertCount(1, $rows);
        $this->assertSame('1', (string) $page->get("data.variants.$key.quantity"));
        $row = array_key_first($rows);
        $this->assertMatchesRegularExpression('/^U-\d{6}$/', $rows[$row]['code']);

        $page->set("data.variants.$key.stock_units.$row.serial_number", 'PF4XK21A')
            ->set("data.variants.$key.stock_units.$row.purchase_price", '8200')
            ->set("data.variants.$key.stock_units.$row.supplier", 'Petr')
            ->fillForm(['title' => 'ThinkPad T14 Gen 3'])
            ->call('create')->assertHasNoFormErrors();

        $unit = StockUnit::query()->sole();
        $this->assertSame([$rows[$row]['code'], 'PF4XK21A', '8200.00', 'Petr'], [$unit->code, $unit->serial_number, (string) $unit->purchase_price, $unit->supplier]);
        $this->assertSame(1, (int) ProductVariant::query()->sole()->quantity);
    }

    /**
     * Decision of 2026-11-30: the units are the history of purchases. The page lists every item the
     * shop had, newest first by the day it came, says where each is now, sums what was paid, and is
     * the place where a row that never was an item is deleted by hand.
     */
    public function test_the_history_of_purchases_lists_every_item_the_shop_had(): void
    {
        $this->travelTo('2026-11-30 12:00:00');
        $this->admin();
        $variant = $this->variant(quantity: 3, price: 1000);
        [$old, $new, $undated] = $variant->stockUnits()->orderBy('id')->get()->all();
        $old->update(['purchase_price' => 600, 'purchased_at' => '2026-05-12', 'supplier' => 'Petr', 'serial_number' => 'PF4XK21A']);
        $new->update(['purchase_price' => 700, 'purchased_at' => '2026-11-20', 'supplier' => 'Pavel', 'purchase_document' => 'FV-2026-118']);
        // The quantity goes down: the item nobody described leaves the stock and stays in the history.
        $variant->update(['quantity' => 2]);
        $this->assertSame(StockUnit::SOLD, $undated->fresh()->status);

        $page = Livewire::test(ListPurchases::class)
            // The item without a purchase date is dated by the day it was entered - today - so it is first.
            ->assertCanSeeTableRecords([$undated, $new, $old], inOrder: true)
            ->assertTableColumnStateSet('status', StockUnit::SOLD, $undated)
            ->assertTableColumnStateSet('purchase_document', 'FV-2026-118', $new)
            ->assertTableColumnSummarySet('purchase_price', 'total', 1300);
        $this->assertSame(['all', 'in_stock', 'gone'], array_keys($page->instance()->getTabs()));

        $page->set('activeTab', 'gone')->assertCanSeeTableRecords([$undated])->assertCanNotSeeTableRecords([$old, $new]);
        $page->set('activeTab', 'all')
            ->set('tableFilters.period', ['from' => '2026-11-01', 'until' => '2026-11-20'])
            ->assertCanSeeTableRecords([$new])->assertCanNotSeeTableRecords([$old, $undated])
            ->set('tableFilters.period', ['from' => null, 'until' => null])
            ->searchTable('PF4XK21A')->assertCanSeeTableRecords([$old])->assertCanNotSeeTableRecords([$new, $undated])
            ->searchTable();

        // The paper of a purchase is written in the unit's own window.
        $page->callAction(TestAction::make('edit')->table($old), ['purchase_document' => 'UCT-77'])->assertHasNoFormErrors();
        $this->assertSame('UCT-77', $old->fresh()->purchase_document);

        // The row that was a slip of the hand is deleted by hand; one that was in stock takes the quantity with it.
        $page->callAction(TestAction::make('delete')->table($undated));
        $this->assertNull(StockUnit::query()->find($undated->id));
        $this->assertSame(2, $variant->fresh()->quantity);
        $page->callAction(TestAction::make('delete')->table($new));
        $this->assertSame(1, $variant->fresh()->quantity);

        // The chat writes the paper too.
        $operator = app(DatabaseOperatorService::class);
        $operator->execute($operator->prepare([['action' => 'update', 'table' => 'stock_units', 'selection' => ['ids' => [$old->id]],
            'values' => ['purchase_document' => 'UCT-78']]]));
        $this->assertSame('UCT-78', $old->fresh()->purchase_document);
    }

    /** A card that sleeps keeps its units, and the history says so beside the item. */
    public function test_the_history_says_when_an_items_card_is_off_sale_or_deleted(): void
    {
        $this->admin();
        $variant = $this->variant(quantity: 1, price: 1000);
        $variant->update(['sku' => 'PM9A1-512']);
        $unit = $variant->stockUnits()->sole();
        $unit->update(['purchase_price' => 600]);

        Livewire::test(ListPurchases::class)->assertTableColumnHasDescription('product_title', 'PM9A1-512', $unit);
        $variant->product->takeOffSale();
        Livewire::test(ListPurchases::class)->assertTableColumnHasDescription('product_title', 'Снят с продажи · PM9A1-512', $unit);
        $variant->product->delete();
        Livewire::test(ListPurchases::class)->assertTableColumnHasDescription('product_title', 'Товар удалён из каталога', $unit->fresh());
        $this->assertSame(StockUnit::WRITTEN_OFF, $unit->fresh()->status);
    }

    public function test_a_unit_is_added_by_its_own_button_even_when_nothing_is_in_stock(): void
    {
        $this->admin();
        $variant = $this->variant(quantity: 0);

        $page = Livewire::test(EditProduct::class, ['record' => $variant->product_id]);
        $key = array_key_first($page->get('data.variants'));
        // Nothing in stock: the table is there all the same, with its button.
        $this->assertSame([], $page->get("data.variants.$key.stock_units"));
        $page->assertSee('Единицы на складе')->assertSee('Добавить единицу');

        $page->callAction(TestAction::make('add')->schemaComponent("variants.$key.stock_units"));
        $rows = $page->get("data.variants.$key.stock_units");
        $this->assertCount(1, $rows);
        // One more row is one more item: the quantity follows.
        $this->assertSame(1, $page->get("data.variants.$key.quantity"));
        Supplier::named('Petr');
        $page->set("data.variants.$key.stock_units.".array_key_first($rows).'.purchase_price', '700')
            ->set("data.variants.$key.stock_units.".array_key_first($rows).'.supplier', 'Petr')
            ->call('save')->assertHasNoFormErrors();

        $unit = $variant->stockUnits()->sole();
        $this->assertSame([1, '700.00', 'Petr', StockUnit::IN_STOCK], [$variant->fresh()->quantity, $unit->purchase_price, $unit->supplier, $unit->status]);
        $this->assertNotNull($unit->code);
    }

    public function test_a_position_on_sale_whose_stock_nobody_stated_becomes_one_item_in_stock(): void
    {
        $unstated = $this->variant(quantity: 0);
        $unstated->update(['stock_status' => 'unknown']);
        $saidNone = $this->variant(quantity: 0);
        $saidNone->update(['stock_status' => 'out_of_stock']);
        $asleep = $this->variant(quantity: 0);
        $asleep->update(['stock_status' => 'unknown']);
        $asleep->product->takeOffSale();
        $soldOut = $this->variant(quantity: 1);
        app(StockUnits::class)->sell($soldOut->stockUnits()->sole(), '900', now());
        $soldOut->update(['stock_status' => 'unknown']);

        (require database_path('migrations/2026_11_11_130000_a_position_on_sale_is_one_item_in_stock.php'))->up();

        $this->assertSame([1, 'in_stock'], [$unstated->fresh()->quantity, $unstated->fresh()->stock_status]);
        $unit = $unstated->stockUnits()->sole();
        $this->assertSame([StockUnit::IN_STOCK, 'Samsung PM9A1 512 GB', 'CZK', 'U-'.str_pad((string) $unit->id, 6, '0', STR_PAD_LEFT)],
            [$unit->status, $unit->product_title, $unit->currency, $unit->code]);
        // What was stated stays: «нет», a product off sale, a configuration whose item was sold.
        $this->assertSame([0, 0, 0], [$saidNone->fresh()->quantity, $asleep->fresh()->quantity, $soldOut->fresh()->quantity]);
        // Nor did saving the sold-out configuration again bring its sold item back as a new unit.
        $this->assertSame(1, StockUnit::query()->inStock()->count());
    }

    public function test_a_unit_gets_its_number_the_moment_its_row_appears(): void
    {
        // Operator's decision, 2026-11-11.
        $this->admin();
        $variant = $this->variant(quantity: 1);
        $first = $variant->stockUnits()->sole();
        $books = app(StockUnits::class);
        $number = fn (string $code): int => (int) substr($code, 2);

        // Numbers go one after another and are never given twice, also after a unit is gone.
        $next = $books->nextCode();
        $this->assertSame($number($first->code) + 1, $number($next));
        $first->delete();
        $this->assertGreaterThan($number($next), $number($books->nextCode()));

        $page = Livewire::test(EditProduct::class, ['record' => $variant->product_id]);
        $key = array_key_first($page->get('data.variants'));
        // «Добавить единицу»: the row is there with its number before anything is saved.
        $page->callAction(TestAction::make('add')->schemaComponent("variants.$key.stock_units"));
        $rows = $page->get("data.variants.$key.stock_units");
        $shown = (string) $rows[array_key_first($rows)]['code'];
        $this->assertMatchesRegularExpression('/^U-\d{6}$/', $shown);
        $this->assertSame(0, StockUnit::query()->where('code', $shown)->count());
        // A row that came from raising the quantity has its number too.
        $page->set("data.variants.$key.quantity", 2);
        $codes = array_column($page->get("data.variants.$key.stock_units"), 'code');
        $this->assertCount(2, array_unique(array_filter($codes)));

        $page->call('save')->assertHasNoFormErrors();
        // The saved units carry exactly the numbers their rows showed.
        $this->assertEqualsCanonicalizing($codes, $variant->stockUnits()->inStock()->pluck('code')->all());
    }

    public function test_a_supplier_is_one_of_a_list_that_takes_a_new_name_on_the_spot(): void
    {
        // Operator's decision, 2026-11-11.
        $this->admin();
        $variant = $this->variant(quantity: 2);
        [$first, $second] = $variant->stockUnits()->orderBy('id')->get()->all();

        // A name written on a unit joins the list by itself, and is spelt one way from then on.
        $first->update(['supplier' => 'Alza B2B', 'purchase_price' => 700]);
        $second->update(['supplier' => ' alza  b2b ', 'purchase_price' => 800]);
        $this->assertSame(['Alza B2B'], Supplier::query()->pluck('name')->all());
        $this->assertSame('Alza B2B', $second->fresh()->supplier);
        // From the chat too.
        $operator = app(DatabaseOperatorService::class);
        $operator->execute($operator->prepare([['action' => 'update', 'table' => 'stock_units', 'selection' => ['ids' => [$second->id]],
            'values' => ['supplier' => 'Bazar CZ']]]));
        $operator->execute($operator->prepare([['action' => 'create', 'table' => 'suppliers', 'values' => ['name' => 'Mironet', 'note' => 'опт']]]));
        $this->assertSame(['Alza B2B', 'Bazar CZ', 'Mironet'], array_keys(Supplier::options()));

        // What the form's «+» does: the new name is in the list and comes back as the value.
        $this->assertSame('Petr', Supplier::named('Petr', 'частник'));
        $this->assertSame('частник', Supplier::query()->where('name', 'Petr')->value('note'));
        // The unit's own form picks from the list.
        Livewire::test(ListStockUnits::class)->callTableAction('edit', $first, ['supplier' => 'Petr'])->assertHasNoTableActionErrors();
        $this->assertSame('Petr', $first->fresh()->supplier);

        // The list page: what was bought from whom; a supplier the books still name cannot be deleted.
        $petr = Supplier::query()->where('name', 'Petr')->sole();
        $unused = Supplier::query()->where('name', 'Mironet')->sole();
        $list = Livewire::test(ManageSuppliers::class);
        $list->assertCanSeeTableRecords(Supplier::query()->get())
            ->assertTableActionHidden('delete', $petr)->assertTableActionVisible('delete', $unused);
        $list->callAction('create', ['name' => 'Datart']);
        $this->assertTrue(Supplier::query()->where('name', 'Datart')->exists());
        $list->callTableAction('delete', $unused);
        $this->assertNull($unused->fresh());
        // Renamed in the list, renamed on its units.
        $list->callTableAction('edit', $petr, ['name' => 'Пётр Новак']);
        $this->assertSame('Пётр Новак', $first->fresh()->supplier);
    }

    public function test_what_was_in_stock_before_the_books_becomes_units_and_the_chat_can_write_them(): void
    {
        $variant = $this->variant(quantity: 2);
        Schema::drop('stock_units');
        Schema::drop('sales');
        (require database_path('migrations/2026_11_11_110000_create_stock_units.php'))->up();
        (require database_path('migrations/2026_11_11_120000_stock_units_outlive_their_product.php'))->up();
        (require database_path('migrations/2026_12_06_100000_create_sales.php'))->up();
        $this->assertSame(2, DB::table('stock_units')->where('product_variant_id', $variant->id)->where('status', 'in_stock')->count());
        // Units that were there before they carried a name get their product's.
        $this->assertSame(2, DB::table('stock_units')->where('product_title', 'Samsung PM9A1 512 GB')->where('currency', 'CZK')->count());
        $this->assertSame(2, DB::table('stock_units')->whereNotNull('code')->distinct()->count('code'));

        $unit = $variant->stockUnits()->orderBy('id')->firstOrFail();
        $operator = app(DatabaseOperatorService::class);
        $operator->execute($operator->prepare([['action' => 'update', 'table' => 'stock_units', 'selection' => ['ids' => [$unit->id]],
            'values' => ['purchase_price' => 900, 'supplier' => 'Petr', 'status' => 'sold', 'sold_price' => 1400]]]));
        $this->assertSame(['900.00', 'Petr', StockUnit::SOLD, '1400.00'],
            [$unit->fresh()->purchase_price, $unit->fresh()->supplier, $unit->fresh()->status, $unit->fresh()->sold_price]);
        $this->assertSame(1, $variant->fresh()->quantity);
        // A sale marked without a date is today's: without one the month's books would not count it
        // (seen with the real model, 2026-11-11: «отметь U-000002 проданной за 1400»).
        $this->assertSame(now()->toDateString(), $unit->fresh()->sold_at?->toDateString());
        // Sold with nothing said about the price is sold at the configuration's price.
        $other = $variant->stockUnits()->inStock()->firstOrFail();
        $operator->execute($operator->prepare([['action' => 'update', 'table' => 'stock_units', 'selection' => ['ids' => [$other->id]],
            'values' => ['status' => 'sold']]]));
        $this->assertSame(['1000.00', true], [$other->fresh()->sold_price, $other->fresh()->sold_at !== null]);
        // Back in stock from the chat, the sale is forgotten.
        $operator->execute($operator->prepare([['action' => 'update', 'table' => 'stock_units', 'selection' => ['ids' => [$other->id]],
            'values' => ['status' => 'in_stock']]]));
        $this->assertSame([StockUnit::IN_STOCK, null, null], [$other->fresh()->status, $other->fresh()->sold_at, $other->fresh()->sold_price]);
    }

    public function test_what_the_books_know_stays_when_its_product_is_renamed_and_then_deleted(): void
    {
        $this->travelTo('2026-11-11 12:00:00');
        $variant = $this->variant(quantity: 4, price: 2000);
        [$sold, $described, $blank, $writtenOff] = $variant->stockUnits()->orderBy('id')->get()->all();
        // A unit is called as its product from the first day.
        $this->assertSame(['Samsung PM9A1 512 GB', 'CZK'], [$sold->product_title, $sold->currency]);
        $sold->update(['purchase_price' => 1000, 'purchased_at' => '2026-10-01']);
        $books = app(StockUnits::class);
        $books->sell($sold, '1900', '2026-11-05 10:00:00');
        $described->update(['purchase_price' => 1100, 'supplier' => 'Petr']);
        $books->writeOff($writtenOff, ['reason' => 'Потеряна']);

        $variant->product->update(['title' => 'Samsung PM9A1 512 GB NVMe']);
        $variant->update(['currency' => 'EUR']);
        $this->assertSame(['Samsung PM9A1 512 GB NVMe', 'EUR'], [$sold->fresh()->product_title, $sold->fresh()->currency]);

        $variant->product->delete();

        $this->assertNull(ProductVariant::query()->find($variant->id));
        // What was sold stays as it was, only without the link.
        $this->assertSame([StockUnit::SOLD, '1900.00', null, 'Samsung PM9A1 512 GB NVMe', 'EUR'], [$sold->fresh()->status,
            $sold->fresh()->sold_price, $sold->fresh()->product_variant_id, $sold->fresh()->product_title, $sold->fresh()->currency]);
        $this->assertSame([StockUnit::WRITTEN_OFF, null], [$writtenOff->fresh()->status, $writtenOff->fresh()->product_variant_id]);
        // A described item in stock left the catalog without a sale: written off. A row that only stood for the quantity is gone.
        $this->assertSame([StockUnit::WRITTEN_OFF, null, '1100.00'],
            [$described->fresh()->status, $described->fresh()->sold_price, $described->fresh()->purchase_price]);
        $this->assertNull($blank->fresh());

        // The month's sale is still in the books, in the unit's own currency.
        $summary = app(StockBooks::class)->summary();
        $this->assertSame(['EUR', 1900.0, 1, 900.0, 0], [$summary['currency'], $summary['sold'], $summary['sold_count'], $summary['profit'], $summary['in_stock']]);

        // Such a unit has no shelf to return to: neither a button nor the chat puts it back.
        $books->restore($sold->fresh());
        $this->assertSame(StockUnit::SOLD, $sold->fresh()->status);
        $operator = app(DatabaseOperatorService::class);
        try {
            $operator->execute($operator->prepare([['action' => 'update', 'table' => 'stock_units', 'selection' => ['ids' => [$sold->id]],
                'values' => ['status' => 'in_stock']]]));
            $this->fail('A unit without a product came back to stock.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('удалён из каталога', $exception->getMessage());
        }
        // What the chat may still do with it: correct the sale.
        $operator->execute($operator->prepare([['action' => 'update', 'table' => 'stock_units', 'selection' => ['ids' => [$sold->id]],
            'values' => ['sold_price' => 1850]]]));
        $this->assertSame('1850.00', $sold->fresh()->sold_price);
    }

    public function test_one_configuration_deleted_alone_leaves_its_sales_and_the_lists_show_them(): void
    {
        $this->admin();
        $kept = $this->variant(quantity: 1, price: 1000);
        $leaving = $kept->product->variants()->create(['condition' => 'new', 'price' => 3000, 'currency' => 'CZK', 'quantity' => 2,
            'stock_status' => 'in_stock', 'is_default' => false, 'is_active' => true]);
        [$sold, $blank] = $leaving->stockUnits()->orderBy('id')->get()->all();
        app(StockUnits::class)->sell($sold, '2900', now());

        $leaving->delete();

        $this->assertSame([StockUnit::SOLD, null], [$sold->fresh()->status, $sold->fresh()->product_variant_id]);
        $this->assertNull($blank->fresh());
        $this->assertSame(1, $kept->fresh()->quantity);
        $this->assertModelExists($kept->product);

        // The deal outlives the configuration as its unit does.
        Livewire::test(RecentSales::class)->assertOk()->assertSee('Samsung PM9A1 512 GB')->assertSee($sold->fresh()->sale->code);
        $list = Livewire::test(ListStockUnits::class)->set('activeTab', 'sold');
        $list->assertCanSeeTableRecords([$sold->fresh()])->assertSee('Товар удалён из каталога')
            ->assertTableActionHidden('restore', $sold->fresh());
        // A unit of a product that is still there can come back.
        $staying = $kept->stockUnits()->sole();
        app(StockUnits::class)->sell($staying, '950', now());
        Livewire::test(ListStockUnits::class)->set('activeTab', 'sold')->assertTableActionVisible('restore', $staying->fresh());
    }

    public function test_deleting_a_product_in_telegram_says_what_stays_in_the_books(): void
    {
        $variant = $this->variant(quantity: 2, price: 1000);
        app(StockUnits::class)->sell($variant->stockUnits()->orderBy('id')->firstOrFail(), '950', now());
        $this->assertSame(1, app(StockUnits::class)->keptAfter($variant->product));

        $update = TelegramUpdate::query()->create(['update_id' => 770001, 'telegram_user_id' => '7', 'chat_id' => '7',
            'text' => 'delete', 'payload' => [], 'status' => 'processing']);
        $deletion = app(TelegramCatalogDeletion::class);
        $operation = AiOperation::query()->create(['idempotency_key' => 'delete-with-books', 'telegram_update_id' => $update->id,
            'telegram_user_id' => '7', 'tool' => 'PrepareProductDeletion', 'action' => 'delete_product', 'target_type' => Product::class,
            'target_id' => $variant->product_id, 'status' => 'awaiting_confirmation', 'payload' => [
                'catalog_fingerprint' => $deletion->fingerprint($variant->product), 'expires_at' => now()->addMinutes(10)->getTimestamp()]]);

        $answer = $deletion->resolve($operation->id, 'confirm', $update);

        $this->assertStringContainsString('удалён навсегда', $answer['message']);
        $this->assertStringContainsString('В учёте остались его единицы: 1', $answer['message']);
        $this->assertSame(1, StockUnit::query()->whereNull('product_variant_id')->where('status', StockUnit::SOLD)->count());
    }

    /**
     * Decision of 2026-12-12: items that came are written in one step - how many and what each was bought for -
     * instead of a quantity raised and every new row filled in by hand. They are in stock at once, past the open
     * product form, and the form follows.
     */
    public function test_items_that_came_are_written_as_one_purchase(): void
    {
        $this->admin();
        $this->travelTo('2026-12-12 12:00:00');
        $variant = $this->variant(quantity: 1, price: 1000);
        $old = $variant->stockUnits()->sole();

        $units = app(StockUnits::class)->receive($variant, 3, ['purchase_price' => '700', 'purchased_at' => '2026-12-10', 'supplier' => ' alza ', 'purchase_document' => 'F-2026-77']);
        $this->assertCount(3, $units);
        $this->assertSame([['700.00', '2026-12-10', 'alza', 'F-2026-77', StockUnit::IN_STOCK, 'Samsung PM9A1 512 GB', 'CZK']], $units
            ->map(fn (StockUnit $unit): array => [$unit->purchase_price, $unit->purchased_at->toDateString(), $unit->supplier, $unit->purchase_document,
                $unit->status, $unit->product_title, $unit->currency])->unique()->values()->all());
        $this->assertCount(3, $units->pluck('code')->filter()->unique());
        $this->assertSame([4, 4, 4], [$variant->quantity, $variant->fresh()->quantity, $variant->stockUnits()->inStock()->count()]);
        $this->assertSame(['alza'], Supplier::query()->pluck('name')->all());
        // Nothing came is not a purchase, and a slip of the hand is not a warehouse.
        foreach ([0, 1000] as $count) {
            try {
                app(StockUnits::class)->receive($variant, $count, ['purchase_price' => '700']);
                $this->fail('A purchase of '.$count.' items was written.');
            } catch (ValidationException $exception) {
                $this->assertSame(['quantity'], array_keys($exception->errors()));
            }
        }
        $this->assertSame(4, StockUnit::query()->count());

        // On the product's page the button stands in the configuration's block, beside «Продать».
        $page = Livewire::test(EditProduct::class, ['record' => $variant->product_id]);
        $key = array_key_first($page->get('data.variants'));
        $rows = fn (): array => $page->get("data.variants.$key.stock_units");
        $block = TestAction::make('purchaseVariant')->schemaComponent('variants')->arguments(['item' => $key]);
        $page->assertActionVisible($block);
        // What is typed into a row and not saved yet is not lost by a purchase written past the form.
        $page->set("data.variants.$key.stock_units.".collect($rows())->search(fn (array $row): bool => ($row['id'] ?? null) === $old->id).'.serial_number', 'SN-OLD');
        $page->callAction($block, data: ['quantity' => 2, 'purchase_price' => 650, 'purchased_at' => '2026-12-11', 'supplier' => 'alza'])->assertHasNoActionErrors();
        $this->assertSame([6, 6, 'SN-OLD'], [$variant->fresh()->quantity, (int) $page->get("data.variants.$key.quantity"), $old->fresh()->serial_number]);
        $came = $variant->stockUnits()->where('purchase_price', 650)->orderBy('id')->get();
        $this->assertSame([2, ['2026-12-11'], ['alza']], [$came->count(), $came->map(fn (StockUnit $unit): string => $unit->purchased_at->toDateString())->unique()->all(),
            $came->pluck('supplier')->unique()->all()]);
        // The open form shows the items that came, each with its number and its purchase.
        $this->assertSame($variant->stockUnits()->inStock()->orderBy('id')->pluck('id')->all(), array_values(array_column($rows(), 'id')));
        $this->assertSame([[$came[0]->code, '650', 'alza'], [$came[1]->code, '650', 'alza']], array_values(array_map(
            fn (array $row): array => [$row['code'], (string) $row['purchase_price'], $row['supplier']],
            array_filter($rows(), fn (array $row): bool => in_array($row['id'], $came->pluck('id')->all(), true)))));
        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame([6, 6], [$variant->fresh()->quantity, StockUnit::query()->count()]);
        // A purchase says what the items cost.
        $page->callAction($block, data: ['quantity' => 1, 'purchase_price' => null])->assertHasActionErrors(['purchase_price' => ['required']]);
        $page->unmountAction();
        // A configuration not saved yet has no shelf for items to come to.
        $page->callAction(TestAction::make('add')->schemaComponent('variants'));
        $page->assertActionHidden(TestAction::make('purchaseVariant')->schemaComponent('variants')->arguments(['item' => array_key_last($page->get('data.variants'))]));

        // Where no product is at hand - the pages of the stock and the list of products - the product is chosen in the form.
        Livewire::test(ListPurchases::class)->callAction('recordPurchase', data: ['variant_id' => $variant->id, 'quantity' => 2, 'purchase_price' => 500, 'purchase_document' => 'F-78'])
            ->assertHasNoActionErrors();
        $this->assertSame([8, 2], [$variant->fresh()->quantity, StockUnit::query()->where('purchase_document', 'F-78')->where('purchase_price', 500)->count()]);
        // The day of a purchase written today is today unless another is named.
        $this->assertSame(['2026-12-12'], StockUnit::query()->where('purchase_document', 'F-78')->get()->map(fn (StockUnit $unit): string => $unit->purchased_at->toDateString())->unique()->all());
        Livewire::test(ListStockUnits::class)->assertActionVisible('recordPurchase');
        Livewire::test(ListProducts::class)->assertActionVisible('recordPurchase')
            ->callAction('recordPurchase', data: ['variant_id' => null, 'quantity' => 1, 'purchase_price' => 500])->assertHasActionErrors(['variant_id']);
        $this->assertSame(8, StockUnit::query()->count());
    }

    /**
     * Decision of 2026-12-12: one purchase is written to many items at once - on the product's page to the
     * configuration's items in stock, in the lists of the stock to the units ticked, sold ones too. Only what is
     * filled in is written, and an item that has a purchase price keeps it unless all were named.
     */
    public function test_one_purchase_is_written_to_many_items_at_once(): void
    {
        $this->admin();
        $variant = $this->variant(quantity: 4, price: 1000);
        [$first, $second, $third, $fourth] = $variant->stockUnits()->orderBy('id')->get()->all();
        $first->update(['purchase_price' => 500]);
        Supplier::named('Alza');

        $page = Livewire::test(EditProduct::class, ['record' => $variant->product_id]);
        $key = array_key_first($page->get('data.variants'));
        $rows = fn (): array => $page->get("data.variants.$key.stock_units");
        $rowOf = fn (StockUnit $unit): string => (string) collect($rows())->search(fn (array $row): bool => ($row['id'] ?? null) === $unit->id);
        $button = TestAction::make('describeUnits')->schemaComponent("variants.$key.stockUnitsSection");
        // A price typed into a row and not saved yet counts as that item's, and a row not saved yet is an item too.
        $page->set("data.variants.$key.stock_units.".$rowOf($second).'.purchase_price', '650');
        $page->callAction(TestAction::make('add')->schemaComponent("variants.$key.stock_units"));
        $new = (string) array_key_last($rows());

        $page->mountAction($button);
        $this->assertSame(PurchaseAction::MISSING, $page->instance()->mountedActions[0]['data']['which']);
        $page->setActionData(['purchase_price' => 700, 'supplier' => 'Alza'])->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame([['500.00', null], ['650.00', null], ['700.00', 'Alza'], ['700.00', 'Alza']], collect([$first, $second, $third, $fourth])
            ->map(fn (StockUnit $unit): array => [$unit->fresh()->purchase_price, $unit->fresh()->supplier])->all());
        $this->assertSame([['500', null], ['650', null], ['700', 'Alza'], ['700', 'Alza'], ['700', 'Alza']], array_values(array_map(
            fn (array $row): array => [(string) $row['purchase_price'], $row['supplier']], $rows())));
        $this->assertNull($rows()[$new]['id']);
        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame([5, 3], [$variant->fresh()->quantity, $variant->stockUnits()->where('purchase_price', 700)->where('supplier', 'Alza')->count()]);

        // Every item has a price now: there is no choice to make, and what is filled in goes to all of them.
        $page = Livewire::test(EditProduct::class, ['record' => $variant->product_id]);
        $key = array_key_first($page->get('data.variants'));
        $button = TestAction::make('describeUnits')->schemaComponent("variants.$key.stockUnitsSection");
        $page->mountAction($button)->assertSchemaComponentHidden('which', 'mountedActionSchema0');
        $page->setActionData(['purchased_at' => '2026-12-01'])->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame([['2026-12-01'], ['500.00', '650.00', '700.00']], [
            $variant->stockUnits()->get()->map(fn (StockUnit $unit): string => $unit->purchased_at->toDateString())->unique()->values()->all(),
            $variant->stockUnits()->orderBy('purchase_price')->pluck('purchase_price')->unique()->values()->all()]);
        // Nothing filled in is nothing to write.
        $page->callAction($button, data: [])->assertHasActionErrors(['purchase_price']);

        // In the lists of the stock: the units ticked, whatever became of them.
        app(StockUnits::class)->sell($fourth, '950');
        Livewire::test(ListPurchases::class)->callTableBulkAction('describePurchase', [$first, $fourth], data: ['purchase_price' => 800, 'purchase_document' => 'F-1'])
            ->assertHasNoTableBulkActionErrors();
        $this->assertSame([['800.00', 'F-1', '2026-12-01'], ['800.00', 'F-1', '2026-12-01'], ['650.00', null, '2026-12-01']], collect([$first, $fourth, $second])
            ->map(fn (StockUnit $unit): array => [$unit->fresh()->purchase_price, $unit->fresh()->purchase_document, $unit->fresh()->purchased_at->toDateString()])->all());
        // The sale of the unit sold counts its profit from the purchase written afterwards.
        $this->assertSame(150.0, (float) Sale::query()->withMoney()->sole()->profit);
        Livewire::test(ListStockUnits::class)->callTableBulkAction('describePurchase', [$second], data: ['supplier' => 'Alza'])->assertHasNoTableBulkActionErrors();
        $this->assertSame(['650.00', 'Alza'], [$second->fresh()->purchase_price, $second->fresh()->supplier]);
    }

    /** Decision of 2026-12-12: an item sold left the product's page without a trace, and nothing there led to it. */
    public function test_the_products_page_says_where_its_items_went(): void
    {
        $this->admin();
        $variant = $this->variant(quantity: 4, price: 1000);
        $other = $this->variant(quantity: 2);
        [$first, $second, $third, $fourth] = $variant->stockUnits()->orderBy('id')->get()->all();
        // What stands under the table of a configuration's items: the words, and where each link leads.
        $line = function () use ($variant): array {
            $page = Livewire::test(EditProduct::class, ['record' => $variant->product_id]);
            $key = array_key_first($page->get('data.variants'));
            $below = $page->instance()->getSchema('form')->getComponentByStatePath("variants.$key.stock_units")
                ->getChildSchema(Field::BELOW_CONTENT_SCHEMA_KEY)?->getComponents() ?? [];

            return array_map(fn (Text|Action $part): array|string => $part instanceof Action
                ? [$part->getLabel(), $part->getUrl(), $part->shouldOpenUrlInNewTab()] : $part->getContent(), $below);
        };
        // Everything is in stock: there is nothing to say.
        $this->assertSame([], $line());

        $firstSale = app(StockUnits::class)->sell($first, '950');
        $product = ['filters' => ['product' => ['value' => $variant->product_id]]];
        $sales = SaleResource::getUrl('index', $product);
        $writtenOff = StockUnitResource::getUrl('index', ['tab' => 'written_off', ...$product]);
        $this->assertSame(['Ушли из наличия:', ['продано 1 шт.', $sales, true]], $line());
        $secondSale = app(StockUnits::class)->sell($second, '900');
        app(StockUnits::class)->writeOff($third, ['reason' => 'Потеряна']);
        $otherSale = app(StockUnits::class)->sell($other->stockUnits()->first(), '800');
        $this->assertSame(['Ушли из наличия:', ['продано 2 шт.', $sales, true], ['списано 1 шт.', $writtenOff, true]], $line());

        // The sold ones open as the product's sales: what each went for, to whom, and what it earned.
        $list = Livewire::withQueryParams($product)->test(ListSales::class)
            ->assertCanSeeTableRecords([$firstSale, $secondSale])->assertCanNotSeeTableRecords([$otherSale]);
        $this->assertSame(['Товар: Samsung PM9A1 512 GB'], array_map(fn (Indicator $indicator): string => (string) $indicator->getLabel(),
            array_values($list->instance()->getTable()->getFilterIndicators())));
        // The written-off ones open in the stock's list, on their tab, with the product chosen.
        Livewire::withQueryParams(['tab' => 'written_off', ...$product])->test(ListStockUnits::class)
            ->assertCanSeeTableRecords([$third])->assertCanNotSeeTableRecords([$first, $fourth, ...$other->stockUnits])
            ->set('activeTab', 'sold')->assertCanSeeTableRecords([$first, $second])->assertCanNotSeeTableRecords([$third, ...$other->stockUnits]);
        // The same choice in the history of purchases: every item the product had, and no other product's.
        Livewire::test(ListPurchases::class)->set('tableFilters.product.value', $other->product_id)
            ->assertCanSeeTableRecords($other->stockUnits)->assertCanNotSeeTableRecords([$first, $third, $fourth]);
    }

    private function variant(int $quantity, int $price = 1000): ProductVariant
    {
        $product = Product::query()->create(['title' => 'Samsung PM9A1 512 GB', 'category_id' => Category::query()->where('slug', 'laptops')->value('id'),
            'product_type' => 'component', 'status' => 'published', 'is_active' => true, 'published_at' => now()]);

        return $product->variants()->create(['condition' => 'used', 'price' => $price, 'currency' => 'CZK', 'quantity' => $quantity,
            'stock_status' => 'in_stock', 'is_default' => true, 'is_active' => true]);
    }

    private function admin(): void
    {
        config(['services.admin.name' => 'ningredy']);
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
    }
}
