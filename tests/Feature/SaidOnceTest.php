<?php

namespace Tests\Feature;

use App\Models\AttributeDefinition;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Catalog\CardHighlights;
use App\Services\Catalog\SaidOnce;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Decision of 2026-12-18: a fact is said once on a page of the storefront. The shop keeps the brand, the model, the
 * codes, the colour and the condition in columns and shows them from there; the same words written as characteristics
 * are not listed again. A value that differs from its column stays.
 */
class SaidOnceTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_page_does_not_list_as_characteristics_what_it_says_from_the_columns(): void
    {
        $product = $this->product(['brand' => 'western digital', 'model_number' => 'SN740-512', 'interface' => 'PCIe 4.0'], ['model' => 'SN740 512']);
        $this->offer($product, ['sku' => 'WD-0001', 'mpn' => 'SDDPTQD-512G-1012', 'gtin' => '0199275970931', 'color' => 'Black', 'condition' => 'used'], [
            'manufacturer_part_number' => 'sddptqd 512g 1012', 'upc' => '199275970931', 'ean' => '4711387862995', 'color' => 'black', 'product_code' => 'WD-0001', 'capacity' => '512 GB',
        ]);

        $page = $this->page($product);

        // Another EAN is another fact; a spelling of the brand is the brand, a UPC is a GTIN without its zeros.
        $this->assertSame(['capacity', 'ean', 'interface'], $this->listed($page));
        // The page still has them all, for whoever reads the data and not the page.
        $this->assertContains('manufacturer_part_number', array_column($page['variants'][0]['attributes'], 'key'));
        $this->assertSame(['model' => 'SN740 512', 'mpn' => 'SDDPTQD-512G-1012', 'gtin' => '0199275970931'], $page['variants'][0]['codes']);
        // The card has four lines, and none goes to what stands above its title.
        $this->assertSame(['capacity', 'ean', 'interface'], $this->sorted(array_column($this->card($product)['attributes'], 'key')));
        $this->assertSame(['capacity', 'ean', 'interface'], $this->sorted(array_column($this->home($product)['attributes'], 'key')));
    }

    public function test_the_comparison_follows_the_offer_shown(): void
    {
        $product = $this->product(['color' => 'Silver', 'mpn' => 'AAA-1111']);
        $silver = $this->offer($product, ['mpn' => 'AAA-1111', 'color' => 'silver', 'price' => 100]);
        // The offer's own characteristic stands in place of the product's.
        $grey = $this->offer($product, ['mpn' => 'BBB-2222', 'color' => 'Grey', 'price' => 200], ['mpn' => 'BBB 2222']);
        $nameless = $this->offer($product, ['price' => 300]);

        $page = $this->page($product);
        $said = array_column($page['variants'], 'said', 'id');

        $this->assertSame(['color', 'mpn'], $this->sorted($said[$silver->id]));
        // A silver characteristic beside a grey offer says otherwise, and somebody should see it.
        $this->assertSame(['mpn'], $said[$grey->id]);
        $this->assertSame([], $said[$nameless->id]);
    }

    public function test_equal_codes_are_listed_once_under_the_more_exact_name(): void
    {
        $product = $this->product([], ['model' => 'MZ-V9P2T0BW']);
        $codes = fn (array $columns): array => SaidOnce::codes($product, $this->offer($product, $columns));

        $this->assertSame(['model' => null, 'mpn' => 'MZ-V9P2T0BW', 'gtin' => '8806094215045'], $codes(['mpn' => 'MZ-V9P2T0BW', 'gtin' => '8806094215045']));
        // The SKU stands beside the price.
        $this->assertSame(['model' => null, 'mpn' => null, 'gtin' => null], $codes(['sku' => 'mz-v9p2t0bw', 'mpn' => 'MZ V9P2T0BW']));
        $this->assertSame(['model' => 'MZ-V9P2T0BW', 'mpn' => 'OTHER-1', 'gtin' => null], $codes(['sku' => 'S-1', 'mpn' => 'OTHER-1']));
        // Too short to be told apart from a number of anything.
        $product->model = '5';
        $this->assertSame(['model' => '5', 'mpn' => '5', 'gtin' => null], $codes(['mpn' => '5']));
    }

    public function test_a_number_or_a_word_that_happens_to_equal_a_column_stays(): void
    {
        $product = $this->product(['ports' => '5', 'read_speed' => '5000', 'led_color' => 'Black', 'memory_brand' => 'Western Digital'], ['model' => '5']);
        $this->offer($product, ['sku' => '5000', 'color' => 'Black']);

        $this->assertSame(['led_color', 'memory_brand', 'ports', 'read_speed'], $this->listed($this->page($product)));
    }

    public function test_the_model_with_its_maker_and_a_short_number_under_its_columns_name_are_said(): void
    {
        $product = $this->product(['cpu' => 'Western Digital Core i5-10600T', 'gpu' => 'Western Digital UHD 630', 'sku' => '2614', 'slots' => '2614'], ['model' => 'Core i5-10600T']);
        $this->offer($product, ['sku' => '2614']);

        $this->assertSame(['gpu', 'slots'], $this->listed($this->page($product)));
    }

    public function test_the_condition_is_never_listed_and_a_missing_column_hides_nothing(): void
    {
        // Written past the model, as rows of the time before the rule are.
        $product = $this->product(['brand' => 'Samsung', 'ean' => '4711387862995', 'color' => 'Black'], ['brand_id' => null]);
        $offer = $this->offer($product, ['condition' => 'used']);
        DB::table('attribute_values')->insert(['product_variant_id' => $offer->id, 'attribute_definition_id' => $this->definition('condition')->id,
            'value' => 'New', 'normalized_value' => 'new']);

        $this->assertSame(['brand', 'color', 'ean'], $this->listed($this->page($product)));
    }

    public function test_the_preview_of_a_link_names_what_the_card_shows_and_the_search_engine_keeps_the_codes(): void
    {
        $product = $this->product(['brand' => 'WD', 'capacity' => '512 GB']);
        $this->offer($product, ['mpn' => 'SDDPTQD-512G-1012', 'gtin' => '0199275970931', 'price' => 990], ['mpn' => 'SDDPTQD-512G-1012']);

        $head = $this->get('/products/'.$product->slug)->assertOk()->viewData('head');

        $this->assertStringContainsString('512 GB', $head['description']);
        $this->assertStringNotContainsString('SDDPTQD', $head['description']);
        $stated = json_encode($head['schema'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('"brand":{"@type":"Brand","name":"Western Digital"}', $stated);
        $this->assertStringContainsString('SDDPTQD-512G-1012', $stated);
        $this->assertStringContainsString('0199275970931', $stated);
    }

    public function test_the_chooser_of_a_cards_lines_is_not_offered_what_the_card_says_already(): void
    {
        $product = $this->product(['brand' => 'WD', 'capacity' => '512 GB']);
        $this->offer($product, ['mpn' => 'SDDPTQD-512G-1012', 'is_default' => true], ['mpn' => 'SDDPTQD-512G-1012', 'interface' => 'PCIe 4.0']);

        $rows = (fn (): array => $this->rows($product->fresh()))->call(app(CardHighlights::class));

        $this->assertSame(['capacity', 'interface'], $this->sorted(array_column($rows, 'key')));
    }

    /** @param array<string, string> $characteristics the product's own */
    private function product(array $characteristics, array $overrides = []): Product
    {
        $brand = Brand::query()->firstOrCreate(['slug' => 'western-digital'], ['name' => 'Western Digital', 'aliases' => ['WD']]);
        $product = Product::query()->create(['title' => 'A drive', 'slug' => 'a-drive', 'product_type' => 'component', 'status' => 'published',
            'is_active' => true, 'published_at' => now(), 'category_id' => Category::query()->where('slug', 'components')->value('id'), 'brand_id' => $brand->id, ...$overrides]);
        foreach ($characteristics as $key => $value) {
            $product->attributes()->create(['attribute_definition_id' => $this->definition($key)->id, 'value' => $value]);
        }

        return $product;
    }

    /** @param array<string, string> $characteristics the offer's own */
    private function offer(Product $product, array $columns, array $characteristics = []): ProductVariant
    {
        $offer = $product->variants()->create(['quantity' => ($columns['stock_status'] ?? 'in_stock') === 'in_stock' ? 1 : 0, 'price' => 100, 'currency' => 'CZK', 'condition' => 'new', 'stock_status' => 'in_stock', 'is_active' => true, ...$columns]);
        foreach ($characteristics as $key => $value) {
            $offer->attributes()->create(['attribute_definition_id' => $this->definition($key)->id, 'value' => $value]);
        }

        return $offer;
    }

    private function definition(string $key): AttributeDefinition
    {
        return AttributeDefinition::query()->firstOrCreate(['key' => $key], ['label' => $key, 'data_type' => 'text']);
    }

    /** @return array<string, mixed> */
    private function page(Product $product): array
    {
        return $this->get('/products/'.$product->slug)->assertOk()->viewData('page')['props']['product'];
    }

    /** @return list<string> the characteristics the page lists with its first offer chosen, as Show.vue puts them together */
    private function listed(array $page): array
    {
        $offer = $page['variants'][0];
        $keys = array_unique([...array_column($page['attributes'], 'key'), ...array_column($offer['attributes'], 'key')]);

        return $this->sorted(array_diff($keys, $offer['said']));
    }

    /** @return array<string, mixed> */
    private function card(Product $product): array
    {
        return collect($this->get('/catalog')->assertOk()->viewData('page')['props']['products']['data'])->firstWhere('id', $product->id);
    }

    /** @return array<string, mixed> the product's card on the start page */
    private function home(Product $product): array
    {
        return collect($this->get('/')->assertOk()->viewData('page')['props']['arrivals'])->firstWhere('id', $product->id);
    }

    /** @return list<string> */
    private function sorted(array $keys): array
    {
        sort($keys);

        return array_values($keys);
    }
}
