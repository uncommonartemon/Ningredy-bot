<?php

namespace Tests\Feature;

use App\Ai\Agents\ServerAssistantAgent;
use App\Ai\Tools\GetSystemStatus;
use App\Ai\Tools\ManageDatabase;
use App\Ai\Tools\ManageStorefrontShowcase;
use App\Ai\Tools\ReceiveStock;
use App\Ai\Tools\RecordSale;
use App\Ai\Tools\SearchCatalog;
use App\Ai\Tools\UpdateVariant;
use App\Ai\Tools\WriteOffStock;
use App\Filament\Pages\StorefrontShowcasePage;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\Pages\ViewProduct;
use App\Filament\Resources\Purchases\Pages\ListPurchases;
use App\Filament\Resources\Sales\Pages\ListSales;
use App\Filament\Resources\StockUnits\Pages\ListStockUnits;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\StockUnit;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Catalog\Carts;
use App\Services\Catalog\Sales;
use App\Services\Catalog\StockUnits;
use App\Services\Catalog\StorefrontShowcase;
use App\Services\DatabaseOperator\DatabaseOperatorService;
use App\Services\Telegram\CatalogTelegramNavigation;
use App\Services\Telegram\ProductCardPresenter;
use App\Services\Telegram\TelegramDatabaseOperator;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request as ToolRequest;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Decision of 2026-12-23: a product with nothing in stock is not on the site. It is a rule that is read, so nobody
 * flips a switch: the last unit gone takes the product off the site, the first one to arrive brings it back. A rare
 * exception is switched on by hand on the product, which then stays as «out of stock». In the admin, the stock, the
 * books and the chat the product stays as it is.
 */
class SoldOutLeavesTheSiteTest extends TestCase
{
    use RefreshDatabase;

    private const string LEFT = 'Товар ушёл с сайта: нет в наличии.';

    private const string BACK = 'Товар снова на сайте.';

    public function test_the_catalogs_query_and_a_loaded_product_give_one_answer_for_every_state(): void
    {
        $words = [ProductVariant::IN_STOCK, ProductVariant::OUT_OF_STOCK, ProductVariant::PREORDER, ProductVariant::UNKNOWN];
        $offers = [];
        foreach ([true, false] as $active) {
            foreach ([null, 0, 1000] as $price) {
                foreach ($words as $word) {
                    foreach ([0, 1] as $quantity) {
                        $offers[] = ['is_active' => $active, 'price' => $price, 'stock_status' => $word, 'quantity' => $quantity];
                    }
                }
            }
        }
        // Each configuration alone, and beside a main one that is sold out, or has no price, or is on sale.
        $beside = [null, ['price' => 500, 'stock_status' => 'out_of_stock', 'quantity' => 0], ['price' => 500, 'stock_status' => 'in_stock', 'quantity' => 0],
            ['price' => null, 'stock_status' => 'in_stock', 'quantity' => 1], ['price' => 500, 'stock_status' => 'in_stock', 'quantity' => 1]];
        $category = Category::query()->where('slug', 'laptops')->value('id');
        $number = 0;
        foreach ([['published', true], ['published', false], ['draft', true]] as [$status, $onSale]) {
            foreach ([false, true] as $exception) {
                foreach ($beside as $main) {
                    foreach ($offers as $offer) {
                        // Written past the models: every state a row can hold, words typed against the units included.
                        $id = DB::table('products')->insertGetId(['title' => 'State '.++$number, 'slug' => 'state-'.$number, 'canonical_key' => 'state-'.$number, 'category_id' => $category,
                            'product_type' => 'laptop', 'status' => $status, 'is_active' => $onSale, 'show_sold_out' => $exception]);
                        foreach (array_filter([$main === null ? null : ['is_active' => true, ...$main], $offer]) as $at => $row) {
                            DB::table('product_variants')->insert(['product_id' => $id, 'fingerprint' => "{$number}-{$at}", 'condition' => 'new',
                                'currency' => 'CZK', 'is_default' => $at === 0, ...$row]);
                        }
                    }
                }
            }
        }

        $visible = array_flip(Product::query()->visibleInCatalog()->pluck('id')->all());
        $waiting = array_flip(Product::query()->waitingForUnits()->pluck('id')->all());
        $sellable = array_flip(ProductVariant::query()->sellable()->pluck('id')->all());
        $offered = ProductVariant::query()->offered()->orderBy('id')->get(['id', 'product_id'])->groupBy('product_id')->map->modelKeys()->all();
        $this->assertNotEmpty($visible);
        $this->assertNotEmpty($waiting);
        $seen = [];
        foreach (Product::query()->withPricedOffer()->with('variants')->get() as $product) {
            $state = $product->title.' '.$product->variants->toJson().json_encode([$product->status, $product->is_active, $product->show_sold_out]);
            $reason = $product->notShownReason();
            $seen[(string) $reason] = true;
            $this->assertSame(isset($visible[$product->id]), $product->isShownOnSite(), $state);
            $this->assertSame(isset($waiting[$product->id]), $reason === Product::SOLD_OUT, $state);
            foreach ($product->variants as $variant) {
                $this->assertSame(isset($sellable[$variant->id]), $variant->isSellable(), $state);
            }
            // The offers of the database and of the loaded configurations are the same ones.
            $among = ProductVariant::offeredAmong($product->variants);
            $this->assertSame($offered[$product->id] ?? [], $among->pluck('id')->sort()->values()->all(), $state);
            if ($product->isShownOnSite()) {
                $this->assertTrue($among->isNotEmpty(), $state);
                // One without units never stands beside another offer.
                $this->assertTrue($among->count() === 1 || $among->every->isSellable(), $state);
            } elseif ($product->isOnSale()) {
                $this->assertFalse($among->contains->isSellable(), $state);
            }
        }
        // Every reason was met; asked of the database one by one, the answers are the same.
        $this->assertEqualsCanonicalizing(['', 'not_published', 'off_sale', 'priced_variant_inactive', 'no_price', 'sold_out'], array_keys($seen));
        foreach (Product::query()->inRandomOrder()->limit(60)->get() as $product) {
            $this->assertSame(isset($visible[$product->id]), $product->isShownOnSite());
        }
    }

