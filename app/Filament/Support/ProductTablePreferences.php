<?php

namespace App\Filament\Support;

use App\Filament\Resources\Products\Tables\ProductsTable;
use App\Models\Brand;
use App\Models\Category;
use App\Models\User;
use App\Services\Catalog\ProductAttributeFilters;
use App\Services\Products\ProductCondition;

final class ProductTablePreferences
{
    public static function read(User $user): array
    {
        return self::normalize($user->fresh()?->product_table_filters ?? []);
    }

    public static function save(User $user, array $filters): void
    {
        $filters = self::normalize($filters);

        if ($user->product_table_filters === $filters) {
            return;
        }

        // Only this account's applied filters are writable, never arbitrary preferences.
        $user->newQuery()->whereKey($user->getKey())->update([
            'product_table_filters' => json_encode($filters, JSON_THROW_ON_ERROR),
        ]);
        $user->setAttribute('product_table_filters', $filters);
        $user->syncOriginalAttribute('product_table_filters');
    }

    public static function normalize(array $filters): array
    {
        $normalized = [];

        $condition = is_array($filters['condition'] ?? null) ? ($filters['condition']['value'] ?? null) : null;
        if (is_string($condition) && array_key_exists($condition, ProductCondition::options())) {
            $normalized['condition'] = ['value' => $condition];
        }

        // The edges of the price as the form holds them: text, written without a tail of zeros.
        $price = array_map(fn (float $edge): string => rtrim(rtrim(number_format($edge, 2, '.', ''), '0'), '.'), ProductsTable::priced($filters['price'] ?? null));
        if ($price !== []) {
            $normalized['price'] = $price;
        }

        // From the address of the page a switch comes as text.
        if (in_array(is_array($filters['unpriced'] ?? null) ? ($filters['unpriced']['isActive'] ?? null) : null, [true, 1, '1', 'true'], true)) {
            $normalized['unpriced'] = ['isActive' => true];
        }

        foreach (['category_id' => Category::class, 'brand_id' => Brand::class] as $name => $model) {
            $value = is_array($filters[$name] ?? null) ? ($filters[$name]['value'] ?? null) : null;

            if ((is_int($value) || is_string($value)) && preg_match('/^[1-9][0-9]{0,17}$/D', (string) $value)
                && $model::query()->whereKey($value)->exists()) {
                $normalized[$name] = ['value' => (string) $value];
            }
        }

        // Characteristics only mean something within a category, and only those still filterable are kept.
        $characteristics = isset($normalized['category_id']) ? CharacteristicsFilter::chosen($filters['characteristics'] ?? []) : [];
        $characteristics = array_intersect_key($characteristics, app(ProductAttributeFilters::class)->labels());
        if ($characteristics !== []) {
            $normalized['characteristics'] = $characteristics;
        }

        return $normalized;
    }
}
