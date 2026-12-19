<?php

namespace App\Services\Catalog;

use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\CustomerGroupPrice;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\Auth;

/**
 * The price the visitor sees (operator, 2026-11-11): a signed-in customer of a group sees
 * the group's price where the product has one; everyone else, and every product without a
 * price for the group, shows the ordinary price. One query per request loads the group's
 * whole price list. The shop - its admin and the chat - has no signed-in customer of its own
 * and asks for the prices a given customer or group sees (`seenBy()`, `ofGroup()`).
 */
class CustomerPricing
{
    /** @var array<int, string>|null variant id => the group's price */
    private ?array $groupPrices = null;

    private ?CustomerGroup $group = null;

    private bool $resolved = false;

    /** The prices a customer of the shop sees on the site, asked for by the shop: the same rule as for the visitor. */
    public static function seenBy(?Customer $customer): self
    {
        return self::ofGroup(self::groupOf($customer));
    }

    /** The prices the customers of a group see; no group, or one not in use, sees the ordinary prices. */
    public static function ofGroup(?CustomerGroup $group): self
    {
        $pricing = new self;
        $pricing->resolved = true;
        $pricing->group = $group?->is_active ? $group : null;

        return $pricing;
    }

    /** The group whose prices a customer sees: theirs, while both the customer and the group are in use. */
    public static function groupOf(?Customer $customer): ?CustomerGroup
    {
        $group = $customer?->is_active ? $customer->group : null;

        return $group?->is_active ? $group : null;
    }

    public function customer(): ?Customer
    {
        $customer = Auth::guard('customer')->user();

        return $customer instanceof Customer && $customer->is_active ? $customer : null;
    }

    /** The visitor's group, when they are signed in and the group is in use. */
    public function group(): ?CustomerGroup
    {
        if (! $this->resolved) {
            $this->resolved = true;
            $this->group = self::groupOf($this->customer());
        }

        return $this->group;
    }

    /**
     * The price to show for a configuration. `regular_price` is set only when the group's
     * price replaced the ordinary one. The ordinary price decides for everyone (decision of
     * 2026-12-19): a configuration without one - none, or zero - has no price for anybody, and a
     * group's own price on it is not shown.
     *
     * @return array{price: float|null, regular_price: float|null}
     */
    public function for(?ProductVariant $variant): array
    {
        if ($variant === null || ! $variant->isPriced()) {
            return ['price' => null, 'regular_price' => null];
        }
        $regular = (float) $variant->price;
        $own = $this->groupPrice($variant->id);
        if ($own === null || $own === $regular) {
            return ['price' => $regular, 'regular_price' => null];
        }

        return ['price' => $own, 'regular_price' => $regular];
    }

    private function groupPrice(int $variantId): ?float
    {
        $group = $this->group();
        if ($group === null) {
            return null;
        }
        $this->groupPrices ??= CustomerGroupPrice::query()->where('customer_group_id', $group->id)
            ->pluck('price', 'product_variant_id')->all();
        $own = $this->groupPrices[$variantId] ?? null;

        // A group's price that is no price - zero - is none (decision of 2026-12-19): the group sees the ordinary one.
        return ProductVariant::pricedValue($own) ? (float) $own : null;
    }
}
