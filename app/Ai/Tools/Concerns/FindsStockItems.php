<?php

namespace App\Ai\Tools\Concerns;

use App\Models\ProductVariant;
use App\Models\StockUnit;

/**
 * What a person names in the chat when an item leaves the stock - sold or written off: a unit's number, a serial
 * number, a code of a configuration or a product's id. One way to find it for every tool that takes items out, so
 * the same words name the same thing in each.
 */
trait FindsStockItems
{
    /**
     * Everything a ref names: units and configurations, each once.
     *
     * @return list<array{0: 'unit'|'variant', 1: StockUnit|ProductVariant}>
     */
    protected function find(string $ref): array
    {
        if ($ref === '') {
            return [];
        }
        if (preg_match('/^(unit|variant|product)\s*:\s*(.+)$/iu', $ref, $exact) === 1) {
            return match (strtolower($exact[1])) {
                'unit' => $this->units(trim($exact[2])),
                'variant' => $this->variants(ProductVariant::query()->whereKey((int) $exact[2])),
                default => $this->ofProduct((int) $exact[2]),
            };
        }
        $found = [...$this->units($ref), ...$this->variants(ProductVariant::query()->where(fn ($codes) => $codes
            ->whereRaw('lower(sku) = ?', [mb_strtolower($ref)])->orWhereRaw('lower(mpn) = ?', [mb_strtolower($ref)])->orWhere('gtin', $ref)))];
        // A bare number that is no code of anything is a product's id.
        if ($found === [] && ctype_digit($ref)) {
            $found = $this->ofProduct((int) $ref);
        }

        return $found;
    }

    /** @return list<array{0: 'unit', 1: StockUnit}> */
    private function units(string $ref): array
    {
        $code = preg_match('/^u[-\s]?(\d+)$/iu', $ref, $number) === 1 ? 'U-'.str_pad($number[1], 6, '0', STR_PAD_LEFT) : null;
        $units = StockUnit::query()->with('variant.product')
            ->where(fn ($either) => $either->when($code !== null, fn ($query) => $query->where('code', $code))
                // A serial number names a unit that is in stock: one sold long ago is not what is being sold now.
                ->orWhere(fn ($serial) => $serial->whereRaw('lower(serial_number) = ?', [mb_strtolower($ref)])->where('status', StockUnit::IN_STOCK)))
            ->limit(10)->get();

        return $units->map(fn (StockUnit $unit): array => ['unit', $unit])->all();
    }

    /** A product is its configurations that have stock; with none in stock, all of them, so the answer can say so. */
    private function ofProduct(int $productId): array
    {
        $inStock = $this->variants(ProductVariant::query()->where('product_id', $productId)->where('quantity', '>', 0));

        return $inStock !== [] ? $inStock : $this->variants(ProductVariant::query()->where('product_id', $productId));
    }

    /** @return list<array{0: 'variant', 1: ProductVariant}> */
    private function variants(mixed $query): array
    {
        return $query->with('product')->orderByDesc('is_default')->orderBy('id')->limit(10)->get()
            ->map(fn (ProductVariant $variant): array => ['variant', $variant])->all();
    }

    /**
     * @param  array{0: string, 1: StockUnit|ProductVariant}  $found
     * @return array<string, mixed>
     */
    protected static function candidate(array $found): array
    {
        [$kind, $model] = $found;
        if ($kind === 'unit') {
            return ['ref' => 'unit:'.$model->code, 'product' => $model->product_title, 'serial_number' => $model->serial_number,
                'status' => $model->status, 'price' => $model->variant?->price === null ? null : (float) $model->variant->price,
                'currency' => $model->variant?->currency ?? $model->currency];
        }

        return ['ref' => 'variant:'.$model->id, 'product_id' => $model->product_id, 'product' => $model->product?->title,
            'configuration' => $model->name, 'sku' => $model->sku, 'in_stock' => (int) $model->quantity,
            'price' => $model->price === null ? null : (float) $model->price, 'currency' => $model->currency];
    }
}
