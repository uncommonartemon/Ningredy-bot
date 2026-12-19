<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\FindsStockItems;
use App\Ai\Tools\Concerns\RecordsOperations;
use App\Exceptions\CartRefused;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\StockUnit;
use App\Models\TelegramUpdate;
use App\Services\Catalog\Carts;
use App\Services\Catalog\CustomerPricing;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * A cart with an address of its own, from the chat (decision of 2026-12-17): «собери корзину для Ивана: два SSD и
 * T14», «что в корзине <ссылка>», «убери из неё монитор». The same service and the same checks as the products list and
 * the storefront (`Carts`); an item is named as in a sale (`FindsStockItems`). A request is written whole or not at
 * all: whatever is not found, is ambiguous or cannot be bought comes back in `problems`, and nothing is written.
 */
class ManageCart implements Tool
{
    use FindsStockItems;
    use RecordsOperations;

    private const array ACTIONS = ['create', 'add', 'remove', 'set', 'show', 'set_for'];

    public function __construct(private readonly TelegramUpdate $update) {}

    public function description(): Stringable|string
    {
        return 'A cart with an address of its own (/cart/<code>) that the shop puts together and sends: the customer opens it, can change it and '
            .'send it back. Nothing is reserved and it is not a sale. action=create puts a new cart together from `items`, for a customer of the '
            .'shop (`customer_id`) or for whom `note` says, when the person said for whom; add adds `items` to a cart (the same configuration '
            .'raises its line); remove takes `items` out; set sets each item\'s quantity (0 takes it out); show reads a cart; set_for says anew '
            .'for whom it is (`customer_id` and `note` replace both). `cart` is the cart\'s address as it was sent, or its code, for every '
            .'action but create. Items are named by `ref` as in RecordSale: a unit number, a serial number, an SKU, MPN or GTIN, or a product '
            .'id; variant:45 and product:12 name exactly that. Only a configuration that can be bought goes in - its product on sale, the '
            .'configuration active and not sold out - no more than is in stock, 1-99 per line, at most '.CartItem::LINES.' lines. When anything '
            .'is not found, is ambiguous or cannot be bought, nothing is written and `problems` says what: ask the person. The answer has the '
            .'cart\'s address (`url`, give it exactly), its lines as they stand now, `missing` (lines that cannot be bought now or have fewer '
            .'left than asked), the pieces and the totals by currency; a customer\'s cart is counted at the prices that customer sees.';
    }

    public function handle(Request $request): Stringable|string
    {
        $action = $request->string('action')->toString();
        if (! in_array($action, self::ACTIONS, true)) {
            return $this->refused([['reason' => 'unknown_action', 'hint' => 'action is one of: '.implode(', ', self::ACTIONS).'.']]);
        }
        $cart = null;
        if ($action !== 'create') {
            $cart = Carts::byAddress($request->string('cart')->toString());
            if ($cart === null) {
                return $this->refused([['reason' => 'cart_not_found', 'cart' => $request->string('cart')->toString(),
                    'hint' => 'No cart has this address or code. Ask for the address as it was sent.']]);
            }
        }
        if ($action === 'show') {
            return $this->json(['ok' => true, ...$this->answer($cart)]);
        }

        $customerId = $request->integer('customer_id') ?: null;
        $note = trim($request->string('note')->toString()) ?: null;
        if ($customerId !== null && ! Customer::query()->whereKey($customerId)->exists()) {
            return $this->refused([['reason' => 'customer_not_found', 'customer_id' => $customerId,
                'hint' => 'No customer has this id. Find the customer in the customers table, or say for whom in note.']]);
        }

        $items = array_values(array_filter((array) $request->array('items'), 'is_array'));
        [$lines, $problems] = $action === 'set_for' ? [[], []] : $this->lines($items, $action);
        if ($problems !== []) {
            return $this->refused($problems);
        }
        if ($action !== 'set_for' && $lines === []) {
            return $this->refused([['reason' => 'no_items', 'hint' => 'Name at least one item.']]);
        }

        $carts = app(Carts::class);
        try {
            $result = $this->recordOperation($this->update, class_basename(self::class), $action.'_cart',
                ['cart' => $cart?->code, 'lines' => $lines, 'customer_id' => $customerId, 'note' => $note],
                function () use ($carts, $action, $cart, $lines, $customerId, $note): array {
                    if ($action === 'create') {
                        $cart = $carts->compose($lines, $customerId, $note);
                    } elseif ($action === 'set_for') {
                        $carts->assign($cart, $customerId, $note);
                    } else {
                        $carts->change($cart, $lines, set: $action !== 'add');
                    }

                    return $this->answer($cart->refresh());
                }, Cart::class, $cart?->id);
        } catch (CartRefused $refusal) {
            return $this->refused($this->problems($refusal, $items));
        }

        return $this->json($result);
    }