    public function test_the_last_unit_sold_in_the_admin_takes_the_product_off_the_site_and_the_sale_cancelled_brings_it_back(): void
    {
        $this->admin();
        $variant = $this->variant(quantity: 2);
        $this->assertOnTheSite($variant->product);
        $sell = function () use ($variant): void {
            $page = Livewire::test(EditProduct::class, ['record' => $variant->product_id]);
            $page->callAction(TestAction::make('sellVariant')->schemaComponent('variants')->arguments(['item' => array_key_first($page->get('data.variants'))]))
                ->assertHasNoActionErrors();
        };

        // One of two: nothing changed for the site, and nothing is said of it.
        $sell();
        $this->assertStringNotContainsString('сайт', $this->told());
        $this->assertOnTheSite($variant->product);

        $sell();
        $this->assertStringContainsString(self::LEFT, $this->told());
        $this->assertOffTheSite($variant->product);
        // Nobody touched the switch.
        $this->assertTrue($variant->product->fresh()->isOnSale());

        Livewire::test(ListSales::class)->callTableAction('cancelSale', Sale::query()->latest('id')->first());
        $this->assertStringContainsString('Вернулось в наличие: 1<br>'.self::BACK, $this->told());
        $this->assertOnTheSite($variant->product);
    }

    public function test_the_last_unit_written_off_takes_the_product_off_the_site_and_a_purchase_brings_it_back(): void
    {
        $this->admin();
        $variant = $this->variant(quantity: 1);
        $unit = $variant->stockUnits()->sole();

        Livewire::test(ListStockUnits::class)->callAction(TestAction::make('writeOff')->table($unit), data: ['reason' => 'Потеряна'])->assertHasNoActionErrors();
        $this->assertSame(self::LEFT, $this->told());
        $this->assertOffTheSite($variant->product);

        Livewire::test(ListStockUnits::class)->callAction('recordPurchase', data: ['variant_id' => $variant->id, 'quantity' => 1, 'purchase_price' => 500])
            ->assertHasNoActionErrors();
        $this->assertStringContainsString(self::BACK, $this->told());
        $this->assertOnTheSite($variant->product);

        // Of several products told in one step, the ones that left are named; one that has units left is not.
        $stays = $this->variant(quantity: 2, title: 'Stays on the site');
        Livewire::test(ListStockUnits::class)->callTableBulkAction('writeOffUnits', [$variant->stockUnits()->inStock()->sole(), $stays->stockUnits()->first()],
            data: ['reason' => 'Потеряна']);
        $this->assertSame('Ушли с сайта, нет в наличии: Samsung PM9A1 512 GB.', $this->told());

        // A record deleted as a mistake was the last unit in stock.
        Livewire::test(ListStockUnits::class)->callTableAction('delete', $stays->stockUnits()->inStock()->sole());
        $this->assertSame(self::LEFT, $this->told());
    }

    public function test_a_quantity_typed_down_to_nothing_takes_the_product_off_the_site_and_one_typed_up_brings_it_back(): void
    {
        $this->admin();
        $variant = $this->variant(quantity: 1);
        $product = $variant->product;
        $type = fn (int $quantity) => Livewire::test(ListProducts::class)->mountTableAction('editCommercial', $product)
            ->setTableActionData(['quantity' => $quantity])->callMountedTableAction()->assertHasNoTableActionErrors();

        // In the list's quick edit.
        $type(0);
        $this->assertSame(self::LEFT, $this->told());
        $this->assertOffTheSite($product);
        $type(1);
        $this->assertSame(self::BACK, $this->told());
        $this->assertOnTheSite($product);

        // In the product's own form: the row of the unit taken away, then the exception switched on.
        $page = Livewire::test(EditProduct::class, ['record' => $product->id]);
        $key = array_key_first($page->get('data.variants'));
        $page->set("data.variants.$key.stock_units", [])->set("data.variants.$key.quantity", 0)->call('save')->assertHasNoFormErrors();
        $this->assertSame(self::LEFT, $this->told());
        $this->assertOffTheSite($product);
        $page->assertSee('Не на сайте: нет в наличии. Товар вернётся на сайт сам, когда придут штуки.');
        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame('', $this->told());
        $page->set('data.show_sold_out', true)->call('save')->assertHasNoFormErrors();
        $this->assertSame(self::BACK, $this->told());
        $this->assertTrue($product->fresh()->isShownOnSite());
    }

    public function test_units_moved_to_an_offer_without_a_price_take_the_product_off_the_site(): void
    {
        $this->admin();
        $variant = $this->variant(quantity: 1);
        // Another configuration has a price and nothing in stock: with the unit's own price gone there is nothing to sell.
        $this->offer($variant->product, ['price' => 900, 'condition' => 'new', 'quantity' => 0]);
        Livewire::test(ListStockUnits::class)->callTableBulkAction('offerTickedUnits', [$variant->stockUnits()->sole()], data: ['condition' => 'used', 'price' => 0])
            ->assertHasNoTableBulkActionErrors();

        $this->assertSame(self::LEFT, $this->told());
        $this->assertOffTheSite($variant->product);
    }

