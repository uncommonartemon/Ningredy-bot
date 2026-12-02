<?php

namespace App\Filament\Support;

use App\Models\Product;
use App\Services\Catalog\ProductSearch;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Collection;

/**
 * Under a product's name in a list that is being searched: what the search found it by, when
 * that is not on the row already (decision of 2026-12-02). A laptop found by its serial number
 * or by «16gb» says so, instead of standing in the list for no visible reason.
 */
final class ProductSearchHint
{
    /** @var array{string, array<int, string>}|null the page it was last asked about and its lines */
    private static ?array $page = null;

    public static function for(Product $record, HasTable $livewire): ?string
    {
        $search = trim((string) $livewire->getTableSearch());
        if ($search === '') {
            return null;
        }
        // Asked once for the whole page, not row by row.
        $records = $livewire->getTableRecords();
        $rows = $records instanceof Paginator || $records instanceof CursorPaginator ? $records->items() : $records->all();
        $key = $search.'|'.implode(',', array_map(fn (Product $row): int => (int) $row->getKey(), $rows));
        if ((self::$page[0] ?? null) !== $key) {
            self::$page = [$key, app(ProductSearch::class)->reasons(new Collection($rows), $search)];
        }

        return self::$page[1][$record->getKey()] ?? null;
    }
}
