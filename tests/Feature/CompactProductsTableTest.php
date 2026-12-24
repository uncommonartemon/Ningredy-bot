<?php

namespace Tests\Feature;

use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CompactProductsTableTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.admin.name' => 'ningredy']);
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
        app()->setLocale('en');
    }

    public function test_search_finds_a_non_default_sku_without_misrepresenting_the_displayed_offer(): void
    {
        $product = $this->product('Two configurations');
        $product->variants()->create($this->offer(['sku' => 'MAIN-16GB', 'price' => 100, 'currency' => 'CZK']));
        $product->variants()->create($this->offer(['sku' => 'SPECIAL-32GB', 'price' => 200, 'currency' => 'EUR', 'is_default' => false]));
        $other = $this->product('Unrelated configuration');
        $other->variants()->create($this->offer(['sku' => 'DIFFERENT-SKU']));

        Livewire::test(ListProducts::class)
            ->searchTable('SPECIAL-32GB')
            ->assertCanSeeTableRecords([$product])
            ->assertCanNotSeeTableRecords([$other])
            ->assertTableColumnStateSet('defaultVariant.sku', 'MAIN-16GB', $product)
            ->assertTableColumnStateSet('defaultVariant.price', '100.00', $product);
    }

    public function test_price_keeps_its_currency_and_distinguishes_zero_from_missing_price(): void
    {
        $paid = $this->product('Priced offer');
        $paid->variants()->create($this->offer(['price' => 1234.5, 'currency' => 'EUR']));
        $zero = $this->product('Zero price offer');
        $zero->variants()->create($this->offer(['price' => 0, 'currency' => 'CZK']));
        $unknown = $this->product('Unknown price offer');
        $unknown->variants()->create($this->offer(['price' => null, 'currency' => 'USD']));
        $legacy = $this->product('No configuration');
        $page = Livewire::test(ListProducts::class);

        foreach ([[$paid, 'EUR', '1234.50'], [$zero, 'CZK', '0.00']] as [$product, $currency, $amount]) {
            $column = $page->instance()->getTable()->getColumn('defaultVariant.price');
            $column->record($page->instance()->getTableRecord((string) $product->id));
            $column->clearCachedState();
            $formatted = (string) $column->formatState($column->getState());
            $this->assertStringContainsString($currency, $formatted);
            $this->assertStringContainsString($amount, str_replace([',', ' ', "\u{00A0}", "\u{202F}"], '', $formatted));
        }

        $page->assertTableColumnStateSet('defaultVariant.price', null, $unknown)
            ->assertTableColumnStateSet('defaultVariant.price', null, $legacy);
        $this->assertSame('—', $page->instance()->getTable()->getColumn('defaultVariant.price')->getPlaceholder());
    }

    public function test_actual_visibility_requires_publication_the_visibility_flag_a_price_and_units(): void
    {
        $cases = [
            ['published', true, 1000, true, 1, 'visible'],
            // On sale without units: not on the site until some come (decision of 2026-12-23); without a price either, it
            // is told about its price.
            ['published', true, 1000, true, 0, 'sold_out'],
            ['published', true, null, true, 0, 'unpriced'],
            ['published', true, 1000, false, 0, 'variant_off'],
            ['published', false, 1000, true, 0, 'hidden'],
            // On sale without a price: not on the site until a configuration has one (decision of 2026-12-19).
            ['published', true, null, true, 1, 'unpriced'],
            // On sale with its price on a configuration switched off: the price is there, the configuration is not.
            ['published', true, 1000, false, 1, 'variant_off'],
            ['published', false, 1000, true, 1, 'hidden'],
            ['published', false, null, true, 1, 'hidden'],
            ['published', false, 1000, false, 1, 'hidden'],
            ['draft', true, 1000, true, 1, 'draft'],
            ['draft', false, 1000, true, 1, 'draft'],
            ['archived', true, 1000, true, 1, 'archived'],
            ['archived', false, 1000, true, 1, 'archived'],
        ];
        $products = [];
        foreach ($cases as [$status, $active, $price, $offered, $quantity, $visibility]) {
            $product = $this->product($status.' '.($active ? 'enabled' : 'disabled').($price === null ? ' without a price' : '')
                .($offered ? '' : ' switched off').($quantity > 0 ? '' : ' without units'), ['status' => $status, 'is_active' => $active]);
            $product->variants()->create($this->offer(['price' => $price, 'is_active' => $offered, 'quantity' => $quantity]));
            $products[] = [$product, $visibility];
        }

        $page = Livewire::test(ListProducts::class);
        foreach ($products as [$product, $visibility]) {
            $page->assertTableColumnStateSet('visibility', $visibility, $product);
        }
    }

    public function test_compact_action_menu_keeps_view_edit_and_offer_updates_accessible(): void
    {
        $product = $this->product('Action menu product');
        $offer = $product->variants()->create($this->offer(['price' => 100, 'quantity' => 3]));

        Livewire::test(ListProducts::class)
            ->assertActionExists(TestAction::make('view')->table($product))
            ->assertActionExists(TestAction::make('edit')->table($product))
            ->assertActionExists(TestAction::make('editCommercial')->table($product))
            ->mountAction(TestAction::make('editCommercial')->table($product))
            ->fillForm(['price' => 150, 'quantity' => 4])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame('150.00', $offer->fresh()->price);
        $this->assertSame(4, $offer->fresh()->quantity);
    }

    public function test_units_in_stock_add_up_across_the_offers_and_none_is_a_dash(): void
    {
        $stocked = $this->product('Two offers in stock');
        $stocked->variants()->create($this->offer(['sku' => 'A', 'quantity' => 3]));
        $stocked->variants()->create($this->offer(['sku' => 'B', 'quantity' => 4, 'is_default' => false]));
        $empty = $this->product('Nothing on hand');

        Livewire::test(ListProducts::class)
            ->assertTableColumnExists('variants_sum_quantity')
            ->assertTableColumnStateSet('variants_sum_quantity', 7, $stocked)
            ->assertTableColumnStateNotSet('variants_sum_quantity', 7, $empty);
    }

    /**
     * Decision of 2026-12-12: the list is put in order by the price a row shows and by its visibility, as it is by the
     * units in stock. A product without a price is last either way, and zero is no price (decision of 2026-12-19).
     */
    public function test_the_list_is_sorted_by_the_shown_price_and_by_visibility(): void
    {
        $cheap = $this->product('Cheap laptop', ['status' => 'published', 'is_active' => false]);
        // The price shown is the main configuration's, whatever the others cost.
        $cheap->variants()->create($this->offer(['price' => 500]));
        $cheap->variants()->create($this->offer(['price' => 90000, 'is_default' => false, 'sku' => 'CHEAP-OTHER']));
        $dear = $this->product('Dear laptop', ['status' => 'published']);
        $dear->variants()->create($this->offer(['price' => 20000]));
        $middle = $this->product('Middle laptop');
        $middle->variants()->create($this->offer(['price' => 7000]));
        $unpriced = $this->product('Unpriced laptop', ['status' => 'archived']);
        $unpriced->variants()->create($this->offer(['price' => null]));
        $zero = $this->product('Zero-priced laptop', ['status' => 'published']);
        $zero->variants()->create($this->offer(['price' => 0]));

        $list = Livewire::test(ListProducts::class);
        $list->sortTable('defaultVariant.price')->assertCanSeeTableRecords([$cheap, $middle, $dear, $unpriced, $zero], inOrder: true);
        $list->sortTable('defaultVariant.price', 'desc')->assertCanSeeTableRecords([$dear, $middle, $cheap, $zero, $unpriced], inOrder: true);
        // On the site, on sale without a price, taken off sale, then the cards not published.
        $list->sortTable('visibility')->assertCanSeeTableRecords([$dear, $zero, $cheap, $unpriced, $middle], inOrder: true);
        $list->sortTable('visibility', 'desc')->assertCanSeeTableRecords([$middle, $unpriced, $cheap, $zero, $dear], inOrder: true);
    }

    /**
     * Decision of 2026-11-30: the list of products is searched by what names a product - its name,
     * model, brand and codes. The description is prose and names everything around the product: a
     * monitor whose text mentions a graphics card maker came up for that maker's name.
     */
    public function test_search_looks_at_what_names_a_product_and_not_at_its_description(): void
    {
        $processor = $this->product('AMD Ryzen 5 5600');
        $laptop = $this->product('ThinkPad T14 Gen 3', ['model' => 'T14 G3 AMD']);
        $monitor = $this->product('AOC 24G2', ['description' => 'Smooth picture with AMD FreeSync Premium.']);

        Livewire::test(ListProducts::class)
            ->searchTable('amd')
            ->assertCanSeeTableRecords([$processor, $laptop])
            ->assertCanNotSeeTableRecords([$monitor]);
    }

    private function product(string $title, array $overrides = []): Product
    {
        return Product::create([
            'title' => $title,
            'category_id' => Category::where('slug', 'laptops')->value('id'),
            'product_type' => 'laptop', 'status' => 'draft', 'is_active' => true,
            ...$overrides,
        ]);
    }

    private function offer(array $overrides = []): array
    {
        return [
            'condition' => 'new', 'currency' => 'CZK', 'quantity' => 0,
            'stock_status' => 'unknown', 'is_default' => true, 'is_active' => true,
            ...$overrides,
        ];
    }
}