    public function test_the_chat_says_when_a_sale_or_a_write_off_took_the_product_off_the_site_and_when_it_is_back(): void
    {
        $variant = $this->variant(quantity: 1);
        $product = $variant->product;
        $ref = 'variant:'.$variant->id;
        $gone = ['on_sale' => true, 'shown_on_site' => false, 'not_shown_reason' => Product::SOLD_OUT, 'left_site' => true];

        $sold = $this->tool(new RecordSale($this->update()), ['items' => [['ref' => $ref, 'price' => 900]]]);
        $this->assertSame([['product_id' => $product->id, 'title' => $product->title, 'in_stock' => 0, ...$gone]], $sold['left']);
        $this->assertOffTheSite($product);

        // The sale undone in the chat is an update of its units.
        $back = $this->tool(new ManageDatabase($this->update()), ['commands_json' => json_encode([['action' => 'update', 'table' => 'stock_units',
            'selection' => ['ids' => [$variant->stockUnits()->sole()->id]], 'values' => ['status' => 'in_stock']]])]);
        $this->assertSame([['product_id' => $product->id, 'title' => $product->title]], $back['back_on_site'] ?? $back);
        $this->assertOnTheSite($product);

        $lost = $this->tool(new WriteOffStock($this->update()), ['items' => [['ref' => $ref]], 'reason' => 'потеряна']);
        $this->assertSame($gone, array_intersect_key($lost['left'][0], $gone));
        $this->assertOffTheSite($product);

        $came = $this->tool(new ReceiveStock($this->update()), ['ref' => $ref, 'quantity' => 2, 'purchase_price' => 500]);
        $this->assertSame([true, true], [$came['product']['shown_on_site'], $came['product']['back_on_site']]);
        $this->assertOnTheSite($product);
        // More of what is there already changes nothing for the site.
        $this->assertArrayNotHasKey('back_on_site', $this->tool(new ReceiveStock($this->update()), ['ref' => $ref, 'quantity' => 1])['product']);

        // «Нет» said by hand hides it against its units, and then no arrival brings it back: the answer says what does.
        $said = $this->tool(new UpdateVariant($this->update()), ['variant_id' => $variant->id, 'stock_status' => 'out_of_stock']);
        $this->assertSame([Product::SOLD_OUT, true], [$said['not_shown_reason'], $said['left_site']]);
        $held = $this->tool(new ReceiveStock($this->update()), ['ref' => $ref, 'quantity' => 1]);
        $this->assertSame([Product::SOLD_OUT, []], [$held['product']['not_shown_reason'], $held['offers']]);
        $this->assertStringContainsString('more items would not bring the product to the site', $held['hint']);
        $this->assertStringContainsString(ProductCardPresenter::UNITS_NOT_FOR_SALE_LINE, app(ProductCardPresenter::class)->caption($product->fresh()));
    }

    public function test_units_deleted_as_a_mistake_in_the_chat_are_told_with_what_left_the_site(): void
    {
        config(['services.telegram.allowed_user_ids' => ['12345']]);
        $variant = $this->variant(quantity: 1);
        $update = $this->update();
        $prepared = $this->tool(new ManageDatabase($update), ['commands_json' => json_encode([['action' => 'delete', 'table' => 'stock_units',
            'selection' => ['ids' => [$variant->stockUnits()->sole()->id]]]])]);
        $this->assertOnTheSite($variant->product);

        $done = app(TelegramDatabaseOperator::class)->resolve((int) $prepared['operation_id'], 'confirm', $update);
        $this->assertStringContainsString('Ушли с сайта, нет в наличии: Samsung PM9A1 512 GB.', $done['message']);
        $this->assertOffTheSite($variant->product);
    }

    public function test_the_chat_switches_the_exception_on_and_off_and_the_product_stays_as_out_of_stock(): void
    {
        $variant = $this->variant(quantity: 0);
        $product = $variant->product;
        $set = fn (bool $on): array => $this->tool(new ManageDatabase($this->update()), ['commands_json' => json_encode([['action' => 'update',
            'table' => 'products', 'selection' => ['ids' => [$product->id]], 'values' => ['show_sold_out' => $on]]])]);

        $this->assertCount(1, $set(true)['back_on_site']);
        $this->assertTrue($product->fresh()->show_sold_out);
        $card = collect($this->props('/catalog')['products']['data'])->sole('id', $product->id);
        $this->assertSame([$variant->id, 'out_of_stock'], [$card['variant_id'], $card['stock_status']]);
        $this->assertSame('out_of_stock', $this->props("/products/{$product->slug}")['product']['variants'][0]['stock_status']);
        $this->postJson('/cart/items', ['variant_id' => $variant->id])->assertStatus(422)->assertJsonPath('reason', 'gone');
        // A word that promises units says the same while there are none: on the card, in the filter and in the figures.
        $variant->update(['stock_status' => 'in_stock']);
        $this->assertSame('out_of_stock', collect($this->props('/catalog?stock[]=out_of_stock')['products']['data'])->sole()['stock_status']);
        $this->assertSame(0, $this->props('/catalog?stock[]=in_stock')['products']['total']);
        $this->assertSame([1, 0], [$this->props('/')['stats']['products'], $this->props('/')['stats']['in_stock']]);
        $this->postJson('/cart/items', ['variant_id' => $variant->id])->assertStatus(422)->assertJsonPath('reason', 'gone');
        // The showcase's tool reads the exception too.
        StorefrontShowcase::save([$product->id]);
        $this->assertTrue($this->tool(new ManageStorefrontShowcase($this->update()), ['action' => 'show'])['products'][0]['shown_on_site']);

        $this->assertCount(1, $set(false)['left_site']);
        $this->assertOffTheSite($product);

        $instructions = (string) (new ServerAssistantAgent(new TelegramUpdate))->instructions();
        $this->assertStringContainsString('not_shown_reason=sold_out', $instructions);
        $this->assertStringContainsString('показывай товар 115 и без наличия', $instructions);
        $this->assertStringContainsString('products.show_sold_out=true', $instructions);
    }

    public function test_a_product_on_preorder_or_shown_on_purpose_does_not_leave_with_its_last_unit(): void
    {
        $preorder = $this->variant(quantity: 1);
        $preorder->update(['stock_status' => 'preorder']);
        $answer = $this->tool(new RecordSale($this->update()), ['items' => [['ref' => 'variant:'.$preorder->id, 'price' => 900]]]);
        $this->assertSame([true, false], [$answer['left'][0]['shown_on_site'], array_key_exists('left_site', $answer['left'][0])]);
        $this->assertOnTheSite($preorder->product);

        $shown = $this->variant(quantity: 1, title: 'Shown on purpose', product: ['show_sold_out' => true]);
        $answer = $this->tool(new RecordSale($this->update()), ['items' => [['ref' => 'variant:'.$shown->id, 'price' => 900]]]);
        $this->assertSame([true, false], [$answer['left'][0]['shown_on_site'], array_key_exists('left_site', $answer['left'][0])]);
        $this->get("/products/{$shown->product->slug}")->assertOk();
    }

