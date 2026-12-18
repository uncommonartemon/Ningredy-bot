<?php

namespace Tests\Feature;

use App\Ai\Agents\ServerAssistantAgent;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\AttributeDefinition;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Product;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Catalog\CategoryStandard;
use App\Services\Catalog\FilterableAttributes;
use App\Services\Catalog\ProductAttributeFilters;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Decision of 2026-12-17: a kind of goods is filtered by the characteristics of its category's form. Whoever fills the
 * form decides the filters, a page of several kinds leads into a kind instead of mixing their characteristics, and a
 * filter already ticked stays where it can be unticked.
 */
class CatalogFiltersFollowTheFormTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    public function test_a_kind_offers_only_the_characteristics_of_its_form_in_the_forms_order(): void
    {
        $this->forms();
        $this->drives();

        $attributes = $this->catalog(['category' => 'ssd'])['facets']['attributes'];

        // The controller tells the drives apart as well, but the form does not ask it.
        $this->assertSame(['drive_capacity', 'drive_bus'], array_column($attributes, 'key'));
        $this->assertSame([true, true], array_column($attributes, 'in_form'));
    }

    public function test_a_page_of_several_kinds_offers_no_characteristic_and_keeps_the_other_filters(): void
    {
        $this->forms();
        $this->drives();
        $this->product('ram', ['module_generation' => 'DDR4'], stock: 'out_of_stock');
        $this->product('ram', ['module_generation' => 'DDR5']);

        foreach (['components', null] as $slug) {
            $page = $this->catalog(array_filter(['category' => $slug]));
            $this->assertSame([], $page['facets']['attributes'], (string) $slug);
            // Availability tells any goods apart; the characteristics wait in the page of each kind.
            $this->assertContains('stock', array_column($page['facets']['columns'], 'key'), (string) $slug);
        }
    }

    public function test_a_parent_whose_visible_products_are_all_of_one_kind_offers_the_form_of_that_kind(): void
    {
        $this->forms();
        $this->drives();
        // Off sale, the module is not on the page: the page holds drives alone.
        $this->product('ram', ['module_generation' => 'DDR4'], visible: false);

        $this->assertSame(['drive_capacity', 'drive_bus'], array_column($this->catalog(['category' => 'components'])['facets']['attributes'], 'key'));
        $this->assertSame(['drive_capacity', 'drive_bus'], array_column($this->catalog()['facets']['attributes'], 'key'));
    }

    public function test_a_ticked_characteristic_outside_the_form_stays_to_be_unticked_on_any_page(): void
    {
        $this->forms();
        $this->drives();
        $this->product('ram', ['module_generation' => 'DDR4']);

        // Ticked from an older link or before the form changed: the reader must be able to take it off.
        foreach (['ssd', 'components'] as $slug) {
            $page = $this->catalog(['category' => $slug, 'attributes' => ['drive_controller' => ['phison']]]);
            $this->assertSame(2, $page['products']['total'], $slug);
            $controller = collect($page['facets']['attributes'])->firstWhere('key', 'drive_controller');
            $this->assertNotNull($controller, $slug);
            $this->assertContains('phison', array_column($controller['options'], 'value'), $slug);
            $this->assertFalse($controller['in_form'], $slug);
        }

        $this->assertNotContains('drive_controller', array_column($this->catalog(['category' => 'ssd'])['facets']['attributes'], 'key'));
    }

    public function test_the_search_words_do_not_change_which_characteristics_a_page_offers(): void
    {
        $this->forms();
        $this->drives();
        $this->product('ram', ['module_generation' => 'DDR4']);

        // Words that leave drives alone do not make a page of drives: sections that came and went with each
        // word would move under the reader's hand.
        $found = $this->catalog(['category' => 'components', 'search' => 'Drive']);

        $this->assertSame(3, $found['products']['total']);
        $this->assertSame([], $found['facets']['attributes']);
    }

    public function test_the_admin_list_offers_the_form_of_a_kind_and_nothing_where_kinds_are_mixed_hidden_products_included(): void
    {
        $this->forms();
        $this->drives();
        // Off sale, yet the admin works with every product: in its list the components hold two kinds.
        $this->product('ram', ['module_generation' => 'DDR4'], visible: false);
        $filters = new ProductAttributeFilters;

        $this->assertEqualsCanonicalizing(['drive_capacity', 'drive_bus'], array_keys($filters->forCategory($this->category('ssd'))));
        $this->assertFalse($filters->severalKinds($this->category('ssd')));
        $this->assertSame([], $filters->forCategory($this->category('components')));
        $this->assertTrue($filters->severalKinds($this->category('components')));
    }

    public function test_the_admin_hint_says_why_no_characteristic_is_offered(): void
    {
        $this->admin();
        $this->forms();
        $this->drives();
        $this->product('ram', ['module_generation' => 'DDR4']);

        $page = Livewire::test(ListProducts::class)
            ->assertSee('Выберите категорию — здесь появятся фильтры по её характеристикам.');
        $page->set('tableDeferredFilters.category_id.value', (string) $this->category('components'))->call('applyTableFilters')
            ->assertSee('В этой категории товары разных видов. Выберите вид — здесь появятся фильтры по его характеристикам.');
        $page->set('tableDeferredFilters.category_id.value', (string) $this->category('hdd'))->call('applyTableFilters')
            ->assertSee('У товаров этой категории пока нет характеристик, по которым стоит фильтровать.');
    }

    public function test_a_chosen_characteristic_the_list_no_longer_offers_keeps_filtering_and_its_chip_removes_it(): void
    {
        $this->admin();
        $this->forms();
        $drives = $this->drives();

        // Chosen before the form changed, or saved with the list: the controller is no filter of drives now.
        $page = Livewire::test(ListProducts::class)
            ->set('tableDeferredFilters.category_id.value', (string) $this->category('ssd'))
            ->set('tableDeferredFilters.characteristics.drive_controller', ['phison'])
            ->call('applyTableFilters');
        $page->assertCanSeeTableRecords([$drives[0], $drives[2]])->assertCanNotSeeTableRecords([$drives[1]])
            ->assertSee('Контроллер: Phison');

        $page->call('removeTableFilter', 'characteristics', 'drive_controller')
            ->assertCanSeeTableRecords($drives);
    }

    public function test_the_kinds_of_a_page_are_found_with_as_many_queries_for_six_kinds_as_for_two(): void
    {
        $this->forms();
        $this->drives();
        $this->product('ram', ['module_generation' => 'DDR4']);
        $count = function (): array {
            $this->catalog(['category' => 'components']);
            (new ProductAttributeFilters)->forCategory($this->category('components'));
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->catalog(['category' => 'components']);
            $page = count(DB::getQueryLog());
            DB::flushQueryLog();
            (new ProductAttributeFilters)->forCategory($this->category('components'));
            $admin = count(DB::getQueryLog());
            DB::disableQueryLog();

            return [$page, $admin];
        };
        $two = $count();

        foreach (['hdd', 'cpu', 'gpu', 'drives-kind'] as $slug) {
            Category::query()->firstOrCreate(['slug' => $slug], ['name' => $slug, 'is_active' => true, 'parent_id' => $this->category('components')]);
            $this->product($slug, ['drive_controller' => 'Phison']);
        }

        $this->assertSame($two, $count());
    }

    public function test_a_characteristic_whose_values_are_half_sentences_reads_as_prose(): void
    {
        $row = fn (string $label): object => (object) ['normalized_value' => mb_strtolower($label), 'option_label' => $label];
        $sentence = 'Rear: 50 MP wide and 12 MP ultrawide with OIS';

        // A section of two values, one of them a sentence, was offered as a filter.
        $this->assertFalse(FilterableAttributes::useful(collect([$row('NVMe'), $row($sentence)]), 2, 3));
        $this->assertTrue(FilterableAttributes::useful(collect([$row('NVMe'), $row('SATA'), $row($sentence)]), 3, 4));
    }

    public function test_the_assistant_knows_that_the_filters_of_a_kind_are_its_categorys_form(): void
    {
        $instructions = (string) (new ServerAssistantAgent(new TelegramUpdate))->instructions();

        $this->assertStringContainsString("product list for a kind of goods are its category's form", $instructions);
        $this->assertStringContainsString('attribute_definition_category', $instructions);
    }

    /** The drives ask the capacity first, being required, then the bus; the modules ask their generation. */
    private function forms(): void
    {
        $standard = app(CategoryStandard::class);
        $standard->syncForm(Category::query()->where('slug', 'ssd')->firstOrFail(), [
            ['attribute_definition_id' => $this->definition('drive_bus')->id, 'is_required' => false],
            ['attribute_definition_id' => $this->definition('drive_capacity')->id, 'is_required' => true],
        ]);
        $standard->syncForm(Category::query()->where('slug', 'ram')->firstOrFail(), [
            ['attribute_definition_id' => $this->definition('module_generation')->id, 'is_required' => false],
        ]);
    }

    /**
     * Three drives that differ in each characteristic, the controller standing outside their form.
     *
     * @return list<Product>
     */
    private function drives(): array
    {
        return array_map(fn (array $values): Product => $this->product('ssd', array_combine(['drive_capacity', 'drive_bus', 'drive_controller'], $values)),
            [['1 TB', 'NVMe', 'Phison'], ['512 GB', 'SATA', 'SMI'], ['1 TB', 'NVMe', 'Phison']]);
    }

    /** @param  array<string, string>  $values  key => value, written on the product */
    private function product(string $category, array $values, bool $visible = true, string $stock = 'in_stock'): Product
    {
        $number = ++$this->sequence;
        $product = Product::query()->create(['title' => ($category === 'ssd' ? 'Drive ' : 'Module ').$number,
            'category_id' => $this->category($category), 'product_type' => 'component', 'status' => 'published',
            'is_active' => $visible, 'published_at' => now()]);
        $product->variants()->create(['condition' => 'new', 'currency' => 'CZK', 'quantity' => 1, 'stock_status' => $stock,
            'is_default' => true, 'is_active' => true, 'price' => 1000]);
        foreach ($values as $key => $value) {
            AttributeValue::query()->create(['attribute_definition_id' => $this->definition($key)->id, 'product_id' => $product->id, 'value' => $value]);
        }

        return $product;
    }

    private function definition(string $key): AttributeDefinition
    {
        return AttributeDefinition::query()->firstOrCreate(['key' => $key],
            ['label' => $key === 'drive_controller' ? 'Контроллер' : $key, 'data_type' => 'text', 'is_filterable' => true, 'is_variant' => false]);
    }

    private function category(string $slug): int
    {
        return Category::query()->where('slug', $slug)->value('id');
    }

    private function catalog(array $filters = []): array
    {
        return $this->get('/catalog?'.http_build_query($filters))->assertOk()->viewData('page')['props'];
    }

    private function admin(): User
    {
        config(['services.admin.name' => 'operator']);
        $user = User::factory()->create(['name' => 'operator', 'is_admin' => true]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
        app()->setLocale('ru');

        return $user;
    }
}
