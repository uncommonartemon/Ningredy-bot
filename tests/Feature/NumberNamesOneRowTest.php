<?php

namespace Tests\Feature;

use App\Filament\Pages\StorefrontShowcasePage;
use App\Filament\Resources\AiOperations\Pages\ListAiOperations;
use App\Filament\Resources\AiRuns\Pages\ListAiRuns;
use App\Filament\Resources\AttributeDefinitions\Pages\ListAttributeDefinitions;
use App\Filament\Resources\BuyoutRequests\Pages\ListBuyoutRequests;
use App\Filament\Resources\Carts\Pages\ListCarts;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\NumberedList;
use App\Filament\Resources\ProductDrafts\Pages\ListProductDrafts;
use App\Filament\Resources\ProductDrafts\ProductDraftResource;
use App\Filament\Resources\ProductGalleryRecipeVersions\Pages\ListProductGalleryRecipeVersions;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\ProductSourceAttempts\Pages\ListProductSourceAttempts;
use App\Filament\Resources\Purchases\Pages\ListPurchases;
use App\Filament\Resources\Sales\Pages\ListSales;
use App\Filament\Resources\StockUnits\Pages\ListStockUnits;
use App\Filament\Resources\StockUnits\StockUnitResource;
use App\Filament\Resources\Suppliers\Pages\ManageSuppliers;
use App\Filament\Resources\TelegramUpdates\Pages\ListTelegramUpdates;
use App\Filament\Support\ConfigurationOptions;
use App\Filament\Support\FindsRowByNumber;
use App\Filament\Support\ProductFilter;
use App\Filament\Support\SearchHint;
use App\Filament\Widgets\Accounting\RecentSales;
use App\Filament\Widgets\RecentSearchesWidget;
use App\Models\AiOperation;
use App\Models\AiRun;
use App\Models\AttributeDefinition;
use App\Models\AttributeValue;
use App\Models\BuyoutRequest;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductDraft;
use App\Models\ProductGalleryRecipeVersion;
use App\Models\ProductSourceAttempt;
use App\Models\Sale;
use App\Models\StockUnit;
use App\Models\Supplier;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Catalog\RowNumber;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Decision of 2026-12-30: a number typed into a search field of the admin names one row of the list it is typed into.
 * «#12» and «№12» are that row and nothing else, a letter names a unit, and bare digits are words with that row first.
 */
class NumberNamesOneRowTest extends TestCase
{
    use RefreshDatabase;

    /** What is typed, in the order of the columns of the tables below. */
    private const array TYPED = ['12', '#12', '№12', 'u12', 'U-000012', '#999'];

    public function test_every_list_answers_a_number_with_its_own_row(): void
    {
        $this->shop();

        // By the names of the rows: `own` has the number 12, `words` has the digits in its text, `unit` is about the unit U-000012.
        foreach ([
            ListProducts::class => [['own', 'words'], ['own'], ['own'], ['unit'], ['unit'], []],
            ListProductDrafts::class => [['own', 'words'], ['own'], ['own'], [], [], []],
            ListStockUnits::class => [['unit', 'words'], ['unit'], ['unit'], ['unit'], ['unit'], []],
            ListPurchases::class => [['unit', 'words'], ['unit'], ['unit'], ['unit'], ['unit'], []],
            ListSales::class => [['own', 'unit', 'words'], ['own'], ['own'], ['unit'], ['unit'], []],
            ListBuyoutRequests::class => [['own', 'words'], ['own'], ['own'], [], [], []],
            // The rows of these have no number to show, so the mark finds nothing, the row with this id included.
            ListCustomers::class => [['words'], [], [], [], [], []],
            ListCarts::class => [['words'], [], [], [], [], []],
            ManageSuppliers::class => [['words'], [], [], [], [], []],
            ListAttributeDefinitions::class => [['words'], [], [], [], [], []],
            // A journal shows its rows' numbers.
            ListAiOperations::class => [['own', 'words'], ['own'], ['own'], [], [], []],
            // The drafts on the first page of the admin are found as in their own list.
            RecentSearchesWidget::class => [['own', 'words'], ['own'], ['own'], [], [], []],
        ] as $page => $answers) {
            foreach (self::TYPED as $at => $typed) {
                $this->assertSame($answers[$at], $this->rows($page, $typed), class_basename($page).' «'.$typed.'»');
            }
        }
    }

