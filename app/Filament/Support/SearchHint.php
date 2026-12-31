<?php

namespace App\Filament\Support;

use App\Models\BuyoutRequest;
use App\Models\Cart;
use App\Models\Product;
use App\Models\ProductDraft;
use App\Models\Sale;
use App\Models\StockUnit;
use App\Services\Catalog\RowNumber;
use Closure;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * What a list's search box says before anything is typed: the columns it looks at, by their own
 * names (decision of 2026-12-02). Every box used to say «Поиск», right under the same word in the
 * panel's own search, and nothing told what either of them would find.
 *
 * Made from the table itself, so a list never promises a column it does not search. A list whose search finds more than
 * its columns - the number of a row first of all (decision of 2026-12-30) - has its words here, `typed()`, and so have the
 * pickers of a product. The search above every page says its own in `lang/vendor/filament-panels`, where Filament reads them.
 */
final class SearchHint
{
    /** The box shows about this many names; a longer list ends with a dots sign. */
    private const int NAMES = 3;

    /**
     * The words of a search that is not the table's columns alone. Each names only what that search finds.
     *
     * @param  class-string<Model>  $model
     */
    public static function typed(string $model): Closure
    {
        // Read when drawn: the language of the interface is known then.
        return fn (): string => match ($model) {
            Product::class => __('№ товара, название, код, U-642'),
            ProductDraft::class => __('№ черновика, название, модель'),
            StockUnit::class => __('№ штуки, товар, серийный номер'),
            Sale::class => __('№ продажи, U-642, товар, покупатель'),
            BuyoutRequest::class => __('№ заявки, модель, имя, телефон, почта, город'),
            Cart::class => __('Для кого или адрес корзины'),
        };
    }

    public static function of(Table $table): string
    {
        $names = [];
        foreach ($table->getColumns() as $column) {
            if (! $column->isHidden() && $column->isGloballySearchable() && filled($label = (string) $column->getLabel())) {
                $names[] = $label;
            }
        }
        // The number is read by every list that has one, whether or not its column is searched by itself - by a table that
        // asks for it: another one of the same rows does not find them by the number, and does not promise to.
        $number = in_array(FindsRowByNumber::class, class_uses_recursive($table->getLivewire()), true)
            ? RowNumber::columnOf((string) $table->getModel()) : null;
        if ($number !== null && $table->getColumn($number)?->isGloballySearchable() !== true) {
            // In the language's own words, as in `typed()`: English and Czech write no such sign.
            array_unshift($names, __('№'));
        }
        $names = array_values(array_unique($names));
        if ($names === []) {
            return __('Поиск');
        }
        $shown = array_slice($names, 0, self::NAMES);
        // One sentence: the first name keeps its capital, the others are written as words inside it.
        $hint = implode(', ', [$shown[0], ...array_map(self::inside(...), array_slice($shown, 1))]);

        return count($names) > self::NAMES ? $hint.'…' : $hint;
    }

    /** A column name as a word inside a sentence; an abbreviation (SKU, EAN) stays as it is. */
    private static function inside(string $name): string
    {
        $first = mb_substr($name, 0, 2);

        return $first === mb_strtoupper($first) ? $name : Str::lcfirst($name);
    }
}
