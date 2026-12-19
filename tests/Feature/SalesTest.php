<?php

namespace Tests\Feature;

use App\Ai\Tools\RecordSale;
use App\Filament\Pages\Accounting;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Sales\Pages\ListSales;
use App\Filament\Resources\Sales\SaleResource;
use App\Filament\Resources\StockUnits\Pages\ListStockUnits;
use App\Filament\Schemas\SaleAction;
use App\Filament\Support\BooksPeriod;
use App\Filament\Widgets\Accounting\BooksStats;
use App\Filament\Widgets\Accounting\PaymentChart;
use App\Filament\Widgets\Accounting\RecentSales;
use App\Filament\Widgets\Accounting\SalesChart;
use App\Filament\Widgets\Accounting\TopProductsChart;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\CustomerGroupPrice;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\StockUnit;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Catalog\Sales;
use App\Services\Catalog\StockBooks;
use App\Services\Catalog\StockUnits;
use App\Services\DatabaseOperator\DatabaseOperatorService;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Text;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Decision of 2026-12-06: a sale is a deal of its own - what went, how many, at what price each,
 * to whom, how it was paid - written from one form, from a unit's button, by a quantity going
 * down or in the chat; the units sold are its lines, and the books go on reading the units.
 */
class SalesTest extends TestCase
{
    use RefreshDatabase;

    public function test_one_deal_sells_several_products_and_keeps_who_bought_them(): void
    {
        $this->travelTo('2026-12-06 12:00:00');
        $drives = $this->variant('Samsung PM9A1 512 GB', quantity: 3, price: 1000);
        $memory = $this->variant('Kingston Fury 16 GB', quantity: 2, price: 600);
        $described = $drives->stockUnits()->orderBy('id')->firstOrFail();
        $described->update(['purchase_price' => 700, 'serial_number' => 'S5H7NS0R']);

        $sale = app(Sales::class)->record([
            'a' => ['variant_id' => $drives->id, 'quantity' => 2, 'price' => 950, 'unit_ids' => [$described->id]],
            'b' => ['variant_id' => $memory->id, 'quantity' => 1, 'price' => null],
        ], ['buyer_name' => '  Ivan Novák ', 'buyer_contact' => '+420 777 000 111', 'payment_method' => Sale::CASH,
            'document' => '2026-114', 'sold_at' => '2026-12-05 16:30:00']);

        $this->assertSame(['S-000001', 'Ivan Novák', '+420 777 000 111', Sale::CASH, '2026-114', 'CZK', '2026-12-05 16:30:00'],
            [$sale->code, $sale->buyer_name, $sale->buyer_contact, $sale->payment_method, $sale->document, $sale->currency, $sale->sold_at->toDateTimeString()]);
        $this->assertSame([1, 1], [$drives->fresh()->quantity, $memory->fresh()->quantity]);
        $units = $sale->units()->orderBy('id')->get();
        // The unit that was named went, and one more of the same; a line without a price sells at the product's.
        $this->assertTrue($units->contains('id', $described->id));
        $this->assertSame(['950.00', '950.00', '600.00'], $units->pluck('sold_price')->all());
        $this->assertSame(['2026-12-05 16:30:00'], $units->map(fn (StockUnit $unit): string => $unit->sold_at->toDateTimeString())->unique()->values()->all());
        $money = Sale::query()->withMoney()->sole();
        // Only the unit with a purchase price says what was earned.
        $this->assertSame([3, 2500.0, 250.0], [$money->units_count, (float) $money->total, (float) $money->profit]);
        $this->assertSame(['Samsung PM9A1 512 GB ×2', 'Kingston Fury 16 GB'], $sale->contents());
    }

    public function test_a_sale_of_more_than_there_is_writes_nothing(): void
    {
        $drives = $this->variant('Samsung PM9A1 512 GB', quantity: 1);
        $memory = $this->variant('Kingston Fury 16 GB', quantity: 2);

        try {
            app(Sales::class)->record(['first' => ['variant_id' => $memory->id, 'quantity' => 1], 'second' => ['variant_id' => $drives->id, 'quantity' => 2]]);
            $this->fail('Two items of one in stock were sold.');
        } catch (ValidationException $exception) {
            $this->assertSame(['lines.second.quantity'], array_keys($exception->errors()));
            $this->assertStringContainsString('В наличии 1 шт.', $exception->errors()['lines.second.quantity'][0]);
        }
        $this->assertSame([0, 1, 2], [Sale::query()->count(), $drives->fresh()->quantity, $memory->fresh()->quantity]);

        // One deal is one currency, and a unit sold already is not sold again.
        $euro = $this->variant('Lenovo ThinkPad T14', quantity: 1, currency: 'EUR');
        $this->assertSame(['lines'], array_keys($this->refused(fn () => app(Sales::class)->record([['variant_id' => $drives->id], ['variant_id' => $euro->id]]))));
        $unit = $drives->stockUnits()->sole();
        app(StockUnits::class)->sell($unit, '900');
        $this->assertSame(['lines.0.unit_ids'], array_keys($this->refused(fn () => app(Sales::class)->record([['unit_ids' => [$unit->id]]]))));
        $this->assertSame(1, Sale::query()->count());
    }