    public function test_a_configuration_without_units_is_not_offered_beside_one_that_has_them(): void
    {
        $variant = $this->variant(quantity: 1);
        $product = $variant->product;
        // Cheaper, and by its word in stock or to be asked about: with no unit there is nothing to sell of it.
        $empty = $this->offer($product, ['sku' => 'EMPTY-512', 'price' => 100, 'quantity' => 0]);
        $asked = $this->offer($product, ['price' => 200, 'quantity' => 0, 'stock_status' => 'unknown']);

        $this->assertSame([$variant->id], array_column($this->props("/products/{$product->slug}")['product']['variants'], 'id'));
        $this->assertSame([$variant->id, 1000.0], array_values(array_intersect_key($this->props('/catalog')['products']['data'][0], ['variant_id' => 1, 'price' => 1])));
        $this->postJson('/cart/items', ['variant_id' => $empty->id])->assertStatus(422)->assertJsonPath('reason', 'gone');
        // Its code does not hide the offer beside it, and the chat's search of the site does not name it.
        $product->update(['title' => 'Samsung EMPTY-512']);
        $this->assertSame([$variant->id], array_column($this->props('/catalog?search=EMPTY-512')['products']['data'], 'variant_id'));
        $found = $this->tool(new SearchCatalog, ['query' => 'Samsung', 'active_only' => true])['products'][0];
        $this->assertSame([$variant->id, 1], [$found['variant_id'], $found['in_stock']]);

        // A unit of it comes: it is an offer by itself.
        app(StockUnits::class)->receive($asked, 1);
        $this->assertEqualsCanonicalizing([$variant->id, $asked->id], array_column($this->props("/products/{$product->slug}")['product']['variants'], 'id'));
    }

    public function test_the_header_the_first_screen_and_the_filters_count_a_product_only_while_it_has_units(): void
    {
        $components = Category::query()->where('slug', 'components')->value('id');
        $variants = [];
        foreach (['ssd' => [500, 900], 'ram' => [700]] as $slug => $prices) {
            $kind = Category::query()->updateOrCreate(['slug' => $slug], ['name' => $slug, 'parent_id' => $components, 'is_active' => true]);
            foreach ($prices as $price) {
                $variant = $this->variant(quantity: 1, title: "Kestrel {$slug} {$price}", product: ['category_id' => $kind->id]);
                $variant->update(['price' => $price, 'condition' => $price === 500 ? 'new' : 'used']);
                $variant->product->media()->create(['type' => 'image', 'disk' => 'public', 'path' => "products/kestrel-{$price}/1.webp", 'verification_status' => 'verified']);
                $variants[$price] = $variant;
            }
        }
        $id = fn (int $price): int => $variants[$price]->product_id;
        $seen = function (): array {
            $this->app->forgetScopedInstances();
            $home = $this->props('/');
            $found = $this->props('/catalog?search=kestrel')['facets'];
            // A ticked section stays; an option counts what the list would hold once it is pressed.
            $conditions = collect($this->props('/catalog?condition[]=used')['facets']['columns'])->firstWhere('key', 'condition');

            return [
                'all' => $home['board']['products'],
                'kinds' => array_map(fn (array $kind): array => [$kind['count'], $kind['lowest']['price']], array_column($home['board']['kinds'], null, 'slug')),
                'picks' => array_map(fn (array $cards): array => array_column($cards, 'id'), $home['picks']),
                'found' => array_column($found['tiles'], 'count', 'slug'),
                'conditions' => array_filter(array_column($conditions['options'], 'count', 'value')),
            ];
        };
        $whole = $seen();
        ksort($whole['kinds']);
        $this->assertSame([3, ['components' => [3, 500.0], 'ram' => [1, 700.0], 'ssd' => [2, 500.0]]], [$whole['all'], $whole['kinds']]);
        $this->assertSame([[$id(500), $id(900)], [$id(700)], [$id(500), $id(700), $id(900)]], [$whole['picks']['ssd'], $whole['picks']['ram'], $whole['picks']['components']]);
        $this->assertEquals([['ssd' => 2, 'ram' => 1], ['new' => 3, 'used' => 3]], [$whole['found'], $whole['conditions']]);

        // The cheapest drive and the only memory are sold: neither the counts, the lowest price nor the window keep them.
        foreach ([500, 700] as $price) {
            app(StockUnits::class)->sell($variants[$price]->stockUnits()->sole());
        }
        $left = $seen();
        $this->assertSame([1, ['ssd' => [1, 900.0]], ['ssd' => [$id(900)]]], [$left['all'], $left['kinds'], $left['picks']]);
        $this->assertSame([['ssd' => 1], ['used' => 1]], [array_intersect_key($left['found'], ['ssd' => 1, 'ram' => 1]), $left['conditions']]);

        // Units arrive, and everything is as it was.
        foreach ([500, 700] as $price) {
            app(StockUnits::class)->receive($variants[$price]->fresh(), 1);
        }
        $back = $seen();
        ksort($back['kinds']);
        $this->assertSame($whole, $back);
    }

    public function test_a_cart_keeps_the_line_of_a_sold_out_product_greyed_and_without_a_link(): void
    {
        $variant = $this->variant(quantity: 1);
        $cart = Cart::query()->create();
        CartItem::query()->create(['cart_id' => $cart->id, 'product_variant_id' => $variant->id, 'quantity' => 1]);
        $line = fn (): array => array_intersect_key(app(Carts::class)->sheet($cart->fresh())['lines'][0], ['state' => 1, 'counted' => 1, 'url' => 1, 'others_url' => 1]);
        $this->assertNotNull($line()['url']);
        $this->assertSame(1, app(Carts::class)->overview([$cart->fresh()])[$cart->id]['lines'][0]['counted']);

        app(StockUnits::class)->sell($variant->stockUnits()->sole());
        $this->assertEquals(['state' => 'gone', 'counted' => 0, 'url' => null, 'others_url' => null], $line());
        app(StockUnits::class)->receive($variant->fresh(), 1);
        $this->assertNotNull($line()['url']);
    }

