<?php

namespace App\Services\Catalog;

use App\Filament\Support\LocalizedName;
use App\Models\AttributeValue;
use App\Models\Product;
use App\Models\StockUnit;
use App\Services\Support\SqliteUnicode;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * One way to find a product by words, for every place of the admin that looks for one (decision
 * of 2026-12-02): the list of products, the search above every page, the picker of the showcase.
 * Each of them used to look at its own set of fields, so the same words found different products.
 *
 * Every word typed must name the product somewhere, in any order: in its name or model, its
 * brand, its category (in any language the category is named in), a code of one of its
 * configurations, the number or the serial number of one of its items in stock, or a value of
 * one of its characteristics («ryzen», «16gb», «oled»). The description is prose and is not
 * looked at (decision of 2026-11-30).
 *
 * A product found by something the list does not show beside its name says by what: see reasons().
 */
final class ProductSearch
{
    /** As many words as a person types; a pasted paragraph is cut. */
    private const int WORDS = 8;

    /**
     * The words of what was typed, each once, in the order typed.
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        $words = preg_split('/[\s\x{3164}\x{1160}]+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_slice(array_values(array_unique($words)), 0, self::WORDS);
    }

    /**
     * Narrows a query of products to those every word names.
     *
     * @param  Builder<Product>  $products
     * @return Builder<Product>
     */
    public function apply(Builder $products, string $text): Builder
    {
        foreach (self::words($text) as $word) {
            $has = self::has($word);
            // «16gb» is written «16 GB» in a value: a value is also compared without its spaces. The written
            // value too: an answer's cell is «yes» (decision of 2026-12-14), and «xmp3.0» is read in «Yes, XMP 3.0».
            $tight = self::has(str_replace(' ', '', $word));
            $value = fn (Builder $values): Builder => $values->where(fn (Builder $either): Builder => $has($either, 'value')
                ->orWhereRaw("replace(normalized_value, ' ', '') like ? escape '!'", [$tight(null)])
                ->orWhereRaw("replace(value, ' ', '') like ? escape '!'", [$tight(null)]));

            // The cheap looks first: most words are in the name, and the rest is then not asked.
            $products->where(fn (Builder $named): Builder => $has($has($named, 'products.title'), 'products.model', 'or')
                ->orWhereHas('brand', fn (Builder $brand): Builder => $has($brand, 'name'))
                ->orWhereHas('category', fn (Builder $category): Builder => $category->where(fn (Builder $name): Builder => $has($name, 'name')
                    ->orWhereHas('translations', fn (Builder $translation): Builder => $has($translation, 'name'))))
                ->orWhereHas('variants', fn (Builder $variant): Builder => $variant->where(fn (Builder $any): Builder => $has($has($has($any, 'sku'), 'mpn', 'or'), 'gtin', 'or')
                    ->orWhereHas('stockUnits', fn (Builder $unit): Builder => $unit->where(fn (Builder $number): Builder => $has($has($number, 'code'), 'serial_number', 'or')))
                    ->orWhereHas('attributes', $value)))
                ->orWhereHas('attributes', $value));
        }

        return $products;
    }