    public function test_a_unit_sold_by_any_path_belongs_to_a_sale_and_a_sale_always_has_units(): void
    {
        $this->travelTo('2026-12-06 12:00:00');
        $variant = $this->variant('Samsung PM9A1 512 GB', quantity: 5, price: 1000);

        // Three items leaving with the quantity are one deal without a buyer.
        $variant->update(['quantity' => 2]);
        $sale = Sale::query()->sole();
        $this->assertSame([3, null, 'CZK', '2026-12-06 12:00:00'], [$sale->units()->count(), $sale->buyer_name, $sale->currency, $sale->sold_at->toDateTimeString()]);

        // A unit marked sold by itself gets a sale of its own, dated as the unit says.
        [$first, $second] = $variant->stockUnits()->inStock()->orderBy('id')->get()->all();
        $first->update(['status' => StockUnit::SOLD, 'sold_price' => 900, 'sold_at' => '2026-12-01 10:00:00']);
        $own = $first->fresh()->sale;
        $this->assertNotSame($sale->id, $own->id);
        $this->assertSame(['S-000002', '2026-12-01 10:00:00'], [$own->code, $own->sold_at->toDateTimeString()]);

        // A deal has one day: moved on the sale it moves on its units, moved on a unit it moves on the sale.
        $sale->update(['sold_at' => '2026-12-03 09:00:00', 'buyer_name' => 'Petra']);
        $this->assertSame(['2026-12-03 09:00:00'], $sale->units()->get()->map(fn (StockUnit $unit): string => $unit->sold_at->toDateTimeString())->unique()->values()->all());
        $sale->units()->firstOrFail()->update(['sold_at' => '2026-12-04 09:00:00']);
        $this->assertSame('2026-12-04 09:00:00', $sale->fresh()->sold_at->toDateTimeString());
        $this->assertSame(1, $sale->units()->get()->map(fn (StockUnit $unit): string => $unit->sold_at->toDateTimeString())->unique()->count());

        // Back in stock, a unit leaves its sale; the sale goes with its last unit.
        app(StockUnits::class)->restore($first->fresh());
        $this->assertNull($first->fresh()->sale_id);
        $this->assertModelMissing($own);
        $this->assertSame(2, $variant->fresh()->quantity);
        // A row deleted as a slip takes its sale along too.
        $second->update(['status' => StockUnit::SOLD]);
        $slip = $second->fresh()->sale;
        $second->fresh()->delete();
        $this->assertModelMissing($slip);

        // A cancelled sale returns what has a shelf; a unit whose product is gone stays sold and keeps the sale.
        $other = $this->variant('Kingston Fury 16 GB', quantity: 1, price: 600);
        $mixed = app(Sales::class)->record([['variant_id' => $variant->id, 'quantity' => 1], ['variant_id' => $other->id, 'quantity' => 1]]);
        $other->product->delete();
        $this->assertSame(['returned' => 1, 'kept' => 1], app(Sales::class)->cancel($mixed));
        $this->assertModelExists($mixed);
        $this->assertFalse($mixed->delete());
        $this->assertSame([StockUnit::SOLD, $mixed->id], [$mixed->units()->sole()->status, $mixed->units()->sole()->sale_id]);
        $this->assertSame(['returned' => 3, 'kept' => 0], app(Sales::class)->cancel($sale));
        $this->assertModelMissing($sale);
        $this->assertSame(4, $variant->fresh()->quantity);
    }

    public function test_units_sold_before_sales_existed_become_sales_of_their_own(): void
    {
        $variant = $this->variant('Samsung PM9A1 512 GB', quantity: 3);
        Schema::table('stock_units', fn ($table) => $table->dropForeign(['sale_id']));
        Schema::table('stock_units', fn ($table) => $table->dropIndex(['sale_id']));
        Schema::table('stock_units', fn ($table) => $table->dropColumn('sale_id'));
        Schema::drop('sales');
        [$first, $second, $inStock] = DB::table('stock_units')->orderBy('id')->pluck('id')->all();
        DB::table('stock_units')->where('id', $first)->update(['status' => 'sold', 'sold_at' => '2026-11-20 10:00:00', 'sold_price' => 900]);
        DB::table('stock_units')->where('id', $second)->update(['status' => 'sold', 'sold_at' => null, 'sold_price' => 950, 'updated_at' => '2026-11-25 08:00:00']);

        (require database_path('migrations/2026_12_06_100000_create_sales.php'))->up();

        $this->assertSame(['S-000001' => '2026-11-20 10:00:00', 'S-000002' => '2026-11-25 08:00:00'],
            Sale::query()->orderBy('id')->get()->mapWithKeys(fn (Sale $sale): array => [$sale->code => $sale->sold_at->toDateTimeString()])->all());
        $this->assertSame([1, 1, null], [StockUnit::query()->find($first)->sale->units()->count(),
            (int) StockUnit::query()->find($second)->sale_id - (int) StockUnit::query()->find($first)->sale_id, StockUnit::query()->find($inStock)->sale_id]);
        $this->assertSame('2026-11-25 08:00:00', StockUnit::query()->find($second)->sold_at->toDateTimeString());
        // The next sale goes on from there.
        $this->assertSame('S-000003', app(Sales::class)->record([['variant_id' => $variant->id]])->code);
    }

    public function test_products_ticked_in_the_list_are_sold_from_one_form(): void
    {
        $this->admin();
        $drives = $this->variant('Samsung PM9A1 512 GB', quantity: 3, price: 1000);
        $memory = $this->variant('Kingston Fury 16 GB', quantity: 2, price: 600);
        $empty = $this->variant('Lenovo ThinkPad T14', quantity: 0, price: 9000);
        $customer = Customer::query()->create(['name' => 'Ivan Novák', 'company' => 'Novák s.r.o.', 'email' => 'ivan@example.test',
            'phone' => '+420 777 000 111', 'password' => 'secret-password', 'is_active' => true]);

        $list = Livewire::test(ListProducts::class);
        $list->assertTableBulkActionExists('sellProducts')->assertTableActionExists('sellProduct');

        // The form opens with a line for each product ticked, at its price.
        $list->mountTableBulkAction('sellProducts', [$drives->product, $memory->product]);
        $lines = $list->instance()->mountedActions[0]['data']['lines'];
        $shown = collect($lines)->mapWithKeys(fn (array $line): array => [(int) $line['variant_id'] => [(int) $line['quantity'], (float) $line['price']]]);
        $this->assertSame([$drives->id => [1, 1000.0], $memory->id => [1, 600.0]], $shown->sortKeys()->all());
        $first = collect($lines)->search(fn (array $line): bool => (int) $line['variant_id'] === $drives->id);
        $second = collect($lines)->search(fn (array $line): bool => (int) $line['variant_id'] === $memory->id);
        $list->setTableBulkActionData(['lines' => [$first => ['quantity' => 2, 'price' => 950], $second => ['price' => 550]],
            'payment_method' => Sale::CARD, 'customer_id' => $customer->id, 'document' => '2026-114'])
            ->callMountedTableBulkAction()->assertHasNoTableBulkActionErrors();

        $sale = Sale::query()->sole();
        // A customer of the shop gives the sale their name and contact; the sale keeps them itself.
        $this->assertSame([Sale::CARD, 'Ivan Novák, Novák s.r.o.', '+420 777 000 111', '2026-114', $customer->id],
            [$sale->payment_method, $sale->buyer_name, $sale->buyer_contact, $sale->document, $sale->customer_id]);
        $this->assertSame(['950.00', '950.00', '550.00'], $sale->units()->orderBy('id')->pluck('sold_price')->all());
        $this->assertSame([1, 1], [$drives->fresh()->quantity, $memory->fresh()->quantity]);
        $customer->delete();
        $this->assertSame([null, 'Ivan Novák, Novák s.r.o.'], [$sale->fresh()->customer_id, $sale->fresh()->buyer_name]);

        // More than there is, is said under that line; nothing is sold.
        Livewire::test(ListProducts::class)->mountTableAction('sellProduct', $empty->product)->callMountedTableAction()->assertHasTableActionErrors();
        $list = Livewire::test(ListProducts::class)->mountTableAction('sellProduct', $memory->product);
        $line = array_key_first($list->instance()->mountedActions[0]['data']['lines']);
        $list->setTableActionData(['lines' => [$line => ['quantity' => 2]]])->callMountedTableAction()
            ->assertHasTableActionErrors(["lines.{$line}.quantity"]);
        $this->assertSame([1, 1], [Sale::query()->count(), $memory->fresh()->quantity]);
        // One product's row sells that product, and the very unit named.
        $unit = $drives->stockUnits()->inStock()->sole();
        $list = Livewire::test(ListProducts::class)->mountTableAction('sellProduct', $drives->product);
        $line = array_key_first($list->instance()->mountedActions[0]['data']['lines']);
        $list->setTableActionData(['lines' => [$line => ['unit_ids' => [$unit->id]]], 'buyer_name' => 'Petra'])
            ->callMountedTableAction()->assertHasNoTableActionErrors();
        $this->assertSame(['Petra', StockUnit::SOLD, 0], [$unit->fresh()->sale->buyer_name, $unit->fresh()->status, $drives->fresh()->quantity]);
    }

