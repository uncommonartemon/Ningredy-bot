<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Services\Catalog\CategoryBoard;
use App\Services\Catalog\CategoryWays;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Decision of 2026-12-23: what the shop sells stands in the header of every storefront page, by its kinds. The kinds are
 * named, not the shelves they stand on, and every entry leads to exactly what it counted.
 */
class StorefrontHeaderBoardTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    public function test_every_page_of_the_storefront_carries_the_kinds_of_goods(): void
    {
        $this->kinds();
        $product = $this->product('laptops');
        $this->product('ssd');
        $this->product('ram');

        $pages = ['/', '/catalog', '/products/'.$product->slug, '/cart', '/account/login'];
        foreach ($pages as $address) {
            $board = $this->get($address)->assertOk()->viewData('page')['props']['board'];
            $this->assertSame(['laptops', 'ssd', 'ram', 'components'], array_column($board['kinds'], 'slug'), $address);
            $this->assertSame(3, $board['products'], $address);
        }
        // An address that leads nowhere is where the way on is needed most.
        $lost = $this->get('/nothing-is-here')->assertNotFound()->viewData('page')['props']['board'];
        $this->assertSame(['laptops', 'ssd', 'ram', 'components'], array_column($lost['kinds'], 'slug'));
    }

    public function test_a_shelf_gives_way_to_its_kinds_and_stays_after_them_as_the_way_to_all_of_them(): void
    {
        $this->kinds();
        $this->product('ssd', ['price' => 1200]);
        $this->product('ssd', ['price' => 900]);
        $this->product('ram', ['price' => 1500]);
        // Off sale, without a price: not on the storefront, so not in its menu either.
        $this->product('laptops', product: ['is_active' => false]);
        $this->product('laptops', ['price' => null]);

        $board = CategoryBoard::forHeader();

        $this->assertSame(['ssd', 'ram', 'components'], array_column($board['kinds'], 'slug'));
        $this->assertSame([2, 1, 3], array_column($board['kinds'], 'count'));
        $this->assertSame([900.0, 1500.0, 900.0], array_map(fn (array $kind): float => $kind['lowest']['price'], $board['kinds']));
        $this->assertSame('SSD disky', $board['kinds'][0]['translations']['cs']);
        $this->assertSame(['ssd', 'component', 'components'], array_slice($board['kinds'][0]['icons'], -3));
    }

    public function test_a_shelf_with_one_kind_on_it_is_not_named_twice(): void
    {
        $this->kinds();
        $this->product('ssd');
        $this->product('ssd');
        $this->assertSame(['ssd'], array_column(CategoryBoard::forHeader()['kinds'], 'slug'));

        // A product that stands on the shelf itself makes it a way of its own.
        $this->product('components');
        $kinds = CategoryBoard::forHeader()['kinds'];
        $this->assertSame([['ssd', 2], ['components', 3]], array_map(fn (array $kind): array => [$kind['slug'], $kind['count']], $kinds));
    }

    public function test_every_entry_leads_to_exactly_the_products_it_counted(): void
    {
        $this->kinds();
        foreach (['ssd', 'ssd', 'ram', 'components', 'laptops', 'other-tech'] as $category) {
            $this->product($category);
        }

        $kinds = CategoryBoard::forHeader()['kinds'];
        $this->assertCount(5, $kinds);
        foreach ($kinds as $kind) {
            $total = $this->get('/catalog?'.http_build_query(['category' => $kind['slug']]))->assertOk()->viewData('page')['props']['products']['total'];
            $this->assertSame($kind['count'], $total, $kind['slug']);
        }
    }

    public function test_prices_in_two_currencies_have_no_lowest_one(): void
    {
        $this->product('laptops', ['price' => 20000, 'currency' => 'CZK']);
        $this->product('laptops', ['price' => 700, 'currency' => 'EUR']);

        $this->assertNull(CategoryBoard::forHeader()['kinds'][0]['lowest']);
    }

    public function test_a_shop_without_products_has_an_empty_menu(): void
    {
        $this->assertSame(['products' => 0, 'kinds' => []], CategoryBoard::forHeader());
        $this->get('/')->assertOk();
    }

    public function test_the_next_portion_of_the_catalog_does_not_ask_for_the_menu_again(): void
    {
        $this->product('laptops');
        $version = $this->get('/catalog')->viewData('page')['version'];

        $answer = $this->get('/catalog', ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version,
            'X-Inertia-Partial-Component' => 'Catalog/Index', 'X-Inertia-Partial-Data' => 'products,facets'])->assertOk()->json('props');

        $this->assertArrayHasKey('products', $answer);
        $this->assertArrayNotHasKey('board', $answer);
    }

    public function test_the_order_is_the_shops_own_order_of_categories(): void
    {
        $this->kinds();
        $this->product('other-tech');
        $this->product('laptops');
        Category::query()->where('slug', 'other-tech')->update(['sort_order' => -5]);

        $this->assertSame(['other-tech', 'laptops'], array_column(CategoryBoard::forHeader()['kinds'], 'slug'));
        $this->assertSame(CategoryWays::activeCategories()->whereIn('slug', ['other-tech', 'laptops'])->pluck('slug')->all(),
            array_column(CategoryBoard::forHeader()['kinds'], 'slug'));
    }

    private function kinds(): void
    {
        $components = Category::query()->where('slug', 'components')->value('id');
        foreach (['ssd' => ['SSD drives', 'SSD disky', 31], 'ram' => ['Memory', 'Operační paměti', 32]] as $slug => [$name, $czech, $order]) {
            $kind = Category::query()->updateOrCreate(['slug' => $slug], ['name' => $name, 'parent_id' => $components, 'sort_order' => $order, 'is_active' => true]);
            $kind->translations()->updateOrCreate(['locale' => 'cs'], ['name' => $czech]);
        }
    }

    /** @param  array<string, mixed>  $offer */
    private function product(string $category, array $offer = [], array $product = []): Product
    {
        $number = ++$this->sequence;
        $brand = Brand::query()->firstOrCreate(['name' => 'Board brand'], ['slug' => 'board-brand', 'is_active' => true]);
        $created = Product::query()->create([
            'category_id' => Category::query()->where('slug', $category)->value('id'), 'brand_id' => $brand->id,
            'product_type' => $category === 'laptops' ? 'laptop' : 'component', 'status' => 'published', 'is_active' => true,
            'title' => 'Board product '.$number, 'slug' => 'board-product-'.$number, 'canonical_key' => 'board-product-'.$number,
            ...$product,
        ]);
        $created->variants()->create(['sku' => 'BOARD-'.$number, 'price' => 100, 'currency' => 'CZK', 'quantity' => 3, 'is_default' => true,
            'is_active' => true, 'stock_status' => 'in_stock', ...$offer]);

        return $created;
    }
}
