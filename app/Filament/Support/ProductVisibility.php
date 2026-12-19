<?php

namespace App\Filament\Support;

use App\Models\Product;
use App\Models\ProductVariant;
use Filament\Infolists\Components\TextEntry;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;

/**
 * Where a product stands towards the storefront, as the admin shows it: on the site, on sale without a price (decision
 * of 2026-12-19: the site does not show it until it has one), on sale with its configuration that has a price switched
 * off, taken off sale, or the card's own status when it is not published. One badge for the list and the product's
 * page, in one order.
 */
final class ProductVisibility
{
    public const string VISIBLE = 'visible';

    public const string UNPRICED = 'unpriced';

    public const string VARIANT_OFF = 'variant_off';

    public const string HIDDEN = 'hidden';

    /** The product's state; the list reads it from `Product::withPricedOffer()`, asking nothing per row. */
    public static function state(Product $product): string
    {
        return match ($product->notShownReason()) {
            null => self::VISIBLE,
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
            self::UNPRICED => __('Не на сайте: нет цены'),
            self::VARIANT_OFF => __('Не на сайте: конфигурация с ценой выключена'),
            self::HIDDEN => __('product-table.hidden'),
            default => ProductOptions::statuses()[$state] ?? __('Черновик'),
        };
    }

    /**
     * The list's badge is short: a long one widened the column until «На складе, шт.» went out of sight. The two states
     * of a product on sale that the site does not show are named as the tab is, and the hint says the rest.
     */
    public static function shortLabel(string $state): string
    {
        return match ($state) {
            self::UNPRICED => __('Без цены'),
            self::VARIANT_OFF => __('Вариант выключен'),
            default => self::label($state),
        };
    }

    public static function color(string $state): string
    {
        return match ($state) {
            self::VISIBLE => 'success', self::UNPRICED, self::VARIANT_OFF, 'draft' => 'warning', default => 'gray',
        };
    }

    public static function column(): TextColumn
    {
        return TextColumn::make('visibility')->label(__('product-table.visibility'))->badge()
            ->state(fn (Product $record): string => self::state($record))
            ->formatStateUsing(fn (string $state): string => self::shortLabel($state))
            ->tooltip(fn (mixed $state): ?string => in_array($state, [self::UNPRICED, self::VARIANT_OFF], true) ? self::label($state) : null)
            ->color(fn (string $state): string => self::color($state))
            // Sorted as the badge reads: on the site, on sale without a price, on sale with the configuration that has a
            // price switched off, taken off sale, then the cards not published, by their state.
            ->sortable(query: function (Builder $query, string $direction): Builder {
                $offer = ProductVariant::query()->selectRaw('1')->whereColumn('product_variants.product_id', 'products.id')->available()->priced();
                $priced = ProductVariant::query()->selectRaw('1')->whereColumn('product_variants.product_id', 'products.id')->priced();

                return $query->orderByRaw("case when products.status = 'published' and products.is_active = 1 and exists ({$offer->toSql()}) then 0 "
                    ."when products.status = 'published' and products.is_active = 1 and not exists ({$priced->toSql()}) then 1 "
                    ."when products.status = 'published' and products.is_active = 1 then 2 when products.status = 'published' then 3 else 4 end "
                    .($direction === 'desc' ? 'desc' : 'asc'), [...$offer->getBindings(), ...$priced->getBindings()])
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
