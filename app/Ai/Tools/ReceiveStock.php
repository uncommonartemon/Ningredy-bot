<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\FindsStockItems;
use App\Ai\Tools\Concerns\RecordsOperations;
use App\Ai\Tools\Concerns\TellsOffers;
use App\Models\CustomerGroup;
use App\Models\CustomerGroupPrice;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockUnit;
use App\Models\TelegramUpdate;
use App\Services\Catalog\Offers;
use App\Services\Catalog\SiteChange;
use App\Services\Catalog\StockUnits;
use App\Services\Products\ProductCondition;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * Items that came, told in the chat: «пришло 10 штук по 900 от Петра, накладная 114» (decision of 2026-12-12, «Новая
 * закупка»). The chat used to raise the quantity and then find the new rows and describe them - two or three calls,
 * each of which could go wrong. One call now: the items appear with their numbers, what they were bought for, when,
 * from whom and by which paper, their serial numbers, and - when they are to be sold otherwise than their configuration
 * offers - in an offer of their own (`Offers::sellAs()`), all in one step. A product taken off sale stays off sale: the
 * answer says so, and waking it is the person's word. One without a price is on sale and still not on the site
 * (decision of 2026-12-19): the answer says that too, as every tool says it (`Product::siteState()`). A sold-out one comes
 * back to the site with its first unit (decision of 2026-12-23), and the answer says so (`back_on_site`).
 *
 * The same message handled twice receives nothing twice: the operation is written once per Telegram update and what
 * was asked (`RecordsOperations`), as for a sale and a write-off.
 */
class ReceiveStock implements Tool
{
    use FindsStockItems;
    use RecordsOperations;
    use TellsOffers;

    public function __construct(private readonly TelegramUpdate $update) {}

    public function description(): Stringable|string
    {
        return 'Record items that came in - a purchase, as the admin\'s «Новая закупка»: «пришло 10 штук по 900 от Петра, накладная 114», «пришли три '
            .'б/у по 500, продавать за 900». `ref` names the configuration they came to (variant:45, an SKU, MPN or GTIN, the number of a unit like '
            .'them) or a product (product:12); `quantity` how many came; `purchase_price` what ONE was bought for - with an arrival «по 900» is that; '
            .'`purchased_at`, `supplier`, `purchase_document` and `serial_numbers` as said. `condition` and `price` only when the person said what '
            .'these items are to be sold as («продавать за 900», «это б/у»): when that is not what the configuration offers, they go into an offer '
            .'of their own in the same step, as with OfferUnits; `group_prices_dropped` names the groups whose price of the old offer went with '
            .'it - say so. The items appear in stock with their numbers and the site\'s quantity follows. The '
            .'answer names the units made, what is in stock now, the offers buyers see (`offers`: only configurations with a price; `offer` is the '
            .'one the items went to, price null when it has none) and the product\'s on_sale, shown_on_site and not_shown_reason: a product taken '
            .'off sale stays off sale - say so and offer to put it back on sale; one without a price is not on the site until it has one - say so; '
            .'still_off_sale=true: these items came to a product off sale, so the site still does not show it - say so and offer to put it back on sale; '
            .'back_on_site=true: it was sold out and these items brought it back to the site - say so. '
            .'`without_purchase_price` counts items nobody said the price of: ask what they were bought for. '
            .'When the ref is not found or names several configurations, nothing is written and `problems` lists the candidates with their '
            .'condition and price: ask the person. Never raise a quantity for items that came: this is the purchase. Needs no confirmation.';
    }

