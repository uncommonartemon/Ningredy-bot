<?php

namespace App\Services\Catalog;

use App\Filament\Support\LocalizedName;
use App\Models\AttributeValue;
use App\Models\Product;
use App\Models\StockUnit;
use App\Services\Products\CatalogLocales;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * One way to find a product by words, for every place of the admin that looks for one (decision
 * of 2026-12-02): the list of products, the search above every page, the picker of the showcase.
 * Each of them used to look at its own set of fields, so the same words found different products.
 *
 * Every word typed must name the product somewhere, in any order: in its name (in any language of the
 * catalog) or model, its brand, its category (in any language the category is named in), a code of
 * one of its configurations, the number or the serial number of one of its items in stock, or a value
 * of one of its characteristics («ryzen», «16gb», «oled»). The description is prose and is not
 * looked at (decision of 2026-11-30). What is the same word however it is typed is `SearchWord`'s
 * answer (decision of 2026-12-22), here, on the storefront and in the admin's dictionaries.
 *
 * A product found by something the list does not show beside its name says by what: see reasons().
 */
final class ProductSearch
{
    /** The codes of a configuration. */
    public const array CODES = ['sku', 'mpn', 'gtin'];

    /**
     * Narrows a query of products to those every word names.
     *
     * @param  Builder<Product>  $products
     * @return Builder<Product>
     */
    public function apply(Builder $products, string $text): Builder
    {
        foreach (SearchWord::of($text) as $word) {
            self::having($products, $word);
        }

        return $products;
    }

    /**
     * «Something names the product by this word.»
     *
     * @param  Builder<Product>  $products
     * @return Builder<Product>
     */
    public static function having(Builder $products, SearchWord $word): Builder
    {
        $value = fn (Builder $values): Builder => $word->in($values, 'value', 'normalized_value');

        // The cheap looks first: most words are in the name, and the rest is then not asked.
        return $products->where(fn (Builder $named): Builder => self::named($named, $word)
            ->orWhereHas('variants', fn (Builder $variant): Builder => $variant->where(fn (Builder $any): Builder => $any
                ->whereHas('attributes', $value)
                ->when($word->code, fn (Builder $code): Builder => $code->orWhere(fn (Builder $codes): Builder => $word->in($codes, ...self::CODES))
                    ->orWhereHas('stockUnits', fn (Builder $unit): Builder => $word->in($unit, 'code', 'serial_number')))))
            ->orWhereHas('attributes', $value));
    }

    /**
     * The names of a product: its title in every language of the catalog, its model, its brand and its category. The
     * category's address is one of its names: it is how the kind is called in short, «ram», «ssd», «cpu».
     *
     * @param  Builder<Product>  $products
     * @return Builder<Product>
     */
    public static function named(Builder $products, SearchWord $word): Builder
    {
        return $word->in($products, 'title', 'model', ...self::translatedTitles())
            ->orWhereHas('brand', fn (Builder $brand): Builder => $word->in($brand, 'name'))
            ->orWhereHas('category', fn (Builder $category): Builder => $category->where(fn (Builder $name): Builder => $word->in($name, 'name', 'slug')
                ->orWhereHas('translations', fn (Builder $translation): Builder => $word->in($translation, 'name'))));
    }

    /** @return list<string> the title in each language cards are translated into, a product's or a configuration's own */
    public static function translatedTitles(): array
    {
        return array_map(fn (string $locale): string => "translations->{$locale}->title", array_keys(CatalogLocales::contentTranslations()));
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
        $words = SearchWord::of($text);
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
            $seen = collect([$product->title, $product->model, $product->brand?->name, $product->category?->name, $product->category?->slug,
                ...($product->category?->translations->pluck('name')->all() ?? []), $product->variants->firstWhere('is_default', true)?->sku]);
            $lines = [];
            foreach ($words as $word) {
                if ($seen->contains(fn (?string $name): bool => $word->matches($name))) {
                    continue;
                }
                $lines[] = $this->titleNaming($product, $word)
                    ?? $this->codeNaming($product, $word)
                    ?? $this->unitNaming($units->only($own)->flatten(1), $word)
                    ?? $this->valueNaming($values->filter(fn (AttributeValue $value): bool => $value->product_id === $product->id || in_array($value->product_variant_id, $own, true)), $word);
            }
            if (($lines = array_values(array_unique(array_filter($lines)))) !== []) {
                $reasons[$product->id] = implode(' · ', array_slice($lines, 0, 3));
            }
        }

        return $reasons;
    }

    private function titleNaming(Product $product, SearchWord $word): ?string
    {
        $title = collect((array) $product->translations)->pluck('title')->first(fn (mixed $title): bool => is_string($title) && $word->matches($title));

        return $title === null ? null : __('Название').': '.$title;
    }

    private function codeNaming(Product $product, SearchWord $word): ?string
    {
        foreach ($word->code ? $product->variants : [] as $variant) {
            foreach (['sku' => 'SKU', 'mpn' => 'P/N', 'gtin' => 'EAN'] as $field => $name) {
                if ($word->matches($variant->{$field})) {
                    return $name.' '.$variant->{$field};
                }
            }
        }

        return null;
    }

    /** @param  iterable<StockUnit>  $units */
    private function unitNaming(iterable $units, SearchWord $word): ?string
    {
        foreach ($word->code ? $units : [] as $unit) {
            if ($word->matches($unit->serial_number)) {
                return __('Серийный номер').' '.$unit->serial_number.' ('.$unit->code.')';
            }
            if ($word->matches($unit->code)) {
                return __('Единица :code', ['code' => $unit->code]);
            }
        }

        return null;
    }

    /** @param  iterable<AttributeValue>  $values */
    private function valueNaming(iterable $values, SearchWord $word): ?string
    {
        foreach ($values as $value) {
            if ($word->matches($value->value) || $word->matches($value->normalized_value)) {
                return (LocalizedName::of($value->definition) ?? $value->definition?->label).': '.$value->value;
            }
        }

        return null;
    }

    /**
     * «The column holds the word», whatever signs the word is made of: «%» and «_» typed by a
     * person are signs, not wildcards. For a search of something other than a product: a cart, its customer.
     *
     * @return Closure(Builder, string, string=): Builder
     */
    public static function has(string $word): Closure
    {
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $word).'%';

        return fn (Builder $query, string $column, string $boolean = 'and'): Builder => $query->whereRaw($query->getQuery()->getGrammar()->wrap($query->qualifyColumn($column))." like ? escape '!'", [$pattern], $boolean);
    }
}
