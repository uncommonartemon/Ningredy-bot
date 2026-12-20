<?php

namespace App\Services\Catalog;

use App\Exceptions\CodeHeldByAnotherProductException;
use App\Models\CustomerGroup;
use App\Models\ProductDraft;
use App\Models\ProductVariant;
use App\Models\StockUnit;
use App\Services\Products\ProductCondition;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A configuration is an offer (decision of 2026-12-13): one condition, one price, and the items sold so. Items of one
 * configuration that are to be sold otherwise - a few came from another supplier at another price, one has a scratch -
 * move in one step into a configuration of their own of the same product: one that already offers that condition and
 * price, or a copy of the one they leave. The storefront then offers them as a choice of their own. One operation for
 * every place that asks for it; a condition or a price not given stays as it is.
 */
class Offers
{
    /** What a column of money holds at most. */
    private const string MOST = '9999999999.99';

    /** What tells one model from another within a product: a configuration to join must be the same model. */
    private const array MODEL = ['name', 'color', 'sku', 'mpn', 'gtin'];

    public function __construct(private readonly StockUnits $stock) {}

    /**
     * Items of a configuration offered in another condition or at another price. The line says how many and which,
     * as a line of a sale does (`StockUnits::leavingBy()`). The items join a configuration of the product that already
     * offers that condition and price; with none, all of them make the configuration itself change, and some of them
     * get a copy of it. A configuration left with nothing of its own is removed; one with a history stays, sold out.
     * Refused with the reason under its field when there is nothing to change or the change cannot be made.
     *
     * Prices for groups of customers are given by group id, a price or empty (decision of 2026-12-14); they are never
     * taken over from the configuration the items leave: a group's price over cheaper items would make the group pay
     * more than everybody else. A configuration made for the items gets what was given, empty being no price of the
     * group's own. The configuration itself changing writes what was given and drops a group's price given empty: it
     * belonged to the old price. A configuration joined takes the prices given and keeps its own for the rest. Null
     * says nothing about them, and nothing of them changes.
     *
     * @param  array{quantity?: mixed, unit_ids?: mixed}  $line
     * @param  array<int|string, mixed>|null  $groupPrices  group id => price, or empty for none
     */
    public function sellAs(ProductVariant $source, array $line, mixed $condition = null, mixed $price = null, ?array $groupPrices = null): OfferChange
    {
        return DB::transaction(function () use ($source, $line, $condition, $price, $groupPrices): OfferChange {
            // The books decide, not the object in hand: the form may have been saved a moment ago.
            $source = ProductVariant::query()->with('product')->find($source->getKey())
                ?? throw ValidationException::withMessages(['variant_id' => __('Этой конфигурации больше нет.')]);
            [$condition, $price] = $this->wanted($source, $condition, $price);
            $given = $this->groupPrices($groupPrices);
            $typed = array_filter($given ?? [], fn (?string $amount): bool => $amount !== null);
            $units = $this->stock->leavingBy(['variant_id' => $source->getKey(),
                'quantity' => $line['quantity'] ?? null, 'unit_ids' => $line['unit_ids'] ?? []]);
            $target = $this->sibling($source, $condition, $price);
            if ($target === null && count($units) >= $source->stockUnits()->inStock()->count()) {
                // All of its items, and no configuration offers them so yet: the configuration itself changes.
                $this->written(fn () => $source->update(['condition' => $condition, 'price' => $price,
                    ...($given === null ? [] : ['group_prices' => $given])]));

                return new OfferChange($source->refresh(), count($units), $source, itself: true);
            }
            $created = $target === null;
            if ($target === null) {
                $target = $this->copy($source, $condition, $price, $typed);
            } elseif ($typed !== []) {
                $target->update(['group_prices' => $typed]);
            }
            $moved = $this->stock->move($units, $target);
            $source->refresh();
            $removed = $source->stockUnits()->doesntExist() && $this->goesWhenEmptied($source);
            if ($removed) {
                $source->delete();
            }

            return new OfferChange($target->refresh(), $moved, $source, created: $created, removed: $removed);
        });
    }