    /**
     * For products a search has found: what named each one, when it is not its name, model, brand
     * or category - those the reader sees or knows. A code of a configuration, an item in stock or
     * a characteristic is said in a short line, so a row is never there for no visible reason.
     *
     * @param  Collection<int, Product>  $products
     * @return array<int, string> product id => the line; products that need none are absent
     */
    public function reasons(Collection $products, string $text): array
    {
        $words = array_map(SqliteUnicode::fold(...), self::words($text));
        if ($words === [] || $products->isEmpty()) {
            return [];
        }
        $products->loadMissing(['brand:id,name', 'category.translations', 'variants:id,product_id,sku,mpn,gtin,is_default']);
        $variantIds = $products->flatMap(fn (Product $product) => $product->variants->pluck('id'))->all();
        $units = StockUnit::query()->whereIn('product_variant_id', $variantIds)->get(['product_variant_id', 'code', 'serial_number'])->toBase()->groupBy('product_variant_id');
        $values = AttributeValue::query()->with('definition')
            ->where(fn (Builder $owner): Builder => $owner->whereIn('product_id', $products->modelKeys())->orWhereIn('product_variant_id', $variantIds))
            ->get(['id', 'attribute_definition_id', 'product_id', 'product_variant_id', 'value', 'normalized_value']);

        $reasons = [];
        foreach ($products as $product) {
            $own = $product->variants->pluck('id')->all();
            $seen = SqliteUnicode::fold(implode(' ', array_filter([
                $product->title, $product->model, $product->brand?->name, $product->category?->name,
                ...($product->category?->translations->pluck('name')->all() ?? []),
                $product->variants->firstWhere('is_default', true)?->sku,
            ])));
            $lines = [];
            foreach ($words as $word) {
                if (str_contains($seen, $word)) {
                    continue;
                }
                $lines[] = $this->codeNaming($product, $word)
                    ?? $this->unitNaming($units->only($own)->flatten(1), $word)
                    ?? $this->valueNaming($values->filter(fn (AttributeValue $value): bool => $value->product_id === $product->id || in_array($value->product_variant_id, $own, true)), $word);
            }
            if (($lines = array_values(array_unique(array_filter($lines)))) !== []) {
                $reasons[$product->id] = implode(' · ', array_slice($lines, 0, 3));
            }
        }

        return $reasons;
    }

    private function codeNaming(Product $product, string $word): ?string
    {
        foreach ($product->variants as $variant) {
            foreach (['sku' => 'SKU', 'mpn' => 'P/N', 'gtin' => 'EAN'] as $field => $name) {
                if (filled($variant->{$field}) && str_contains(SqliteUnicode::fold((string) $variant->{$field}), $word)) {
                    return $name.' '.$variant->{$field};
                }
            }
        }

        return null;
    }

    /** @param  iterable<StockUnit>  $units */
    private function unitNaming(iterable $units, string $word): ?string
    {
        foreach ($units as $unit) {
            if (filled($unit->serial_number) && str_contains(SqliteUnicode::fold((string) $unit->serial_number), $word)) {
                return __('Серийный номер').' '.$unit->serial_number.' ('.$unit->code.')';
            }
            if (str_contains(SqliteUnicode::fold((string) $unit->code), $word)) {
                return __('Единица :code', ['code' => $unit->code]);
            }
        }

        return null;
    }

    /** @param  iterable<AttributeValue>  $values */
    private function valueNaming(iterable $values, string $word): ?string
    {
        $tight = str_replace(' ', '', $word);
        foreach ($values as $value) {
            if (str_contains(SqliteUnicode::fold((string) $value->value), $word)
                || str_contains(str_replace(' ', '', SqliteUnicode::fold((string) $value->normalized_value)), $tight)
                || str_contains(str_replace(' ', '', SqliteUnicode::fold((string) $value->value)), $tight)) {
                return (LocalizedName::of($value->definition) ?? $value->definition?->label).': '.$value->value;
            }
        }

        return null;
    }

    /**
     * «The column holds the word», whatever signs the word is made of: «%» and «_» typed by a
     * person are signs, not wildcards. Called without a query it gives the pattern alone. Any
     * search by a typed word uses it, also one that looks for something other than a product.
     *
     * @return Closure(?Builder, string=, string=): (Builder|string)
     */
    public static function has(string $word): Closure
    {
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $word).'%';

        return fn (?Builder $query, string $column = '', string $boolean = 'and'): Builder|string => $query === null ? $pattern
            : $query->whereRaw($query->getQuery()->getGrammar()->wrap($query->qualifyColumn($column))." like ? escape '!'", [$pattern], $boolean);
    }
}
