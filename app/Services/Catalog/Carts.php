<?php

namespace App\Services\Catalog;

use App\Exceptions\CartRefused;
use App\Models\AppSetting;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\ProductVariant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Carts that have addresses of their own (decision of 2026-12-17). An ordinary cart - a button on the goods, a number
 * in the header, a panel - that is also a page: `/cart/<code>` opens in a tab of its own, can be sent, and can be put
 * together right there. The shop sends a ready set; the customer changes it and sends the same address back (Shopify's
 * cart permalinks and PCPartPicker's part lists work so).
 *
 * The browser remembers its carts in one cookie: up to six codes, the first the current one - the one the shop's
 * buttons fill and the header counts; after «new cart» it has carts and no current one. A cart exists from its first
 * item. A line is always read as its offer stands now, at today's price for this visitor: nothing is reserved, and no
 * price or name is kept from the moment of adding. One instance per request: it reads the cookie once and keeps the
 * list as this request changed it, so the header shared with the same answer already counts the new current cart.
 *
 * The shop's side (decision of 2026-12-17, the next module): the shop puts a cart together for somebody and sends its
 * address (`compose()`), changes it from the chat (`change()`, `assign()`), lists carts with their sums (`overview()`)
 * and sells one (`forSale()`). An address means the same everywhere (`codeOf()`), and a customer's cart is counted at
 * the prices that customer sees on its page. The admin and the chat go through the same checks as the storefront.
 */
final class Carts
{
    public const string COOKIE = 'cart';

    /** How many carts a browser remembers, the current one included. */
    public const int REMEMBERED = 6;

    private const int COOKIE_MINUTES = 60 * 24 * 365;

    /** @var array{0: ?string, 1: list<string>}|null the current code and the others, as this request has them */
    private ?array $codes = null;

    /** The request the list was read for: another request reads its own cookie (a test serves many with one container). */
    private ?Request $reading = null;

    /** @var array<string, Cart|null> carts looked up by their code in this request */
    private array $found = [];

    /** @var array{0: ?string}|null the shop's public address, read once */
    private ?array $publicBase = null;

    public function __construct(private readonly ProductCardPayload $cards, private readonly CustomerPricing $pricing) {}

    /** The server's clock in microseconds: a state read later says more than one read earlier. */
    public static function clock(): int
    {
        return (int) round(microtime(true) * 1_000_000);
    }

    /**
     * What every page shares for the header and the buttons: the browser's current cart, how many pieces it counts,
     * which offers are in it and how many, and when it was read. A browser without the cookie costs no query.
     *
     * @return array{code: ?string, pieces: int, offers: array<int, int>, read_at: int}
     */
    public function summary(Request $request): array
    {
        $read = self::clock();
        $current = $this->current($request);
        if ($current === null) {
            return ['code' => null, 'pieces' => 0, 'offers' => [], 'read_at' => $read];
        }
        $this->seen($current);
        $offers = [];
        foreach ($this->standing([$current->id]) as $line) {
            if ($line['counted'] > 0) {
                $offers[$line['variant_id']] = $line['counted'];
            }
        }

        return ['code' => $current->code, 'pieces' => array_sum($offers), 'offers' => $offers, 'read_at' => $read];
    }

    /**
     * What a page drawn without its middleware shares (an address no route knows: its cookies are still sealed): the
     * cart is not known there, and the page asks for it itself instead of saying that there is none.
     *
     * @return array{code: null, pieces: int, offers: array<int, int>, read_at: int, unread: true}
     */
    public static function unread(): array
    {
        return ['code' => null, 'pieces' => 0, 'offers' => [], 'read_at' => 0, 'unread' => true];
    }

    /** The browser's current cart, when it has one that is still there. */
    public function current(Request $request): ?Cart
    {
        [$current] = $this->codes($request);

        return $current === null ? null : $this->found[$current];
    }

    /** A cart by its code; a code that is not well formed is not looked up. */
    public function find(Request $request, mixed $code): ?Cart
    {
        $this->reading($request);
        if (! Cart::wellFormed($code)) {
            return null;
        }
        if (! array_key_exists($code, $this->found)) {
            $this->found[$code] = Cart::query()->firstWhere('code', $code);
        }

        return $this->found[$code];
    }

    /**
     * Opening an address (rule 4 of the decision). The current cart: nothing changes. No current cart, or an empty one:
     * the opened one becomes current - the customer who got a link, or the owner on a second device. Another cart with
     * goods is current: it stays so, and the opened one is remembered after it; the page then offers to use the opened
     * one or to add everything from it. A cart with goods is never replaced silently.
     *
     * @return string `current`, `adopted` or `other`
     */
    public function open(Request $request, Cart $cart): string
    {
        [$current, $others] = $this->codes($request);
        if ($current === $cart->code) {
            return 'current';
        }
        if ($current === null || ! $this->hasLines($this->found[$current])) {
            // An empty former current cart had nothing in it to lose: it is not remembered.
            $this->remember($cart->code, $others);

            return 'adopted';
        }
        $this->remember($current, [$cart->code, ...$others]);

        return 'other';
    }

    /**
     * «Use this one»: the cart of the address becomes the one the shop's buttons fill; the former stays in the list,
     * unless nothing is left in it.
     */
    public function choose(Request $request, Cart $cart): void
    {
        [$current, $others] = $this->codes($request);
        if ($current !== $cart->code) {
            $former = $current !== null && $this->hasLines($this->found[$current]) ? [$current] : [];
            $this->remember($cart->code, [...$former, ...$others]);
        }
    }

    /** «New cart»: the shop's buttons start an empty one; the former stays in the list by its address. */
    public function fresh(Request $request): void
    {
        [$current, $others] = $this->codes($request);
        $former = $current !== null && $this->hasLines($this->found[$current]) ? [$current] : [];
        $this->remember(null, [...$former, ...$others]);
    }

    /**
     * Pieces of an offer into a cart: the cart given (a page's own search), else the browser's current one, made on the
     * first item; `$start` makes a new current cart whatever the browser has (the page of a cart that is gone offers
     * to start one). The same offer added again raises its line. Refused with the reason: an offer that cannot be
     * bought, more than the known stock or than a line holds, and a full cart.
     */
    public function add(Request $request, ?Cart $cart, int $variantId, int $quantity = 1, bool $start = false): Cart
    {
        $variant = $this->buyable($variantId);
        $made = null;
        $target = $this->writing(function () use ($request, $cart, $variant, $quantity, $start, &$made): Cart {
            $made = null;
            $target = $cart ?? ($start ? null : $this->current($request));
            // A refused line undoes the cart made for it with the rest of the transaction.
            if ($target === null) {
                $target = $made = Cart::query()->create(['customer_id' => $this->pricing->customer()?->id]);
            }
            $this->raise($target, $variant, $quantity);

            return $target;
        });
        if ($made !== null) {
            [$current, $others] = $this->codes($request);
            $this->found[$made->code] = $made;
            $former = $current !== null && $this->hasLines($this->found[$current]) ? [$current] : [];
            $this->remember($made->code, [...$former, ...$others]);
        }

        return $target;
    }

    /**
     * A line's quantity as the page's controls set it. Lowering needs nothing; raising, or a removed line put back
     * («undo»), needs the offer to be on sale and the stock to have it. A line put back stands where it stood: the
     * page gives back the moment it was added, which is believed when it falls within the cart's life.
     */
    public function put(Cart $cart, int $variantId, int $quantity, ?string $addedAt = null): void
    {
        $this->writing(function () use ($cart, $variantId, $quantity, $addedAt): void {
            $line = $cart->items()->where('product_variant_id', $variantId)->first();
            if ($line !== null && $quantity <= $line->quantity) {
                $line->update(['quantity' => $quantity]);

                return;
            }
            $this->within($this->buyable($variantId), $quantity);
            if ($line !== null) {
                $line->update(['quantity' => $quantity]);

                return;
            }
            $line = $cart->items()->make(['product_variant_id' => $variantId, 'quantity' => $quantity]);
            $at = $this->believed($cart, $addedAt);
            if ($at !== null) {
                $line->created_at = $at;
            }
            $line->save();
        });
    }

    public function remove(Cart $cart, int $variantId): void
    {
        $cart->items()->where('product_variant_id', $variantId)->first()?->delete();
    }

    /**
     * «Add everything to mine»: the lines of a cart opened by its address are copied into the browser's current cart; a
     * line in both keeps the larger quantity, and the opened cart is left as it is. What cannot be bought is not copied,
     * a quantity is cut to the known stock, and a full cart takes what fits. Without a current cart the copy starts one.
     *
     * @return array{0: Cart|null, 1: int} the cart that took the lines (null when nothing could be taken) and how many did not fit
     */
    public function take(Request $request, Cart $from): array
    {
        $current = $this->current($request);
        if ($current?->is($from)) {
            return [$from, 0];
        }
        $lines = $from->items()->with('variant.product')->orderBy('created_at')->orderBy('id')->get();
        $made = null;
        $missed = 0;
        $target = $this->writing(function () use ($current, $lines, &$made, &$missed): ?Cart {
            [$made, $missed] = [null, 0];
            $target = $current;
            $mine = $target?->items()->get()->keyBy('product_variant_id') ?? collect();
            foreach ($lines as $line) {
                $variant = $line->variant;
                if (! self::facts($variant->product->isOnSale(), (bool) $variant->is_active, $variant->isPriced(), (string) $variant->stock_status, (int) $variant->quantity, 1)['buyable']) {
                    continue;
                }
                $quantity = min((int) $line->quantity, self::left((string) $variant->stock_status, (int) $variant->quantity) ?? CartItem::MOST);
                $own = $mine->get($variant->id);
                if ($own !== null) {
                    if ($quantity > $own->quantity) {
                        $own->update(['quantity' => $quantity]);
                    }

                    continue;
                }
                if ($mine->count() >= CartItem::LINES) {
                    $missed++;

                    continue;
                }
                $target ??= $made = Cart::query()->create(['customer_id' => $this->pricing->customer()?->id]);
                $mine->put($variant->id, $target->items()->create(['product_variant_id' => $variant->id, 'quantity' => $quantity]));
            }

            return $target;
        });
        if ($made !== null) {
            [, $others] = $this->codes($request);
            $this->found[$made->code] = $made;
            $this->remember($made->code, $others);
        }

        return [$target, $missed];
    }

    /**
     * The whole cart as it stands now, for this visitor: what the page and the panel read, and what every change answers
     * with. A line is built as a card is (`ProductCardPayload`: the title and its translations, today's price for this
     * visitor, the photo `OfferPhotos` gives the offer), and says what is true of it now: fewer left than asked, or no
     * longer sold - an offer that lost its price is one no longer sold (decision of 2026-12-19). Sums are by currency
     * and counted here. The queries do not grow with the lines.
     *
     * @return array<string, mixed>
     */
    public function sheet(Cart $cart): array
    {
        $read = self::clock();
        $this->seen($cart);
        $items = $cart->items()->orderBy('created_at')->orderBy('id')->with(['variant.product' => fn ($product) => $product->withPricedOffer()->with([
            'brand:id,name', 'category:id,name,slug', 'category.translations:id,category_id,locale,name', 'variants',
            'media' => fn ($media) => OfferPhotos::shown($media)->select(['id', 'product_id', 'product_variant_id', 'disk', 'path', 'url']),
        ])])->get();

        $lines = [];
        foreach ($items as $item) {
            $variant = $item->variant;
            $product = $variant->product;
            // A line shows no characteristics: the card's are not read for it.
            $variant->setRelation('attributes', new EloquentCollection);
            $card = $this->cards->for($product, $variant);
            $shown = $product->isShownOnSite();
            $facts = self::facts($product->isOnSale(), (bool) $variant->is_active, $variant->isPriced(), (string) $variant->stock_status, (int) $variant->quantity, (int) $item->quantity);
            $buyable = $facts['buyable'];
            $elsewhere = ! $buyable && $shown && ProductVariant::offeredAmong($product->variants)
                ->contains(fn (ProductVariant $offer): bool => $offer->id !== $variant->id && $offer->stock_status !== ProductVariant::OUT_OF_STOCK);
            $lines[] = [
                'variant_id' => $variant->id,
                'product_id' => $product->id,
                'quantity' => (int) $item->quantity,
                'counted' => $facts['counted'],
                'most' => $buyable ? min(CartItem::MOST, $facts['left'] ?? CartItem::MOST) : 0,
                'state' => self::state($facts, (int) $item->quantity),
                'left' => $facts['left'],
                // A product the storefront does not show has no page to lead to; one no longer sold in this offer leads to its others.
                'url' => $buyable ? $card['url'] : ($shown ? '/products/'.$product->slug : null),
                'others_url' => $elsewhere ? '/products/'.$product->slug : null,
                'title' => $card['title'],
                'translations' => $card['translations'],
                'brand' => $card['brand'],
                'condition' => $card['condition'],
                'variant' => ProductCardPayload::offerWords($variant),
                'price' => $card['price'],
                'compare_at_price' => $card['compare_at_price'],
                'own_price' => $card['own_price'],
                'currency' => $card['currency'],
                'sum' => $card['price'] === null || $facts['counted'] === 0 ? null : round($card['price'] * $facts['counted'], 2),
                'image' => $card['image'],
                'added_at' => $item->created_at?->toIso8601String(),
            ];
        }

        return ['code' => $cart->code, 'url' => $cart->url(), ...self::totals($lines), 'lines' => $lines,
            'count' => count($lines), 'limit' => CartItem::LINES, 'read_at' => $read];
    }

    /**
     * The other carts this browser remembers, for the foot of a cart's page: the address, how many pieces it counts and
     * its sums at today's prices for this visitor. The current one first, marked.
     *
     * @return list<array{code: string, url: string, current: bool, lines: int, pieces: int, totals: list<array{currency: string, sum: float}>}>
     */
    public function others(Request $request, ?Cart $shown): array
    {
        [$current, $others] = $this->codes($request);
        $carts = collect([$current, ...$others])->filter()->reject(fn (string $code): bool => $code === $shown?->code)
            ->map(fn (string $code): Cart => $this->found[$code])->values();
        if ($carts->isEmpty()) {
            return [];
        }
        $lines = collect($this->standing($carts->pluck('id')->all()))->groupBy('cart_id');

        return $carts->map(function (Cart $cart) use ($lines, $current): array {
            $own = $lines->get($cart->id, collect());

            return ['code' => $cart->code, 'url' => $cart->url(), 'current' => $cart->code === $current,
                'lines' => $own->count(), ...self::totals($own->all())];
        })->all();
    }

    /**
     * What an address means (rule 5 of the shop's side): the code of a cart, from a full address of any host, with or
     * without `https://`, a path, or the bare code; spaces around and capitals do not matter. The sale form, the list of
     * carts and the chat ask here, and only here. Whether such a cart exists is `byAddress()`.
     */
    public static function codeOf(mixed $address): ?string
    {
        if (! is_string($address) && ! is_int($address)) {
            return null;
        }
        $text = mb_strtolower(trim((string) $address));
        if (preg_match('~(?:^|/)cart/([^/?#\s]+)/?(?:[?#]\S*)?$~u', $text, $path) === 1) {
            $text = $path[1];
        }

        return Cart::wellFormed($text) ? $text : null;
    }

    /** The cart an address or a code names, when there is one. */
    public static function byAddress(mixed $address): ?Cart
    {
        $code = self::codeOf($address);

        return $code === null ? null : Cart::query()->firstWhere('code', $code);
    }

    /**
     * The address a cart is sent by: the shop's public address - the one the chat gives (`GetSystemStatus`) - with the
     * cart's code. The admin may be opened by an address a customer cannot reach; a shop without a public address sends
     * the cart's own (`Cart::url()`).
     */
    public function address(Cart $cart): string
    {
        $this->publicBase ??= [self::publicBase()];

        return $this->publicBase[0] === null ? $cart->url() : $this->publicBase[0].'/cart/'.$cart->code;
    }

    /**
     * A cart the shop puts together and sends: for a customer of the shop or for whom its words say, with the lines given.
     * Nobody has to be named: a cart made in a hurry says that the shop made it, so the shop's list still shows it among
     * its own and not among the visitors'. Each line is checked as the storefront checks one, and nothing is reserved; one
     * refused line refuses the whole cart, and nothing is written.
     *
     * @param  array<int|string, array{variant_id: mixed, quantity?: mixed}>  $lines  by the caller's own keys, which a refusal names
     */
    public function compose(array $lines, ?int $customerId, ?string $note): Cart
    {
        if ($customerId === null && blank($note)) {
            $note = __('Собрана магазином');
        }
        if ($lines === []) {
            throw CartRefused::nothing();
        }

        return $this->writing(function () use ($lines, $customerId, $note): Cart {
            $cart = Cart::query()->create(['customer_id' => $customerId, 'note' => $note]);
            $this->change($cart, $lines);

            return $cart;
        });
    }

    /**
     * Lines changed in one step, as the chat changes a cart: each line adds pieces of its offer - the same offer raises
     * its line - or, with `$set`, sets its line to the quantity given, zero taking the line away. Adding and raising need
     * the offer to be on sale and the stock to have it, as on the storefront; lowering needs nothing. Every refused line
     * is said, each by its key, and then nothing is written.
     *
     * @param  array<int|string, array{variant_id: mixed, quantity?: mixed}>  $lines  by the caller's own keys, which a refusal names
     */
    public function change(Cart $cart, array $lines, bool $set = false): void
    {
        $this->writing(function () use ($cart, $lines, $set): void {
            $refused = [];
            foreach ($lines as $key => $line) {
                $variantId = (int) ($line['variant_id'] ?? 0);
                $quantity = (int) ($line['quantity'] ?? 1);
                try {
                    if (! $set) {
                        $this->raise($cart, $this->buyable($variantId), $quantity);
                    } elseif ($quantity > 0) {
                        $this->put($cart, $variantId, $quantity);
                    } elseif ($cart->items()->where('product_variant_id', $variantId)->exists()) {
                        $this->remove($cart, $variantId);
                    } else {
                        throw CartRefused::absent();
                    }
                } catch (CartRefused $refusal) {
                    $refused[$key] = $refusal;
                }
            }
            if ($refused !== []) {
                throw CartRefused::lines($refused);
            }
        });
    }

    /**
     * Whom a cart is for, as the shop says it anew: a customer of the shop, words of its own, or both - never neither,
     * which would hide the cart among the visitors' own.
     */
    public function assign(Cart $cart, ?int $customerId, ?string $note): void
    {
        self::named($customerId, $note);
        $cart->update(['customer_id' => $customerId, 'note' => $note]);
    }

    /**
     * The offers of a product a cart can take, in the order its card shows them: the cheapest first (`offeredAmong()`).
     * None while the product is off sale, or when every offer is switched off, without a price or sold out.
     *
     * @return Collection<int, ProductVariant>
     */
    public static function offersOf(Product $product): Collection
    {
        $onSale = $product->isOnSale();

        return ProductVariant::offeredAmong($product->variants)->filter(fn (ProductVariant $variant): bool => self::facts($onSale,
            (bool) $variant->is_active, $variant->isPriced(), (string) $variant->stock_status, (int) $variant->quantity, 1)['buyable'])->values();
    }

    /**
     * Carts as the shop reads them (rule 6 of the shop's side): a cart of a customer at the prices that customer sees on
     * its page - their group's - and any other at the ordinary prices; its lines, pieces and sums counted as the cart's
     * page counts them. One query for the lines and one for each group's prices, whatever the number of carts. Reading
     * is not opening: the moment the cart was last opened stays as the site left it.
     *
     * @param  iterable<Cart>  $carts  with `customer.group` loaded, or it is read for each
     * @return array<int, array{lines: list<array<string, mixed>>, pieces: int, totals: list<array{currency: string, sum: float}>}> by the cart's id
     */
    public function overview(iterable $carts): array
    {
        $prices = [];
        $ofGroup = [];
        foreach ($carts as $cart) {
            $group = CustomerPricing::groupOf($cart->customer);
            $prices[$cart->id] = $ofGroup[$group?->id ?? 0] ??= CustomerPricing::ofGroup($group);
        }
        if ($prices === []) {
            return [];
        }
        $lines = collect($this->standing(array_keys($prices), $prices))->groupBy('cart_id');

        return collect($prices)->map(function (CustomerPricing $pricing, int $id) use ($lines): array {
            $own = $lines->get($id, collect())->all();

            return ['lines' => $own, ...self::totals($own)];
        })->all();
    }

    /**
     * A cart as a sale takes it (rule 2 of the shop's side): each line's offer and how many of it, no more than the items
     * in stock - a sale takes items. A line that cannot be taken whole says why: `off_sale` - its product or its
     * configuration is not sold; `no_price` - its configuration has no price, so the site does not offer it and the cart
     * counts nothing for it (decision of 2026-12-19); `sold_out` - no item in stock; `short` - fewer items than asked,
     * and the line takes those there are. Prices are the ones the cart's customer sees (`overview()`). The cart does not
     * change.
     *
     * @return array{lines: list<array<string, mixed>>, refused: list<array<string, mixed>>, pieces: int, totals: list<array{currency: string, sum: float}>}
     */
    public function forSale(Cart $cart): array
    {
        $taken = [];
        $refused = [];
        foreach ($this->overview([$cart])[$cart->id]['lines'] as $line) {
            $quantity = min($line['asked'], $line['units']);
            $reason = match (true) {
                ! $line['offered'] => 'off_sale',
                ! $line['priced'] => 'no_price',
                $line['stock_status'] === ProductVariant::OUT_OF_STOCK || $quantity < 1 => 'sold_out',
                $quantity < $line['asked'] => 'short',
                default => null,
            };
            if ($reason !== null) {
                $refused[] = [...$line, 'reason' => $reason];
            }
            if ($reason === null || $reason === 'short') {
                $taken[] = [...$line, 'quantity' => $quantity, 'counted' => $quantity, 'sum' => round($line['price'] * $quantity, 2)];
            }
        }

        return ['lines' => $taken, 'refused' => $refused, ...self::totals($taken)];
    }

    /** A line named for the shop: the product's title and, when it is not the product's base one, its configuration. */
    public static function title(array $line): string
    {
        return implode(' · ', array_filter([$line['title'] ?? null, $line['configuration'] ?? null]));
    }

    /**
     * What decides a line, the same everywhere: an offer can be bought while its product is on sale and it is active, has
     * a price (`ProductVariant::isPriced()`, decision of 2026-12-19) and is not sold out. Its stock is known only when it
     * is in stock with units (`left`); on preorder, «check availability» or «in stock» said by hand without units there
     * is no known limit. A line counts what is left of what it asks.
     *
     * @return array{buyable: bool, left: ?int, counted: int}
     */
    private static function facts(bool $onSale, bool $active, bool $priced, string $status, int $units, int $asked): array
    {
        $buyable = $onSale && $active && $priced && $status !== ProductVariant::OUT_OF_STOCK;
        $left = self::left($status, $units);

        return ['buyable' => $buyable, 'left' => $left, 'counted' => $buyable ? min($asked, $left ?? $asked) : 0];
    }

    private static function left(string $status, int $units): ?int
    {
        return $status === ProductVariant::IN_STOCK && $units > 0 ? $units : null;
    }

    /**
     * What a line says of itself: `gone` - it cannot be bought now, `short` - fewer are left than it asks for, or `ok`.
     *
     * @param  array{buyable: bool, left: ?int, counted: int}  $facts
     */
    private static function state(array $facts, int $asked): string
    {
        return ! $facts['buyable'] ? 'gone' : ($facts['left'] !== null && $facts['left'] < $asked ? 'short' : 'ok');
    }

    /**
     * Pieces and the sums by currency in the order the currencies first come. A line counts only what can be bought, and
     * that has a price.
     *
     * @param  array<int, array<string, mixed>>  $lines  with `counted`, `currency` and `sum`
     * @return array{pieces: int, totals: list<array{currency: string, sum: float}>}
     */
    private static function totals(array $lines): array
    {
        $pieces = 0;
        $sums = [];
        foreach ($lines as $line) {
            if ($line['counted'] === 0) {
                continue;
            }
            $pieces += $line['counted'];
            $sums[$line['currency']] = round(($sums[$line['currency']] ?? 0) + $line['sum'], 2);
        }

        return ['pieces' => $pieces,
            'totals' => array_map(fn (string $currency, float $sum): array => ['currency' => $currency, 'sum' => $sum], array_keys($sums), $sums)];
    }

    /**
     * The lines of the carts given, read in one query with what decides them - whether the offer can be bought, how many
     * are left of it and how many items are in stock - and its price today: for this visitor, or with `$prices` each
     * cart's own (the shop's view, the prices the cart's customer sees).
     *
     * @param  list<int>  $cartIds
     * @param  array<int, CustomerPricing>|null  $prices  by the cart's id
     * @return list<array{cart_id: int, variant_id: int, product_id: int, title: string, configuration: ?string, color: ?string, condition: ?string, sku: ?string, asked: int, counted: int, left: ?int, units: int, stock_status: string, offered: bool, priced: bool, buyable: bool, state: string, price: ?float, currency: string, sum: ?float}>
     */
    private function standing(array $cartIds, ?array $prices = null): array
    {
        $rows = ProductVariant::query()
            ->join('cart_items', 'cart_items.product_variant_id', '=', 'product_variants.id')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->whereIn('cart_items.cart_id', $cartIds)->orderBy('cart_items.created_at')->orderBy('cart_items.id')
            ->get(['product_variants.id', 'product_variants.product_id', 'product_variants.name', 'product_variants.color',
                'product_variants.condition', 'product_variants.sku', 'product_variants.price', 'product_variants.currency',
                'product_variants.stock_status', 'product_variants.quantity as units', 'product_variants.is_active',
                'cart_items.cart_id', 'cart_items.quantity as asked',
                'products.title as product_title', 'products.status as product_status', 'products.is_active as product_active']);

        return $rows->map(function (ProductVariant $variant) use ($prices): array {
            // The product's switch, as `Product::isOnSale()` reads it, from the row joined here.
            $onSale = $variant->product_status === 'published' && (bool) $variant->product_active;
            $facts = self::facts($onSale, (bool) $variant->is_active, $variant->isPriced(), (string) $variant->stock_status, (int) $variant->units, (int) $variant->asked);
            $price = ($prices[(int) $variant->cart_id] ?? $this->pricing)->for($variant)['price'];

            return ['cart_id' => (int) $variant->cart_id, 'variant_id' => (int) $variant->id, 'product_id' => (int) $variant->product_id,
                'title' => (string) $variant->product_title, 'configuration' => $variant->name === ProductVariant::DEFAULT_NAME ? null : $variant->name,
                'color' => $variant->color, 'condition' => $variant->condition, 'sku' => $variant->sku,
                'asked' => (int) $variant->asked, 'counted' => $facts['counted'], 'left' => $facts['left'], 'units' => (int) $variant->units,
                'stock_status' => (string) $variant->stock_status, 'offered' => $onSale && (bool) $variant->is_active,
                'priced' => $variant->isPriced(), 'buyable' => $facts['buyable'], 'state' => self::state($facts, (int) $variant->asked),
                'price' => $price, 'currency' => $variant->currency ?: 'CZK', 'sum' => $price === null ? null : round($price * $facts['counted'], 2)];
        })->all();
    }

    /** An offer that can be bought, or the refusal that says why not. */
    private function buyable(int $variantId): ProductVariant
    {
        $variant = ProductVariant::query()->with('product:id,status,is_active')->find($variantId);
        if ($variant === null || ! self::facts((bool) $variant->product?->isOnSale(), (bool) $variant->is_active, $variant->isPriced(), (string) $variant->stock_status, 0, 1)['buyable']) {
            throw CartRefused::gone();
        }

        return $variant;
    }

    /** Pieces of an offer that can be bought into a cart: the same offer raises its line, within the stock and what a line holds. */
    private function raise(Cart $cart, ProductVariant $variant, int $quantity): void
    {
        $line = $cart->items()->where('product_variant_id', $variant->id)->first();
        $asked = ($line?->quantity ?? 0) + max(1, $quantity);
        $this->within($variant, $asked);
        $line === null
            ? $cart->items()->create(['product_variant_id' => $variant->id, 'quantity' => $asked])
            : $line->update(['quantity' => $asked]);
    }

    /** A cart the shop names is for somebody: the shop's list finds it by them, and an anonymous one is a visitor's. */
    private static function named(?int $customerId, ?string $note): void
    {
        if ($customerId === null && blank($note)) {
            throw CartRefused::forWhom();
        }
    }

    /** The shop's public address, when one is set and is a web address. */
    private static function publicBase(): ?string
    {
        $base = rtrim((string) AppSetting::valueFor(AppSetting::TELEGRAM_PROXY_URL, (string) config('services.telegram.proxy_url')), '/');

        return filter_var($base, FILTER_VALIDATE_URL) !== false
            && in_array(strtolower((string) parse_url($base, PHP_URL_SCHEME)), ['http', 'https'], true) ? $base : null;
    }

    /** No more than the known stock, and no more than a line holds. */
    private function within(ProductVariant $variant, int $asked): void
    {
        $left = self::left((string) $variant->stock_status, (int) $variant->quantity);
        if ($left !== null && $asked > $left) {
            throw CartRefused::stock($left);
        }
        if ($asked > CartItem::MOST) {
            throw CartRefused::quantity();
        }
    }

    /** The moment a removed line was added, when it can be true of this cart. */
    private function believed(Cart $cart, ?string $addedAt): ?CarbonImmutable
    {
        try {
            $at = $addedAt === null ? null : CarbonImmutable::parse($addedAt);
        } catch (Throwable) {
            return null;
        }

        return $at !== null && $at->greaterThanOrEqualTo($cart->created_at->subSecond()) && $at->lessThanOrEqualTo(now()) ? $at : null;
    }

    /**
     * A change in one transaction: the count of lines and the line looked for stay what they were until it is written.
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     */
    private function writing(callable $change): mixed
    {
        return DB::transaction($change);
    }

    private function hasLines(?Cart $cart): bool
    {
        return $cart !== null && $cart->items()->exists();
    }

    /**
     * Opening a cart says it is in use, without counting as a change. The first opening after it was made is written at
     * once, so the shop's list tells a sent cart that was opened from one that was not (`Cart::openedAt()`); later ones
     * at most once a day. Moments are kept to the second: an opening in the second the cart was made is written as the
     * next one, or it would not read as an opening and every request of that second would write it again.
     */
    private function seen(Cart $cart): void
    {
        if ($cart->openedAt() === null || $cart->seen_at->lessThan(now()->subDay())) {
            $moment = now()->startOfSecond();
            $cart->seen_at = $cart->created_at !== null && $moment->lessThanOrEqualTo($cart->created_at) ? $cart->created_at->copy()->addSecond() : $moment;
            Cart::query()->whereKey($cart->getKey())->toBase()->update(['seen_at' => $cart->seen_at]);
            $cart->syncOriginalAttribute('seen_at');
        }
    }

    /**
     * The browser's carts as the cookie names them: the current one (the first) and the others, those well formed and
     * still there, in one query. A cookie that cannot be read is as good as none.
     *
     * @return array{0: ?string, 1: list<string>}
     */
    private function codes(Request $request): array
    {
        $this->reading($request);
        if ($this->codes !== null) {
            return $this->codes;
        }
        $raw = $request->cookie(self::COOKIE);
        $named = is_string($raw) ? array_slice(explode(',', $raw), 0, self::REMEMBERED + 1) : [];
        $wanted = array_values(array_unique(array_filter($named, fn (string $code): bool => Cart::wellFormed($code) && ! array_key_exists($code, $this->found))));
        if ($wanted !== []) {
            $there = Cart::query()->whereIn('code', $wanted)->get()->keyBy('code');
            foreach ($wanted as $code) {
                $this->found[$code] = $there->get($code);
            }
        }
        $there = fn (string $code): bool => Cart::wellFormed($code) && $this->found[$code] !== null;
        $current = isset($named[0]) && $there($named[0]) ? $named[0] : null;
        $others = array_values(array_unique(array_filter(array_slice($named, 1), fn (string $code): bool => $code !== $current && $there($code))));

        return $this->codes = [$current, array_slice($others, 0, self::REMEMBERED - ($current === null ? 0 : 1))];
    }

    /** What was read for another request is not this one's. */
    private function reading(Request $request): void
    {
        if ($this->reading !== $request) {
            [$this->reading, $this->codes, $this->found] = [$request, null, []];
        }
    }

    /** The browser's list as it is now: written into the cookie - HTTP only, SameSite=Lax, for a year, sealed by the framework. */
    private function remember(?string $current, array $others): void
    {
        $others = array_values(array_unique(array_filter($others, fn (?string $code): bool => $code !== null && $code !== $current)));
        $this->codes = [$current, array_slice($others, 0, self::REMEMBERED - ($current === null ? 0 : 1))];
        Cookie::queue(Cookie::make(self::COOKIE, implode(',', [$current ?? '', ...$this->codes[1]]), self::COOKIE_MINUTES,
            '/', null, null, true, false, 'lax'));
    }
}
