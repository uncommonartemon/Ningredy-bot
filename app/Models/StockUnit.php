<?php

namespace App\Models;

use App\Services\Catalog\Sales;
use App\Services\Catalog\StockUnits;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

/**
 * One physical item (operator, 2026-11-11): its own number, what it was bought for, when, from
 * whom and by which paper, and what became of it. Every item the shop had stays as a row: the
 * rows are the history of purchases (decision of 2026-11-30). Kept for the shop's own books; the storefront never shows it.
 * A unit without a configuration is one whose product was deleted from the catalog: it stays as history.
 * A sold unit is a line of a sale (decision of 2026-12-06): it keeps its own price, and the sale says to whom and when.
 * A unit written off left without a sale (decision of 2026-12-12): it says when and why itself.
 */
class StockUnit extends Model
{
    public const string IN_STOCK = 'in_stock';

    public const string SOLD = 'sold';

    public const string WRITTEN_OFF = 'written_off';

    public const array STATUSES = [self::IN_STOCK, self::SOLD, self::WRITTEN_OFF];

    /** The day a unit came in, for a query: the day of its purchase, or, when nobody wrote one, the day it was entered. */
    public const string CAME_ON = 'COALESCE(stock_units.purchased_at, stock_units.created_at)';

    protected $fillable = [
        'product_variant_id', 'serial_number', 'purchase_price', 'purchased_at', 'supplier', 'purchase_document', 'note', 'status', 'sold_at', 'sold_price',
        'written_off_at', 'write_off_reason', 'product_title', 'currency',
    ];

    protected $attributes = ['status' => self::IN_STOCK];

    protected function casts(): array
    {
        return ['purchase_price' => 'decimal:2', 'sold_price' => 'decimal:2', 'purchased_at' => 'date', 'sold_at' => 'datetime',
            'written_off_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        // A unit carries its product's name and currency: the books read them when the product is gone.
        static::creating(function (StockUnit $unit): void {
            // Its number is issued by the counter: unique, never given twice, and known before the unit is saved.
            $unit->code ??= app(StockUnits::class)->nextCode();
            if ($unit->product_title === null || $unit->currency === null) {
                $variant = $unit->variant()->with('product:id,title')->first();
                $unit->product_title ??= $variant?->product?->title;
                $unit->currency ??= $variant?->currency;
            }
        });
        // Whoever changes the state - a button, the form, the chat - the sale follows it: sold without a
        // price is sold at the configuration's, sold without a sale gets one of its own, dated now unless
        // a day was given; any other state has no sale to keep.
        static::saving(function (StockUnit $unit): void {
            // An item changes its offer within its product - another condition, another price (decision of
            // 2026-12-13) - and stays that product's: its name in the books and its sales are that product's.
            $from = $unit->exists ? $unit->getOriginal('product_variant_id') : null;
            if ($from !== null && $unit->product_variant_id !== null && $unit->isDirty('product_variant_id')
                && ProductVariant::query()->whereKey($from)->value('product_id') !== ProductVariant::query()->whereKey($unit->product_variant_id)->value('product_id')) {
                throw ValidationException::withMessages(['product_variant_id' => __('Штука остаётся у своего товара: перенести её можно только в другую конфигурацию того же товара.')]);
            }
            // A supplier is one of the list, spelt as the list spells it; a new name joins the list.
            if ($unit->isDirty('supplier')) {
                $unit->supplier = Supplier::named($unit->supplier);
            }
            if ($unit->status === self::SOLD) {
                $unit->sold_price ??= $unit->variant?->price;
                if ($unit->sale_id === null) {
                    $sale = app(Sales::class)->saleFor($unit);
                    $unit->sale_id = $sale->id;
                    $unit->sold_at = $sale->sold_at;
                }
                $unit->sold_at ??= $unit->sale?->sold_at ?? now();
            } else {
                $unit->sale_id = null;
                if ($unit->isDirty('status')) {
                    $unit->sold_at = null;
                    $unit->sold_price = null;
                }
            }
            // A write-off has a day (decision of 2026-12-12) and a reason (decision of 2026-12-30): written off without a
            // day is written off now, a day ahead of today is today, and without a reason it is refused, as is taking the
            // reason away. One already in the books without a reason stays as it is. In any other state there is no
            // write-off to describe.
            if ($unit->status === self::WRITTEN_OFF) {
                if ($unit->isDirty('status') || filled($unit->getOriginal('write_off_reason'))) {
                    StockUnits::whyWrittenOff($unit->write_off_reason, 'write_off_reason');
                }
                $unit->written_off_at = $unit->written_off_at === null || $unit->written_off_at->isFuture() ? now() : $unit->written_off_at;
                $unit->write_off_reason = filled($unit->write_off_reason) ? mb_substr(trim((string) $unit->write_off_reason), 0, 255) : null;
            } elseif ($unit->written_off_at !== null || $unit->write_off_reason !== null) {
                $unit->written_off_at = null;
                $unit->write_off_reason = null;
            }
        });
        // A unit that left the stock or came back changes its configuration's quantity.
        static::saved(function (StockUnit $unit): void {
            if ($unit->wasRecentlyCreated || $unit->wasChanged('status') || $unit->wasChanged('product_variant_id')) {
                app(StockUnits::class)->unitChanged($unit);
            }
            app(Sales::class)->unitSaved($unit);
        });
        static::deleted(function (StockUnit $unit): void {
            app(StockUnits::class)->unitChanged($unit);
            app(Sales::class)->forgetEmpty($unit->sale_id);
        });
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /** The same day as `CAME_ON`, for a unit in hand. */
    public function cameOn(): ?CarbonInterface
    {
        return $this->purchased_at ?? $this->created_at;
    }

    public function scopeInStock(Builder $query): Builder
    {
        return $query->where('status', self::IN_STOCK);
    }

    /** Nothing was written about the unit yet: it exists only because the quantity says so. */
    public function isBlank(): bool
    {
        return blank($this->serial_number) && $this->purchase_price === null && $this->purchased_at === null
            && blank($this->supplier) && blank($this->purchase_document) && blank($this->note);
    }
}
