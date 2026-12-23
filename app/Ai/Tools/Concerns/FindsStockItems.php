<?php

namespace App\Ai\Tools\Concerns;

use App\Models\ProductVariant;
use App\Models\StockUnit;
use App\Services\Catalog\UnitNumber;

/**
 * What a person names in the chat when something happens to items - sold, written off, offered otherwise, come in: a
 * unit's number, a serial number, a code of a configuration or a product's id. One way to find it for every tool about
 * items, so the same words name the same thing in each.
 */
trait FindsStockItems
{
    /**
     * Everything a ref names: units and configurations, each once.
     *
     * @param  bool  $arriving  goods come in: a product names all its configurations, a sold-out one too
     * @return list<array{0: 'unit'|'variant', 1: StockUnit|ProductVariant}>
     */
    protected function find(string $ref, bool $arriving = false): array
    {
        if ($ref === '') {
            return [];
        }
        if (preg_match('/^(unit|variant|product)\s*:\s*(.+)$/iu', $ref, $exact) === 1) {
            return match (strtolower($exact[1])) {
                // The prefix says what the digits are: «unit:642» is the unit U-000642.
                'unit' => $this->units(trim($exact[2]), UnitNumber::read($exact[2])),
                'variant' => $this->variants(ProductVariant::query()->whereKey((int) $exact[2])),
                default => $this->ofProduct((int) $exact[2], $arriving),
            };
        }
        $number = UnitNumber::marked($ref);
        $found = [...$this->units($ref, $number), ...$this->variants(ProductVariant::query()->where(fn ($codes) => $codes
            ->whereRaw('lower(sku) = ?', [mb_strtolower($ref)])->orWhereRaw('lower(mpn) = ?', [mb_strtolower($ref)])->orWhere('gtin', $ref)))];
        // «#12» is how the bot writes a product's id, and a unit's number as well: whatever has it is named, and where both
        // do the person is asked. Another item sold for the one meant is worse than a question.
        if ($number?->productId !== null) {
            $known = array_map(fn (array $one): ?int => $one[0] === 'variant' ? $one[1]->id : null, $found);
            $found = [...$found, ...array_filter($this->ofProduct($number->productId, $arriving), fn (array $one): bool => ! in_array($one[1]->id, $known, true))];
        }
        // A bare number that is no code of anything is a product's id.
        if ($found === [] && ctype_digit($ref)) {
            $found = $this->ofProduct((int) $ref, $arriving);
        }

        return $found;
    }

    /** @return list<array{0: 'unit', 1: StockUnit}> */
    private function units(string $ref, ?UnitNumber $number): array
    {
        $units = StockUnit::query()->with('variant.product')
            ->where(fn ($either) => $either->when($number !== null, fn ($query) => $query->where('code', $number->code))
                // A serial number names a unit that is in stock: one sold long ago is not what is being sold now.
                ->orWhere(fn ($serial) => $serial->whereRaw('lower(serial_number) = ?', [mb_strtolower($ref)])->where('status', StockUnit::IN_STOCK)))
            ->limit(10)->get();

        return $units->map(fn (StockUnit $unit): array => ['unit', $unit])->all();
    }

    /**
     * A product is its configurations that have stock; with none in stock, all of them, so the answer can say so. Goods
     * that come in may come to any of them, so for an arrival it is all of them.
     */
    private function ofProduct(int $productId, bool $all = false): array
    {
        $inStock = $all ? [] : $this->variants(ProductVariant::query()->where('product_id', $productId)->where('quantity', '>', 0));

        return $inStock !== [] ? $inStock : $this->variants(ProductVariant::query()->where('product_id', $productId));
    }

    /** @return list<array{0: 'variant', 1: ProductVariant}> */
    private function variants(mixed $query): array
    {
        return $query->with('product')->orderByDesc('is_default')->orderBy('id')->limit(10)->get()
            ->map(fn (ProductVariant $variant): array => ['variant', $variant])->all();
    }

    /**
     * A thing a ref names, as the person is asked about it. Offers of one product share their name and codes and differ
     * by condition and price (decision of 2026-12-13), so a candidate names its condition beside its price - null for
     * one without a price, zero included (decision of 2026-12-19).
     *
     * @param  array{0: string, 1: StockUnit|ProductVariant}  $found
     * @return array<string, mixed>
     */
    protected static function candidate(array $found): array
    {
        [$kind, $model] = $found;
        if ($kind === 'unit') {
            return ['ref' => 'unit:'.$model->code, 'product' => $model->product_title, 'serial_number' => $model->serial_number,
                'status' => $model->status, 'condition' => $model->variant?->condition,
                'price' => $model->variant?->isPriced() ? (float) $model->variant->price : null,
                'currency' => $model->variant?->currency ?? $model->currency];
        }

        return ['ref' => 'variant:'.$model->id, 'product_id' => $model->product_id, 'product' => $model->product?->title,
            'configuration' => $model->name, 'sku' => $model->sku, 'condition' => $model->condition, 'in_stock' => (int) $model->quantity,
            'price' => $model->isPriced() ? (float) $model->price : null, 'currency' => $model->currency];
    }
}
