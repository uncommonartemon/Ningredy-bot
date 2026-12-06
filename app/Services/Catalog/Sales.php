<?php

namespace App\Services\Catalog;

use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\StockUnit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sales as deals (decision of 2026-12-06). Whoever sells - the sale form, a unit's button, a
 * quantity going down, the bot in Telegram - a sold unit belongs to a sale, and a sale has at
 * least one unit. This is the only place that writes a deal; the unit's own rule
 * (`StockUnit::saving`) asks it for a sale when a unit is sold by any other path.
 */
class Sales
{
    /** While several units leave in one step, the sale they all join. */
    private ?Sale $shared = null;

    private bool $sharing = false;

    /**
     * Records one deal. A line names a configuration and how many of its items went, or the
     * very units; a price is the price of one item, and without one it is the configuration's.
     * Nothing is written unless every line can be sold.
     *
     * @param  array<int|string, array{variant_id?: mixed, quantity?: mixed, price?: mixed, unit_ids?: mixed}>  $lines
     * @param  array<string, mixed>  $details  sold_at, customer_id, buyer_name, buyer_contact, payment_method, document, note
     */
    public function record(array $lines, array $details = []): Sale
    {
        return DB::transaction(function () use ($lines, $details): Sale {
            $leaving = [];
            foreach ($lines as $key => $line) {
                foreach ($this->unitsOf($line, (string) $key, array_keys($leaving)) as $unit) {
                    $leaving[$unit->id] = [$unit, $this->price($line['price'] ?? null, (string) $key)];
                }
            }
            if ($leaving === []) {
                throw ValidationException::withMessages(['lines' => __('В продаже нет ни одной штуки.')]);
            }
            $currencies = collect($leaving)->map(fn (array $pair): string => (string) ($pair[0]->variant?->currency ?? $pair[0]->currency ?? ''))->unique();
            if ($currencies->count() > 1) {
                throw ValidationException::withMessages(['lines' => __('В одной продаже одна валюта: :currencies — запишите двумя продажами.',
                    ['currencies' => $currencies->implode(', ')])]);
            }

            $sale = Sale::query()->create([...self::details($details), 'currency' => $currencies->first() ?: null]);
            foreach ($leaving as [$unit, $price]) {
                $unit->forceFill(['status' => StockUnit::SOLD, 'sale_id' => $sale->id, 'sold_at' => $sale->sold_at,
                    'sold_price' => $price ?? $unit->variant?->price])->save();
            }

            return $sale->refresh();
        });
    }

    /**
     * A sale that did not happen: its units go back to the stock, and the sale goes with the
     * last of them. A unit whose product was deleted has no shelf to return to, so it stays
     * sold and keeps the sale.
     *
     * @return array{returned: int, kept: int}
     */
    public function cancel(Sale $sale): array
    {
        return DB::transaction(function () use ($sale): array {
            $returned = 0;
            foreach ($sale->units()->whereNotNull('product_variant_id')->get() as $unit) {
                app(StockUnits::class)->restore($unit);
                $returned++;
            }

            return ['returned' => $returned, 'kept' => $sale->units()->count()];
        });
    }

    /** Units sold inside the work without a sale of their own join one sale: three items leaving at once are one deal. */
    public function together(callable $work): mixed
    {
        if ($this->sharing) {
            return $work();
        }
        $this->sharing = true;
        $this->shared = null;
        try {
            return $work();
        } finally {
            $this->sharing = false;
            $this->shared = null;
        }
    }

    /** The sale of a unit that was sold by itself: the shared one while several leave together, otherwise a new one. */
    public function saleFor(StockUnit $unit): Sale
    {
        if ($this->shared !== null) {
            return $this->shared;
        }
        $sale = Sale::query()->create(['sold_at' => $unit->sold_at ?? now(),
            'currency' => $unit->variant?->currency ?? $unit->currency]);

        return $this->sharing ? $this->shared = $sale : $sale;
    }

