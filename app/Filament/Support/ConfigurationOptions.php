<?php

namespace App\Filament\Support;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockUnit;
use App\Services\Catalog\ProductSearch;
use App\Services\Products\ProductCondition;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Number;
use Illuminate\Support\Str;

/**
 * A product's configuration chosen by name in a form of the stock: the sale form sells what is in stock, a purchase
 * brings items to any configuration. One search and one way to name a configuration for both.
 */
final class ConfigurationOptions
{
    /**
     * Configurations of the products the words name, found the way every search of the admin finds a product.
     *
     * @return array<int, string>
     */
    public static function search(string $search, bool $inStock = false): array
    {
        $wanted = fn (Builder $variants): Builder => $inStock ? $variants->where('quantity', '>', 0) : $variants;
        $products = app(ProductSearch::class)->apply(Product::query(), $search)
            ->when($inStock, fn (Builder $query): Builder => $query->whereHas('variants', $wanted))
            ->orderByDesc('products.id')->limit(25)->pluck('products.id')->all();

        return $wanted(ProductVariant::query())->with('product')->whereIn('product_id', $products)
            ->orderByDesc('is_default')->orderBy('id')->get()
            // In the order the search gave the products: the one whose number was typed is the first.
            ->sortBy(fn (ProductVariant $variant): int => (int) array_search($variant->product_id, $products, true))
            ->mapWithKeys(fn (ProductVariant $variant): array => [$variant->id => (string) self::label($variant)])->all();
    }

    /**
     * A configuration's units in stock, each by its number and what tells it from its neighbours: serial number,
     * the note written about it (a used one in better shape), purchase price and supplier - items of one configuration
     * often came from different suppliers at different prices, and that is why some are sold otherwise. A sale, a
     * write-off and a change of price and condition name the very items from this list.
     *
     * @return array<int, string>
     */
    public static function units(mixed $variantId): array
    {
        if (! is_numeric($variantId)) {
            return [];
        }

        return StockUnit::query()->where('product_variant_id', (int) $variantId)->inStock()->orderBy('id')->get()
            ->mapWithKeys(fn (StockUnit $unit): array => [$unit->id => implode(' · ', array_filter([
                $unit->code, $unit->serial_number, Str::limit((string) $unit->note, 40),
                $unit->purchase_price === null ? null : __('закупка :price', ['price' => Number::format((float) $unit->purchase_price, locale: app()->getLocale())]),
                Str::limit((string) $unit->supplier, 24),
            ]))])->all();
    }

    /**
     * An offer of a product, as a cart's line is chosen (decision of 2026-12-17): «Б/у · 16 GB · Silver — в наличии 2,
     * 12 990 CZK». The product's title stands beside it; an offer on preorder or with its stock unknown says so.
     */
    public static function offer(ProductVariant $variant): string
    {
        $name = $variant->name === ProductVariant::DEFAULT_NAME ? null : $variant->name;
        $stock = match (true) {
            $variant->stock_status === ProductVariant::IN_STOCK && (int) $variant->quantity > 0 => __('в наличии :count', ['count' => (int) $variant->quantity]),
            $variant->stock_status === ProductVariant::PREORDER => __('предзаказ'),
            default => __('наличие уточнить'),
        };

        return implode(' · ', array_filter([ProductCondition::options()[$variant->condition] ?? null, $name, $variant->color]))
            .' — '.$stock.($variant->price === null ? '' : ', '.Number::format((float) $variant->price, locale: app()->getLocale()).' '.$variant->currency);
    }

    /** «Samsung PM9A1 · Silver · SKU — в наличии 3, 1 000 CZK». */
    public static function label(?ProductVariant $variant): ?string
    {
        if ($variant === null) {
            return null;
        }
        $name = $variant->name === ProductVariant::DEFAULT_NAME ? null : $variant->name;

        return implode(' · ', array_filter([$variant->product?->title ?? '#'.$variant->id, $name, $variant->color, $variant->sku]))
            .' — '.__('в наличии :count', ['count' => (int) $variant->quantity])
            .($variant->price === null ? '' : ', '.Number::format((float) $variant->price, locale: app()->getLocale()).' '.$variant->currency);
    }
}