    public function test_the_admin_says_a_sold_out_product_is_not_on_the_site_and_when_it_returns(): void
    {
        $this->admin();
        $soldOut = $this->variant(quantity: 0)->product;
        $here = $this->variant(quantity: 1, title: 'In stock')->product;
        // It has a unit, on a configuration without a price: an arrival would not bring it back.
        $held = $this->variant(quantity: 0, title: 'Units not for sale')->product;
        $this->offer($held, ['price' => null, 'quantity' => 1]);
        $exception = $this->variant(quantity: 0, title: 'Shown on purpose', product: ['show_sold_out' => true])->product;

        $list = Livewire::test(ListProducts::class);
        foreach ([[$soldOut, 'sold_out'], [$held, 'sold_out'], [$here, 'visible'], [$exception, 'visible']] as [$product, $state]) {
            $list->assertTableColumnStateSet('visibility', $state, $product);
        }
        $list->set('activeTab', 'visible')->assertCanSeeTableRecords([$here, $exception])->assertCanNotSeeTableRecords([$soldOut, $held]);
        $list->set('activeTab', 'sold_out')->assertCanSeeTableRecords([$soldOut, $held, $exception])->assertCanNotSeeTableRecords([$here]);

        Livewire::test(EditProduct::class, ['record' => $soldOut->id])->assertActionHidden('openCatalog')->assertSee('Показывать и без наличия')
            ->assertSee('Не на сайте: нет в наличии. Товар вернётся на сайт сам, когда придут штуки.');
        Livewire::test(EditProduct::class, ['record' => $held->id])->assertSee('Не на сайте: штуки есть, но их конфигурация без цены')
            ->assertDontSee('когда придут штуки.');
        Livewire::test(EditProduct::class, ['record' => $here->id])->assertActionVisible('openCatalog')->assertDontSee('Не на сайте:');
        Livewire::test(ViewProduct::class, ['record' => $soldOut->id])->assertSee('Не на сайте: нет в наличии')->assertDontSee('Показывать и без наличия');
        Livewire::test(ViewProduct::class, ['record' => $exception->id])->assertSee('Показывать и без наличия');
        // The showcase page says why the start page would skip it.
        $options = (fn ($products): array => $this->options($products))->call(Livewire::test(StorefrontShowcasePage::class)->instance(),
            Product::query()->whereKey([$soldOut->id, $here->id, $exception->id])->withPricedOffer()->get());
        $this->assertSame([true, false, false], array_map(fn (Product $product): bool => str_contains($options[(string) $product->id], 'нет в наличии'), [$soldOut, $here, $exception]));

        // Back on sale without units it is not on the site yet, and the report says so.
        $soldOut->takeOffSale();
        Livewire::test(EditProduct::class, ['record' => $soldOut->id])->callAction('putBackOnSale');
        $this->assertSame('Штук в наличии нет: на сайт он вернётся сам, когда они придут.', $this->told());
        Livewire::test(ListProducts::class)->callTableBulkAction('putBackOnSale', [$soldOut, $here]);
        $this->assertSame('Без штук в наличии: 1 — на сайт вернутся сами, когда придут штуки.', $this->told());
    }

    public function test_the_bots_card_and_status_name_the_reason(): void
    {
        config(['services.telegram.proxy_url' => 'https://shop.example']);
        $product = $this->variant(quantity: 0)->product;
        // A word kept from before does not make the card say «в наличии» of nothing.
        $product->variants()->update(['stock_status' => 'in_stock']);

        $caption = app(ProductCardPresenter::class)->caption($product);
        $this->assertStringContainsString("1 000 CZK · Нет в наличии\n".ProductCardPresenter::SOLD_OUT_LINE, $caption);
        $this->assertStringNotContainsString('/products/', $caption);
        $this->assertSame("✅ Товар #{$product->id} ".ProductCardPresenter::SAVED_SOLD_OUT, ProductCardPresenter::published($product));
        $this->assertStringContainsString('На сайте он появится сам, когда придут штуки.', app(CatalogTelegramNavigation::class)->saleNote($product));
        $catalog = $this->tool(new GetSystemStatus, [])['catalog'];
        $this->assertSame([0, 0, 1], [$catalog['shown_on_site'], $catalog['waiting_for_price'], $catalog['sold_out']]);
        // The search of everything finds it with its reason; the search of what the site shows does not.
        $this->assertSame(Product::SOLD_OUT, $this->tool(new SearchCatalog, ['query' => 'Samsung'])['products'][0]['not_shown_reason']);
        $this->assertSame(0, $this->tool(new SearchCatalog, ['query' => 'Samsung', 'active_only' => true])['count']);
    }