    public function test_the_search_above_every_page_gives_one_row_of_each_kind(): void
    {
        $this->shop();
        $one = ['товары' => ['Alpha'], 'черновики AI' => ['Draft alpha'], 'единицы склада' => ['U-000012'], 'продажи' => ['S-000012'], 'заявки на выкуп' => ['V-000012']];

        $this->assertSame($one, $this->above('#12'));
        $this->assertSame($one, $this->above('№12'));
        $this->assertSame([], $this->above('#999'));
        // Bare digits are words too, and the row with the number is the first of its kind.
        $bare = $this->above('12');
        foreach ($one as $kind => [$title]) {
            $this->assertSame($title, $bare[$kind][0], $kind);
        }
        $this->assertSame(['Alpha', 'Cable 12'], $bare['товары']);
        $this->assertSame(['Maximum +12 V output'], $bare['характеристики']);
        foreach (['u12', 'U-000012'] as $typed) {
            $this->assertSame(['товары' => ['Owner'], 'единицы склада' => ['U-000012']], $this->above($typed), $typed);
        }
        // Several rows of one title are told apart by the number.
        $this->assertSame('№12', ProductResource::getGlobalSearchResults('#12')->first()->details['Номер']);
        $this->assertSame('№12', ProductDraftResource::getGlobalSearchResults('#12')->first()->details['Номер']);
    }

    public function test_every_picker_of_a_product_reads_a_number_the_same_way(): void
    {
        $this->shop();
        $names = fn (array $ids): array => Product::query()->whereKey($ids)->get()->sortBy(fn (Product $product): int => (int) array_search($product->id, $ids, true))->pluck('title')->values()->all();
        $variants = fn (string $typed, bool $inStock): array => $names(array_map(fn (int $id): int => (int) Product::query()->whereRelation('variants', 'id', $id)->value('id'),
            array_keys(ConfigurationOptions::search($typed, $inStock))));
        $filter = ProductFilter::make()->getSchemaComponents()[0];
        $showcase = Livewire::test(StorefrontShowcasePage::class)->instance();
        $pickers = [
            'purchase' => fn (string $typed): array => $variants($typed, false),
            'sale' => fn (string $typed): array => $variants($typed, true),
            'filter' => fn (string $typed): array => $names(array_keys($filter->getSearchResults($typed))),
            'showcase' => fn (string $typed): array => (fn (): array => $this->found($typed)->pluck('title')->all())->call($showcase),
        ];

        foreach ($pickers as $picker => $find) {
            foreach ([['Alpha', 'Cable 12'], ['Alpha'], ['Alpha'], ['Owner'], ['Owner'], []] as $at => $found) {
                $this->assertSame($found, $find(self::TYPED[$at]), $picker.' «'.self::TYPED[$at].'»');
            }
        }
    }

