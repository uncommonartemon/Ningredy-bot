<?php

namespace App\Filament\Support;

use App\Models\StockUnit;
use App\Services\Catalog\StockUnits;
use Illuminate\Support\Str;

/**
 * The product form's rows for a configuration's units in stock: one row per physical item,
 * and always as many rows as the quantity says (operator, 2026-11-11).
 */
final class StockUnitRows
{
    /** What the admin writes about a unit. */
    private const array DETAILS = ['serial_number', 'purchase_price', 'purchased_at', 'supplier', 'note'];

    /**
     * The rows of a saved configuration's units in stock, oldest first.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function of(int $variantId): array
    {
        $rows = [];
        foreach (StockUnit::query()->where('product_variant_id', $variantId)->inStock()->orderBy('id')->get() as $unit) {
            $rows['unit-'.$unit->id] = [
                'id' => $unit->id, 'code' => $unit->code, 'serial_number' => $unit->serial_number,
                'purchase_price' => $unit->purchase_price === null ? null : rtrim(rtrim((string) $unit->purchase_price, '0'), '.'),
                'purchased_at' => $unit->purchased_at?->toDateString(), 'supplier' => $unit->supplier, 'note' => $unit->note,
            ];
        }

        return $rows;
    }

    /**
     * As many rows as the quantity: new empty rows at the end, and when there are too many,
     * rows nobody filled in go first, then the last ones.
     *
     * Given the configuration, a quantity that goes up first brings back the rows of its items
     * the form took away: nothing left the stock before the form is saved, and a number lowered
     * and raised again must not sell those items and write in new ones (decision of 2026-12-08).
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @return array<string, array<string, mixed>>
     */
    public static function resize(array $rows, int $quantity, ?int $variantId = null): array
    {
        $quantity = max(0, min(1000, $quantity));
        if ($variantId !== null && count($rows) < $quantity) {
            $shown = array_map('intval', array_filter(array_column($rows, 'id')));
            foreach (self::of($variantId) as $key => $row) {
                if (count($rows) >= $quantity) {
                    break;
                }
                if (! in_array($row['id'], $shown, true)) {
                    $rows[$key] = $row;
                }
            }
        }
        while (count($rows) < $quantity) {
            // A row is shown with its number at once (operator, 2026-11-11): the number is taken here.
            $rows[(string) Str::uuid()] = ['id' => null, 'code' => app(StockUnits::class)->nextCode(), ...array_fill_keys(self::DETAILS, null)];
        }
        foreach (array_reverse(array_keys($rows)) as $key) {
            if (count($rows) > $quantity && self::isBlank($rows[$key])) {
                unset($rows[$key]);
            }
        }

        return count($rows) > $quantity ? array_slice($rows, 0, $quantity, preserve_keys: true) : $rows;
    }

    /**
     * The product form's configurations after items left the stock past the form (a sale from a row): the rows of
     * items no longer in stock go and each quantity is its rows again. Rows not saved yet stay.
     *
     * @param  array<string, array<string, mixed>>  $variants
     * @return array<string, array<string, mixed>>
     */
    public static function withoutGone(array $variants): array
    {
        $shown = collect($variants)->flatMap(fn (mixed $variant): array => array_column(is_array($variant) ? (array) ($variant['stock_units'] ?? []) : [], 'id'))
            ->filter(fn (mixed $id): bool => is_numeric($id))->map(fn (mixed $id): int => (int) $id)->all();
        $inStock = StockUnit::query()->whereKey($shown)->inStock()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        foreach ($variants as $key => $variant) {
            if (! is_array($variant)) {
                continue;
            }
            $rows = array_filter((array) ($variant['stock_units'] ?? []),
                fn (mixed $row): bool => ! is_numeric($row['id'] ?? null) || in_array((int) $row['id'], $inStock, true));
            $variants[$key]['stock_units'] = $rows;
            $variants[$key]['quantity'] = count($rows);
        }

        return $variants;
    }

    /** @param  array<string, mixed>  $row */
    private static function isBlank(array $row): bool
    {
        foreach (self::DETAILS as $detail) {
            if (filled($row[$detail] ?? null)) {
                return false;
            }
        }

        return true;
    }
}
