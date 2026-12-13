<?php

namespace App\Models;

use App\Services\Catalog\Sales;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as BaseBuilder;

/**
 * One deal (decision of 2026-12-06): when, to whom, how it was paid and by which paper. Its
 * lines are the units sold in it, each with its own price, so a sale and the books cannot
 * disagree. A sale keeps its buyer's name itself and outlives the customer and the products.
 */
class Sale extends Model
{
    public const string CASH = 'cash';

    public const string CARD = 'card';

    public const string TRANSFER = 'transfer';

    public const string OTHER = 'other';

    public const array PAYMENTS = [self::CASH, self::CARD, self::TRANSFER, self::OTHER];

    protected $fillable = [
        'sold_at', 'customer_id', 'buyer_name', 'buyer_contact', 'payment_method', 'document', 'note', 'currency',
    ];

    protected function casts(): array
    {
        return ['sold_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::saving(function (Sale $sale): void {
            $sale->sold_at ??= now();
            // A customer of the shop named as the buyer gives the sale their name and contact, unless it has its own.
            if ($sale->isDirty('customer_id') && ($customer = Customer::query()->find($sale->customer_id)) !== null) {
                $sale->buyer_name = filled($sale->buyer_name) ? $sale->buyer_name
                    : implode(', ', array_filter([$customer->name, $customer->company]));
                $sale->buyer_contact = filled($sale->buyer_contact) ? $sale->buyer_contact : ($customer->phone ?: $customer->email);
            }
        });
        static::created(function (Sale $sale): void {
            $sale->forceFill(['code' => self::codeFor((int) $sale->id)])->saveQuietly();
        });
        // A deal has one day: its units are sold when it is.
        static::updated(function (Sale $sale): void {
            if ($sale->wasChanged('sold_at')) {
                $sale->units()->toBase()->update(['sold_at' => $sale->sold_at]);
            }
        });
        // A sale goes away by its units going back to the stock; one that still has units stays.
        static::deleting(function (Sale $sale): bool {
            app(Sales::class)->cancel($sale);

            return ! $sale->units()->exists();
        });
    }

    public static function codeFor(int $id): string
    {
        return 'S-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }

    public function units(): HasMany
    {
        return $this->hasMany(StockUnit::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** The deal in money, counted from its units: how many, for how much, and what it earned over their purchase. */
    public function scopeWithMoney(Builder $query): Builder
    {
        $units = fn (string $sum): BaseBuilder => StockUnit::query()->toBase()
            ->selectRaw($sum)->whereColumn('stock_units.sale_id', 'sales.id');

        return $query->withCount('units')->addSelect([
            'total' => $units('coalesce(sum(sold_price), 0)'),
            // A unit without a purchase price is counted apart, not as a free one: it adds nothing to the profit.
            'profit' => $units('sum(sold_price - purchase_price)')->whereNotNull('purchase_price')->whereNotNull('sold_price'),
        ]);
    }

    /** Deals that cannot say what they earned: an item of theirs has no purchase price. */
    public function scopeWithoutPurchase(Builder $query): Builder
    {
        return $query->whereHas('units', fn (Builder $unit): Builder => $unit->whereNull('purchase_price'));
    }

    /** What was sold, by product: «Samsung PM9A1 ×2». */
    public function contents(): array
    {
        return $this->units->groupBy(fn (StockUnit $unit): string => $unit->product_title ?? '—')
            ->map(fn ($units, string $title): string => $units->count() > 1 ? $title.' ×'.$units->count() : $title)
            ->values()->all();
    }
}
