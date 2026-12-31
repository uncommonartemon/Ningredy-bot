<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\FindsStockItems;
use App\Ai\Tools\Concerns\RecordsOperations;
use App\Models\Product;
use App\Models\StockUnit;
use App\Models\TelegramUpdate;
use App\Services\Catalog\SiteChange;
use App\Services\Catalog\StockUnits;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * A write-off told in the chat (decision of 2026-12-12): «спиши U-000123, разбит экран», «двух SSD не нашли при
 * пересчёте». What was named is found the way a sale finds it; when it names nothing or more than one thing,
 * nothing is written and the tool says what it found, so the person is asked instead of a guess being written off.
 */
class WriteOffStock implements Tool
{
    use FindsStockItems;
    use RecordsOperations;

    public function __construct(private readonly TelegramUpdate $update) {}

    public function description(): Stringable|string
    {
        return 'Write items off the stock: they left without a sale - lost, broken, used for parts, not found when the shelf was counted, '
            .'returned to the supplier. Not a sale: no money and no buyer; the books count what was paid for the items as written off. Each item '
            .'is named by `ref`, as for a sale: a unit number (U-000123), a serial number, an SKU, MPN or GTIN, or a product id; the forms '
            .'unit:U-000123, variant:45 and product:12 name exactly that. Returns the units written off and what is left in stock, with '
            .'whether the site shows the product (left_site=true: it left the site with this write-off - say so). When a ref is '
            .'not found, is ambiguous or has fewer items in stock than named, nothing is written and `problems` lists what was found: ask the '
            .'person. Every write-off has a reason: with none said nothing is written and the problem is no_reason - ask why, never make one up. '
            .'A write-off is undone by putting its units back in stock; it needs no confirmation.';
    }

    public function handle(Request $request): Stringable|string
    {
        $items = array_values(array_filter((array) $request->array('items'), 'is_array'));
        $details = ['reason' => $request->string('reason')->toString() ?: null, 'at' => $request->string('written_off_at')->toString() ?: null];

        [$lines, $problems] = $this->lines($items);
        if ($problems !== [] || $lines === []) {
            return $this->json(['ok' => false, 'written_off' => false,
                'problems' => $problems ?: [['reason' => 'no_items', 'hint' => 'Name at least one item to write off.']]]);
        }

        try {
            $result = $this->recordOperation($this->update, class_basename(self::class), 'write_off',
                ['items' => $items, 'details' => $details],
                // Every line or none: a write-off told in one message is one step.
                fn (): array => DB::transaction(function () use ($lines, $details): array {
                    $site = SiteChange::ofLines($lines);
                    $units = collect($lines)->flatMap(fn (array $line) => app(StockUnits::class)->writeOffSome($line, $details))
                        ->map(fn (StockUnit $unit): StockUnit => $unit->load('variant.product'));

                    return [
                        'written_off' => $units->count(), 'reason' => $units->first()?->write_off_reason,
                        'written_off_at' => $units->first()?->written_off_at?->toDateTimeString(),
                        // What was paid for the items that left: the loss the books will show. Null when no unit says what it cost.
                        'purchase_total' => $units->contains(fn (StockUnit $unit): bool => $unit->purchase_price !== null)
                            ? (float) $units->sum(fn (StockUnit $unit): float => (float) $unit->purchase_price) : null,
                        'without_purchase_price' => $units->whereNull('purchase_price')->count(),
                        'units' => $units->map(fn (StockUnit $unit): array => ['unit' => $unit->code, 'product' => $unit->product_title,
                            'serial_number' => $unit->serial_number,
                            'purchase_price' => $unit->purchase_price === null ? null : (float) $unit->purchase_price])->values()->all(),
                        'left' => $units->pluck('variant.product')->filter()->unique('id')->values()
                            ->map(fn (Product $product): array => ['product_id' => $product->id, 'title' => $product->title,
                                'in_stock' => (int) $product->variants()->sum('quantity'), ...$product->siteState(),
                                ...$site->facts($product->id)])->all(),
                    ];
                }), StockUnit::class);
        } catch (ValidationException $exception) {
            $said = implode(' ', $exception->validator->errors()->all());

            return $this->json(['ok' => false, 'written_off' => false, 'problems' => [array_key_exists('reason', $exception->errors())
                ? ['reason' => 'no_reason', 'hint' => $said.' Ask the person why the items left, and write them off with the answer.']
                : ['reason' => 'refused', 'hint' => $said]]]);
        }

        return $this->json($result);
    }

    /**
     * The lines of the write-off for the items named, and what could not be told.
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
            if (count($found) !== 1) {
                $problems[] = ['ref' => $ref, 'reason' => $found === [] ? 'not_found' : 'ambiguous',
                    'hint' => $found === [] ? 'Nothing has this number or code. Find the product by its name with the catalog search and pass product:<id>.'
                        : 'Several things match. Ask which one is written off and pass its exact ref.',
                    'candidates' => array_map(self::candidate(...), $found)];

                continue;
            }
            [$kind, $model] = $found[0];
            if ($kind === 'unit' && $model->status !== StockUnit::IN_STOCK) {
                $problems[] = ['ref' => $ref, 'reason' => 'not_in_stock', 'hint' => 'This unit is not in stock: it was sold or written off already.',
                    'candidates' => [self::candidate($found[0])]];
            } elseif ($kind === 'variant' && (int) $model->quantity < $quantity) {
                $problems[] = ['ref' => $ref, 'reason' => 'not_in_stock',
                    'hint' => 'There are fewer items in stock than named. Say how many there are and ask.', 'candidates' => [self::candidate($found[0])]];
            } else {
                $lines[] = $kind === 'unit' ? ['unit_ids' => [$model->id]] : ['variant_id' => $model->id, 'quantity' => $quantity];
            }
        }

        return [$lines, $problems];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'items' => $schema->array()->min(1)->max(50)->items($schema->object([
                'ref' => $schema->string()->max(255)->required()->description('What the person named, as written: U-000123, a serial number, an SKU, MPN or GTIN, or a product id. Exact forms: unit:U-000123, variant:45, product:12.'),
                'quantity' => $schema->integer()->min(1)->max(1000)->description('How many items of it are written off; 1 when not said. A unit is always one. When it is not said which, the items nobody described go first.'),
            ]))->required(),
            'reason' => $schema->string()->max(255)->description('Why, in the person\'s own words and language: «разбит экран», «не найдена при пересчёте», «ушла на запчасти». Nothing is written off without it: when it was not said, ask; do not invent one.'),
            'written_off_at' => $schema->string()->max(40)->description('When it happened, as a date, when it was not today.'),
        ];
    }
}