    /**
     * Decision of 2026-12-08: on the product's page each item in stock is sold from its own row, in place of the bin,
     * and the sale form opens with that very item - of two near-identical used ones, the one in better shape. The open
     * product form then shows the item gone, and saving it afterwards neither fails nor brings the item back.
     */
    public function test_an_item_is_sold_from_its_own_row_on_the_product_page(): void
    {
        $this->admin();
        $drives = $this->variant('Samsung PM9A1 512 GB', quantity: 2, price: 1000);
        [$worn, $better] = $drives->stockUnits()->orderBy('id')->get()->all();
        $better->update(['note' => 'лучше состояние', 'purchase_price' => 700]);

        $page = Livewire::test(EditProduct::class, ['record' => $drives->product_id]);
        $key = array_key_first($page->get('data.variants'));
        $rowOf = fn (StockUnit $unit): string => (string) collect($page->get("data.variants.$key.stock_units"))
            ->search(fn (array $row): bool => ($row['id'] ?? null) === $unit->id);
        $action = fn (string $name, string $row): TestAction => TestAction::make($name)->schemaComponent("variants.$key.stock_units")->arguments(['item' => $row]);
        $page->assertActionVisible($action('sellUnit', $rowOf($better)))->assertActionHidden($action('delete', $rowOf($better)));

        $page->mountAction($action('sellUnit', $rowOf($better)));
        $line = collect($page->instance()->mountedActions[0]['data']['lines'])->sole();
        $this->assertSame([$drives->id, 1, 1000.0, [$better->id]],
            [(int) $line['variant_id'], (int) $line['quantity'], (float) $line['price'], array_map('intval', $line['unit_ids'])]);
        $page->setActionData(['buyer_name' => 'Petra', 'payment_method' => Sale::CASH])->callMountedAction()->assertHasNoActionErrors();

        $sale = Sale::query()->sole();
        $this->assertSame(['Petra', Sale::CASH, [$better->id]], [$sale->buyer_name, $sale->payment_method, $sale->units()->pluck('id')->all()]);
        $this->assertSame([StockUnit::IN_STOCK, StockUnit::SOLD, 1], [$worn->fresh()->status, $better->fresh()->status, $drives->fresh()->quantity]);
        // The open form follows: the item that went is no longer a row, and the quantity is its rows.
        $this->assertSame([$worn->id], array_values(array_column($page->get("data.variants.$key.stock_units"), 'id')));
        $this->assertSame(1, (int) $page->get("data.variants.$key.quantity"));
        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame([1, 1, 2], [$drives->fresh()->quantity, $drives->stockUnits()->inStock()->count(), StockUnit::query()->count()]);
        $this->assertSame(1, Sale::query()->count());

        // A row added and not saved yet is not an item of the shop: it has the bin, not «Продать».
        $page = Livewire::test(EditProduct::class, ['record' => $drives->product_id]);
        $key = array_key_first($page->get('data.variants'));
        $page->callAction(TestAction::make('add')->schemaComponent("variants.$key.stock_units"));
        $new = (string) array_key_last($page->get("data.variants.$key.stock_units"));
        $page->assertActionHidden($action('sellUnit', $new))->assertActionVisible($action('delete', $new));

        // The list of products has the sale form at hand, with nothing ticked.
        Livewire::test(ListProducts::class)->assertActionVisible('recordSale');
    }