    public function test_a_list_says_that_there_is_no_such_row_and_where_the_unit_with_the_number_is(): void
    {
        $this->shop();
        Product::query()->whereKey(12)->delete();

        Livewire::test(ListProducts::class)->searchTable('№12')->assertCountTableRecords(0)
            ->assertSee('Товара №12 нет')->assertSee('Штука U-000012 — у товара №19')
            ->assertTableActionHasUrl('showUnit', StockUnitResource::getUrl('index', ['tab' => 'all', 'search' => 'U-000012']));
        Livewire::test(ListProducts::class)->searchTable('#999')->assertCountTableRecords(0)
            ->assertSee('Товара №999 нет')->assertDontSee('U-000999')->assertTableActionHidden('showUnit');

        // Among the sales the unit is named with the sale it went in.
        Sale::query()->whereKey(12)->delete();
        Livewire::test(ListSales::class)->searchTable('#12')->assertCountTableRecords(0)
            ->assertSee('Продажи №12 нет')->assertSee('Штука U-000012 — в продаже S-000005')->assertTableActionVisible('showUnit');

        foreach ([ListProductDrafts::class => 'Черновика №999 нет', ListStockUnits::class => 'Единицы №999 нет', ListPurchases::class => 'Единицы №999 нет',
            ListBuyoutRequests::class => 'Заявки №999 нет', ListAiOperations::class => 'Записи №999 нет', RecentSearchesWidget::class => 'Черновика №999 нет',
            ListCustomers::class => 'В этом списке у строк нет номеров', ListCarts::class => 'В этом списке у строк нет номеров'] as $page => $line) {
            Livewire::test($page)->searchTable('#999')->assertCountTableRecords(0)->assertSee($line);
        }
        // Without a number the list keeps its own words.
        Livewire::test(ListCarts::class)->searchTable('nobody')->assertSee('Таких корзин нет')->assertTableActionVisible('toProducts');
    }

    public function test_bare_digits_offer_the_row_alone_and_the_offer_puts_the_mark_into_the_field(): void
    {
        $this->shop();

        foreach ([ListProducts::class => 'Товар №12 — показать только его', ListProductDrafts::class => 'Черновик №12 — показать только его',
            RecentSearchesWidget::class => 'Черновик №12 — показать только его',
            ListPurchases::class => 'Единица №12 — показать только её', ListSales::class => 'Продажа №12 — показать только её'] as $page => $line) {
            Livewire::test($page)->searchTable('12')->assertSee($line)->callTableAction('showOnlyRow')
                ->assertSet('tableSearch', '#12')->assertCountTableRecords(1)->assertTableActionHidden('showOnlyRow');
        }
        // Digits that are no row's number offer nothing.
        Livewire::test(ListProducts::class)->searchTable('999')->assertTableActionHidden('showOnlyRow')->assertDontSee('№999');
    }

    public function test_a_row_hidden_by_a_tab_or_a_filter_is_answered_with_where_it_is_and_the_way_there(): void
    {
        $this->shop();
        Product::query()->findOrFail(12)->takeOffSale();

        Livewire::test(ListProducts::class)->set('activeTab', 'visible')->searchTable('#12')->assertCountTableRecords(0)
            ->assertSee('Товар №12 — на вкладке «Все»')->callTableAction('showRow')
            ->assertSet('activeTab', 'all')->assertCanSeeTableRecords([Product::query()->findOrFail(12)]);
        // Above the others the same digits find.
        Livewire::test(ListProducts::class)->set('activeTab', 'visible')->searchTable('12')
            ->assertCanSeeTableRecords([Product::query()->firstWhere('title', 'Cable 12')])->assertSee('Товар №12 — на вкладке «Все»')
            ->assertTableActionHidden('showOnlyRow')->callTableAction('showHiddenRow')->assertSet('tableSearch', '#12')->assertCountTableRecords(1);
        Livewire::test(ListProducts::class)->filterTable('price', ['from' => 5000])->searchTable('#12')->assertCountTableRecords(0)
            ->assertSee('Товар №12 есть, но не проходит через фильтр')->callTableAction('showRow')->assertCountTableRecords(1);
        // The list of requests opens on the new ones.
        BuyoutRequest::query()->whereKey(12)->update(['status' => BuyoutRequest::BOUGHT]);
        Livewire::test(ListBuyoutRequests::class)->searchTable('№12')->assertCountTableRecords(0)->assertSee('Заявка №12 — на вкладке «Все»');
    }

