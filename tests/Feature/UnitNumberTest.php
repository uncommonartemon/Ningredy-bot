<?php

namespace Tests\Feature;

use App\Ai\Agents\ServerAssistantAgent;
use App\Ai\Tools\ReceiveStock;
use App\Ai\Tools\RecordSale;
use App\Ai\Tools\SearchCatalog;
use App\Ai\Tools\WriteOffStock;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Purchases\Pages\ListPurchases;
use App\Filament\Resources\Sales\Pages\ListSales;
use App\Filament\Resources\StockUnits\Pages\ListStockUnits;
use App\Filament\Resources\StockUnits\StockUnitResource;
use App\Filament\Support\ConfigurationOptions;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockUnit;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Catalog\ProductSearch;
use App\Services\Catalog\StockUnits;
use App\Services\Catalog\UnitNumber;
use App\Services\DatabaseOperator\DatabaseOperatorService;
use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Tools\Request;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Decision of 2026-12-23: a unit is found by its number however the number is typed - whole, short, with a sign, on the
 * other layout of the keyboard - in the lists of the stock, in the search above every page, among the products and in
 * the chat. Bare digits mean a unit only where the place says so.
 */
class UnitNumberTest extends TestCase
{
    use RefreshDatabase;

    private const array MARKED = ['U-000642', 'u-642', 'u642', 'U 642', '№642', '#642', '№ 642', 'г-000642', 'Г642'];

    /**
     * Those with the letter. A mark without it is the number of a row of the list it is typed into (decision of 2026-12-30):
     * the unit in the lists of units and in the chat, the product among the products, the sale among the sales.
     */
    private const array LETTERED = ['U-000642', 'u-642', 'u642', 'U 642', 'г-000642', 'Г642'];

    /** @return iterable<string, array{string, ?string, bool}> */
    public static function typed(): iterable
    {
        foreach ([...self::MARKED, '  u-642 ', 'U–642', "U-\u{2060}000642", '№U-000642'] as $text) {
            yield "marked «{$text}»" => [$text, 'U-000642', true];
        }
        foreach (['642', '000642', ' 642 '] as $text) {
            yield "bare «{$text}»" => [$text, 'U-000642', false];
        }
        yield 'more digits than the padding' => ['u1000642', 'U-1000642', true];
        foreach (['', 'U', '№', 'U-', 'S-000642', 'UX642', '642GB', 'U2723QE', 'у642', 'U-642-1', '6 42', '64.2', '-642', '0', 'U-000000', '4711378430141', 'U-4711378430141', "\xFF642\xFF"] as $text) {
            yield 'no number «'.mb_scrub($text).'»' => [$text, null, false];
        }
    }

    #[DataProvider('typed')]
    public function test_a_number_is_read_however_it_is_typed_and_nothing_else_is_taken_for_one(string $text, ?string $code, bool $marked): void
    {
        $this->assertSame($code, UnitNumber::read($text)?->code);
        $this->assertSame($marked, UnitNumber::marked($text) !== null);
    }

    public function test_the_lists_of_units_and_purchases_answer_a_marked_number_with_that_unit_alone_and_put_bare_digits_first(): void
    {
        $this->admin();
        [$unit, $other, $priced] = $this->units();
        // Found by the same digits in a serial number, and newer than the unit: the usual search keeps it, after the unit.
        $priced->update(['serial_number' => 'SN642642']);

        foreach ([ListStockUnits::class, ListPurchases::class] as $page) {
            foreach (self::MARKED as $text) {
                $this->assertSame([$unit->id], $this->rows($page, $text), $text);
            }
            foreach (['642', '000642', '0000642'] as $text) {
                $this->assertSame($unit->id, $this->rows($page, $text)[0], $text);
            }
            $this->assertSame([$unit->id, $priced->id], $this->rows($page, '642'));
            // The order chosen by a person holds for the rest.
            $this->assertSame([$unit->id, $priced->id], Livewire::test($page)->searchTable('642')->sortTable('code', 'desc')->instance()->getTableRecords()->modelKeys());
            // A number no unit has is a word like any other.
            $this->assertSame([], $this->rows($page, 'u999'));
            $this->assertSame([$other->id], $this->rows($page, $other->code));
        }
    }

