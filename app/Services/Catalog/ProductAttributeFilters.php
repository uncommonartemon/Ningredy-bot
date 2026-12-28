<?php

namespace App\Services\Catalog;

use App\Filament\Support\LocalizedName;
use App\Models\AttributeGroup;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The characteristics the admin's product list can be filtered by (decision of 2026-11-12):
 * the same filterable characteristics as on the storefront, chosen by the same rule, but over
 * every product of the category, hidden ones and drafts included, because the admin works with
 * all of them. Scoped to a request: the filters form asks many times while it is drawn.
 */
final class ProductAttributeFilters
{
    /** @var array<string, array<string, array{label: string, options: array<string, string>}>> */
    private array $byCategory = [];

    /** @var array<int, bool> category id => its products are of several kinds */
    private array $severalKinds = [];

    /** @var array<string, string>|null */
    private ?array $labels = null;

    /** @var array<string, object>|null key => type and unit of every characteristic */
    private ?array $definitions = null;

    /**
     * The characteristics worth filtering by in a category and the kinds under it, in the
     * order the card shows them, each with the values its products carry. Only those of the
     * products' kind of goods (decision of 2026-12-17), as on the storefront.
     *
     * @return array<string, array{label: string, options: array<string, string>}>
     */
    public function forCategory(int|string|null $categoryId): array
    {
        $categoryId = (int) $categoryId;
        if ($categoryId <= 0) {
            return [];
        }
        if (isset($this->byCategory[$categoryId])) {
            return $this->byCategory[$categoryId];
        }
        $slug = Category::query()->whereKey($categoryId)->value('slug');
        $categories = $slug === null ? [] : Category::treeIdsBySlug($slug);
        if ($categories === []) {
            return $this->byCategory[$categoryId] = [];
        }
        $filed = Product::query()->whereIn('category_id', $categories)->groupBy('category_id')
            ->selectRaw('category_id, COUNT(*) as products')->toBase()->pluck('products', 'category_id');
        $kind = FilterableAttributes::ofKinds($filed->keys());
        $this->severalKinds[$categoryId] = $kind === [];

        $rows = $this->values($categories)
            ->select(['attribute_definitions.key', 'attribute_definitions.label', 'attribute_definitions.translations',
                'attribute_definitions.sort_order', 'attribute_definitions.attribute_group_id', 'attribute_definitions.data_type',
                'attribute_definitions.default_unit', 'attribute_values.normalized_value'])
            ->selectRaw('MIN(attribute_values.value) as option_label, MIN(attribute_values.unit) as unit, MIN(attribute_values.numeric_value) as number')
            ->groupBy('attribute_definitions.key', 'attribute_definitions.label', 'attribute_definitions.translations',
                'attribute_definitions.sort_order', 'attribute_definitions.attribute_group_id', 'attribute_definitions.data_type',
                'attribute_definitions.default_unit', 'attribute_values.normalized_value')
            ->get()
            ->each(function (object $row): void {
                $row->option_label = $this->optionLabel($row);
            });
        $productsWith = $this->values($categories)->groupBy('attribute_definitions.key')
            ->selectRaw('attribute_definitions.key as attribute_key, COUNT(DISTINCT products.id) as products')
            ->pluck('products', 'attribute_key')->map(fn ($count): int => (int) $count)->all();
        $products = (int) $filed->sum();
        $groups = AttributeGroup::query()->whereIn('id', $rows->pluck('attribute_group_id')->filter()->unique())->get()->keyBy('id');

        $attributes = $rows->groupBy('key')
            ->filter(fn (Collection $values, string $key): bool => ($kind === null || in_array($key, $kind, true))
                && FilterableAttributes::useful($values, $productsWith[$key] ?? 0, $products))
            ->map(fn (Collection $values, string $key): array => [
                'key' => $key,
                'label' => $this->label($values->first()),
                'sort_order' => (int) $values->first()->sort_order,
                'group' => AttributePresentation::group($groups->get($values->first()->attribute_group_id)),
                'options' => $values->sortBy([
                    fn (object $left, object $right): int => YesNo::place($left->normalized_value) <=> YesNo::place($right->normalized_value),
                    // A number by its size, before the values that are no number (decision of 2026-12-17): 500, 600, 1,200.
                    fn (object $left, object $right): int => [self::size($left) === null, self::size($left)] <=> [self::size($right) === null, self::size($right)],
                    fn (object $left, object $right): int => mb_strtolower((string) $left->option_label) <=> mb_strtolower((string) $right->option_label),
                ])->mapWithKeys(fn (object $value): array => [(string) $value->normalized_value => (string) $value->option_label])->all(),
            ]);

        return $this->byCategory[$categoryId] = AttributePresentation::sort($attributes)
            ->mapWithKeys(fn (array $attribute): array => [$attribute['key'] => ['label' => $attribute['label'], 'options' => $attribute['options']]])
            ->all();
    }

    /**
     * Whether the products of the category and the kinds under it are of several kinds of goods:
     * such a list offers no characteristics, a kind chosen in its place does.
     */
    public function severalKinds(int|string|null $categoryId): bool
    {
        $this->forCategory($categoryId);

        return $this->severalKinds[(int) $categoryId] ?? false;
    }

