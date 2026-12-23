<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\FindsStockItems;
use App\Ai\Tools\Concerns\RecordsOperations;
use App\Ai\Tools\Concerns\TellsOffers;
use App\Models\CustomerGroup;
use App\Models\CustomerGroupPrice;
use App\Models\ProductVariant;
use App\Models\StockUnit;
use App\Models\TelegramUpdate;
use App\Services\Catalog\OfferChange;
use App\Services\Catalog\Offers;
use App\Services\Catalog\SiteChange;
use App\Services\Products\ProductCondition;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * Items sold otherwise, told in the chat: «эти две с царапиной по 900», «U-000123 уценить до 700». It is the window
 * «Цена и состояние» of the product's page (`Offers::sellAs()`, decision of 2026-12-13): the chat could only change a
 * whole configuration, so a price said of two items changed the price of all of them. The items are named as for a
 * write-off; the refs of one configuration are one step, and a message is written whole or not at all. Prices for
 * groups of customers are given as the window gives them - every group, a price or empty - so a group's price never
 * outlives the price it belonged to (decision of 2026-12-14).
 */
class OfferUnits implements Tool
{
    use FindsStockItems;
    use RecordsOperations;
    use TellsOffers;

    public function __construct(private readonly TelegramUpdate $update) {}

    public function description(): Stringable|string
    {
        return 'Sell some items in another condition or at another price, as the admin\'s «Цена и состояние» does: «две с царапиной по 900», '
            .'«U-000123 уценить до 700», «эти продавай как б/у». Each item is named by `ref` as for a write-off - a unit number (U-000123), a '
            .'serial number, an SKU, MPN or GTIN, or a product id; the forms unit:U-000123, variant:45 and product:12 name exactly that - with how '
            .'many; `condition`, `price` or both say what they are to be sold as, `group_prices` what a customer group pays for them. The items '
            .'of one configuration move in one step: into the product\'s configuration that already offers that condition and price, into a '
            .'new one of their own, or - all of its items named - the configuration itself changes. Per configuration the answer says which, '
            .'the offer as buyers see it (price null: it has none, and the site does not offer it until it has one), what is left in the one '
            .'they came from, whether that one was removed, and the product\'s on_sale, shown_on_site and not_shown_reason (left_site or back_on_site: the move took it off the site or brought it back); '
            .'`group_prices_dropped` names the groups whose price of the old offer went with it - say so. A price for all of a configuration\'s '
            .'items is UpdateVariant, not this. When a ref is not found, names several things or has '
            .'fewer items in stock than named, nothing is written and `problems` lists the candidates with their condition and price: ask the '
            .'person. Undone by the same tool; needs no confirmation.';
    }

