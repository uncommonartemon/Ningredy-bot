<?php

namespace App\Ai\Tools\Concerns;

use App\Models\CustomerGroupPrice;
use App\Models\Product;
use App\Models\ProductVariant;

/**
 * A configuration is an offer (decisions of 2026-12-13 and 2026-12-14): one condition, one price and the items sold so.
 * Every tool that changes offers tells about them alike, so the model retells the same facts in the same words.
 */
trait TellsOffers
{
    /**
     * An offer as buyers see it: its condition, its price and how many are in stock. A configuration without a price -
     * none, or zero (decision of 2026-12-19) - says null: the site does not offer it until it has one.
     *
     * @return array<string, mixed>
     */
    protected static function offer(ProductVariant $variant): array
    {
        return ['ref' => 'variant:'.$variant->id, 'condition' => $variant->condition,
            'price' => $variant->isPriced() ? (float) $variant->price : null, 'currency' => $variant->currency,
            'in_stock' => (int) $variant->quantity];
    }

    /**
     * The prices groups of customers see for an offer, by the group's name; a group without one sees the ordinary price.
     *
     * @return list<array{group: ?string, price: float}>
     */
    protected static function groupPricesOf(ProductVariant $variant): array
    {
        return $variant->groupPrices()->with('group:id,name')->orderBy('customer_group_id')->get()
            ->map(fn (CustomerGroupPrice $price): array => ['group' => $price->group?->name, 'price' => (float) $price->price])->all();
    }

    /**
     * What the storefront offers of a product, the cheapest first (`ProductVariant::offeredAmong()`): what its buyers
     * see once it is on sale - every one with a price and something to sell. A product shown without units on purpose has
     * the one that stands for it; any other sold-out product has none (decision of 2026-12-23).
     *
     * @return list<array<string, mixed>>
     */
    protected static function offersOf(Product $product): array
    {
        return ProductVariant::offeredAmong($product->variants()->get())
            ->filter(fn (ProductVariant $variant): bool => $variant->isSellable() || $product->show_sold_out)->map(fn (ProductVariant $variant): array => self::offer($variant))->values()->all();
    }
}
