<?php

namespace App\Filament\Support;

use Filament\Tables\Table;
use Illuminate\Support\Str;

/**
 * What a list's search box says before anything is typed: the columns it looks at, by their own
 * names (decision of 2026-12-02). Every box used to say «Поиск», right under the same word in the
 * panel's own search, and nothing told what either of them would find.
 *
 * Made from the table itself, so a list never promises a column it does not search. A list with
 * a search of its own says its own words (Table::searchPlaceholder()).
 */
final class SearchHint
{
    /** The box shows about this many names; a longer list ends with a dots sign. */
    private const int NAMES = 3;

    public static function of(Table $table): string
    {
        $names = [];
        foreach ($table->getColumns() as $column) {
            if (! $column->isHidden() && $column->isGloballySearchable() && filled($label = (string) $column->getLabel())) {
                $names[] = $label;
            }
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