    public function test_a_unit_hidden_by_a_tab_or_a_filter_is_answered_with_where_it_is_and_the_way_there(): void
    {
        $this->travelTo('2026-12-23 12:00:00');
        $this->admin();
        [$unit, $lost] = $this->units();
        app(StockUnits::class)->sell($unit, '900');
        app(StockUnits::class)->writeOff($lost, ['reason' => 'разбит']);
        $sale = $unit->fresh()->sale->code;

        foreach (['u642', '642'] as $text) {
            Livewire::test(ListStockUnits::class)->searchTable($text)->assertCountTableRecords(0)
                ->assertSee('Единица U-000642 — на вкладке «Проданы»')->assertSee('Samsung PM9A1 · Продана · '.$sale.' · 23.12.2026')
                ->assertTableActionVisible('showUnit')
                ->assertTableActionHasUrl('showUnit', StockUnitResource::getUrl('index', ['tab' => 'sold', 'search' => 'U-000642']));
        }
        Livewire::withQueryParams(['tab' => 'sold', 'search' => 'U-000642'])->test(ListStockUnits::class)->assertCanSeeTableRecords([$unit]);
        Livewire::withQueryParams([])->test(ListStockUnits::class)->searchTable($lost->code)
            ->assertSee('Единица '.$lost->code.' — на вкладке «Списаны»')->assertSee('Списана · 23.12.2026 · разбит');
        // The purchases have tabs of their own.
        Livewire::test(ListPurchases::class)->set('activeTab', 'in_stock')->searchTable('г642')->assertCountTableRecords(0)
            ->assertSee('Единица U-000642 — на вкладке «Нет в наличии»');
        // On the right tab, and a filter hides it.
        Livewire::test(ListStockUnits::class)->set('activeTab', 'sold')->filterTable('supplier', 'Nobody')->searchTable('u642')
            ->assertCountTableRecords(0)->assertSee('Единицу U-000642 скрывает фильтр');
        // Nothing of it where no unit has the number, or nothing was typed.
        Livewire::test(ListStockUnits::class)->searchTable('u999')->assertCountTableRecords(0)->assertDontSee('U-000999')->assertTableActionHidden('showUnit');
    }

    public function test_a_hidden_unit_is_named_above_the_others_its_digits_find(): void
    {
        $this->travelTo('2026-12-23 12:00:00');
        $this->admin();
        [$unit, $neighbour] = $this->units();
        $neighbour->update(['serial_number' => 'SN642']);
        app(StockUnits::class)->sell($unit, '900');

        foreach ([[ListStockUnits::class, 'in_stock', 'Проданы', 'sold'], [ListPurchases::class, 'in_stock', 'Нет в наличии', 'gone']] as [$page, $tab, $named, $there]) {
            Livewire::test($page)->set('activeTab', $tab)->searchTable('642')
                ->assertCanSeeTableRecords([$neighbour])->assertCanNotSeeTableRecords([$unit])
                ->assertSee('Единица U-000642 — на вкладке «'.$named.'» · Samsung PM9A1 · Продана')
                ->assertTableActionVisible('showHiddenUnit')
                ->assertTableActionHasUrl('showHiddenUnit', $page::getResource()::getUrl('index', ['tab' => $there, 'search' => 'U-000642']))
                // Nothing to say once the list shows it, or when the digits are no unit's number.
                ->set('activeTab', 'all')->assertCanSeeTableRecords([$unit, $neighbour])->assertDontSee('на вкладке «')->assertTableActionHidden('showHiddenUnit')
                ->set('activeTab', $tab)->searchTable('SN642')->assertCanSeeTableRecords([$neighbour])->assertDontSee('на вкладке «');
        }
        // An empty list speaks in its own place.
        Livewire::test(ListStockUnits::class)->searchTable('u642')->assertTableActionHidden('showHiddenUnit')->assertTableActionVisible('showUnit');
    }