    /**
     * Decision of 2026-12-12: a sale started on the product's page first writes what the open form says about the items
     * in stock. A purchase price typed into the rows and not saved yet used to be lost: the sale wrote past the form,
     * the rows of the items that went were dropped with what was typed in them, and the sale had no purchase price
     * and no profit.
     */
    public function test_a_sale_from_the_product_page_first_writes_what_the_form_says_about_the_items(): void
    {
        $this->admin();
        $memory = $this->variant('Kingston Fury 32 GB', quantity: 3, price: 8000);
        [$first, $second, $third] = $memory->stockUnits()->orderBy('id')->get()->all();

        $page = Livewire::test(EditProduct::class, ['record' => $memory->product_id]);
        $key = array_key_first($page->get('data.variants'));
        $cell = fn (StockUnit $unit, string $field): string => "data.variants.$key.stock_units."
            .collect($page->get("data.variants.$key.stock_units"))->search(fn (array $row): bool => ($row['id'] ?? null) === $unit->id).'.'.$field;
        // Typed into every row; the form is not saved.
        foreach ([$first, $second, $third] as $unit) {
            $page->set($cell($unit, 'purchase_price'), '7000');
        }
        $page->set($cell($third, 'serial_number'), 'SN-3')->set($cell($third, 'supplier'), 'Alza');
        $block = TestAction::make('sellVariant')->schemaComponent('variants')->arguments(['item' => $key]);

        // The sale form opens on what was typed: an item is named by its purchase price in the list of items.
        $page->mountAction($block);
        $this->assertSame(['7000.00', '7000.00', '7000.00'], $memory->stockUnits()->orderBy('id')->pluck('purchase_price')->all());
        $line = array_key_first($page->instance()->mountedActions[0]['data']['lines']);
        $page->setActionData(['lines' => [$line => ['quantity' => 2, 'price' => 7500]]])->callMountedAction()->assertHasNoActionErrors();

        $sale = Sale::query()->sole();
        $this->assertSame([[$first->id, '7000.00', '7500.00'], [$second->id, '7000.00', '7500.00']],
            $sale->units()->orderBy('id')->get()->map(fn (StockUnit $unit): array => [$unit->id, $unit->purchase_price, $unit->sold_price])->all());
        // The item that stayed keeps what was typed, in the books and in the form, and saving the form changes nothing.
        $this->assertSame(['7000.00', 'SN-3', 'Alza'], [$third->fresh()->purchase_price, $third->fresh()->serial_number, $third->fresh()->supplier]);
        $this->assertSame([[$third->id, '7000', 'SN-3']], array_values(array_map(fn (array $row): array => [$row['id'], (string) $row['purchase_price'], $row['serial_number']],
            $page->get("data.variants.$key.stock_units"))));
        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame([1, 3, 1], [$memory->fresh()->quantity, StockUnit::query()->count(), Sale::query()->count()]);

        // The item's own row and the page's header write it too.
        $page->set($cell($third, 'purchase_price'), '6500');
        $page->mountAction(TestAction::make('sellUnit')->schemaComponent("variants.$key.stock_units")
            ->arguments(['item' => explode('.', $cell($third, 'id'))[4]]));
        $this->assertSame('6500.00', $third->fresh()->purchase_price);
        $page->unmountAction();
        $page->set($cell($third, 'note'), 'коробка помята')->mountAction('sellProduct');
        $this->assertSame('коробка помята', $third->fresh()->note);
        $page->unmountAction();

        // What is not a price is said under its cell: the sale form does not open and nothing is written.
        $page->set($cell($third, 'purchase_price'), 'дорого')->set($cell($third, 'note'), 'другая заметка');
        $page->mountAction($block)->assertHasErrors([$cell($third, 'purchase_price')]);
        $this->assertSame([], $page->instance()->mountedActions);
        $this->assertSame(['6500.00', 'коробка помята', 1], [$third->fresh()->purchase_price, $third->fresh()->note, Sale::query()->count()]);

        // A row emptied by hand is written as empty: the form is what the item is known by.
        $page->set($cell($third, 'purchase_price'), '')->set($cell($third, 'note'), '')->mountAction($block);
        $this->assertSame([null, null, 'SN-3'], [$third->fresh()->purchase_price, $third->fresh()->note, $third->fresh()->serial_number]);
    }

    /**
     * Decision of 2026-12-12: the sale form takes its prices from the configuration's own price or from the price a
     * group of customers has for it, by the seller's choice; a customer of a group brings the group's prices with them,
     * as on the site. A price typed by hand stays whatever is chosen.
     */
    public function test_the_sale_form_prices_its_lines_for_a_group_of_customers(): void
    {
        $this->admin();
        $drives = $this->variant('Samsung PM9A1 512 GB', quantity: 3, price: 1000);
        $memory = $this->variant('Kingston Fury 16 GB', quantity: 2, price: 600);
        $wholesale = CustomerGroup::query()->create(['name' => 'Wholesale']);
        CustomerGroupPrice::query()->create(['customer_group_id' => $wholesale->id, 'product_variant_id' => $drives->id, 'price' => 800]);
        // A group's price of zero is no price (decision of 2026-12-19): the line takes the ordinary one, as the site does.
        CustomerGroupPrice::query()->create(['customer_group_id' => $wholesale->id, 'product_variant_id' => $memory->id, 'price' => 0]);
        $partner = Customer::query()->create(['customer_group_id' => $wholesale->id, 'name' => 'Ivan Novák', 'email' => 'ivan@example.test',
            'password' => 'secret-password', 'is_active' => true]);
        $walkIn = Customer::query()->create(['name' => 'Petra', 'email' => 'petra@example.test', 'password' => 'secret-password', 'is_active' => true]);

        $list = Livewire::test(ListProducts::class)->mountTableBulkAction('sellProducts', [$drives->product, $memory->product]);
        $data = fn (): array => $list->instance()->mountedActions[0]['data'];
        $line = fn (ProductVariant $variant): string => (string) collect($data()['lines'])->search(fn (array $line): bool => (int) $line['variant_id'] === $variant->id);
        [$first, $second] = [$line($drives), $line($memory)];
        $prices = fn (): array => [(float) $data()['lines'][$first]['price'], (float) $data()['lines'][$second]['price']];
        $this->assertSame([SaleAction::ORDINARY, [1000.0, 600.0]], [$data()['price_source'], $prices()]);

        // The group's price where the group has one, the ordinary one where it has none.
        $list->setTableBulkActionData(['price_source' => (string) $wholesale->id]);
        $this->assertSame([800.0, 600.0], $prices());
        // A price typed by hand is not the source's to change, there and back.
        $list->setTableBulkActionData(['lines' => [$second => ['price' => 550]]])->setTableBulkActionData(['price_source' => SaleAction::ORDINARY]);
        $this->assertSame([1000.0, 550.0], $prices());

        // A customer of the group brings its prices; a customer of no group brings the ordinary ones.
        $list->setTableBulkActionData(['customer_id' => $partner->id]);
        $this->assertSame([(string) $wholesale->id, [800.0, 550.0]], [(string) $data()['price_source'], $prices()]);
        $list->setTableBulkActionData(['customer_id' => $walkIn->id]);
        $this->assertSame([SaleAction::ORDINARY, [1000.0, 550.0]], [$data()['price_source'], $prices()]);
        $list->setTableBulkActionData(['customer_id' => $partner->id]);

        // A product chosen in a line comes at the price of the source chosen.
        $list->setTableBulkActionData(['lines' => [$second => ['variant_id' => $drives->id]]]);
        $this->assertSame([800.0, 800.0], $prices());
        $list->callMountedTableBulkAction()->assertHasNoTableBulkActionErrors();

        $sale = Sale::query()->sole();
        $this->assertSame([$partner->id, ['800.00', '800.00']], [$sale->customer_id, $sale->units()->pluck('sold_price')->all()]);

        // A group no longer in use is not a source of prices, and a shop without groups in use has no choice to make.
        $wholesale->update(['is_active' => false]);
        $list = Livewire::test(ListProducts::class)->mountTableAction('sellProduct', $drives->product);
        $list->setTableActionData(['customer_id' => $partner->id]);
        $this->assertSame([SaleAction::ORDINARY, 1000.0], [$list->instance()->mountedActions[0]['data']['price_source'],
            (float) collect($list->instance()->mountedActions[0]['data']['lines'])->sole()['price']]);
        $list->assertSchemaComponentHidden('price_source', 'mountedActionSchema0');
    }