    /**
     * The cart's lines for the items named, and what could not be told: a unit stands for its configuration.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{0: array<int, array{variant_id: int, quantity: int}>, 1: list<array<string, mixed>>}
     */
    private function lines(array $items, string $action): array
    {
        $lines = [];
        $problems = [];
        foreach ($items as $index => $item) {
            $ref = trim((string) ($item['ref'] ?? ''));
            $found = $this->find($ref);
            if (count($found) !== 1) {
                $problems[] = ['ref' => $ref, 'reason' => $found === [] ? 'not_found' : 'ambiguous',
                    'hint' => $found === [] ? 'Nothing has this number or code. Find the product by its name with the catalog search and pass product:<id>.'
                        : 'Several configurations match. Ask which one and pass its exact ref (variant:<id>).',
                    'candidates' => array_map(self::candidate(...), $found)];

                continue;
            }
            [$kind, $model] = $found[0];
            $variantId = $kind === 'unit' ? ($model instanceof StockUnit ? $model->product_variant_id : null) : $model->id;
            if ($variantId === null) {
                $problems[] = ['ref' => $ref, 'reason' => 'not_found', 'hint' => 'This unit\'s product is no longer in the catalog.',
                    'candidates' => [self::candidate($found[0])]];

                continue;
            }
            // Taking away is setting to none; adding is at least one piece.
            $quantity = match ($action) {
                'remove' => 0,
                'set' => max(0, (int) ($item['quantity'] ?? 1)),
                default => max(1, (int) ($item['quantity'] ?? 1)),
            };
            $lines[$index] = ['variant_id' => (int) $variantId, 'quantity' => $quantity];
        }

        return [$lines, $problems];
    }

    /**
     * A refusal of the cart's service, said item by item as the person named them.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function problems(CartRefused $refusal, array $items): array
    {
        $reasons = ['gone' => 'cannot_be_bought', 'stock' => 'not_enough', 'quantity' => 'too_many', 'full' => 'cart_full',
            'twice' => 'already_in_cart', 'absent' => 'not_in_cart', 'for_whom' => 'for_whom_missing', 'nothing' => 'no_items'];
        $hints = ['for_whom' => 'set_for needs a customer of the shop (customer_id) or a few words (note): ask for whom the cart is.'];
        $one = fn (CartRefused $line, ?string $ref): array => array_filter(['ref' => $ref, 'reason' => $reasons[$line->reason] ?? $line->reason,
            'message' => $line->getMessage(), 'left' => $line->left, 'hint' => $hints[$line->reason] ?? null], fn (mixed $value): bool => $value !== null);

        return $refusal->lines === [] ? [$one($refusal, null)]
            : array_values(array_map(fn (CartRefused $line, int|string $index): array => $one($line, trim((string) ($items[$index]['ref'] ?? ''))),
                $refusal->lines, array_keys($refusal->lines)));
    }

    /**
     * What the chat says about a cart: its address, for whom, at which prices, its lines as they stand now, what is
     * missing and the totals - counted as the cart's page counts them for its customer.
     *
     * @return array<string, mixed>
     */
    private function answer(Cart $cart): array
    {
        $carts = app(Carts::class);
        $cart->loadMissing('customer.group');
        $overview = $carts->overview([$cart])[$cart->id];
        $group = CustomerPricing::groupOf($cart->customer);
        $lines = array_map(fn (array $line): array => ['ref' => 'variant:'.$line['variant_id'], 'product_id' => $line['product_id'],
            'product' => $line['title'], 'configuration' => $line['configuration'], 'condition' => $line['condition'], 'color' => $line['color'],
            'quantity' => $line['asked'], 'counted' => $line['counted'], 'state' => $line['state'], 'left' => $line['left'],
            'price' => $line['price'], 'currency' => $line['currency'], 'sum' => $line['sum']], $overview['lines']);

        return [
            'cart' => $cart->code,
            'url' => $carts->address($cart),
            'for' => ['customer_id' => $cart->customer_id, 'customer' => $cart->customer?->name, 'note' => $cart->note],
            'prices' => $group === null ? 'ordinary' : 'group',
            'group' => $group?->name,
            'lines' => $lines,
            // What the customer will not get as asked: a line that cannot be bought now, or one with fewer left.
            'missing' => array_values(array_filter($lines, fn (array $line): bool => $line['state'] !== 'ok')),
            'pieces' => $overview['pieces'],
            'unpriced' => $overview['unpriced'],
            'totals' => $overview['totals'],
            'made_at' => $cart->created_at?->toDateTimeString(),
            'opened_at' => $cart->openedAt()?->toDateTimeString(),
        ];
    }

    /** @param  list<array<string, mixed>>  $problems */
    private function refused(array $problems): string
    {
        return $this->json(['ok' => false, 'written' => false, 'problems' => $problems]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(self::ACTIONS)->required(),
            'cart' => $schema->string()->max(500)->description('The cart\'s address as it was sent (https://…/cart/<code>) or its code. Every action but create.'),
            'items' => $schema->array()->max(CartItem::LINES)->items($schema->object([
                'ref' => $schema->string()->max(255)->required()->description('What the person named, as written: U-000123, a serial number, an SKU, MPN or GTIN, or a product id. Exact forms: unit:U-000123, variant:45, product:12.'),
                'quantity' => $schema->integer()->min(0)->max(CartItem::MOST)->description('For create and add: how many pieces, 1 when not said. For set: the line\'s new quantity, 0 takes it out. Not used by remove.'),
            ]))->description('For create, add, remove and set.'),
            'customer_id' => $schema->integer()->description('For create and set_for: the id of the shop\'s customer the cart is for, when the person named one and it was found in customers.'),
            'note' => $schema->string()->max(255)->description('For create and set_for: for whom the cart is, in the shop\'s own words («Иван, ноутбук в офис»). Never shown on the site.'),
        ];
    }
}
