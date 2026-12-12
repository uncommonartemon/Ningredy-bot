<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\FindsStockItems;
use App\Ai\Tools\Concerns\RecordsOperations;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockUnit;
use App\Models\TelegramUpdate;
use App\Services\Catalog\Sales;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * A sale told in the chat (decision of 2026-12-06): «продан 35312 за 20 крон Ивану». What was
 * named is found by a unit's number, a serial number, a code of a configuration or a product's
 * id; when it names nothing or more than one thing, nothing is written and the tool says what
 * it found, so the person is asked instead of a guess being sold.
 */
class RecordSale implements Tool
{
    use FindsStockItems;
    use RecordsOperations;

    public function __construct(private readonly TelegramUpdate $update) {}

    public function description(): Stringable|string
    {
        return 'Record a sale in the shop\'s books: one deal of one or several items, with the price of each, the buyer, how it was paid '
            .'and the number of the receipt or invoice. Each item is named by `ref`: a unit number (U-000123), a serial number, an SKU, MPN '
            .'or GTIN, or a product id; the forms unit:U-000123, variant:45 and product:12 name exactly that. The items leave the stock, the '
            .'quantity on the site goes down by itself. Returns the sale number (S-000012), the units sold, what the deal earned and what is left '
            .'in stock; `without_purchase_price` counts the units sold that nobody wrote a purchase price for - the profit is not known until it is written. When a '
            .'ref is not found, is ambiguous or has nothing in stock, nothing is recorded and `problems` lists what was found: ask the person. '
            .'A sale is undone by putting its units back in stock; it needs no confirmation.';
    }

    public function handle(Request $request): Stringable|string
    {
        $items = array_values(array_filter((array) $request->array('items'), 'is_array'));
        $details = ['sold_at' => $request->string('sold_at')->toString() ?: null, 'buyer_name' => $request->string('buyer_name')->toString(),
            'buyer_contact' => $request->string('buyer_contact')->toString(), 'payment_method' => $request->string('payment_method')->toString(),
            'document' => $request->string('document')->toString(), 'note' => $request->string('note')->toString(),
            'customer_id' => $request->integer('customer_id') ?: null];

        [$lines, $problems] = $this->lines($items);
        if ($problems !== [] || $lines === []) {
            return $this->json(['ok' => false, 'recorded' => false,
                'problems' => $problems ?: [['reason' => 'no_items', 'hint' => 'Name at least one item sold.']]]);
        }

        try {
            $result = $this->recordOperation($this->update, class_basename(self::class), 'record_sale',
                ['items' => $items, 'details' => $details],
                function () use ($lines, $details): array {
                    $sale = app(Sales::class)->record($lines, $details);
                    $units = $sale->units()->with('variant.product')->get();

                    return [
                        'sale_id' => $sale->id, 'sale' => $sale->code, 'sold_at' => $sale->sold_at->toDateTimeString(),
                        'buyer_name' => $sale->buyer_name, 'payment_method' => $sale->payment_method, 'document' => $sale->document,
                        'total' => (float) $units->sum('sold_price'), 'currency' => $sale->currency,
                        // What the deal earned is known only when every unit says what it was bought for.
                        'profit' => $units->contains('purchase_price', null) ? null
                            : (float) $units->sum(fn (StockUnit $unit): float => (float) $unit->sold_price - (float) $unit->purchase_price),
                        'without_purchase_price' => $units->whereNull('purchase_price')->count(),
                        'units' => $units->map(fn (StockUnit $unit): array => ['unit' => $unit->code, 'product' => $unit->product_title,
                            'serial_number' => $unit->serial_number, 'sold_price' => (float) $unit->sold_price,
                            'purchase_price' => $unit->purchase_price === null ? null : (float) $unit->purchase_price])->all(),
                        'left' => $units->pluck('variant.product')->filter()->unique('id')->values()
                            ->map(fn (Product $product): array => ['product_id' => $product->id, 'title' => $product->title,
                                'in_stock' => (int) $product->variants()->sum('quantity'), 'on_sale' => $product->isOnSale()])->all(),
                    ];
                }, Sale::class);
        } catch (ValidationException $exception) {
            return $this->json(['ok' => false, 'recorded' => false,
                'problems' => [['reason' => 'refused', 'hint' => implode(' ', $exception->validator->errors()->all())]]]);
        }

        return $this->json($result);
    }

