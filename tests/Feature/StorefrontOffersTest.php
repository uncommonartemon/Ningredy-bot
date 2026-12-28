<?php

namespace Tests\Feature;

use App\Models\AttributeDefinition;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\CustomerGroupPrice;
use App\Models\Product;
use App\Models\ProductMedia;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Decision of 2026-12-14: a configuration is an offer - one condition, one price - and the storefront shows the offers
 * of a model, not every configuration it ever had. A sold-out offer is hidden while another of the model is on sale;
 * a model sold out in every offer is not on the site (decision of 2026-12-23), and one shown without units on purpose
 * keeps one offer, its main one. A card shows the cheapest offer that matches the filters
 * and says «from» when those offers cost differently; an offer with no photos of its own shows the model's.
 */
class StorefrontOffersTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_page_lists_the_offers_on_sale_cheapest_first_and_hides_a_sold_out_one(): void
    {
        $product = $this->product('Samsung PM9A1 512 GB');
        $older = $this->offer($product, ['price' => 200, 'stock_status' => 'unknown']);
        // The main mark was moved to a newer configuration: at one price the main one goes first, then the older.
        $main = $this->offer($product, ['price' => 200, 'is_default' => true]);
        $cheapest = $this->offer($product, ['price' => 100, 'condition' => 'used']);
        // Without a price, or at zero, a configuration is no offer (decision of 2026-12-19).
        $unpriced = $this->offer($product, ['price' => null, 'stock_status' => 'preorder']);
        $this->offer($product, ['price' => 0, 'condition' => 'used']);
        $sold = $this->offer($product, ['price' => 50, 'condition' => 'refurbished', 'stock_status' => 'out_of_stock']);
        $this->offer($product, ['price' => 10, 'is_active' => false]);

        $page = $this->page($product);
        $this->assertSame([$cheapest->id, $main->id, $older->id], array_column($page['variants'], 'id'));
        $this->assertSame([100.0, 200.0, 200.0], array_column($page['variants'], 'price'));
        // The address names the offer the page selects; a hidden one is not selected, and without one the page
        // selects the main offer itself.
        $this->assertSame($older->id, $this->page($product, $older->id)['selected_variant_id']);
        $this->assertNull($this->page($product, $sold->id)['selected_variant_id']);
        $this->assertNull($this->page($product, $unpriced->id)['selected_variant_id']);
        $this->assertNull($page['selected_variant_id']);
        // The same rule, asked of the database and of configurations already loaded.
        $this->assertSame([$older->id, $main->id, $cheapest->id],
            ProductVariant::query()->offered()->where('product_id', $product->id)->orderBy('id')->pluck('id')->all());
        $this->assertSame([$cheapest->id, $main->id, $older->id],
            ProductVariant::offeredAmong($product->variants()->get())->pluck('id')->all());
        $this->assertSame([$cheapest->id, $main->id, $older->id],
            ProductVariant::query()->offered()->cheapestFirst()->where('product_id', $product->id)->pluck('id')->all());
    }

    public function test_a_model_sold_out_in_every_offer_and_shown_on_purpose_keeps_one_its_main_one_else_its_oldest(): void
    {
        $product = $this->product('HP ProBook 450 G10');
        $oldest = $this->offer($product, ['price' => 17990, 'condition' => 'used', 'stock_status' => 'out_of_stock']);
        $main = $this->offer($product, ['price' => 21500, 'is_default' => true, 'stock_status' => 'out_of_stock']);
        $this->offer($product, ['price' => 15990, 'condition' => 'refurbished', 'stock_status' => 'out_of_stock']);

        $this->get("/products/{$product->slug}")->assertNotFound();
        $product->update(['show_sold_out' => true]);
        $this->assertSame([$main->id], array_column($this->page($product)['variants'], 'id'));
        // Its card stands for the same offer, and the model stays in the catalog as one that is not in stock.
        $card = $this->card('/catalog?stock[]=out_of_stock', $product);
        $this->assertSame([$main->id, 21500.0, false, 'out_of_stock'], [$card['variant_id'], $card['price'], $card['price_from'], $card['stock_status']]);
        // The cheaper sold-out offers are not counted under their conditions either.
        $this->assertSame(0, $this->props('/catalog?condition[]=used')['products']['total']);

        $main->update(['is_active' => false]);
        $this->assertSame([$oldest->id], array_column($this->page($product)['variants'], 'id'));
        $this->assertSame($oldest->id, $this->card('/catalog', $product)['variant_id']);
        $this->assertSame([$oldest->id], ProductVariant::offeredAmong($product->variants()->get())->pluck('id')->all());
    }

    public function test_an_offer_without_photos_of_its_own_shows_those_standing_for_the_model(): void
    {
        $product = $this->product('MSI Vector 17');
        $main = $this->offer($product, ['price' => 78000, 'is_default' => true, 'stock_status' => 'out_of_stock']);
        $openBox = $this->offer($product, ['price' => 72000, 'condition' => 'open_box']);
        $worn = $this->offer($product, ['price' => 69000, 'condition' => 'used']);
        $this->photo($product, $main, 'main.webp');
        $wornPhoto = $this->photo($product, $worn, 'worn.webp');

        // The main configuration is sold out and hidden, and still lends its photos to the offer that has none.
        $page = $this->page($product, $openBox->id);
        $this->assertSame([$worn->id, $openBox->id], array_column($page['variants'], 'id'));
        $this->assertSame([$worn->id, $main->id], array_column($page['variants'], 'media_variant_id'));
        $this->assertContains($main->id, array_column($page['media'], 'variant_id'));
        $this->assertSame("/storage/products/{$product->id}/worn.webp", $this->card('/catalog', $product)['image']);
        $this->assertSame("/storage/products/{$product->id}/main.webp", $this->card('/catalog?condition[]=open_box', $product)['image']);
        // The main one hidden, the page opens with the cheapest; its head shows that offer's photo and price.
        $this->assertSame([url("/storage/products/{$product->id}/worn.webp"), 69000.0], $this->preview($product));
        $this->assertSame([url("/storage/products/{$product->id}/main.webp"), 72000.0], $this->preview($product, $openBox->id));

        // Without the main configuration's photos, the oldest configuration with photos stands for the model.
        $product->media()->where('product_variant_id', $main->id)->delete();
        $this->assertSame([$worn->id, $worn->id], array_column($this->page($product)['variants'], 'media_variant_id'));
        $this->assertSame("/storage/products/{$product->id}/worn.webp", $this->card('/catalog?condition[]=open_box', $product)['image']);
        // Shared photos come before another offer's own.
        $this->photo($product, null, 'shared.webp');
        $this->assertSame([$worn->id, null], array_column($this->page($product)['variants'], 'media_variant_id'));
        $this->assertSame("/storage/products/{$product->id}/shared.webp", $this->card('/catalog?condition[]=open_box', $product)['image']);
        // A switched-off configuration lends its photos to nobody.
        $wornPhoto->update(['product_variant_id' => $main->id]);
        $main->update(['is_active' => false]);
        $product->media()->whereNull('product_variant_id')->delete();
        $this->assertSame([null, null], array_column($this->page($product)['variants'], 'media_variant_id'));
        $this->assertSame([], $this->page($product)['media']);
        $this->assertNull($this->card('/catalog', $product)['image']);
    }

    public function test_an_offer_of_another_colour_is_not_shown_by_the_photos_of_the_model(): void
    {
        $product = $this->product('Lenovo Yoga 7');
        $black = $this->offer($product, ['price' => 21000, 'is_default' => true, 'color' => 'Storm Grey']);
        $silver = $this->offer($product, ['price' => 20000, 'color' => 'Silver']);
        $usedSilver = $this->offer($product, ['price' => 15000, 'condition' => 'used', 'color' => ' silver ']);
        $unnamed = $this->offer($product, ['price' => 14000, 'condition' => 'used']);
        $this->photo($product, $black, 'grey.webp');

        // A photo of another colour would show the buyer an item that is not the one sold; an unnamed colour is the model's.
        $sources = fn (): array => array_column($this->page($product)['variants'], 'media_variant_id', 'id');
        $this->assertSame([$unnamed->id => $black->id, $usedSilver->id => null, $silver->id => null, $black->id => $black->id], $sources());
        $this->assertNull($this->card('/catalog?min_price=15000&max_price=20000', $product)['image']);
        // Photographed once, a colour is shown by its own photos in every offer of it, though it is not the main one's.
        $this->photo($product, $silver, 'silver.webp');
        $this->assertSame([$unnamed->id => $black->id, $usedSilver->id => $silver->id, $silver->id => $silver->id, $black->id => $black->id], $sources());
        $this->assertSame("/storage/products/{$product->id}/silver.webp", $this->card('/catalog?min_price=15000&max_price=20000', $product)['image']);
    }

    public function test_an_offer_with_photos_of_its_own_keeps_them(): void
    {
        $product = $this->product('Kingston Fury 16 GB');
        $main = $this->offer($product, ['price' => 890, 'is_default' => true]);
        $used = $this->offer($product, ['price' => 690, 'condition' => 'used']);
        $this->photo($product, null, 'shared.webp');
        $this->photo($product, $main, 'main.webp');
        $this->photo($product, $used, 'scratch.webp');

        $page = $this->page($product);
        $this->assertSame([$used->id, $main->id], array_column($page['variants'], 'media_variant_id'));
        $this->assertSame("/storage/products/{$product->id}/scratch.webp", $this->card('/catalog', $product)['image']);
        $this->assertSame("/storage/products/{$product->id}/main.webp", $this->card('/catalog?condition[]=new', $product)['image']);
        // The head speaks of the offer the page opens with: the main one, though another costs less, or the requested one.
        $this->assertSame([url("/storage/products/{$product->id}/main.webp"), 890.0], $this->preview($product));
        $this->assertSame([url("/storage/products/{$product->id}/scratch.webp"), 690.0], $this->preview($product, $used->id));
    }

    public function test_a_card_shows_the_cheapest_matching_offer_and_says_from_when_those_cost_differently(): void
    {
        $product = $this->product('Samsung PM9A1');
        $main = $this->offer($product, ['price' => 1890, 'is_default' => true]);
        $openBox = $this->offer($product, ['price' => 1690, 'condition' => 'open_box']);
        $used = $this->offer($product, ['price' => 1290, 'condition' => 'used']);
        $worn = $this->offer($product, ['price' => 990, 'condition' => 'used']);
        $this->offer($product, ['price' => 490, 'condition' => 'refurbished', 'stock_status' => 'out_of_stock']);
        $single = $this->product('Kioxia XG6');
        $this->offer($single, ['price' => 1490, 'is_default' => true]);
        $twins = $this->product('Two at one price');
        $this->offer($twins, ['price' => 1590, 'is_default' => true]);
        $this->offer($twins, ['price' => 1590, 'condition' => 'used']);
        $offer = fn (string $address, ?Product $of = null): array => array_intersect_key($this->card($address, $of ?? $product),
            array_flip(['variant_id', 'url', 'price', 'price_from', 'condition']));

        $this->assertSame(['variant_id' => $worn->id, 'url' => "/products/{$product->slug}?variant={$worn->id}", 'condition' => 'used',
            'price' => 990.0, 'price_from' => true], $offer('/catalog'));
        $this->assertFalse($offer('/catalog', $single)['price_from']);
        $this->assertFalse($offer('/catalog', $twins)['price_from']);
        // A filter narrows the offers a card speaks for: the cheapest that matches, «from» only among those.
        $this->assertSame([$worn->id, 990.0, true], array_values(array_intersect_key($offer('/catalog?condition[]=used'), array_flip(['variant_id', 'price', 'price_from']))));
        $this->assertSame([$main->id, 1890.0, false], array_values(array_intersect_key($offer('/catalog?condition[]=new'), array_flip(['variant_id', 'price', 'price_from']))));
        $this->assertSame([$used->id, 1290.0, true], array_values(array_intersect_key($offer('/catalog?min_price=1000&max_price=1700'), array_flip(['variant_id', 'price', 'price_from']))));
        $this->assertSame([$openBox->id, 1690.0, false], array_values(array_intersect_key($offer('/catalog?min_price=1500&max_price=1700'), array_flip(['variant_id', 'price', 'price_from']))));

        // Sorted by price either way, the list follows the prices its cards show.
        $order = fn (string $sort): array => array_column($this->props("/catalog?sort={$sort}")['products']['data'], 'price');
        $this->assertSame([990.0, 1490.0, 1590.0], $order('price_asc'));
        $this->assertSame([1590.0, 1490.0, 990.0], $order('price_desc'));
        $this->assertSame([1290.0, 1490.0, 1590.0], array_column($this->props('/catalog?sort=price_asc&min_price=1000')['products']['data'], 'price'));
        $this->assertSame([1590.0, 1490.0, 1290.0], array_column($this->props('/catalog?sort=price_desc&min_price=1000')['products']['data'], 'price'));
    }

    public function test_a_customer_of_a_group_sees_the_groups_price_of_the_offer_chosen_by_ordinary_prices(): void
    {
        $product = $this->product('Priced for a group');
        $cheaper = $this->offer($product, ['price' => 1000, 'condition' => 'used']);
        $dearer = $this->offer($product, ['price' => 1200, 'is_default' => true]);
        $group = CustomerGroup::query()->create(['name' => 'Wholesale']);
        $customer = Customer::query()->create(['customer_group_id' => $group->id, 'name' => 'Partner',
            'email' => 'partner@example.test', 'password' => 'partner-password']);
        // The group's prices turn the order round; the card, its «from» and the sorting stay with the ordinary prices,
        // as the filters do.
        CustomerGroupPrice::query()->create(['customer_group_id' => $group->id, 'product_variant_id' => $cheaper->id, 'price' => 900]);
        CustomerGroupPrice::query()->create(['customer_group_id' => $group->id, 'product_variant_id' => $dearer->id, 'price' => 800]);
        $this->actingAs($customer, 'customer');
        $this->app->forgetScopedInstances();

        $card = $this->card('/catalog', $product);
        $this->assertSame([$cheaper->id, 900.0, 1000.0, true, true],
            [$card['variant_id'], $card['price'], $card['compare_at_price'], $card['own_price'], $card['price_from']]);
        $this->assertSame([[$cheaper->id, 900.0], [$dearer->id, 800.0]],
            array_map(fn (array $offer): array => [$offer['id'], $offer['price']], $this->page($product)['variants']));
    }

    public function test_the_filters_do_not_count_an_offer_the_storefront_hides(): void
    {
        $ram = AttributeDefinition::query()->where('key', 'ram')->firstOrFail();
        $product = $this->product('Model with a sold-out offer');
        // The filters of a kind are its form (decision of 2026-12-17): memory stands in the form of this one.
        $product->category->standardSource('form')?->attributeDefinitions()->syncWithoutDetaching([$ram->id => ['is_default' => true]]);
        $onSale = $this->offer($product, ['price' => 1000, 'is_default' => true]);
        $sold = $this->offer($product, ['price' => 800, 'condition' => 'refurbished', 'stock_status' => 'out_of_stock']);
        $onSale->attributes()->create(['attribute_definition_id' => $ram->id, 'value' => '16', 'normalized_value' => '16']);
        $sold->attributes()->create(['attribute_definition_id' => $ram->id, 'value' => '32', 'normalized_value' => '32']);
        $other = $this->product('Another model');
        $this->offer($other, ['price' => 2000, 'is_default' => true, 'condition' => 'used', 'stock_status' => 'preorder'])
            ->attributes()->create(['attribute_definition_id' => $ram->id, 'value' => '8', 'normalized_value' => '8']);

        $facets = $this->props('/catalog')['facets'];
        $count = fn (array $options, string $value): int => (int) collect($options)->where('value', $value)->sum('count');
        $column = fn (string $key): array => collect($facets['columns'])->firstWhere('key', $key)['options'] ?? [];
        $this->assertSame([1, 1, 0], [$count($column('condition'), 'new'), $count($column('condition'), 'used'), $count($column('condition'), 'refurbished')]);
        $this->assertSame([1, 1, 0], [$count($column('stock'), 'in_stock'), $count($column('stock'), 'preorder'), $count($column('stock'), 'out_of_stock')]);
        $memory = collect($facets['attributes'])->firstWhere('key', 'ram')['options'] ?? [];
        // A bare number of a characteristic in GB is the row of that many GB (decision of 2026-12-17).
        $this->assertSame([1, 1, 0], [$count($memory, '16 gb'), $count($memory, '8 gb'), $count($memory, '32 gb')]);
        $this->assertSame([1000, 2000], [(int) $facets['price']['min'], (int) $facets['price']['max']]);
        // Nor does the list find the model by the hidden offer.
        $this->assertSame(0, $this->props('/catalog?condition[]=refurbished')['products']['total']);
        $this->assertSame(0, $this->props('/catalog?attributes[ram][]=32')['products']['total']);
    }

    public function test_the_start_page_and_the_suggestions_show_the_card_the_catalog_shows(): void
    {
        $product = $this->product('Samsung PM9A1 SSD', 'components');
        $main = $this->offer($product, ['price' => 1890, 'is_default' => true]);
        $worn = $this->offer($product, ['price' => 990, 'condition' => 'used']);
        $this->offer($product, ['price' => 1690, 'condition' => 'open_box']);
        $this->offer($product, ['price' => 490, 'condition' => 'refurbished', 'stock_status' => 'out_of_stock']);
        $this->photo($product, $main, 'main.webp');
        $this->photo($product, $worn, 'worn.webp');
        $laptop = $this->product('ThinkPad E14', 'laptops');
        $this->offer($laptop, ['price' => 18990, 'is_default' => true]);
        $this->photo($laptop, null, 'laptop.webp');
        $shown = ['variant_id', 'url', 'price', 'price_from', 'condition', 'stock_status', 'image'];

        $catalog = array_intersect_key($this->card('/catalog', $product), array_flip($shown));
        $this->assertSame([$worn->id, 990.0, true, "/storage/products/{$product->id}/worn.webp"],
            [$catalog['variant_id'], $catalog['price'], $catalog['price_from'], $catalog['image']]);
        $home = $this->props('/');
        // The start page's row is shorter than a card: the address names its offer.
        $row = array_flip(['url', 'price', 'price_from', 'stock_status', 'image']);
        $this->assertSame(array_intersect_key($catalog, $row), array_intersect_key(collect($home['arrivals'])->firstWhere('id', $product->id), $row));
        $suggested = collect($this->getJson('/search/suggest?q=samsung')->assertOk()->json('items'))->firstWhere('id', $product->id);
        // JSON writes a whole price without its fraction.
        $this->assertSame(array_intersect_key($catalog, array_flip(['url', 'price', 'price_from', 'stock_status', 'image'])),
            array_intersect_key(array_replace($suggested, ['price' => (float) $suggested['price']]), array_flip(['url', 'price', 'price_from', 'stock_status', 'image'])));

        // The start page's figures are the catalog's: the hidden offer is neither the lowest price nor a way in.
        $this->assertSame(990.0, (float) $home['stats']['lowest']['price']);
        $this->assertSame(990.0, (float) collect($home['board']['kinds'])->firstWhere('slug', 'components')['lowest']['price']);
        foreach ($home['ways'] as $way) {
            $this->assertStringNotContainsString('refurbished', urldecode($way['href']));
            $this->assertSame($way['count'], $this->props($way['href'])['products']['total']);
        }
    }

    public function test_a_product_with_one_configuration_gives_the_payload_it_gave_before(): void
    {
        $this->travelTo('2026-12-14 10:00:00');
        $brand = Brand::query()->create(['name' => 'Lenovo', 'slug' => 'lenovo', 'country' => 'CN']);
        $product = $this->product('Lenovo ThinkPad E14 Gen 5');
        $product->update(['brand_id' => $brand->id, 'model' => 'ThinkPad E14 Gen 5', 'published_at' => now(),
            'translations' => ['cs' => ['title' => 'Notebook Lenovo ThinkPad E14 Gen 5', 'description' => 'Pracovní notebook.']]]);
        $only = $this->offer($product, ['price' => 18990, 'compare_at_price' => 19990, 'is_default' => true, 'quantity' => 2,
            'sku' => '21JK0083CK', 'color' => 'Black', 'warranty_months' => 24]);
        $product->attributes()->create(['attribute_definition_id' => AttributeDefinition::query()->where('key', 'cpu')->value('id'),
            'value' => 'Intel Core i5-1335U', 'normalized_value' => 'intel core i5-1335u']);
        $only->attributes()->create(['attribute_definition_id' => AttributeDefinition::query()->where('key', 'ram')->value('id'),
            'value' => '16', 'normalized_value' => '16']);
        $photo = $this->photo($product, null, 'shared.webp');

        $url = "/storage/products/{$product->id}/shared.webp";
        $category = ['name' => 'Laptops', 'slug' => 'laptops', 'translations' => ['cs' => 'Notebooky', 'en' => 'Laptops', 'uk' => 'Ноутбуки']];
        $cpu = ['key' => 'cpu', 'label' => 'Процессор', 'label_translations' => ['en' => 'Processor', 'cs' => 'Procesor', 'uk' => 'Процесор'],
            'value' => 'Intel Core i5-1335U', 'translations' => [], 'unit' => null, 'sort_order' => 10, 'group' => null];
        $ram = ['key' => 'ram', 'label' => 'Оперативная память', 'label_translations' => ['en' => 'Memory', 'cs' => 'Operační paměť', 'uk' => 'Оперативна пам’ять'],
            'value' => '16', 'translations' => [], 'unit' => 'GB', 'sort_order' => 30, 'group' => null];
        // The payload as it was before offers, with keys added since: «from» is false, the card stands for one offer, and
        // the photos are the shared ones.
        $card = [
            'id' => $product->id, 'slug' => 'lenovo-thinkpad-e14-gen-5', 'variant_id' => $only->id,
            'url' => "/products/lenovo-thinkpad-e14-gen-5?variant={$only->id}", 'title' => 'Lenovo ThinkPad E14 Gen 5',
            'translations' => ['cs' => ['title' => 'Notebook Lenovo ThinkPad E14 Gen 5']], 'condition' => 'new', 'brand' => 'Lenovo',
            'model' => 'ThinkPad E14 Gen 5', 'type' => 'laptop', 'category' => $category,
            'price' => 18990.0, 'compare_at_price' => 19990.0, 'own_price' => false, 'price_from' => false, 'offers' => 1, 'currency' => 'CZK',
            'stock_status' => 'in_stock', 'image' => $url, 'image_set' => [], 'attributes' => [$cpu, $ram], 'card_keys' => [],
        ];
        $this->assertSame($card, $this->card('/catalog', $product));
        $this->assertSame($card, $this->card('/catalog?sort=price_asc&condition[]=new', $product));
        $row = collect($this->props('/')['arrivals'])->firstWhere('id', $product->id);
        $this->assertSame(['id', 'url', 'title', 'translations', 'condition', 'brand', 'price', 'own_price', 'price_from', 'currency', 'stock_status', 'image', 'image_set'], array_keys($row));
        $this->assertSame(array_intersect_key($card, $row), $row);
        $this->assertSame([
            'id' => $product->id, 'url' => $card['url'], 'title' => $card['title'], 'translations' => $card['translations'], 'brand' => 'Lenovo',
            'category' => $category, 'price' => 18990, 'own_price' => false, 'price_from' => false, 'currency' => 'CZK',
            'stock_status' => 'in_stock', 'image' => $url, 'image_set' => [],
        ], $this->getJson('/search/suggest?q=lenovo')->json('items.0'));
        $this->assertSame([
            'id' => $product->id, 'slug' => 'lenovo-thinkpad-e14-gen-5', 'selected_variant_id' => null, 'title' => 'Lenovo ThinkPad E14 Gen 5',
            'model' => 'ThinkPad E14 Gen 5', 'description' => null,
            'translations' => ['cs' => ['title' => 'Notebook Lenovo ThinkPad E14 Gen 5', 'description' => 'Pracovní notebook.']],
            'type' => 'laptop', 'brand' => ['name' => 'Lenovo', 'country' => 'CN', 'website_url' => null, 'country_translations' => []],
            'category' => $category, 'featured' => false, 'published_at' => now()->toIso8601String(),
            'media' => [['id' => $photo->id, 'variant_id' => null, 'url' => $url, 'thumb' => null, 'alt' => null, 'role' => null, 'primary' => true, 'photo_notice' => null]],
            'attributes' => [$cpu],
            'variants' => [[
                'price' => 18990.0, 'compare_at_price' => 19990.0, 'own_price' => false, 'id' => $only->id, 'name' => null,
                'is_base_configuration' => false, 'sku' => '21JK0083CK', 'mpn' => null, 'gtin' => null, 'color' => 'Black', 'condition' => 'new',
                'translations' => [], 'currency' => 'CZK', 'stock_status' => 'in_stock', 'quantity' => 2, 'warranty_months' => 24,
                'is_default' => true, 'attributes' => [$ram],
                // Nothing here repeats a column, and the SKU stands beside the price (decision of 2026-12-18).
                'said' => [], 'codes' => ['model' => 'ThinkPad E14 Gen 5', 'mpn' => null, 'gtin' => null], 'media_variant_id' => null,
            ]],
        ], $this->page($product));
        $head = $this->get("/products/{$product->slug}")->assertOk()->viewData('head');
        $this->assertSame([url($url), 18990.0, 'CZK', '18 990 Kč · Intel Core i5-1335U · 16 GB. Pracovní notebook.'],
            [$head['image'], $head['price'], $head['currency'], $head['description']]);
    }

    private function product(string $title, string $category = 'laptops'): Product
    {
        static $minute = 0;

        return Product::query()->create(['title' => $title, 'slug' => str($title)->slug()->toString(),
            'category_id' => Category::query()->where('slug', $category)->value('id'), 'product_type' => $category === 'laptops' ? 'laptop' : 'component',
            'status' => 'published', 'is_active' => true, 'published_at' => now()->addMinutes(++$minute)]);
    }

    private function offer(Product $product, array $attributes): ProductVariant
    {
        return $product->variants()->create([
            'quantity' => in_array($attributes['stock_status'] ?? 'in_stock', ['in_stock', 'unknown'], true) ? 1 : 0, 'condition' => 'new', 'currency' => 'CZK', 'stock_status' => 'in_stock', 'is_default' => false, 'is_active' => true,
            ...$attributes,
        ]);
    }

    private function photo(Product $product, ?ProductVariant $variant, string $file): ProductMedia
    {
        return $product->media()->create(['product_variant_id' => $variant?->id, 'type' => 'image', 'disk' => 'public',
            'path' => "products/{$product->id}/{$file}", 'verification_status' => 'manual', 'is_primary' => true]);
    }

    /** @return array<string, mixed> */
    private function props(string $address): array
    {
        return $this->get($address)->assertOk()->viewData('page')['props'];
    }

    /** @return array<string, mixed> */
    private function page(Product $product, ?int $variant = null): array
    {
        return $this->props("/products/{$product->slug}".($variant ? "?variant={$variant}" : ''))['product'];
    }

    /** @return array{0: ?string, 1: ?float} the photo and the price a link preview shows */
    private function preview(Product $product, ?int $variant = null): array
    {
        $head = $this->get("/products/{$product->slug}".($variant ? "?variant={$variant}" : ''))->assertOk()->viewData('head');

        return [$head['image'], $head['price']];
    }

    /** @return array<string, mixed> */
    private function card(string $address, Product $product): array
    {
        $card = collect($this->props($address)['products']['data'])->firstWhere('id', $product->id);
        $this->assertNotNull($card, "{$product->title} is not on {$address}");

        return $card;
    }
}
