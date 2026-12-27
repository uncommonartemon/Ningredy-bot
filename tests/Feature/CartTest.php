<?php

namespace Tests\Feature;

use App\Exceptions\CartRefused;
use App\Models\Brand;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\CustomerGroupPrice;
use App\Models\Product;
use App\Models\ProductMedia;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Catalog\Carts;
use App\Services\DatabaseOperator\DatabaseOperatorService;
use App\Services\Maintenance\CatalogCleanupService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Decision of 2026-12-17: an ordinary cart - a button on the goods, a number in the header, a panel - that is also a
 * page with an address of its own: it opens in a tab, can be sent, and can be put together right there. Whoever has the
 * address sees the cart and changes it. A browser remembers its carts in one cookie, the first being the one the shop's
 * buttons fill. A line is read as its offer stands now, at today's price for whoever looks; nothing is reserved.
 */
class CartTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, string|null> the cookie each browser of a test holds */
    private array $browsers = [];

    private string $browser = 'mine';

    /** @var list<string>|null the queries recorded, once something listens */
    private ?array $log = null;

    private bool $recording = false;

    public function test_the_first_item_makes_a_cart_and_the_cookie_and_the_same_offer_again_raises_its_line_up_to_the_stock(): void
    {
        $offer = $this->offer($this->product('Lenovo ThinkPad T14'), ['price' => 12990, 'quantity' => 2]);
        $this->assertSame(0, Cart::query()->count());

        $first = $this->send('POST', '/cart/items', ['variant_id' => $offer->id])->assertOk();
        $code = $first->json('cart.code');
        $this->assertTrue(Cart::wellFormed($code));
        $this->assertSame([$code, 1, [$offer->id => 1]], [$first->json('current.code'), $first->json('current.pieces'), $first->json('current.offers')]);
        $this->assertSame(url('/cart/'.$code), $first->json('cart.url'));
        // The browser remembers it: HTTP only, SameSite=Lax, for a year, sealed by the framework.
        $cookie = $first->getCookie(Carts::COOKIE);
        $this->assertSame($code, $cookie->getValue());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertEqualsWithDelta(now()->addYear()->getTimestamp(), $cookie->getExpiresTime(), 86400 * 2);
        $this->assertNotSame($code, $first->getCookie(Carts::COOKIE, false)->getValue());

        $second = $this->send('POST', '/cart/items', ['variant_id' => $offer->id])->assertOk();
        $this->assertSame([$code, 2, 1], [$second->json('cart.code'), $second->json('cart.lines.0.quantity'), $second->json('cart.count')]);
        $this->assertSame(1, Cart::query()->count());
        // Two are all there are: a third is refused with what is left, and the cart stays as it was.
        $third = $this->send('POST', '/cart/items', ['variant_id' => $offer->id])->assertStatus(422);
        $this->assertSame(['stock', 2, 2], [$third->json('reason'), $third->json('left'), $third->json('cart.lines.0.quantity')]);
        // Nothing is reserved: the stock is not touched.
        $this->assertSame(2, (int) $offer->fresh()->quantity);
    }

    public function test_only_an_offer_that_can_be_bought_goes_into_a_cart_and_a_refusal_says_why(): void
    {
        $product = $this->product('Dell Latitude 5440');
        $inactive = $this->offer($product, ['price' => 9000, 'is_active' => false]);
        $sold = $this->offer($product, ['price' => 9500, 'stock_status' => 'out_of_stock']);
        $resting = $this->offer($this->product('Asleep', ['is_active' => false]), ['price' => 100]);
        $draft = $this->offer($this->product('Draft', ['status' => 'draft']), ['price' => 100]);

        foreach ([$inactive->id, $sold->id, $resting->id, $draft->id, 999999] as $variant) {
            $refused = $this->send('POST', '/cart/items', ['variant_id' => $variant])->assertStatus(422);
            $this->assertSame('gone', $refused->json('reason'));
            $this->assertNull($refused->getCookie(Carts::COOKIE));
        }
        $this->assertSame(0, Cart::query()->count());
        // Preorder is an offer too, without a known stock.
        $preorder = $this->offer($product, ['price' => 9900, 'stock_status' => 'preorder']);
        $this->send('POST', '/cart/items', ['variant_id' => $preorder->id, 'quantity' => 40])->assertOk()->assertJsonPath('cart.lines.0.quantity', 40);
        $this->send('POST', '/cart/items', ['variant_id' => $preorder->id, 'quantity' => 0])->assertStatus(422)->assertJsonValidationErrors('quantity');
        // A line holds ninety-nine.
        $this->send('POST', '/cart/items', ['variant_id' => $preorder->id, 'quantity' => 60])->assertStatus(422)->assertJsonPath('reason', 'quantity');
    }

    public function test_the_page_changes_quantities_removes_a_line_and_puts_it_back_in_its_place(): void
    {
        [$first, $second, $third] = [$this->offer($this->product('One'), ['price' => 100]),
            $this->offer($this->product('Two'), ['price' => 200, 'quantity' => 3]), $this->offer($this->product('Three'), ['price' => 300])];
        foreach ([$first, $second, $third] as $offer) {
            $this->travel(1)->minutes();
            $code = $this->send('POST', '/cart/items', ['variant_id' => $offer->id])->json('cart.code');
        }

        $this->send('PUT', "/cart/{$code}/items/{$second->id}", ['quantity' => 3])->assertOk()->assertJsonPath('cart.lines.1.quantity', 3);
        $this->send('PUT', "/cart/{$code}/items/{$second->id}", ['quantity' => 4])->assertStatus(422)->assertJsonPath('reason', 'stock');
        $this->send('PUT', "/cart/{$code}/items/{$second->id}", ['quantity' => 100])->assertStatus(422)->assertJsonValidationErrors('quantity');
        $lowered = $this->send('PUT', "/cart/{$code}/items/{$second->id}", ['quantity' => 2])->assertOk();
        $this->assertSame([4, 100.0 + 400.0 + 300.0], [$lowered->json('cart.pieces'), (float) $lowered->json('cart.totals.0.sum')]);

        $addedAt = $lowered->json('cart.lines.1.added_at');
        $removed = $this->send('DELETE', "/cart/{$code}/items/{$second->id}")->assertOk();
        $this->assertSame([$first->id, $third->id], array_column($removed->json('cart.lines'), 'variant_id'));
        $this->assertSame([$first->id => 1, $third->id => 1], $removed->json('current.offers'));
        // «Undo» brings the line back where it stood, with its quantity.
        $back = $this->send('PUT', "/cart/{$code}/items/{$second->id}", ['quantity' => 2, 'added_at' => $addedAt])->assertOk();
        $this->assertSame([$first->id, $second->id, $third->id], array_column($back->json('cart.lines'), 'variant_id'));
        $this->assertSame(2, $back->json('cart.lines.1.quantity'));
        // A moment that cannot be the line's is not believed: the line goes last.
        $this->send('DELETE', "/cart/{$code}/items/{$second->id}");
        $last = $this->send('PUT', "/cart/{$code}/items/{$second->id}", ['quantity' => 1, 'added_at' => '2001-01-01T00:00:00+00:00'])->assertOk();
        $this->assertSame([$first->id, $third->id, $second->id], array_column($last->json('cart.lines'), 'variant_id'));
        $this->send('DELETE', "/cart/{$code}/items/{$second->id}");
        $this->send('PUT', "/cart/{$code}/items/{$second->id}", ['quantity' => 1, 'added_at' => 'not a date'])->assertOk()->assertJsonPath('cart.lines.2.variant_id', $second->id);
    }

    public function test_a_removed_line_comes_back_with_what_is_left_of_it_and_only_a_sold_out_one_is_refused(): void
    {
        $offer = $this->offer($this->product('One'), ['price' => 100, 'quantity' => 4]);
        $sheet = $this->send('POST', '/cart/items', ['variant_id' => $offer->id, 'quantity' => 4])->json('cart');
        $address = "/cart/{$sheet['code']}/items/{$offer->id}";
        $undo = ['quantity' => 4, 'added_at' => $sheet['lines'][0]['added_at']];

        // Two were sold elsewhere: refusing the four would lose the visitor the two that can still be had.
        $offer->update(['quantity' => 2]);
        $this->send('DELETE', $address)->assertOk();
        $this->send('PUT', $address, $undo)->assertOk()->assertJsonPath('cart.lines.0.quantity', 2)->assertJsonPath('cart.lines.0.state', 'ok');
        // A line that is there is not «put back»: raising it above the stock is refused as ever.
        $this->send('PUT', $address, $undo)->assertStatus(422)->assertJsonPath('reason', 'stock');

        $this->send('DELETE', $address)->assertOk();
        $offer->update(['quantity' => 0, 'stock_status' => 'out_of_stock']);
        $this->send('PUT', $address, $undo)->assertStatus(422)->assertJsonPath('reason', 'gone')->assertJsonPath('cart.lines', []);
    }

    public function test_the_header_tells_an_emptied_cart_from_one_whose_goods_are_all_sold_out(): void
    {
        $offer = $this->offer($this->product('One'), ['price' => 100, 'quantity' => 2]);
        $added = $this->send('POST', '/cart/items', ['variant_id' => $offer->id, 'quantity' => 2])
            ->assertJsonPath('current.lines', 1)->assertJsonPath('current.pieces', 2);
        $code = $added->json('cart.code');

        // Both count no pieces, and only the emptied one gives way to a cart opened by its address.
        $offer->update(['quantity' => 0, 'stock_status' => 'out_of_stock']);
        $cart = $this->visit("/cart/{$code}")->viewData('page')['props']['cart'];
        $this->assertSame([$code, 1, 0], [$cart['code'], $cart['lines'], $cart['pieces']]);
        $this->send('DELETE', "/cart/{$code}/items/{$offer->id}")->assertJsonPath('current.code', $code)
            ->assertJsonPath('current.lines', 0)->assertJsonPath('current.pieces', 0);
    }

    public function test_the_same_address_in_another_browser_shows_the_same_cart_and_a_change_there_is_seen_here(): void
    {
        $laptop = $this->offer($this->product('HP EliteBook 840'), ['price' => 15000]);
        $mouse = $this->offer($this->product('Logitech MX'), ['price' => 1500]);
        $code = $this->send('POST', '/cart/items', ['variant_id' => $laptop->id])->json('cart.code');

        $theirs = $this->in('theirs')->visit("/cart/{$code}")->assertOk();
        $page = $theirs->viewData('page');
        $this->assertSame('Cart/Show', $page['component']);
        $this->assertSame([$code, 'adopted', [$laptop->id]], [$page['props']['shown']['code'], $page['props']['relation'],
            array_column($page['props']['shown']['lines'], 'variant_id')]);
        // Opened in a browser without a cart, it became that browser's: the header counts it there too.
        $this->assertSame([$code, 1], [$page['props']['cart']['code'], $page['props']['cart']['pieces']]);
        $this->assertSame($code, $theirs->getCookie(Carts::COOKIE)->getValue());

        $this->send('POST', '/cart/items', ['variant_id' => $mouse->id])->assertOk();
        $this->send('PUT', "/cart/{$code}/items/{$laptop->id}", ['quantity' => 2])->assertOk();
        $mine = $this->in('mine')->send('GET', "/cart/state?code={$code}")->assertOk();
        $this->assertSame([[$laptop->id, 2], [$mouse->id, 1]], array_map(fn (array $line): array => [$line['variant_id'], $line['quantity']], $mine->json('cart.lines')));
        $this->assertSame([3, 31500.0], [$mine->json('current.pieces'), (float) $mine->json('cart.totals.0.sum')]);
    }

    public function test_opening_an_address_never_replaces_a_cart_with_goods_silently(): void
    {
        $offer = $this->offer($this->product('Samsung 990 Pro'), ['price' => 2500]);
        $other = $this->offer($this->product('Crucial P5'), ['price' => 1500]);
        $shared = $this->in('shop')->send('POST', '/cart/items', ['variant_id' => $offer->id, 'quantity' => 3])->json('cart.code');

        // The current cart: nothing changes, and the cookie is not written again.
        $own = $this->in('shop')->visit("/cart/{$shared}")->assertOk();
        $this->assertSame('current', $own->viewData('page')['props']['relation']);
        $this->assertNull($own->getCookie(Carts::COOKIE));

        // A browser with a cart that has goods: that cart stays current, the opened one is remembered after it.
        $mine = $this->in('mine')->send('POST', '/cart/items', ['variant_id' => $other->id])->json('cart.code');
        $opened = $this->in('mine')->visit("/cart/{$shared}")->assertOk();
        $props = $opened->viewData('page')['props'];
        $this->assertSame(['other', $mine, 1], [$props['relation'], $props['cart']['code'], $props['cart']['pieces']]);
        $this->assertSame("{$mine},{$shared}", $this->browsers['mine']);
        $this->assertSame([$mine], array_column($props['others'], 'code'));
        $this->assertTrue($props['others'][0]['current']);
        // The shop's buttons still fill the browser's own cart.
        $this->send('POST', '/cart/items', ['variant_id' => $offer->id])->assertOk()->assertJsonPath('cart.code', $mine);

        // «Add everything to mine»: the lines are copied, a line in both keeps the larger quantity, the opened cart
        // is left as it is, and the page goes to the browser's cart.
        $taken = $this->in('mine')->send('POST', "/cart/{$shared}/take", [], false)->assertRedirect('/cart/'.$mine)->assertSessionHas('cart_missed', 0);
        $this->assertNull($taken->getCookie(Carts::COOKIE));
        $this->assertSame([$other->id => 1, $offer->id => 3], $this->lines($mine));
        $this->assertSame([$offer->id => 3], $this->lines($shared));

        // «Use this one»: the opened cart becomes current, the former stays in the list.
        $this->in('mine')->send('POST', "/cart/{$shared}/use", [], false)->assertRedirect('/cart/'.$shared);
        $this->assertSame("{$shared},{$mine}", $this->browsers['mine']);

        // A browser whose current cart is empty takes the opened one; the empty one had nothing to lose.
        $empty = $this->in('empty')->send('POST', '/cart/items', ['variant_id' => $other->id])->json('cart.code');
        $this->send('DELETE', "/cart/{$empty}/items/{$other->id}")->assertOk();
        $adopted = $this->visit("/cart/{$shared}")->assertOk();
        $this->assertSame(['adopted', $shared], [$adopted->viewData('page')['props']['relation'], $adopted->viewData('page')['props']['cart']['code']]);
        $this->assertSame($shared, $this->browsers['empty']);
    }

    public function test_a_new_cart_leaves_the_former_by_its_address_in_the_list_of_others(): void
    {
        $offer = $this->offer($this->product('Kingston Fury 16 GB'), ['price' => 990]);
        $former = $this->send('POST', '/cart/items', ['variant_id' => $offer->id, 'quantity' => 2])->json('cart.code');

        $this->send('POST', '/cart/fresh', [], false)->assertRedirect('/cart');
        $this->assertSame(",{$former}", $this->browsers['mine']);
        $page = $this->visit('/cart')->assertOk()->viewData('page')['props'];
        $this->assertSame([null, null, 0], [$page['shown'], $page['cart']['code'], $page['cart']['pieces']]);
        $this->assertSame([['code' => $former, 'url' => url('/cart/'.$former), 'current' => false, 'lines' => 1, 'pieces' => 2,
            'totals' => [['currency' => 'CZK', 'sum' => 1980.0]]]], $page['others']);

        // The next item starts the new cart; the former stays remembered after it.
        $new = $this->send('POST', '/cart/items', ['variant_id' => $offer->id])->json('cart.code');
        $this->assertNotSame($former, $new);
        $this->assertSame("{$new},{$former}", $this->browsers['mine']);
        $this->visit('/cart')->assertRedirect('/cart/'.$new);
        $this->assertSame([$former], array_column($this->visit("/cart/{$new}")->viewData('page')['props']['others'], 'code'));

        // A browser remembers six carts at most; the oldest is forgotten, not deleted.
        foreach (range(1, 6) as $ignored) {
            $this->send('POST', '/cart/fresh', [], false);
            $this->send('POST', '/cart/items', ['variant_id' => $offer->id]);
        }
        $this->assertCount(Carts::REMEMBERED, explode(',', $this->browsers['mine']));
        $this->assertNotContains($former, explode(',', $this->browsers['mine']));
        $this->assertTrue(Cart::query()->where('code', $former)->exists());
    }

    public function test_a_customer_of_a_group_and_an_ordinary_visitor_see_one_cart_each_at_their_own_prices(): void
    {
        $offer = $this->offer($this->product('Lenovo Legion 5'), ['price' => 1000]);
        $group = CustomerGroup::query()->create(['name' => 'Wholesale']);
        CustomerGroupPrice::query()->create(['customer_group_id' => $group->id, 'product_variant_id' => $offer->id, 'price' => 900]);
        $customer = Customer::query()->create(['customer_group_id' => $group->id, 'name' => 'Partner',
            'email' => 'partner@example.test', 'password' => 'partner-password']);
        $code = $this->send('POST', '/cart/items', ['variant_id' => $offer->id, 'quantity' => 2])->json('cart.code');
        Cart::query()->where('code', $code)->update(['note' => 'For the partner']);

        $ordinary = $this->in('visitor')->send('GET', "/cart/state?code={$code}")->json('cart');
        $this->assertSame([1000.0, null, false, 2000.0], [(float) $ordinary['lines'][0]['price'], $ordinary['lines'][0]['compare_at_price'],
            $ordinary['lines'][0]['own_price'], (float) $ordinary['totals'][0]['sum']]);

        $this->actingAs($customer, 'customer');
        $this->app->forgetScopedInstances();
        $own = $this->in('partner')->send('POST', '/cart/items', ['variant_id' => $offer->id])->assertOk();
        $this->assertSame([900.0, 1000.0, true, 900.0], [(float) $own->json('cart.lines.0.price'), (float) $own->json('cart.lines.0.compare_at_price'),
            $own->json('cart.lines.0.own_price'), (float) $own->json('cart.totals.0.sum')]);
        // A signed-in customer's cart remembers them, for the shop only.
        $this->assertSame($customer->id, Cart::query()->where('code', $own->json('cart.code'))->value('customer_id'));
        $shared = $this->visit("/cart/{$code}")->assertOk();
        $this->assertSame(1800.0, (float) $shared->viewData('page')['props']['shown']['totals'][0]['sum']);
        // The shop's note and the customer never reach a page.
        $this->assertStringNotContainsString('For the partner', $shared->getContent());
        $this->assertStringNotContainsString('customer_id', json_encode($shared->viewData('page')['props'], JSON_THROW_ON_ERROR));
    }

    public function test_a_line_is_read_as_its_offer_stands_now(): void
    {
        $product = $this->product('Apple MacBook Air M2');
        $short = $this->offer($product, ['price' => 20000, 'quantity' => 3]);
        $soldOut = $this->offer($product, ['price' => 18000, 'condition' => 'used', 'quantity' => 1]);
        $resting = $this->offer($this->product('Taken off sale'), ['price' => 500]);
        $deleted = $this->offer($this->product('Deleted later'), ['price' => 700]);
        $unpriced = $this->offer($this->product('Price taken back'), ['price' => 300, 'stock_status' => 'unknown', 'quantity' => 5]);
        $euro = $this->offer($this->product('Priced in euro'), ['price' => 120, 'currency' => 'EUR']);
        $code = $this->send('POST', '/cart/items', ['variant_id' => $short->id, 'quantity' => 3])->json('cart.code');
        foreach ([[$soldOut, 1], [$resting, 1], [$deleted, 1], [$unpriced, 2], [$euro, 1]] as [$offer, $quantity]) {
            $this->send('POST', '/cart/items', ['variant_id' => $offer->id, 'quantity' => $quantity])->assertOk();
        }

        // Meanwhile two of the three were sold elsewhere, one offer sold out, a product went to sleep, a configuration
        // was deleted, another lost its price.
        $short->update(['quantity' => 1]);
        $soldOut->update(['quantity' => 0, 'stock_status' => 'out_of_stock']);
        $resting->product->update(['is_active' => false]);
        $deleted->delete();
        $unpriced->update(['price' => null]);

        $sheet = $this->visit("/cart/{$code}")->assertOk()->viewData('page')['props']['shown'];
        $line = collect($sheet['lines'])->keyBy('variant_id');
        // Fewer left than asked: counted as what is left, the number asked stays.
        $this->assertSame(['short', 3, 1, 1, 1], [$line[$short->id]['state'], $line[$short->id]['quantity'], $line[$short->id]['counted'],
            $line[$short->id]['left'], $line[$short->id]['most']]);
        $this->assertSame(3, CartItem::query()->where('product_variant_id', $short->id)->value('quantity'));
        // Sold out: still there, not counted, leading to the product's other offers.
        $this->assertSame(['gone', 0, '/products/'.$product->slug], [$line[$soldOut->id]['state'], $line[$soldOut->id]['counted'], $line[$soldOut->id]['others_url']]);
        // Off sale: no page to lead to.
        $this->assertSame(['gone', 0, null, null], [$line[$resting->id]['state'], $line[$resting->id]['counted'], $line[$resting->id]['url'], $line[$resting->id]['others_url']]);
        // A deleted configuration took its line.
        $this->assertFalse($line->has($deleted->id));
        // Without a price the offer is no longer sold (decision of 2026-12-19): still there, counted in no sum, and the
        // product with no other price has no page to lead to.
        $this->assertSame(['gone', 0, null, null, null, null], [$line[$unpriced->id]['state'], $line[$unpriced->id]['counted'],
            $line[$unpriced->id]['price'], $line[$unpriced->id]['sum'], $line[$unpriced->id]['url'], $line[$unpriced->id]['others_url']]);
        // Two currencies, two totals.
        $this->assertSame([['currency' => 'CZK', 'sum' => 20000.0], ['currency' => 'EUR', 'sum' => 120.0]], $sheet['totals']);
        $this->assertSame(1 + 1, $sheet['pieces']);
        $summary = $this->send('GET', '/cart/state')->json('current');
        $this->assertSame([2, [$short->id => 1, $euro->id => 1]], [$summary['pieces'], $summary['offers']]);
        // A sold-out line cannot be raised, only lowered or removed; nor can one without a price.
        $this->send('PUT', "/cart/{$code}/items/{$short->id}", ['quantity' => 2])->assertOk();
        $this->send('PUT', "/cart/{$code}/items/{$soldOut->id}", ['quantity' => 2])->assertStatus(422)->assertJsonPath('reason', 'gone');
        $this->send('PUT', "/cart/{$code}/items/{$unpriced->id}", ['quantity' => 3])->assertStatus(422)->assertJsonPath('reason', 'gone');
    }

    public function test_a_cart_holds_fifty_lines_and_its_models_hold_the_bounds_whoever_writes(): void
    {
        $cart = Cart::query()->create();
        foreach (range(1, CartItem::LINES) as $index) {
            $cart->items()->create(['product_variant_id' => $this->offer($this->product("Item {$index}"), ['price' => $index])->id]);
        }
        $this->browsers['mine'] = $cart->code;
        $extra = $this->offer($this->product('One too many'), ['price' => 1]);

        $this->send('POST', '/cart/items', ['variant_id' => $extra->id])->assertStatus(422)
            ->assertJsonPath('reason', 'full')->assertJsonPath('limit', CartItem::LINES)->assertJsonPath('cart.count', CartItem::LINES);
        // A line of an offer already in the cart still rises.
        $first = $cart->items()->orderBy('id')->value('product_variant_id');
        $this->send('POST', '/cart/items', ['variant_id' => $first])->assertOk();

        $this->assertRefused('full', fn () => $cart->items()->create(['product_variant_id' => $extra->id]));
        $this->assertRefused('twice', fn () => $cart->items()->create(['product_variant_id' => $first]));
        $this->assertRefused('quantity', fn () => $cart->items()->first()->update(['quantity' => 100]));
        $this->assertRefused('quantity', fn () => $cart->items()->first()->update(['quantity' => 0]));
        // The code is made once and never changes.
        $code = $cart->code;
        $cart->forceFill(['code' => 'aaaaaaaaaa', 'note' => 'kept'])->save();
        $this->assertSame([$code, 'kept'], [$cart->fresh()->code, $cart->fresh()->note]);
        $this->assertSame(1, preg_match('/^[23456789abcdefghjkmnpqrstuvwxyz]{10}$/', $code));
    }

    public function test_an_address_that_is_gone_or_never_was_shows_the_carts_own_page_and_breaks_no_cookie(): void
    {
        $offer = $this->offer($this->product('Seagate Barracuda'), ['price' => 1200]);
        $mine = $this->send('POST', '/cart/items', ['variant_id' => $offer->id])->json('cart.code');

        foreach (['zzzzzzzzzz', 'not-a-code', 'OOOOOOOOOO', str_repeat('a', 300)] as $address) {
            $missing = $this->visit("/cart/{$address}")->assertNotFound();
            $page = $missing->viewData('page');
            $this->assertSame(['Cart/Show', true, null, $mine], [$page['component'], $page['props']['missing'], $page['props']['shown'], $page['props']['cart']['code']]);
            $this->assertNull($missing->getCookie(Carts::COOKIE));
            $head = $missing->viewData('head');
            $this->assertSame(['noindex', 'Tento košík už neexistuje — Ningready'], [$head['robots'], $head['title']]);
        }
        $this->send('POST', '/cart/zzzzzzzzzz/items', ['variant_id' => $offer->id])->assertNotFound()->assertJsonPath('reason', 'missing');
        $this->send('GET', '/cart/state?code=zzzzzzzzzz')->assertNotFound()->assertJsonPath('current.code', $mine);

        // A cookie that cannot be read, or names carts that are gone, is as good as none.
        $this->browsers['mine'] = 'zzzzzzzzzz,'.str_repeat('x', 40).',,';
        $this->send('GET', '/cart/state')->assertOk()->assertJsonPath('current.code', null)->assertJsonPath('current.pieces', 0);
        $this->defaultCookies = [];
        $this->withUnencryptedCookie(Carts::COOKIE, 'forged')->getJson('/cart/state')->assertOk()->assertJsonPath('current.code', null);

        // The page of a cart that is gone starts a new one, current from now on; the former stays in the list.
        $this->browsers['mine'] = $mine;
        $started = $this->send('POST', '/cart/items', ['variant_id' => $offer->id, 'start' => true])->assertOk();
        $this->assertNotSame($mine, $started->json('cart.code'));
        $this->assertSame($started->json('cart.code').','.$mine, $this->browsers['mine']);
    }

    public function test_a_line_number_longer_than_an_integer_is_not_found_and_not_a_failure(): void
    {
        foreach (['PUT', 'DELETE'] as $method) {
            $this->send($method, '/cart/abcdefgh/items/99999999999999999999', ['quantity' => 1])->assertNotFound();
        }
    }

    public function test_an_address_no_route_knows_asks_for_the_cart_instead_of_saying_it_is_empty(): void
    {
        $page = $this->get('/no-such-page-here')->assertNotFound()->viewData('page');
        $this->assertSame('Errors/NotFound', $page['component']);
        $this->assertSame(['code' => null, 'lines' => 0, 'pieces' => 0, 'offers' => [], 'read_at' => 0, 'unread' => true], $page['props']['cart']);
    }

    public function test_a_link_to_a_cart_carries_its_pieces_sums_first_names_and_photo_and_is_never_indexed(): void
    {
        $first = $this->offer($this->product('Lenovo ThinkPad X1', translations: ['cs' => ['title' => 'Notebook Lenovo ThinkPad X1']]), ['price' => 21980]);
        $this->photo($first->product, null, 'x1.webp');
        $second = $this->offer($this->product('Dell XPS 13'), ['price' => 1000]);
        $code = $this->send('POST', '/cart/items', ['variant_id' => $first->id])->json('cart.code');
        $this->send('POST', '/cart/items', ['variant_id' => $second->id, 'quantity' => 2]);

        $head = $this->in('crawler')->visit("/cart/{$code}")->assertOk()->viewData('head');
        $this->assertSame(['Košík — Ningready', 'noindex', url('/cart/'.$code), url("/storage/products/{$first->product_id}/x1.webp"), 'summary_large_image'],
            [$head['title'], $head['robots'], $head['canonical'], $head['image'], $head['card']]);
        $this->assertMatchesRegularExpression('/^3 ks · 23\h980\hKč · Notebook Lenovo ThinkPad X1, Dell XPS 13$/u', $head['description']);

        $this->withUnencryptedCookie('catalog_locale', 'uk');
        $this->assertSame('Кошик — Ningready', $this->in('reader')->visit("/cart/{$code}")->viewData('head')['title']);
        $empty = $this->in('nobody')->visit('/cart')->assertOk()->viewData('head');
        $this->assertSame(['Кошик — Ningready', 'Кошик порожній', 'noindex'], [$empty['title'], $empty['description'], $empty['robots']]);
    }

    public function test_carts_nobody_opened_or_changed_for_half_a_year_go_and_empty_ones_after_a_week(): void
    {
        $offer = $this->offer($this->product('Old goods'), ['price' => 10]);
        $cart = function (int $changed, ?int $seen, bool $lines = true) use ($offer): Cart {
            $cart = Cart::query()->create();
            if ($lines) {
                $cart->items()->create(['product_variant_id' => $offer->id]);
            }
            DB::table('carts')->where('id', $cart->id)->update(['updated_at' => now()->subDays($changed), 'seen_at' => $seen === null ? null : now()->subDays($seen)]);

            return $cart;
        };
        $forgotten = $cart(181, 181);
        $neverSeen = $cart(181, null);
        $opened = $cart(400, 10);
        $changed = $cart(5, 300);
        $emptyOld = $cart(8, 8, false);
        $emptyNew = $cart(6, 6, false);

        $this->artisan('model:prune', ['--model' => [Cart::class]])->assertSuccessful();

        $this->assertSame([$opened->id, $changed->id, $emptyNew->id], Cart::query()->orderBy('id')->pluck('id')->all());
        $this->assertSame(2, CartItem::query()->count());
        $this->assertModelMissing($forgotten);
        $this->assertModelMissing($neverSeen);
        $this->assertModelMissing($emptyOld);
        $this->assertTrue(collect(app(Schedule::class)->events())->contains(fn ($event): bool => str_contains((string) $event->command, 'model:prune')
            && str_contains((string) $event->command, 'Cart') && $event->expression === '0 0 * * *'));
    }

    public function test_opening_a_cart_writes_at_most_once_a_day_and_does_not_count_as_a_change(): void
    {
        $this->travelTo('2026-12-17 10:00:00');
        $offer = $this->offer($this->product('Seen goods'), ['price' => 10]);
        $code = $this->send('POST', '/cart/items', ['variant_id' => $offer->id])->json('cart.code');
        $this->travelTo('2026-12-18 12:00:00');

        $this->in('other')->visit("/cart/{$code}")->assertOk();
        $cart = Cart::query()->firstWhere('code', $code);
        $this->assertSame(['2026-12-18 12:00:00', '2026-12-17 10:00:00'], [$cart->seen_at->format('Y-m-d H:i:s'), $cart->updated_at->format('Y-m-d H:i:s')]);
        $this->travelTo('2026-12-18 20:00:00');
        $queries = $this->queries(fn () => $this->in('other')->visit("/cart/{$code}")->assertOk());
        $this->assertSame('2026-12-18 12:00:00', $cart->fresh()->seen_at->format('Y-m-d H:i:s'));
        $this->assertSame([], array_filter($queries, fn (string $sql): bool => str_starts_with(strtolower($sql), 'update')));
    }

    public function test_the_queries_do_not_grow_with_the_lines_and_a_visitor_without_a_cart_costs_none(): void
    {
        $brand = Brand::query()->create(['name' => 'Lenovo', 'slug' => 'lenovo']);
        $cart = fn (int $lines): Cart => tap(Cart::query()->create(), function (Cart $cart) use ($lines, $brand): void {
            foreach (range(1, $lines) as $index) {
                $product = $this->product("Goods {$lines}-{$index}");
                $product->update(['brand_id' => $brand->id]);
                $offer = $this->offer($product, ['price' => 100 + $index, 'quantity' => 2]);
                $this->offer($product, ['price' => 50 + $index, 'condition' => 'used']);
                $this->photo($product, null, "goods-{$index}.webp");
                $cart->items()->create(['product_variant_id' => $offer->id]);
            }
        });
        [$small, $large] = [$cart(2), $cart(30)];
        $group = CustomerGroup::query()->create(['name' => 'Wholesale']);
        $customer = Customer::query()->create(['customer_group_id' => $group->id, 'name' => 'Partner', 'email' => 'p@example.test', 'password' => 'secret-password']);
        $this->actingAs($customer, 'customer');
        $this->app->forgetScopedInstances();

        $count = function (Cart $shown): array {
            $line = $shown->items()->value('product_variant_id');
            // A line raised from one to two each time: the same change, the same checks.
            $shown->items()->update(['quantity' => 1]);

            return [
                count($this->queries(fn () => $this->in('a')->visit("/cart/{$shown->code}")->assertOk())),
                count($this->queries(fn () => $this->in('a')->send('GET', "/cart/state?code={$shown->code}")->assertOk())),
                count($this->queries(fn () => $this->in('a')->send('PUT', "/cart/{$shown->code}/items/{$line}", ['quantity' => 2])->assertOk())),
            ];
        };
        // The first answer of a test also reads what later ones find at hand (the signed-in customer's group), and the
        // first opening of a cart is written, once: each cart is opened before it is counted.
        $this->browsers['a'] = $small->code;
        $count($small);
        $few = $count($small);
        $this->browsers['a'] = $large->code;
        $count($large);
        $many = $count($large);
        $this->assertSame($few, $many);
        // An opening in the second the cart was made reads as one and was written once, whatever the clock showed.
        $this->assertNotNull($large->refresh()->openedAt());
        $this->assertSame([], array_filter($this->queries(fn () => $this->in('a')->visit("/cart/{$large->code}")->assertOk()),
            fn (string $sql): bool => str_starts_with(strtolower($sql), 'update')));

        // A visitor without the cookie: the header's cart is known without a query.
        $this->assertSame([], $this->queries(fn () => $this->in('nobody')->send('GET', '/cart/state')->assertOk()->assertJsonPath('current.code', null)));
        $this->assertSame([], $this->queries(fn () => app(Carts::class)->summary(Request::create('/'))));
    }

    public function test_the_chat_puts_a_cart_together_in_one_batch_and_gets_its_address_at_once(): void
    {
        $first = $this->offer($this->product('Lenovo ThinkCentre M70q'), ['price' => 8000]);
        $second = $this->offer($this->product('Dell P2422H'), ['price' => 3500]);
        $service = app(DatabaseOperatorService::class);

        $result = $service->execute($service->prepare([
            ['action' => 'create', 'table' => 'carts', 'ref' => 'ivan', 'values' => ['note' => 'Для Ивана']],
            ['action' => 'create', 'table' => 'cart_items', 'values' => ['cart_id' => ['$ref' => 'ivan.id'], 'product_variant_id' => $first->id, 'quantity' => 2]],
            ['action' => 'create', 'table' => 'cart_items', 'values' => ['cart_id' => ['$ref' => 'ivan.id'], 'product_variant_id' => $second->id]],
        ]));
        $code = $result['references']['ivan']['code'];
        $this->assertTrue(Cart::wellFormed($code));
        $this->assertSame([$result['references']['ivan']['id'] => $code], $result['commands'][0]['codes']);
        $this->assertSame([$first->id => 2, $second->id => 1], $this->lines($code));
        // «Что в корзине <ссылка>»: the code at the end of the address finds it.
        $found = $service->query('carts', ['filters' => [['column' => 'code', 'value' => $code]]]);
        $this->assertSame(['Для Ивана', $code], [$found['rows'][0]['note'], $found['rows'][0]['code']]);
        // A cart needs nothing written; its code is not the chat's to write.
        $bare = $service->execute($service->prepare([['action' => 'create', 'table' => 'carts', 'ref' => 'bare', 'values' => []]]));
        $this->assertTrue(Cart::wellFormed($bare['references']['bare']['code']));
        $this->expectException(ValidationException::class);
        $service->prepare([['action' => 'update', 'table' => 'carts', 'selection' => ['all' => true], 'values' => ['code' => 'aaaaaaaaaa']]]);
    }

    public function test_the_chat_meets_the_same_bounds_and_sees_what_a_deletion_takes(): void
    {
        $offer = $this->offer($this->product('Bounded'), ['price' => 10]);
        $cart = Cart::query()->create();
        $cart->items()->create(['product_variant_id' => $offer->id]);
        $service = app(DatabaseOperatorService::class);

        $this->assertRefused('twice', fn () => $service->execute($service->prepare([
            ['action' => 'create', 'table' => 'cart_items', 'values' => ['cart_id' => $cart->id, 'product_variant_id' => $offer->id]]])));
        $this->assertSame([['table' => 'cart_items', 'count' => 1, 'action' => 'delete', 'values' => []]],
            $service->prepare([['action' => 'delete', 'table' => 'carts', 'selection' => ['ids' => [$cart->id]]]])['commands'][0]['effects']);
        $this->assertContains(['table' => 'cart_items', 'count' => 1, 'action' => 'delete', 'values' => []],
            $service->prepare([['action' => 'delete', 'table' => 'product_variants', 'selection' => ['ids' => [$offer->id]]]])['commands'][0]['effects']);
    }

    public function test_a_card_says_how_many_offers_it_stands_for_and_the_carts_search_lists_offers(): void
    {
        $product = $this->product('Samsung T7 Shield');
        $new = $this->offer($product, ['price' => 2490, 'is_default' => true]);
        $used = $this->offer($product, ['price' => 1690, 'condition' => 'used', 'color' => 'Blue', 'translations' => ['cs' => ['color' => 'Modrá']]]);
        $this->offer($product, ['price' => 990, 'condition' => 'refurbished', 'stock_status' => 'out_of_stock']);
        $single = $this->product('Samsung T9');
        $this->offer($single, ['price' => 3990]);

        $cards = collect($this->visit('/catalog')->viewData('page')['props']['products']['data'])->keyBy('id');
        $this->assertSame([2, 1], [$cards[$product->id]['offers'], $cards[$single->id]['offers']]);

        $rows = $this->getJson('/search/suggest?q=samsung&offers=1')->assertOk()->json('items');
        $this->assertSame([$used->id, $new->id], array_column(array_filter($rows, fn (array $row): bool => str_starts_with($row['title'], 'Samsung T7')), 'variant_id'));
        $row = collect($rows)->firstWhere('variant_id', $used->id);
        $this->assertSame(['used', 1690, 'Blue', ['cs' => ['color' => 'Modrá']], false], [$row['condition'], $row['price'], $row['variant']['color'],
            $row['variant']['translations'], $row['variant']['is_base_configuration']]);
        // Without `offers`, the start page's search answers as before: products.
        $this->assertArrayNotHasKey('variant_id', $this->getJson('/search/suggest?q=samsung')->json('items.0'));
    }

    public function test_clearing_the_catalog_clears_the_carts_with_it_and_says_how_many(): void
    {
        $offer = $this->offer($this->product('Cleared with the catalog'), ['price' => 10]);
        Cart::query()->create()->items()->create(['product_variant_id' => $offer->id, 'quantity' => 2]);
        Cart::query()->create();
        config(['services.admin.name' => 'Cleanup Admin']);
        $actor = User::factory()->create(['name' => 'Cleanup Admin', 'is_admin' => true]);
        $cleanup = app(CatalogCleanupService::class);

        $plan = $cleanup->prepare('catalog', [], $actor);
        $this->assertSame([[1, 'Строки корзин'], [2, 'Корзины по ссылке']],
            [[$plan['counts']['cart_items'], $plan['labels']['cart_items']], [$plan['counts']['carts'], $plan['labels']['carts']]]);
        // Between the preview and the confirmation a visitor changes one cart and starts another: the cleanup goes on and
        // takes them as they stand. What the shop itself keeps still stops it when it changed.
        CartItem::query()->firstOrFail()->update(['quantity' => 1]);
        Cart::query()->create()->items()->create(['product_variant_id' => $offer->id]);
        $result = $cleanup->execute($plan, $actor);
        $this->assertSame([2, 3], [$result['deleted']['cart_items'], $result['deleted']['carts']]);
        $this->assertDatabaseCount('carts', 0);

        Cart::query()->create();
        Storage::fake('public');
        $this->artisan('catalog:reset-test-data', ['--force' => true])->expectsOutputToContain('carts 1->0')->assertSuccessful();
        $this->assertDatabaseCount('carts', 0);
    }

    // Helpers

    private function in(string $browser): self
    {
        $this->browser = $browser;

        return $this;
    }

    /** A request from the browser in use, carrying its cookie and keeping what the answer sets. */
    private function send(string $method, string $uri, array $data = [], bool $json = true): TestResponse
    {
        $this->defaultCookies = array_filter([Carts::COOKIE => $this->browsers[$this->browser] ?? null], fn (?string $value): bool => $value !== null);
        unset($this->unencryptedCookies[Carts::COOKIE]);
        // Every request gets its own scoped services and its own queued cookies, as it does on the server.
        $this->app->forgetScopedInstances();
        $this->app['cookie']->flushQueuedCookies();
        // A JSON request carries the cookies only when told to, as a browser's fetch with credentials does.
        $response = $json ? $this->withCredentials()->json($method, $uri, $data)
            : $this->call($method, $uri, $data, $this->prepareCookiesForRequest(), [], $this->transformHeadersToServerVars($this->defaultHeaders));
        $cookie = $response->getCookie(Carts::COOKIE);
        if ($cookie !== null) {
            $this->browsers[$this->browser] = $cookie->getValue();
        }

        return $response;
    }

    private function visit(string $uri): TestResponse
    {
        return $this->send('GET', $uri, [], false);
    }

    /** @return array<int, int> configuration => quantity, in the order of the lines */
    private function lines(string $code): array
    {
        return CartItem::query()->whereHas('cart', fn ($cart) => $cart->where('code', $code))->orderBy('created_at')->orderBy('id')
            ->pluck('quantity', 'product_variant_id')->all();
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

    private function assertRefused(string $reason, callable $write): void
    {
        try {
            $write();
        } catch (CartRefused $refused) {
            $this->assertSame($reason, $refused->reason);

            return;
        }
        $this->fail("The write was not refused ({$reason}).");
    }

    private function product(string $title, array $attributes = [], array $translations = []): Product
    {
        static $minute = 0;

        return Product::query()->create(['title' => $title, 'slug' => str($title)->slug()->toString(),
            'category_id' => Category::query()->where('slug', 'laptops')->value('id'), 'product_type' => 'laptop',
            'status' => 'published', 'is_active' => true, 'published_at' => now()->addMinutes(++$minute),
            'translations' => $translations ?: null, ...$attributes]);
    }

    private function offer(Product $product, array $attributes): ProductVariant
    {
        return $product->variants()->create([
            // More of an offer than a line holds, unless the test is about how many there are.
            'quantity' => ($attributes['stock_status'] ?? 'in_stock') === 'in_stock' ? 200 : 0, 'condition' => 'new', 'currency' => 'CZK', 'stock_status' => 'in_stock', 'is_default' => false, 'is_active' => true,
            ...$attributes,
        ]);
    }

    private function photo(Product $product, ?ProductVariant $variant, string $file): ProductMedia
    {
        return $product->media()->create(['product_variant_id' => $variant?->id, 'type' => 'image', 'disk' => 'public',
            'path' => "products/{$product->id}/{$file}", 'verification_status' => 'manual', 'is_primary' => true]);
    }
}