    public function test_a_product_that_also_lacks_units_is_not_promised_to_the_site_for_its_price_or_its_switch_alone(): void
    {
        $this->admin();
        $cards = app(ProductCardPresenter::class);
        $navigation = app(CatalogTelegramNavigation::class);
        $noPrice = ['price' => null];
        $switchedOff = ['is_active' => false];
        // What the product lacks beside units, its stock, whether the exception is on, and whether the cure alone is enough.
        $cases = [
            [$noPrice, ['quantity' => 0, 'stock_status' => 'out_of_stock'], false, false],
            [$switchedOff, ['quantity' => 0, 'stock_status' => 'out_of_stock'], false, false],
            // Units marked «нет» by hand are not for sale: more than the price is needed there as well.
            [$noPrice, ['quantity' => 2, 'stock_status' => 'out_of_stock'], false, false],
            [$noPrice, ['quantity' => 1, 'stock_status' => 'in_stock'], false, true],
            [$switchedOff, ['quantity' => 1, 'stock_status' => 'in_stock'], false, true],
            [$noPrice, ['quantity' => 0, 'stock_status' => 'preorder'], false, true],
            [$switchedOff, ['quantity' => 0, 'stock_status' => 'preorder'], false, true],
            [$noPrice, ['quantity' => 0, 'stock_status' => 'out_of_stock'], true, true],
        ];
        foreach ($cases as $index => [$lack, $stock, $exception, $enough]) {
            $variant = $this->variant(quantity: 0, title: "Waiting {$index}", product: ['show_sold_out' => $exception]);
            // Written past the model: a word chosen by hand stays as it is beside its number.
            DB::table('product_variants')->where('id', $variant->id)->update([...$lack, ...$stock]);
            $product = $variant->product->fresh();
            $unpriced = $lack === $noPrice;
            $this->assertSame($unpriced ? Product::NO_PRICE : Product::PRICED_VARIANT_INACTIVE, $product->notShownReason());

            [$line, $saved] = match (true) {
                $unpriced && $enough => [ProductCardPresenter::NO_PRICE_LINE, ProductCardPresenter::SAVED_WITHOUT_PRICE],
                $unpriced => [ProductCardPresenter::NO_PRICE_NOR_STOCK_LINE, ProductCardPresenter::SAVED_WITHOUT_PRICE_NOR_STOCK],
                $enough => [ProductCardPresenter::VARIANT_OFF_LINE, ProductCardPresenter::SAVED_VARIANT_OFF],
                default => [ProductCardPresenter::VARIANT_OFF_NOR_STOCK_LINE, ProductCardPresenter::SAVED_VARIANT_OFF_NOR_STOCK],
            };
            $this->assertStringContainsString($line, $cards->caption($product), "case {$index}");
            $this->assertSame("✅ Товар #{$product->id} {$saved}", ProductCardPresenter::published($product), "case {$index}");
            $this->assertStringContainsString($enough ? '— и он появится. ' : '— и он появится, когда будет в наличии. ', $navigation->saleNote($product), "case {$index}");
            Livewire::test(EditProduct::class, ['record' => $product->id])
                ->assertSee($enough ? 'и товар появится на сайте.' : ($unpriced ? 'и товар появится на сайте, когда будет в наличии.' : 'и товар появится на сайте, когда она будет в наличии.'));

            // What the texts promise is what the cure does.
            DB::table('product_variants')->where('id', $variant->id)->update($unpriced ? ['price' => 500] : ['is_active' => true]);
            $this->assertSame($enough ? null : Product::SOLD_OUT, $product->fresh()->notShownReason(), "case {$index}");
        }

        // The same for a configuration without a price in a product the site shows.
        $shown = $this->variant(quantity: 1, title: 'Shown')->product;
        foreach ([[0, 'out_of_stock', false], [1, 'in_stock', true], [0, 'preorder', true]] as [$quantity, $word, $enough]) {
            $offer = $this->offer($shown, ['condition' => 'new', 'price' => null, 'quantity' => $quantity, 'stock_status' => $word]);
            $this->assertSame("✅ Товар #{$shown->id}: ".($enough ? ProductCardPresenter::VARIANT_SAVED_WITHOUT_PRICE
                : ProductCardPresenter::VARIANT_SAVED_WITHOUT_PRICE_NOR_STOCK), ProductCardPresenter::published($shown, $offer));
            $this->assertStringContainsString($enough ? ProductCardPresenter::VARIANT_NO_PRICE_LINE
                : ProductCardPresenter::VARIANT_NO_PRICE_NOR_STOCK_LINE, $cards->caption($shown->fresh(), condition: 'new'));
            $offer->delete();
        }
        $this->assertStringContainsString('Предзаказу (stock_status=preorder)', (string) (new ServerAssistantAgent(new TelegramUpdate))->instructions());
    }

    private function assertOnTheSite(Product $product): void
    {
        $this->assertSame([true, true, true, true, 200], $this->seen($product));
    }

    /** Nowhere a buyer looks, and its own address answers with the shop's «not found» page. */
    private function assertOffTheSite(Product $product): void
    {
        $this->assertSame([false, false, false, false, 404], $this->seen($product));
    }

    /** @return array{bool, bool, bool, bool, int} in the catalog, on the start page, in the suggestions, in the sitemap, and its page */
    private function seen(Product $product): array
    {
        $this->app->forgetScopedInstances();
        $address = "/products/{$product->slug}";

        return [
            in_array($product->id, array_column($this->props('/catalog')['products']['data'], 'id'), true),
            in_array($product->id, array_column($this->props('/')['arrivals'], 'id'), true),
            str_contains($this->getJson('/search/suggest?q='.urlencode($product->title))->assertOk()->getContent(), $product->slug),
            str_contains((string) $this->get('/sitemap.xml')->assertOk()->getContent(), $address),
            $this->get($address)->getStatusCode(),
        ];
    }

    /**
     * Decision of 2026-12-30: units that came to a product off sale are not on the site, and whoever brought them is told so,
     * with the button that puts it back. The product stays off sale until a person says otherwise.
     */
    public function test_units_that_come_to_a_product_off_sale_are_told_to_be_off_the_site_with_the_way_back(): void
    {
        $this->admin();
        $variant = $this->variant(quantity: 0, product: ['is_active' => false]);
        $product = $variant->product;
        $asleep = 'Товар снят с продажи: на сайте его нет.';
        $came = ['quantity' => 1, 'purchase_price' => 500];

        // The window promises nothing of the site, and says it of the product chosen before anything is written.
        $window = Livewire::test(ListStockUnits::class)->mountAction('recordPurchase');
        $this->assertStringNotContainsString('на сайте вырастет', (string) $window->instance()->getMountedAction()->getModalDescription());
        $window->assertMountedActionModalDontSee('Товар снят с продажи')->setActionData(['variant_id' => $variant->id, ...$came])
            ->assertMountedActionModalSee('Товар снят с продажи: на сайте штуки не появятся, пока его не вернут в продажу.')
            ->callMountedAction()->assertHasNoActionErrors();
        [$said, $buttons] = $this->toldWithButtons();
        $this->assertStringContainsString($asleep, $said);
        $this->assertSame(['putBackOnSale', 'open'], array_column($buttons, 'name'));
        $this->assertSame(['put-back-on-sale', ['product' => $product->id]], [$buttons[0]['event'], $buttons[0]['eventData']]);
        $this->assertFalse($product->fresh()->isOnSale());

        // The product's own page: the button of the configuration, and a quantity typed up in the form.
        $page = Livewire::test(EditProduct::class, ['record' => $product->id]);
        $key = array_key_first($page->get('data.variants'));
        $page->callAction(TestAction::make('purchaseVariant')->schemaComponent('variants')->arguments(['item' => $key]), data: $came)->assertHasNoActionErrors();
        $this->assertStringContainsString($asleep, $this->told());
        Livewire::test(ListProducts::class)->mountTableAction('editCommercial', $product)
            ->setTableActionData(['quantity' => 5])->callMountedTableAction()->assertHasNoTableActionErrors();
        $this->assertSame($asleep, $this->told());

        // The button of the notice reaches the page it stands on, and the open form may still be saved.
        $page = Livewire::test(EditProduct::class, ['record' => $product->id])->dispatch('put-back-on-sale', product: $product->id);
        $this->assertSame('', $this->told());
        $this->assertOnTheSite($product);
        $page->call('save')->assertHasNoFormErrors();
        $this->assertTrue($product->fresh()->isOnSale());
        $product->takeOffSale();
        Livewire::test(ListStockUnits::class)->dispatch('put-back-on-sale', product: $product->id);
        $this->assertTrue($product->fresh()->isOnSale());

        // Nothing is said where nothing is unexpected: units came to a product on sale, or left one off sale.
        session()->forget(['filament.claimed_notifications', 'filament.notifications']);
        Livewire::test(ListStockUnits::class)->callAction('recordPurchase', data: ['variant_id' => $variant->id, ...$came])->assertHasNoActionErrors();
        $this->assertStringNotContainsString('снят с продажи', $this->told());
        $product->fresh()->takeOffSale();
        Livewire::test(ListStockUnits::class)->callAction(TestAction::make('writeOff')->table($variant->stockUnits()->inStock()->first()), data: ['reason' => 'Потеряна']);
        $this->assertStringNotContainsString('снят с продажи', $this->told());
    }