    /**
     * Decision of 2026-12-12: the sale form shows what the items of a line were bought for and what the deal earns,
     * and asks for a purchase price nobody wrote - at the moment the profit depends on it. A sale used to be written
     * without it silently, and its profit was found missing only when somebody opened the sale.
     */
    public function test_the_sale_form_shows_what_the_items_cost_and_asks_for_a_purchase_nobody_wrote(): void
    {
        $this->admin();
        $drives = $this->variant('Samsung PM9A1 512 GB', quantity: 3, price: 1000);
        [$first, $second, $third] = $drives->stockUnits()->orderBy('id')->get()->all();
        $first->update(['purchase_price' => 700]);
        $second->update(['purchase_price' => 650]);
        $memory = $this->variant('Kingston Fury 16 GB', quantity: 2, price: 600);

        // What a sale would take, with nothing written: a line that cannot be sold as it stands takes none.
        $leaving = app(Sales::class)->leaving(['x' => ['variant_id' => $drives->id, 'quantity' => 2], 'y' => ['variant_id' => $drives->id, 'quantity' => 5], 'z' => 'junk']);
        $this->assertSame(['x' => [$third->id, $first->id], 'y' => [], 'z' => []], array_map(fn ($units): array => $units->pluck('id')->all(), $leaving));
        $this->assertSame([3, 0], [$drives->fresh()->quantity, Sale::query()->count()]);

        $list = Livewire::test(ListProducts::class)->mountTableBulkAction('sellProducts', [$drives->product, $memory->product]);
        $data = fn (): array => $list->instance()->mountedActions[0]['data'];
        $line = fn (ProductVariant $variant): string => (string) collect($data()['lines'])->search(fn (array $line): bool => (int) $line['variant_id'] === $variant->id);
        [$x, $y] = [$line($drives), $line($memory)];
        // The open form of whichever page is looked at: the purchase field of a line, and the line under the table.
        $form = function () use (&$list) {
            return $list->instance()->getSchema('mountedActionSchema0');
        };
        $purchase = fn (string $key): TextInput => collect($form()->getFlatFields(withHidden: true))
            ->first(fn ($field): bool => str_ends_with($field->getStatePath(), "lines.$key.purchase_price"));
        $shown = fn (string $key): array => [$purchase($key)->isDisabled(), $purchase($key)->getPlaceholder()];
        $summary = fn (): string => (string) collect($form()->getFlatComponents(withHidden: true))
            ->first(fn ($component): bool => $component instanceof Text && str_ends_with((string) $component->getKey(), 'saleSummary'))->getContent();

        // One item of each: the drive nobody described goes first, and the memory has no purchase price at all.
        $this->assertSame([[false, 'нет у 1 шт.'], [false, 'нет у 1 шт.']], [$shown($x), $shown($y)]);
        $this->assertStringContainsString('У 2 шт. нет цены закупки', $summary());
        // The very item named has a purchase price: it is shown, and it is not the sale's to change.
        $list->setTableBulkActionData(['lines' => [$x => ['unit_ids' => [$first->id]]]]);
        $this->assertSame([true, '700'], $shown($x));
        // Two of them, bought for different money: the range, and one more takes the item without a price.
        $list->setTableBulkActionData(['lines' => [$x => ['unit_ids' => [$first->id, $second->id]]]]);
        $this->assertSame([2, [true, '650–700']], [(int) $data()['lines'][$x]['quantity'], $shown($x)]);
        $list->setTableBulkActionData(['lines' => [$x => ['quantity' => 3, 'price' => 950]]]);
        $this->assertSame([false, 'нет у 1 шт.'], $shown($x));

        // The purchase typed into the lines goes to the items that had none, and the deal says what it earns.
        $list->setTableBulkActionData(['lines' => [$x => ['purchase_price' => 600], $y => ['quantity' => 2, 'purchase_price' => 400]]]);
        $this->assertSame('Итого: 5 шт. на 4 050 CZK · закупка 2 750 · прибыль 1 300', str_replace("\u{a0}", ' ', $summary()));
        $list->callMountedTableBulkAction()->assertHasNoTableBulkActionErrors();

        $sale = Sale::query()->withMoney()->sole();
        $this->assertSame(['700.00', '650.00', '600.00', '400.00', '400.00'], $sale->units()->orderBy('id')->pluck('purchase_price')->all());
        $this->assertSame([4050.0, 1300.0], [(float) $sale->total, (float) $sale->profit]);

        // A line that asks for more than there is shows no purchase: the refusal comes when the sale is written.
        $rest = $this->variant('Crucial P3 1 TB', quantity: 1, price: 1500);
        $list = Livewire::test(ListProducts::class)->mountTableAction('sellProduct', $rest->product);
        $only = (string) array_key_first($list->instance()->mountedActions[0]['data']['lines']);
        $list->setTableActionData(['lines' => [$only => ['quantity' => 4]]]);
        $this->assertSame([true, null], [$purchase($only)->isDisabled(), $purchase($only)->getPlaceholder()]);
        $this->assertSame('', $summary());
        // Left empty, the purchase stays unknown: the sale is written, and it is listed among those that wait for it.
        $list->setTableActionData(['lines' => [$only => ['quantity' => 1]]])->callMountedTableAction()->assertHasNoTableActionErrors();
        $unpriced = Sale::query()->withoutPurchase()->sole();
        $this->assertSame([[$rest->stockUnits()->sole()->id], null], [$unpriced->units()->pluck('id')->all(), Sale::query()->withMoney()->findOrFail($unpriced->id)->profit]);

        $page = Livewire::test(ListSales::class)->set('activeTab', 'unpriced')->assertCanSeeTableRecords([$unpriced])->assertCanNotSeeTableRecords([$sale]);
        // One price for the items of the sale that have none, from the sale's own row; a sale that has it all has no such button.
        $page->assertTableActionVisible('completePurchase', $unpriced)->set('activeTab', 'all')->assertTableActionHidden('completePurchase', $sale)
            ->callTableAction('completePurchase', $unpriced, data: ['purchase_price' => 1100])->assertHasNoTableActionErrors();
        $this->assertSame(['1100.00', 400.0, 0], [$rest->stockUnits()->sole()->purchase_price, (float) Sale::query()->withMoney()->findOrFail($unpriced->id)->profit,
            Sale::query()->withoutPurchase()->count()]);
    }

