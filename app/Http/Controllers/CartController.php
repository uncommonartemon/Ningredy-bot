<?php

namespace App\Http\Controllers;

use App\Exceptions\CartRefused;
use App\Models\Cart;
use App\Models\CartItem;
use App\Services\Catalog\Carts;
use App\Services\Catalog\StorefrontHead;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The cart with an address of its own (decision of 2026-12-17): its page `/cart/<code>`, and the small answers the
 * header's panel, the shop's buttons and the page's own controls ask for. Every change answers with the whole cart it
 * changed as it stands now, and with the browser's current cart for the header. The rules live in `Carts` and in the
 * models; here they are only asked.
 */
final class CartController
{
    /**
     * The request's own instance, asked for when needed: a route keeps its controller, and the browser's list must be
     * the one this request read and changed, which the header shared with the answer reads too.
     */
    private function carts(): Carts
    {
        return app(Carts::class);
    }

    /** `/cart`: the browser's current cart by its own address, or the empty page with the search that starts one. */
    public function index(Request $request, StorefrontHead $head): Response
    {
        $current = $this->carts()->current($request);
        if ($current !== null) {
            return redirect('/cart/'.$current->code);
        }

        return $this->page($request, $head, null)->toResponse($request);
    }

    public function show(Request $request, StorefrontHead $head, string $code): Response
    {
        $cart = $this->carts()->find($request, $code);
        if ($cart === null) {
            // A cart that is gone, or an address that never was one: the cart's own page says so and offers to start
            // a new one. The browser's list is left as it is.
            return $this->page($request, $head, null, missing: true)->toResponse($request)->setStatusCode(404);
        }

        return $this->page($request, $head, $cart, $this->carts()->open($request, $cart))->toResponse($request);
    }

    /** The browser's current cart for the header, and a cart in full: the one named, else the current one. */
    public function state(Request $request): JsonResponse
    {
        if (! $request->filled('code')) {
            return $this->answer($request, $this->carts()->current($request));
        }
        $cart = $this->carts()->find($request, $request->query('code'));

        return $cart === null ? $this->missing($request) : $this->answer($request, $cart);
    }

    /**
     * The shop's buttons: an offer into the browser's current cart, made on the first item. `start` makes a new current
     * cart whatever the browser has: the page of a cart that is gone starts one so.
     */
    public function add(Request $request): JsonResponse
    {
        $data = $this->line($request, false);
        try {
            $cart = $this->carts()->add($request, null, $data['variant_id'], $data['quantity'] ?? 1, $request->boolean('start'));
        } catch (CartRefused $refused) {
            return $this->refused($request, $refused, $request->boolean('start') ? null : $this->carts()->current($request));
        }

        return $this->answer($request, $cart);
    }

    /** The search on a cart's page: an offer into the cart shown, whichever the browser's current one is. */
    public function addTo(Request $request, string $code): JsonResponse
    {
        $cart = $this->carts()->find($request, $code);
        if ($cart === null) {
            return $this->missing($request);
        }
        $data = $this->line($request, false);
        try {
            $this->carts()->add($request, $cart, $data['variant_id'], $data['quantity'] ?? 1);
        } catch (CartRefused $refused) {
            return $this->refused($request, $refused, $cart);
        }

        return $this->answer($request, $cart);
    }

    /** A line's quantity as the page's controls set it; a removed line put back by «undo» comes the same way. */
    public function put(Request $request, string $code, int $variant): JsonResponse
    {
        $cart = $this->carts()->find($request, $code);
        if ($cart === null) {
            return $this->missing($request);
        }
        $data = $this->line($request, true);
        try {
            $this->carts()->put($cart, $variant, $data['quantity'], $data['added_at'] ?? null);
        } catch (CartRefused $refused) {
            return $this->refused($request, $refused, $cart);
        }

        return $this->answer($request, $cart);
    }

    public function remove(Request $request, string $code, int $variant): JsonResponse
    {
        $cart = $this->carts()->find($request, $code);
        if ($cart === null) {
            return $this->missing($request);
        }
        $this->carts()->remove($cart, $variant);

        return $this->answer($request, $cart);
    }

    /** «Use this one»: the cart of the address becomes the one the shop's buttons fill; the former stays in the list. */
    public function use(Request $request, string $code): RedirectResponse
    {
        $cart = $this->carts()->find($request, $code);
        if ($cart !== null) {
            $this->carts()->choose($request, $cart);
        }

        return redirect($cart === null ? '/cart' : '/cart/'.$cart->code);
    }

    /** «Add everything to mine»: the lines go into the browser's current cart, and the page goes there. */
    public function take(Request $request, string $code): RedirectResponse
    {
        $from = $this->carts()->find($request, $code);
        if ($from === null) {
            return redirect('/cart');
        }
        [$target, $missed] = $this->carts()->take($request, $from);

        return redirect('/cart/'.($target ?? $from)->code)->with('cart_missed', $missed);
    }

    /** «New cart»: the shop's buttons start an empty one; the former stays in the list by its address. */
    public function fresh(Request $request): RedirectResponse
    {
        $this->carts()->fresh($request);

        return redirect('/cart');
    }

    private function page(Request $request, StorefrontHead $head, ?Cart $cart, ?string $relation = null, bool $missing = false): InertiaResponse
    {
        $sheet = $cart === null ? null : $this->carts()->sheet($cart);

        // `shown`, not `cart`: the header's `cart` is shared with every page and is always the browser's current one.
        return Inertia::render('Cart/Show', [
            'shown' => $sheet,
            'relation' => $relation,
            'missing' => $missing,
            'others' => $this->carts()->others($request, $cart),
            // Lines «add everything to mine» could not take: the cart it filled was full.
            'missed' => (int) $request->session()->get('cart_missed', 0),
        ])->withViewData('head', $missing ? $head->cartMissing($request) : $head->cart($request, $sheet));
    }

    /** @return array{variant_id: int, quantity?: int, added_at?: string} */
    private function line(Request $request, bool $quantity): array
    {
        $data = $request->validate([
            'variant_id' => [$quantity ? 'nullable' : 'required', 'integer', 'min:1'],
            'quantity' => [$quantity ? 'required' : 'nullable', 'integer', 'min:1', 'max:'.CartItem::MOST],
            'added_at' => ['nullable', 'string', 'max:64'],
        ]);

        return array_filter([
            'variant_id' => isset($data['variant_id']) ? (int) $data['variant_id'] : 0,
            'quantity' => isset($data['quantity']) ? (int) $data['quantity'] : null,
            'added_at' => $data['added_at'] ?? null,
        ], fn (mixed $value): bool => $value !== null);
    }

    /** The whole cart that was asked about or changed, and the browser's current one for the header. */
    private function answer(Request $request, ?Cart $cart, int $status = 200, array $extra = []): JsonResponse
    {
        return response()->json([
            ...$extra,
            'cart' => $cart === null ? null : $this->carts()->sheet($cart),
            'current' => $this->carts()->summary($request),
        ], $status);
    }

    /** A refusal says why in a word the storefront says in the visitor's language, and how the cart stands. */
    private function refused(Request $request, CartRefused $refused, ?Cart $cart): JsonResponse
    {
        return $this->answer($request, $cart, 422, ['reason' => $refused->reason, 'left' => $refused->left, 'limit' => CartItem::LINES]);
    }

    private function missing(Request $request): JsonResponse
    {
        return $this->answer($request, null, 404, ['reason' => 'missing']);
    }
}
