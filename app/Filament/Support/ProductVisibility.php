<?php

namespace App\Filament\Support;

use App\Models\Product;
use Filament\Infolists\Components\TextEntry;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;

/**
 * Where a product stands towards the storefront, as the admin shows it: on the site, on sale without units (decision of
 * 2026-12-23: the site does not show it until some come), on sale without a price (decision of 2026-12-19: nor until it
 * has one), on sale with its configuration that has a price switched off, taken off sale, or the card's own status when
 * it is not published. One badge for the list and the product's page, in one order.
 */
final class ProductVisibility
{
    public const string VISIBLE = 'visible';

    public const string SOLD_OUT = 'sold_out';

    public const string UNPRICED = 'unpriced';

    public const string VARIANT_OFF = 'variant_off';

    public const string HIDDEN = 'hidden';

    /** The product's state; the list reads it from `Product::withPricedOffer()`, asking nothing per row. */
    public static function state(Product $product): string
    {
        return match ($product->notShownReason()) {
            null => self::VISIBLE,
            Product::SOLD_OUT => self::SOLD_OUT,
            Product::NO_PRICE => self::UNPRICED,
            Product::PRICED_VARIANT_INACTIVE => self::VARIANT_OFF,
            Product::OFF_SALE => self::HIDDEN,
            default => (string) $product->status,
        };
    }

    /** The full words, as the product's own page shows them and the list's hint says them. */
    public static function label(string $state): string
    {
        return match ($state) {
            self::VISIBLE => __('product-table.visible'),
            self::SOLD_OUT => __('Не на сайте: нет в наличии'),
            self::UNPRICED => __('Не на сайте: нет цены'),
            self::VARIANT_OFF => __('Не на сайте: конфигурация с ценой выключена'),
            self::HIDDEN => __('product-table.hidden'),
            default => ProductOptions::statuses()[$state] ?? __('Черновик'),
        };
    }

    /**
     * The list's badge is short: a long one widened the column until «На складе, шт.» went out of sight. The states of a
     * product on sale that the site does not show are named as their tabs are, and the hint says the rest.
     */
    public static function shortLabel(string $state): string
    {
        return match ($state) {
            self::SOLD_OUT => __('Нет в наличии'),
            self::UNPRICED => __('Без цены'),
            self::VARIANT_OFF => __('Вариант выключен'),
            default => self::label($state),
        };
    }

    public static function color(string $state): string
    {
        return match ($state) {
            self::VISIBLE => 'success', self::SOLD_OUT, self::UNPRICED, self::VARIANT_OFF, 'draft' => 'warning', default => 'gray',
        };
    }

    public static function column(): TextColumn
    {
        return TextColumn::make('visibility')->label(__('product-table.visibility'))->badge()
            ->state(fn (Product $record): string => self::state($record))
            ->formatStateUsing(fn (string $state): string => self::shortLabel($state))
            ->tooltip(fn (mixed $state): ?string => in_array($state, [self::SOLD_OUT, self::UNPRICED, self::VARIANT_OFF], true) ? self::label($state) : null)
            ->color(fn (string $state): string => self::color($state))
            // Sorted as the badge reads: on the site, on sale without units, on sale without a price, on sale with the
            // configuration that has a price switched off, taken off sale, then the cards not published, by their state.
            // The first three are asked of the scopes that say what the site shows, so the order cannot part from it.
            ->sortable(query: function (Builder $query, string $direction): Builder {
                $ranks = '';
                $bindings = [];
                foreach ([Product::query()->visibleInCatalog(), Product::query()->waitingForUnits(), Product::query()->waitingForPrice()] as $rank => $products) {
                    $ranks .= "when products.id in ({$products->select('products.id')->toSql()}) then {$rank} ";
                    array_push($bindings, ...$products->getBindings());
                }

                return $query->orderByRaw("case {$ranks}when products.status = 'published' and products.is_active = 1 then 3 "
                    ."when products.status = 'published' then 4 else 5 end ".($direction === 'desc' ? 'desc' : 'asc'), $bindings)
                    ->orderBy('products.status', $direction);
            });
    }

    /** The same badge on the product's own page, in full words: there is room for them. */
    public static function entry(): TextEntry
    {
        return TextEntry::make('visibility')->label(__('product-table.visibility'))->badge()
            ->state(fn (Product $record): string => self::state($record))
            ->formatStateUsing(fn (string $state): string => self::label($state))
            ->color(fn (string $state): string => self::color($state));
    }
}