    public function handle(Request $request): Stringable|string
    {
        $ref = trim($request->string('ref')->toString());
        $quantity = $request->integer('quantity');
        $condition = $request->string('condition')->toString() ?: null;
        $price = is_numeric($request['price'] ?? null) ? $request['price'] : null;
        $serials = array_values(array_filter(array_map(fn (mixed $serial): string => is_scalar($serial) ? trim((string) $serial) : '',
            (array) $request->array('serial_numbers')), fn (string $serial): bool => $serial !== ''));
        $asked = ['ref' => $ref, 'quantity' => $quantity, 'purchase_price' => $request['purchase_price'] ?? null,
            'purchased_at' => $request->string('purchased_at')->toString() ?: null, 'supplier' => $request->string('supplier')->toString() ?: null,
            'purchase_document' => $request->string('purchase_document')->toString() ?: null, 'serial_numbers' => $serials,
            'condition' => $condition, 'price' => $price];

        [$variant, $problems] = $this->configuration($ref, $condition, $price);
        [$day, $wrongDay] = $this->day($asked['purchased_at']);
        $problems = [...$problems, ...$wrongDay];
        if ($quantity < 1) {
            $problems[] = ['reason' => 'no_quantity', 'hint' => 'Say how many items came.'];
        }
        if (count($serials) > max(1, $quantity)) {
            $problems[] = ['reason' => 'too_many_serial_numbers', 'serial_numbers' => count($serials), 'quantity' => $quantity,
                'hint' => 'More serial numbers than items came. Ask how many came, or which serial numbers are right.'];
        }
        if (count(array_unique(array_map('mb_strtolower', $serials))) < count($serials)) {
            $problems[] = ['reason' => 'serial_number_twice', 'hint' => 'A serial number is named twice: one item has one. Ask which is right.'];
        }
        if ($variant === null || $problems !== []) {
            return $this->json(['ok' => false, 'received' => 0, 'problems' => $problems]);
        }

        try {
            // The operation is the message and what it asked, not the configuration found: the offer a first call made for the
            // items is what the same words find the second time, and a key of that configuration would receive them again.
            $result = $this->recordOperation($this->update, class_basename(self::class), 'receive_stock', $asked,
                function () use ($variant, $quantity, $asked, $day, $serials, $condition, $price): array {
                    $site = SiteChange::ofProducts([$variant->product_id]);
                    $units = app(StockUnits::class)->receive($variant, $quantity, [...$asked, 'purchased_at' => $day], $serials);
                    // Sold otherwise than their configuration offers: an offer of their own, as the window «Цена и состояние» makes
                    // it - with no group's price typed, so no group's price of the old offer stays over the new one.
                    $offers = app(Offers::class);
                    $asks = ($condition !== null || $price !== null) && $offers->asksForChange($variant->fresh(), $condition, $price);
                    // A configuration that changes itself drops the groups' prices of its old offer (decision of 2026-12-14): the
                    // groups are named, so the person hears it, as OfferUnits names them.
                    $groupsPriced = $asks ? $variant->groupPrices()->with('group:id,name')->orderBy('customer_group_id')->get()
                        ->map(fn (CustomerGroupPrice $own): ?string => $own->group?->name)->filter()->values()->all() : [];
                    $change = $asks ? $offers->sellAs($variant, ['unit_ids' => $units->modelKeys()], $condition, $price,
                        CustomerGroup::query()->pluck('id')->mapWithKeys(fn (mixed $id): array => [(int) $id => null])->all()) : null;
                    $offer = $change?->variant ?? $variant->fresh();
                    $product = $offer->product()->firstOrFail();
                    $state = $product->siteState();
                    $first = $units->first();

                    return [
                        'received' => $units->count(),
                        'units' => $units->map(fn (StockUnit $unit): array => ['unit' => $unit->code, 'serial_number' => $unit->serial_number])->all(),
                        'purchase_price' => $first->purchase_price === null ? null : (float) $first->purchase_price, 'currency' => $first->currency,
                        'purchased_at' => $first->purchased_at?->toDateString(), 'supplier' => $first->supplier, 'purchase_document' => $first->purchase_document,
                        // A purchase price nobody said is asked for, not guessed: the books count such an item apart.
                        'without_purchase_price' => $units->whereNull('purchase_price')->count(),
                        'outcome' => match (true) {
                            $change === null => 'received',
                            $change->itself => 'configuration_changed',
                            $change->created => 'own_offer',
                            default => 'joined_offer',
                        },
                        'offer' => self::offer($offer),
                        ...($change?->itself && $groupsPriced !== [] ? ['group_prices_dropped' => $groupsPriced] : []),
                        // On sale is the shop's switch; whether the site shows the product - a product without a price it does
                        // not (decision of 2026-12-19) - and why not, read after the items came.
                        'product' => ['product_id' => $product->id, 'title' => $product->title, 'in_stock' => (int) $product->variants()->sum('quantity'),
                            ...$state, ...$site->facts($product->id)],
                        'offers' => self::offersOf($product),
                        ...self::notOnSale($state['not_shown_reason']),
                    ];
                }, ProductVariant::class);
        } catch (ValidationException $exception) {
            return $this->json(['ok' => false, 'received' => 0,
                'problems' => [['reason' => 'refused', 'hint' => implode(' ', $exception->validator->errors()->all())]]]);
        }

        return $this->json($result);
    }