    /**
     * Decision of 2026-12-08: a sale is found at the top of the product's page and in each configuration's block,
     * not only in the table of items further down. Both open the same form, and the open product form follows.
     */
    public function test_the_product_page_sells_from_its_header_and_from_a_configuration_block(): void
    {
        $this->admin();
        $black = $this->variant('Dell Pro 5 16', quantity: 2, price: 21000);
        $silver = $black->product->variants()->create(['name' => 'Silver', 'condition' => 'used', 'price' => 19000, 'currency' => 'CZK',
            'quantity' => 0, 'stock_status' => 'out_of_stock', 'is_default' => false, 'is_active' => true]);

        $page = Livewire::test(EditProduct::class, ['record' => $black->product_id]);
        $keyOf = fn (ProductVariant $variant): string => (string) collect($page->get('data.variants'))
            ->search(fn (array $row): bool => (int) ($row['id'] ?? 0) === $variant->id);
        $block = fn (ProductVariant $variant): TestAction => TestAction::make('sellVariant')->schemaComponent('variants')->arguments(['item' => $keyOf($variant)]);
        // A configuration with nothing in stock has nothing to sell.
        $page->assertActionVisible('sellProduct')->assertActionVisible($block($black))->assertActionHidden($block($silver));

        // The header opens the form with the configuration in stock.
        $page->mountAction('sellProduct');
        $line = collect($page->instance()->mountedActions[0]['data']['lines'])->sole();
        $this->assertSame([$black->id, 1, 21000.0], [(int) $line['variant_id'], (int) $line['quantity'], (float) $line['price']]);
        $page->setActionData(['buyer_name' => 'Jan'])->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame([1, 1], [(int) $page->get('data.variants.'.$keyOf($black).'.quantity'), $black->fresh()->quantity]);
        $this->assertCount(1, $page->get('data.variants.'.$keyOf($black).'.stock_units'));

        // The block sells its own configuration; the form follows again and is saved as it is.
        $page->callAction($block($black), data: ['buyer_name' => 'Petra', 'payment_method' => Sale::CARD])->assertHasNoActionErrors();
        $this->assertSame([0, 0], [(int) $page->get('data.variants.'.$keyOf($black).'.quantity'), $black->fresh()->quantity]);
        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame([0, 2, 2], [$black->fresh()->quantity, StockUnit::query()->where('status', StockUnit::SOLD)->count(), StockUnit::query()->count()]);
        $this->assertSame(['Jan', 'Petra'], Sale::query()->orderBy('id')->pluck('buyer_name')->all());
    }

    public function test_the_page_of_sales_lists_completes_and_cancels_them(): void
    {
        $this->admin();
        $this->travelTo('2026-12-06 12:00:00');
        $drives = $this->variant('Samsung PM9A1 512 GB', quantity: 4, price: 1000);
        $drives->stockUnits()->toBase()->update(['purchase_price' => 700]);
        $named = app(Sales::class)->record([['variant_id' => $drives->id, 'quantity' => 2, 'price' => 950]],
            ['buyer_name' => 'Ivan Novák', 'payment_method' => Sale::CASH, 'sold_at' => '2026-11-20 10:00:00']);
        // The unit's own button writes a sale too, with what is known about the buyer.
        $unit = $drives->stockUnits()->inStock()->firstOrFail();
        Livewire::test(ListStockUnits::class)->callTableAction('sell', $unit, ['sold_price' => 900, 'sold_at' => '2026-12-05 10:00:00',
            'payment_method' => Sale::TRANSFER, 'document' => 'FV-7'])->assertHasNoTableActionErrors();
        $quick = $unit->fresh()->sale;
        $this->assertSame([Sale::TRANSFER, 'FV-7', null, '2026-12-05 10:00:00', '900.00'],
            [$quick->payment_method, $quick->document, $quick->buyer_name, $quick->sold_at->toDateTimeString(), $unit->fresh()->sold_price]);
        Livewire::test(ListStockUnits::class)->set('activeTab', 'sold')->assertSee($quick->code);

        $list = Livewire::test(ListSales::class);
        $list->assertOk()->assertCanSeeTableRecords([$named, $quick])->assertSee('Samsung PM9A1 512 GB ×2')->assertSee('Ivan Novák')
            ->assertTableColumnSummarySet('total', 'total', 2800.0)->assertTableColumnSummarySet('profit', 'profit', 700.0);
        $this->assertSame(['all' => 2, 'unnamed' => 1, 'unpriced' => 0], array_map(fn ($tab): int => (int) $tab->getBadge(), $list->instance()->getTabs()));
        $list->set('activeTab', 'unnamed')->assertCanSeeTableRecords([$quick])->assertCanNotSeeTableRecords([$named]);
        $list->set('activeTab', 'all')->searchTable('S5H7NS0R')->assertCanNotSeeTableRecords([$named, $quick]);
        $unit->update(['serial_number' => 'S5H7NS0R']);
        $list->searchTable('S5H7NS0R')->assertCanSeeTableRecords([$quick])->assertCanNotSeeTableRecords([$named])->searchTable('');
        $list->filterTable('period', ['from' => '2026-12-01'])->assertCanSeeTableRecords([$quick])->assertCanNotSeeTableRecords([$named])
            ->resetTableFilters();

        // The card completes the deal and corrects a unit's price.
        $list->mountTableAction('edit', $quick);
        $row = array_key_first($list->instance()->mountedActions[0]['data']['units']);
        $list->setTableActionData(['buyer_name' => 'Petra', 'units' => [$row => ['sold_price' => 880]]])
            ->callMountedTableAction()->assertHasNoTableActionErrors();
        $this->assertSame(['Petra', '880.00', '700.00'], [$quick->fresh()->buyer_name, $unit->fresh()->sold_price, $unit->fresh()->purchase_price]);
        // What the unit was bought for is written in the card too (decision of 2026-12-12): a sale without it shows no profit.
        $list->mountTableAction('edit', $quick);
        $row = array_key_first($list->instance()->mountedActions[0]['data']['units']);
        $this->assertSame(700.0, (float) $list->instance()->mountedActions[0]['data']['units'][$row]['purchase_price']);
        $list->setTableActionData(['units' => [$row => ['purchase_price' => 650]]])->callMountedTableAction()->assertHasNoTableActionErrors();
        $this->assertSame(['650.00', '880.00', StockUnit::SOLD, $quick->id], [$unit->fresh()->purchase_price, $unit->fresh()->sold_price, $unit->fresh()->status, $unit->fresh()->sale_id]);
        $list->mountTableAction('edit', $quick)->setTableActionData(['units' => [$row => ['purchase_price' => 'дорого']]])
            ->callMountedTableAction()->assertHasTableActionErrors(["units.{$row}.purchase_price"]);
        $list->unmountTableAction();
        $list->mountTableAction('edit', $quick)->setTableActionData(['units' => [$row => ['purchase_price' => '']]])
            ->callMountedTableAction()->assertHasNoTableActionErrors();
        $this->assertSame([null, '880.00'], [$unit->fresh()->purchase_price, $unit->fresh()->sold_price]);
        $list->assertTableActionExists('view');

        // The page's own button writes a new sale.
        $list->mountAction('recordSale');
        $line = array_key_first($list->instance()->mountedActions[0]['data']['lines']);
        $list->setActionData(['lines' => [$line => ['variant_id' => $drives->id, 'quantity' => 1, 'price' => 990]], 'buyer_name' => 'Karel'])
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame([3, 0], [Sale::query()->count(), $drives->fresh()->quantity]);

        // Cancelling says what comes back before it runs, and then the sale is gone.
        $list->assertTableActionExists('cancelSale', fn (Action $action): bool => str_contains((string) $action->getModalDescription(), 'Штук вернётся в наличие: 2'), $named);
        $list->callTableAction('cancelSale', $named);
        $this->assertModelMissing($named);
        $this->assertSame(2, $drives->fresh()->quantity);
        // The whole list goes to a spreadsheet, a row per unit.
        $list->callAction('download')->assertFileDownloaded('sales-2026-12-06.csv');
        $this->assertStringContainsString('S-', SaleResource::getGlobalSearchResultUrl($quick));
    }