    /**
     * Items of several configurations offered alike in one step - ticked in the list of units, named in one message of
     * the chat: the items of each configuration move within their own product, as `sellAs()` moves them, all of them or
     * none. A configuration that offers them so already has nothing to change and is passed by; when none of them has
     * anything to change, the step is refused as `sellAs()` refuses it.
     *
     * @param  list<array{0: ProductVariant, 1: array{quantity?: mixed, unit_ids?: mixed}}>  $lines  a configuration, once, and which of its items
     * @param  array<int|string, mixed>|null  $groupPrices  group id => price, or empty for none
     * @return array{changes: list<OfferChange>, unchanged: list<ProductVariant>}
     */
    public function sellEachAs(array $lines, mixed $condition = null, mixed $price = null, ?array $groupPrices = null): array
    {
        return DB::transaction(function () use ($lines, $condition, $price, $groupPrices): array {
            $changes = [];
            $unchanged = [];
            foreach ($lines as [$source, $line]) {
                // The books decide: an earlier line may have moved items into this configuration's offer.
                $now = ProductVariant::query()->find($source->getKey()) ?? $source;
                if ($this->asksForChange($now, $condition, $price)) {
                    $changes[] = $this->sellAs($now, $line, $condition, $price, $groupPrices);
                } else {
                    $unchanged[] = $now;
                }
            }
            if ($changes === [] && $lines !== []) {
                // Nothing anywhere to change: the refusal of one configuration says why.
                $this->wanted($unchanged[0], $condition, $price);
            }

            return ['changes' => $changes, 'unchanged' => $unchanged];
        });
    }

    /**
     * The condition and the price the items are to be offered at, a value not given being the configuration's own.
     * Refused under its field when the condition is not one of the list, the price is not money, or both are what
     * the configuration has already.
     *
     * @return array{0: string, 1: ?string} the condition, and the price with two places or null
     */
    public function wanted(ProductVariant $source, mixed $condition, mixed $price): array
    {
        if ($condition !== null && $condition !== '' && ! in_array($condition, ProductCondition::VALUES, true)) {
            throw ValidationException::withMessages(['condition' => __('Выберите состояние из списка.')]);
        }
        if (! $this->asksForChange($source, $condition, $price)) {
            throw ValidationException::withMessages(['price' => __('У этой конфигурации уже такие состояние и цена: менять нечего.')]);
        }
        $price = $price === null || $price === '' ? self::money($source->price) : self::money($price);
        if ($price === false) {
            throw ValidationException::withMessages(['price' => __('Цена — число не меньше нуля.')]);
        }

        return [$condition === null || $condition === '' ? ($source->condition ?: 'new') : (string) $condition, $price];
    }

    /**
     * Whether a condition and a price, a value not given being the configuration's own, ask for anything but what it
     * offers already. A price that is not money asks for something: the answer to it is a refusal.
     */
    public function asksForChange(ProductVariant $source, mixed $condition, mixed $price): bool
    {
        $own = $source->condition ?: 'new';

        return ($condition === null || $condition === '' ? $own : (string) $condition) !== $own
            || ($price === null || $price === '' ? self::money($source->price) : self::money($price)) !== self::money($source->price);
    }

    /**
     * The configuration of the same product that already offers this model in this condition at this price, the
     * oldest of them: active, in the same currency, with the same name, colour and codes.
     */
    public function sibling(ProductVariant $source, string $condition, ?string $price): ?ProductVariant
    {
        return $this->sameOffer(ProductVariant::query()->where('product_id', $source->product_id)->whereKeyNot($source->getKey())
            ->orderBy('id')->get(), $source, $condition, $price);
    }

    /**
     * Of these configurations of the product, in this order, the first that offers the source's model in this
     * condition at this price - the rule `sibling()` applies to the books, for a form that asks it of what it shows.
     *
     * @param  iterable<ProductVariant>  $others
     */
    public function sameOffer(iterable $others, ProductVariant $source, string $condition, ?string $price): ?ProductVariant
    {
        foreach ($others as $other) {
            if ($other->is_active && $other->condition === $condition && (string) $other->currency === (string) $source->currency
                && self::money($other->price) === $price
                && collect(self::MODEL)->every(fn (string $field): bool => (string) $other->getAttribute($field) === (string) $source->getAttribute($field))) {
                return $other;
            }
        }

        return null;
    }

