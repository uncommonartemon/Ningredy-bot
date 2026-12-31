<?php

namespace App\Filament\Support;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Catalog\ProductSearch;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Tables\Filters\Filter;
use Illuminate\Database\Eloquent\Builder;

/**
 * One product chosen in a list of the stock (decision of 2026-12-12): its items, its purchases, its sales. The
 * product's page links here when it says where its items went. The product is found the way every search of the
 * admin finds one.
 */
final class ProductFilter
{
    public const string NAME = 'product';

    /**
     * @param  (Closure(Builder, Builder<ProductVariant>): Builder)|null  $narrow  narrows the list to the product's
     *                                                                             configurations; a list of units does it by itself
     */
    public static function make(?Closure $narrow = null): Filter
    {
        $narrow ??= fn (Builder $query, Builder $variants): Builder => $query->whereIn('product_variant_id', $variants);
        $title = fn (mixed $id): ?string => Product::query()->whereKey($id)->value('title');

        return Filter::make(self::NAME)->label(__('Товар'))
            ->schema([Select::make('value')->label(__('Товар'))->searchable()->searchPrompt(SearchHint::typed(Product::class))
                ->getSearchResultsUsing(fn (string $search): array => app(ProductSearch::class)->apply(Product::query(), $search)
                    ->orderByDesc('products.id')->limit(25)->pluck('products.title', 'products.id')->all())
                ->getOptionLabelUsing($title)])
            ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null) ? $query
                : $narrow($query, ProductVariant::query()->where('product_id', $data['value'])->select('id')))
            ->indicateUsing(fn (array $data): ?string => blank($data['value'] ?? null) ? null
                : __('Товар').': '.($title($data['value']) ?? '#'.$data['value']));
    }

    /**
     * The part of a list's address that chooses the product.
     *
     * @return array{filters: array<string, array{value: int}>}
     */
    public static function of(int $productId): array
    {
        return ['filters' => [self::NAME => ['value' => $productId]]];
    }
}