    public function test_each_field_says_what_it_takes_and_every_list_reads_numbers(): void
    {
        $this->shop();
        foreach ([ListProducts::class => '№ товара, название, код, U-642', ListProductDrafts::class => '№ черновика, название, модель',
            ListStockUnits::class => '№ штуки, товар, серийный номер', ListPurchases::class => '№ штуки, товар, серийный номер',
            ListSales::class => '№ продажи, U-642, товар, покупатель', ListBuyoutRequests::class => '№ заявки, модель, имя, телефон, почта, город',
            ListCustomers::class => 'Имя, почта, компания', ListCarts::class => 'Для кого или адрес корзины', ListAiOperations::class => '№, действие',
            RecentSearchesWidget::class => '№, запрос'] as $page => $hint) {
            $this->assertSame($hint, Livewire::test($page)->instance()->getTable()->getSearchPlaceholder(), $page);
        }
        // A table of numbered rows that does not read numbers does not name them.
        $this->assertSame('Поиск', SearchHint::of(Livewire::test(RecentSales::class)->instance()->getTable()));
        $this->assertSame('№, название, код', __('filament-panels::global-search.field.placeholder'));

        foreach (Filament::getResources() as $resource) {
            $page = ($resource::getPages()['index'] ?? null)?->getPage();
            $this->assertTrue($page !== null && (is_subclass_of($page, NumberedList::class) || in_array(FindsRowByNumber::class, class_uses($page), true)),
                $resource.': its list reads the number of a row as every list does');
        }
    }

    public function test_every_picker_of_a_product_says_what_it_takes(): void
    {
        $this->shop();
        $inWindow = function (string $page, string $action): array {
            $livewire = Livewire::test($page)->mountAction($action)->instance();

            return $livewire->getSchema($livewire->getMountedActionSchemaName())->getFlatFields(withHidden: true);
        };
        $sale = $inWindow(ListSales::class, 'recordSale');
        $pickers = [
            'purchase' => $inWindow(ListStockUnits::class, 'recordPurchase')['variant_id'] ?? null,
            'sale' => collect($sale)->first(fn (Field $field): bool => $field->getName() === 'variant_id'),
            'filter' => ProductFilter::make()->getSchemaComponents()[0],
            'showcase' => Livewire::test(StorefrontShowcasePage::class)->instance()->getSchema('form')->getFlatFields(withHidden: true)['products'] ?? null,
        ];

        foreach ($pickers as $picker => $field) {
            $this->assertInstanceOf(Select::class, $field, $picker);
            $this->assertSame('№ товара, название, код, U-642', $field->getSearchPrompt(), $picker);
        }
    }

    public function test_every_journal_finds_a_row_by_the_number_it_shows(): void
    {
        $this->shop();
        $run = ['provider' => 'fake', 'model' => 'fake', 'status' => 'completed', 'prompt' => 'research', 'started_at' => now()];
        $page = ['domain' => 'example.com', 'product_url' => 'https://example.com/item'];
        foreach ([512, 530] as $id) {
            AiRun::query()->forceCreate(['id' => $id, ...$run]);
            ProductSourceAttempt::query()->forceCreate(['id' => $id, ...$page, 'actor' => 'crawler', 'phase' => 'fetch', 'action' => 'open', 'status' => 'completed']);
            ProductGalleryRecipeVersion::query()->forceCreate(['id' => $id, ...$page, 'trigger' => 'new', 'provider' => 'fake', 'model' => 'fake']);
        }
        // A message is numbered by Telegram, and the list shows that number, not the row's own.
        $message = TelegramUpdate::query()->firstWhere('update_id', 990012);

        foreach ([ListAiRuns::class => [512, 512], ListProductSourceAttempts::class => [512, 512], ListProductGalleryRecipeVersions::class => [512, 512],
            ListTelegramUpdates::class => [990012, $message->id]] as $journal => [$number, $key]) {
            $found = fn (string $typed): array => Livewire::test($journal)->searchTable($typed)->instance()->getTableRecords()->modelKeys();
            $this->assertSame([$key], $found('#'.$number), $journal);
            $this->assertSame([$key], $found('№'.$number), $journal);
            $this->assertSame($key, $found((string) $number)[0] ?? null, $journal);
            Livewire::test($journal)->searchTable('#999')->assertCountTableRecords(0)->assertSee('Записи №999 нет');
        }
    }

