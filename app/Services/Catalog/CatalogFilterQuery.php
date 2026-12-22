<?php

namespace App\Services\Catalog;

use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\ProductVariant;
use App\Services\Products\CatalogLocales;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

class CatalogFilterQuery
{
    /** The filters' key for the configurations the typed words were found in, once looked up. */
    public const FOUND = '_found_variants';

    /** The filters' key for the configurations carrying each ticked characteristic, once looked up. */
    public const FOUND_BY_ATTRIBUTE = '_found_by_attribute';

    /** The filters' key for the colours, as written, that stand under the ticked ones, once looked up. */
    public const COLOURS = '_colours_as_written';

    /**
     * The same filters with their slow parts already looked up (decision of 2026-12-05): the
     * configurations the typed words name and those carrying each ticked characteristic, as
     * lists. A page of the catalog asks its filters once for the list and once more for every
     * section of the filters, each time reading the catalog's text and characteristics again: a
     * search or a ticked characteristic took one and a half to two seconds where the catalog
     * took a tenth. Looked up once, each count reads the lists. A section counting its own
     * values drops its own characteristic from the filters, and with it its list. The filters
     * keep the words and the values for the page and its address; the lists are for queries only
     * and never leave the server.
     */
    public function withLookups(array $filters): array
    {
        $ids = fn (Builder $variants): array => $variants->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        if (filled($filters['search'] ?? null) && ! isset($filters[self::FOUND])) {
            $found = ProductVariant::query();
            $this->variantSearch($found, $filters['search']);
            $filters[self::FOUND] = $ids($found);
        }
        if (! empty($filters['colors']) && ! isset($filters[self::COLOURS])) {
            $filters[self::COLOURS] = PlainColour::under($filters['colors']);
        }
        foreach ($filters['attributes'] ?? [] as $key => $values) {
            if (is_array($values) && $values !== [] && ! isset($filters[self::FOUND_BY_ATTRIBUTE][$key])) {
                $carrying = ProductVariant::query();
                $this->attributes($carrying, [$key => $values]);
                $filters[self::FOUND_BY_ATTRIBUTE][$key] = $ids($carrying);
            }
        }

        return $filters;
    }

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