    /**
     * The configuration the items came to. A unit names its own. A product, or a code its configurations share, names
     * the one that already offers what the items are to be sold as when exactly one does; otherwise the person is asked.
     * A configuration switched off offers nothing - `Offers::sameOffer()` joins none either - so it is never taken for
     * one: items given to it would be hidden from buyers without a word.
     *
     * @return array{0: ?ProductVariant, 1: list<array<string, mixed>>}
     */
    private function configuration(string $ref, ?string $condition, mixed $price): array
    {
        $found = $this->find($ref, arriving: true);
        $variants = collect($found)->map(fn (array $one): ?ProductVariant => $one[0] === 'unit' ? $one[1]->variant : $one[1])
            ->filter()->unique(fn (ProductVariant $variant): int => (int) $variant->id)->values();
        // Of two products one ref names («#12» is a product's id and a unit's number) neither is chosen by its offers.
        if ($variants->count() > 1 && $variants->unique('product_id')->count() === 1 && ($condition !== null || $price !== null)) {
            $offering = $variants->filter(fn (ProductVariant $variant): bool => $variant->is_active
                && ! app(Offers::class)->asksForChange($variant, $condition, $price))->values();
            $variants = $offering->count() === 1 ? $offering : $variants;
        }
        if ($variants->count() === 1) {
            return [$variants->first(), []];
        }

        return [null, [['ref' => $ref, 'reason' => match (true) {
            $found === [] => 'not_found',
            $variants->isEmpty() => 'no_configuration',
            default => 'ambiguous',
        }, 'hint' => match (true) {
            $found === [] => 'Nothing has this number or code. Find the product by its name with the catalog search and pass product:<id>.',
            $variants->isEmpty() => 'The product of this unit was deleted from the catalog. Find the product the items came to and pass product:<id>.',
            default => 'Several configurations match. Ask which one the items came to, naming each by its condition, price and how many are in stock, and pass its exact ref.',
        }, 'candidates' => array_map(self::candidate(...), $found)]]];
    }

    /**
     * A product not on sale stays so: putting it on sale is the person's word (`SetProductActive`, which publishes a card
     * too). The hint names the real cause - taken off sale, or a card not published - not one for both.
     *
     * @return array<string, string>
     */
    private static function notOnSale(?string $reason): array
    {
        return match ($reason) {
            Product::OFF_SALE => ['hint' => 'The product is taken off sale: the items are in stock, buyers do not see them. Say so and offer to put it back on sale.'],
            Product::NOT_PUBLISHED => ['hint' => 'The product\'s card is not published: the items are in stock, buyers do not see them. Say so and offer to publish it (SetProductActive active=true).'],
            // The items came and there is still nothing to sell: another purchase would not help.
            Product::SOLD_OUT => ['hint' => 'The items are in stock, but not for sale: their configuration is switched off, has no price or its stock status was set to out_of_stock by hand. Say so and offer to correct that; more items would not bring the product to the site.'],
            default => [],
        };
    }

    /**
     * The day of the purchase: the one said, today when none was. A day that is no date or still ahead is asked about.
     *
     * @return array{0: ?string, 1: list<array<string, mixed>>}
     */
    private function day(?string $said): array
    {
        if ($said === null) {
            return [now()->toDateString(), []];
        }
        try {
            $day = Carbon::parse($said);
        } catch (InvalidFormatException) {
            $day = null;
        }

        return $day === null || $day->startOfDay()->isFuture()
            ? [null, [['reason' => 'wrong_day', 'purchased_at' => $said, 'hint' => 'This is no day of a purchase that happened. Ask when the items were bought.']]]
            : [$day->toDateString(), []];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'ref' => $schema->string()->max(255)->required()->description('What the items came to, as the person named it: variant:45, an SKU, MPN or GTIN, the number of a unit like them (U-000123), or the product: product:12. Find a product named only by words with the catalog search first.'),
            'quantity' => $schema->integer()->min(1)->max(1000)->required()->description('How many items came.'),
            'purchase_price' => $schema->number()->min(0)->description('What ONE item was bought for, in the product\'s currency: «пришло 10 по 900» - 900. A sum named for all of them is divided. Omit when not said, or when it may as well be what the item is sold for («ещё один за 4500»): ask, never guess.'),
            'purchased_at' => $schema->string()->max(40)->description('The day they were bought, as a date, when it was not today.'),
            'supplier' => $schema->string()->max(255)->description('Who they were bought from, as a name in the list of suppliers, not as declined in the phrase («от Петра» - Пётр).'),
            'purchase_document' => $schema->string()->max(120)->description('The number of the invoice, receipt or buy-out contract, when said («накладная 114» - 114).'),
            'serial_numbers' => $schema->array()->max(1000)->items($schema->string()->max(255))->description('The serial numbers of the items that came, one per item, when said.'),
            'condition' => $schema->string()->enum(ProductCondition::VALUES)->description('Only when the person said these items are sold in another condition than the configuration\'s («это б/у»).'),
            'price' => $schema->number()->min(0)->description('Only when the person said what buyers are to pay for ONE of these items («продавать за 900»).'),
        ];
    }
}