    public function test_the_list_of_sales_finds_the_sale_that_took_the_unit_and_says_when_none_did(): void
    {
        $this->admin();
        [$unit, $other, $third] = $this->units();
        app(StockUnits::class)->sell($unit, '900');
        app(StockUnits::class)->sell($other, '642', null, ['document' => '642']);
        $sale = $unit->fresh()->sale_id;

        foreach (self::LETTERED as $text) {
            $this->assertSame([$sale], $this->rows(ListSales::class, $text), $text);
        }
        // «#642» is the sale with that number, and there is none (decision of 2026-12-30): the unit is said in words.
        $this->assertSame([], $this->rows(ListSales::class, '#642'));
        $this->assertSame([$sale, $other->fresh()->sale_id], $this->rows(ListSales::class, '642'));
        // Still in stock: the list has no sale to show and leads to the unit.
        Livewire::test(ListSales::class)->searchTable($third->code)->assertCountTableRecords(0)
            ->assertSee('Единица '.$third->code.' не продана')->assertSee('В наличии · Б/у')
            ->assertTableActionHasUrl('showUnit', StockUnitResource::getUrl('index', ['tab' => 'all', 'search' => $third->code]));
        Livewire::test(ListSales::class)->set('activeTab', 'unnamed')->searchTable('u642')->assertCanSeeTableRecords([$unit->fresh()->sale]);
    }

    public function test_the_search_above_every_page_puts_the_unit_first_and_says_where_it_is(): void
    {
        $this->travelTo('2026-12-23 12:00:00');
        $this->admin();
        [$unit, $lost, $older] = $this->units();
        // A row before the unit in the table that the same digits find.
        StockUnit::query()->whereKey($lost->id)->update(['serial_number' => 'SN642']);
        $unit->forceFill(['code' => 'U-000777'])->save();
        $older->forceFill(['code' => 'U-000642'])->save();
        $codes = fn (string $text): array => StockUnitResource::getGlobalSearchResults($text)->map(fn (GlobalSearchResult $result): string => (string) $result->title)->all();

        foreach (self::MARKED as $text) {
            $this->assertSame(['U-000642'], $codes($text), $text);
        }
        $this->assertSame(['U-000642', $lost->code], $codes('642'));

        $result = StockUnitResource::getGlobalSearchResults('642')->first();
        $this->assertSame(['Товар' => 'Samsung PM9A1', 'Продаётся как' => 'Б/у', 'Состояние' => 'В наличии'], $result->details);
        $this->assertSame([['openProduct', ProductResource::getUrl('edit', ['record' => $older->variant->product_id])]],
            array_map(fn ($action): array => [$action->getName(), $action->getUrl()], $result->actions));

        app(StockUnits::class)->sell($older->fresh(), '900');
        app(StockUnits::class)->writeOff($lost->fresh(), ['reason' => 'разбит']);
        $this->assertSame(['Товар' => 'Samsung PM9A1', 'Состояние' => 'Продана', 'Продажа' => $older->fresh()->sale->code.' · 23.12.2026'],
            StockUnitResource::getGlobalSearchResults('u642')->first()->details);
        $this->assertSame('23.12.2026 · разбит', StockUnitResource::getGlobalSearchResults($lost->code)->first()->details['Списание']);

        // The product was deleted: the unit is still found, and there is nothing to open.
        $older->variant->product->delete();
        $result = StockUnitResource::getGlobalSearchResults('u642')->first();
        $this->assertSame([], $result->actions);
        $this->assertSame('Samsung PM9A1', $result->details['Товар']);
    }