    public function test_every_way_units_come_to_a_product_off_sale_offers_to_put_it_back(): void
    {
        $this->admin();
        $variant = $this->variant(quantity: 1, product: ['is_active' => false]);
        $product = $variant->product;
        $promise = 'Товар снят с продажи: на сайте штуки не появятся, пока его не вернут в продажу.';
        $toldTheWayBack = function (string $by) use ($product): void {
            [$said, $buttons] = $this->toldWithButtons();
            $this->assertStringContainsString('Товар снят с продажи: на сайте его нет.', $said, $by);
            $this->assertSame([['put-back-on-sale', ['product' => $product->id]]],
                array_map(fn (array $button): array => [$button['event'], $button['eventData']], array_values(array_filter($buttons, fn (array $button): bool => $button['name'] === 'putBackOnSale'))), $by);
            $this->assertFalse($product->fresh()->isOnSale(), $by);
        };

        Livewire::test(ListProducts::class)->mountTableAction('editCommercial', $product)
            ->setTableActionData(['quantity' => 2])->callMountedTableAction()->assertHasNoTableActionErrors();
        $toldTheWayBack('a typed quantity');

        $page = Livewire::test(EditProduct::class, ['record' => $product->id]);
        $key = array_key_first($page->get('data.variants'));
        $page->set("data.variants.$key.quantity", 3)->call('save')->assertHasNoFormErrors();
        $this->assertSame(3, (int) $variant->fresh()->quantity);
        $toldTheWayBack('the form of the product');

        // From the configuration's row the product is known, and the window says it at once.
        Livewire::test(EditProduct::class, ['record' => $product->id])
            ->mountAction(TestAction::make('purchaseVariant')->schemaComponent('variants')->arguments(['item' => $key]))->assertMountedActionModalSee($promise);

        // A unit put back, in the stock and in the history of purchases: neither window promises the site.
        foreach ([ListStockUnits::class, ListPurchases::class] as $list) {
            $unit = $variant->stockUnits()->inStock()->first();
            app(StockUnits::class)->sell($unit, '900');
            Livewire::test($list)->set('activeTab', 'all')->mountAction(TestAction::make('restore')->table($unit))
                ->assertMountedActionModalSee($promise)->assertMountedActionModalDontSee('вырастет')->callMountedAction();
            $this->assertSame(StockUnit::IN_STOCK, $unit->fresh()->status);
            $toldTheWayBack(class_basename($list));
        }

        // A sale that did not happen.
        app(StockUnits::class)->sell($variant->stockUnits()->inStock()->first(), '900');
        Livewire::test(ListSales::class)->mountTableAction('cancelSale', Sale::query()->latest('id')->first())
            ->assertMountedActionModalSee($promise)->assertMountedActionModalDontSee('вырастет')->callMountedTableAction();
        $toldTheWayBack('a cancelled sale');

        // On sale nothing of it is said, and the first unit back brings the product to the site.
        $product->fresh()->putBackOnSale();
        $variant->stockUnits()->inStock()->get()->each(fn (StockUnit $unit) => app(StockUnits::class)->sell($unit, '900'));
        $this->assertOffTheSite($product);
        Livewire::test(ListStockUnits::class)->set('activeTab', 'sold')->mountAction(TestAction::make('restore')->table($variant->stockUnits()->first()))
            ->assertMountedActionModalSee('Штука снова будет в наличии.')->assertMountedActionModalDontSee('Товар снят с продажи')->callMountedAction();
        $this->assertSame(self::BACK, $this->told());
        $this->assertOnTheSite($product);
    }

    public function test_units_of_several_products_off_sale_are_told_by_name(): void
    {
        $this->admin();
        $lines = [];
        foreach (['Sleeps first' => false, 'Sleeps second' => false, 'Awake' => true] as $title => $active) {
            $variant = $this->variant(quantity: 2, title: $title, product: ['is_active' => $active]);
            $lines[] = ['variant_id' => $variant->id, 'quantity' => 1, 'price' => 900];
        }
        $sale = app(Sales::class)->record($lines);

        Livewire::test(ListSales::class)->mountTableAction('cancelSale', $sale)
            ->assertMountedActionModalSee('Сняты с продажи, на сайте их штуки не появятся: Sleeps first, Sleeps second.')->callMountedTableAction();
        [$said, $buttons] = $this->toldWithButtons();
        $this->assertStringContainsString('Сняты с продажи, на сайте их нет: Sleeps first, Sleeps second.', $said);
        // One button cannot say which: they are put back in their list.
        $this->assertSame([], $buttons);
    }

    public function test_the_button_of_the_notice_works_on_every_page_that_may_show_it(): void
    {
        $this->admin();
        $product = $this->variant(quantity: 1)->product;
        foreach ([ListProducts::class, ListStockUnits::class, ListPurchases::class, ListSales::class, EditProduct::class] as $page) {
            $product->fresh()->takeOffSale();
            Livewire::test($page, $page === EditProduct::class ? ['record' => $product->id] : [])->dispatch('put-back-on-sale', product: $product->id);
            $this->assertTrue($product->fresh()->isOnSale(), $page);
        }
    }