    /**
     * The configurations the storefront offers (`ProductVariant::scopeOffered()`) that match the filters. The cards, the
     * sorting by price and the counts of the filters read them; the admin does not, and keeps seeing every configuration.
     */
    public function variants(Builder $query, array $filters): void
    {
        $query->offered()
            // A ticked colour is a plain one: every colour written in the maker's words that stands under it (PlainColour).
            ->when($filters['colors'] ?? null, fn (Builder $query, array $values) => $query
                ->whereIn('color', $filters[self::COLOURS] ?? PlainColour::under($values)))
            ->when($filters['stock'] ?? null, fn (Builder $query, array $values) => $query->whereIn('stock_status', $values))
            ->when($filters['condition'] ?? null, fn (Builder $query, array $values) => $query->whereIn('condition', $values))
            ->when(isset($filters['min_price']), fn (Builder $query) => $query->where('price', '>=', $filters['min_price']))
            ->when(isset($filters['max_price']), fn (Builder $query) => $query->where('price', '<=', $filters['max_price']));

        if (isset($filters[self::FOUND])) {
            $query->whereIntegerInRaw($query->qualifyColumn('id'), $filters[self::FOUND]);
        } elseif (filled($filters['search'] ?? null)) {
            $this->variantSearch($query, $filters['search']);
        }
        $looked = $filters[self::FOUND_BY_ATTRIBUTE] ?? [];
        foreach ($filters['attributes'] ?? [] as $key => $values) {
            if (isset($looked[$key])) {
                $query->whereIntegerInRaw($query->qualifyColumn('id'), $looked[$key]);
            } else {
                $this->attributes($query, [$key => $values]);
            }
        }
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
     * configuration, in the product's name or model, its brand or its category in any language,
     * or in a value of a characteristic its card shows first. The description is prose that names
     * everything around the product, and is not looked at.
     *
     * A characteristic counts only when the card shows it first (decision of 2026-12-02, later the
     * same day): those say what the product is - the capacity and the type of a memory module,
     * the processor of a laptop. Every other one says what the product works with, and a
     * processor came up for «ddr3» because it supports that memory. A product whose card has not
     * been chosen yet is read by all its characteristics, so it can be found meanwhile.
     *
     * The whole text typed as an exact code of a configuration finds that configuration alone.
     *
     * The name counts in every language the catalog is translated into (decision of 2026-12-05):
     * a buyer reads «Stolní procesor Intel Core i7» on the card and types what they read, while the
     * stored name is the one the bot wrote. Only the name is read there, not the description.
     */
    private function variantSearch(Builder $query, string $search): void
    {
        $exact = mb_strtolower(trim($search));
        $words = ProductSearch::words($search);
        $titles = array_map(fn (string $locale): string => "translations->{$locale}->title", array_keys(CatalogLocales::contentTranslations()));
        $query->where(function (Builder $match) use ($exact, $words, $titles): void {
            $match->where(fn (Builder $identifier) => $identifier
                ->whereRaw('LOWER(sku) = ?', [$exact])->orWhereRaw('LOWER(mpn) = ?', [$exact])
                ->orWhereRaw('LOWER(gtin) = ?', [$exact]))
                ->orWhere(function (Builder $fallback) use ($exact, $words, $titles): void {
                    // An exact identifier of an active configuration with a price wins over generic product text. One
                    // without a price is no offer (decision of 2026-12-19), so its code must not hide the offers beside it;
                    // «priced» is written as `ProductVariant::scopePriced()` writes it.
                    $fallback->whereNotExists(fn (QueryBuilder $sibling) => $sibling
                        ->selectRaw('1')->from('product_variants as identifier_variants')
                        ->whereColumn('identifier_variants.product_id', 'product_variants.product_id')
                        ->where('identifier_variants.is_active', true)
                        ->where('identifier_variants.price', '>=', ProductVariant::LEAST_PRICE)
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
                        // «16gb» is written «16 GB» in a value: a value is also compared without its spaces. The
                        // written value too: an answer's cell is «yes», and «xmp3.0» is read in «Yes, XMP 3.0».
                        $value = fn (Builder $attribute): Builder => $this->shownOnCard($attribute)->where(fn (Builder $either): Builder => $has($either, 'value')
                            ->orWhereRaw("replace(normalized_value, ' ', '') like ? escape '!'", [$tight])
                            ->orWhereRaw("replace(value, ' ', '') like ? escape '!'", [$tight]));
                        // The name as translated, on the product and on the configuration (which may name itself).
                        $translated = function (Builder $in) use ($has, $titles): Builder {
                            foreach ($titles as $title) {
                                $has($in, $title, 'or');
                            }

                            return $in;
                        };
                        $fallback->where(fn (Builder $text): Builder => $translated($has($has($has($text, 'sku'), 'mpn', 'or'), 'gtin', 'or'))
                            ->orWhereHas('attributes', $value)
                            ->orWhereHas('product', fn (Builder $product): Builder => $product
                                ->where(fn (Builder $fields): Builder => $translated($has($has($fields, 'title'), 'model', 'or'))
                                    ->orWhereHas('brand', fn (Builder $brand): Builder => $has($brand, 'name'))
                                    ->orWhereHas('category', fn (Builder $category): Builder => $category->where(fn (Builder $name): Builder => $has($name, 'name')
                                        ->orWhereHas('translations', fn (Builder $translation): Builder => $has($translation, 'name'))))
                                    ->orWhereHas('attributes', fn (Builder $attribute): Builder => $value($attribute->whereNull('product_variant_id'))))));
                    }
                });
        });
    }

    /**
     * Values of the characteristics their product's card shows first (`card_attribute_keys`), and
     * every value of a product whose card names none. Asked of the value's own row, so it reads
     * the same for a characteristic of the product and for one of a configuration.
     *
     * @param  Builder<AttributeValue>  $values
     * @return Builder<AttributeValue>
     */
    private function shownOnCard(Builder $values): Builder
    {
        $quoted = $values->getConnection()->getDriverName() === 'sqlite'
            ? "'\"' || named.key || '\"'" : "concat('\"', named.key, '\"')";

        return $values->whereExists(fn (QueryBuilder $card) => $card->selectRaw('1')
            ->from('products as card')->join('attribute_definitions as named', 'named.id', '=', $values->qualifyColumn('attribute_definition_id'))
            ->where(fn (QueryBuilder $owner) => $owner
                ->whereColumn('card.id', $values->qualifyColumn('product_id'))
                ->orWhereIn('card.id', fn (QueryBuilder $variant) => $variant->select('owner.product_id')
                    ->from('product_variants as owner')->whereColumn('owner.id', $values->qualifyColumn('product_variant_id'))))
            ->where(fn (QueryBuilder $chosen) => $chosen
                ->whereNull('card.card_attribute_keys')->orWhereIn('card.card_attribute_keys', ['[]', 'null', ''])
                ->orWhereRaw("instr(card.card_attribute_keys, {$quoted}) > 0")));
    }
}