    public function test_a_marked_number_finds_the_product_of_the_unit_and_bare_digits_do_not(): void
    {
        $this->admin();
        [$unit] = $this->units();
        $owner = $unit->variant->product;
        $namesake = $this->variant('Monitor 642', 1)->product;
        $find = fn (string $text): array => app(ProductSearch::class)->apply(Product::query(), $text)->orderBy('id')->pluck('id')->all();

        foreach (self::LETTERED as $text) {
            $this->assertSame([$owner->id], $find($text), $text);
            $this->assertSame('Единица U-000642', app(ProductSearch::class)->reasons(Product::query()->whereKey($owner->id)->get(), $text)[$owner->id], $text);
        }
        $this->assertSame([$namesake->id], $find('642'));
        // A letter with a number no unit has stays the words it was; a mark names a product and nothing else (decision of 2026-12-30).
        $unit->forceFill(['code' => 'U-000700'])->save();
        $this->assertSame([], $find('u642'));
        $this->assertSame([], $find('#642'));
        $unit->forceFill(['code' => 'U-000642'])->save();
        $this->assertSame([], $find('#642'));

        // «U2723» is a monitor's name as well: neither answer hides the other.
        $monitor = $this->variant('Dell U2723', 1)->product;
        $unit->forceFill(['code' => 'U-002723'])->save();
        $this->assertSame([$owner->id, $monitor->id], $find('u2723'));

        // «#N» and «№N» are the product with that number alone, also when a unit has the same one (decision of 2026-12-30;
        // the decision of 2026-12-23 showed both products).
        StockUnit::query()->where('code', UnitNumber::written($monitor->id))->update(['code' => 'U-900001']);
        $unit->forceFill(['code' => UnitNumber::written($monitor->id)])->save();
        $this->assertSame([$monitor->id], $find('#'.$monitor->id));
        $this->assertSame([$monitor->id], $find('№'.$monitor->id));
        $this->assertSame([], app(ProductSearch::class)->reasons(Product::query()->whereKey($monitor->id)->get(), '#'.$monitor->id));
        // An id no unit shares is found too, where before the sign found nothing.
        StockUnit::query()->where('code', UnitNumber::written($namesake->id))->update(['code' => 'U-900002']);
        $this->assertSame([$namesake->id], $find('#'.$namesake->id));
        $unit->forceFill(['code' => 'U-002723'])->save();

        // The list and the product field of the sale and purchase forms search the same way.
        Livewire::test(ListProducts::class)->searchTable('u-2723')->assertCanSeeTableRecords([$owner])->assertSee('Единица U-002723');
        $this->assertSame([$unit->product_variant_id], array_keys(ConfigurationOptions::search('№U-2723', inStock: true)));
    }