    public function handle(Request $request): Stringable|string
    {
        $items = array_values(array_filter((array) $request->array('items'), 'is_array'));
        $condition = $request->string('condition')->toString() ?: null;
        $price = is_numeric($request['price'] ?? null) ? $request['price'] : null;
        $named = array_values(array_filter((array) $request->array('group_prices'), 'is_array'));

        [$lines, $problems] = $this->lines($items);
        [$groupPrices, $unknownGroups] = $this->groupPrices($named);
        $problems = [...$problems, ...$unknownGroups];
        if ($condition === null && $price === null) {
            $problems[] = ['reason' => 'nothing_asked', 'hint' => 'Say what the items are to be sold as: a condition, a price or both.'];
        }
        if ($problems !== [] || $lines === []) {
            return $this->json(['ok' => false, 'changed' => false,
                'problems' => $problems ?: [['reason' => 'no_items', 'hint' => 'Name at least one item.']]]);
        }

        // Which groups have a price of their own for each configuration named, before anything moves.
        $priced = CustomerGroupPrice::query()->with('group:id,name')->whereIn('product_variant_id', array_keys($lines))->get()->groupBy('product_variant_id')
            ->map(fn (Collection $prices): array => $prices->mapWithKeys(fn (CustomerGroupPrice $own): array => [(int) $own->customer_group_id => $own->group?->name])->all())
            ->all();
        try {
            $result = $this->recordOperation($this->update, class_basename(self::class), 'offer_units',
                ['items' => $items, 'condition' => $condition, 'price' => $price, 'group_prices' => $named],
                function () use ($lines, $condition, $price, $groupPrices, $priced): array {
                    $site = SiteChange::ofProducts(array_map(fn (array $line): int => (int) $line['variant']->product_id, $lines));
                    $done = app(Offers::class)->sellEachAs(array_values(array_map(fn (array $line): array => [$line['variant'],
                        ['unit_ids' => $line['unit_ids'], 'quantity' => $line['quantity']]], $lines)), $condition, $price, $groupPrices);

                    return ['changed' => true, 'offers' => [
                        ...array_map(fn (OfferChange $change): array => $this->told($change, $groupPrices, $priced[$change->source->id] ?? [], $site), $done['changes']),
                        // Named, and already sold so: nothing of them changed.
                        ...array_map(fn (ProductVariant $variant): array => ['product_id' => $variant->product_id,
                            'product' => $variant->product?->title, 'outcome' => 'already_so', 'moved' => 0, 'offer' => self::offer($variant)],
                            $done['unchanged']),
                    ]];
                }, ProductVariant::class);
        } catch (ValidationException $exception) {
            return $this->json(['ok' => false, 'changed' => false,
                'problems' => [['reason' => 'refused', 'hint' => implode(' ', $exception->validator->errors()->all())]]]);
        }

        return $this->json($result);
    }

    /**
     * What happened to the items of one configuration, as the person is told: where they went, the offer as buyers see
     * it, what is left in the configuration they came from, whether that one went, and whether the site shows the product
     * now. The configuration itself taking the new price keeps no group's price of its old one (decision of 2026-12-14):
     * the groups that lost theirs are named. A group's price of zero is none (decision of 2026-12-19).
     *
     * @param  array<int, mixed>  $groupPrices
     * @param  array<int, ?string>  $priced  the groups that had a price of their own for the configuration, by id
     * @return array<string, mixed>
     */
    private function told(OfferChange $change, array $groupPrices, array $priced, SiteChange $site): array
    {
        $product = $change->variant->product()->firstOrFail();
        $typed = array_filter($groupPrices, fn (mixed $price): bool => ProductVariant::pricedValue($price));
        $dropped = $change->itself ? array_values(array_diff_key($priced, $typed)) : [];

        return [
            'product_id' => $change->variant->product_id, 'product' => $product->title,
            'outcome' => match (true) {
                $change->itself => 'configuration_changed',
                $change->created => 'own_offer',
                default => 'joined_offer',
            },
            'moved' => $change->moved,
            'offer' => [...self::offer($change->variant), ...($typed === [] ? [] : ['group_prices' => self::groupPricesOf($change->variant)])],
            ...($dropped === [] ? [] : ['group_prices_dropped' => $dropped]),
            // The configuration itself changed: nothing stayed behind.
            'left' => $change->itself ? null : [...self::offer($change->source), 'removed' => $change->removed],
            // On sale is the shop's switch; whether the site shows the product, and why not, is read after the move.
            ...$product->siteState(), ...$site->facts((int) $product->id),
        ];
    }