    /** After a unit was saved: the sale it left goes when it has no units, and the day of a deal is one for all its units. */
    public function unitSaved(StockUnit $unit): void
    {
        $left = $unit->getOriginal('sale_id');
        if ($unit->wasChanged('sale_id')) {
            $this->forgetEmpty($left === null ? null : (int) $left);

            return;
        }
        if ($unit->sale_id !== null && $unit->wasChanged('sold_at') && $unit->sold_at !== null) {
            Sale::query()->whereKey($unit->sale_id)->toBase()->update(['sold_at' => $unit->sold_at, 'updated_at' => now()]);
            StockUnit::query()->where('sale_id', $unit->sale_id)->whereKeyNot($unit->id)->toBase()->update(['sold_at' => $unit->sold_at]);
        }
    }

    /** A sale without units is not a sale. */
    public function forgetEmpty(?int $saleId): void
    {
        if ($saleId !== null && ! StockUnit::query()->where('sale_id', $saleId)->exists()) {
            Sale::query()->whereKey($saleId)->toBase()->delete();
        }
    }

    /**
     * What a sale may be told about itself, cleaned: an empty text is no text, a day in the future is today.
     *
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    public static function details(array $details): array
    {
        $text = fn (string $key, int $most): ?string => is_scalar($details[$key] ?? null) && trim((string) $details[$key]) !== ''
            ? mb_substr(trim((string) $details[$key]), 0, $most) : null;
        $soldAt = filled($details['sold_at'] ?? null) ? Carbon::parse($details['sold_at']) : now();

        return [
            'sold_at' => $soldAt->isFuture() ? now() : $soldAt,
            'customer_id' => is_numeric($details['customer_id'] ?? null) ? (int) $details['customer_id'] : null,
            'buyer_name' => $text('buyer_name', 255), 'buyer_contact' => $text('buyer_contact', 255),
            'payment_method' => in_array($details['payment_method'] ?? null, Sale::PAYMENTS, true) ? $details['payment_method'] : null,
            'document' => $text('document', 120), 'note' => $text('note', 2000),
        ];
    }

    /**
     * The units one line sells: the ones it names, then as many more of the configuration as its quantity asks for.
     *
     * @param  array<string, mixed>  $line
     * @param  list<int>  $taken  units other lines of the same sale already took
     * @return list<StockUnit>
     */
    private function unitsOf(array $line, string $key, array $taken): array
    {
        $named = array_values(array_unique(array_map('intval', array_filter((array) ($line['unit_ids'] ?? []), 'is_numeric'))));
        $units = $named === [] ? collect() : StockUnit::query()->with('variant')->whereKey($named)->get();
        $variantId = is_numeric($line['variant_id'] ?? null) ? (int) $line['variant_id'] : $units->first()?->product_variant_id;
        foreach ($named as $unitId) {
            $unit = $units->firstWhere('id', $unitId);
            if ($unit === null || $unit->status !== StockUnit::IN_STOCK || in_array($unit->id, $taken, true)
                || $unit->product_variant_id === null || $unit->product_variant_id !== $variantId) {
                throw ValidationException::withMessages(["lines.{$key}.unit_ids" => __('Этой штуки нет в наличии у выбранного товара: :code',
                    ['code' => $unit?->code ?? '#'.$unitId])]);
            }
        }
        $variant = $variantId === null ? null : ProductVariant::query()->with('product')->find($variantId);
        if ($variant === null) {
            throw ValidationException::withMessages(["lines.{$key}.variant_id" => __('Выберите товар.')]);
        }
        $quantity = max(count($named), is_numeric($line['quantity'] ?? null) ? (int) $line['quantity'] : 1, 1);
        $more = app(StockUnits::class)->nextToLeave($variant, $quantity - count($named), [...$taken, ...$named]);
        if (count($named) + $more->count() < $quantity) {
            throw ValidationException::withMessages(["lines.{$key}.quantity" => __('В наличии :count шт.: :title',
                ['count' => count($named) + $more->count(), 'title' => $variant->product?->title ?? '#'.$variant->id])]);
        }

        return [...$units->all(), ...$more->all()];
    }

    private function price(mixed $price, string $key): ?string
    {
        if ($price === null || $price === '') {
            return null;
        }
        if (! is_numeric($price) || (float) $price < 0 || (float) $price > 9999999999.99) {
            throw ValidationException::withMessages(["lines.{$key}.price" => __('Цена — число не меньше нуля.')]);
        }

        return (string) $price;
    }
}
