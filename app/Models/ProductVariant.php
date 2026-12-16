<?php

namespace App\Models;

use App\Exceptions\CodeHeldByAnotherProductException;
use App\Models\Concerns\InvalidatesStaleTextTranslations;
use App\Services\Catalog\StockUnits;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class ProductVariant extends Model
{
    use InvalidatesStaleTextTranslations;

    /** The name a card's only configuration gets when nothing names it (no colour). */
    public const DEFAULT_NAME = 'Базовая конфигурация';

    /**
     * What the storefront says about a configuration. «В наличии» and «нет» follow its units in stock by themselves
     * (`StockUnits`, decision of 2026-12-12); «предзаказ» and «уточнить» are words somebody chose for no item here.
     */
    public const string IN_STOCK = 'in_stock';

    public const string OUT_OF_STOCK = 'out_of_stock';

    public const string PREORDER = 'preorder';

    public const string UNKNOWN = 'unknown';

    /**
     * The configuration of another product that holds this SKU or EAN in this condition, the oldest one; null when the
     * code is empty or nobody else holds it. One code in one condition belongs to one product, while the product may
     * offer it in several configurations - another price, items of another batch (decision of 2026-12-13).
     */
    public static function holderOf(string $field, mixed $code, mixed $condition, mixed $productId, mixed $exceptId = null): ?self
    {
        if (! in_array($field, ['sku', 'gtin'], true) || blank($code) || ! is_scalar($code)) {
            return null;
        }

        return self::query()->with('product:id,title')
            ->where($field, (string) $code)->where('condition', filled($condition) ? (string) $condition : 'new')
            ->when(is_numeric($productId), fn (Builder $query): Builder => $query->where('product_id', '!=', (int) $productId))
            // A configuration moved to another product is not its own rival.
            ->when(is_numeric($exceptId), fn (Builder $query): Builder => $query->whereKeyNot((int) $exceptId))
            ->orderBy('id')->first();
    }

    protected $fillable = [
        'translations',
        'product_id', 'fingerprint', 'name', 'sku', 'mpn', 'gtin', 'color', 'condition',
        'price', 'compare_at_price', 'currency', 'stock_status', 'quantity',
        'warranty_months', 'is_default', 'is_active', 'group_prices', 'stock_units',
    ];

    /** True between the insert and the «saved» that follows it: the one save that is the configuration's first. */
    private bool $justInserted = false;

    /** The product form's rows for the units in stock, written once the configuration is saved. */
    private ?array $pendingStockUnits = null;

    /** Prices for groups of customers given with the configuration, written once it is saved. */
    private ?array $pendingGroupPrices = null;

    protected function casts(): array
    {
        return [
            'translations' => 'array',
            'price' => 'decimal:2',
            'compare_at_price' => 'decimal:2',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // Whoever writes - the form, a button, a card approved in the chat, the chat's database tool - a code already
        // held by another product in this condition is refused with that product named (decision of 2026-12-13).
        static::saving(function (ProductVariant $variant): void {
            if (! $variant->isDirty(['sku', 'gtin', 'condition', 'product_id'])) {
                return;
            }
            foreach (['sku', 'gtin'] as $field) {
                $holder = self::holderOf($field, $variant->getAttribute($field), $variant->condition, $variant->product_id, $variant->getKey());
                if ($holder !== null) {
                    throw new CodeHeldByAnotherProductException($field, $holder);
                }
            }
        });
        static::creating(function (ProductVariant $variant): void {
            if (blank($variant->fingerprint)) {
                $variant->fingerprint = sha1(implode('|', array_filter([
                    $variant->sku, $variant->mpn, $variant->gtin, $variant->name, $variant->color,
                    Str::uuid()->toString(),
                ])));
            }
        });
        // One configuration deleted by itself leaves the books what they know, as its product would.
        static::deleting(fn (ProductVariant $variant) => app(StockUnits::class)->variantsLeaving([(int) $variant->id]));
        static::created(function (ProductVariant $variant): void {
            $variant->justInserted = true;
        });
        static::saved(function (ProductVariant $variant): void {
            $variant->writePendingGroupPrices();
            // The quantity and the units in stock are the same number, whoever changed either.
            $rows = $variant->pendingStockUnits;
            $variant->pendingStockUnits = null;
            $inserted = $variant->justInserted;
            $variant->justInserted = false;
            app(StockUnits::class)->afterVariantSaved($variant, $rows, $inserted);
        });
    }

    public function stockUnits(): HasMany
    {
        return $this->hasMany(StockUnit::class);
    }

    /** The product form's rows for the units in stock; they are rows of their own, not a column. */
    public function setStockUnitsAttribute(mixed $rows): void
    {
        $this->pendingStockUnits = is_array($rows) ? $rows : [];
    }

    public function groupPrices(): HasMany
    {
        return $this->hasMany(CustomerGroupPrice::class);
    }

    /**
     * The admin form's «price for a group» fields: group id => price. They are not a column:
     * the prices are kept until the configuration itself is saved.
     */
    public function setGroupPricesAttribute(mixed $prices): void
    {
        $this->pendingGroupPrices = is_array($prices) ? $prices : [];
    }

    /** An empty price removes the group's own one, so the group sees the ordinary price again. */
    private function writePendingGroupPrices(): void
    {
        if ($this->pendingGroupPrices === null) {
            return;
        }
        $prices = $this->pendingGroupPrices;
        $this->pendingGroupPrices = null;
        foreach (CustomerGroup::query()->whereIn('id', array_keys($prices))->pluck('id') as $groupId) {
            $price = $prices[$groupId];
            if (is_numeric($price) && (float) $price >= 0) {
                $this->groupPrices()->updateOrCreate(['customer_group_id' => $groupId], ['price' => $price]);
            } else {
                $this->groupPrices()->where('customer_group_id', $groupId)->delete();
            }
        }
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function attributes(): HasMany
    {
        return $this->hasMany(AttributeValue::class);
    }

    public function media(): HasMany
    {
        return $this->hasMany(ProductMedia::class)->orderByDesc('is_primary')->orderBy('sort_order');
    }

    public function sources(): HasMany
    {
        return $this->hasMany(ProductSource::class);
    }

    public function scopeAvailable(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * The configurations the storefront offers (decision of 2026-12-14). An active configuration is offered unless it is
     * sold out. A sold-out one is offered only while its product has nothing else to offer, and then one stands for the
     * product - the main one, else the oldest: one-off items leave sold-out configurations behind, and a product sold
     * out keeps its page and its card instead of listing every offer it ever had. A configuration on preorder or with
     * its stock unknown is offered. `offeredAmong()` applies the same rule to configurations already loaded.
     */
    public function scopeOffered(Builder $query): Builder
    {
        $own = fn (string $column): string => $query->qualifyColumn($column);

        return $query->where($own('is_active'), true)->where(fn (Builder $offered): Builder => $offered
            ->where($own('stock_status'), '!=', self::OUT_OF_STOCK)
            ->orWhere(fn (Builder $standIn): Builder => $standIn
                ->whereNotExists(fn (QueryBuilder $selling) => $selling->selectRaw('1')->from('product_variants as selling')
                    ->whereColumn('selling.product_id', $own('product_id'))->where('selling.is_active', true)
                    ->where('selling.stock_status', '!=', self::OUT_OF_STOCK))
                ->where($own('id'), fn (QueryBuilder $first) => $first->select('first_active.id')->from('product_variants as first_active')
                    ->whereColumn('first_active.product_id', $own('product_id'))->where('first_active.is_active', true)
                    ->orderByDesc('first_active.is_default')->orderBy('first_active.id')->limit(1))));
    }

    /**
     * The order the storefront shows offers in (decision of 2026-12-14): the cheapest first and one without a price
     * last, then the main one, then the oldest. A card shows the first, and the price is what the buyer chooses by.
     * `offeredAmong()` sorts configurations already loaded the same way.
     */
    public function scopeCheapestFirst(Builder $query): Builder
    {
        $grammar = $query->getQuery()->getGrammar();

        return $query->orderByRaw($grammar->wrap($query->qualifyColumn('price')).' IS NULL')->orderBy($query->qualifyColumn('price'))
            ->orderByDesc($query->qualifyColumn('is_default'))->orderBy($query->qualifyColumn('id'));
    }

    /**
     * Of one product's configurations already in hand, the ones `scopeOffered()` gives, in the order `scopeCheapestFirst()`
     * gives: a card drawn from loaded configurations asks the database nothing. Configurations already narrowed to the
     * offered ones come back as they are.
     *
     * @param  Collection<int, self>  $variants
     * @return Collection<int, self>
     */
    public static function offeredAmong(Collection $variants): Collection
    {
        $active = $variants->filter(fn (self $variant): bool => (bool) $variant->is_active);
        $selling = $active->reject(fn (self $variant): bool => $variant->stock_status === self::OUT_OF_STOCK);
        $offered = $selling->isNotEmpty() ? $selling : $active->sortBy([['is_default', 'desc'], ['id', 'asc']])->take(1);

        return $offered->sortBy([
            fn (self $a, self $b): int => ($a->price === null) <=> ($b->price === null),
            fn (self $a, self $b): int => (float) $a->price <=> (float) $b->price,
            ['is_default', 'desc'],
            ['id', 'asc'],
        ])->values();
    }
}