    public function test_the_chat_understands_a_shortened_number_in_every_tool_about_items(): void
    {
        [$unit, $other] = $this->units();
        $product = $unit->variant->product;
        $sell = fn (string $ref): array => json_decode((string) (new RecordSale($this->update()))->handle(new Request(['items' => [['ref' => $ref, 'price' => 900]]])), true);

        // Bare digits are a product's id, not a unit's number, until the prefix says so.
        $this->assertNotSame(true, $sell('642')['ok'] ?? null);
        $this->assertSame(StockUnit::IN_STOCK, $unit->fresh()->status);
        $this->assertSame('U-000642', $sell('unit:642')['units'][0]['unit']);
        app(StockUnits::class)->restore($unit->fresh());
        $this->assertSame('U-000642', $sell('г-642')['units'][0]['unit']);
        $written = json_decode((string) (new WriteOffStock($this->update()))->handle(new Request(['items' => [['ref' => '№'.(int) substr($other->code, 2)]], 'reason' => 'разбит'])), true);
        $this->assertSame($other->code, $written['units'][0]['unit']);

        // The rows of the books are selected by the number, however it is shortened.
        $operator = app(DatabaseOperatorService::class);
        $select = fn (string $operator_, mixed $value): array => array_column($operator->query('stock_units',
            ['filters' => [['column' => 'code', 'operator' => $operator_, 'value' => $value]]], ['id', 'code'])['rows'], 'code');
        foreach ([...self::MARKED, '642', 642] as $value) {
            $this->assertSame(['U-000642'], $select('=', $value), (string) $value);
        }
        $this->assertSame(['U-000642'], $select('in', ['u642', '999']));
        foreach (['u642', 'U-0642', 'U-00642', 'г-0642', 'U-000642'] as $value) {
            $this->assertSame(['U-000642'], $select('contains', $value), $value);
        }
        $this->assertSame(['U-000642'], $select('starts_with', 'U-0006'));
        $this->assertSame(['U-000642'], $select('contains', 'U-0006'));
        $operator->execute($operator->prepare([['action' => 'update', 'table' => 'stock_units',
            'selection' => ['filters' => [['column' => 'code', 'operator' => '=', 'value' => 'u642']]], 'values' => ['note' => 'коробка открыта']]]));
        $this->assertSame('коробка открыта', $unit->fresh()->note);

        // The catalog is asked about a unit too; a card with such a code is not hidden by it.
        $cards = fn (string $query): array => json_decode((string) (new SearchCatalog)->handle(new Request(['query' => $query])), true)['products'];
        $search = fn (string $query): array => array_column($cards($query), 'id');
        $this->assertSame('U-000642', $cards('u642')[0]['matched_unit']);
        $this->assertSame([$product->id], $search('u642'));
        $this->assertSame([$product->id], $search('№642'));
        $coded = $this->variant('Cable', 1);
        $coded->update(['sku' => 'U642']);
        $this->assertSame([$coded->product_id, $product->id], $search('U642'));
        $this->assertSame([false, true], array_map(fn (array $card): bool => isset($card['matched_unit']), $cards('U642')));
        $this->assertSame([$product->id], $search('#642'));

        $this->assertStringContainsString('unit:642', (string) (new ServerAssistantAgent($this->update()))->instructions());
    }

    public function test_the_number_of_a_sold_out_products_unit_finds_the_product_and_not_among_what_the_site_shows(): void
    {
        [$unit] = $this->units();
        $variant = $unit->variant;
        $cards = fn (string $query, bool $site): array => json_decode((string) (new SearchCatalog)->handle(new Request(['query' => $query, 'active_only' => $site])), true)['products'];
        $this->assertSame(['U-000642'], array_column($cards('#642', true), 'matched_unit'));

        // The last units are sold and the product leaves the site (decision of 2026-12-23): its unit is still known by its number.
        $variant->stockUnits()->get()->each(fn (StockUnit $one) => app(StockUnits::class)->sell($one, '900'));
        foreach (['u642', '№642', '#642'] as $text) {
            $this->assertSame([], $cards($text, true), $text);
            $this->assertSame([[$variant->product_id, 'U-000642', Product::SOLD_OUT]],
                array_map(fn (array $card): array => [$card['id'], $card['matched_unit'], $card['not_shown_reason']], $cards($text, false)), $text);
        }

        // A purchase told by the number of a sold unit brings the product back, and the answer says so.
        $came = json_decode((string) (new ReceiveStock($this->update()))->handle(new Request(['ref' => 'unit:642', 'quantity' => 1])), true);
        $this->assertTrue($came['product']['back_on_site']);
        $this->assertSame([$variant->product_id], array_column($cards('#642', true), 'id'));
    }