    public function test_a_picker_offers_products_in_the_order_of_the_search_whichever_was_written_first(): void
    {
        $this->shop();
        $this->product(50, 'Dock 60', ['U-000200']);
        $this->product(60, 'Late', ['U-000201']);
        $this->product(70, 'Dock large', ['U-000202']);
        $names = fn (string $typed, bool $inStock): array => array_map(fn (string $label): string => explode(' · ', explode(' — ', $label)[0])[0],
            array_values(ConfigurationOptions::search($typed, $inStock)));

        foreach (['purchase' => false, 'sale' => true] as $picker => $inStock) {
            // The product with the number typed before the one whose name has the digits; of those found by a word, the newest.
            $this->assertSame(['Late', 'Dock 60'], $names('60', $inStock), $picker);
            $this->assertSame(['Dock large', 'Dock 60'], $names('dock', $inStock), $picker);
        }
    }

    public function test_the_search_above_every_page_lists_what_is_on_sale_first_and_then_the_newest(): void
    {
        $this->shop();
        $this->product(50, 'Dock 60 old', ['U-000200']);
        $this->product(60, 'Named', ['U-000201'])->takeOffSale();
        $this->product(70, 'Dock 60 new', ['U-000202']);
        $this->product(80, 'Dock 60 asleep', ['U-000203'])->takeOffSale();

        $this->assertSame(['Dock 60 new', 'Dock 60 old', 'Dock 60 asleep'], $this->above('dock')['товары']);
        // The product with the number typed stands before them all, off sale as it is.
        $this->assertSame(['Named', 'Dock 60 new', 'Dock 60 old', 'Dock 60 asleep'], $this->above('60')['товары']);
    }

    public function test_a_unit_whose_product_is_deleted_and_one_that_is_not_sold_are_named_where_their_number_is_typed(): void
    {
        $this->shop();
        Product::query()->whereKey([12, 19])->get()->each->delete();
        $this->assertNull(StockUnit::query()->firstWhere('code', 'U-000012')->product_variant_id);

        Livewire::test(ListProducts::class)->searchTable('#12')->assertCountTableRecords(0)->assertSee('Товара №12 нет')
            ->assertSee('Штука U-000012 есть в учёте, её товар удалён из каталога')->assertTableActionVisible('showUnit');
        Livewire::test(ListSales::class)->searchTable('#103')->assertCountTableRecords(0)->assertSee('Продажи №103 нет')
            ->assertSee('Единица U-000103 не продана')->assertTableActionVisible('showUnit');
    }

    public function test_a_list_keeps_its_own_words_and_buttons_beside_those_of_a_number(): void
    {
        $this->shop();
        $about = 'Созданные черновики. Запросы, завершившиеся до создания карточки';

        Livewire::test(RecentSearchesWidget::class)->assertSee($about)->searchTable('draft')->assertSee($about);
        // An empty list says its own words and shows its own button, unless a number has something to say.
        Livewire::test(ListCarts::class)->searchTable('nobody')->assertSee('Здесь корзины со своим адресом')->assertSee('К товарам');
        Livewire::test(ListCarts::class)->searchTable('#999')->assertDontSee('Здесь корзины со своим адресом')->assertSee('К товарам');
        // A button above the rows, whichever list has one, stands beside the offer to show the row alone.
        Table::configureUsing(fn (Table $table): Table => $table->headerActions([Action::make('ownButton')->label('Own button')]), during: function (): void {
            Livewire::test(ListProductDrafts::class)->assertSee('Own button')->searchTable('12')
                ->assertSee('Own button')->assertSee('Черновик №12 — показать только его');
        });
    }

    public function test_a_product_found_by_its_marked_number_needs_no_reason(): void
    {
        $this->shop();
        AttributeValue::query()->where('product_id', 12)->sole()->update(['value' => '12 V']);
        $reason = 'Maximum +12 V output: 12 V';

        // Digits are words, and the row says which of its characteristics has them; the mark means the number the row shows.
        Livewire::test(ListProducts::class)->searchTable('12')->assertSee($reason);
        foreach (['#12', '№12'] as $typed) {
            Livewire::test(ListProducts::class)->searchTable($typed)->assertCountTableRecords(1)->assertDontSee($reason);
        }
    }

