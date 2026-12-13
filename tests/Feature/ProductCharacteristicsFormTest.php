<?php

namespace Tests\Feature;

use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Models\AttributeDefinition;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\Products\ProductFormAssistant;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A characteristic is kept for the product, shared by its configurations, or for one configuration.
 * The product form shows each level in a table of its own (decision of 2026-12-13), so every value
 * the shop's page shows, most of them written by the bot for the product, is edited in the form.
 */
class ProductCharacteristicsFormTest extends TestCase
{
    use RefreshDatabase;

    private AttributeDefinition $read;

    private AttributeDefinition $health;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.admin.name' => 'ningredy']);
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
        $this->read = $this->definition('sequential_read_test', 'Sequential read', variant: false, unit: 'MB/s');
        $this->health = $this->definition('drive_health_test', 'Drive health', variant: true, unit: '%');
    }

    public function test_the_edit_form_shows_the_products_values_above_and_a_configurations_values_in_its_block(): void
    {
        [$product, , $shared, $own] = $this->drive();

        $page = Livewire::test(EditProduct::class, ['record' => $product->id])
            ->assertSee('Характеристики товара')->assertSee('Характеристики конфигурации');

        $this->assertSame([$shared->id], array_column($page->get('data.attributes'), 'id'));
        $this->assertSame('7000', $page->get('data.attributes.'.$this->rowOf($page, 'attributes', $shared).'.value'));
        $key = array_key_first($page->get('data.variants'));
        $this->assertSame([$own->id], array_column($page->get("data.variants.$key.attributes"), 'id'));
    }

    public function test_a_products_value_edited_in_the_form_is_saved_in_its_own_row_and_stays_the_products(): void
    {
        [$product, , $shared] = $this->drive();

        $page = Livewire::test(EditProduct::class, ['record' => $product->id]);
        $page->set('data.attributes.'.$this->rowOf($page, 'attributes', $shared).'.value', '7400')
            ->call('save')->assertHasNoFormErrors();

        $shared = $shared->fresh();
        $this->assertSame('7400', $shared->value);
        $this->assertSame([$product->id, null], [$shared->product_id, $shared->product_variant_id]);
        // The Czech text was made from the old value: it goes, as for any edited value, and is made again.
        $this->assertNull($shared->translations);
        $this->assertSame(2, AttributeValue::count());
    }

    public function test_a_row_added_to_the_products_table_is_saved_as_the_products(): void
    {
        [$product, $variant] = $this->drive();
        $nand = $this->definition('nand_type_test', 'NAND type', variant: false);

        $page = Livewire::test(EditProduct::class, ['record' => $product->id]);
        $page->callAction(TestAction::make('add')->schemaComponent('attributes'));
        $row = array_key_last($page->get('data.attributes'));
        $page->set("data.attributes.$row.attribute_definition_id", $nand->id)->set("data.attributes.$row.value", 'TLC')
            ->call('save')->assertHasNoFormErrors();

        $value = AttributeValue::query()->where('attribute_definition_id', $nand->id)->sole();
        $this->assertSame([$product->id, null, 'TLC'], [$value->product_id, $value->product_variant_id, $value->value]);
        $this->assertSame(1, $variant->attributes()->count());
    }

    public function test_a_row_taken_out_of_the_products_table_deletes_that_row_only(): void
    {
        [$product, $variant, $shared, $own] = $this->drive();
        $write = $product->attributes()->create(['attribute_definition_id' => $this->definition('sequential_write_test', 'Sequential write', variant: false)->id, 'value' => '5000']);
        // A configuration may hold its own value of a product's characteristic; it is that configuration's, not the product's.
        $override = $variant->attributes()->create(['attribute_definition_id' => $this->read->id, 'value' => '6800']);

        $page = Livewire::test(EditProduct::class, ['record' => $product->id]);
        $this->assertEqualsCanonicalizing([$shared->id, $write->id], array_column($page->get('data.attributes'), 'id'));
        $page->callAction(TestAction::make('delete')->schemaComponent('attributes')->arguments(['item' => $this->rowOf($page, 'attributes', $shared)]))
            ->call('save')->assertHasNoFormErrors();

        $this->assertNull($shared->fresh());
        $this->assertNotNull($write->fresh());
        $this->assertSame('6800', $override->fresh()->value);
        $this->assertNotNull($own->fresh());
    }

    public function test_saving_the_form_keeps_every_row_of_both_levels_once(): void
    {
        [$product, $variant, $shared, $own] = $this->drive();
        $override = $variant->attributes()->create(['attribute_definition_id' => $this->read->id, 'value' => '6800']);
        // A configuration's row that names its product as well belongs to the configuration's table alone.
        $both = AttributeValue::query()->create(['attribute_definition_id' => $this->definition('power_on_hours_test', 'Hours', variant: true)->id,
            'product_id' => $product->id, 'product_variant_id' => $variant->id, 'value' => '1200']);
        $before = AttributeValue::query()->orderBy('id')->get(['id', 'product_id', 'product_variant_id', 'value'])->toArray();

        $page = Livewire::test(EditProduct::class, ['record' => $product->id]);
        $this->assertSame([$shared->id], array_column($page->get('data.attributes'), 'id'));
        $key = array_key_first($page->get('data.variants'));
        $this->assertEqualsCanonicalizing([$own->id, $override->id, $both->id], array_column($page->get("data.variants.$key.attributes"), 'id'));
        $page->call('save')->assertHasNoFormErrors();

        $this->assertSame($before, AttributeValue::query()->orderBy('id')->get(['id', 'product_id', 'product_variant_id', 'value'])->toArray());
    }

    public function test_a_value_written_for_the_product_while_the_form_is_open_stops_the_save_instead_of_being_deleted(): void
    {
        [$product] = $this->drive();
        $page = Livewire::test(EditProduct::class, ['record' => $product->id]);
        // The bot fills a characteristic of the product meanwhile; the open form does not know the row.
        $late = $product->attributes()->create(['attribute_definition_id' => $this->definition('mtbf_test', 'MTBF', variant: false)->id, 'value' => '1.5 million hours']);

        $page->call('save')->assertHasFormErrors(['title']);

        $this->assertSame('1.5 million hours', $late->fresh()?->value);
    }

    public function test_the_products_table_offers_the_products_characteristics_and_keeps_the_name_of_any_it_holds(): void
    {
        [$product, , $shared, $own] = $this->drive();
        // Values kept for the product under a characteristic that tells configurations apart exist too.
        $capacity = $this->definition('capacity_test', 'Capacity', variant: true, unit: 'GB');
        $held = $product->attributes()->create(['attribute_definition_id' => $capacity->id, 'value' => '512', 'unit' => 'GB']);

        $page = Livewire::test(EditProduct::class, ['record' => $product->id]);
        $sharedRow = $this->offered($page, 'attributes.'.$this->rowOf($page, 'attributes', $shared).'.attribute_definition_id');
        $this->assertContains($this->read->id, $sharedRow);
        $this->assertNotContains($this->health->id, $sharedRow);
        $this->assertNotContains($capacity->id, $sharedRow);
        $heldPath = 'attributes.'.$this->rowOf($page, 'attributes', $held).'.attribute_definition_id';
        $this->assertContains($capacity->id, $this->offered($page, $heldPath));
        $this->assertSame('Capacity', $page->instance()->form->getComponentByStatePath($heldPath)->getOptionLabel());
        // A configuration's table offers every characteristic, as before.
        $key = array_key_first($page->get('data.variants'));
        $configuration = $this->offered($page, "variants.$key.attributes.".$this->rowOf($page, "variants.$key.attributes", $own).'.attribute_definition_id');
        $this->assertContains($this->read->id, $configuration);
        $this->assertContains($this->health->id, $configuration);

        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame([$product->id, null], [$held->fresh()->product_id, $held->fresh()->product_variant_id]);
    }

    public function test_a_characteristic_made_in_the_products_table_is_one_of_the_product(): void
    {
        [$product] = $this->drive();

        $page = Livewire::test(EditProduct::class, ['record' => $product->id]);
        $page->callAction(TestAction::make('add')->schemaComponent('attributes'));
        $row = array_key_last($page->get('data.attributes'));
        $page->callAction(TestAction::make('createOption')->schemaComponent("attributes.$row.attribute_definition_id"), data: [
            'label' => 'Flash controller', 'data_type' => 'text',
        ])->assertHasNoActionErrors();
        $controller = AttributeDefinition::query()->where('label', 'Flash controller')->sole();
        $this->assertFalse($controller->is_variant);
        $this->assertEquals($controller->id, $page->get("data.attributes.$row.attribute_definition_id"));

        $page->callAction(TestAction::make('pasteAttributes')->schemaComponent('attributes'), data: [
            'pasted_attributes' => "Cache memory size\t1 GB", 'create_missing' => true,
        ])->assertHasNoActionErrors();
        $cache = AttributeDefinition::query()->where('label', 'Cache memory size')->sole();
        $this->assertFalse($cache->fresh()->is_variant);
        $page->set("data.attributes.$row.value", 'Phison E18')->call('save')->assertHasNoFormErrors();
        $this->assertSame(['Phison E18', '1 GB'], [
            $product->attributes()->whereNull('product_variant_id')->where('attribute_definition_id', $controller->id)->value('value'),
            $product->attributes()->whereNull('product_variant_id')->where('attribute_definition_id', $cache->id)->value('value'),
        ]);
    }

    public function test_a_category_puts_each_characteristic_in_its_table_and_no_second_row_where_the_other_level_holds_it(): void
    {
        [$product, $variant, $shared, $own] = $this->drive();
        $write = $this->definition('sequential_write_test', 'Sequential write', variant: false);
        $endurance = $this->definition('endurance_test', 'Endurance', variant: false);
        $cycles = $this->definition('power_cycles_test', 'Power cycles', variant: true);
        $capacity = $this->definition('capacity_test', 'Capacity', variant: true, unit: 'GB');
        $held = $product->attributes()->create(['attribute_definition_id' => $capacity->id, 'value' => '512', 'unit' => 'GB']);
        $overridden = $variant->attributes()->create(['attribute_definition_id' => $endurance->id, 'value' => '600']);
        $category = Category::query()->create(['name' => 'NVMe drives', 'product_type_affinity' => 'component']);
        $category->syncDefaultAttributes([$this->read->id, $write->id, $endurance->id, $cycles->id, $capacity->id, $this->health->id]);

        $page = Livewire::test(EditProduct::class, ['record' => $product->id])->set('data.category_id', $category->id);

        // The endurance a configuration holds gets no empty twin in the product's table.
        $rows = $page->get('data.attributes');
        $this->assertEqualsCanonicalizing([$this->read->id, $capacity->id, $write->id], $this->definitionsOf($rows));
        $key = array_key_first($page->get('data.variants'));
        // The capacity the product's table holds is not offered again as an empty row of the configuration.
        $this->assertEqualsCanonicalizing([$this->health->id, $endurance->id, $cycles->id], $this->definitionsOf($page->get("data.variants.$key.attributes")));

        $writeRow = (string) collect($rows)->search(fn (array $row): bool => (int) ($row['attribute_definition_id'] ?? 0) === $write->id);
        $page->set("data.attributes.$writeRow.value", '5000')->call('save')->assertHasNoFormErrors();
        $value = AttributeValue::query()->where('attribute_definition_id', $write->id)->sole();
        $this->assertSame([$product->id, null], [$value->product_id, $value->product_variant_id]);
        // Empty rows the category added are not saved; nothing that was there is lost.
        $this->assertSame(0, AttributeValue::query()->where('attribute_definition_id', $cycles->id)->count());
        $this->assertNotNull($shared->fresh());
        $this->assertNotNull($held->fresh());
        $this->assertNotNull($own->fresh());
        $this->assertNotNull($overridden->fresh());
        $this->assertSame(5, AttributeValue::count());
        $this->assertSame(2, $variant->attributes()->count());
    }

    public function test_a_new_product_keeps_its_characteristics_as_the_products_and_the_configurations(): void
    {
        $category = Category::query()->create(['name' => 'NVMe drives', 'product_type_affinity' => 'component']);
        $category->syncDefaultAttributes([$this->read->id, $this->health->id]);

        $page = Livewire::test(CreateProduct::class)->set('data.category_id', $category->id);
        $this->assertSame([$this->read->id], $this->definitionsOf($page->get('data.attributes')));
        $key = array_key_first($page->get('data.variants'));
        $this->assertSame([$this->health->id], $this->definitionsOf($page->get("data.variants.$key.attributes")));
        $page->set('data.attributes.'.array_key_first($page->get('data.attributes')).'.value', '7000')
            ->set("data.variants.$key.attributes.".array_key_first($page->get("data.variants.$key.attributes")).'.value', '100')
            ->fillForm(['title' => 'New NVMe drive', 'status' => 'draft'])->call('create')->assertHasNoFormErrors();

        $product = Product::query()->where('title', 'New NVMe drive')->sole();
        $shared = AttributeValue::query()->where('attribute_definition_id', $this->read->id)->sole();
        $this->assertSame([$product->id, null, '7000'], [$shared->product_id, $shared->product_variant_id, $shared->value]);
        $own = AttributeValue::query()->where('attribute_definition_id', $this->health->id)->sole();
        $this->assertSame([null, $product->variants()->sole()->id, '100'], [$own->product_id, $own->product_variant_id, $own->value]);
    }

    public function test_a_proposed_characteristic_picked_in_the_products_table_is_created_on_save(): void
    {
        // The assistant's not-yet-saved characteristics are offered in every table, this one included.
        $form = app(ProductFormAssistant::class)->materialize(
            ['attributes' => ['row' => ['attribute_definition_id' => 'ai:nand', 'value' => 'TLC']]],
            ['ai:nand' => ['kind' => 'attribute', 'label' => 'NAND flash', 'key' => 'nand_flash_test', 'data_type' => 'text', 'unit' => null, 'group' => null]],
        );

        $this->assertSame(AttributeDefinition::query()->where('key', 'nand_flash_test')->value('id'), $form['attributes']['row']['attribute_definition_id']);
    }

    public function test_the_shop_page_shows_the_products_and_the_configurations_values_after_a_save(): void
    {
        [$product, , $shared] = $this->drive();
        $page = Livewire::test(EditProduct::class, ['record' => $product->id]);
        $page->set('data.attributes.'.$this->rowOf($page, 'attributes', $shared).'.value', '7400')
            ->call('save')->assertHasNoFormErrors();

        // The page's file is not looked for: Inertia's default folder differs in case from the project's.
        $this->get(route('products.show', $product))->assertOk()->assertInertia(fn (Assert $shop) => $shop
            ->component('Products/Show', false)
            ->has('product.attributes', 1)->where('product.attributes.0.value', '7400')
            ->has('product.variants.0.attributes', 1)->where('product.variants.0.attributes.0.value', '98'));
    }

    /** A drive as the bot writes one: its specifications are the product's, the wear of this drive is its configuration's. */
    private function drive(): array
    {
        $product = Product::query()->create(['title' => 'Samsung PM9A1 512 GB', 'category_id' => Category::query()->where('slug', 'ssd')->value('id'),
            'product_type' => 'component', 'status' => 'published', 'is_active' => true, 'published_at' => now()]);
        $variant = $product->variants()->create(['condition' => 'used', 'price' => 1290, 'currency' => 'CZK', 'quantity' => 1,
            'stock_status' => 'in_stock', 'is_default' => true, 'is_active' => true]);
        $shared = $product->attributes()->create(['attribute_definition_id' => $this->read->id, 'value' => '7000', 'unit' => 'MB/s',
            'translations' => ['cs' => ['value' => '7000']]]);
        $own = $variant->attributes()->create(['attribute_definition_id' => $this->health->id, 'value' => '98', 'unit' => '%']);

        return [$product, $variant, $shared, $own];
    }

    private function definition(string $key, string $label, bool $variant, ?string $unit = null): AttributeDefinition
    {
        return AttributeDefinition::query()->create(['key' => $key, 'label' => $label, 'data_type' => 'text',
            'default_unit' => $unit, 'is_variant' => $variant]);
    }

    /** The form gives its rows keys of its own; a row is found by the value it carries. */
    private function rowOf(Testable $page, string $table, AttributeValue $value): string
    {
        return (string) collect($page->get("data.$table"))->search(fn (array $row): bool => ($row['id'] ?? null) === $value->id);
    }

    /** @return list<int> the characteristics a table's rows hold; the form keeps a chosen one as text */
    private function definitionsOf(array $rows): array
    {
        return array_map(intval(...), array_column($rows, 'attribute_definition_id'));
    }

    /** @return list<int|string> the characteristics a row's select offers, across its groups */
    private function offered(Testable $page, string $path): array
    {
        $offered = [];
        foreach ($page->instance()->form->getComponentByStatePath($path)->getOptions() as $key => $option) {
            is_array($option) ? $offered += $option : $offered[$key] = $option;
        }

        return array_keys($offered);
    }
}