    /**
     * Whether a configuration is removed once its items in stock have all left: nothing else of it would remain.
     * It is not the product's main one, and it has no items sold or written off, no photos, no prices for groups of
     * customers, no sources and no card approved into it.
     */
    public function goesWhenEmptied(ProductVariant $variant): bool
    {
        return ! $variant->is_default
            && $variant->stockUnits()->where('status', '!=', StockUnit::IN_STOCK)->doesntExist()
            && $variant->media()->doesntExist() && $variant->groupPrices()->doesntExist() && $variant->sources()->doesntExist()
            && ProductDraft::query()->where('approved_variant_id', $variant->getKey())->doesntExist();
    }

    /**
     * A configuration of their own for the items: the model of the one they leave - its name, colour, codes, currency,
     * warranty, translations and characteristics - in the new condition, at the new price and with the prices for
     * groups typed for it. Photos and sources stay with the original, and so does a characteristic that repeats a
     * column and says otherwise (RepeatedColumns); it starts with no items and gets them by the move.
     *
     * @param  array<int, string>  $groupPrices
     */
    private function copy(ProductVariant $source, string $condition, ?string $price, array $groupPrices): ProductVariant
    {
        $copy = $this->written(fn (): ProductVariant => ProductVariant::query()->create([
            ...$source->only(['product_id', 'name', 'color', 'sku', 'mpn', 'gtin', 'currency', 'warranty_months', 'translations', 'is_active']),
            'condition' => $condition, 'price' => $price, 'compare_at_price' => null, 'is_default' => false,
            'stock_status' => ProductVariant::OUT_OF_STOCK, 'quantity' => 0, 'group_prices' => $groupPrices,
        ]));
        // Through the model, which keeps the normalized value of each. A row the model would refuse on the copy - an
        // older card's condition, a colour that says otherwise than the configuration - stays behind with the original
        // (decision of 2026-12-19): the items are not kept from moving by what an older card still carries.
        foreach ($source->attributes()->with('definition')->get() as $value) {
            if (RepeatedColumns::refusal($value->definition?->key, (string) $value->value, null, (int) $copy->getKey()) === null) {
                $value->replicate()->forceFill(['product_variant_id' => $copy->getKey()])->save();
            }
        }

        return $copy;
    }

    /**
     * The prices for groups as given, by the id of a group that exists: a price with two places, or null for none.
     * A price that is not money is refused under its own field.
     *
     * @param  array<int|string, mixed>|null  $prices
     * @return array<int, ?string>|null
     */
    private function groupPrices(?array $prices): ?array
    {
        if ($prices === null) {
            return null;
        }
        $groups = CustomerGroup::query()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $given = [];
        foreach ($prices as $groupId => $amount) {
            if (! is_numeric($groupId) || ! in_array((int) $groupId, $groups, true)) {
                continue;
            }
            $money = self::money($amount);
            if ($money === false) {
                throw ValidationException::withMessages(["group_prices.{$groupId}" => __('Цена — число не меньше нуля.')]);
            }
            $given[(int) $groupId] = $money;
        }

        return $given;
    }

    /**
     * A write the code rule may refuse (`ProductVariant::holderOf()`): the condition is what brought the code into
     * another product's place, so the refusal is said under it.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $write
     * @return TResult
     */
    private function written(callable $write): mixed
    {
        try {
            return $write();
        } catch (CodeHeldByAnotherProductException $exception) {
            throw ValidationException::withMessages(['condition' => $exception->getMessage()]);
        }
    }

    /** A price with two places, null for none, false for what is not money. */
    private static function money(mixed $price): string|false|null
    {
        if ($price === null || $price === '') {
            return null;
        }
        if (! is_numeric($price)) {
            return false;
        }
        try {
            $amount = BigDecimal::of(trim((string) $price))->toScale(2, RoundingMode::HalfUp);
        } catch (MathException) {
            return false;
        }

        return $amount->isNegative() || $amount->isGreaterThan(self::MOST) ? false : (string) $amount;
    }
}
