<?php

namespace Tests\Feature;

use App\Filament\Resources\StockUnits\Pages\ListStockUnits;
use App\Filament\Resources\StockUnits\StockUnitResource;
use App\Models\Category;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockUnit;
use App\Models\User;
use App\Services\Catalog\StockUnits;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Text;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The list of units is where items are found by a number or a supplier and ticked, so items are offered otherwise there
 * too (decision of 2026-12-13): the window «Цена и состояние» of the product's page, without its choice of items, and a
 * column that says what an item in stock is sold as.
 */
class OffersInTheListOfUnitsTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string>|null */
    private ?array $log = null;

    public function test_items_of_one_configuration_ticked_in_the_list_move_as_the_window_of_their_product_moves_them(): void
    {
        $this->admin();
        $group = CustomerGroup::query()->create(['name' => 'Wholesale']);
        $source = $this->variant(quantity: 3, price: 900, extra: ['group_prices' => [$group->id => 850]]);
        [$first, $second, $third] = $source->stockUnits()->orderBy('id')->get()->all();
        $first->update(['purchase_price' => 600, 'supplier' => 'Alza']);
        $other = $this->variant($this->product('Samsung PM9A1 512 GB'), quantity: 1, price: 500);
        $sold = $other->stockUnits()->sole();
        app(StockUnits::class)->sell($sold, '500');
        $list = Livewire::test(ListStockUnits::class)->set('activeTab', 'all');
        $leftOut = 'Не в наличии и останутся как есть: '.$this->number($sold).' (продана).';

        // The window opens on what the ticked items are sold as now and no group's price; the sold one is named as left out.
        $list->mountTableBulkAction('offerTickedUnits', [$first, $second, $sold]);
        $data = $list->instance()->mountedActions[0]['data'];
        $this->assertSame(['new', 900.0, [$group->id => null]], [$data['condition'], $data['price'], $data['group_prices']]);
        $this->assertSame([$leftOut], $this->lines($list));
        // The line of the product's page says what will happen before it does.
        $list->setActionData(['condition' => 'used', 'price' => '700']);
        $this->assertSame(['В новый вариант «Б/у · 700 CZK» перейдёт 2 шт. На сайте его можно выбрать отдельно.', $leftOut], $this->lines($list));
        $list->callMountedAction()->assertHasNoActionErrors()->assertNotified('2 шт. теперь отдельным вариантом: '.$this->inOnePiece('Б/у · 700 CZK'));

        $copy = $source->product->variants()->where('condition', 'used')->sole();
        $this->assertSame([[$first->id, $second->id], [$third->id]], [$copy->stockUnits()->orderBy('id')->pluck('id')->all(), $source->stockUnits()->inStock()->pluck('id')->all()]);
        // Each item keeps its number and its purchase; the group's price of the dearer offer is not carried over.
        $this->assertSame([$first->code, '600.00', 'Alza'], [$first->fresh()->code, $first->fresh()->purchase_price, $first->fresh()->supplier]);
        $this->assertSame([0, '850.00'], [$copy->groupPrices()->count(), $source->groupPrices()->value('price')]);
        $this->assertSame([StockUnit::SOLD, $other->id], [$sold->fresh()->status, $sold->fresh()->product_variant_id]);
        $list->assertDispatched('deselectAllTableRecords');

        // The last item of the main configuration joins the offer made: the main one stays, sold out.
        $list->mountTableBulkAction('offerTickedUnits', [$third])->setActionData(['condition' => 'used', 'price' => '700']);
        $this->assertSame(['В вариант «Б/у · 700 CZK», который уже есть у этого товара, перейдёт 1 шт. Его цены для групп клиентов остаются, кроме заполненных здесь.'],
            $this->lines($list));
        $list->callMountedAction()->assertHasNoActionErrors()->assertNotified('1 шт. теперь в варианте: '.$this->inOnePiece('Б/у · 700 CZK'));
        $this->assertSame([3, 0, ProductVariant::OUT_OF_STOCK], [$copy->fresh()->quantity, $source->fresh()->quantity, $source->fresh()->stock_status]);

        // All of them back: the offer made for them had nothing else, and it goes.
        $list->mountTableBulkAction('offerTickedUnits', [$first, $second, $third])->setActionData(['condition' => 'new', 'price' => '900']);
        $this->assertSame(['В вариант «Новый · 900 CZK», который уже есть у этого товара, перейдёт 3 шт. Его цены для групп клиентов остаются, кроме заполненных здесь. Эта конфигурация опустеет и будет удалена.'],
            $this->lines($list));
        $list->callMountedAction()->assertHasNoActionErrors();
        $this->assertNull(ProductVariant::query()->find($copy->id));
        $this->assertSame([3, ProductVariant::IN_STOCK], [$source->fresh()->quantity, $source->fresh()->stock_status]);

        // Only items that left ticked: nothing to change, and nothing changes.
        $list->mountTableBulkAction('offerTickedUnits', [$sold]);
        $this->assertSame(['Менять нечего: отмеченных штук нет в наличии.'], $this->lines($list));
        $list->setActionData(['condition' => 'used', 'price' => '400'])->callMountedAction()->assertNotified('Менять нечего: отмеченных штук нет в наличии.');
        $this->assertSame([1, 'new', '500.00'], [$other->product->variants()->count(), $other->fresh()->condition, $other->fresh()->price]);
    }

    public function test_items_of_several_configurations_move_each_within_its_own_product_in_one_step_or_not_at_all(): void
    {
        $this->admin();
        // Made before the laptop, so the list - the newest first - brings the laptop's item first: its move is what a refusal takes back.
        $holder = $this->variant($this->product('Samsung PM9A1 512 GB, the other card'), quantity: 0, price: 990, extra: ['sku' => 'PM9A1-512']);
        $drive = $this->variant($this->product('Samsung PM9A1 512 GB'), quantity: 1, price: 500, condition: 'used', extra: ['sku' => 'PM9A1-512']);
        $laptop = $this->variant(quantity: 3, price: 900);
        [$first, $second, $third] = $laptop->stockUnits()->orderBy('id')->get()->all();
        app(StockUnits::class)->sell($third, '900');
        $driveUnit = $drive->stockUnits()->sole();
        $list = Livewire::test(ListStockUnits::class)->set('activeTab', 'all');

        // Another product holds the drive's code in the condition asked: refused under the condition, and the laptop's item stays.
        $list->mountTableBulkAction('offerTickedUnits', [$first, $driveUnit])->setActionData(['condition' => 'new', 'price' => '450'])
            ->callMountedAction()->assertHasActionErrors(['condition']);
        $this->assertStringContainsString('уже у товара #'.$holder->product_id, $list->errors()->first('mountedActions.0.data.condition'));
        $this->assertSame([1, 1, 2, 1, 'used'], [$laptop->product->variants()->count(), $drive->product->variants()->count(), $laptop->fresh()->quantity,
            $drive->fresh()->quantity, $drive->fresh()->condition]);

        // Each configuration is said apart, with its product; the item sold is left out.
        $list = Livewire::test(ListStockUnits::class)->set('activeTab', 'all')
            ->mountTableBulkAction('offerTickedUnits', [$first, $driveUnit, $third]);
        // They share no price: the field is left empty, and each keeps its own unless one is typed.
        $this->assertSame([null, 'new'], [$list->instance()->mountedActions[0]['data']['price'], $list->instance()->mountedActions[0]['data']['condition']]);
        $list->setActionData(['condition' => 'used', 'price' => '450']);
        $this->assertSame([
            '«Lenovo ThinkPad T14 · Новый · 900 CZK»: В новый вариант «Б/у · 450 CZK» перейдёт 1 шт. На сайте его можно выбрать отдельно.',
            '«Samsung PM9A1 512 GB · Б/у · 500 CZK»: Это все штуки конфигурации: она сама станет «Б/у · 450 CZK».',
            'Не в наличии и останутся как есть: '.$this->number($third).' (продана).',
        ], $this->lines($list));
        $list->callMountedAction()->assertHasNoActionErrors()->assertNotified('Цена и состояние изменены у 2 шт.');

        // Each moved within its own product, in one step.
        $copy = $laptop->product->variants()->where('condition', 'used')->sole();
        $this->assertSame([[$first->id], [$second->id]], [$copy->stockUnits()->pluck('id')->all(), $laptop->stockUnits()->inStock()->pluck('id')->all()]);
        $this->assertSame([1, 'used', '450.00', 1], [$drive->product->variants()->count(), $drive->fresh()->condition, $drive->fresh()->price, $drive->fresh()->quantity]);
        $this->assertSame([$laptop->product_id, $drive->product_id, StockUnit::SOLD], [$first->fresh()->variant->product_id, $driveUnit->fresh()->variant->product_id, $third->fresh()->status]);

        // Ticked again with a configuration that sells them so already: that one is passed by and said to have stayed.
        $list->mountTableBulkAction('offerTickedUnits', [$second, $driveUnit])->setActionData(['condition' => 'used', 'price' => '450'])
            ->callMountedAction()->assertHasNoActionErrors()->assertNotified('1 шт. теперь в варианте: '.$this->inOnePiece('Б/у · 450 CZK'));
        $this->assertSame([2, 0, 1], [$copy->fresh()->quantity, $laptop->fresh()->quantity, $drive->fresh()->quantity]);
    }

    public function test_the_window_over_ticked_units_promises_the_site_only_to_a_variant_made_with_a_price(): void
    {
        $this->admin();
        // Made before the laptop, so the list - the newest first - says the laptop's line first.
        $unpriced = $this->variant($this->product('Samsung PM9A1 512 GB'), quantity: 2, price: null);
        $priced = $this->variant(quantity: 3, price: 900);
        [$pricedUnit, $unpricedUnit] = [$priced->stockUnits()->orderBy('id')->first(), $unpriced->stockUnits()->orderBy('id')->first()];
        $list = Livewire::test(ListStockUnits::class)->set('activeTab', 'all');

        // The line is the product page's own: a variant made without a price is not a choice on the site (decision of 2026-12-19).
        $list->mountTableBulkAction('offerTickedUnits', [$pricedUnit, $unpricedUnit])->setActionData(['condition' => 'used', 'price' => '']);
        $this->assertSame([
            '«Lenovo ThinkPad T14 · Новый · 900 CZK»: В новый вариант «Б/у · 900 CZK» перейдёт 1 шт. На сайте его можно выбрать отдельно.',
            '«Samsung PM9A1 512 GB · Новый»: В новый вариант «Б/у» перейдёт 1 шт. Без цены он на сайте не предлагается.',
        ], $this->lines($list));
        $list->setActionData(['price' => '0']);
        $this->assertStringEndsWith('перейдёт 1 шт. Без цены он на сайте не предлагается.', $this->lines($list)[0]);
        $list->setActionData(['price' => '450'])->callMountedAction()->assertHasNoActionErrors()->assertNotified('Цена и состояние изменены у 2 шт.');
        // The items priced in the window are offered; the drive's configuration they came from still has no price and is not.
        $this->assertSame([[450.0, 900.0], [450.0]], [$priced->product->variants()->offered()->cheapestFirst()->pluck('price')->map(fn (mixed $price): float => (float) $price)->all(),
            $unpriced->product->variants()->offered()->pluck('price')->map(fn (mixed $price): float => (float) $price)->all()]);
    }

    public function test_the_list_says_what_an_item_in_stock_is_sold_as_and_keeps_its_price_behind_the_columns_button(): void
    {
        $this->admin();
        $new = $this->variant(quantity: 2, price: 900);
        $used = $this->variant($new->product, quantity: 1, price: 700, condition: 'used');
        [$first, $second] = $new->stockUnits()->orderBy('id')->get()->all();
        app(StockUnits::class)->sell($second, '880');
        $usedUnit = $used->stockUnits()->sole();

        $list = Livewire::test(ListStockUnits::class)->set('activeTab', 'all');
        // An item that left is sold as nothing: what it went for is its own price of sale.
        $list->assertTableColumnStateSet('offer_condition', 'Новый', $first)->assertTableColumnStateSet('offer_condition', 'Б/у', $usedUnit)
            ->assertTableColumnStateSet('offer_condition', null, $second)
            ->assertTableColumnStateSet('offer_price', 900, $first)->assertTableColumnStateSet('offer_price', 700, $usedUnit)
            ->assertTableColumnStateSet('offer_price', null, $second);
        // The table runs wider than a screen of 1440 pixels already: the price waits behind the columns' button.
        $list->assertCanRenderTableColumn('offer_condition')->assertCanNotRenderTableColumn('offer_price');
        $shown = collect($list->get('tableColumns'))->map(fn (array $column): array => $column['name'] === 'offer_price' ? [...$column, 'isToggled' => true] : $column)->all();
        $list->call('applyTableColumnManager', $shown)->assertCanRenderTableColumn('offer_price');

        // Zero is no price (decision of 2026-12-19): the list does not name it as one.
        $used->update(['price' => 0]);
        Livewire::test(ListStockUnits::class)->set('activeTab', 'all')->assertTableColumnStateSet('offer_price', null, $usedUnit)
            ->assertTableColumnStateSet('offer_condition', 'Б/у', $usedUnit);
    }

    public function test_the_list_asks_as_many_queries_for_many_items_as_for_a_few(): void
    {
        $this->admin();
        $count = fn (): int => count($this->queries(fn () => $this->get(StockUnitResource::getUrl('index', ['tab' => 'all']))->assertOk()));
        $this->items(2);
        // The first answer of a test also reads what later ones find at hand.
        $count();
        $few = $count();

        $this->items(8);
        $this->assertGreaterThan(10, StockUnit::query()->count());
        $this->assertSame($few, $count());
    }

    /** Products of two items each, one of them sold: rows with a configuration, a product and a sale to read. */
    private function items(int $products): void
    {
        foreach (range(1, $products) as $index) {
            $variant = $this->variant($this->product('Product '.uniqid()), quantity: 2, price: 500 + $index, condition: $index % 2 === 0 ? 'used' : 'new');
            app(StockUnits::class)->sell($variant->stockUnits()->firstOrFail(), '500');
        }
    }

    /**
     * The lines under the window's fields that say what will happen, as shown.
     *
     * @return list<string>
     */
    private function lines(Testable $list): array
    {
        return collect($list->instance()->getSchema('mountedActionSchema0')->getFlatComponents(withHidden: true))
            ->filter(fn ($component): bool => $component instanceof Text && preg_match('/(^|\.)offerOutcome\d*$/', (string) $component->getKey()) === 1
                && ! $component->isHidden())
            ->map(fn (Text $line): string => (string) $line->getContent())->values()->all();
    }

    /** A unit's number as a window lists it: held to its digits on a narrow screen. */
    private function number(StockUnit $unit): string
    {
        return str_replace('-', "-\u{2060}", (string) $unit->code);
    }

    /** A variant's label as a notification shows it: no space to break at, the slash held to the letter after it. */
    private function inOnePiece(string $label): string
    {
        return str_replace([' ', '/'], ["\u{00A0}", "/\u{2060}"], $label);
    }

    /** @return list<string> the queries the callback ran */
    private function queries(callable $run): array
    {
        if ($this->log === null) {
            DB::listen(function (QueryExecuted $query): void {
                $this->log[] = $query->sql;
            });
        }
        $this->log = [];
        $run();
        $queries = $this->log;
        $this->log = [];

        return $queries;
    }

    private function product(string $title = 'Lenovo ThinkPad T14'): Product
    {
        return Product::query()->create(['title' => $title, 'category_id' => Category::query()->where('slug', 'laptops')->value('id'),
            'product_type' => 'laptop', 'status' => 'published', 'is_active' => true, 'published_at' => now()]);
    }

    /** @param  array<string, mixed>  $extra */
    private function variant(?Product $product = null, int $quantity = 3, int|string|null $price = 900, string $condition = 'new', array $extra = []): ProductVariant
    {
        $product ??= $this->product();

        return $product->variants()->create(['condition' => $condition, 'price' => $price, 'currency' => 'CZK', 'quantity' => $quantity,
            'stock_status' => $quantity > 0 ? ProductVariant::IN_STOCK : ProductVariant::OUT_OF_STOCK,
            'is_default' => ! $product->variants()->exists(), 'is_active' => true, ...$extra]);
    }

    private function admin(): void
    {
        config(['services.admin.name' => 'ningredy']);
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
    }
}