    public function test_the_books_are_read_for_a_period_and_draw_what_was_sold(): void
    {
        $this->admin();
        $this->travelTo('2026-12-06 12:00:00');
        $drives = $this->variant('Samsung PM9A1 512 GB', quantity: 4, price: 1000);
        $drives->stockUnits()->toBase()->update(['purchase_price' => 700]);
        $memory = $this->variant('Kingston Fury 16 GB', quantity: 2, price: 600);
        $sales = app(Sales::class);
        $sales->record([['variant_id' => $drives->id, 'quantity' => 2, 'price' => 950]], ['payment_method' => Sale::CASH, 'sold_at' => '2026-12-05 10:00:00']);
        $sales->record([['variant_id' => $memory->id, 'quantity' => 1, 'price' => 500]], ['payment_method' => Sale::CARD, 'sold_at' => '2026-12-05 15:00:00']);
        $sales->record([['variant_id' => $drives->id, 'quantity' => 1, 'price' => 1000]], ['sold_at' => '2026-10-10 10:00:00']);
        $books = app(StockBooks::class);

        // The last thirty days unless said otherwise.
        $month = $books->summary();
        $this->assertSame([2400.0, 3, 2, 1200.0, 500.0], [$month['sold'], $month['sold_count'], $month['sales_count'], $month['average_sale'], $month['profit']]);
        $autumn = $books->summary(...BooksPeriod::of(['period' => 'custom', 'from' => '2026-10-01', 'until' => '2026-10-31']));
        $this->assertSame([1000.0, 1, 300.0], [$autumn['sold'], $autumn['sales_count'], $autumn['profit']]);
        $this->assertSame('01.10.2026 – 31.10.2026', BooksPeriod::label(['period' => 'custom', 'from' => '2026-10-01', 'until' => '2026-10-31']));
        $this->assertSame('01.11.2026 – 30.11.2026', BooksPeriod::label(['period' => 'last_month']));

        // By day through a short period, by month through a long one.
        $days = $books->series(...BooksPeriod::of(['period' => '7']));
        $this->assertSame(['day', 8, '05.12', 2400.0, 500.0, 3], [$days['by'], count($days['labels']), $days['labels'][6], $days['sold'][6], $days['profit'][6], $days['count'][6]]);
        $year = $books->series(...BooksPeriod::of(['period' => 'year']));
        $this->assertSame(['month', 12, '10.2026', 1000.0, 2400.0], [$year['by'], count($year['labels']), $year['labels'][9], $year['sold'][9], $year['sold'][11]]);
        // How it was paid and what brought the most, the largest first.
        $this->assertSame([[Sale::CASH, 1900.0, 2], [Sale::CARD, 500.0, 1]],
            array_map(fn (array $row): array => [$row['payment'], $row['sold'], $row['count']], $books->byPayment()['rows']));
        $this->assertSame([['Samsung PM9A1 512 GB', 1900.0, 2], ['Kingston Fury 16 GB', 500.0, 1]],
            array_map(fn (array $row): array => [$row['title'], $row['sold'], $row['count']], $books->topProducts()['rows']));

        // The page has one choice of period above it, and every number of «the period» follows it.
        $page = Livewire::test(Accounting::class)->assertOk();
        $this->assertSame(BooksPeriod::DEFAULT, $page->get('filters.period'));
        $page->set('filters.period', 'custom')->set('filters.from', '2026-10-01')->set('filters.until', '2026-10-31')->assertOk();
        Livewire::test(BooksStats::class, ['pageFilters' => ['period' => '30']])->assertOk()
            ->assertSee('Продано за период')->assertSee('Продаж: 2 · единиц: 3 · средний чек 1 200 CZK');
        Livewire::test(BooksStats::class, ['pageFilters' => ['period' => 'custom', 'from' => '2026-10-01', 'until' => '2026-10-31']])
            ->assertSee('Продаж: 1 · единиц: 1 · средний чек 1 000 CZK');
        foreach ([SalesChart::class, PaymentChart::class, TopProductsChart::class] as $chart) {
            Livewire::test($chart, ['pageFilters' => ['period' => '30']])->assertOk()->assertSee('06.11.2026 – 06.12.2026');
        }
        Livewire::test(RecentSales::class)->assertOk()->assertSee('S-000001')->assertSee('Kingston Fury 16 GB');
    }

