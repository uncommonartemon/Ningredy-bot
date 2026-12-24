<?php

namespace Tests\Feature;

use App\Ai\Agents\ServerAssistantAgent;
use App\Ai\Tools\GetProduct;
use App\Ai\Tools\GetSystemStatus;
use App\Ai\Tools\ManageStorefrontShowcase;
use App\Ai\Tools\RecordSale;
use App\Ai\Tools\SearchCatalog;
use App\Ai\Tools\SetProductActive;
use App\Ai\Tools\UpdateVariant;
use App\Filament\Pages\StorefrontShowcasePage;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\Pages\ViewProduct;
use App\Filament\Widgets\CatalogStats;
use App\Jobs\StoreProductImages;
use App\Models\AiOperation;
use App\Models\AiRun;
use App\Models\AppSetting;
use App\Models\Brand;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\CustomerGroupPrice;
use App\Models\Product;
use App\Models\ProductDraft;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Admin\DashboardNumbers;
use App\Services\Catalog\Carts;
use App\Services\Catalog\CustomerPricing;
use App\Services\Catalog\StorefrontShowcase;
use App\Services\DatabaseOperator\DatabaseOperatorService;
use App\Services\Products\CatalogLocales;
use App\Services\Products\ProductImageStorage;
use App\Services\Telegram\CatalogTelegramNavigation;
use App\Services\Telegram\DraftTelegramMessageLifecycle;
use App\Services\Telegram\DraftTelegramPresenter;
use App\Services\Telegram\ProductCardPresenter;
use App\Services\Telegram\TelegramClient;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request as ToolRequest;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Decision of 2026-12-19: a product without a price is not shown on the storefront. It stays in the admin, in the stock
 * and in the chat, nothing takes it off sale, and it appears by itself once a configuration has a price. Neither nothing
 * nor zero is a price, and the ordinary price decides for everyone: a group's price shows nothing.
 */
class UnpricedIsNotShownTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_product_without_a_price_is_nowhere_on_the_storefront_until_it_has_one(): void
    {
        $shown = $this->product('ThinkPad E14', 'laptops', 24990, 'Lenovo');
        $part = $this->product('Kingston Fury 16 GB', 'components', 990, 'Kingston');
        // On sale, with a photo and in stock, but without a price; another at zero, which is no price either.
        $waiting = $this->product('Latitude 7490', 'laptops', null, 'Dell');
        $zero = $this->product('Zenbook 14', 'laptops', 0, 'ASUS');

        // The catalog: its list and count, its tiles, its filters and their counts, its price range.
        $catalog = $this->props('/catalog');
        $this->assertEqualsCanonicalizing([$shown->id, $part->id], array_column($catalog['products']['data'], 'id'));
        $this->assertSame(2, $catalog['products']['total']);
        $this->assertEqualsCanonicalizing([['laptops', 1], ['components', 1]],
            array_map(fn (array $tile): array => [$tile['slug'], $tile['count']], $catalog['facets']['tiles']));
        $this->assertEqualsCanonicalizing(['Kingston', 'Lenovo'],
            array_column(collect($catalog['facets']['columns'])->firstWhere('key', 'brands')['options'], 'value'));
        $this->assertSame([990.0, 24990.0], [$catalog['facets']['price']['min'], $catalog['facets']['price']['max']]);
        $this->assertSame(1, $this->props('/catalog?category=laptops')['products']['total']);
        $this->assertSame(0, $this->props('/catalog?brands[]=Dell')['products']['total']);
        // Its page is the shop's «not found», as one that does not exist.
        $this->get("/products/{$shown->slug}")->assertOk();
        $this->get("/products/{$waiting->slug}")->assertNotFound();
        $this->get("/products/{$zero->slug}")->assertNotFound();
        // Search suggestions and the list for search engines.
        $this->getJson('/search/suggest?q=Latitude')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/search/suggest?q=ThinkPad')->assertOk()->assertJsonPath('total', 1);
        $sitemap = $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertStringContainsString(url("/products/{$shown->slug}"), $sitemap);
        $this->assertStringNotContainsString(url("/products/{$waiting->slug}"), $sitemap);
        $this->assertStringNotContainsString(url("/products/{$zero->slug}"), $sitemap);
        // The start page: its screen, its row of new products, its ways, kinds with their options, and figures.
        $home = $this->props('/');
        $this->assertSame([$shown->id, $part->id], array_column($home['screen'], 'id'));
        $this->assertSame([$part->id, $shown->id], array_column($home['arrivals'], 'id'));
        $this->assertSame([['new', 2], ['parts', 1]], array_map(fn (array $way): array => [$way['key'], $way['count']], $home['ways']));
        $this->assertEqualsCanonicalizing([['laptops', 1], ['components', 1]],
            array_map(fn (array $category): array => [$category['slug'], $category['count']], $home['board']['kinds']));
        $this->assertEquals([[$shown->id], [$part->id]], [array_column($home['picks']['laptops'], 'id'), array_column($home['picks']['components'], 'id')]);
        $this->assertSame([2, 2, ['price' => 990.0, 'currency' => 'CZK']], [$home['stats']['products'], $home['stats']['in_stock'], $home['stats']['lowest']]);

        // Nothing was taken off sale: a price named, it is everywhere at once.
        $waiting->variants()->update(['price' => 18990]);
        $this->get("/products/{$waiting->slug}")->assertOk();
        $this->assertContains($waiting->id, array_column($this->props('/catalog')['products']['data'], 'id'));
        $this->assertSame(1, $this->props('/catalog?brands[]=Dell')['products']['total']);
        $this->getJson('/search/suggest?q=Latitude')->assertOk()->assertJsonPath('total', 1);
        $this->assertStringContainsString(url("/products/{$waiting->slug}"), $this->get('/sitemap.xml')->getContent());
        $home = $this->props('/');
        $this->assertSame($waiting->id, $home['arrivals'][0]['id']);
        $this->assertSame(3, $home['stats']['products']);
        $this->get("/products/{$zero->slug}")->assertNotFound();
    }

    public function test_a_configuration_without_a_price_is_no_offer_beside_one_with_a_price(): void
    {
        // The main configuration, new and in stock, has no price; the used one has.
        $product = $this->product('HP ProBook 450', 'laptops', null);
        $base = $product->variants()->sole();
        $used = $product->variants()->create(['quantity' => 1, 'condition' => 'used', 'price' => 15000, 'currency' => 'CZK', 'stock_status' => 'in_stock', 'is_active' => true]);

        $this->assertSame([$used->id], array_column($this->props("/products/{$product->slug}")['product']['variants'], 'id'));
        $this->assertNull($this->props("/products/{$product->slug}?variant={$base->id}")['product']['selected_variant_id']);
        $this->assertSame(15000.0, $this->get("/products/{$product->slug}")->viewData('head')['price']);
        $card = collect($this->props('/catalog')['products']['data'])->firstWhere('id', $product->id);
        $this->assertSame([$used->id, 15000.0, false], [$card['variant_id'], $card['price'], $card['price_from']]);
        // The configuration without a price is counted under no condition.
        $this->assertSame(0, $this->props('/catalog?condition[]=new')['products']['total']);
        $this->assertSame(1, $this->props('/catalog?condition[]=used')['products']['total']);

        // The bot's card of it, which is the card's main configuration, says the site does not offer it and what cures
        // that; the product's page is there and stays linked. The card of the one with a price says nothing of the kind.
        AppSetting::put(AppSetting::TELEGRAM_PROXY_URL, 'https://shop.example');
        $cards = app(ProductCardPresenter::class);
        $caption = $cards->caption($product);
        $this->assertStringContainsString("📦 Новый\nВ наличии\n".ProductCardPresenter::VARIANT_NO_PRICE_LINE, $caption);
        $this->assertStringContainsString("https://shop.example/products/{$product->slug}", $caption);
        $this->assertStringNotContainsString(ProductCardPresenter::VARIANT_NO_PRICE_LINE, $cards->caption($product, condition: 'used'));
        $this->assertStringContainsString('15 000 CZK · В наличии', $cards->caption($product, condition: 'used'));
    }

    public function test_a_sold_out_offer_with_a_price_stands_for_a_product_shown_on_purpose_beside_one_in_stock_without_a_price(): void
    {
        $product = $this->product('MSI Vector 17', 'laptops', null);
        $sold = $product->variants()->create(['condition' => 'used', 'price' => 9000, 'currency' => 'CZK', 'stock_status' => 'out_of_stock', 'is_active' => true]);

        // Units without a price are nothing to sell, so the product is not on the site (decision of 2026-12-23).
        $this->assertSame(Product::SOLD_OUT, $product->notShownReason());
        $this->get("/products/{$product->slug}")->assertNotFound();
        $product->update(['show_sold_out' => true]);
        // Shown on purpose, it is shown by the only offer it has: sold out. What is in stock has no price, so it is no offer.
        $this->assertSame([$sold->id], array_column($this->props("/products/{$product->slug}")['product']['variants'], 'id'));
        $card = collect($this->props('/catalog')['products']['data'])->firstWhere('id', $product->id);
        $this->assertSame([$sold->id, 'out_of_stock'], [$card['variant_id'], $card['stock_status']]);
        $this->assertSame(0, $this->props('/catalog?stock[]=in_stock')['products']['total']);
        $this->assertSame(1, $this->props('/catalog?stock[]=out_of_stock')['products']['total']);
        $this->assertSame([1, 0], [$this->props('/')['stats']['products'], $this->props('/')['stats']['in_stock']]);
    }

    public function test_a_groups_price_does_not_show_a_product_without_an_ordinary_price(): void
    {
        $product = $this->product('Lenovo Legion 5', 'laptops', null);
        $variant = $product->variants()->sole();
        $group = CustomerGroup::query()->create(['name' => 'Wholesale']);
        CustomerGroupPrice::query()->create(['customer_group_id' => $group->id, 'product_variant_id' => $variant->id, 'price' => 800]);
        $customer = Customer::query()->create(['customer_group_id' => $group->id, 'name' => 'Partner',
            'email' => 'partner@example.test', 'password' => 'partner-password']);
        $this->actingAs($customer, 'customer');
        $this->app->forgetScopedInstances();

        $this->get("/products/{$product->slug}")->assertNotFound();
        $this->assertSame(0, $this->props('/catalog')['products']['total']);
        $this->assertSame(['price' => null, 'regular_price' => null], app(CustomerPricing::class)->for($variant));
        $this->postJson('/cart/items', ['variant_id' => $variant->id])->assertStatus(422)->assertJsonPath('reason', 'gone');
    }

    public function test_a_groups_price_that_is_no_price_is_none_and_the_group_sees_and_pays_the_ordinary_one(): void
    {
        $offer = $this->product('ThinkPad T14', 'laptops', 1000)->variants()->sole();
        $offer->update(['quantity' => 2]);
        $group = CustomerGroup::query()->create(['name' => 'Wholesale']);
        // A row of zero, as the form and the chat could write it before: zero is no price, a group's own included.
        CustomerGroupPrice::query()->create(['customer_group_id' => $group->id, 'product_variant_id' => $offer->id, 'price' => 0]);
        $customer = Customer::query()->create(['customer_group_id' => $group->id, 'name' => 'Partner',
            'email' => 'partner@example.test', 'password' => 'partner-password']);

        // The shop's view of the group's prices and the cart of the group's customer: the ordinary price, and summed so.
        $this->assertSame(['price' => 1000.0, 'regular_price' => null], CustomerPricing::ofGroup($group)->for($offer));
        $cart = Cart::query()->create(['customer_id' => $customer->id]);
        $cart->items()->create(['product_variant_id' => $offer->id, 'quantity' => 2]);
        $shop = app(Carts::class)->overview([$cart->fresh()])[$cart->id];
        $this->assertSame([1000.0, 2000.0, [['currency' => 'CZK', 'sum' => 2000.0]]], [$shop['lines'][0]['price'], $shop['lines'][0]['sum'], $shop['totals']]);
        // The customer, signed in, sees the ordinary price on the site and in the cart.
        $this->actingAs($customer, 'customer');
        $this->app->forgetScopedInstances();
        $card = collect($this->props('/catalog')['products']['data'])->firstWhere('id', $offer->product_id);
        $this->assertSame([1000.0, false], [$card['price'], $card['own_price']]);
        $sheet = app(Carts::class)->sheet($cart->fresh());
        $this->assertSame([1000.0, 2000.0], [$sheet['lines'][0]['price'], $sheet['lines'][0]['sum']]);

        // The form shows no group's price for it, and a zero typed there takes the group's price away instead of keeping it.
        $this->admin();
        $page = Livewire::test(EditProduct::class, ['record' => $offer->product_id]);
        $key = array_key_first($page->get('data.variants'));
        $this->assertNull($page->get("data.variants.$key.group_prices.{$group->id}"));
        $page->set("data.variants.$key.group_prices.{$group->id}", '800')->call('save')->assertHasNoFormErrors();
        $this->assertSame(['800.00'], CustomerGroupPrice::query()->pluck('price')->all());
        $page->set("data.variants.$key.group_prices.{$group->id}", '0')->call('save')->assertHasNoFormErrors();
        $this->assertSame(0, CustomerGroupPrice::query()->count());
        // The chat cannot write one: to take a group's price away it deletes the row, as its instructions say.
        $this->assertThrows(fn () => app(DatabaseOperatorService::class)->prepare([['action' => 'create', 'table' => 'customer_group_prices',
            'values' => ['customer_group_id' => $group->id, 'product_variant_id' => $offer->id, 'price' => 0]]]), ValidationException::class);
        $this->assertStringContainsString('to take it away, delete the row; 0 is no price', (string) (new ServerAssistantAgent(new TelegramUpdate))->instructions());
    }

    public function test_the_code_of_a_configuration_without_a_price_does_not_hide_the_offer_beside_it_from_search(): void
    {
        // The name holds the code; the code itself is on a second configuration that is no offer.
        $product = $this->product('Lenovo ThinkPad T14G3X', 'laptops', 15000, 'Lenovo');
        $product->variants()->sole()->update(['sku' => 'USED-1']);
        $sibling = $product->variants()->create(['quantity' => 1, 'condition' => 'used', 'mpn' => 'T14G3X', 'price' => null, 'currency' => 'CZK',
            'stock_status' => 'in_stock', 'is_active' => true]);

        foreach ([null, 0, 0.004] as $price) {
            ProductVariant::query()->whereKey($sibling->id)->update(['price' => $price]);
            $this->assertSame(1, $this->props('/catalog?search=T14G3X')['products']['total']);
            $this->getJson('/search/suggest?q=T14G3X')->assertOk()->assertJsonPath('total', 1);
        }
        // Priced, the configuration that holds the code is the one found by it.
        ProductVariant::query()->whereKey($sibling->id)->update(['price' => 9000]);
        $this->assertSame([$sibling->id], array_column($this->props('/catalog?search=T14G3X')['products']['data'], 'variant_id'));
    }

    public function test_a_price_that_rounds_to_no_cent_is_no_price_anywhere_and_half_a_cent_is_one(): void
    {
        // Kept as typed, 0.004 reads «0.00» and 0.005 «0.01»: the database and the model must agree.
        $tiny = $this->product('Latitude 5440', 'laptops', 1000);
        $half = $this->product('Latitude 5450', 'laptops', 1000);
        ProductVariant::query()->whereKey($tiny->variants()->sole()->id)->update(['price' => 0.004]);
        ProductVariant::query()->whereKey($half->variants()->sole()->id)->update(['price' => 0.005]);

        // As typed in the form, as read from the row, and as the database selects it.
        $this->assertSame([false, true], [ProductVariant::pricedValue('0.004'), ProductVariant::pricedValue('0.005')]);
        $this->assertSame([false, true], [$tiny->variants()->sole()->isPriced(), $half->variants()->sole()->isPriced()]);
        $this->assertSame([$half->variants()->sole()->id], ProductVariant::query()->priced()->whereIn('product_id', [$tiny->id, $half->id])->pluck('id')->all());
        $this->assertSame([Product::NO_PRICE, null], [$tiny->notShownReason(), $half->notShownReason()]);
        $this->get("/products/{$tiny->slug}")->assertNotFound();
        $this->get("/products/{$half->slug}")->assertOk();
        $this->assertSame([$half->id], array_column($this->props('/catalog')['products']['data'], 'id'));

        // The offers read it the same way. A main configuration at 0.004 does not stand for its product among sold-out
        // ones, nor does one in stock keep a sold-out one with a price from standing for it.
        $soldOut = $this->product('Latitude 9450', 'laptops', 1000);
        $inStock = $this->product('Latitude 7350', 'laptops', 1000);
        Product::query()->whereKey([$soldOut->id, $inStock->id])->update(['show_sold_out' => true]);
        ProductVariant::query()->whereIn('product_id', [$soldOut->id, $inStock->id])->update(['price' => 0.004]);
        ProductVariant::query()->where('product_id', $soldOut->id)->update(['stock_status' => 'out_of_stock']);
        foreach ([$soldOut, $inStock] as $product) {
            $standIn = $product->variants()->create(['condition' => 'used', 'price' => 900, 'currency' => 'CZK', 'stock_status' => 'out_of_stock', 'is_active' => true]);
            $this->assertSame([$standIn->id], array_column($this->props("/products/{$product->slug}")['product']['variants'], 'id'));
        }
    }

    public function test_a_cart_line_whose_offer_lost_its_price_is_no_longer_sold_by_the_site_or_the_shop(): void
    {
        $offer = $this->product('ThinkPad T14', 'laptops', 20000)->variants()->sole();
        $cart = Cart::query()->create();
        $cart->items()->create(['product_variant_id' => $offer->id, 'quantity' => 2]);
        $offer->update(['price' => null]);

        $sheet = app(Carts::class)->sheet($cart->fresh());
        $this->assertSame(['gone', 0, null, null, null], [$sheet['lines'][0]['state'], $sheet['lines'][0]['counted'],
            $sheet['lines'][0]['price'], $sheet['lines'][0]['sum'], $sheet['lines'][0]['url']]);
        $this->assertSame([0, []], [$sheet['pieces'], $sheet['totals']]);
        // The shop's sale does not take it as priced: it names the reason.
        $sale = app(Carts::class)->forSale($cart->fresh());
        $this->assertSame([[], ['no_price']], [$sale['lines'], array_column($sale['refused'], 'reason')]);
    }

    public function test_a_cart_sold_in_the_chat_with_a_line_that_lost_its_price_comes_back_with_its_lines_and_the_ways_out(): void
    {
        $drive = $this->product('Samsung PM9A1 512 GB', 'components', 1000)->variants()->sole();
        $drive->update(['quantity' => 3]);
        $memory = $this->product('Kingston Fury 16 GB', 'components', 600)->variants()->sole();
        $memory->update(['quantity' => 1]);
        $cart = Cart::query()->create();
        $cart->items()->create(['product_variant_id' => $drive->id, 'quantity' => 2]);
        $cart->items()->create(['product_variant_id' => $memory->id, 'quantity' => 1]);
        $memory->update(['price' => null]);
        $sell = function (array $input): array {
            static $number = 950500;

            return $this->tool(new RecordSale(TelegramUpdate::query()->create(['update_id' => ++$number, 'chat_id' => '98765',
                'telegram_user_id' => '12345', 'message_id' => 1, 'text' => 'продай', 'payload' => [], 'status' => 'processing'])), $input);
        };

        // Nothing is sold; the line without a price comes back with the cart's other lines, as for another sum.
        $answer = $sell(['cart' => $cart->code, 'total' => 2600]);
        $this->assertSame([false, false, 0], [$answer['ok'], $answer['recorded'], Sale::query()->count()]);
        $this->assertCount(1, $answer['problems']);
        $problem = $answer['problems'][0];
        $this->assertSame(['variant:'.$memory->id, Product::NO_PRICE, 1], [$problem['ref'], $problem['reason'], $problem['asked']]);
        $this->assertEquals([['ref' => 'variant:'.$drive->id, 'quantity' => 2, 'price' => 1000, 'currency' => 'CZK']],
            array_map(fn (array $line): array => Arr::only($line, ['ref', 'quantity', 'price', 'currency']), $problem['lines']));
        // The hint names the three ways out that work.
        foreach (['record the sale by items instead of the cart', 'with the price it was sold for',
            'take it out of the cart (ManageCart action=remove) and sell the cart', 'give the configuration a price (UpdateVariant) and sell the cart'] as $way) {
            $this->assertStringContainsString($way, $problem['hint']);
        }
        // The first of them: the lines, and this one at the price it was sold for, make the sale.
        $answer = $sell(['items' => [['ref' => $problem['lines'][0]['ref'], 'quantity' => 2, 'price' => $problem['lines'][0]['price']],
            ['ref' => $problem['ref'], 'quantity' => $problem['asked'], 'price' => 600]]]);
        $this->assertSame([true, 2600.0], [$answer['ok'], (float) $answer['total']]);
    }

    public function test_the_admin_says_why_the_site_does_not_show_a_product_and_lists_those_waiting_for_a_price(): void
    {
        $this->admin();
        $shown = $this->product('ThinkPad E14', 'laptops', 24990);
        $waiting = $this->product('Latitude 7490', 'laptops', null);
        $zero = $this->product('Zenbook 14', 'laptops', 0);
        // Its price is there, on a configuration switched off: it does not wait for a price.
        $switched = $this->product('Precision 5570', 'laptops', 5000);
        $switched->variants()->update(['is_active' => false]);
        $asleep = $this->product('Sleeping laptop', 'laptops', 9990, active: false);
        $asleepUnpriced = $this->product('Sleeping without a price', 'laptops', null, active: false);
        $soldOut = $this->product('Sold-out laptop', 'laptops', 9990);
        $soldOut->variants()->sole()->update(['quantity' => 0]);

        // The list's badge is short, named as the tab is, so the columns after it stay in sight; its hint says it whole.
        $list = Livewire::test(ListProducts::class)
            ->assertTableColumnFormattedStateSet('visibility', 'На сайте', $shown)
            ->assertTableColumnFormattedStateSet('visibility', 'Нет в наличии', $soldOut)
            ->assertTableColumnFormattedStateSet('visibility', 'Без цены', $waiting)
            ->assertTableColumnFormattedStateSet('visibility', 'Без цены', $zero)
            ->assertTableColumnFormattedStateSet('visibility', 'Вариант выключен', $switched)
            ->assertTableColumnFormattedStateSet('visibility', 'Снят с продажи', $asleep)
            ->assertTableColumnFormattedStateSet('visibility', 'Снят с продажи', $asleepUnpriced);
        $this->assertSame('Не на сайте: нет в наличии', $this->hint($list, $soldOut));
        $this->assertSame(['Не на сайте: нет цены', 'Не на сайте: нет цены', 'Не на сайте: конфигурация с ценой выключена', null, null],
            array_map(fn (Product $product): ?string => $this->hint($list, $product), [$waiting, $zero, $switched, $shown, $asleep]));
        // Sorted as the badge reads: on the site, sold out, waiting for a price, its priced configuration switched off, taken off sale.
        $list->sortTable('visibility')->assertCanSeeTableRecords([$shown, $soldOut, $waiting, $switched, $asleep], inOrder: true);
        $list->sortTable('visibility', 'desc')->assertCanSeeTableRecords([$asleep, $switched, $waiting, $soldOut, $shown], inOrder: true);
        // «На сайте» is what the site shows; «Без цены» what is on sale and waits for a price, with its count.
        $tabs = $list->instance()->getTabs();
        $this->assertSame(2, (int) $tabs['unpriced']->getBadge());
        $this->assertTrue($tabs['unpriced']->isVisible());
        $list->set('activeTab', 'visible')->assertCanSeeTableRecords([$shown])
            ->assertCanNotSeeTableRecords([$waiting, $zero, $switched, $asleep, $asleepUnpriced, $soldOut]);
        $list->set('activeTab', 'sold_out')->assertCanSeeTableRecords([$soldOut])->assertCanNotSeeTableRecords([$shown, $waiting, $switched]);
        $list->set('activeTab', 'unpriced')->assertCanSeeTableRecords([$waiting, $zero])
            ->assertCanNotSeeTableRecords([$shown, $switched, $asleep, $asleepUnpriced]);
        // The filter «Без цены» finds every product without a price, taken off sale or not.
        $list->set('activeTab', 'all')->filterTable('unpriced')->assertCanSeeTableRecords([$waiting, $zero, $asleepUnpriced])
            ->assertCanNotSeeTableRecords([$shown, $switched, $asleep]);

        // The product's own pages say it where the price is typed and where its state is shown, in full words; no link
        // to a page that is not there.
        Livewire::test(EditProduct::class, ['record' => $waiting->id])
            ->assertSee('Не на сайте: нет цены. Укажите цену конфигурации, и товар появится на сайте.')
            ->assertSee('Без цены конфигурация не предлагается на сайте, а товар без единой цены не показывается.')
            ->assertActionHidden('openCatalog');
        Livewire::test(EditProduct::class, ['record' => $shown->id])
            ->assertDontSee('Не на сайте: нет цены')
            ->assertDontSee('Без цены конфигурация не предлагается на сайте')
            ->assertActionVisible('openCatalog');
        // The one switched off is told its own cure: switching it on, not a price.
        Livewire::test(EditProduct::class, ['record' => $switched->id])
            ->assertSee('Не на сайте: конфигурация с ценой выключена. Включите её («Активен» в дополнительных данных конфигурации), и товар появится на сайте.')
            ->assertDontSee('Укажите цену конфигурации')
            ->assertActionHidden('openCatalog');
        Livewire::test(ViewProduct::class, ['record' => $waiting->id])->assertSee('Не на сайте: нет цены')->assertActionHidden('openCatalog');
        Livewire::test(ViewProduct::class, ['record' => $switched->id])->assertSee('Не на сайте: конфигурация с ценой выключена');
        // The dashboard's first card counts what the site shows, and on one line says how many wait for a price: the
        // words «ждут цены: N» do not break inside. The showcase page names the reasons it skips one for.
        // With both to tell - for want of a price, for want of units - how many were added gives way: one line.
        Livewire::test(CatalogStats::class)->assertSee("ждут\u{00A0}цены:\u{00A0}2 · нет\u{00A0}в\u{00A0}наличии:\u{00A0}1")
            ->assertDontSee('За '.DashboardNumbers::DAYS.' дней: ');
        $soldOut->variants()->sole()->update(['quantity' => 1]);
        Livewire::test(CatalogStats::class)->assertSee('Товары на сайте')
            ->assertSee('За '.DashboardNumbers::DAYS.' дней: ')->assertSee("ждут\u{00A0}цены:\u{00A0}2")->assertDontSee('Добавлено за');
        Livewire::test(StorefrontShowcasePage::class)
            ->assertSee('Товар, снятый с продажи, без цены, без штук в наличии, с выключенной конфигурацией с ценой или без фото, на сайте пропускается.');

        // Priced, they leave the tab, and the tab goes once none waits; the card says what it said before.
        $waiting->variants()->update(['price' => 18990]);
        $zero->variants()->update(['price' => 15990]);
        $this->assertFalse(Livewire::test(ListProducts::class)->instance()->getTabs()['unpriced']->isVisible());
        Livewire::test(CatalogStats::class)->assertDontSee('ждут')->assertSee('Добавлено за '.DashboardNumbers::DAYS.' дней: ');
    }

    public function test_a_product_whose_configuration_with_a_price_is_switched_off_has_a_reason_of_its_own(): void
    {
        $waiting = $this->product('Latitude 7490', 'laptops', null);
        $switched = $this->product('Precision 5570', 'laptops', 5000);
        $switched->variants()->update(['is_active' => false]);
        $both = $this->product('Precision 3580', 'laptops', null);
        $both->variants()->create(['condition' => 'used', 'price' => 9000, 'currency' => 'CZK', 'stock_status' => 'in_stock', 'is_active' => false]);
        $asleep = $this->product('Precision 7680', 'laptops', 5000, active: false);
        $asleep->variants()->update(['is_active' => false]);

        // In the order of the reasons: taken off sale first, then the priced configuration switched off, then no price.
        $this->assertSame([Product::PRICED_VARIANT_INACTIVE, Product::PRICED_VARIANT_INACTIVE, Product::NO_PRICE, Product::OFF_SALE],
            [$switched->notShownReason(), $both->notShownReason(), $waiting->notShownReason(), $asleep->notShownReason()]);
        $this->assertSame([$waiting->id], Product::query()->waitingForPrice()->pluck('id')->all());
        // A list reads both facts with its rows and asks nothing more per row.
        $read = Product::query()->withPricedOffer()->whereKey([$switched->id, $waiting->id])->orderBy('id')->get();
        DB::enableQueryLog();
        $this->assertSame([Product::NO_PRICE, Product::PRICED_VARIANT_INACTIVE], $read->map->notShownReason()->all());
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();

        // A new price does not bring it to the site; switching the configuration on does.
        $switched->variants()->update(['price' => 7000]);
        $this->assertSame(Product::PRICED_VARIANT_INACTIVE, $switched->fresh()->notShownReason());
        $this->get("/products/{$switched->slug}")->assertNotFound();
        $switched->variants()->update(['is_active' => true]);
        $this->assertNull($switched->fresh()->notShownReason());
        $this->get("/products/{$switched->slug}")->assertOk();
    }

    public function test_the_bot_and_the_tools_name_a_switched_off_configuration_and_never_ask_for_a_price_it_has(): void
    {
        AppSetting::put(AppSetting::TELEGRAM_PROXY_URL, 'https://shop.example');
        $shown = $this->product('ThinkPad E14', 'laptops', 24990);
        $waiting = $this->product('Latitude 7490', 'laptops', null);
        $switched = $this->product('Precision 5570', 'laptops', 5000);
        $switched->variants()->update(['is_active' => false]);
        $update = TelegramUpdate::query()->create(['update_id' => 950002, 'chat_id' => '98765', 'telegram_user_id' => '12345',
            'message_id' => 1, 'text' => 'Precision', 'payload' => [], 'status' => 'processing']);

        // The card: the real cause and its cure, no link to a page that is not there.
        $caption = app(ProductCardPresenter::class)->caption($switched);
        $this->assertStringContainsString(ProductCardPresenter::VARIANT_OFF_LINE, $caption);
        $this->assertStringNotContainsString(ProductCardPresenter::NO_PRICE_LINE, $caption);
        $this->assertStringNotContainsString('/products/', $caption);
        $this->assertStringNotContainsString('Снят с продажи', $caption);
        // Published so, or put back on sale: saved, and on the site once the configuration is switched on.
        $this->assertSame("✅ Товар #{$switched->id} ".ProductCardPresenter::SAVED_VARIANT_OFF, ProductCardPresenter::published($switched));
        $note = app(CatalogTelegramNavigation::class)->saleNote($switched);
        $this->assertStringContainsString('конфигурация с ценой выключена', $note);
        $this->assertStringNotContainsString('назовите цену', $note);
        $this->assertStringEndsWith('— и он появится. В наличии: 1 шт.', $note);
        // Without units the switch alone is not enough (decision of 2026-12-23), and the note does not promise it is.
        $switched->variants()->sole()->update(['quantity' => 0]);
        $this->assertStringEndsWith('— и он появится, когда будет в наличии. В наличии 0 шт. — напишите, сколько штук пришло и цену, если она изменилась.',
            app(CatalogTelegramNavigation::class)->saleNote($switched));
        $switched->variants()->sole()->update(['quantity' => 1]);
        $this->assertStringContainsString('назовите цену', app(CatalogTelegramNavigation::class)->saleNote($waiting));

        // The tools: on sale, not on the site, and why.
        $switchedOff = ['on_sale' => true, 'shown_on_site' => false, 'not_shown_reason' => Product::PRICED_VARIANT_INACTIVE];
        $state = fn (array $answer): array => Arr::only($answer, ['on_sale', 'shown_on_site', 'not_shown_reason']);
        $this->assertSame($switchedOff, $state($this->tool(new SearchCatalog, ['query' => 'Precision'])['products'][0]));
        $this->assertSame($switchedOff, $state($this->tool(new GetProduct, ['product_id' => $switched->id])));
        $switched->takeOffSale();
        $this->assertSame($switchedOff, $state($this->tool(new SetProductActive($update), ['product_id' => $switched->id, 'active' => true])));
        // The showcase: the price is there, and the site still skips it, saying why.
        StorefrontShowcase::save([$switched->id, $waiting->id, $shown->id]);
        $showcase = $this->tool(new ManageStorefrontShowcase($update), ['action' => 'show'])['products'];
        $this->assertSame([[true, false, false, Product::PRICED_VARIANT_INACTIVE], [false, false, false, Product::NO_PRICE], [true, true, true, null]],
            array_map(fn (array $row): array => [$row['has_price'], $row['shown_on_site'], $row['shown_on_start_page'], $row['not_shown_reason']], $showcase));
        $this->admin();
        $options = (fn ($products): array => $this->options($products))
            ->call(Livewire::test(StorefrontShowcasePage::class)->instance(), Product::query()->whereKey([$switched->id, $waiting->id])->get());
        $this->assertStringContainsString('конфигурация с ценой выключена', $options[(string) $switched->id]);
        $this->assertStringContainsString('без цены', $options[(string) $waiting->id]);
        // Nobody waits for a price that is there: the status counts only the product without one.
        $this->assertSame(1, $this->tool(new GetSystemStatus, [])['catalog']['waiting_for_price']);
        // The assistant is told the cure.
        $this->assertStringContainsString('not_shown_reason=priced_variant_inactive', (string) (new ServerAssistantAgent(new TelegramUpdate))->instructions());
    }

    public function test_the_bot_names_the_missing_price_and_links_only_a_page_the_site_shows(): void
    {
        AppSetting::put(AppSetting::TELEGRAM_PROXY_URL, 'https://shop.example');
        $shown = $this->product('ThinkPad E14', 'laptops', 24990);
        $waiting = $this->product('Latitude 7490', 'laptops', null);
        $cards = app(ProductCardPresenter::class);

        $this->assertStringContainsString("https://shop.example/products/{$shown->slug}", $cards->caption($shown));
        $caption = $cards->caption($waiting);
        $this->assertStringContainsString(ProductCardPresenter::NO_PRICE_LINE, $caption);
        $this->assertStringNotContainsString('/products/', $caption);
        $this->assertStringNotContainsString('Снят с продажи', $caption);
        // Published without a price: saved, and on the site once it has one.
        $this->assertSame("✅ Товар #{$waiting->id} сохранён. Цены нет: на сайте он появится, когда будет цена.", ProductCardPresenter::published($waiting));
        $this->assertSame("✅ Товар #{$shown->id} добавлен в каталог и активен.", ProductCardPresenter::published($shown));
        // Back on sale is not yet on the site. Nothing in stock: how many came is asked; the price was asked a sentence
        // before, and one with a price is asked whether its price changed.
        ProductVariant::query()->whereIn('product_id', [$waiting->id, $shown->id])->get()->each->update(['quantity' => 0]);
        $this->assertStringEndsWith('Цены у него нет, поэтому на сайте он не показывается: назовите цену — и он появится, когда будет в наличии.'
            .' В наличии 0 шт. — напишите, сколько штук пришло.', app(CatalogTelegramNavigation::class)->saleNote($waiting));
        $this->assertStringEndsWith('снова в продаже. На сайте он появится сам, когда придут штуки. В наличии 0 шт. — напишите, сколько штук пришло и цену, если она изменилась.',
            app(CatalogTelegramNavigation::class)->saleNote($shown));
        // A card never published is not «taken off sale»: it says what it is.
        $unpublished = $this->product('Latitude 5340', 'laptops', 15990);
        $unpublished->update(['status' => 'draft']);
        $caption = $cards->caption($unpublished->fresh());
        $this->assertStringContainsString('📝 Не опубликован: на сайте не показывается', $caption);
        $this->assertStringNotContainsString('Снят с продажи', $caption);
        $this->assertStringNotContainsString('/products/', $caption);

        $waiting->variants()->sole()->update(['price' => 18990, 'quantity' => 1]);
        $this->assertStringContainsString("https://shop.example/products/{$waiting->slug}", $cards->caption($waiting));
        $this->assertStringNotContainsString(ProductCardPresenter::NO_PRICE_LINE, $cards->caption($waiting));
    }

    public function test_the_post_that_ends_a_publication_without_a_price_says_so_and_links_nothing(): void
    {
        Storage::fake('public');
        config(['services.telegram.bot_token' => 'test-token', 'product-images.max_images_by_type.laptop' => 2]);
        AppSetting::put(AppSetting::TELEGRAM_PROXY_URL, 'https://shop.example');
        Http::fake(['https://api.telegram.org/*/sendMediaGroup' => Http::response(['ok' => true, 'result' => []]),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);
        $product = $this->product('Latitude 7490', 'laptops', null);
        // Its photos are in already: the job only ends the publication.
        $product->media()->create(['type' => 'image', 'disk' => 'public', 'path' => "products/{$product->slug}/2.webp", 'verification_status' => 'verified']);
        foreach ([1, 2] as $photo) {
            Storage::disk('public')->put("products/{$product->slug}/{$photo}.webp", "photo {$photo}");
        }
        $draft = $this->approvedDraft($product);
        $run = fn () => (new StoreProductImages($product->id, $product->variants()->sole()->id, $draft->id))
            ->handle(app(ProductImageStorage::class), app(TelegramClient::class), app(DraftTelegramMessageLifecycle::class));

        // A new post with the photos: its first line says the card is saved and why the site does not show it yet.
        $run();
        Http::assertSent(function (HttpRequest $request) use ($product): bool {
            $caption = (string) (json_decode((string) (collect($request->data())->keyBy('name')->get('media')['contents'] ?? ''), true)[0]['caption'] ?? '');

            return str_ends_with($request->url(), '/sendMediaGroup')
                && str_starts_with($caption, "✅ Товар #{$product->id} ".ProductCardPresenter::SAVED_WITHOUT_PRICE)
                && ! str_contains($caption, '/products/');
        });

        // The review post kept in the chat: its first line says the same.
        app(DraftTelegramMessageLifecycle::class)->rememberReviewResponse(app(TelegramClient::class), $draft, '98765',
            ['ok' => true, 'result' => [['message_id' => 701]]], true, "🆕 Черновик #{$draft->id} готов к добавлению\n\n🏷 {$product->title}");
        $run();
        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/editMessageCaption')
            && $request['caption'] === "✅ Товар #{$product->id} ".ProductCardPresenter::SAVED_WITHOUT_PRICE."\n\n🏷 {$product->title}");
    }

    public function test_a_configuration_published_without_a_price_into_a_product_on_the_site_is_said_to_wait_for_its_price(): void
    {
        Storage::fake('public');
        Cache::flush();
        Queue::fake();
        config(['services.telegram.bot_token' => 'test-token', 'services.telegram.webhook_secret' => 'test-secret',
            'services.telegram.allowed_user_ids' => ['12345']]);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);
        AppSetting::put(AppSetting::TELEGRAM_PROXY_URL, 'https://shop.example');
        // Every language the bot translates into: the longest translation note there is.
        CatalogLocales::save(['cs', 'uk', 'ru'], ['cs', 'uk'], 'ru');

        // The model is on the site, new, at 18 990.
        $this->press('draft:add:'.$this->searchedDraft('new')->id, 4201);
        $product = Product::query()->sole();
        $product->variants()->sole()->update(['price' => 18990]);
        // A second card of it, used and without a price, is approved: the product stays on the site, and the site does not
        // offer the configuration the card added.
        $used = $this->searchedDraft('used');
        $this->press("draft:add:{$used->id}", 4202);
        $variant = $used->fresh()->variant;
        $this->assertSame([2, 'used', null, null], [$product->variants()->count(), $variant->condition, $variant->price, $product->fresh()->notShownReason()]);

        $line = "✅ Товар #{$product->id}: ".ProductCardPresenter::VARIANT_SAVED_WITHOUT_PRICE;
        $operation = AiOperation::query()->where('action', 'add_draft_to_catalog')->latest('id')->firstOrFail();
        $answer = $line.' 🌐 Перевод на чешский, украинский и русский готовится и появится на сайте сам.'." Операция #{$operation->id}.";
        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/answerCallbackQuery') && $request['text'] === $answer);
        // Telegram's limit for the answer to a button holds for the longest of them: seven-digit numbers, every language.
        $this->assertLessThanOrEqual(TelegramClient::CALLBACK_ANSWER_LIMIT,
            mb_strlen(str_replace(["#{$product->id}", "#{$operation->id}"], '#9999999', $answer)));

        // The post that ends it says the same, and links the product's page: that page is there.
        $run = fn () => (new StoreProductImages($product->id, $variant->id, $used->id))
            ->handle(app(ProductImageStorage::class), app(TelegramClient::class), app(DraftTelegramMessageLifecycle::class));
        $run();
        // Its one photo goes out with the caption as a field of its own.
        Http::assertSent(function (HttpRequest $request) use ($line, $product): bool {
            $caption = (string) (collect($request->data())->firstWhere('name', 'caption')['contents'] ?? '');

            return str_ends_with($request->url(), '/sendPhoto') && str_starts_with($caption, $line."\n\n")
                && str_contains($caption, "https://shop.example/products/{$product->slug}");
        });
        app(DraftTelegramMessageLifecycle::class)->rememberReviewResponse(app(TelegramClient::class), $used->fresh(), '98765',
            ['ok' => true, 'result' => [['message_id' => 702]]], true, "🆕 Черновик #{$used->id} готов к добавлению\n\n🏷 {$product->title}");
        $run();
        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/editMessageCaption')
            && $request['caption'] === $line."\n\n🏷 {$product->title}");
    }

    public function test_the_catalog_search_names_the_offered_configuration_of_a_product_found_by_its_code_too(): void
    {
        // The main configuration, new and five in stock, has no price; the used one, one in stock, has.
        $product = $this->product('HP ProBook 450', 'laptops', null, 'HP');
        $product->update(['model' => 'PB450-G9X']);
        $base = $product->variants()->sole();
        $base->update(['quantity' => 5]);
        $used = $product->variants()->create(['condition' => 'used', 'price' => 15000, 'currency' => 'CZK', 'stock_status' => 'in_stock',
            'quantity' => 1, 'is_active' => true]);
        $row = fn (array $input): array => array_map(fn (string $key): mixed => $this->tool(new SearchCatalog, $input)['products'][0][$key],
            ['variant_id', 'price', 'in_stock']);

        // What the site shows names the same offer whichever way the product was found: by its name, by its code, or by
        // its code beside words that match nothing, where the code alone brings it in.
        foreach (['ProBook 450', 'PB450-G9X', 'HP PB450-G9X серый'] as $query) {
            $this->assertSame([$used->id, '15000.00', 1], $row(['query' => $query, 'active_only' => true]), $query);
        }
        // By its model, with the words the card does not have told (decision of 2026-12-22).
        $named = $this->tool(new SearchCatalog, ['query' => 'HP PB450-G9X серый', 'active_only' => true])['products'][0];
        $this->assertSame([true, ['серый']], [$named['model_match'], $named['words_not_found']]);
        // No other filter narrows the configurations of a product listed for its code.
        $this->assertSame([$used->id, '15000.00', 1], $row(['query' => 'HP PB450-G9X серый', 'active_only' => true, 'condition' => 'new']));
        // Without active_only the row stays the product's main configuration: the one to give a price.
        $this->assertSame([$base->id, null, 6], $row(['query' => 'HP PB450-G9X серый']));
    }

    public function test_the_price_given_in_the_chat_answers_whether_the_site_shows_the_product_now(): void
    {
        $product = $this->product('Latitude 7490', 'laptops', null);
        $variant = $product->variants()->sole();
        $price = fn (float|int $price): array => Arr::only($this->tool(new UpdateVariant(TelegramUpdate::query()->create([
            'update_id' => 950400 + (int) $price, 'chat_id' => '98765', 'telegram_user_id' => '12345', 'message_id' => 1,
            'text' => "цена {$price}", 'payload' => [], 'status' => 'processing'])), ['variant_id' => $variant->id, 'price' => $price]),
            ['ok', 'on_sale', 'shown_on_site', 'not_shown_reason']);

        // A price brings the product on sale to the site; zero is no price; one taken off sale stays off it, priced.
        $this->assertSame(['ok' => true, 'on_sale' => true, 'shown_on_site' => true, 'not_shown_reason' => null], $price(18990));
        $this->assertSame(['ok' => true, 'on_sale' => true, 'shown_on_site' => false, 'not_shown_reason' => Product::NO_PRICE], $price(0));
        $product->takeOffSale();
        $this->assertSame(['ok' => true, 'on_sale' => false, 'shown_on_site' => false, 'not_shown_reason' => Product::OFF_SALE], $price(9990));
        $this->assertStringContainsString('shown_on_site and not_shown_reason', (string) (new UpdateVariant(new TelegramUpdate))->description());
    }

    public function test_the_status_command_counts_what_the_site_shows_and_what_waits_for_a_price(): void
    {
        Queue::fake();
        config(['services.telegram.bot_token' => 'test-token', 'services.telegram.webhook_secret' => 'test-secret',
            'services.telegram.allowed_user_ids' => ['12345']]);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        $this->product('ThinkPad E14', 'laptops', 24990);
        $waiting = $this->product('Latitude 7490', 'laptops', null);
        $this->product('Sleeping laptop', 'laptops', 9990, active: false);
        $status = function (int $updateId): string {
            $this->postJson('/api/telegram/webhook', ['update_id' => $updateId, 'message' => ['message_id' => $updateId,
                'from' => ['id' => 12345], 'chat' => ['id' => 98765], 'text' => '/status']], ['X-Telegram-Bot-Api-Secret-Token' => 'test-secret'])->assertOk();

            return (string) collect(Http::recorded())->map(fn (array $sent): HttpRequest => $sent[0])
                ->last(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/sendMessage') && str_contains((string) $request['text'], 'Состояние проекта'))['text'];
        };

        $this->assertStringContainsString("\nТоваров: 3 · на сайте: 1 · ждут цены: 1\n", $status(903201));
        // Priced, none waits, and the count of those waiting is not said.
        $waiting->variants()->update(['price' => 18990]);
        $this->assertStringContainsString("\nТоваров: 3 · на сайте: 2\n", $status(903202));
    }

    public function test_a_review_post_at_its_full_length_ends_whole_when_its_first_line_grows(): void
    {
        Storage::fake('public');
        config(['services.telegram.bot_token' => 'test-token', 'product-images.max_images_by_type.laptop' => 1]);
        Http::fake(['https://api.telegram.org/*/sendMediaGroup' => Http::response(['ok' => true, 'result' => [['message_id' => 701], ['message_id' => 702]]]),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 801]])]);
        [$draft, $description] = $this->reviewedAtItsFullLength();
        $review = (string) $draft->telegram_review_caption;
        $firstLine = (string) strtok($review, "\n");
        $head = mb_substr($review, mb_strlen($firstLine), mb_strpos($review, "\n\n") - mb_strlen($firstLine));
        // The footer: the photos, the category, the source link and the notes of the search.
        $footer = mb_substr($review, mb_strrpos($review, "\n\n".DraftTelegramPresenter::FOOTER_START));
        $this->assertStringContainsString('🔗 Источник: https://shop.example/', $footer);
        $waiting = $this->product('Latitude 7490', 'laptops', null);
        $switched = $this->product('Precision 5570', 'laptops', 5000);
        $switched->variants()->update(['is_active' => false]);
        $shown = $this->product('ThinkPad E14', 'laptops', 24990);

        // Finished without a price, or with the configuration that has one switched off: the longer first line no longer
        // fits beside the rest, and the card's text gives up the room, ending in «…»; the head and the footer stay whole.
        foreach ([[$waiting, ProductCardPresenter::SAVED_WITHOUT_PRICE], [$switched, ProductCardPresenter::SAVED_VARIANT_OFF]] as [$product, $words]) {
            $line = "✅ Товар #{$product->id} {$words}";
            $this->assertGreaterThan(TelegramClient::CAPTION_LIMIT, mb_strlen($review) - mb_strlen($firstLine) + mb_strlen($line));
            $sent = $this->finished($draft, $product);
            $this->assertLessThanOrEqual(TelegramClient::CAPTION_LIMIT, mb_strlen($sent));
            $this->assertStringStartsWith($line.$head."\n\n".$description."\n\n", $sent);
            $this->assertStringEndsWith('…'.$footer, $sent);
            // By as much as is needed: a word more at most.
            $this->assertGreaterThan(TelegramClient::CAPTION_LIMIT - 12, mb_strlen($sent));
        }
        // A publication the site shows: its first line is not longer, and nothing else is touched.
        $this->assertSame("✅ Товар #{$shown->id} добавлен в каталог".mb_substr($review, mb_strlen($firstLine)), $this->finished($draft, $shown));
    }

    public function test_the_chats_tools_say_whether_the_site_shows_a_product_and_why_not(): void
    {
        $shown = $this->product('ThinkPad E14', 'laptops', 24990);
        $waiting = $this->product('Latitude 7490', 'laptops', null);
        $update = TelegramUpdate::query()->create(['update_id' => 950001, 'chat_id' => '98765', 'telegram_user_id' => '12345',
            'message_id' => 1, 'text' => 'Latitude', 'payload' => [], 'status' => 'processing']);
        $waits = ['on_sale' => true, 'shown_on_site' => false, 'not_shown_reason' => Product::NO_PRICE];
        $state = fn (array $answer): array => Arr::only($answer, ['on_sale', 'shown_on_site', 'not_shown_reason']);

        $this->assertSame($waits, $state($this->tool(new SearchCatalog, ['query' => 'Latitude'])['products'][0]));
        $this->assertSame(['on_sale' => true, 'shown_on_site' => true, 'not_shown_reason' => null],
            $state($this->tool(new SearchCatalog, ['query' => 'ThinkPad'])['products'][0]));
        // What the public site shows leaves it out.
        $this->assertSame(0, $this->tool(new SearchCatalog, ['query' => 'Latitude', 'active_only' => true])['count']);
        $this->assertSame(1, $this->tool(new SearchCatalog, ['query' => 'ThinkPad', 'active_only' => true])['count']);
        $this->assertSame($waits, $state($this->tool(new GetProduct, ['product_id' => $waiting->id])));
        // Put back on sale, it is on sale and still not on the site.
        $waiting->takeOffSale();
        $this->assertSame($waits, $state($this->tool(new SetProductActive($update), ['product_id' => $waiting->id, 'active' => true])));
        // The showcase skips it, and says why.
        StorefrontShowcase::save([$waiting->id, $shown->id]);
        $showcase = $this->tool(new ManageStorefrontShowcase($update), ['action' => 'show'])['products'];
        $this->assertSame([[false, false, false], [true, true, true]],
            array_map(fn (array $row): array => [$row['has_price'], $row['shown_on_site'], $row['shown_on_start_page']], $showcase));
        // The status counts what the site shows and what waits for a price.
        $this->assertSame(['shown_on_site' => 1, 'waiting_for_price' => 1],
            Arr::only($this->tool(new GetSystemStatus, [])['catalog'], ['shown_on_site', 'waiting_for_price']));

        $instructions = (string) (new ServerAssistantAgent(new TelegramUpdate))->instructions();
        $this->assertStringContainsString('Товар без цены на сайте не показывается', $instructions);
        $this->assertStringContainsString('not_shown_reason=no_price', $instructions);
        // A configuration without a price is no offer even of a product the site shows; the start page has a key of its own.
        $this->assertStringContainsString('конфигурация без цены на сайте не предлагается, даже когда сам товар там есть', $instructions);
        $this->assertStringContainsString('на главной ли он, говорит shown_on_start_page', $instructions);
    }

    /** The hint over a row's visibility badge in the list of products. */
    private function hint(Testable $list, Product $product): ?string
    {
        $column = $list->instance()->getTable()->getColumn('visibility');
        $column->record($list->instance()->getTableRecord((string) $product->id));
        $column->clearCachedState();
        $hint = $column->getTooltip($column->getState());

        return $hint === null ? null : (string) $hint;
    }

    /** @return array<string, mixed> */
    private function props(string $address): array
    {
        return $this->get($address)->assertOk()->viewData('page')['props'];
    }

    /** @return array<string, mixed> */
    private function tool(Tool $tool, array $input): array
    {
        return json_decode((string) $tool->handle(new ToolRequest($input)), true, flags: JSON_THROW_ON_ERROR);
    }

    private function product(string $title, string $category, int|float|null $price, ?string $brand = null, bool $active = true): Product
    {
        static $minute = 0;
        $slug = str($title)->slug()->toString();
        $product = Product::query()->create(['title' => $title, 'slug' => $slug,
            'brand_id' => $brand === null ? null : Brand::query()->firstOrCreate(['slug' => str($brand)->slug()->toString()], ['name' => $brand])->id,
            'category_id' => Category::query()->where('slug', $category)->value('id'), 'product_type' => $category === 'laptops' ? 'laptop' : 'component',
            'status' => 'published', 'is_active' => $active, 'published_at' => now()->addMinutes(++$minute)]);
        $product->variants()->create(['quantity' => 1, 'name' => 'Base', 'condition' => 'new', 'price' => $price, 'currency' => 'CZK',
            'stock_status' => 'in_stock', 'is_default' => true, 'is_active' => true]);
        $product->media()->create(['type' => 'image', 'disk' => 'public', 'path' => "products/{$slug}/1.webp",
            'verification_status' => 'verified', 'is_primary' => true]);

        return $product;
    }

    /**
     * A searched card whose review post the presenter filled to its upper bound, as a full researched card does: six
     * characteristics beside the longest description the post shows whole, a source and the search's note. With the
     * description it carries.
     *
     * @return array{ProductDraft, string}
     */
    private function reviewedAtItsFullLength(): array
    {
        $update = TelegramUpdate::query()->create(['update_id' => 950200, 'telegram_user_id' => '12345', 'chat_id' => '98765',
            'message_id' => 56, 'text' => 'Lenovo ThinkPad E14 Gen 5', 'payload' => [], 'status' => 'completed']);
        $run = AiRun::query()->create(['telegram_update_id' => $update->id, 'provider' => 'local', 'model' => 'fixture',
            'status' => 'completed', 'prompt' => 'Fixture', 'started_at' => now()]);
        $source = 'https://shop.example/notebooky/lenovo-thinkpad-e14-gen-5-21jk00c4ck';
        $specifications = collect(['cpu' => ['Processor', 'Intel Core i5-1335U, 10 cores, up to 4.6 GHz'],
            'ram' => ['Memory', '16 GB DDR4 3200 MHz, one slot of two free'], 'storage' => ['Storage', '512 GB SSD M.2 2242 PCIe NVMe Gen 4'],
            'display' => ['Display', '14" IPS 1920 x 1200, 300 nits, anti-glare'], 'gpu' => ['Graphics', 'Intel Iris Xe Graphics, shared memory'],
            'weight' => ['Weight', '1.41 kg with the battery of 57 Wh, 17.9 mm thin']])
            ->map(fn (array $spec, string $key): array => ['key' => $key, 'name' => $spec[0], 'value' => $spec[1],
                'source_url' => $source, 'source_excerpt' => $spec[1]])->values()->all();
        $draft = ProductDraft::query()->create(['telegram_update_id' => $update->id, 'ai_run_id' => $run->id,
            'requested_by_telegram_user_id' => '12345', 'status' => 'pending_review', 'title' => 'Lenovo ThinkPad E14 Gen 5',
            'brand' => 'Lenovo', 'model' => 'ThinkPad E14 Gen 5', 'color' => 'Graphite Black', 'product_type' => 'laptop',
            'category' => 'laptops', 'condition' => 'new', 'confidence' => 0.9, 'specifications' => $specifications,
            'sources' => [['title' => 'Shop', 'url' => $source]], 'image_urls' => [], 'primary_source_url' => $source,
            'specifications_reconciled_source_url' => $source, 'gallery_status' => 'complete']);
        foreach ([1, 2] as $photo) {
            Storage::disk('public')->put("drafts/{$draft->id}/{$photo}.webp", "photo {$photo}");
            $draft->media()->create(['disk' => 'public', 'path' => "drafts/{$draft->id}/{$photo}.webp", 'source_url' => "{$source}/{$photo}.webp",
                'role' => $photo === 1 ? 'primary' : 'detail', 'mime_type' => 'image/webp', 'width' => 1600, 'height' => 1200,
                'checksum' => hash('sha256', "photo {$photo}"), 'verification_status' => 'verified', 'sort_order' => $photo, 'is_primary' => $photo === 1]);
        }
        $review = function (string $description) use ($draft): string {
            // Written as the checked card holds it: the model's guard would take an edited card for an unchecked one.
            ProductDraft::query()->whereKey($draft->id)->update(['description' => $description]);
            app(DraftTelegramPresenter::class)->sendReview(app(TelegramClient::class), '98765', $draft->fresh(),
                "\n\n🔢 Токены на поиск: 48 213 (~\$0.0412)");

            return (string) $draft->fresh()->telegram_review_caption;
        };
        // From the longest description the bare card leaves room for, a word shorter until the presenter shows it whole.
        $words = str_repeat('Fast and light laptop for work and study. ', 40);
        $length = TelegramClient::CAPTION_LIMIT - mb_strlen($review(''));
        do {
            $description = trim(mb_substr($words, 0, $length--));
        } while (str_contains($review($description), '…'));

        return [$draft->fresh(), $description];
    }

    /** A searched card of one laptop in the given condition, checked and with a photo, waiting for the operator. */
    private function searchedDraft(string $condition): ProductDraft
    {
        static $number = 0;
        $update = TelegramUpdate::query()->create(['update_id' => 950300 + (++$number), 'chat_id' => '98765', 'telegram_user_id' => '12345',
            'message_id' => 300 + $number, 'text' => 'Lenovo ThinkPad E14 21JR0007CK', 'payload' => [], 'status' => 'processing']);
        $run = AiRun::query()->create(['telegram_update_id' => $update->id, 'provider' => 'local', 'model' => 'fixture',
            'status' => 'completed', 'prompt' => 'Fixture', 'started_at' => now(), 'completed_at' => now()]);
        $source = 'https://shop.example/e14';
        $draft = ProductDraft::query()->create(['telegram_update_id' => $update->id, 'ai_run_id' => $run->id,
            'requested_by_telegram_user_id' => '12345', 'status' => 'pending_review', 'title' => 'Lenovo ThinkPad E14 laptop',
            'brand' => 'Lenovo', 'model' => 'ThinkPad E14', 'description' => 'Fast laptop for work.', 'product_type' => 'laptop',
            'category' => 'laptops', 'condition' => $condition, 'confidence' => 0.9,
            'specifications' => [['key' => 'mpn', 'name' => 'Part number', 'value' => '21JR0007CK', 'source_url' => $source, 'source_excerpt' => '21JR0007CK']],
            'sources' => [['title' => 'Shop', 'url' => $source]], 'image_urls' => [], 'primary_source_url' => $source,
            'specifications_reconciled_source_url' => $source, 'gallery_status' => 'complete', 'images_staged_at' => now()]);
        Storage::disk('public')->put("drafts/{$draft->id}/1.webp", "photo {$draft->id}");
        $draft->media()->create(['disk' => 'public', 'path' => "drafts/{$draft->id}/1.webp", 'source_url' => "{$source}/{$draft->id}.webp",
            'role' => 'primary', 'mime_type' => 'image/webp', 'width' => 1600, 'height' => 1200, 'checksum' => hash('sha256', "photo {$draft->id}"),
            'verification_status' => 'verified', 'sort_order' => 0, 'is_primary' => true]);

        return $draft;
    }

    /** A press of a button under the bot's message, through the webhook. */
    private function press(string $data, int $updateId): void
    {
        $this->postJson('/api/telegram/webhook', ['update_id' => $updateId, 'callback_query' => [
            'id' => 'callback-'.$updateId, 'from' => ['id' => 12345, 'username' => 'admin'], 'data' => $data,
            'message' => ['message_id' => $updateId, 'chat' => ['id' => 98765]],
        ]], ['X-Telegram-Bot-Api-Secret-Token' => 'test-secret'])->assertOk();
    }

    /** The caption the job that ends a publication of the product gives the review post of the draft. */
    private function finished(ProductDraft $draft, Product $product): string
    {
        (new StoreProductImages($product->id, $product->variants()->sole()->id, $draft->id))
            ->handle(app(ProductImageStorage::class), app(TelegramClient::class), app(DraftTelegramMessageLifecycle::class));

        return (string) collect(Http::recorded())->map(fn (array $sent): HttpRequest => $sent[0])
            ->last(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/editMessageCaption'))['caption'];
    }

    /** A card approved in the chat, as the approval leaves it for the job that ends it. */
    private function approvedDraft(Product $product): ProductDraft
    {
        $update = TelegramUpdate::query()->create(['update_id' => 950100, 'telegram_user_id' => '12345', 'chat_id' => '98765',
            'message_id' => 55, 'text' => 'draft:add:1', 'payload' => [], 'status' => 'completed']);
        $run = AiRun::query()->create(['telegram_update_id' => $update->id, 'provider' => 'local', 'model' => 'fixture',
            'status' => 'completed', 'prompt' => 'Fixture', 'started_at' => now()]);

        return ProductDraft::query()->create(['telegram_update_id' => $update->id, 'ai_run_id' => $run->id,
            'requested_by_telegram_user_id' => '12345', 'title' => $product->title, 'specifications' => [], 'sources' => [],
            'image_urls' => [], 'confidence' => 0.9, 'approved_product_id' => $product->id,
            'approved_variant_id' => $product->variants()->sole()->id]);
    }

    private function admin(): void
    {
        config(['services.admin.name' => 'ningredy']);
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
        app()->setLocale('ru');
    }
}
