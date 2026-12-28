<?php

namespace App\Services\Catalog;

use App\Models\AttributeDefinition;
use App\Models\AttributeGroup;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Products\CatalogLocales;
use App\Services\Products\ProductCondition;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CatalogFacetBuilder
{
    /**
     * The filters kept in columns of a product or a configuration, in the order of the panel.
     * The leading ones stand above the characteristics: who made it, whether it can be had and
     * in what state is asked of any product. The others stand below them: what the products of
     * a category differ in (capacity, memory type, screen) is chosen before the colour, the
     * coarse type the category has already told, and the country of the brand. A list of states
     * is offered in the order of their meaning, not of the alphabet.
     */
    private const array COLUMNS = [
        'brands' => ['label' => 'Бренд', 'leading' => true],
        'stock' => ['label' => 'Наличие', 'leading' => true, 'order' => ['in_stock', 'preorder', 'out_of_stock', 'unknown']],
        'condition' => ['label' => 'Состояние', 'leading' => true, 'order' => ProductCondition::VALUES],
        'colors' => ['label' => 'Цвет', 'leading' => false],
        'types' => ['label' => 'Тип', 'leading' => false],
        'countries' => ['label' => 'Страна бренда', 'leading' => false],
    ];

    /**
     * Characteristics that repeat a column filter (decision of 2026-12-02): the brand, the state
     * and the colour are kept in columns of their own and filtered there. A card may also carry
     * the same fact as a characteristic, and the panel then had «Brand», «State» and «Colour»
     * twice, the second time with other spellings and other counts. The column's filter is the one.
     * Which characteristics these are is `RepeatedColumns`' list, which also keeps them off cards.
     */
    private const array REPEATING_A_COLUMN = RepeatedColumns::KEYS;

    /** As much of the typed text as the search reads; the field of the page takes no more. */
    public const int SEARCH_LENGTH = 120;

    private ?CategoryWays $ways = null;

    private ?Collection $attributeRows = null;

    /** @var array<string, non-empty-list<string>>|null colours as written => the rows of the filter they stand under */
    private ?array $colours = null;

    public function __construct(private readonly CatalogFilterQuery $query) {}

    public function reset(): void
    {
        $this->ways = null;
        $this->attributeRows = null;
        $this->colours = null;
    }

    public function normalize(array $filters): array
    {
        $filters['search'] = trim(mb_substr(trim($filters['search'] ?? ''), 0, self::SEARCH_LENGTH));
        if (isset($filters['min_price'], $filters['max_price']) && (float) $filters['min_price'] > (float) $filters['max_price']) {
            [$filters['min_price'], $filters['max_price']] = [$filters['max_price'], $filters['min_price']];
        }
        $rows = $this->scopedAttributes($filters['category'] ?? '');
        $allowed = $rows->pluck('key')->flip();
        $definitions = $rows->keyBy('key');
        // An address made before «Да», «Нет», numbers and texts with a note were one row each still names «no (unbuffered)»,
        // «16 gb ddr5» or «rdimm (registered)»: it ticks «Нет», «16 GB» and «RDIMM» (`FilterCell`).
        $filters['attributes'] = collect($filters['attributes'] ?? [])
            ->filter(fn ($values, $key) => $allowed->has($key) && is_array($values) && $values !== [])
            ->map(fn (array $values, int|string $key) => array_values(array_unique(array_map(fn (mixed $value): mixed => is_string($value)
                ? FilterCell::of($value, $definitions[$key]->data_type, $definitions[$key]->default_unit) : $value, $values))))
            ->all();
        // «Luna Grey» of an address made before the colours were plain ones ticks «Gray».
        if (! empty($filters['colors'])) {
            $filters['colors'] = array_values(array_unique(array_merge(...array_map(fn (mixed $value): array => PlainColour::rows((string) $value),
                array_values((array) $filters['colors'])))));
        }

        return $filters;
    }

    public function build(array $filters, int $total): array
    {
        $category = $filters['category'] ?? '';
        $chosen = $this->ways()->find($category);
        // The category is the page, not a filter: the path to it and the kinds under it are links.
        // With words typed, the tiles say where the words were found (decision of 2026-12-02):
        // each counts what the search finds in it, and one tile alone still says where that is.
        $search = (string) ($filters['search'] ?? '');
        // The words and the ticked characteristics are looked up once; every count below reads what they found.
        $filters = $this->query->withLookups($filters);
        $tiles = $search === '' ? $this->ways()->choice($chosen) : $this->ways()->counting($this->products(Arr::only($filters, ['search', CatalogFilterQuery::FOUND]))
            ->selectRaw('products.category_id, COUNT(*) as products')->groupBy('products.category_id')->toBase()->pluck('products', 'category_id')
            ->map(fn (mixed $count): int => (int) $count))->narrowing($chosen);
        $categoryProducts = $this->products($this->normalize(['category' => $category]))->count();
        // A ticked filter stays where it can be unticked, whatever the rule says of it.
        $offered = fn (array $ticked, Collection $rows, int $carriers, bool $ofTheKind = true): bool => $ticked !== []
            || ($ofTheKind && FilterableAttributes::useful($rows, $carriers, $categoryProducts));
        // The characteristics of the page's kind of goods (decision of 2026-12-17): asked of every visible
        // product under the category, so a section does not come and go with the words or the other filters.
        $kind = FilterableAttributes::ofKinds($this->ways()->holding($chosen));
        $form = collect($kind ?? [])->flip();

        $columns = collect(self::COLUMNS)->map(function (array $column, string $key) use ($filters, $total, $category, $categoryProducts): ?array {
            // What the category holds, whatever else is ticked: a section does not come and go with the other filters.
            $choices = DB::query()->fromSub($this->optionRows($key, ['category' => $category]), 'choices');
            $values = (clone $choices)->select('value')->distinct()->orderBy('value')->pluck('value')
                ->map(fn ($value): string => (string) $value);
            $rows = $values->map(fn (string $value): object => (object) ['normalized_value' => $value]);
            $carriers = (clone $choices)->distinct()->count('product_id');
            // Lists the shop keeps itself: brands, states, plain colours. The colours no word of which is known are free
            // text: a dozen of them, each on a product of its own, list the products again. A ticked section stays.
            $free = $rows->filter(fn (object $row): bool => $key === 'colors' && PlainColour::option($row->normalized_value) === null);
            if (($filters[$key] ?? []) === [] && (! FilterableAttributes::narrows($rows, $carriers, $categoryProducts)
                || FilterableAttributes::namesSingleProducts($free, $carriers))) {
                return null;
            }
            // A brand's country and a colour that names no plain one are words typed for a brand or a card: each option
            // carries its translations, as a characteristic's options do.
            $translations = $this->columnTranslations($key);
            $options = $this->columnOrder($values, $key === 'colors' ? PlainColour::order() : $column['order'] ?? [])
                ->map(fn (string $value): array => self::plain($key, $value)
                    ?? ['label' => $value, 'value' => $value, 'translations' => $translations[$value] ?? []]);

            return ['key' => $key, 'label' => $column['label'], 'leading' => $column['leading'],
                'options' => $this->counts($key, $options, $filters, $total)];
        })->filter(fn (?array $facet): bool => $facet !== null && $facet['options']->isNotEmpty())->values();

        $attributeRows = $this->scopedAttributes($category);
        $groups = AttributeGroup::query()->whereIn('id', $attributeRows->pluck('attribute_group_id')->filter()->unique())->get()->keyBy('id');
        $keys = $attributeRows->pluck('key')->unique()->values();
        // The storefront names a filter and its options in the visitor's language,
        // as the product page does; only the definition's own label was sent before.
        $labelTranslations = AttributeDefinition::query()->whereIn('key', $keys)->pluck('translations', 'key');
        $valueTranslations = $this->valueTranslations($keys);
        $productsWith = $this->productsPerAttribute($category);
        // A filter carried by one laptop in forty narrows almost nothing; the
        // catalog page then lists dozens of such sections.
        $attributes = $this->inFormOrder(AttributePresentation::sort($attributeRows->groupBy('key')
            ->filter(fn (Collection $rows, string $key): bool => $offered($filters['attributes'][$key] ?? [], $rows, $productsWith[$key] ?? 0,
                $kind === null || $form->has($key)))
            ->map(function (Collection $rows, string $key) use ($filters, $total, $groups, $labelTranslations, $valueTranslations, $form): array {
                // «Да» and «Нет» are named by their words in every language and a number by its cell as each language
                // writes it (decision of 2026-12-17), never by the first row's translation: that one may carry its card's
                // note. In any other value the numbers are written as the visitor's language writes them.
                $own = $rows->first()->default_unit;
                $options = $this->optionOrder($rows)
                    ->map(fn (object $row): array => ['label' => $row->option_label, 'value' => (string) $row->normalized_value,
                        'translations' => match (true) {
                            ($answer = YesNo::ofKey($row->normalized_value)) !== null => YesNo::translations($answer),
                            $row->number !== null => Measure::labels((string) $row->normalized_value, $own),
                            default => LocalNumbers::flat($valueTranslations[$key][(string) $row->normalized_value] ?? null, $row->option_label),
                        }])->values();

                return [
                    'key' => $key, 'label' => $rows->first()->label,
                    'label_translations' => $labelTranslations[$key] ?? [],
                    'sort_order' => (int) $rows->first()->sort_order,
                    'group' => AttributePresentation::group($groups->get($rows->first()->attribute_group_id)),
                    'in_form' => $form->has($key),
                    'options' => $this->counts($key, $options, $filters, $total, true),
                ];
            })), $form);

        $priceFilters = $filters;
        unset($priceFilters['min_price'], $priceFilters['max_price']);
        // Every offer has a price (decision of 2026-12-19): the range is read from the offers alone.
        $price = $this->variants($priceFilters)
            ->selectRaw('MIN(price) as min_price, MAX(price) as max_price, MIN(currency) as min_currency, MAX(currency) as max_currency')->first();

        return [
            'trail' => $chosen === null ? [] : $this->ways()->trail($chosen)->map(fn (Category $step): array => CategoryWays::name($step))->values()->all(),
            // One tile is no choice: the strip is left out rather than offering the only way on.
            'tiles' => $search === '' && $tiles->count() < 2 ? [] : $tiles->map(fn (array $entry): array => [
                ...CategoryWays::name($entry['category']),
                'count' => $entry['count'],
                'icons' => $this->ways()->icons($entry['category']),
            ])->values()->all(),
            'columns' => $columns, 'attributes' => $attributes,
            'price' => [
                'min' => $price?->min_price !== null ? (float) $price->min_price : null,
                'max' => $price?->max_price !== null ? (float) $price->max_price : null,
                'currency' => $price?->min_currency === $price?->max_currency ? $price?->min_currency : null,
            ],
        ];
    }

    /** @return array<string, int> distinct visible products carrying each filterable attribute */
    private function productsPerAttribute(string $category): array
    {
        return $this->carried(categories: $category === '' ? null : $this->treeIds($category))
            ->join('attribute_definitions', 'attribute_definitions.id', '=', 'carried.attribute_definition_id')
            ->groupBy('attribute_definitions.key')
            ->selectRaw('attribute_definitions.key as attribute_key, COUNT(DISTINCT carried.product_id) as products')
            ->pluck('products', 'attribute_key')->map(fn ($count): int => (int) $count)->all();
    }

    /**
     * Each language from the first value that has it. The first value's whole map was taken
     * before, and a value translated into one language only (an older card) hid the other
     * language every later card of that value had.
     *
     * A row is named without the note of a card (decision of 2026-12-27): first by the values written without one, then
     * by a translation whose own note can be left out. One that put the note among its words («64bitový Windows 11
     * Home») names no row.
     *
     * @return array<string, array<string, array<string, string>>> key => normalized value => locale => text
     */
    private function valueTranslations(Collection $keys): array
    {
        $translations = $noted = [];
        DB::table('attribute_values')
            ->join('attribute_definitions', 'attribute_definitions.id', '=', 'attribute_values.attribute_definition_id')
            ->whereIn('attribute_definitions.key', $keys)->whereNotNull('attribute_values.translations')
            ->orderBy('attribute_values.id')
            ->get(['attribute_definitions.key', 'attribute_definitions.data_type', 'attribute_values.normalized_value', 'attribute_values.value', 'attribute_values.translations'])
            ->each(function (object $row) use (&$translations, &$noted): void {
                $hasNote = FilterCell::note((string) $row->value, $row->data_type) !== null;
                foreach ((array) json_decode((string) $row->translations, true) as $locale => $text) {
                    if (! is_string($text) || trim($text) === '') {
                        continue;
                    }
                    if (! $hasNote) {
                        $translations[$row->key][(string) $row->normalized_value][$locale] ??= $text;
                    } elseif (TextValue::note($text) !== null) {
                        $noted[$row->key][(string) $row->normalized_value][$locale] ??= TextValue::bare($text);
                    }
                }
            });
        foreach ($noted as $key => $cells) {
            foreach ($cells as $cell => $texts) {
                $translations[$key][$cell] = [...$texts, ...($translations[$key][$cell] ?? [])];
            }
        }

        return $translations;
    }

    /** @return array<string, array<string, string>> value => locale => text, for the colour and the brand's country */
    private function columnTranslations(string $key): array
    {
        $rows = match ($key) {
            // A configuration keeps its colour's translation among its own texts.
            'colors' => DB::table('product_variants')->whereNotNull('color')->whereNotNull('translations')->orderBy('id')
                ->get(['color as value', 'translations'])
                ->map(fn (object $row): array => [(string) $row->value, collect((array) json_decode((string) $row->translations, true))
                    ->map(fn (mixed $texts): mixed => is_array($texts) ? ($texts['color'] ?? null) : null)->all()]),
            'countries' => DB::table('brands')->whereNotNull('country')->whereNotNull('country_translations')->orderBy('id')
                ->get(['country as value', 'country_translations as translations'])
                ->map(fn (object $row): array => [(string) $row->value, (array) json_decode((string) $row->translations, true)]),
            default => collect(),
        };
        $translations = [];
        foreach ($rows as [$value, $byLocale]) {
            foreach ($byLocale as $locale => $text) {
                if (is_string($text) && trim($text) !== '') {
                    $translations[$value][$locale] ??= $text;
                }
            }
        }

        return $translations;
    }

    private function ways(): CategoryWays
    {
        return $this->ways ??= CategoryWays::read();
    }

    /**
     * The kind's own parameters lead in the order its form gives them; what else stands in the panel
     * - a characteristic ticked outside the form, or any of a kind without a form - follows in the
     * shop's usual order.
     *
     * @param  Collection<int, array<string, mixed>>  $attributes  in the usual order
     * @param  Collection<string, int>  $form
     */
    private function inFormOrder(Collection $attributes, Collection $form): Collection
    {
        [$named, $others] = $attributes->partition(fn (array $attribute): bool => $form->has($attribute['key']));

        return $named->sortBy(fn (array $attribute): int => $form[$attribute['key']])->concat($others)->values();
    }

    /**
     * Options in the order a person reads them: «Да» and «Нет» first, in that order; then by size when
     * the characteristic is a number (8 GB before 16 GB), otherwise by name with its numbers read as
     * numbers (Gen 9 before Gen 10).
     *
     * @param  Collection<int, object>  $rows  rows of one characteristic
     * @return Collection<int, object> one row per value
     */
    private function optionOrder(Collection $rows): Collection
    {
        $numeric = $rows->first()->data_type === 'number';

        return $rows->groupBy(fn (object $row): string => (string) $row->normalized_value)
            ->map(function (Collection $same) use ($numeric): object {
                $numbers = $numeric ? $same->pluck('numeric_value')->filter(fn ($number): bool => $number !== null) : collect();

                return (object) ['normalized_value' => $same->first()->normalized_value, 'option_label' => (string) $same->first()->option_label,
                    'number' => $numbers->isEmpty() ? null : (float) $numbers->min()];
            })
            ->sort(fn (object $left, object $right): int => YesNo::place($left->normalized_value) <=> YesNo::place($right->normalized_value) ?: match (true) {
                $left->number !== null && $right->number !== null && $left->number !== $right->number => $left->number <=> $right->number,
                ($left->number === null) !== ($right->number === null) => $left->number === null ? 1 : -1,
                default => self::natural($left->option_label, $right->option_label)
                    ?: strcmp((string) $left->normalized_value, (string) $right->normalized_value),
            })->values();
    }

    /**
     * A column's values: a list of states in the order of their meaning, anything else by name.
     *
     * @param  Collection<int, string>  $values
     * @param  list<string>  $order
     * @return Collection<int, string>
     */
    private function columnOrder(Collection $values, array $order): Collection
    {
        $place = array_flip($order);

        return $values->sort(fn (string $left, string $right): int => ($place[$left] ?? PHP_INT_MAX) <=> ($place[$right] ?? PHP_INT_MAX)
            ?: self::natural($left, $right))->values();
    }

    private static function natural(string $left, string $right): int
    {
        return strnatcmp(mb_strtolower($left), mb_strtolower($right));
    }

    private function scopedAttributes(string $category): Collection
    {
        $rows = $this->attributeRows ??= $this->carried()
            ->join('attribute_definitions', 'attribute_definitions.id', '=', 'carried.attribute_definition_id')
            ->select(['carried.category_id', 'attribute_definitions.key', 'attribute_definitions.label', 'attribute_definitions.data_type',
                'attribute_definitions.default_unit', 'attribute_definitions.sort_order', 'attribute_definitions.attribute_group_id',
                'carried.normalized_value'])
            ->selectRaw('MIN(carried.value) as option_label, MIN(carried.numeric_value) as numeric_value')
            ->groupBy('carried.category_id', 'attribute_definitions.key', 'attribute_definitions.label', 'attribute_definitions.data_type',
                'attribute_definitions.default_unit', 'attribute_definitions.sort_order', 'attribute_definitions.attribute_group_id',
                'carried.normalized_value')
            ->orderBy('attribute_definitions.sort_order')->orderBy('attribute_definitions.key')->get()
            // An answer's row is named by its word, a number's by its cell and a text's without its note, never by the first
            // spelling found: «Yes; five RGB zones» would name «Да» after one card's note and read as a sentence to the rule
            // of what is worth a filter, «16 GB DDR5 (2 × 8 GB)» would name every card's «16 GB».
            ->each(function (object $row): void {
                if (($answer = YesNo::ofKey($row->normalized_value)) !== null) {
                    $row->option_label = YesNo::word($answer, CatalogLocales::CONTENT_SOURCE);
                } elseif ($row->data_type === 'number' && $row->numeric_value !== null) {
                    $row->option_label = Measure::label((string) $row->normalized_value, CatalogLocales::CONTENT_SOURCE, $row->default_unit);
                } else {
                    // Its numbers as English writes them, «5000 mAh»: this is the English name of the row.
                    $label = FilterCell::bare((string) $row->option_label, $row->data_type);
                    $row->option_label = LocalNumbers::in($label, $label, CatalogLocales::CONTENT_SOURCE);
                }
            });
        if ($category === '') {
            return $rows;
        }

        return $rows->whereIn('category_id', $this->treeIds($category));
    }

    /**
     * The category and the active kinds under it, by slug; unknown slugs scope to nothing.
     *
     * @return list<int>
     */
    private function treeIds(string $slug): array
    {
        $root = $this->ways()->find($slug);

        return $root === null ? [] : $this->ways()->treeIds($root);
    }

    /**
     * What the offers the storefront shows carry: a line for every offer and characteristic - the offer's own value, or its
     * product's where it has none. A hidden sold-out offer brings no option of its own.
     *
     * Two plain joins (decision of 2026-12-22). One that asked for «its own or its product's» at once was no equality a
     * database finds by an index: for every offer of a kind it went through the values of the whole shop, and the page of
     * the kind grew slower as the square of the catalog.
     *
     * @param  string|null  $key  this characteristic only
     * @param  list<int>|null  $categories  the products of these categories only
     */
    private function carried(?string $key = null, ?array $categories = null): QueryBuilder
    {
        $lines = fn (string $of, string $by): QueryBuilder => DB::table('attribute_values')
            ->join('product_variants', 'product_variants.'.$of, '=', 'attribute_values.'.$by)
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->whereIn('attribute_values.attribute_definition_id', AttributeDefinition::query()->where('is_filterable', true)
                ->whereNotIn('key', self::REPEATING_A_COLUMN)->when($key !== null, fn (Builder $one): Builder => $one->where('key', $key))->select('id'))
            ->whereIn('product_variants.id', ProductVariant::query()->offered()->select('id'))
            ->whereIn('products.id', Product::query()->visibleInCatalog()->select('id'))
            ->when($categories !== null, fn (QueryBuilder $query) => $query->whereIn('products.category_id', $categories))
            ->whereNotNull('attribute_values.normalized_value')->where('attribute_values.normalized_value', '!=', '')
            ->select(['products.category_id', 'product_variants.product_id', 'product_variants.id as variant_id', 'attribute_values.attribute_definition_id',
                'attribute_values.normalized_value', 'attribute_values.value', 'attribute_values.numeric_value']);
        $inherited = $lines('product_id', 'product_id')->whereNull('attribute_values.product_variant_id')
            ->whereNotExists(fn (QueryBuilder $override) => $override
                ->selectRaw('1')->from('attribute_values as variant_override')
                ->whereColumn('variant_override.product_variant_id', 'product_variants.id')
                ->whereColumn('variant_override.attribute_definition_id', 'attribute_values.attribute_definition_id'));

        return DB::query()->fromSub($lines('id', 'product_variant_id')->unionAll($inherited), 'carried');
    }

    private function products(array $filters): Builder
    {
        $products = Product::query()->visibleInCatalog();
        $this->query->products($products, $filters);

        return $products;
    }

    private function variants(array $filters): Builder
    {
        $variants = ProductVariant::query()->whereIn('product_id', $this->products($filters)->select('products.id'));
        $this->query->variants($variants, $filters);

        return $variants;
    }

    private function optionRows(string $key, array $filters, bool $attribute = false): QueryBuilder
    {
        if ($attribute) {
            return $this->carried($key)->whereIn('carried.variant_id', $this->variants($filters)->select('product_variants.id'))
                ->select(['carried.product_id', 'carried.normalized_value as value'])->distinct();
        }
        if ($key === 'colors') {
            return $this->variants($filters)->joinSub($this->colourRows(), 'colour_rows', 'colour_rows.written', '=', 'product_variants.color')
                ->select(['product_variants.product_id', 'colour_rows.colour as value'])->toBase();
        }
        if ($key === 'stock') {
            // What the site says of each offer, as the filter compares it (`CatalogFilterQuery::variants()`).
            return $this->variants($filters)->select('product_id')->selectRaw(ProductVariant::stockOnSiteSql().' as value')->toBase();
        }
        if ($key === 'condition') {
            return $this->variants($filters)->whereNotNull('condition')->where('condition', '!=', '')
                ->select(['product_id', 'condition as value'])->toBase();
        }
        $products = $this->products($filters);
        if (in_array($key, ['brands', 'countries'], true)) {
            $products->join('brands', 'brands.id', '=', 'products.brand_id');
            $column = $key === 'brands' ? 'brands.name' : 'brands.country';
        } else {
            $column = 'products.product_type';
        }

        return $products->whereNotNull($column)->where($column, '!=', '')
            ->select(['products.id as product_id', $column.' as value'])->toBase();
    }

    /**
     * The colours as written beside the rows of the filter they stand under (`PlainColour`), as a table to join: «White
     * and black» is two lines. Built in portions: a database takes no more than a few hundred united selects.
     */
    private function colourRows(): QueryBuilder
    {
        $this->colours ??= PlainColour::written();
        $lines = [];
        foreach ($this->colours as $written => $rows) {
            foreach ($rows as $row) {
                $lines[] = DB::query()->selectRaw('? as written, ? as colour', [(string) $written, $row]);
            }
        }
        $united = fn (array $queries): QueryBuilder => array_reduce(array_slice($queries, 1), fn (QueryBuilder $all, QueryBuilder $next): QueryBuilder => $all->unionAll($next), $queries[0]);
        // A shop without a colour still needs the two columns, and no line.
        $lines = $lines ?: [DB::query()->selectRaw("'' as written, '' as colour")];

        return $united(array_map(fn (array $portion): QueryBuilder => DB::query()->fromSub($united($portion), 'portion')->select(['written', 'colour']),
            array_chunk($lines, 200)));
    }

    /** @return array{label: string, value: string, translations: array<string, string>, dot: string}|null the option of a plain colour */
    private static function plain(string $key, string $value): ?array
    {
        return $key === 'colors' ? PlainColour::option($value) : null;
    }

    /**
     * Count the actual checkbox toggle, including OR within a group.
     * Aggregate by value in SQL; adding more options does not add more queries.
     */
    private function counts(string $key, Collection $options, array $filters, int $total, bool $attribute = false): Collection
    {
        $selected = array_values(array_unique($attribute ? ($filters['attributes'][$key] ?? []) : ($filters[$key] ?? [])));
        foreach ($selected as $value) {
            if (! $options->contains(fn (array $option) => $option['value'] === $value)) {
                $options->push(self::plain($key, (string) $value) ?? ['label' => $value, 'value' => $value]);
            }
        }
        if ($options->isEmpty()) {
            return $options;
        }
        $baseFilters = $filters;
        if ($attribute) {
            unset($baseFilters['attributes'][$key]);
        } else {
            unset($baseFilters[$key]);
        }
        $rows = $this->optionRows($key, $baseFilters, $attribute);
        $distribution = DB::query()->fromSub(clone $rows, 'facet_rows')
            ->select('facet_rows.value')->selectRaw('COUNT(DISTINCT facet_rows.product_id) as matches')
            ->groupBy('facet_rows.value');
        if ($selected !== []) {
            $distribution->leftJoinSub($this->products($filters)->select('products.id'), 'current_matches',
                fn (JoinClause $join) => $join->on('current_matches.id', '=', 'facet_rows.product_id'))
                ->selectRaw('COUNT(DISTINCT current_matches.id) as overlap');
        }
        $distribution = $distribution->get()->keyBy('value');
        $withoutGroup = count($selected) === 1 ? $this->products($baseFilters)->count() : 0;
        $exclusive = collect();
        if (count($selected) > 1) {
            $onlyOneSelected = DB::query()->fromSub(clone $rows, 'selected_rows')
                ->whereIn('value', $selected)->select('product_id')->selectRaw('MIN(value) as value')
                ->groupBy('product_id')->havingRaw('COUNT(DISTINCT value) = 1');
            $exclusive = DB::query()->fromSub($onlyOneSelected, 'exclusive_rows')
                ->select('value')->selectRaw('COUNT(*) as matches')->groupBy('value')->get()->keyBy('value');
        }

        return $options->map(function (array $option) use ($selected, $distribution, $withoutGroup, $exclusive, $total): array {
            $value = $option['value'];
            $stats = $distribution->get($value);
            if (in_array($value, $selected, true)) {
                $count = count($selected) === 1 ? $withoutGroup : $total - (int) ($exclusive->get($value)?->matches ?? 0);
            } else {
                $count = (int) ($stats?->matches ?? 0);
                if ($selected !== []) {
                    $count += $total - (int) ($stats?->overlap ?? 0);
                }
            }

            return [...$option, 'count' => max(0, $count)];
        })->values();
    }
}
