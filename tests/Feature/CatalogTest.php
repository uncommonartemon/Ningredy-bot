<?php

namespace Tests\Feature;

use App\Models\AttributeDefinition;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_returns_only_visible_products(): void
    {
        $category = Category::query()->where('slug', 'laptops')->firstOrFail();

        $visible = $this->product($category, ['title' => 'Visible laptop']);
        $this->product($category, ['title' => 'Hidden laptop', 'is_active' => false]);

        $this->get('/catalog')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Catalog/Index')
            ->where('products.total', 1)
            ->where('products.data.0.id', $visible->id)
            ->where('products.data.0.category.name', 'Laptops')
            ->where('products.data.0.category.translations.cs', 'Notebooky')
            ->where('products.data.0.category.translations.uk', 'Ноутбуки')
            ->where('products.data.0.category.translations.en', 'Laptops')
            ->has('facets.tiles')
            ->has('facets.columns'));
        // The category's page names it in every shop language, from its path.
        $this->get('/catalog?category=laptops')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('products.total', 1)
            ->where('facets.trail.0.name', 'Laptops')
            ->where('facets.trail.0.translations.cs', 'Notebooky'));
    }

    public function test_catalog_filters_by_category_brand_and_cpu(): void
    {
        $laptops = Category::query()->where('slug', 'laptops')->firstOrFail();
        $computers = Category::query()->where('slug', 'computers')->firstOrFail();

        $match = $this->product($laptops, ['title' => 'Lenovo Ryzen', 'brand' => 'Lenovo']);
        $cpu = AttributeDefinition::query()->where('key', 'cpu')->firstOrFail();
        $match->defaultVariant()->firstOrFail()->attributes()->create([
            'attribute_definition_id' => $cpu->id,
            'value' => 'AMD Ryzen 7',
            'normalized_value' => 'amd ryzen 7',
        ]);
        $this->product($computers, ['title' => 'ASUS Intel', 'brand' => 'ASUS']);

        $this->get('/catalog?category=laptops&brands[]=Lenovo&attributes[cpu][]=amd%20ryzen%207')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('products.total', 1)
                ->where('products.data.0.id', $match->id));
    }

    public function test_visible_product_has_a_details_page_with_local_media(): void
    {
        $category = Category::query()->where('slug', 'laptops')->firstOrFail();
        $product = $this->product($category, ['title' => 'Detailed laptop']);
        $product->media()->create([
            'type' => 'image',
            'disk' => 'public',
            'path' => "products/{$product->id}/primary.webp",
            'url' => '/storage/placeholder.webp',
            'is_primary' => true,
        ]);

        $this->get(route('products.show', $product))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Products/Show')
            ->where('product.id', $product->id)
            ->where('product.category.name', 'Laptops')
            ->where('product.category.translations.cs', 'Notebooky')
            ->where('product.category.translations.uk', 'Ноутбуки')
            ->where('product.media.0.url', "/storage/products/{$product->id}/primary.webp")
            ->has('product.variants', 1));
    }

    public function test_hidden_product_details_return_not_found(): void
    {
        $category = Category::query()->where('slug', 'laptops')->firstOrFail();
        $product = $this->product($category, ['is_active' => false]);

        $this->get(route('products.show', $product))->assertNotFound();
    }

    public function test_filtered_card_and_its_link_use_the_matching_variant_price_specs_and_photo(): void
    {
        $product = $this->product(Category::where('slug', 'laptops')->firstOrFail());
        $default = $product->defaultVariant()->firstOrFail();
        $default->update(['color' => 'Black', 'price' => 1000]);
        $selected = $product->variants()->create(['quantity' => 1, 'color' => 'Silver', 'price' => 2000,
            'stock_status' => 'in_stock', 'is_default' => false, 'is_active' => true]);
        $cpu = AttributeDefinition::where('key', 'cpu')->firstOrFail();
        $default->attributes()->create(['attribute_definition_id' => $cpu->id, 'value' => 'Old CPU', 'normalized_value' => 'old cpu']);
        $selected->attributes()->create(['attribute_definition_id' => $cpu->id, 'value' => 'New CPU', 'normalized_value' => 'new cpu']);
        foreach ([$default, $selected] as $variant) {
            $product->media()->create(['type' => 'image', 'product_variant_id' => $variant->id,
                'disk' => 'public', 'path' => 'products/'.$variant->id.'.jpg', 'verification_status' => 'manual', 'is_primary' => true]);
        }
        $this->get('/catalog?colors[]=Silver')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('products.total', 1)
            ->where('products.data.0.variant_id', $selected->id)
            ->where('products.data.0.price', 2000)
            ->where('products.data.0.image', '/storage/products/'.$selected->id.'.jpg')
            ->where('products.data.0.attributes.0.value', 'New CPU')
            ->where('products.data.0.url', '/products/'.$product->slug.'?variant='.$selected->id));
        $this->get('/products/'.$product->slug.'?variant='.$selected->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('product.selected_variant_id', $selected->id));
        $this->get('/products/'.$product->slug.'?variant=999999')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('product.selected_variant_id', null));
    }

    public function test_zero_maximum_price_is_a_real_filter(): void
    {
        $category = Category::where('slug', 'laptops')->firstOrFail();
        // Zero is no price (decision of 2026-12-19): the free item is not on the site.
        $free = $this->product($category, ['title' => 'Free item']);
        $free->defaultVariant()->update(['price' => 0]);
        $paid = $this->product($category, ['title' => 'Paid item']);
        // A maximum of zero still filters: nothing the site shows costs nothing.
        $this->get('/catalog?max_price=0')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('products.total', 0));
        $this->get('/catalog')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('products.total', 1)->where('products.data.0.id', $paid->id));
    }

    public function test_inherited_attributes_remain_visible_with_variant_overrides_and_units(): void
    {
        $product = $this->product(Category::where('slug', 'laptops')->firstOrFail(), [
            'translations' => ['cs' => ['title' => 'Notebook', 'description' => 'Popis']],
        ]);
        $cpu = AttributeDefinition::where('key', 'cpu')->firstOrFail();
        $ram = AttributeDefinition::where('key', 'ram')->firstOrFail();
        $product->attributes()->create(['attribute_definition_id' => $cpu->id, 'value' => 'Shared CPU']);
        $product->attributes()->create(['attribute_definition_id' => $ram->id, 'value' => '16', 'unit' => 'GB']);
        $product->defaultVariant()->firstOrFail()->attributes()->create(['attribute_definition_id' => $ram->id, 'value' => '32', 'unit' => 'GB']);
        $product->defaultVariant()->update(['translations' => ['cs' => ['title' => 'Notebook 32 GB', 'description' => 'Jiný popis']]]);
        $this->get('/catalog')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('products.data.0.attributes', 2)
            ->where('products.data.0.attributes.0.value', 'Shared CPU')
            ->where('products.data.0.attributes.1.value', '32')
            ->where('products.data.0.attributes.1.unit', 'GB')
            // The configuration's own name wins; a card carries the name only, the description
            // stays on the product's page (decision of 2026-12-05).
            ->where('products.data.0.translations.cs.title', 'Notebook 32 GB')
            ->missing('products.data.0.translations.cs.description'));
    }

    /**
     * Decision of 2026-12-05: «by name» ordered the names the bot stored, while a visitor reads the
     * names translated into the visitor's language; the list looked shuffled. The page says its language in
     * a cookie and the list is ordered by the names it shows, the stored one where none is translated.
     */
    public function test_ordering_by_name_follows_the_names_in_the_visitors_language(): void
    {
        $category = Category::where('slug', 'laptops')->firstOrFail();
        $alpha = $this->product($category, ['title' => 'Alpha laptop', 'translations' => ['cs' => ['title' => 'Notebook Alpha'], 'uk' => ['title' => 'Ноутбук Alpha']]]);
        $beta = $this->product($category, ['title' => 'Beta laptop', 'translations' => ['cs' => ['title' => 'Herní Beta'], 'uk' => ['title' => 'Ігровий Beta']]]);
        $gamma = $this->product($category, ['title' => 'Gamma laptop']);
        $order = fn (?string $locale): array => collect(($locale ? $this->withUnencryptedCookie('catalog_locale', $locale) : $this)
            ->get('/catalog?sort=title')->assertOk()->viewData('page')['props']['products']['data'])->pluck('id')->all();

        // Czech: «Gamma laptop» (untranslated) < «Herní Beta» < «Notebook Alpha».
        $this->assertSame([$gamma->id, $beta->id, $alpha->id], $order('cs'));
        // Ukrainian, by its own alphabet: Cyrillic first, «Ігровий» before «Ноутбук» (by the codes
        // of the letters «І» came after every other), then the Latin name.
        $this->assertSame([$beta->id, $alpha->id, $gamma->id], $order('uk'));
        // No cookie, or a language the shop does not offer: the shop's main language.
        $this->assertSame($order('cs'), $order(null));
        $this->assertSame($order('cs'), $order('xx'));

        // A name not translated into the visitor's language is shown in the shop's main one, and
        // ordered by it: «Herní Delta» after «Gamma laptop», where the stored «Able laptop» would not be.
        $delta = $this->product($category, ['title' => 'Able laptop', 'translations' => ['cs' => ['title' => 'Herní Delta']]]);
        $this->assertSame([$beta->id, $alpha->id, $gamma->id, $delta->id], $order('uk'));
    }

    public function test_price_sort_orders_the_prices_shown_on_cards_and_ignores_inactive_variants(): void
    {
        $category = Category::where('slug', 'laptops')->firstOrFail();
        $first = $this->product($category, ['title' => 'Many configurations']);
        $first->defaultVariant()->update(['price' => 3000]);
        $cheap = $first->variants()->create(['quantity' => 1, 'price' => 500, 'is_active' => true, 'is_default' => false]);
        $first->variants()->create(['price' => 1, 'is_active' => false]);
        $middle = $this->product($category, ['title' => 'Single configuration']);
        $this->get('/catalog?sort=price_asc')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('products.data.0.id', $first->id)->where('products.data.0.variant_id', $cheap->id)
            ->where('products.data.0.price', 500)->where('products.data.1.id', $middle->id)
            ->where('products.data.1.price', 1000));
        // Both ways by the price the card shows, its cheapest offer (decision of 2026-12-14): the dearest card comes
        // first, not the product with the dearest configuration behind a cheaper card.
        $this->get('/catalog?sort=price_desc')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('products.data.0.id', $middle->id)->where('products.data.0.price', 1000)
            ->where('products.data.1.id', $first->id)->where('products.data.1.price', 500)
            ->where('products.data.1.price_from', true));
    }

    public function test_the_product_page_offers_the_nearest_in_price_of_its_kind_that_can_be_bought(): void
    {
        $category = Category::query()->where('slug', 'laptops')->firstOrFail();
        $under = Category::query()->create(['name' => 'Gaming laptops', 'slug' => 'gaming-laptops', 'parent_id' => $category->id, 'is_active' => true]);
        $elsewhere = Category::query()->where('slug', 'ssd')->firstOrFail();
        $priced = function (Category $kind, string $title, int $price, array $attributes = [], array $offer = []): Product {
            $product = $this->product($kind, ['title' => $title, ...$attributes]);
            $product->variants()->firstOrFail()->update(['price' => $price, ...$offer]);

            return $product->refresh();
        };
        $shown = $priced($category, 'Shown', 1000);
        $far = $priced($category, 'Far', 9000);
        $dearer = $priced($category, 'Dearer', 1300);
        $nearest = $priced($under, 'Nearest, in a kind under it', 950);
        $cheaper = $priced($category, 'Cheaper', 800);
        // The ordinary price decides, the cheapest offer first; the dearer offer of the same product does not bring it nearer.
        $two = $priced($category, 'Two offers', 1000);
        $two->variants()->create(['quantity' => 1, 'fingerprint' => fake()->unique()->sha1(), 'condition' => 'used', 'price' => 400, 'currency' => 'CZK', 'stock_status' => 'in_stock', 'is_active' => true]);
        // None of these is on offer: another kind, taken off sale, without a price, without units, sold out and shown on purpose.
        $priced($elsewhere, 'Another kind', 1000);
        $priced($category, 'Off sale', 1000, ['is_active' => false]);
        $priced($category, 'No price', 0);
        $priced($category, 'No units', 1000, [], ['quantity' => 0]);
        $priced($category, 'Sold out on show', 1000, ['show_sold_out' => true], ['quantity' => 0, 'stock_status' => 'out_of_stock']);

        $this->get('/products/'.$shown->slug)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('more', 4)
            ->where('more.0.id', $nearest->id)
            ->where('more.1.id', $cheaper->id)
            ->where('more.2.id', $dearer->id)
            ->where('more.3.id', $two->id)
            ->where('more.3.price', 400)
            ->where('more.3.price_from', true)
            ->where('more.0', fn ($card): bool => collect($card)->keys()->intersect(['quantity', 'purchase_price', 'supplier', 'stock_units', 'variants'])->isEmpty()));
        // The dearest one is told its own neighbours, and a kind with one product has nothing more to offer.
        $this->get('/products/'.$far->slug)->assertOk()->assertInertia(fn (Assert $page) => $page->where('more.0.id', $dearer->id));
        $this->get('/products/'.$nearest->slug)->assertOk()->assertInertia(fn (Assert $page) => $page->has('more', 0));
    }

    private function product(Category $category, array $attributes = []): Product
    {
        $brandName = $attributes['brand'] ?? 'Test brand';
        unset($attributes['brand']);
        $brand = Brand::query()->firstOrCreate(
            ['slug' => str($brandName)->slug()->toString()],
            ['name' => $brandName],
        );
        $product = Product::query()->create([
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'canonical_key' => fake()->unique()->slug(),
            'product_type' => 'laptop',
            'status' => 'published',
            'slug' => fake()->unique()->slug(),
            'title' => 'Test product',
            'is_active' => true,
            'published_at' => now(),
            ...$attributes,
        ]);

        $product->variants()->create([
            'quantity' => 1, 'fingerprint' => fake()->unique()->sha1(),
            'condition' => 'new',
            'price' => 1000,
            'currency' => 'CZK',
            'stock_status' => 'in_stock',
            'is_default' => true,
            'is_active' => true,
        ]);

        return $product->refresh();
    }
}