    public function test_the_drafts_on_the_first_page_show_the_number_they_are_found_by(): void
    {
        $this->shop();

        $page = Livewire::test(RecentSearchesWidget::class)->searchTable('#12')->assertCanRenderTableColumn('id');
        $this->assertSame('#', $page->instance()->getTable()->getColumn('id')->getLabel());
        $page->assertTableColumnFormattedStateSet('id', '12', ProductDraft::query()->findOrFail(12));
    }

    public function test_a_hint_says_the_number_in_the_words_of_its_language(): void
    {
        $this->shop();
        $pages = [RecentSearchesWidget::class, ...array_map(fn (string $resource): string => $resource::getPages()['index']->getPage(), array_values(Filament::getResources()))];
        $numbered = 0;

        foreach (['en' => 'no.', 'cs' => 'č.', 'uk' => '№', 'ru' => '№'] as $language => $number) {
            app()->setLocale($language);
            $hints = ['above every page' => [__('filament-panels::global-search.field.placeholder'), true], 'pickers' => [SearchHint::typed(Product::class)(), true]];
            foreach ($pages as $page) {
                $table = Livewire::test($page)->instance()->getTable();
                $hints[$page] = [$table->getSearchPlaceholder(), RowNumber::columnOf($table->getModel()) !== null];
            }
            foreach ($hints as $where => [$hint, $hasNumbers]) {
                if ($number !== '№') {
                    $this->assertStringNotContainsString('№', $hint, $language.': '.$where);
                }
                if ($hasNumbers) {
                    $this->assertStringContainsString($number, mb_strtolower($hint), $language.': '.$where);
                    $numbered++;
                }
            }
        }
        $this->assertGreaterThan(4 * 10, $numbered);
        app()->setLocale('en');
        $this->assertSame('No., action', Livewire::test(ListAiOperations::class)->instance()->getTable()->getSearchPlaceholder());
    }

    /** @return list<string> the names of the rows a page shows for what is typed, in their order, on the tab of all */
    private function rows(string $page, string $typed): array
    {
        $list = Livewire::test($page);
        if ($list->instance() instanceof ListRecords && array_key_exists('all', $list->instance()->getCachedTabs())) {
            $list->set('activeTab', 'all');
        }

        return array_values($list->searchTable($typed)->instance()->getTableRecords()->map(fn (Model $row): string => match (true) {
            $row instanceof StockUnit => $row->code === 'U-000012' ? 'unit' : 'words',
            $row instanceof Sale => [12 => 'own', 5 => 'unit'][$row->id] ?? 'words',
            $row instanceof Product => [12 => 'own', 19 => 'unit'][$row->id] ?? 'words',
            default => $row->getKey() === 12 ? 'own' : 'words',
        })->all());
    }

    /** @return array<string, list<string>> what the search above every page lists, by the kind */
    private function above(string $typed): array
    {
        return Filament::getGlobalSearchProvider()->getResults($typed)->getCategories()
            ->map(fn ($results): array => collect($results)->map(fn (GlobalSearchResult $result): string => (string) $result->title)->values()->all())->all();
    }

