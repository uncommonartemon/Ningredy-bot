<?php

namespace Tests\Feature;

use App\Ai\Agents\ServerAssistantAgent;
use App\Ai\Tools\ManageBooks;
use App\Filament\Pages\Accounting;
use App\Filament\Resources\Purchases\Pages\ListPurchases;
use App\Filament\Resources\StockUnits\Pages\ListStockUnits;
use App\Filament\Widgets\Accounting\BooksChart;
use App\Filament\Widgets\Accounting\BooksStats;
use App\Filament\Widgets\Accounting\PaymentChart;
use App\Filament\Widgets\Accounting\RecentSales;
use App\Filament\Widgets\Accounting\SalesChart;
use App\Filament\Widgets\Accounting\TopProductsChart;
use App\Filament\Widgets\CatalogStats;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockUnit;
use App\Models\Supplier;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Catalog\BooksFile;
use App\Services\Catalog\Sales;
use App\Services\Catalog\StockBooks;
use App\Services\Catalog\StockUnits;
use App\Services\Catalog\YearThreshold;
use Filament\Facades\Filament;
use Filament\Pages\Dashboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Ai\Tools\Request;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Operator, 2026-11-11: an accountant's page with widgets. The numbers come from the units:
 * what is on the shelf and what it cost, what the last month bought, sold and earned.
 */
class StockBooksTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_books_count_the_shelf_the_month_and_the_profit_from_the_units(): void
    {
        $this->travelTo('2026-11-11 12:00:00');
        $drives = $this->variant(quantity: 3, price: 2000);
        [$priced, $unpriced, $sold] = $drives->stockUnits()->orderBy('id')->get()->all();
        $priced->update(['purchase_price' => 1200, 'purchased_at' => '2026-11-01']);
        $sold->update(['purchase_price' => 1000, 'purchased_at' => '2026-08-20']);
        app(StockUnits::class)->sell($sold, '1900', '2026-11-05 10:00:00');
        // Sold without a purchase price: money came in, but nobody knows what was earned.
        $loose = $this->variant(quantity: 1, price: 500)->stockUnits()->sole();
        app(StockUnits::class)->sell($loose, '450', '2026-11-06 10:00:00');
        // Another currency is another set of books.
        $this->variant(quantity: 1, price: 90, currency: 'EUR');

        $books = app(StockBooks::class)->summary();

        $this->assertSame('CZK', $books['currency']);
        $this->assertSame(1, $books['other_currencies']);
        $this->assertSame([2, 1], [$books['in_stock'], $books['unpriced']]);
        $this->assertSame(1200.0, $books['invested']);
        $this->assertSame(4000.0, $books['shelf_value']);
        $this->assertSame(800.0, $books['expected_profit']);
        $this->assertSame([1200.0, 1], [$books['bought'], $books['bought_count']]);
        $this->assertSame([2350.0, 2], [$books['sold'], $books['sold_count']]);
        $this->assertSame([900.0, 1], [$books['profit'], $books['sold_unpriced']]);

        $months = app(StockBooks::class)->monthly();
        $this->assertCount(12, $months['labels']);
        $this->assertSame('11.2026', end($months['labels']));
        $this->assertSame(1200.0, end($months['bought']));
        $this->assertSame(1000.0, $months['bought'][array_search('08.2026', $months['labels'], true)]);
        $this->assertSame(2350.0, end($months['sold']));
        $this->assertSame(900.0, end($months['profit']));
        $this->assertSame(0.0, $months['sold'][0]);
    }

    public function test_the_accounting_page_shows_the_books_and_the_units_table_corrects_them(): void
    {
        $this->admin();
        $variant = $this->variant(quantity: 2, price: 2000);
        [$first, $second] = $variant->stockUnits()->orderBy('id')->get()->all();

        Livewire::test(Accounting::class)->assertOk();
        Livewire::test(BooksStats::class)->assertOk()->assertSee('В наличии, шт.')->assertSee('Без цены закупки: 2');
        Livewire::test(BooksChart::class)->assertOk();
        // The books stay on their own page: the main dashboard keeps its own widgets.
        $this->assertSame([BooksStats::class, SalesChart::class, PaymentChart::class, TopProductsChart::class, BooksChart::class, RecentSales::class],
            (new Accounting)->getWidgets());
        Livewire::test(RecentSales::class)->assertOk();
        $this->assertContains(CatalogStats::class, (new Dashboard)->getWidgets());
        $this->assertNotContains(BooksStats::class, (new Dashboard)->getWidgets());

        $table = Livewire::test(ListStockUnits::class)->assertSet('activeTab', 'in_stock')->assertCanSeeTableRecords([$first, $second]);
        Supplier::named('Petr');
        $table->callTableAction('edit', $first, ['purchase_price' => 1200, 'purchased_at' => '2026-11-01', 'supplier' => 'Petr'])
            ->assertHasNoTableActionErrors();
        $this->assertSame(['1200.00', 'Petr'], [$first->fresh()->purchase_price, $first->fresh()->supplier]);

        $table->callTableAction('sell', $first, ['sold_price' => 1900, 'sold_at' => now()->toDateTimeString()])->assertHasNoTableActionErrors();
        $this->assertSame([StockUnit::SOLD, '1900.00', 1], [$first->fresh()->status, $first->fresh()->sold_price, $variant->fresh()->quantity]);
        $table->callTableAction('writeOff', $second, ['reason' => 'Потеряна']);
        $this->assertSame([StockUnit::WRITTEN_OFF, 0], [$second->fresh()->status, $variant->fresh()->quantity]);
        // A sold unit is brought back from the tab it went to.
        $table->set('activeTab', 'sold')->callTableAction('restore', $first);
        $table->set('activeTab', 'in_stock');
        $this->assertSame([StockUnit::IN_STOCK, 1], [$first->fresh()->status, $variant->fresh()->quantity]);
        // A written-off unit left the stock's tab and is under its own.
        $table->assertCanSeeTableRecords([$first])->assertCanNotSeeTableRecords([$second]);
        $table->set('activeTab', 'written_off')->assertCanSeeTableRecords([$second])->assertCanNotSeeTableRecords([$first]);
        $table->set('activeTab', 'all')->filterTable('unpriced')->assertCanSeeTableRecords([$second])->assertCanNotSeeTableRecords([$first]);

        $download = Livewire::test(ListStockUnits::class)->callAction('download');
        $download->assertFileDownloaded('stock-units-'.now()->format('Y-m-d').'.csv');
    }

    /** Decision of 2026-12-30: one day a unit came on for every figure - its purchase, or its entry when nobody wrote one. */
    public function test_a_purchase_is_counted_on_the_day_the_unit_came_in_every_place_that_counts_it(): void
    {
        $this->admin();
        $this->travelTo('2026-10-20 10:00:00');
        $entered = $this->variant(quantity: 2, price: 2000)->stockUnits()->orderBy('id')->get();
        $entered[0]->update(['purchase_price' => 1000]);
        // Entered in October, bought in September: the day written wins over the day of entry.
        $entered[1]->update(['purchase_price' => 700, 'purchased_at' => '2026-09-15']);
        $this->travelTo('2026-11-11 12:00:00');
        [$dated, $undated, $unpriced] = $this->variant(quantity: 3, price: 2000)->stockUnits()->orderBy('id')->get()->all();
        $dated->update(['purchase_price' => 1200, 'purchased_at' => '2026-11-01']);
        $undated->update(['purchase_price' => 300]);

        $books = app(StockBooks::class);
        $november = $books->summary(now()->startOfMonth(), now());
        $this->assertSame(1500.0, $november['bought']);
        $this->assertSame([2, 1], [$november['bought_count'], $november['bought_by_entry']]);
        $october = $books->summary(Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'));
        $this->assertSame([1000.0, 1, 1], [$october['bought'], $october['bought_count'], $october['bought_by_entry']]);
        $months = $books->monthly();
        $this->assertSame([700.0, 1000.0, 1500.0, 2], [...array_slice($months['bought'], -3), $months['bought_by_entry']]);

        // The purchases list and the file name the same units for the same days.
        $list = Livewire::test(ListPurchases::class)->filterTable('period', ['from' => '2026-11-01', 'until' => '2026-11-30'])
            ->assertCanSeeTableRecords([$dated, $undated, $unpriced])->assertCanNotSeeTableRecords($entered);
        $file = fopen('php://memory', 'w+b');
        (new BooksFile(BooksFile::STOCK_UNITS, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30')))->write($file);
        rewind($file);
        $rows = array_slice(explode("\n", trim((string) stream_get_contents($file))), 1);
        $this->assertSame([$dated->code, $undated->code, $unpriced->code], array_map(fn (string $row): string => strstr($row, ';', true), $rows));
        // Grouped by the day, a unit without a purchase date stands under the day it was entered.
        $list->set('tableGrouping', 'purchased_at:asc')->assertOk()->assertCanSeeTableRecords([$dated, $unpriced, $undated], inOrder: true)
            ->assertSeeHtml('data-group="2026-11-11"');

        // The page says what the figure stands on, and says nothing when every unit has its day.
        Livewire::test(BooksStats::class, ['pageFilters' => ['period' => 'month']])->assertSee('1 500 CZK')
            ->assertSee('Единиц: 2 · по дню записи, без даты закупки: 1');
        Livewire::test(BooksStats::class, ['pageFilters' => ['period' => 'custom', 'from' => '2026-09-01', 'until' => '2026-09-30']])
            ->assertSee('700 CZK')->assertDontSee('по дню записи');
        Livewire::test(BooksChart::class)->assertSee('таких единиц 2');
        // Nothing stored has changed.
        $this->assertNull($undated->fresh()->purchased_at);
    }

    /** The heading, the sum and the choice of a whole group stand on the same day as the column (decision of 2026-12-30). */
    public function test_a_days_group_of_purchases_is_named_summed_and_chosen_by_the_day_the_units_came(): void
    {
        $this->admin();
        $units = [];
        foreach ([['2026-11-10 09:00:00', null, 100], ['2026-11-10 18:00:00', null, 20], ['2026-11-11 09:00:00', null, 5000], ['2026-11-12 09:00:00', '2026-11-10', 3]] as [$entered, $bought, $price]) {
            $this->travelTo($entered);
            $units[] = $unit = $this->variant(quantity: 1, price: 9000)->stockUnits()->sole();
            $unit->update(['purchase_price' => $price, 'purchased_at' => $bought]);
        }
        [$morning, $evening, $next, $dated] = $units;

        $list = Livewire::test(ListPurchases::class)->set('tableGrouping', 'purchased_at:asc');
        $text = preg_replace('/\s+/u', ' ', strip_tags($list->html()));
        $day = fn (string $date): string => Carbon::parse($date)->translatedFormat($list->instance()->getTable()->getDefaultDateDisplayFormat());
        // Each day is named once, above its units, and its sum is of all its units, dated or not.
        preg_match_all('/Дата закупки: (\S+ \d+, \d{4})/u', $text, $headings);
        $this->assertSame([$day('2026-11-10'), $day('2026-11-11')], $headings[1]);
        $first = explode('Дата закупки: ', $text)[1];
        $this->assertStringContainsString(' 123,00 ', $first);

        // The tick of a group takes the whole day, and a sum the list may be given is counted by the same day.
        $chosen = fn (string $date): array => collect($list->instance()->getGroupedSelectableTableRecordKeys($date))->map(fn (string $key): int => (int) $key)->sort()->values()->all();
        $this->assertSame([[$morning->id, $evening->id, $dated->id], [$next->id]], [$chosen('2026-11-10'), $chosen('2026-11-11')]);
        $byDay = $list->instance()->getTableGrouping()->groupQuery(StockUnit::query()->toBase(), new StockUnit)->selectRaw('sum(purchase_price) as total')->pluck('total');
        $this->assertEqualsCanonicalizing([123, 5000], $byDay->all());
    }

    /** Read as a day of this month, February on the 30th is March: the chart named one month twice and left one out. */
    public function test_the_monthly_chart_names_every_month_once_on_the_last_days_of_a_month_too(): void
    {
        $this->travelTo('2026-12-31 12:00:00');

        $this->assertSame(['01.2026', '02.2026', '03.2026', '04.2026', '05.2026', '06.2026', '07.2026', '08.2026', '09.2026', '10.2026', '11.2026', '12.2026'],
            app(StockBooks::class)->monthly()['labels']);
    }

    /** Decision of 2026-12-30: the turnover of the calendar year, and the owner's own number beside it. */
    public function test_the_turnover_is_the_sales_of_the_calendar_year_and_says_what_is_left_to_the_owners_threshold(): void
    {
        $this->admin();
        $this->travelTo('2026-11-11 12:00:00');
        [$old, $first, $last, $cancelled, $more] = $this->variant(quantity: 5, price: 1000)->stockUnits()->orderBy('id')->get()->all();
        $stock = app(StockUnits::class);
        $stock->sell($old, '5000', '2025-12-31 23:59:59');
        $stock->sell($first, '400', '2026-01-01 00:00:00');
        $stock->sell($last, '490', '2026-11-11 11:00:00');
        app(Sales::class)->cancel($stock->sell($cancelled, '3000', '2026-06-01 10:00:00'));
        $year = fn (): array => app(StockBooks::class)->summary(now()->subDay(), now())['year'];

        // How the figure stands on the page: the colour of its line and whether the warning sign is before it.
        $mark = function (): array {
            $page = new \DOMDocument;
            @$page->loadHTML('<?xml encoding="UTF-8">'.Livewire::test(BooksStats::class)->html());
            $line = (new \DOMXPath($page))->query('//div[contains(@class, "fi-wi-stats-overview-stat-content")][contains(., "Оборот за")]/div[contains(@class, "fi-wi-stats-overview-stat-description")]')->item(0);
            preg_match('/fi-color-(\w+)/', $line->getAttribute('class'), $colour);

            return [$colour[1] ?? 'gray', $line->getElementsByTagName('svg')->length === 1];
        };

        // Whatever period the page is read for; no threshold until the owner sets one.
        $this->assertSame(['year' => 2026, 'turnover' => 890.0, 'threshold' => null, 'left' => null, 'state' => null], $year());
        Livewire::test(BooksStats::class)->assertSee('Оборот за 2026 год')->assertSee('890 CZK')->assertSee('Все продажи с 1 января');
        $this->assertSame(['gray', false], $mark());

        Livewire::test(Accounting::class)->callAction('yearThreshold', ['threshold' => -5])->assertHasActionErrors(['threshold']);
        Livewire::test(Accounting::class)->callAction('yearThreshold', ['threshold' => 1000])->assertHasNoActionErrors();
        $this->assertSame([1000.0, 110.0, 'below'], [$year()['threshold'], $year()['left'], $year()['state']]);
        Livewire::test(BooksStats::class)->assertSee("До порога 1\u{A0}000\u{A0}CZK осталось 110\u{A0}CZK");
        $this->assertSame(['gray', false], $mark());

        // Nine tenths mark it, the threshold itself is not passed yet, a crown more is.
        $sale = $stock->sell($more, '10', '2026-11-11 11:30:00');
        $this->assertSame([900.0, 'near'], [$year()['turnover'], $year()['state']]);
        $this->assertSame(['warning', true], $mark());
        $more->fresh()->update(['sold_price' => 110]);
        $this->assertSame([0.0, 'near'], [$year()['left'], $year()['state']]);
        $more->fresh()->update(['sold_price' => 210]);
        $this->assertSame([-100.0, 'passed'], [$year()['left'], $year()['state']]);
        Livewire::test(BooksStats::class)->assertSee("Порог 1\u{A0}000\u{A0}CZK пройден, сверх него 100\u{A0}CZK");
        $this->assertSame(['danger', true], $mark());

        // Another year begins from nothing.
        $this->travelTo('2027-01-01 00:00:05');
        $this->assertSame([2027, 0.0, 'below'], [$year()['year'], $year()['turnover'], $year()['state']]);
        Livewire::test(Accounting::class)->callAction('yearThreshold', ['threshold' => null])->assertHasNoActionErrors();
        $this->assertNull(YearThreshold::value());
    }

    public function test_the_chat_tells_the_same_books_and_sets_the_same_threshold(): void
    {
        config(['services.telegram.allowed_user_ids' => ['7']]);
        $this->travelTo('2026-11-11 12:00:00');
        [$sold, $undated] = $this->variant(quantity: 2, price: 1000)->stockUnits()->orderBy('id')->get()->all();
        $sold->update(['purchase_price' => 300, 'purchased_at' => '2026-10-02']);
        $undated->update(['purchase_price' => 400]);
        app(StockUnits::class)->sell($sold, '950', '2026-11-05 10:00:00');
        $number = 0;
        $tool = function (array $asked, string $user = '7') use (&$number): array {
            $update = TelegramUpdate::query()->create(['update_id' => 940000 + ++$number, 'telegram_user_id' => $user, 'chat_id' => $user,
                'text' => 'книги', 'payload' => [], 'status' => 'processing']);

            return json_decode((string) (new ManageBooks($update))->handle(new Request($asked)), true, flags: JSON_THROW_ON_ERROR);
        };

        $shown = $tool(['action' => 'show', 'from' => '2026-11-01', 'until' => '2026-11-30']);
        $this->assertSame([true, 'CZK', '2026-11-01', '2026-11-30'], [$shown['ok'], $shown['currency'], $shown['from'], $shown['until']]);
        $this->assertEquals([400, 1, 1, 950, 650], [$shown['in_period']['bought'], $shown['in_period']['bought_units'], $shown['in_period']['bought_dated_by_entry'],
            $shown['in_period']['sold'], $shown['in_period']['profit']]);
        $this->assertEquals(['year' => 2026, 'turnover' => 950, 'threshold' => null, 'left' => null, 'state' => null], $shown['year']);

        $set = $tool(['action' => 'set_year_threshold', 'year_threshold' => 1000]);
        $this->assertEquals([true, null, 50, 'near'], [$set['ok'], $set['threshold_before'], $set['year']['left'], $set['year']['state']]);
        $this->assertSame(1000.0, YearThreshold::value());
        // What is no sum changes nothing, nor does a stranger; nought removes it.
        $this->assertSame('no_threshold', $tool(['action' => 'set_year_threshold'])['problems'][0]['reason']);
        $this->assertFalse($tool(['action' => 'set_year_threshold', 'year_threshold' => -1])['ok']);
        $this->assertFalse($tool(['action' => 'set_year_threshold', 'year_threshold' => 5], '999')['ok']);
        $this->assertSame('wrong_day', $tool(['action' => 'show', 'from' => 'november'])['problems'][0]['reason']);
        $this->assertSame(1000.0, YearThreshold::value());
        $this->assertNull($tool(['action' => 'set_year_threshold', 'year_threshold' => 0])['year']['threshold']);

        $agent = new ServerAssistantAgent(new TelegramUpdate);
        $this->assertContains(ManageBooks::class, collect($agent->tools())->map(fn (object $tool): string => $tool::class)->all());
        $this->assertStringContainsString('books.year_threshold', (string) $agent->instructions());
    }

    private function variant(int $quantity, int $price, string $currency = 'CZK'): ProductVariant
    {
        $product = Product::query()->create(['title' => 'Samsung PM9A1 512 GB', 'category_id' => Category::query()->where('slug', 'laptops')->value('id'),
            'product_type' => 'component', 'status' => 'published', 'is_active' => true, 'published_at' => now()]);

        return $product->variants()->create(['condition' => 'used', 'price' => $price, 'currency' => $currency, 'quantity' => $quantity,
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
