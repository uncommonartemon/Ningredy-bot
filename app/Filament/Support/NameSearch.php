<?php

namespace App\Filament\Support;

use App\Services\Catalog\ProductSearch;
use App\Services\Support\SqliteUnicode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The search of a small dictionary - characteristics, their groups - by every name a record has
 * (decision of 2026-12-02). The admin shows a name in the interface language, but the names in
 * the other languages and the other names of a characteristic live in JSON columns, where the
 * database cannot look for a Cyrillic word reliably. So a record typed the way the screen shows
 * it was not found. A dictionary is a few hundred rows: its names are read and compared here,
 * with the same folding of letters the database uses.
 */
final class NameSearch
{
    /**
     * Narrows the query to the records every word of the text is in some name of.
     *
     * @param  Builder<Model>  $query
     * @param  callable(Model): iterable<string|null>  $names  every name of one record
     * @param  list<string>  $with  relations the names are read from
     * @return Builder<Model>
     */
    public static function apply(Builder $query, string $text, callable $names, array $with = []): Builder
    {
        $words = array_map(SqliteUnicode::fold(...), ProductSearch::words($text));
        if ($words === []) {
            return $query;
        }
        $found = $query->getModel()->newQuery()->with($with)->get()
            ->filter(function (Model $record) use ($names, $words): bool {
                $all = SqliteUnicode::fold(implode("\n", array_filter([...$names($record)], 'is_string')));
                foreach ($words as $word) {
                    if (! str_contains($all, $word)) {
                        return false;
                    }
                }

                return true;
            })->modelKeys();

        return $query->whereKey($found);
    }

    /**
     * The names a translations column holds, whatever its shape.
     *
     * @return list<string>
     */
    public static function translated(mixed $translations): array
    {
        return array_values(array_filter(is_array($translations) ? $translations : [], 'is_string'));
    }
}