    public function test_a_sale_told_in_the_chat_is_recorded_or_asked_about(): void
    {
        $this->travelTo('2026-12-06 12:00:00');
        $drives = $this->variant('Samsung PM9A1 512 GB', quantity: 3, price: 1000);
        $drives->update(['sku' => '35312']);
        $unit = $drives->stockUnits()->orderBy('id')->firstOrFail();
        $unit->update(['serial_number' => 'S5H7NS0R']);
        $laptop = $this->variant('Lenovo ThinkPad T14', quantity: 1, price: 9000);
        $second = $laptop->product->variants()->create(['condition' => 'used', 'name' => '32 GB', 'price' => 11000, 'currency' => 'CZK',
            'quantity' => 1, 'stock_status' => 'in_stock', 'is_default' => false, 'is_active' => true]);
        $tool = fn (array $input): array => json_decode((string) (new RecordSale($this->update()))->handle(new Request($input)), true);

        // «продан 35312 за 20 крон Ивану, наличными»: the code names the configuration.
        $answer = $tool(['items' => [['ref' => '35312', 'price' => 20, 'currency' => 'czk']], 'buyer_name' => 'Иван', 'payment_method' => 'cash']);
        $this->assertSame([true, 'S-000001', 20.0, 'CZK', 'Иван'], [$answer['ok'], $answer['sale'], (float) $answer['total'], $answer['currency'], $answer['buyer_name']]);
        $this->assertSame([['product_id' => $drives->product_id, 'title' => 'Samsung PM9A1 512 GB', 'in_stock' => 2, 'on_sale' => true,
            'shown_on_site' => true, 'not_shown_reason' => null]], $answer['left']);
        $this->assertDatabaseHas('ai_operations', ['tool' => 'RecordSale', 'action' => 'record_sale', 'status' => 'completed']);
        // Nobody wrote what the item was bought for: the answer says the profit is not known, so the person is asked.
        $this->assertSame([null, 1], [$answer['profit'], $answer['without_purchase_price']]);

        // A unit is named by its number or its serial number, and it is that very unit that goes. A purchase price
        // said with the sale goes to the item that had none.
        $answer = $tool(['items' => [['ref' => 's5h7ns0r', 'price' => 900, 'purchase_price' => 600], ['ref' => "product:{$drives->product_id}", 'purchase_price' => 650]], 'document' => '114']);
        $this->assertSame([true, 1900.0, 2], [$answer['ok'], (float) $answer['total'], count($answer['units'])]);
        $this->assertSame([650.0, 0, '600.00'], [(float) $answer['profit'], $answer['without_purchase_price'], $unit->fresh()->purchase_price]);
        $this->assertSame([StockUnit::SOLD, '900.00', 0], [$unit->fresh()->status, $unit->fresh()->sold_price, $drives->fresh()->quantity]);

        // A product with two configurations in stock is asked about; nothing is written meanwhile.
        $answer = $tool(['items' => [['ref' => (string) $laptop->product_id]]]);
        $this->assertSame([false, false, 'ambiguous'], [$answer['ok'], $answer['recorded'], $answer['problems'][0]['reason']]);
        $this->assertSame(["variant:{$laptop->id}", "variant:{$second->id}"], array_column($answer['problems'][0]['candidates'], 'ref'));
        // Sold out, unknown, already sold, priced in another currency: said, not guessed.
        $this->assertSame('not_in_stock', $tool(['items' => [['ref' => '35312']]])['problems'][0]['reason']);
        $this->assertSame('not_found', $tool(['items' => [['ref' => 'no-such-code']]])['problems'][0]['reason']);
        $this->assertSame('not_in_stock', $tool(['items' => [['ref' => $unit->code]]])['problems'][0]['reason']);
        $this->assertSame('other_currency', $tool(['items' => [['ref' => "variant:{$second->id}", 'currency' => 'EUR']]])['problems'][0]['reason']);
        $this->assertSame(2, Sale::query()->count());
        $answer = $tool(['items' => [['ref' => "variant:{$second->id}", 'price' => 10500]], 'sold_at' => '2026-12-04']);
        $this->assertSame([true, '2026-12-04 00:00:00'], [$answer['ok'], $answer['sold_at']]);

        // The chat's data tools complete a sale; they neither create nor delete one.
        $operator = app(DatabaseOperatorService::class);
        $sale = Sale::query()->findOrFail($answer['sale_id']);
        $operator->execute($operator->prepare([['action' => 'update', 'table' => 'sales', 'selection' => ['ids' => [$sale->id]],
            'values' => ['buyer_name' => 'Petra', 'payment_method' => 'card']]]));
        $this->assertSame(['Petra', Sale::CARD], [$sale->fresh()->buyer_name, $sale->fresh()->payment_method]);
        foreach ([['action' => 'delete', 'table' => 'sales', 'selection' => ['ids' => [$sale->id]]],
            ['action' => 'create', 'table' => 'sales', 'values' => ['sold_at' => '2026-12-06']]] as $command) {
            try {
                $operator->prepare([$command]);
                $this->fail('A sale was created or deleted as a row.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('RecordSale', $exception->getMessage());
            }
        }
        // «Отмени продажу»: its units go back, and the sale disappears by itself.
        $operator->execute($operator->prepare([['action' => 'update', 'table' => 'stock_units',
            'selection' => ['filters' => [['column' => 'sale_id', 'operator' => '=', 'value' => $sale->id]]], 'values' => ['status' => 'in_stock']]]));
        $this->assertModelMissing($sale);
        $this->assertSame(1, $second->fresh()->quantity);
    }

    private function variant(string $title, int $quantity, int $price = 1000, string $currency = 'CZK'): ProductVariant
    {
        $product = Product::query()->create(['title' => $title, 'category_id' => Category::query()->where('slug', 'laptops')->value('id'),
            'product_type' => 'component', 'status' => 'published', 'is_active' => true, 'published_at' => now()]);

        return $product->variants()->create(['condition' => 'used', 'price' => $price, 'currency' => $currency, 'quantity' => $quantity,
            'stock_status' => $quantity > 0 ? 'in_stock' : 'out_of_stock', 'is_default' => true, 'is_active' => true]);
    }

    /** @return array<string, list<string>> */
    private function refused(callable $sale): array
    {
        try {
            $sale();
        } catch (ValidationException $exception) {
            return $exception->errors();
        }
        $this->fail('The sale was written.');
    }

    private function update(): TelegramUpdate
    {
        static $number = 990000;

        return TelegramUpdate::query()->create(['update_id' => ++$number, 'telegram_user_id' => '7', 'chat_id' => '7',
            'text' => 'продан 35312 за 20 крон', 'payload' => [], 'status' => 'processing']);
    }

    private function admin(): void
    {
        config(['services.admin.name' => 'ningredy']);
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
    }
}