    /**
     * Which items of which configuration, each configuration once however many refs named it, and what could not be told.
     * The count is checked once all the refs of a configuration are counted.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{0: array<int, array{variant: ProductVariant, unit_ids: list<int>, quantity: int}>, 1: list<array<string, mixed>>}
     */
    private function lines(array $items): array
    {
        $lines = [];
        $problems = [];
        foreach ($items as $item) {
            $ref = trim((string) ($item['ref'] ?? ''));
            $found = $this->find($ref);
            if (count($found) !== 1) {
                $problems[] = ['ref' => $ref, 'reason' => $found === [] ? 'not_found' : 'ambiguous',
                    'hint' => $found === [] ? 'Nothing has this number or code. Find the product by its name with the catalog search and pass product:<id>.'
                        : 'Several things match. Ask which items are meant, naming each offer by its condition, price and how many are in stock, and pass its exact ref.',
                    'candidates' => array_map(self::candidate(...), $found)];

                continue;
            }
            [$kind, $model] = $found[0];
            $variant = $kind === 'unit' ? $model->variant : $model;
            if ($variant === null || ($kind === 'unit' && $model->status !== StockUnit::IN_STOCK)) {
                $problems[] = ['ref' => $ref, 'reason' => 'not_in_stock', 'hint' => 'This unit is not in stock: it was sold or written off already.',
                    'candidates' => [self::candidate($found[0])]];

                continue;
            }
            $line = $lines[$variant->id] ?? ['variant' => $variant, 'unit_ids' => [], 'quantity' => 0];
            if ($kind === 'variant') {
                $line['quantity'] += max(1, (int) ($item['quantity'] ?? 1));
            } elseif (! in_array($model->id, $line['unit_ids'], true)) {
                $line['unit_ids'][] = (int) $model->id;
                $line['quantity']++;
            }
            $lines[$variant->id] = $line;
        }
        foreach ($lines as $line) {
            if ($line['quantity'] > (int) $line['variant']->quantity) {
                $problems[] = ['ref' => 'variant:'.$line['variant']->id, 'reason' => 'not_in_stock', 'named' => $line['quantity'],
                    'hint' => 'There are fewer items of it in stock than named. Say how many there are and ask.',
                    'candidates' => [self::candidate(['variant', $line['variant']])]];
            }
        }

        return [$lines, $problems];
    }

    /**
     * The prices for groups as the window of the product's page gives them: every group of the shop, the ones named with
     * their price and the rest empty - a group named without a price, or not named, pays what everybody pays for these
     * items, and a configuration priced anew as a whole drops the groups' prices of its old price. A name that is no
     * group comes back as a problem with the groups there are.
     *
     * @param  list<array<string, mixed>>  $named
     * @return array{0: ?array<int, mixed>, 1: list<array<string, mixed>>}
     */
    private function groupPrices(array $named): array
    {
        $groups = CustomerGroup::query()->orderBy('id')->get(['id', 'name']);
        $prices = $groups->mapWithKeys(fn (CustomerGroup $group): array => [(int) $group->id => null])->all();
        $problems = [];
        foreach ($named as $entry) {
            $name = trim((string) ($entry['group'] ?? ''));
            $group = $groups->first(fn (CustomerGroup $group): bool => mb_strtolower(trim($group->name)) === mb_strtolower($name));
            if ($group === null) {
                $problems[] = ['group' => $name, 'reason' => 'group_not_found', 'hint' => 'No customer group has this name. Ask which group is meant.',
                    'candidates' => $groups->pluck('name')->all()];

                continue;
            }
            $prices[(int) $group->id] = $entry['price'] ?? null;
        }

        return [$prices, $problems];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'items' => $schema->array()->min(1)->max(50)->items($schema->object([
                'ref' => $schema->string()->max(255)->required()->description('What the person named, as written: U-000123, a serial number, an SKU, MPN or GTIN, or a product id. Exact forms: unit:U-000123, variant:45, product:12.'),
                'quantity' => $schema->integer()->min(1)->max(1000)->description('How many items of it; 1 when not said. A unit is always one. When it is not said which, the items nobody described go first.'),
            ]))->required(),
            'condition' => $schema->string()->enum(ProductCondition::VALUES)->description('The condition they are to be sold in, when said: «б/у» used, «восстановленный» refurbished, «распакованный» open_box, «новый» new.'),
            'price' => $schema->number()->min(0)->description('The price of ONE item buyers are to pay, in the product\'s currency, when said.'),
            'group_prices' => $schema->array()->max(50)->items($schema->object([
                'group' => $schema->string()->max(255)->required()->description('The customer group\'s name, as in customer_groups.'),
                'price' => $schema->number()->min(0)->nullable()->description('What the group pays for ONE of these items; null when it pays the ordinary price (0 is no price either).'),
            ]))->description('Only when the person named a group\'s price for these items. A group not named pays the ordinary price of these items.'),
        ];
    }
}
