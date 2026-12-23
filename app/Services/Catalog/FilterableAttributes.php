<?php

namespace App\Services\Catalog;

use App\Models\Category;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which filters are worth offering. One rule for every filter of the storefront, a characteristic
 * or a column such as the brand, the colour or the availability, and for the admin's product
 * list, so no two places disagree about what can be filtered by. Which characteristics a page may
 * offer at all is its kind's form (`ofKinds()`); of those, the ones worth a filter (`useful()`).
 */
final class FilterableAttributes
{
    /** A filter carried by fewer products than this share narrows almost nothing. */
    public const float MINIMUM_SHARE = 0.1;

    /**
     * The characteristics a page about the products of these categories may be filtered by (decision
     * of 2026-12-17). The shop says what matters in a kind of goods by the form of its category, and
     * research fills the cards with whatever else a page mentions: offered all, the panel listed card
     * readers and process nodes, and a page of memory, processors and phones together listed them all.
     * Categories whose products are filled by one form - their own or the nearest parent's - are one
     * kind, and their page offers that form's characteristics. Products of different forms are several
     * kinds: their page offers none, its tiles lead into a kind. A category with no form anywhere up its
     * path keeps the older rule, every characteristic worth a filter. Two queries however many
     * categories are asked about: the catalog page and the admin's filters ask often.
     *
     * @param  iterable<int|string>  $categories  the categories the page's products sit in
     * @return list<string>|null the form's keys, the required ones first, each in the form's order;
     *                           null for no form; an empty list for several kinds
     */
    public static function ofKinds(iterable $categories): ?array
    {
        $parents = DB::table('categories')->pluck('parent_id', 'id');
        $forms = DB::table('attribute_definition_category')
            ->join('attribute_definitions', 'attribute_definitions.id', '=', 'attribute_definition_category.attribute_definition_id')
            ->where(fn (QueryBuilder $rows) => Category::inForm($rows))
            ->orderByDesc('attribute_definition_category.is_required')->orderBy('attribute_definition_category.sort_order')
            ->get(['attribute_definition_category.category_id', 'attribute_definitions.key'])
            ->groupBy('category_id')->map(fn (Collection $rows): array => $rows->pluck('key')->all());
        // The form each category is filled by, found as Category::standardSource() finds it, read at once.
        $kinds = collect($categories)->map(function (int|string $category) use ($parents, $forms): ?int {
            for ($id = (int) $category, $seen = []; $id > 0 && ! isset($seen[$id]); $id = (int) ($parents[$id] ?? 0)) {
                if ($forms->has($id)) {
                    return $id;
                }
                $seen[$id] = true;
            }

            return null;
        })->unique();

        return match (true) {
            $kinds->count() > 1 => [],
            $kinds->first() === null => null,
            default => $forms[$kinds->first()],
        };
    }

    /**
     * The row a ticked value stands for, on the storefront and in the admin's list alike. An address made, or a table
     * saved, before «Да», «Нет» and numbers were one row each (decisions of 2026-12-14 and 2026-12-17) still names one
     * card's spelling, «no (unbuffered)» or «16 gb ddr5»: it ticks the answer's or the number's row. A row's own cell
     * stands for itself.
     *
     * @param  ?string  $type  the characteristic's `data_type`
     * @param  ?string  $own  its unit (`default_unit`)
     */
    public static function chosen(string $value, ?string $type, ?string $own): string
    {
        $answer = YesNo::cell($value);

        return $answer === $value && $type === 'number' ? Measure::cell($value, null, $own) ?? $value : $answer;
    }

    /**
     * @param  Collection<int, object>  $rows  one row per value: normalized_value, option_label
     * @param  int  $carriers  products of the category that have a value
     * @param  int  $products  all products of the category
     */
    public static function useful(Collection $rows, int $carriers, int $products): bool
    {
        return self::narrows($rows, $carriers, $products)
            && ! self::namesSingleProducts($rows, $carriers)
            && ! self::readsLikeProse($rows);
    }

    /**
     * The part of the rule that holds for a list the shop keeps itself (its brands, the states
     * of availability, the plain colours): enough products carry a value and ticking one changes
     * the list. Such a list is short by its nature, so a shop with a dozen brands of one product
     * each still offers the brand; free text (a characteristic) answers to the whole rule.
     *
     * @param  Collection<int, object>  $rows
     */
    public static function narrows(Collection $rows, int $carriers, int $products): bool
    {
        return $carriers >= (int) ceil(self::MINIMUM_SHARE * $products)
            && ! self::sameForEveryProduct($rows, $carriers, $products);
    }

    /**
     * One value that every product of the category carries (the type «component» among memory
     * modules, «in stock» when all of them are): ticking it leaves the list as it was.
     */
    private static function sameForEveryProduct(Collection $rows, int $carriers, int $products): bool
    {
        return $carriers >= $products && $rows->unique('normalized_value')->count() === 1;
    }

    /**
     * A filter whose every product has its own value (weight "1.86 kg", dimensions, a part
     * number) only lists the catalog again as checkboxes. Small lists stay, however unique.
     */
    public static function namesSingleProducts(Collection $rows, int $carriers): bool
    {
        $values = $rows->unique('normalized_value')->count();

        return $values >= 12 && $values >= 0.9 * $carriers;
    }

    /**
     * A port list, a camera's description or an in-box sentence is a description, not a value to
     * tick. A value reads like one when it is long, or when it is a list of parts («Rear: 48 MP
     * wide; front: 13 MP»), or when it is a sentence of many words (decision of 2026-12-05: such
     * values of under 60 characters came through as filters, one checkbox per product). Half of
     * the values is enough (decision of 2026-12-17): a section of two values, one a sentence, was
     * offered as a filter.
     */
    private static function readsLikeProse(Collection $rows): bool
    {
        $labels = $rows->unique('normalized_value')->pluck('option_label');

        return $labels->isNotEmpty() && $labels->filter(fn ($label): bool => self::sentence((string) $label))->count() * 2 >= $labels->count();
    }

    private static function sentence(string $label): bool
    {
        $words = preg_split('/\s+/u', trim($label), -1, PREG_SPLIT_NO_EMPTY);

        return mb_strlen($label) > 60 || str_contains($label, ';') || (mb_strlen($label) > 40 && count($words) >= 6);
    }
}
