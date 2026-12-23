<?php

namespace Tests\Feature;

use App\Filament\Pages\StorefrontShowcasePage;
use App\Filament\Resources\AttributeDefinitions\AttributeDefinitionResource;
use App\Filament\Resources\AttributeDefinitions\Pages\ListAttributeDefinitions;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\ReferenceSites\ReferenceSiteResource;
use App\Filament\Resources\StockUnits\Pages\ListStockUnits;
use App\Filament\Resources\StockUnits\StockUnitResource;
use App\Filament\Resources\Suppliers\Pages\ManageSuppliers;
use App\Filament\Support\SearchHint;
use App\Models\AttributeDefinition;
use App\Models\AttributeGroup;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Catalog\ProductSearch;
use App\Services\Catalog\StockUnits;
use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Decision of 2026-12-02: the admin finds a product one way wherever it is looked for - in the
 * list, in the search above every page, in the showcase's picker - by the words that name it:
 * its name, model, brand, category, codes, the serial numbers of its items, its characteristics.
 * A dictionary record is found by any of its names, in any language.
 */
class AdminSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_product_is_found_by_the_words_that_name_it_in_any_order(): void
    {
        ['thinkpad' => $thinkpad, 'drive' => $drive, 'monitor' => $monitor] = $this->catalog();
        $find = fn (string $text): array => app(ProductSearch::class)->apply(Product::query(), $text)->orderBy('id')->pluck('id')->all();

        // The name: any order, any case; every word must be somewhere.
        $this->assertSame([$thinkpad->id], $find('gen 3 THINKPAD'));
        $this->assertSame([], $find('thinkpad gen 9'));
        // The model and the brand, which the name does not repeat.
        $this->assertSame([$thinkpad->id], $find('21ah00'));
        $this->assertSame([$drive->id], $find('samsung'));
        // The category, by its own name and by its name in another language.
        $this->assertSame([$drive->id], $find('ssd-накопители'));
        $this->assertSame([$drive->id], $find('disky'));
        // A code of a configuration that is not the main one.
        $this->assertSame([$thinkpad->id], $find('T14-BIG'));
        $this->assertSame([$thinkpad->id], $find('4711378430141'));
        // An item in stock: the serial number on it and the shop's own number.
        $unit = $thinkpad->variants()->orderBy('id')->first()->stockUnits()->first();
        $this->assertSame([$thinkpad->id], $find('pf4xk21a'));
        $this->assertSame([$thinkpad->id], $find($unit->code));
        // A characteristic, as it is written and as it is typed: «16 GB» is «16gb».
        $this->assertSame([$thinkpad->id], $find('ryzen'));
        $this->assertSame([$thinkpad->id], $find('16gb'));
        $this->assertSame([$thinkpad->id, $monitor->id], $find('amd'));
        // Words from different places together.
        $this->assertSame([$thinkpad->id], $find('lenovo pf4xk21a ryzen'));
        // As people type (decision of 2026-12-22): the language of the keyboard, one for many, a part of no other number.
        $this->assertSame([$thinkpad->id], $find('леново 16 гб'));
        $this->assertSame([$drive->id], $find('ссд накопитель 512гб'));
        $this->assertSame([], $find('6gb'));
        // The category by the word of its address, whatever its name says.
        $this->assertSame([$monitor->id], $find('other-tech'));
        // A word of three signs is a part of too many codes to name one; four are enough.
        $this->assertSame([], $find('big'));
        $this->assertSame([$thinkpad->id], $find('t14-b'));
        // The description is prose: it names everything around the product (decision of 2026-11-30).
        $this->assertSame([], $find('bezels'));
        // «%» and «_» typed by a person are signs, not wildcards.
        $this->assertSame([], $find('%'));
        $this->assertSame([$drive->id], $find('pm9a1_512'));
        $this->assertSame([], $find('pm9a1x512'));
        // Nothing typed narrows nothing.
        $this->assertCount(3, $find('   '));
    }

    public function test_a_product_found_by_something_the_row_does_not_show_says_by_what(): void
    {
        ['thinkpad' => $thinkpad, 'drive' => $drive, 'monitor' => $monitor] = $this->catalog();
        $unit = $thinkpad->variants()->orderBy('id')->first()->stockUnits()->first();
        $reason = fn (Product $product, string $text): ?string => app(ProductSearch::class)
            ->reasons(Product::query()->whereKey($product->id)->get(), $text)[$product->id] ?? null;

        $this->assertSame('Серийный номер PF4XK21A ('.$unit->code.')', $reason($thinkpad, 'pf4xk'));
        $this->assertSame('Процессор: AMD Ryzen 5 PRO 6650U', $reason($thinkpad, 'ryzen'));
        $this->assertSame('Оперативная память: 16 GB', $reason($thinkpad, '16gb'));
        $this->assertSame('SKU T14-BIG', $reason($thinkpad, 't14-big'));
        $this->assertSame('Синхронизация: AMD FreeSync Premium', $reason($monitor, 'amd'));
        // The name in another language, which the row does not show (decision of 2026-12-22).
        $monitor->update(['translations' => ['cs' => ['title' => 'Herní monitor AOC 24G2']]]);
        $this->assertSame('Название: Herní monitor AOC 24G2', $reason($monitor, 'herni monitory'));
        $this->assertSame('Оперативная память: 16 GB', $reason($thinkpad, '16 гб'));
        // What the row shows needs no words: the name, the model, the brand, the category, the main code.
        $this->assertNull($reason($thinkpad, 'thinkpad lenovo 21ah00'));
        $this->assertNull($reason($drive, 'samsung ssd'));
        $this->assertNull($reason($drive, 'самсунг ссд 512 гб'));
        // Several words: each thing once.
        $this->assertSame('Серийный номер PF4XK21A ('.$unit->code.') · Процессор: AMD Ryzen 5 PRO 6650U', $reason($thinkpad, 'pf4xk21a ryzen thinkpad amd'));
    }

    public function test_the_list_the_search_above_the_page_and_the_showcase_find_the_same_product(): void
    {
        $this->admin();
        ['thinkpad' => $thinkpad, 'drive' => $drive, 'monitor' => $monitor] = $this->catalog();

        // The list: found by the serial number of its item, and the row says so.
        Livewire::test(ListProducts::class)->searchTable('pf4xk21a')
            ->assertCanSeeTableRecords([$thinkpad])->assertCanNotSeeTableRecords([$drive, $monitor])
            ->assertSee('Серийный номер PF4XK21A');
        Livewire::test(ListProducts::class)->searchTable('16gb lenovo')
            ->assertCanSeeTableRecords([$thinkpad])->assertCanNotSeeTableRecords([$drive, $monitor])
            ->assertSee('Оперативная память: 16 GB');
        // A search that the row answers by itself adds no line.
        Livewire::test(ListProducts::class)->searchTable('thinkpad')->assertCanSeeTableRecords([$thinkpad])->assertDontSee('Серийный номер');
        $this->assertSame('Название, код, единица (U-642), серийный номер, характеристика', Livewire::test(ListProducts::class)->instance()->getTable()->getSearchPlaceholder());

        // The search above every page: the same words, the same product, with what it is beside its name.
        $results = ProductResource::getGlobalSearchResults('pf4xk21a');
        $this->assertSame([$thinkpad->title], $results->map(fn (GlobalSearchResult $result): string => (string) $result->title)->all());
        $details = $results->first()->details;
        $this->assertSame('T14-MAIN', $details['SKU']);
        $this->assertSame('3', $details['На складе, шт.']);
        $this->assertStringContainsString('18', $details['Цена']);
        $this->assertStringContainsString('CZK', $details['Цена']);
        $this->assertStringContainsString('Серийный номер PF4XK21A', $details['Найден по']);
        $this->assertArrayNotHasKey('Найден по', ProductResource::getGlobalSearchResults('thinkpad')->first()->details);
        $this->assertCount(0, ProductResource::getGlobalSearchResults('bezels'));

        // The showcase's picker.
        $found = Livewire::test(StorefrontShowcasePage::class)->instance();
        $picked = (fn (string $search): array => $this->found($search)->modelKeys())->call($found, 'gen 3 thinkpad');
        $this->assertSame([$thinkpad->id], $picked);
        $this->assertSame([$thinkpad->id], (fn (string $search): array => $this->found($search)->modelKeys())->call($found, 'PF4XK21A'));
    }

    public function test_a_unit_of_stock_is_found_by_what_is_on_the_item_and_its_link_opens_it_wherever_it_is(): void
    {
        $this->admin();
        ['thinkpad' => $thinkpad] = $this->catalog();
        $unit = $thinkpad->variants()->orderBy('id')->first()->stockUnits()->first();
        $unit->update(['supplier' => 'Пётр']);
        app(StockUnits::class)->sell($unit->fresh(), '17000');

        foreach (['pf4xk21a', 'thinkpad t14', 'петр', $unit->code] as $words) {
            $this->assertContains($unit->code, StockUnitResource::getGlobalSearchResults($words)->map(fn (GlobalSearchResult $result): string => (string) $result->title)->all(), $words);
        }
        $result = StockUnitResource::getGlobalSearchResults('pf4xk21a')->first();
        $this->assertSame(['Товар' => 'Lenovo ThinkPad T14 Gen 3', 'Серийный номер' => 'PF4XK21A', 'Состояние' => 'Продана',
            'Продажа' => $unit->fresh()->sale->code.' · '.now()->format('d.m.Y')], $result->details);
        // The list opens on what is in stock; the sold unit is on the tab of all, and the link says so.
        parse_str((string) parse_url($result->url, PHP_URL_QUERY), $query);
        $this->assertSame(['tab' => 'all', 'search' => $unit->code], $query);
        Livewire::withQueryParams($query)->test(ListStockUnits::class)->assertCanSeeTableRecords([$unit->fresh()]);
    }

    public function test_a_characteristic_is_found_by_any_of_its_names_in_any_language(): void
    {
        $this->admin();
        $group = AttributeGroup::query()->create(['name' => 'Производительность', 'translations' => ['cs' => 'Výkon', 'en' => 'Performance']]);
        $processor = AttributeDefinition::query()->updateOrCreate(['key' => 'cpu'], ['label' => 'Процессор', 'data_type' => 'text',
            'attribute_group_id' => $group->id, 'aliases' => ['Чип', 'CPU model'], 'translations' => ['cs' => 'Procesor', 'uk' => 'Процесор', 'en' => 'Processor']]);
        $lid = AttributeDefinition::query()->updateOrCreate(['key' => 'lid_material'], ['label' => 'Крышка', 'data_type' => 'text']);

        foreach (['процессор', 'ПРОЦЕСОР', 'procesor', 'чип', 'cpu', 'výkon', 'vykon', 'performance чип'] as $words) {
            Livewire::test(ListAttributeDefinitions::class)->searchTable($words)
                ->assertCanSeeTableRecords([$processor])->assertCanNotSeeTableRecords([$lid]);
        }
        Livewire::test(ListAttributeDefinitions::class)->searchTable('процессор крышка')->assertCanNotSeeTableRecords([$processor, $lid]);

        // The search above the page looks the same way and says what the record is.
        $result = AttributeDefinitionResource::getGlobalSearchResults('procesor')->first();
        $this->assertSame('Процессор', (string) $result->title);
        $this->assertSame(['Ключ' => 'cpu', 'Группа характеристик' => 'Производительность'], $result->details);
    }

    public function test_the_dictionary_of_characteristics_opens_on_tabs_and_is_called_by_one_word(): void
    {
        $this->admin();
        AttributeDefinition::query()->delete();
        $group = AttributeGroup::query()->create(['name' => 'Экран']);
        $used = AttributeDefinition::query()->create(['key' => 'screen_size', 'label' => 'Диагональ', 'data_type' => 'number', 'is_filterable' => true, 'attribute_group_id' => $group->id]);
        $loose = AttributeDefinition::query()->create(['key' => 'lid_material', 'label' => 'Крышка', 'data_type' => 'text', 'is_filterable' => false]);
        ['thinkpad' => $thinkpad] = $this->catalog();
        AttributeValue::query()->create(['attribute_definition_id' => $used->id, 'product_id' => $thinkpad->id, 'value' => '14']);

        $page = Livewire::test(ListAttributeDefinitions::class);
        $this->assertSame(['all', 'filters', 'ungrouped', 'unused'], array_keys($page->instance()->getTabs()));
        $page->set('activeTab', 'unused')->assertCanSeeTableRecords([$loose])->assertCanNotSeeTableRecords([$used]);
        $page->set('activeTab', 'ungrouped')->assertCanSeeTableRecords([$loose])->assertCanNotSeeTableRecords([$used]);
        $page->set('activeTab', 'filters')->assertCanSeeTableRecords([$used])->assertCanNotSeeTableRecords([$loose]);
        $page->set('activeTab', 'all')->filterTable('data_type', 'number')->assertCanSeeTableRecords([$used])->assertCanNotSeeTableRecords([$loose]);

        $this->assertSame('Характеристики', AttributeDefinitionResource::getNavigationLabel());
        $this->assertSame('Характеристики', AttributeDefinitionResource::getTitleCasePluralModelLabel());
    }

    public function test_a_search_box_names_what_it_looks_at_and_the_page_search_lists_products_first(): void
    {
        $this->admin();
        // A list without a search of its own says the columns it searches, the first with its capital.
        $hint = SearchHint::of(Livewire::test(ListStockUnits::class)->instance()->getTable());
        $this->assertSame('Номер, товар, серийный номер…', $hint);
        $suppliers = Livewire::test(ManageSuppliers::class)->instance()->getTable();
        $this->assertSame(SearchHint::of($suppliers), $suppliers->getSearchPlaceholder());
        // The list of units shows how a unit's number may be typed (decision of 2026-12-23).
        $this->assertSame('Номер (U-642), товар, серийный номер…', Livewire::test(ListStockUnits::class)->instance()->getTable()->getSearchPlaceholder());

        // Kinds of records in the search above the page: what is looked for daily first, the bot's own lists last.
        $order = collect(Filament::getResources())->filter(fn (string $resource): bool => $resource::canGloballySearch())
            ->sortBy(fn (string $resource): int => $resource::getGlobalSearchSort() ?? 0)->values();
        $this->assertSame(ProductResource::class, $order->first());
        $this->assertGreaterThan($order->search(StockUnitResource::class), $order->search(ReferenceSiteResource::class));
        $this->assertTrue($order->every(fn (string $resource): bool => $resource::getGlobalSearchSort() !== null), 'every searched kind of record has its place in the order');
        $this->assertSame(8, ProductResource::getGlobalSearchResultsLimit());
    }

    /** @return array{thinkpad: Product, drive: Product, monitor: Product} */
    private function catalog(): array
    {
        $category = fn (string $slug): int => (int) Category::query()->where('slug', $slug)->value('id');
        Category::query()->whereKey($category('ssd'))->firstOrFail()->translations()->updateOrCreate(['locale' => 'cs'], ['name' => 'SSD disky']);
        $definition = fn (string $key, string $label): AttributeDefinition => AttributeDefinition::query()
            ->updateOrCreate(['key' => $key], ['label' => $label, 'data_type' => 'text', 'translations' => null]);
        $value = fn (AttributeDefinition $definition, string $text, ?Product $product = null, ?ProductVariant $variant = null) => AttributeValue::query()
            ->create(['attribute_definition_id' => $definition->id, 'product_id' => $product?->id, 'product_variant_id' => $variant?->id, 'value' => $text]);
        $offer = fn (array $fields): array => ['condition' => 'used', 'currency' => 'CZK', 'stock_status' => 'in_stock', 'is_active' => true, ...$fields];
        $product = fn (string $title, string $slug, array $fields = []): Product => Product::query()->create(['title' => $title,
            'category_id' => $category($slug), 'product_type' => 'laptop', 'status' => 'published', 'is_active' => true, 'published_at' => now(), ...$fields]);

        $thinkpad = $product('Lenovo ThinkPad T14 Gen 3', 'laptops', ['model' => '21AH00CTCK', 'brand_id' => Brand::query()->firstOrCreate(['slug' => 'lenovo'], ['name' => 'Lenovo'])->id]);
        $main = $thinkpad->variants()->create($offer(['sku' => 'T14-MAIN', 'price' => 18990, 'quantity' => 2, 'is_default' => true]));
        $second = $thinkpad->variants()->create($offer(['sku' => 'T14-BIG', 'gtin' => '4711378430141', 'price' => 22990, 'quantity' => 1, 'is_default' => false]));
        $main->stockUnits()->orderBy('id')->first()->update(['serial_number' => 'PF4XK21A', 'purchase_price' => 9000]);
        $value($definition('cpu', 'Процессор'), 'AMD Ryzen 5 PRO 6650U', $thinkpad);
        $value($definition('ram', 'Оперативная память'), '16 GB', variant: $main);
        $value($definition('ram', 'Оперативная память'), '32 GB', variant: $second);

        $drive = $product('PM9A1 512 GB NVMe', 'ssd', ['brand_id' => Brand::query()->firstOrCreate(['slug' => 'samsung'], ['name' => 'Samsung'])->id]);
        $drive->variants()->create($offer(['sku' => 'PM9A1_512', 'price' => 1290, 'quantity' => 1, 'is_default' => true]));

        $monitor = $product('AOC 24G2', 'other-tech', ['description' => 'Smooth picture, thin bezels and a fast panel.']);
        $monitor->variants()->create($offer(['sku' => 'AOC-24G2', 'price' => 3490, 'quantity' => 1, 'is_default' => true]));
        $value($definition('sync', 'Синхронизация'), 'AMD FreeSync Premium', $monitor);

        return ['thinkpad' => $thinkpad, 'drive' => $drive, 'monitor' => $monitor];
    }

    private function admin(): User
    {
        config(['services.admin.name' => 'ningredy']);
        $user = User::factory()->create(['name' => 'ningredy', 'is_admin' => true]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
        app()->setLocale('ru');

        return $user;
    }
}