    public function test_the_button_of_an_old_notice_does_nothing_for_a_product_already_on_sale(): void
    {
        $this->admin();
        $product = $this->variant(quantity: 1)->product;
        $this->assertTrue($product->isOnSale());

        Livewire::test(ListStockUnits::class)->dispatch('put-back-on-sale', product: $product->id)->assertNotNotified();
    }

    public function test_the_button_of_the_notice_puts_back_only_what_the_person_may_edit(): void
    {
        $this->admin();
        $product = $this->variant(quantity: 1, product: ['is_active' => false])->product;
        // The event of the button may be sent by any page that is open: the right is asked where the product is written.
        Gate::policy(Product::class, (new class
        {
            public function update(): bool
            {
                return false;
            }
        })::class);

        Livewire::test(ListStockUnits::class)->dispatch('put-back-on-sale', product: $product->id)->assertNotNotified();
        $this->assertFalse($product->fresh()->isOnSale());
    }

    public function test_a_confirmed_batch_in_the_chat_says_that_units_came_to_a_product_off_sale(): void
    {
        $asleep = $this->variant(quantity: 1, product: ['is_active' => false]);
        $slip = $this->variant(quantity: 2, title: 'Counted twice');
        $unit = $asleep->stockUnits()->sole();
        app(StockUnits::class)->sell($unit, '900');
        $update = $this->update();
        $prepared = $this->tool(new ManageDatabase($update), ['commands_json' => json_encode([
            ['action' => 'delete', 'table' => 'stock_units', 'selection' => ['ids' => [$slip->stockUnits()->first()->id]]],
            ['action' => 'update', 'table' => 'stock_units', 'selection' => ['ids' => [$unit->id]], 'values' => ['status' => 'in_stock']],
        ])]);

        $done = app(TelegramDatabaseOperator::class)->resolve((int) $prepared['operation_id'], 'confirm', $update);
        $this->assertStringContainsString("Сняты с продажи, на сайте их нет: Samsung PM9A1 512 GB. Вернуть: «верни в продажу {$asleep->product_id}».", $done['message']);
    }

    public function test_the_chat_says_that_units_came_to_a_product_off_sale(): void
    {
        $asleep = $this->variant(quantity: 0, product: ['is_active' => false]);
        $awake = $this->variant(quantity: 1, title: 'On sale');

        $came = $this->tool(new ReceiveStock($this->update()), ['ref' => 'variant:'.$asleep->id, 'quantity' => 1, 'purchase_price' => 500]);
        $this->assertSame([true, false, 'off_sale'], [$came['product']['still_off_sale'], $came['product']['on_sale'], $came['product']['not_shown_reason']]);
        // A sale that did not happen, corrected in the books: the unit is back in stock, the product is still off sale.
        $unit = $asleep->stockUnits()->sole();
        app(StockUnits::class)->sell($unit, '900');
        $operator = app(DatabaseOperatorService::class);
        $written = $operator->execute($operator->prepare([['action' => 'update', 'table' => 'stock_units',
            'selection' => ['filters' => [['column' => 'code', 'operator' => '=', 'value' => $unit->code]]], 'values' => ['status' => 'in_stock']]]));
        $this->assertSame([$asleep->product_id], array_column($written['still_off_sale'], 'product_id'));
        $came = $this->tool(new ReceiveStock($this->update()), ['ref' => 'variant:'.$awake->id, 'quantity' => 1, 'purchase_price' => 500]);
        $this->assertArrayNotHasKey('still_off_sale', $came['product']);
        $this->assertStringContainsString('still_off_sale=true', (string) (new ServerAssistantAgent($this->update()))->instructions());
    }

    public function test_the_tools_that_bring_units_tell_the_assistant_what_still_off_sale_means(): void
    {
        $this->assertStringContainsString('still_off_sale=true: these items came to a product off sale, so the site still does not show it - say so and offer to put it back on sale',
            (string) (new ReceiveStock($this->update()))->description());
        $this->assertStringContainsString('still_off_sale names products off sale that units came to: they are not on the site, say so and offer to put them back on sale',
            (string) (new ManageDatabase($this->update()))->description());
    }

    /** @return array{0: string, 1: list<array<string, mixed>>} what the last notification said, and its buttons */
    private function toldWithButtons(): array
    {
        $sent = session()->pull('filament.claimed_notifications') ?? session()->pull('filament.notifications', []);
        $this->assertNotEmpty($sent);

        return [(string) (end($sent)['body'] ?? ''), array_values(end($sent)['actions'] ?? [])];
    }

    /** What the last notification of the admin said under its title; empty when it said nothing there. */
    private function told(): string
    {
        // Filament 5.12 keeps them in its mailbox in the cache, no longer in the session.
        $mailbox = app(NotificationMailbox::class);
        $mailbox->flush();
        $sent = $mailbox->pull();
        $this->assertNotEmpty($sent);

        return (string) (end($sent)['body'] ?? '');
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

    private function update(): TelegramUpdate
    {
        static $number = 960000;
        config(['services.telegram.allowed_user_ids' => ['12345']]);

        return TelegramUpdate::query()->create(['update_id' => ++$number, 'chat_id' => '98765', 'telegram_user_id' => '12345',
            'message_id' => $number, 'text' => 'Stock', 'payload' => [], 'status' => 'processing']);
    }

    private function variant(int $quantity, string $title = 'Samsung PM9A1 512 GB', array $product = []): ProductVariant
    {
        $created = Product::query()->create(['title' => $title, 'slug' => str($title)->slug()->toString(),
            'category_id' => Category::query()->where('slug', 'components')->value('id'), 'product_type' => 'component',
            'status' => 'published', 'is_active' => true, 'published_at' => now(), ...$product]);

        return $this->offer($created, ['quantity' => $quantity, 'stock_status' => $quantity > 0 ? 'in_stock' : 'out_of_stock', 'is_default' => true]);
    }

    private function offer(Product $product, array $attributes): ProductVariant
    {
        return $product->variants()->create(['condition' => 'used', 'price' => 1000, 'currency' => 'CZK', 'stock_status' => 'in_stock',
            'is_default' => false, 'is_active' => true, ...$attributes]);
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