    public function test_in_the_chat_a_number_after_a_hash_is_a_products_id_as_well_and_never_taken_for_the_unit_in_silence(): void
    {
        [$unit] = $this->units();
        $named = $this->variant('Beta disk', 1);
        $named->update(['condition' => 'new']);
        $id = $named->product_id;
        StockUnit::query()->whereKeyNot($unit->id)->where('code', UnitNumber::written($id))->update(['code' => 'U-009999']);
        $unit->forceFill(['code' => UnitNumber::written($id)])->save();
        $ask = fn (string $tool, array $input): array => json_decode((string) (new $tool($this->update()))->handle(new Request($input)), true);
        $refs = fn (array $answer): array => array_column($answer['problems'][0]['candidates'], 'ref');
        $both = ['unit:'.$unit->code, 'variant:'.$named->id];

        foreach ([[RecordSale::class, ['items' => [['ref' => '#'.$id, 'price' => 900]]]], [WriteOffStock::class, ['items' => [['ref' => '#'.$id]]]],
            // The condition fits one of the two products, and is still no answer to which was meant.
            [ReceiveStock::class, ['ref' => '#'.$id, 'quantity' => 1, 'condition' => 'new']]] as [$tool, $input]) {
            $answer = $ask($tool, $input);
            $this->assertSame('ambiguous', $answer['problems'][0]['reason'], $tool);
            $this->assertSame($both, $refs($answer), $tool);
        }
        $this->assertSame([3, 1], [StockUnit::query()->where('product_variant_id', $unit->product_variant_id)->inStock()->count(), (int) $named->fresh()->quantity]);

        $cards = json_decode((string) (new SearchCatalog)->handle(new Request(['query' => '#'.$id])), true)['products'];
        $this->assertSame([$id => [$id, null], $unit->variant->product_id => [null, $unit->code]],
            array_map(fn (array $card): array => [$card['matched_product_id'] ?? null, $card['matched_unit'] ?? null], array_column($cards, null, 'id')));

        // The marks no product has name the unit at once, and a hash with one owner needs no question.
        $this->assertSame($unit->code, $ask(RecordSale::class, ['items' => [['ref' => '№'.$id, 'price' => 900]]])['units'][0]['unit']);
        $unit->fresh()->forceFill(['code' => 'U-000642'])->save();
        $this->assertSame('Beta disk', $ask(RecordSale::class, ['items' => [['ref' => '#'.$id, 'price' => 900]]])['units'][0]['product']);
        app(StockUnits::class)->restore($unit->fresh());
        $this->assertSame('U-000642', $ask(RecordSale::class, ['items' => [['ref' => '#642', 'price' => 900]]])['units'][0]['unit']);
    }

    /** @return list<int> the rows of a page of the stock for what is typed, in their order, on the tab of all */
    private function rows(string $page, string $text): array
    {
        return Livewire::test($page)->set('activeTab', 'all')->searchTable($text)->instance()->getTableRecords()->modelKeys();
    }

    /** @return list<StockUnit> three items of one configuration, the first with the number U-000642 */
    private function units(): array
    {
        $units = $this->variant('Samsung PM9A1', 3)->stockUnits()->orderBy('id')->get()->all();
        $units[0]->forceFill(['code' => 'U-000642'])->save();

        return $units;
    }

    private function variant(string $title, int $quantity): ProductVariant
    {
        $product = Product::query()->create(['title' => $title, 'category_id' => Category::query()->where('slug', 'ssd')->value('id'),
            'product_type' => 'component', 'status' => 'published', 'is_active' => true, 'published_at' => now()]);

        return $product->variants()->create(['condition' => 'used', 'price' => 1000, 'currency' => 'CZK', 'quantity' => $quantity,
            'stock_status' => 'in_stock', 'is_default' => true, 'is_active' => true]);
    }

    private function update(): TelegramUpdate
    {
        static $number = 990000;

        return TelegramUpdate::query()->create(['update_id' => ++$number, 'telegram_user_id' => '7', 'chat_id' => '7',
            'text' => 'продай штуку U-000642', 'payload' => [], 'status' => 'processing']);
    }

    private function admin(): void
    {
        config(['services.admin.name' => 'ningredy']);
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
        app()->setLocale('ru');
    }
}
