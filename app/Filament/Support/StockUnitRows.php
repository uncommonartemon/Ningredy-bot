<?php

namespace App\Filament\Support;

use App\Models\ProductVariant;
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
     * The product form's configurations after the stock was changed past the form - a sale, a purchase, a write-off
     * started on the page: the rows of saved items are what the books say again. An item no longer in stock loses
     * its row, an item the action brought in gets one, and each quantity is its rows. Rows not saved yet stay as
     * typed, and so does a row the form took away before the action: it is not brought back.
     *
     * Reading the saved rows anew loses nothing typed: such an action first writes what the form says about them
     * (`StockUnits::describe()`), and the form cannot be typed into while the action's window is open.
     *
     * What the storefront says about a configuration follows its items (decision of 2026-12-12): where the action moved
     * that word, the form shows the new one. Otherwise saving the form would write the old word back as a word chosen
     * and undo the rule. Where the action did not move it, a word chosen in the form and not saved yet stays.
     *
     * @param  array<string, array<string, mixed>>  $variants
     * @param  list<int>  $known  the product's units in stock before the action
     * @param  array<int, string>  $said  what the storefront said about each configuration before the action, by its id
     * @return array<string, array<string, mixed>>
     */
    public static function following(array $variants, array $known, array $said = []): array
    {
        $says = ProductVariant::query()->whereKey(array_keys($said))->pluck('stock_status', 'id');
        foreach ($variants as $key => $variant) {
            if (! is_array($variant)) {
                continue;
            }
            $id = is_numeric($variant['id'] ?? null) ? (int) $variant['id'] : null;
            if ($id !== null && $says->has($id) && $says->get($id) !== ($said[$id] ?? null)) {
                $variants[$key]['stock_status'] = $says->get($id);
            }
            $books = is_numeric($variant['id'] ?? null) ? collect(self::of((int) $variant['id'])) : collect();
            $byId = $books->keyBy('id');
            $rows = [];
            foreach ((array) ($variant['stock_units'] ?? []) as $rowKey => $row) {
                if (! is_array($row) || ! is_numeric($row['id'] ?? null)) {
                    $rows[$rowKey] = $row;
                } elseif ($byId->has((int) $row['id'])) {
                    $rows[$rowKey] = [...$row, ...$byId->get((int) $row['id'])];
                }
            }
            $shown = array_map('intval', array_filter(array_column($rows, 'id'), 'is_numeric'));
            foreach ($books as $bookKey => $row) {
                if (! in_array($row['id'], $shown, true) && ! in_array($row['id'], $known, true)) {
                    $rows[$bookKey] = $row;
                }
            }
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
