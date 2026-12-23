<?php

namespace Tests\Feature;

use App\Ai\Tools\SearchCatalog;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Services\Catalog\PlainColour;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Tools\Request as ToolRequest;
use Tests\TestCase;

/**
 * The storefront's filter lists plain colours, whatever words the maker uses (decision of 2026-12-22): it had a row for
 * «Luna Grey», another for «Cosmos Gray» and a third for a sentence about a logo.
 */
class PlainColourFilterTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    public function test_the_filter_lists_plain_colours_and_finds_every_colour_written_under_them(): void
    {
        $luna = $this->product('Luna Grey');
        $cosmos = $this->product('Cosmos Gray');
        $viper = $this->product('Matte black with red Viper logo and silver nameplate');
        $both = $this->product('White and black');
        $this->product(null);

        $page = $this->catalog();
        $this->assertSame([['Black', 2], ['Gray', 2], ['White', 1]], $this->colours($page));
        $black = $this->colourOptions($page)['Black'];
        $this->assertSame(['cs' => 'Černá', 'uk' => 'Чорний', 'ru' => 'Чёрный'], $black['translations']);
        $this->assertSame('#17181c', $black['dot']);

        $grey = $this->catalog(['colors' => ['Gray']]);
        $this->assertEqualsCanonicalizing([$luna->id, $cosmos->id], $this->found($grey));
        // The product's page keeps the maker's words.
        $this->assertSame('Luna Grey', $this->get(route('products.show', $luna))->assertOk()->viewData('page')['props']['product']['variants'][0]['color']);

        $black = $this->catalog(['colors' => ['Black']]);
        $this->assertEqualsCanonicalizing([$viper->id, $both->id], $this->found($black));
        // Ticked beside «Black», «White» adds nobody new: its product is black too; «Gray» adds two.
        $this->assertSame([['Black', 5], ['Gray', 4], ['White', 2]], $this->colours($black));
        $two = $this->catalog(['colors' => ['Black', 'White']]);
        $this->assertEqualsCanonicalizing([$viper->id, $both->id], $this->found($two));
        $this->assertSame([['Black', 1], ['Gray', 4], ['White', 2]], $this->colours($two));
    }

    public function test_an_address_with_the_makers_colour_ticks_the_plain_one(): void
    {
        $luna = $this->product('Luna Grey');
        $this->product('Black');

        $page = $this->catalog(['colors' => ['Luna Grey', 'Cosmos Gray']]);

        $this->assertSame(['Gray'], $page['filters']['colors']);
        $this->assertSame([$luna->id], $this->found($page));
    }

    public function test_a_colour_no_word_of_which_is_known_stays_a_row_with_the_cards_own_translations(): void
    {
        $aurora = $this->product('Aurora');
        $aurora->variants()->sole()->update(['translations' => ['cs' => ['color' => 'Polární záře'], 'uk' => ['color' => 'Полярне сяйво']]]);
        $this->product('White');

        $page = $this->catalog();
        $this->assertSame([['White', 1], ['Aurora', 1]], $this->colours($page));
        $option = $this->colourOptions($page)['Aurora'];
        $this->assertSame(['cs' => 'Polární záře', 'uk' => 'Полярне сяйво'], $option['translations']);
        $this->assertArrayNotHasKey('dot', $option);
        $this->assertSame([$aurora->id], $this->found($this->catalog(['colors' => ['Aurora']])));
    }

    /** Twelve products with twelve names of black and grey were a list of the products themselves, so the filter was not shown. */
    public function test_a_category_where_every_product_names_its_colour_its_own_way_has_the_filter(): void
    {
        foreach (['Raven Black', 'Indie Black', 'Core Black', 'Jet Black', 'Matte black', 'Deep black', 'Luna Grey', 'Cosmos Gray',
            'Steel Gray', 'Arctic Grey', 'Iron Grey', 'Space Gray'] as $colour) {
            $this->product($colour);
        }

        $this->assertSame([['Black', 6], ['Gray', 6]], $this->colours($this->catalog(['category' => 'laptops'])));
    }

    /** One product in every colour: a dozen plain colours are a list to choose from, however few products there are. */
    public function test_a_few_products_in_many_plain_colours_have_the_filter(): void
    {
        $product = $this->product('Black');
        foreach (array_slice(PlainColour::order(), 1) as $colour) {
            $product->variants()->create(['quantity' => 1, 'color' => $colour, 'price' => 100, 'currency' => 'CZK', 'stock_status' => 'in_stock', 'condition' => 'new', 'is_active' => true]);
        }
        $this->product('White');

        $this->assertSame(PlainColour::order(), array_column($this->colours($this->catalog(['category' => 'laptops'])), 0));
    }

    /** More colours than one compound select takes, each on a configuration of its own. */
    public function test_a_shop_with_hundreds_of_written_colours_still_counts_them(): void
    {
        $product = $this->product('Black');
        $now = now();
        $product->variants()->getQuery()->insert(array_map(fn (int $number): array => ['product_id' => $product->id, 'fingerprint' => "shade-{$number}", 'color' => "Shade {$number} grey",
            'price' => 100, 'currency' => 'CZK', 'quantity' => 1, 'stock_status' => 'in_stock', 'condition' => 'new', 'is_active' => true, 'is_default' => false,
            'created_at' => $now, 'updated_at' => $now], range(1, 700)));
        $this->product('White');

        $this->assertSame([['Black', 1], ['Gray', 1], ['White', 1]], $this->colours($this->catalog()));
        $this->assertSame([$product->id], $this->found($this->catalog(['colors' => ['Gray']])));
    }

    public function test_the_chat_finds_by_a_plain_colour_in_any_language_and_by_the_makers_name(): void
    {
        $luna = $this->product('Luna Grey');
        $cosmos = $this->product('Cosmos Gray');
        $this->product('Obsidian');
        $search = fn (string $color): array => array_column(json_decode((string) (new SearchCatalog(null))
            ->handle(new ToolRequest(['query' => 'laptop', 'color' => $color])), true)['products'], 'id');

        $this->assertEqualsCanonicalizing([$luna->id, $cosmos->id], $search('gray'));
        $this->assertEqualsCanonicalizing([$luna->id, $cosmos->id], $search('серый'));
        $this->assertSame([$luna->id], $search('Luna Grey'));
        $this->assertCount(1, $search('чёрный'));
    }

    private function product(?string $colour): Product
    {
        $number = ++$this->sequence;
        $category = Category::query()->firstOrCreate(['slug' => 'laptops'], ['name' => 'Laptops', 'is_active' => true]);
        $brand = Brand::query()->firstOrCreate(['slug' => 'acme'], ['name' => 'Acme']);
        $product = Product::query()->create(['title' => "Acme laptop {$number}", 'slug' => "acme-laptop-{$number}", 'product_type' => 'laptop',
            'status' => 'published', 'is_active' => true, 'published_at' => now(), 'category_id' => $category->id, 'brand_id' => $brand->id]);
        $product->variants()->create(['quantity' => 1, 'color' => $colour, 'price' => 100, 'currency' => 'CZK', 'stock_status' => 'in_stock', 'condition' => 'new',
            'is_active' => true, 'is_default' => true]);

        return $product;
    }

    /** @return array<string, mixed> */
    private function catalog(array $filters = []): array
    {
        return $this->followingRedirects()->get('/catalog?'.http_build_query($filters))->assertOk()->viewData('page')['props'];
    }

    /** @return list<int> */
    private function found(array $page): array
    {
        return array_column($page['products']['data'], 'id');
    }

    /** @return array<string, array<string, mixed>> */
    private function colourOptions(array $page): array
    {
        return array_column(collect($page['facets']['columns'])->firstWhere('key', 'colors')['options'] ?? [], null, 'value');
    }

    /** @return list<array{string, int}> */
    private function colours(array $page): array
    {
        return array_map(fn (array $option): array => [$option['value'], $option['count']], array_values($this->colourOptions($page)));
    }
}