    /** A number 12 of every kind, and beside each a row whose text has the same digits. */
    private function shop(): void
    {
        config(['services.admin.name' => 'ningredy']);
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
        app()->setLocale('ru');
        AttributeDefinition::query()->delete();
        Supplier::query()->delete();

        $alpha = $this->product(12, 'Alpha', ['U-000100', 'U-000101']);
        $this->product(19, 'Owner', ['U-000012', 'U-000102', 'U-000105']);
        $this->product(40, 'Cable 12', ['U-000103']);
        // The digits in what is no name: a characteristic by its own name, which no product is found by.
        $volts = AttributeDefinition::query()->forceCreate(['id' => 30, 'key' => 'rail', 'label' => 'Maximum +12 V output', 'data_type' => 'text']);
        AttributeDefinition::query()->forceCreate(['id' => 12, 'key' => 'lid', 'label' => 'Lid', 'data_type' => 'text']);
        AttributeValue::query()->create(['attribute_definition_id' => $volts->id, 'product_id' => $alpha->id, 'value' => 'yes']);

        foreach ([12 => 'Draft alpha', 30 => 'Draft 12'] as $id => $title) {
            $update = TelegramUpdate::query()->create(['update_id' => 990000 + $id, 'telegram_user_id' => '7', 'chat_id' => '7', 'payload' => [], 'status' => 'completed']);
            $run = AiRun::query()->create(['telegram_update_id' => $update->id, 'provider' => 'fake', 'model' => 'fake', 'status' => 'completed',
                'prompt' => 'research', 'started_at' => now(), 'completed_at' => now()]);
            ProductDraft::query()->forceCreate(['id' => $id, 'telegram_update_id' => $update->id, 'ai_run_id' => $run->id, 'requested_by_telegram_user_id' => '7',
                'specifications' => [], 'sources' => [], 'image_urls' => [], 'title' => $title, 'product_type' => 'component', 'status' => 'pending_review']);
        }
        // The sale №12 is of another unit; the unit U-000012 went in the sale №5; the paper of the sale №7 has the digits.
        foreach ([12 => ['U-000100', null], 5 => ['U-000012', null], 7 => ['U-000102', 'F-12']] as $id => [$code, $document]) {
            $unit = StockUnit::query()->firstWhere('code', $code);
            $sale = Sale::query()->forceCreate(['id' => $id, 'sold_at' => now(), 'document' => $document, 'currency' => 'CZK']);
            $unit->forceFill(['status' => StockUnit::SOLD, 'sold_price' => 900, 'sold_at' => now(), 'sale_id' => $sale->id])->save();
        }

        foreach ([12 => 'Lenovo', 30 => 'iPhone 12'] as $id => $model) {
            BuyoutRequest::query()->forceCreate(['id' => $id, 'kind' => 'phone', 'model' => $model, 'condition' => 'works', 'price' => 5000,
                'handover' => 'post', 'name' => 'Eva', 'email' => 'eva@example.com']);
        }
        foreach ([12 => 'Petra', 30 => 'Firma 12'] as $id => $name) {
            Customer::query()->forceCreate(['id' => $id, 'name' => $name, 'email' => 'mail'.$id.'x@example.com', 'password' => 'secret-secret']);
            Supplier::query()->forceCreate(['id' => $id, 'name' => $name]);
            Cart::query()->forceCreate(['id' => $id, 'note' => $name]);
        }
        Customer::query()->whereKey(12)->update(['email' => 'petra@example.com']);
        Cart::query()->whereKey(12)->update(['code' => str_repeat('a', strlen((string) Cart::query()->whereKey(12)->value('code')))]);
        foreach ([12 => 'delete', 30 => 'step_12'] as $id => $action) {
            AiOperation::query()->forceCreate(['id' => $id, 'action' => $action, 'tool' => 'Test', 'status' => 'completed']);
        }
    }

    /** @param  list<string>  $codes  the numbers of its units */
    private function product(int $id, string $title, array $codes): Product
    {
        $product = Product::query()->forceCreate(['id' => $id, 'title' => $title, 'category_id' => Category::query()->where('slug', 'ssd')->value('id'),
            'product_type' => 'component', 'status' => 'published', 'is_active' => true, 'published_at' => now()]);
        $variant = $product->variants()->create(['condition' => 'used', 'price' => 1000, 'currency' => 'CZK', 'quantity' => count($codes),
            'stock_status' => 'in_stock', 'is_default' => true, 'is_active' => true]);
        foreach ($variant->stockUnits()->orderBy('id')->get() as $at => $unit) {
            $unit->forceFill(['code' => $codes[$at]])->save();
        }

        return $product;
    }
}