    /**
     * The sale's lines for the items named, and what could not be told.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function lines(array $items): array
    {
        $lines = [];
        $problems = [];
        foreach ($items as $item) {
            $ref = trim((string) ($item['ref'] ?? ''));
            $found = $this->find($ref);
            $quantity = max(1, (int) ($item['quantity'] ?? 1));
            $price = is_numeric($item['price'] ?? null) ? (float) $item['price'] : null;
            $purchase = is_numeric($item['purchase_price'] ?? null) && (float) $item['purchase_price'] >= 0 ? (float) $item['purchase_price'] : null;
            if (count($found) !== 1) {
                $problems[] = ['ref' => $ref, 'reason' => $found === [] ? 'not_found' : 'ambiguous',
                    'hint' => $found === [] ? 'Nothing has this number or code. Find the product by its name with the catalog search and pass product:<id>.'
                        : 'Several things match. Ask which one was sold and pass its exact ref.',
                    'candidates' => array_map(self::candidate(...), $found)];

                continue;
            }
            [$kind, $model] = $found[0];
            $variant = $kind === 'unit' ? $model->variant : $model;
            $currency = strtoupper(trim((string) ($item['currency'] ?? '')));
            if ($kind === 'unit' && $model->status !== StockUnit::IN_STOCK) {
                $problems[] = ['ref' => $ref, 'reason' => 'not_in_stock', 'hint' => 'This unit is not in stock: it was sold or written off already.',
                    'candidates' => [self::candidate($found[0])]];
            } elseif ($variant === null || ($kind === 'variant' && (int) $variant->quantity < $quantity)) {
                $problems[] = ['ref' => $ref, 'reason' => 'not_in_stock',
                    'hint' => 'There are fewer items in stock than were sold. Say so; when more really came in, the quantity is raised first.',
                    'candidates' => [self::candidate($found[0])]];
            } elseif ($currency !== '' && $currency !== strtoupper((string) $variant->currency)) {
                $problems[] = ['ref' => $ref, 'reason' => 'other_currency',
                    'hint' => "The product is priced in {$variant->currency}. Ask for the price in that currency.", 'candidates' => [self::candidate($found[0])]];
            } else {
                $lines[] = $kind === 'unit' ? ['unit_ids' => [$model->id], 'price' => $price, 'purchase_price' => $purchase]
                    : ['variant_id' => $variant->id, 'quantity' => $quantity, 'price' => $price, 'purchase_price' => $purchase];
            }
        }

        return [$lines, $problems];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'items' => $schema->array()->min(1)->max(50)->items($schema->object([
                'ref' => $schema->string()->max(255)->required()->description('What the person named, as written: U-000123, a serial number, an SKU, MPN or GTIN, or a product id. Exact forms: unit:U-000123, variant:45, product:12.'),
                'quantity' => $schema->integer()->min(1)->max(1000)->description('How many items of it were sold; 1 when not said. A unit is always one.'),
                'price' => $schema->number()->min(0)->description('The price of ONE item, in the product\'s currency. A sum named for several items is divided. Omit when no price was named: the product\'s own price is used.'),
                'purchase_price' => $schema->number()->min(0)->description('What ONE item was bought for, when the person said it with the sale («закупка 7000»). Written to the sold items that have no purchase price yet; one already in the books is kept.'),
                'currency' => $schema->string()->max(3)->description('The currency the person named, as an ISO code (CZK, EUR), when they named one.'),
            ]))->required(),
            'buyer_name' => $schema->string()->max(255)->description('Who bought: a name or a company, when said.'),
            'buyer_contact' => $schema->string()->max(255)->description('The buyer\'s phone, e-mail or Telegram, when said.'),
            'customer_id' => $schema->integer()->description('The id of the shop\'s registered customer who bought, when the person named one and it was found in customers.'),
            'payment_method' => $schema->string()->enum(Sale::PAYMENTS)->description('How it was paid, when said: cash, card, transfer (to the account) or other.'),
            'document' => $schema->string()->max(120)->description('The number of the receipt or invoice, when said.'),
            'note' => $schema->string()->max(2000)->description('Anything else the person said about the deal.'),
            'sold_at' => $schema->string()->max(40)->description('When it was sold, as a date or date and time, when it was not just now.'),
        ];
    }
}
