<?php

namespace App\Services\Catalog;

use App\Models\Category;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

class CatalogFilterQuery
{
    public function products(Builder $query, array $filters): void
    {
        $query
            // A category with kinds under it lists their products too (an SSD is a component).
            ->when($filters['category'] ?? null, fn (Builder $query, string $category) => $query
                ->whereIn($query->qualifyColumn('category_id'), Category::treeIdsBySlug($category)))
            ->when($filters['brands'] ?? null, fn (Builder $query, array $values) => $query
                ->whereHas('brand', fn (Builder $query) => $query->whereIn('name', $values)))
            ->when($filters['types'] ?? null, fn (Builder $query, array $values) => $query->whereIn('product_type', $values))
            ->when($filters['countries'] ?? null, fn (Builder $query, array $values) => $query
                ->whereHas('brand', fn (Builder $query) => $query->whereIn('country', $values)));

        $hasVariantFilters = filled($filters['search'] ?? null) || ! empty($filters['colors']) || ! empty($filters['stock'])
            || ! empty($filters['condition']) || isset($filters['min_price']) || isset($filters['max_price']) || ! empty($filters['attributes']);
        if ($hasVariantFilters) {
            $query->whereHas('variants', fn (Builder $query) => $this->variants($query, $filters));
        }
    }

    public function variants(Builder $query, array $filters): void
    {
        $query->available()
            ->when($filters['colors'] ?? null, fn (Builder $query, array $values) => $query->whereIn('color', $values))
            ->when($filters['stock'] ?? null, fn (Builder $query, array $values) => $query->whereIn('stock_status', $values))
            ->when($filters['condition'] ?? null, fn (Builder $query, array $values) => $query->whereIn('condition', $values))
            ->when(isset($filters['min_price']), fn (Builder $query) => $query->where('price', '>=', $filters['min_price']))
            ->when(isset($filters['max_price']), fn (Builder $query) => $query->where('price', '<=', $filters['max_price']));

        if (filled($filters['search'] ?? null)) {
            $this->variantSearch($query, $filters['search']);
        }
        $this->attributes($query, $filters['attributes'] ?? []);
    }

    /**
     * Configurations carrying each chosen characteristic value, their own or inherited from the
     * product. Shared by the storefront and the admin's product list.
     *
     * @param  array<string, list<string>>  $attributes  key => normalized values
     */
    public function attributes(Builder $query, array $attributes): void
    {
        foreach ($attributes as $key => $values) {
            if (is_array($values) && $values !== []) {
                $definition = fn (Builder $attribute) => $attribute
                    ->whereHas('definition', fn (Builder $definition) => $definition->where('key', $key));
                $query->where(fn (Builder $choice) => $choice
                    ->whereHas('attributes', fn (Builder $attribute) => $definition($attribute)->whereIn('normalized_value', $values))
                    ->orWhere(fn (Builder $inherited) => $inherited
                        ->whereDoesntHave('attributes', $definition)
                        ->whereHas('product.attributes', fn (Builder $attribute) => $definition($attribute)
                            ->whereNull('product_variant_id')->whereIn('normalized_value', $values))));
            }
        }
    }

    /**
     * Configurations the typed words name (decision of 2026-12-02). A buyer types words in any
     * order - «thinkpad lenovo 16gb» - so every word must be somewhere: in a code of the
     * configuration, in a value of its characteristics or its product's, in the product's name or
     * model, its brand or its category in any language. The description is prose that names
     * everything around the product, and is not looked at.
     *
     * The whole text typed as an exact code of a configuration finds that configuration alone.
     */
    private function variantSearch(Builder $query, string $search): void
    {
        $exact = mb_strtolower(trim($search));
        $words = ProductSearch::words($search);
        $query->where(function (Builder $match) use ($exact, $words): void {
            $match->where(fn (Builder $identifier) => $identifier
                ->whereRaw('LOWER(sku) = ?', [$exact])->orWhereRaw('LOWER(mpn) = ?', [$exact])
                ->orWhereRaw('LOWER(gtin) = ?', [$exact]))
                ->orWhere(function (Builder $fallback) use ($exact, $words): void {
                    // An exact active identifier wins over generic product text.
                    $fallback->whereNotExists(fn (QueryBuilder $sibling) => $sibling
                        ->selectRaw('1')->from('product_variants as identifier_variants')
                        ->whereColumn('identifier_variants.product_id', 'product_variants.product_id')
                        ->where('identifier_variants.is_active', true)
                        ->where(fn (QueryBuilder $id) => $id
                            ->whereRaw('LOWER(identifier_variants.sku) = ?', [$exact])
                            ->orWhereRaw('LOWER(identifier_variants.mpn) = ?', [$exact])
                            ->orWhereRaw('LOWER(identifier_variants.gtin) = ?', [$exact])));
                    foreach ($words as $word) {
                        // «%» and «_» typed by a buyer are signs, not wildcards.
                        $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $word).'%';
                        $tight = str_replace(' ', '', $term);
                        $has = fn (Builder $in, string $column, string $boolean = 'and'): Builder => $in
                            ->whereRaw($in->getQuery()->getGrammar()->wrap($in->qualifyColumn($column))." like ? escape '!'", [$term], $boolean);
                        // «16gb» is written «16 GB» in a value: a value is also compared without its spaces.
                        $value = fn (Builder $attribute): Builder => $attribute->where(fn (Builder $either): Builder => $has($either, 'value')
                            ->orWhereRaw("replace(normalized_value, ' ', '') like ? escape '!'", [$tight]));
                        $fallback->where(fn (Builder $text): Builder => $has($has($has($text, 'sku'), 'mpn', 'or'), 'gtin', 'or')
                            ->orWhereHas('attributes', $value)
                            ->orWhereHas('product', fn (Builder $product): Builder => $product
                                ->where(fn (Builder $fields): Builder => $has($has($fields, 'title'), 'model', 'or')
                                    ->orWhereHas('brand', fn (Builder $brand): Builder => $has($brand, 'name'))
                                    ->orWhereHas('category', fn (Builder $category): Builder => $category->where(fn (Builder $name): Builder => $has($name, 'name')
                                        ->orWhereHas('translations', fn (Builder $translation): Builder => $has($translation, 'name'))))
                                    ->orWhereHas('attributes', fn (Builder $attribute): Builder => $value($attribute->whereNull('product_variant_id'))))));
                    }
                });
        });
    }
}