    /**
     * Every filterable characteristic some product carries, key => name: the fields the
     * filters form holds, of which a category shows its own.
     *
     * @return array<string, string>
     */
    public function labels(): array
    {
        return $this->labels ??= DB::table('attribute_definitions')->where('is_filterable', true)
            ->whereExists(fn (QueryBuilder $used) => $used->selectRaw('1')->from('attribute_values')
                ->whereColumn('attribute_values.attribute_definition_id', 'attribute_definitions.id'))
            ->orderBy('sort_order')->orderBy('key')
            ->get(['key', 'label', 'translations'])
            ->mapWithKeys(fn (object $definition): array => [(string) $definition->key => $this->label($definition)])
            ->all();
    }

    /** A chosen value as the list shows it: «16 GB», not its cell «16 gb»; «Да», not the first card's «Yes, XMP 3.0». */
    public function optionName(string $key, string $value): string
    {
        $value = $this->cell($key, $value);
        if (($answer = YesNo::ofKey($value)) !== null) {
            return YesNo::word($answer, app()->getLocale());
        }
        $row = DB::table('attribute_values')
            ->join('attribute_definitions', 'attribute_definitions.id', '=', 'attribute_values.attribute_definition_id')
            ->where('attribute_definitions.key', $key)->where('attribute_values.normalized_value', $value)
            ->selectRaw('MIN(attribute_values.value) as option_label, MIN(attribute_values.unit) as unit, MIN(attribute_values.numeric_value) as number,'
                .' MIN(attribute_definitions.data_type) as data_type, MIN(attribute_definitions.default_unit) as default_unit')->first();
        if ($row?->option_label === null) {
            return $value;
        }
        $row->normalized_value = $value;

        return $this->optionLabel($row);
    }

    /**
     * The row a ticked value stands for. A table saved before «Да», «Нет», numbers and texts with a note were one row each
     * may still name one card's spelling, «no (unbuffered)», «16 gb ddr5» or «rdimm (registered)»: it ticks the row.
     */
    public function cell(string $key, string $value): string
    {
        $this->definitions ??= DB::table('attribute_definitions')->get(['key', 'data_type', 'default_unit'])->keyBy('key')->all();
        $definition = $this->definitions[$key] ?? null;

        return FilterCell::of($value, $definition?->data_type, $definition?->default_unit);
    }

    /**
     * Values of filterable characteristics of products in these categories: a configuration's own, and a product's where at
     * least one of its configurations has none of its own - as `CatalogFilterQuery::attributes()` finds them, so every row
     * offered finds its products. The storefront counts by the same rule (`CatalogFacetBuilder::carried()`).
     */
    private function values(array $categories): QueryBuilder
    {
        return DB::table('attribute_values')
            ->join('attribute_definitions', 'attribute_definitions.id', '=', 'attribute_values.attribute_definition_id')
            ->leftJoin('product_variants', 'product_variants.id', '=', 'attribute_values.product_variant_id')
            ->join('products', 'products.id', '=', DB::raw('COALESCE(attribute_values.product_id, product_variants.product_id)'))
            ->where('attribute_definitions.is_filterable', true)
            ->where(fn (QueryBuilder $carried) => $carried->whereNotNull('attribute_values.product_variant_id')
                ->orWhereExists(fn (QueryBuilder $inheriting) => $inheriting->selectRaw('1')->from('product_variants as inheriting')
                    ->whereColumn('inheriting.product_id', 'attribute_values.product_id')
                    ->whereNotExists(fn (QueryBuilder $override) => $override->selectRaw('1')->from('attribute_values as variant_override')
                        ->whereColumn('variant_override.product_variant_id', 'inheriting.id')
                        ->whereColumn('variant_override.attribute_definition_id', 'attribute_values.attribute_definition_id'))))
            ->whereNotNull('attribute_values.normalized_value')->where('attribute_values.normalized_value', '!=', '')
            ->whereIn('products.category_id', $categories);
    }

    private function label(object $definition): string
    {
        $translations = json_decode((string) ($definition->translations ?? ''), true);

        return LocalizedName::pick(is_array($translations) ? $translations : [], (string) $definition->label);
    }

    /**
     * A row as the list names it, never by the first card's spelling: «Да» and «Нет» by the word, a number by its cell,
     * both as the admin's language writes them (decisions of 2026-12-14 and 2026-12-17); any other value as written but
     * without its note (decision of 2026-12-27), a bare number with its unit, the numbers as the admin's language writes them.
     */
    private function optionLabel(object $row): string
    {
        if (($answer = YesNo::ofKey($row->normalized_value)) !== null) {
            return YesNo::word($answer, app()->getLocale());
        }

        if (self::size($row) !== null) {
            return Measure::label((string) $row->normalized_value, app()->getLocale(), $row->default_unit);
        }
        $written = CategoryStandard::written(FilterCell::bare((string) $row->option_label, $row->data_type), $row->unit);

        return LocalNumbers::in($written, $written, app()->getLocale());
    }

    /** A number's size, in the characteristic's own unit; null for a value that is no number. */
    private static function size(object $row): ?float
    {
        return ($row->data_type ?? null) === 'number' && ($row->number ?? null) !== null ? (float) $row->number : null;
    }
}
