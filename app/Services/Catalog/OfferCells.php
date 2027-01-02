<?php

namespace App\Services\Catalog;

use App\Models\AttributeDefinition;
use App\Models\Category;
use App\Services\Products\CatalogLocales;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The main characteristics of the offers the storefront shows, each as the cell the catalog filters by (`FilterCell`), for
 * the start page: its doors into the catalog and its pairs of offers (decision of 2026-12-28). «Main» is the shop's word:
 * the main section of the form that fills the kind. A characteristic that only names the item, or repeats a column, is none.
 *
 * An offer carries its own value, or its product's where it has none, as the filter reads it (`CatalogFilterQuery`). All of
 * it is read by five queries, however many kinds and offers there are.
 */
final class OfferCells
{
    /** The characteristics that say how many modules are sold together: seldom asked for by a form, and read all the same. */
    private const string COUNT = 'module_count';

    private const string LAYOUT = 'memory_layout';

    /** The maker's own number of a part: a column of the offer, which a card may also carry as a characteristic. */
    private const string PART = 'mpn';

    /** @var array<int, array<string, object>> category id => key => the characteristic, in the form's order */
    private array $forms = [];

    /** @var array<int, array<string, array{cell: string, value: string, label: string, translations: array<string, string>}>> offer id => key => */
    private array $cells = [];

    /** @var array<int, int> offer id => how many pieces are sold as it (`PieceCount`) */
    private array $pieces = [];

    /** @var array<int, array{maker: ?int, numbers: list<string>}> offer id => whose part it is and under which numbers */
    private array $parts = [];

    /**
     * @param  Collection<int, int>  $categories  product id => its category
     * @param  Collection<int, array{id: int, product_id: int, mpn: ?string}>  $offers  as OfferFacts::offers() gives them
     */
    public function __construct(Collection $categories, Collection $offers)
    {
        $this->readForms($categories->filter()->unique());
        $definitions = collect($this->forms)->flatMap(fn (array $form): array => array_values($form))->keyBy('id');
        $counting = DB::table('attribute_definitions')->whereIn('key', [self::COUNT, self::LAYOUT, self::PART])->pluck('id', 'key');
        $products = DB::table('products')->whereIntegerInRaw('id', $offers->pluck('product_id')->unique())->get(['id', 'title', 'product_type', 'brand_id'])->keyBy('id');
        $values = DB::table('attribute_values')->whereIn('attribute_definition_id', [...$definitions->keys(), ...$counting->values()])
            ->where(fn (Builder $owner): Builder => $owner->whereIntegerInRaw('product_variant_id', $offers->pluck('id'))
                ->orWhere(fn (Builder $product): Builder => $product->whereNull('product_variant_id')->whereIntegerInRaw('product_id', $offers->pluck('product_id')->unique())))
            ->whereNotNull('normalized_value')->where('normalized_value', '!=', '')
            ->get(['attribute_definition_id', 'product_id', 'product_variant_id', 'value', 'normalized_value', 'translations'])
            ->groupBy(fn (object $row): string => $row->product_variant_id === null ? 'product '.$row->product_id : 'offer '.$row->product_variant_id);
        foreach ($offers as $offer) {
            $form = $this->forms[(int) $categories[$offer['product_id']]] ?? [];
            $carried = collect($values['product '.$offer['product_id']] ?? [])->concat($values['offer '.$offer['id']] ?? [])->keyBy('attribute_definition_id');
            $said = fn (?object $row): ?string => $row === null ? null : (string) $row->value;
            // A size is written by the layout and by what the form keeps as a number: a capacity.
            $sizes = collect($form)->where('data_type', 'number')->pluck('id')->push($counting[self::LAYOUT] ?? 0)->map(fn (int $id): ?string => $said($carried->get($id)))->filter()->values()->all();
            $product = $products[$offer['product_id']];
            // «2 × 16 GB» in a laptop is what it holds, not how many are sold.
            $this->pieces[$offer['id']] = $product->product_type === 'laptop' ? 1 : PieceCount::of((string) $product->title, $said($carried->get($counting[self::COUNT] ?? 0)), $sizes);
            $this->parts[$offer['id']] = ['maker' => $product->brand_id === null ? null : (int) $product->brand_id,
                'numbers' => array_values(array_filter(array_map(self::number(...), [$offer['mpn'], $said($carried->get($counting[self::PART] ?? 0))]), filled(...)))];
            foreach ($form as $key => $definition) {
                if ($carried->has($definition->id)) {
                    $this->cells[$offer['id']][$key] = $this->read($carried[$definition->id], $definition);
                }
            }
        }
    }

