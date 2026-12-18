<?php

namespace Tests\Feature;

use App\Ai\Agents\ServerAssistantAgent;
use App\Ai\Tools\ManageCart;
use App\Ai\Tools\RecordSale;
use App\Exceptions\CartRefused;
use App\Filament\Resources\Carts\CartResource;
use App\Filament\Resources\Carts\Pages\ListCarts;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Sales\Pages\ListSales;
use App\Models\AppSetting;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\CustomerGroupPrice;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\StockUnit;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Catalog\Carts;
use App\Services\Catalog\CustomerPricing;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Laravel\Ai\Tools\Request;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Decision of 2026-12-17, the shop's side of the cart: the shop puts a cart together from ticked products and sends
 * its address, takes a cart a customer sent and sells it, and sees what carts there are - in the admin and in the chat
 * alike, through the cart's one service. A customer's cart is counted at the prices that customer sees on its page.
 */
class CartShopTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string>|null the queries recorded, once something listens */
    private ?array $log = null;

    private bool $recording = false;

    public function test_an_address_means_the_same_cart_however_it_is_written(): void
    {
        $cart = Cart::query()->create(['note' => 'Ivan']);
        $code = $cart->code;
        foreach (["https://shop.example.cz/cart/{$code}", "http://127.0.0.1:8124/cart/{$code}/", "shop.example.cz/cart/{$code}?utm=x#top",
            "/cart/{$code}", "cart/{$code}", "  {$code}  ", strtoupper($code), 'HTTPS://SHOP.EXAMPLE.CZ/CART/'.strtoupper($code),
            "Корзина: https://shop.example.cz/cart/{$code}"] as $written) {
            $this->assertSame($code, Carts::codeOf($written), $written);
            $this->assertTrue($cart->is(Carts::byAddress($written)), $written);
        }
        // Not an address of a cart, or a code nobody has: nothing is found, and a code that cannot be one is not looked up.
        foreach (['', '   ', 'https://shop.example.cz/products/'.$code, 'https://shop.example.cz/cart/'.$code.'x', 'abc', null, ['x']] as $other) {
            $this->assertNull(Carts::codeOf($other), json_encode($other));
        }
        $this->assertNull(Carts::byAddress('https://shop.example.cz/cart/aaaaaaaaaa'));

        // The address the shop sends is its public one, whatever address the admin was opened by.
        $this->assertSame(url('/cart/'.$code), app(Carts::class)->address($cart));
        AppSetting::put(AppSetting::TELEGRAM_PROXY_URL, 'https://shop.example.cz/');
        $this->app->forgetScopedInstances();
        $this->assertSame("https://shop.example.cz/cart/{$code}", app(Carts::class)->address($cart));
    }

    /**
     * Rule 6: the shop counts a customer's cart at the prices that customer sees on the cart's page - their group's
     * where it has one - and any other cart at the ordinary prices; a group or a customer no longer in use sees the
     * ordinary ones. The shop asks the same rule for a given customer instead of copying it.
     */
    public function test_a_customers_cart_is_counted_at_the_prices_that_customer_sees(): void
    {
        $drive = $this->offer($this->product('Samsung PM9A1 512 GB'), ['price' => 1000, 'quantity' => 5]);
        $memory = $this->offer($this->product('Kingston Fury 16 GB'), ['price' => 600, 'quantity' => 5]);
        $group = CustomerGroup::query()->create(['name' => 'Wholesale']);
        CustomerGroupPrice::query()->create(['customer_group_id' => $group->id, 'product_variant_id' => $drive->id, 'price' => 800]);
        $partner = $this->customer('Ivan Novák', $group);
        $carts = app(Carts::class);
        $theirs = $carts->compose([['variant_id' => $drive->id, 'quantity' => 2], ['variant_id' => $memory->id, 'quantity' => 1]], $partner->id, null);
        $anyone = $carts->compose([['variant_id' => $drive->id, 'quantity' => 2], ['variant_id' => $memory->id, 'quantity' => 1]], null, 'Petra');

        $sums = fn (): array => collect($carts->overview(Cart::query()->with('customer.group')->orderBy('id')->get()))
            ->map(fn (array $cart): float => $cart['totals'][0]['sum'])->values()->all();
        $this->assertSame([2200.0, 2600.0], $sums());
        // The same sum the customer reads on the cart's page, signed in.
        $this->actingAs($partner, 'customer');
        $this->app->forgetScopedInstances();
        $this->assertSame(2200.0, app(Carts::class)->sheet($theirs)['totals'][0]['sum']);
        $this->assertSame(['price' => 800.0, 'regular_price' => 1000.0], CustomerPricing::seenBy($partner)->for($drive));

        $group->update(['is_active' => false]);
        $this->assertSame([2600.0, 2600.0], $sums());
        $group->update(['is_active' => true]);
        $partner->update(['is_active' => false]);
        $this->assertSame([2600.0, 2600.0], $sums());
        $this->assertNull(CustomerPricing::groupOf($partner));
        $this->assertSame(1000.0, CustomerPricing::ofGroup(null)->for($drive)['price']);
        $this->assertTrue($anyone->fresh()->items()->exists());
    }

    public function test_products_ticked_in_the_list_make_a_cart_to_send_and_the_window_gives_its_address(): void
    {
        $this->admin();
        AppSetting::put(AppSetting::TELEGRAM_PROXY_URL, 'https://shop.example.cz');
        $laptop = $this->product('Lenovo ThinkPad T14');
        $plain = $this->offer($laptop, ['price' => 12990, 'quantity' => 2, 'is_default' => true]);
        $cheap = $this->offer($laptop, ['price' => 10990, 'quantity' => 1, 'condition' => 'used', 'name' => '16 GB']);
        $this->offer($laptop, ['price' => 9990, 'quantity' => 0, 'condition' => 'used', 'name' => '8 GB', 'stock_status' => 'out_of_stock']);
        $monitor = $this->product('Dell P2422H');
        $screen = $this->offer($monitor, ['price' => 3490, 'quantity' => 3]);
        $sleeping = $this->product('HP EliteDesk 800', ['is_active' => false]);
        $this->offer($sleeping, ['price' => 5000, 'quantity' => 1]);
        $customer = $this->customer('Ivan Novák');

        $list = Livewire::test(ListProducts::class)->assertTableBulkActionExists('makeCart');
        $list->mountTableBulkAction('makeCart', [$laptop, $monitor, $sleeping]);
        $data = fn (): array => $list->instance()->mountedActions[0]['data'];
        // A line for each product that can be bought, with the offer its card shows first - the cheapest on sale; a
        // product that cannot be bought is named above the lines and left out. The form says nothing is reserved.
        $this->assertSame('HP EliteDesk 800', $data()['left_out']);
        $this->assertEquals([$laptop->id => $cheap->id, $monitor->id => $screen->id],
            collect($data()['lines'])->mapWithKeys(fn (array $line): array => [(int) $line['product_id'] => (int) $line['variant_id']])->sortKeys()->all());
        $this->assertSame([$cheap->id, $plain->id], Carts::offersOf($laptop->fresh())->pluck('id')->all());
        $this->assertStringContainsString(__('Товар не резервируется.'), $list->instance()->getMountedAction()->getModalDescription());
        $line = fn (Product $product): string => (string) collect($data()['lines'])->search(fn (array $line): bool => (int) $line['product_id'] === $product->id);
        [$first, $second] = [$line($laptop), $line($monitor)];

        // An offer that stopped selling while the window was open is refused under its own line, and nothing is written.
        $monitor->takeOffSale();
        $list->setTableBulkActionData(['lines' => [$first => ['variant_id' => $plain->id, 'quantity' => 2], $second => ['quantity' => 3]],
            'customer_id' => $customer->id])->callMountedTableBulkAction()->assertHasTableBulkActionErrors(["lines.{$second}.variant_id"]);
        $this->assertSame(0, Cart::query()->count());
        $monitor->putBackOnSale();

        $list->callMountedTableBulkAction()->assertHasNoTableBulkActionErrors();
        $cart = Cart::query()->sole();
        $this->assertEquals([$plain->id => 2, $screen->id => 3], $cart->items()->pluck('quantity', 'product_variant_id')->sortKeys()->all());
        $this->assertSame([$customer->id, null], [$cart->customer_id, $cart->note]);
        // What comes back is a window of its own with the address a customer can open, to copy or to open; it stays.
        $this->assertSame([['cartMade', ['code' => $cart->code]]], array_map(fn (array $action): array => [$action['name'], $action['arguments']],
            $list->instance()->mountedActions));
        $this->assertSame("https://shop.example.cz/cart/{$cart->code}", $data()['address']);
        $made = $list->instance()->getMountedAction();
        $footer = $made->getExtraModalFooterActions();
        $this->assertSame(['copyCartAddress', 'openCart'], array_keys($footer));
        $this->assertSame("https://shop.example.cz/cart/{$cart->code}", $footer['openCart']->getUrl());
        $this->assertTrue($footer['openCart']->shouldOpenUrlInNewTab());
        $this->assertFalse($made->isModalClosedByClickingAway());
        // Nothing is reserved.
        $this->assertSame([2, 3], [(int) $plain->fresh()->quantity, (int) $screen->fresh()->quantity]);

        // Nobody named: the cart is made all the same and says that the shop made it, so the shop's list has it.
        $quick = Livewire::test(ListProducts::class);
        $quick->mountTableBulkAction('makeCart', [$monitor]);
        $quick->callMountedTableBulkAction()->assertHasNoTableBulkActionErrors();
        $unnamed = Cart::query()->latest('id')->first();
        $this->assertSame([null, __('Собрана магазином'), false], [$unnamed->customer_id, $unnamed->note, $unnamed->isAnonymous()]);
    }

    public function test_the_sale_form_takes_a_cart_by_its_address_or_by_its_code(): void
    {
        $this->admin();
        $drive = $this->offer($this->product('Samsung PM9A1 512 GB'), ['price' => 1000, 'quantity' => 3]);
        $memory = $this->offer($this->product('Kingston Fury 16 GB'), ['price' => 600, 'quantity' => 2]);
        $cart = app(Carts::class)->compose([['variant_id' => $drive->id, 'quantity' => 2], ['variant_id' => $memory->id, 'quantity' => 1]], null, 'Petra');
        $stamp = $cart->fresh()->updated_at;

        // The address as a customer sent it - another host, capitals, spaces around: the empty line gives way to the cart's.
        $list = Livewire::test(ListSales::class)->mountAction('recordSale');
        $data = function () use (&$list): array {
            return $list->instance()->mountedActions[0]['data'];
        };
        $this->assertSame([null], array_column($data()['lines'], 'variant_id'));
        $list->setActionData(['cart' => '  HTTPS://Shop.Example.cz/cart/'.strtoupper($cart->code).'/ ']);
        $this->assertSame([[$drive->id, 2, 1000.0], [$memory->id, 1, 600.0]], $this->shown($data()['lines']));
        $this->assertSame([__('Из корзины взято: :count шт.', ['count' => 3]), ''], [$data()['cart_taken'], $data()['cart_missing']]);

        // The bare code fills the same lines; a wrong address is said under the field, and the lines stay.
        $list = Livewire::test(ListSales::class)->mountAction('recordSale')->setActionData(['cart' => $cart->code]);
        $this->assertSame([[$drive->id, 2, 1000.0], [$memory->id, 1, 600.0]], $this->shown($data()['lines']));
        $list->setActionData(['cart' => 'https://shop.example.cz/cart/zzzzzzzzzz']);
        $this->assertSame(['', __('По этому адресу корзины нет.')], [$data()['cart_taken'], $data()['cart_missing']]);
        $this->assertCount(2, $data()['lines']);

        // The sale written from it takes the items; the cart itself does not change.
        $list->setActionData(['cart' => $cart->code, 'payment_method' => Sale::CASH])->callMountedAction()->assertHasNoActionErrors();
        $sale = Sale::query()->sole();
        $this->assertSame(['1000.00', '1000.00', '600.00'], $sale->units()->orderBy('sold_price', 'desc')->pluck('sold_price')->all());
        $this->assertSame([1, 1], [(int) $drive->fresh()->quantity, (int) $memory->fresh()->quantity]);
        $this->assertSame([$drive->id => 2, $memory->id => 1], $cart->items()->orderBy('id')->pluck('quantity', 'product_variant_id')->all());
        $this->assertEquals($stamp, $cart->fresh()->updated_at);
        // Its code is not kept: the sale remembers it only when the operator writes it in the note.
        $this->assertNull($sale->note);
    }

    public function test_a_cart_of_a_customer_of_a_group_brings_the_customer_and_the_groups_prices(): void
    {
        $this->admin();
        $drive = $this->offer($this->product('Samsung PM9A1 512 GB'), ['price' => 1000, 'quantity' => 3]);
        $memory = $this->offer($this->product('Kingston Fury 16 GB'), ['price' => 600, 'quantity' => 2]);
        $group = CustomerGroup::query()->create(['name' => 'Wholesale']);
        CustomerGroupPrice::query()->create(['customer_group_id' => $group->id, 'product_variant_id' => $drive->id, 'price' => 800]);
        $partner = $this->customer('Ivan Novák', $group, ['company' => 'Novák s.r.o.', 'phone' => '+420 777 000 111']);
        $cart = app(Carts::class)->compose([['variant_id' => $drive->id, 'quantity' => 1], ['variant_id' => $memory->id, 'quantity' => 1]], $partner->id, null);

        $list = Livewire::test(ListSales::class)->mountAction('recordSale')->setActionData(['cart' => $cart->code]);
        $data = $list->instance()->mountedActions[0]['data'];
        // Exactly as choosing the customer by hand: their name and contact, and their group's prices.
        $this->assertSame([$partner->id, 'Ivan Novák, Novák s.r.o.', '+420 777 000 111', (string) $group->id],
            [(int) $data['customer_id'], $data['buyer_name'], $data['buyer_contact'], (string) $data['price_source']]);
        $this->assertSame([[$drive->id, 1, 800.0], [$memory->id, 1, 600.0]], $this->shown($data['lines']));
        $list->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame([$partner->id, ['800.00', '600.00']], [Sale::query()->sole()->customer_id,
            StockUnit::query()->where('status', StockUnit::SOLD)->orderBy('sold_price', 'desc')->pluck('sold_price')->all()]);
    }

    public function test_the_sale_form_says_what_a_cart_could_not_give_and_keeps_the_lines_already_typed(): void
    {
        $this->admin();
        $drive = $this->offer($this->product('Samsung PM9A1 512 GB'), ['price' => 1000, 'quantity' => 3]);
        $screen = $this->offer($this->product('Dell P2422H'), ['price' => 3490, 'quantity' => 1]);
        $sold = $this->offer($this->product('AOC 24G2'), ['price' => 2990, 'quantity' => 1]);
        $sleeping = $this->offer($this->product('HP EliteDesk 800'), ['price' => 5000, 'quantity' => 1]);
        $cart = app(Carts::class)->compose([['variant_id' => $drive->id, 'quantity' => 3], ['variant_id' => $screen->id, 'quantity' => 1],
            ['variant_id' => $sold->id, 'quantity' => 1], ['variant_id' => $sleeping->id, 'quantity' => 1]], null, 'Petra');
        // Since the cart was put together: one drive went, the other monitor sold out, the desktop was taken off sale.
        StockUnit::query()->where('product_variant_id', $drive->id)->orderBy('id')->first()->update(['status' => StockUnit::SOLD, 'sold_price' => 1000]);
        StockUnit::query()->where('product_variant_id', $sold->id)->sole()->update(['status' => StockUnit::SOLD, 'sold_price' => 2990]);
        $sleeping->product->takeOffSale();

        // A line typed already stays, with its own price; the same configuration from the cart joins it with the larger
        // quantity - no more than is in stock - and the cart's other lines follow.
        $list = Livewire::test(ListSales::class)->mountAction('recordSale');
        $data = function () use (&$list): array {
            return $list->instance()->mountedActions[0]['data'];
        };
        $typed = array_key_first($data()['lines']);
        $list->setActionData(['lines' => [$typed => ['variant_id' => $drive->id]]])->setActionData(['lines' => [$typed => ['price' => 950]]]);
        $list->setActionData(['cart' => $cart->code]);
        $this->assertSame([[$drive->id, 2, 950.0], [$screen->id, 1, 3490.0]], $this->shown($data()['lines']));
        $this->assertSame((string) $typed, (string) array_key_first($data()['lines']));
        // What could not be taken is said under the field, product by product.
        $this->assertSame([
            __(':title — в наличии :left шт. из :asked', ['title' => 'Samsung PM9A1 512 GB', 'left' => 2, 'asked' => 3]),
            __(':title — нет в наличии', ['title' => 'AOC 24G2']),
            __(':title — снят с продажи', ['title' => 'HP EliteDesk 800']),
        ], explode("\n", $data()['cart_missing']));
        $this->assertSame(__('Из корзины взято: :count шт.', ['count' => 3]), $data()['cart_taken']);

        // The same cart taken again adds nothing: its lines are there already.
        $list->setActionData(['cart' => '']);
        $this->assertSame(['', ''], [$data()['cart_taken'], $data()['cart_missing']]);
        $list->setActionData(['cart' => $cart->code]);
        $this->assertSame([[$drive->id, 2, 950.0], [$screen->id, 1, 3490.0]], $this->shown($data()['lines']));
        $list->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame([0, 0], [(int) $drive->fresh()->quantity, (int) $screen->fresh()->quantity]);

        // A cart with nothing in it says so, and the empty line stays for the operator.
        $empty = Cart::query()->create(['note' => 'Empty']);
        $list = Livewire::test(ListSales::class)->mountAction('recordSale')->setActionData(['cart' => $empty->code]);
        $this->assertSame([__('Корзина пуста.'), [null]], [$data()['cart_taken'], array_column($data()['lines'], 'variant_id')]);
    }

    public function test_the_list_of_carts_shows_the_shops_and_the_customers_carts_and_finds_one_by_its_address(): void
    {
        $this->admin();
        AppSetting::put(AppSetting::TELEGRAM_PROXY_URL, 'https://shop.example.cz');
        $drive = $this->offer($this->product('Samsung PM9A1 512 GB'), ['price' => 1000, 'quantity' => 5]);
        $memory = $this->offer($this->product('Kingston Fury 16 GB'), ['price' => 600, 'quantity' => 5]);
        $screen = $this->offer($this->product('Dell P2422H'), ['price' => 3490, 'quantity' => 5]);
        $group = CustomerGroup::query()->create(['name' => 'Wholesale']);
        CustomerGroupPrice::query()->create(['customer_group_id' => $group->id, 'product_variant_id' => $drive->id, 'price' => 800]);
        $partner = $this->customer('Ivan Novák', $group);
        $this->travelTo(now()->subDays(3));
        $older = app(Carts::class)->compose([['variant_id' => $memory->id, 'quantity' => 1]], null, 'Petra, office');
        $this->travelBack();
        $theirs = app(Carts::class)->compose([['variant_id' => $drive->id, 'quantity' => 2], ['variant_id' => $memory->id, 'quantity' => 1],
            ['variant_id' => $screen->id, 'quantity' => 1]], $partner->id, 'wants it by Friday');
        // A visitor's own cart, from the site: nobody named.
        $visitor = Cart::query()->create();
        $visitor->items()->create(['product_variant_id' => $screen->id]);

        $list = Livewire::test(ListCarts::class);
        $list->assertCanSeeTableRecords([$theirs, $older], inOrder: true)->assertCanNotSeeTableRecords([$visitor]);
        // For whom, what is in it, pieces and the sum at the customer's prices, and the address a customer can open.
        $list->assertTableColumnStateSet('for', 'Ivan Novák', $theirs)
            ->assertTableColumnStateSet('contents', 'Samsung PM9A1 512 GB, Kingston Fury 16 GB '.__('и ещё :count', ['count' => 1]), $theirs)
            ->assertTableColumnStateSet('pieces', 4, $theirs)
            // A sum and its currency stay on one line; the address shows its end and copies whole.
            ->assertTableColumnStateSet('sum', Number::format(5690, maxPrecision: 2, locale: app()->getLocale())."\u{00A0}CZK", $theirs)
            ->assertTableColumnFormattedStateSet('code', "…/cart/{$theirs->code}", $theirs)
            ->assertTableColumnStateSet('for', 'Petra, office', $older);
        $this->assertSame("https://shop.example.cz/cart/{$theirs->code}",
            $list->instance()->getTable()->getColumn('code')->record($theirs)->getCopyableState($theirs->code));
        // Making a cart is not opening it: a cart sent and not yet looked at says so, an opened one says when.
        $made = fn (Cart $cart): string => (string) $list->instance()->getTable()->getColumn('created_at')->record($cart)->getDescriptionBelow();
        $this->assertSame(__('ещё не открывали'), $made($theirs));
        $this->travelTo(now()->addHour());
        app(Carts::class)->sheet($older->fresh());
        $this->travelBack();
        $this->assertStringStartsWith(explode(':when', __('открыта :when'))[0], $made($older->fresh()));

        // The anonymous ones are under the filter; a pasted address finds even one of them, as a customer sends it.
        Livewire::test(ListCarts::class)->filterTable('anonymous', true)->assertCanSeeTableRecords([$visitor])->assertCanNotSeeTableRecords([$theirs, $older]);
        Livewire::test(ListCarts::class)->filterTable('anonymous', false)->assertCanSeeTableRecords([$visitor, $theirs, $older]);
        Livewire::test(ListCarts::class)->searchTable("  https://elsewhere.example/cart/{$visitor->code}/ ")
            ->assertCanSeeTableRecords([$visitor])->assertCanNotSeeTableRecords([$theirs, $older]);
        Livewire::test(ListCarts::class)->searchTable('Petra')->assertCanSeeTableRecords([$older])->assertCanNotSeeTableRecords([$theirs, $visitor]);
        Livewire::test(ListCarts::class)->searchTable('Novák')->assertCanSeeTableRecords([$theirs])->assertCanNotSeeTableRecords([$older, $visitor]);
        // A sign a person typed is a sign: «_» and «%» match themselves, not any letter.
        Livewire::test(ListCarts::class)->searchTable('Petr_')->assertCanNotSeeTableRecords([$theirs, $older, $visitor]);
        Livewire::test(ListCarts::class)->searchTable('%')->assertCanNotSeeTableRecords([$theirs, $older, $visitor]);
        // The search above every page knows a pasted address too.
        $this->assertSame([__('Корзина :code', ['code' => $visitor->code])], CartResource::getGlobalSearchResults("https://shop.example.cz/cart/{$visitor->code}")
            ->map(fn ($result): string => (string) $result->title)->values()->all());

        // The row's actions: the sale form filled from this cart, whom it is for, and delete - which says what stays.
        $sale = Livewire::test(ListCarts::class)->mountAction(TestAction::make('sellCart')->table($theirs));
        $data = $sale->instance()->mountedActions[0]['data'];
        $this->assertSame([[$drive->id, 2, 800.0], [$memory->id, 1, 600.0], [$screen->id, 1, 3490.0]], $this->shown($data['lines']));
        $this->assertSame([$partner->id, (string) $group->id], [(int) $data['customer_id'], (string) $data['price_source']]);
        Livewire::test(ListCarts::class)->callAction(TestAction::make('forWhom')->table($visitor), ['customer_id' => null, 'note' => ' '])
            ->assertHasActionErrors(['note']);
        Livewire::test(ListCarts::class)->callAction(TestAction::make('forWhom')->table($visitor), ['note' => 'Jana, sent by mail'])
            ->assertHasNoActionErrors();
        $this->assertSame('Jana, sent by mail', $visitor->fresh()->note);
        Livewire::test(ListCarts::class)->assertCanSeeTableRecords([$visitor]);
        Livewire::test(ListCarts::class)->callAction(TestAction::make('delete')->table($older));
        $this->assertModelMissing($older);
        $this->assertSame(5, (int) $memory->fresh()->quantity);
    }

    public function test_the_list_of_carts_counts_its_rows_in_the_same_queries_however_many_there_are(): void
    {
        $this->admin();
        $group = CustomerGroup::query()->create(['name' => 'Wholesale']);
        $partner = $this->customer('Ivan Novák', $group);
        $offers = collect(range(1, 4))->map(fn (int $index): ProductVariant => $this->offer($this->product("Goods {$index}"), ['price' => 100 * $index, 'quantity' => 9]));
        $cart = function (int $index) use ($offers, $partner): Cart {
            $lines = $offers->take(1 + $index % 4)->map(fn (ProductVariant $offer): array => ['variant_id' => $offer->id, 'quantity' => 1])->values()->all();

            return app(Carts::class)->compose($lines, $index % 2 === 0 ? $partner->id : null, "Cart {$index}");
        };
        foreach (range(1, 2) as $index) {
            $cart($index);
        }
        $render = fn (): int => count($this->queries(fn () => Livewire::test(ListCarts::class)->assertOk()));
        $render();
        $few = $render();
        foreach (range(3, 14) as $index) {
            $cart($index);
        }
        $this->assertSame(14, Livewire::test(ListCarts::class)->instance()->getTableRecords()->count());
        $this->assertSame($few, $render());
    }

    public function test_the_chat_puts_a_cart_together_whole_or_not_at_all_and_reads_it_by_its_address(): void
    {
        AppSetting::put(AppSetting::TELEGRAM_PROXY_URL, 'https://shop.example.cz');
        $laptop = $this->product('Lenovo ThinkPad T14');
        $plain = $this->offer($laptop, ['price' => 12990, 'quantity' => 2, 'is_default' => true, 'sku' => 'T14-16']);
        $big = $this->offer($laptop, ['price' => 14990, 'quantity' => 1, 'name' => '32 GB', 'sku' => 'T14-32']);
        $drive = $this->offer($this->product('Samsung PM9A1 512 GB'), ['price' => 1000, 'quantity' => 3, 'sku' => '35312']);
        $sleeping = $this->offer($this->product('HP EliteDesk 800', ['is_active' => false]), ['price' => 5000, 'quantity' => 1, 'sku' => 'HP-800']);
        $group = CustomerGroup::query()->create(['name' => 'Wholesale']);
        CustomerGroupPrice::query()->create(['customer_group_id' => $group->id, 'product_variant_id' => $drive->id, 'price' => 800]);
        $partner = $this->customer('Ivan Novák', $group);
        $tool = fn (array $input): array => json_decode((string) (new ManageCart($this->update()))->handle(new Request($input)), true);

        // Each problem comes back, and nothing is written while any is there.
        $answer = $tool(['action' => 'create', 'note' => 'Ivan', 'items' => [['ref' => '35312', 'quantity' => 2], ['ref' => 'no-such-code'],
            ['ref' => (string) $laptop->id], ['ref' => 'HP-800']]]);
        $this->assertSame([false, false], [$answer['ok'], $answer['written']]);
        $this->assertSame(['not_found', 'ambiguous'], array_column($answer['problems'], 'reason'));
        $this->assertSame(["variant:{$plain->id}", "variant:{$big->id}"], array_column($answer['problems'][1]['candidates'], 'ref'));
        $answer = $tool(['action' => 'create', 'note' => 'Ivan', 'items' => [['ref' => '35312', 'quantity' => 4], ['ref' => 'HP-800'], ['ref' => 'T14-32']]]);
        $this->assertSame([['35312', 'not_enough', 3], ['HP-800', 'cannot_be_bought', null]],
            array_map(fn (array $problem): array => [$problem['ref'], $problem['reason'], $problem['left'] ?? null], $answer['problems']));
        $this->assertSame(CartRefused::gone()->getMessage(), $answer['problems'][1]['message']);
        $this->assertSame('customer_not_found', $tool(['action' => 'create', 'customer_id' => 999, 'items' => [['ref' => '35312']]])['problems'][0]['reason']);
        $this->assertSame(0, Cart::query()->count());

        // A whole request: the cart, its address, its lines and totals at the prices its customer sees.
        $answer = $tool(['action' => 'create', 'customer_id' => $partner->id, 'items' => [['ref' => '35312', 'quantity' => 2], ['ref' => 'T14-32']]]);
        $cart = Cart::query()->sole();
        $this->assertTrue($answer['ok']);
        $this->assertEquals([$cart->code, "https://shop.example.cz/cart/{$cart->code}", 'group', 'Wholesale', 3, [['currency' => 'CZK', 'sum' => 16590]]],
            [$answer['cart'], $answer['url'], $answer['prices'], $answer['group'], $answer['pieces'], $answer['totals']]);
        $this->assertEquals([["variant:{$drive->id}", 2, 800], ["variant:{$big->id}", 1, 14990]],
            array_map(fn (array $line): array => [$line['ref'], $line['quantity'], $line['price']], $answer['lines']));
        $this->assertDatabaseHas('ai_operations', ['tool' => 'ManageCart', 'action' => 'create_cart', 'status' => 'completed']);

        // Read by the address as it was sent; add, set and take away - each whole or not at all.
        $read = $tool(['action' => 'show', 'cart' => " https://anything.example/cart/{$cart->code} "]);
        $this->assertSame([true, $cart->code, []], [$read['ok'], $read['cart'], $read['missing']]);
        $answer = $tool(['action' => 'add', 'cart' => $cart->code, 'items' => [['ref' => '35312'], ['ref' => 'HP-800']]]);
        $this->assertSame(['cannot_be_bought'], array_column($answer['problems'], 'reason'));
        $this->assertSame([$drive->id => 2, $big->id => 1], $this->lines($cart));
        $answer = $tool(['action' => 'add', 'cart' => $cart->code, 'items' => [['ref' => '35312'], ['ref' => "variant:{$plain->id}", 'quantity' => 2]]]);
        $this->assertSame([$drive->id => 3, $big->id => 1, $plain->id => 2], $this->lines($cart));
        $this->assertSame(6, $answer['pieces']);
        $answer = $tool(['action' => 'set', 'cart' => $cart->code, 'items' => [['ref' => '35312', 'quantity' => 1], ['ref' => 'T14-32', 'quantity' => 0]]]);
        $this->assertSame([$drive->id => 1, $plain->id => 2], $this->lines($cart));
        $answer = $tool(['action' => 'remove', 'cart' => $cart->code, 'items' => [['ref' => 'T14-16'], ['ref' => 'T14-32']]]);
        $this->assertSame([['T14-32', 'not_in_cart']], array_map(fn (array $problem): array => [$problem['ref'], $problem['reason']], $answer['problems']));
        $this->assertSame([$drive->id => 1, $plain->id => 2], $this->lines($cart));
        $answer = $tool(['action' => 'set', 'cart' => $cart->code, 'items' => [['ref' => 'T14-16', 'quantity' => 3]]]);
        $this->assertSame([['T14-16', 'not_enough', 2]], array_map(fn (array $problem): array => [$problem['ref'], $problem['reason'], $problem['left']], $answer['problems']));

        // What is missing is said: a line that cannot be bought now, or one with fewer left than asked.
        $drive->product->takeOffSale();
        $read = $tool(['action' => 'show', 'cart' => $cart->code]);
        $this->assertSame([["variant:{$drive->id}", 'gone']], array_map(fn (array $line): array => [$line['ref'], $line['state']], $read['missing']));
        // A cart made without saying for whom is the shop's own all the same: nobody is asked, and the list of carts has it.
        $quick = $tool(['action' => 'create', 'items' => [['ref' => 'T14-32']]]);
        $this->assertSame([true, null, __('Собрана магазином')], [$quick['ok'], $quick['for']['customer_id'], $quick['for']['note']]);
        $this->assertFalse(Cart::query()->firstWhere('code', $quick['cart'])->isAnonymous());
        // For whom, anew; and an address nobody has.
        $answer = $tool(['action' => 'set_for', 'cart' => $cart->code, 'note' => 'Petra']);
        $this->assertSame([null, 'Petra', 'ordinary'], [$answer['for']['customer_id'], $answer['for']['note'], $answer['prices']]);
        $this->assertSame('for_whom_missing', $tool(['action' => 'set_for', 'cart' => $cart->code])['problems'][0]['reason']);
        $this->assertSame('cart_not_found', $tool(['action' => 'show', 'cart' => 'https://shop.example.cz/cart/zzzzzzzzzz'])['problems'][0]['reason']);

        // The assistant has the tool and the words for it.
        $agent = new ServerAssistantAgent($this->update());
        $this->assertContains(ManageCart::class, collect($agent->tools())->map(fn ($tool): string => $tool::class)->all());
        $this->assertStringContainsString('ManageCart', (string) $agent->instructions());
    }

    public function test_the_chat_sells_a_cart_whole_or_asks(): void
    {
        $drive = $this->offer($this->product('Samsung PM9A1 512 GB'), ['price' => 1000, 'quantity' => 3]);
        $memory = $this->offer($this->product('Kingston Fury 16 GB'), ['price' => 600, 'quantity' => 1]);
        $group = CustomerGroup::query()->create(['name' => 'Wholesale']);
        CustomerGroupPrice::query()->create(['customer_group_id' => $group->id, 'product_variant_id' => $drive->id, 'price' => 800]);
        $partner = $this->customer('Ivan Novák', $group);
        $cart = app(Carts::class)->compose([['variant_id' => $drive->id, 'quantity' => 2], ['variant_id' => $memory->id, 'quantity' => 1]], $partner->id, null);
        $sell = fn (array $input): array => json_decode((string) (new RecordSale($this->update()))->handle(new Request($input)), true);

        // Another sum than the cart's: asked, with both sums and the lines; nothing is sold.
        $answer = $sell(['cart' => "https://shop.example.cz/cart/{$cart->code}", 'total' => 2000, 'payment_method' => 'cash']);
        $this->assertEquals([false, 'other_total', [['currency' => 'CZK', 'sum' => 2200]]],
            [$answer['ok'], $answer['problems'][0]['reason'], $answer['problems'][0]['cart_totals']]);
        $this->assertSame('cart_not_found', $sell(['cart' => 'zzzzzzzzzz'])['problems'][0]['reason']);
        $this->assertSame('cart_and_items', $sell(['cart' => $cart->code, 'items' => [['ref' => "variant:{$drive->id}"]]])['problems'][0]['reason']);
        $this->assertSame(0, Sale::query()->count());

        // «Продай корзину …, 2 200, наличными»: its lines at the customer's prices, the customer as the buyer.
        $answer = $sell(['cart' => $cart->code, 'total' => 2200, 'payment_method' => 'cash']);
        $this->assertSame([true, 2200.0, 3], [$answer['ok'], (float) $answer['total'], count($answer['units'])]);
        $sale = Sale::query()->sole();
        $this->assertSame([$partner->id, 'Ivan Novák', Sale::CASH], [$sale->customer_id, $sale->buyer_name, $sale->payment_method]);
        $this->assertSame([1, 0], [(int) $drive->fresh()->quantity, (int) $memory->fresh()->quantity]);

        // Again: one drive is left of two and the memory is sold out - asked about, nothing sold.
        $answer = $sell(['cart' => $cart->code]);
        $this->assertSame([['short', 1], ['sold_out', 0]], array_map(fn (array $problem): array => [$problem['reason'], $problem['in_stock']], $answer['problems']));
        $this->assertSame(1, Sale::query()->count());

        // A cart of one line is sold for the sum named, whatever its price says: there is nothing to ask about.
        $screen = $this->offer($this->product('Dell P2422H'), ['price' => 3000, 'quantity' => 2]);
        $one = app(Carts::class)->compose([['variant_id' => $screen->id, 'quantity' => 2]], null, 'Petr');
        $answer = $sell(['cart' => $one->code, 'total' => 5000]);
        $this->assertSame([true, 5000.0], [$answer['ok'], (float) $answer['total']]);
        $this->assertEquals([2500, 2500], Sale::query()->latest('id')->first()->units()->pluck('sold_price')->map(fn (mixed $price): float => (float) $price)->all());
        // A sum that does not divide into the pieces to the cent is asked about.
        $cable = $this->offer($this->product('DisplayPort cable'), ['price' => 100, 'quantity' => 3]);
        $three = app(Carts::class)->compose([['variant_id' => $cable->id, 'quantity' => 3]], null, 'Petr');
        $this->assertSame('other_total', $sell(['cart' => $three->code, 'total' => 200])['problems'][0]['reason']);
        $this->assertSame(2, Sale::query()->count());
    }

    /**
     * The cart's bounds hold on every path the shop writes by: the service under the form and the chat refuses a line
     * above ninety-nine pieces and a cart over fifty lines, as the storefront and the database tool do.
     */
    public function test_the_bounds_of_a_cart_hold_for_the_shops_form_and_the_chat(): void
    {
        $offers = collect(range(1, CartItem::LINES + 1))->map(fn (int $index): ProductVariant => $this->offer($this->product("Goods {$index}"),
            ['price' => 10, 'stock_status' => 'preorder', 'quantity' => 0]));
        $carts = app(Carts::class);
        try {
            $carts->compose([7 => ['variant_id' => $offers[0]->id, 'quantity' => CartItem::MOST + 1]], null, 'Too many');
            $this->fail('A line above the bound was written.');
        } catch (CartRefused $refusal) {
            $this->assertSame(['lines', 'quantity'], [$refusal->reason, $refusal->lines[7]->reason]);
            $this->assertSame(['lines.7.quantity' => [CartRefused::quantity()->getMessage()]], $refusal->errors());
        }
        try {
            $carts->compose($offers->map(fn (ProductVariant $offer): array => ['variant_id' => $offer->id, 'quantity' => 1])->all(), null, 'Too long');
            $this->fail('A cart over the bound was written.');
        } catch (CartRefused $refusal) {
            $this->assertSame([CartItem::LINES => 'full'], array_map(fn (CartRefused $line): string => $line->reason, $refusal->lines));
        }
        $this->assertSame(0, Cart::query()->count());
        $tool = fn (array $input): array => json_decode((string) (new ManageCart($this->update()))->handle(new Request($input)), true);
        $answer = $tool(['action' => 'create', 'note' => 'Chat', 'items' => [['ref' => "variant:{$offers[0]->id}", 'quantity' => 150]]]);
        $this->assertSame('too_many', $answer['problems'][0]['reason']);
        $this->assertSame(0, Cart::query()->count());
        // Spaces are no words: a cart the shop made for nobody says that the shop made it, one that had a name cannot
        // lose it altogether, and a visitor's own cart stays anonymous.
        $made = $carts->compose([['variant_id' => $offers[0]->id]], null, '   ');
        $this->assertSame([__('Собрана магазином'), false], [$made->note, $made->isAnonymous()]);
        $this->assertSame('for_whom', $this->refusal(fn () => $carts->assign($made, null, '   ')));
        $this->assertSame('nothing', $this->refusal(fn () => $carts->compose([], null, 'Empty')));
        $this->assertNull(Cart::query()->create(['note' => '  '])->note);
    }

    /** @return list<array{0: int, 1: int, 2: float}> each line's configuration, quantity and price, in the form's order */
    private function shown(array $lines): array
    {
        return array_values(array_map(fn (array $line): array => [(int) $line['variant_id'], (int) $line['quantity'], (float) $line['price']], $lines));
    }

    /** @return array<int, int> configuration => quantity, in the order of the lines */
    private function lines(Cart $cart): array
    {
        return $cart->items()->orderBy('created_at')->orderBy('id')->pluck('quantity', 'product_variant_id')->all();
    }

    private function refusal(callable $write): ?string
    {
        try {
            $write();
        } catch (CartRefused $refusal) {
            return $refusal->reason;
        }

        return null;
    }

    /** @return list<string> the queries the callback ran */
    private function queries(callable $run): array
    {
        if ($this->log === null) {
            DB::listen(function (QueryExecuted $query): void {
                if ($this->log !== null && $this->recording) {
                    $this->log[] = $query->sql;
                }
            });
        }
        [$this->log, $this->recording] = [[], true];
        try {
            $run();
        } finally {
            $this->recording = false;
        }

        return $this->log;
    }

    private function product(string $title, array $attributes = []): Product
    {
        return Product::query()->create(['title' => $title, 'slug' => str($title)->slug()->toString(),
            'category_id' => Category::query()->where('slug', 'laptops')->value('id'), 'product_type' => 'laptop',
            'status' => 'published', 'is_active' => true, 'published_at' => now(), ...$attributes]);
    }

    private function offer(Product $product, array $attributes): ProductVariant
    {
        return $product->variants()->create(['condition' => 'new', 'currency' => 'CZK', 'stock_status' => 'in_stock',
            'is_default' => false, 'is_active' => true, ...$attributes]);
    }

    private function customer(string $name, ?CustomerGroup $group = null, array $attributes = []): Customer
    {
        return Customer::query()->create(['customer_group_id' => $group?->id, 'name' => $name,
            'email' => str($name)->slug().'@example.test', 'password' => 'secret-password', 'is_active' => true, ...$attributes]);
    }

    private function update(): TelegramUpdate
    {
        static $number = 991000;

        return TelegramUpdate::query()->create(['update_id' => ++$number, 'telegram_user_id' => '7', 'chat_id' => '7',
            'text' => 'собери корзину', 'payload' => [], 'status' => 'processing']);
    }

    private function admin(): void
    {
        config(['services.admin.name' => 'ningredy']);
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
    }
}