    /** @return array<string, object> the main characteristics of the kind by key: id, key, label, translations, data_type, default_unit, is_filterable, is_required */
    public function form(int $category): array
    {
        return $this->forms[$category] ?? [];
    }

    /** @return array<string, array{cell: string, value: string, label: string, translations: array<string, string>}> what an offer carries, by key */
    public function of(int $offer): array
    {
        return $this->cells[$offer] ?? [];
    }

    /** How many pieces are sold as this offer, as `PieceCount` reads it: nought for a kit whose count nobody wrote. */
    public function pieces(int $offer): int
    {
        return $this->pieces[$offer] ?? 1;
    }

    /**
     * Whether the maker itself tells two offers apart: both are its parts, both state a part number, and none is the other's.
     * Of two makers, or of an offer that states no number, nothing is known by this.
     */
    public function partedByMaker(int $first, int $second): bool
    {
        [$one, $other] = [$this->parts[$first], $this->parts[$second]];

        return $one['maker'] !== null && $one['maker'] === $other['maker'] && $one['numbers'] !== [] && $other['numbers'] !== []
            && array_intersect($one['numbers'], $other['numbers']) === [];
    }

    /** A part number as it is compared: no case and no signs between its parts, as `SaidOnce` compares codes. */
    private static function number(?string $written): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) $written));
    }

    /**
     * The form of each category, its own or the nearest parent's, found as `Category::standardSource()` finds it.
     *
     * @param  Collection<int, int>  $categories
     */
    private function readForms(Collection $categories): void
    {
        $parents = DB::table('categories')->pluck('parent_id', 'id');
        $rows = DB::table('attribute_definition_category')
            ->join('attribute_definitions', 'attribute_definitions.id', '=', 'attribute_definition_category.attribute_definition_id')
            ->where(fn (Builder $rows) => Category::inForm($rows))->orderBy('attribute_definition_category.sort_order')->orderBy('attribute_definitions.id')
            ->get(['attribute_definition_category.category_id', 'attribute_definition_category.section', 'attribute_definitions.id', 'attribute_definitions.key',
                'attribute_definitions.label', 'attribute_definitions.translations', 'attribute_definitions.data_type', 'attribute_definitions.default_unit',
                'attribute_definitions.is_filterable', 'attribute_definition_category.is_required'])->groupBy('category_id');
        $unsaid = [...AttributeDefinition::IDENTIFIER_KEYS, ...RepeatedColumns::KEYS];
        foreach ($categories as $category) {
            $seen = [];
            for ($id = (int) $category; $id > 0 && ! isset($seen[$id]); $id = (int) ($parents[$id] ?? 0)) {
                $seen[$id] = true;
                if ($rows->has($id)) {
                    $this->forms[(int) $category] = $rows[$id]->filter(fn (object $row): bool => $row->section !== CategoryStandard::EXTRA && ! in_array($row->key, $unsaid, true))
                        ->keyBy('key')->all();
                    break;
                }
            }
        }
    }

    /**
     * The cell and its name in every language, as the filter's panel names it: an answer by its word, a number by its cell,
     * a text without its note.
     *
     * @return array{cell: string, value: string, label: string, translations: array<string, string>}
     */
    private function read(object $row, object $definition): array
    {
        $cell = (string) $row->normalized_value;
        $written = (string) $row->value;
        $number = $definition->data_type === 'number' && Measure::read($cell, null, $definition->default_unit) !== null;
        $answer = YesNo::ofKey($cell);
        $label = match (true) {
            $answer !== null => YesNo::word($answer, CatalogLocales::CONTENT_SOURCE),
            $number => Measure::label($cell, CatalogLocales::CONTENT_SOURCE, $definition->default_unit),
            default => FilterCell::bare($written, $definition->data_type),
        };
        $texts = array_filter((array) json_decode((string) $row->translations, true), fn (mixed $text): bool => is_string($text) && trim($text) !== '');

        return ['cell' => $cell, 'value' => $written, 'label' => $label,
            'translations' => match (true) {
                $answer !== null => YesNo::translations($answer),
                $number => Measure::labels($cell, $definition->default_unit),
                default => LocalNumbers::flat(array_map(fn (string $text): string => FilterCell::bare($text, $definition->data_type), $texts), $label),
            }];
    }
}
