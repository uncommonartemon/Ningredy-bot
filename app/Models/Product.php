<?php

namespace App\Models;

use App\Jobs\DeleteUnreferencedMedia;
use App\Models\Concerns\InvalidatesStaleTextTranslations;
use App\Services\Catalog\StockUnits;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class Product extends Model
{
    use InvalidatesStaleTextTranslations;

    protected $fillable = [
        'translations',
        'category_id', 'brand_id', 'canonical_key', 'product_type', 'status', 'slug',
        'title', 'model', 'description', 'confidence', 'is_active', 'is_featured',
        'sort_order', 'published_at', 'card_attribute_keys', 'attention_at', 'attention_note',
    ];

    protected function casts(): array
    {
        return [
            'translations' => 'array',
            'card_attribute_keys' => 'array',
            'confidence' => 'decimal:4',
            'is_active' => 'boolean',
            'is_featured' => 'boolean',
            'published_at' => 'datetime',
            'attention_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleted(function (Product $product): void {
            DeleteUnreferencedMedia::dispatch('public', "products/{$product->id}", (int) $product->id);
        });
        // The books are a history: what was sold stays when its product is deleted or renamed.
        static::deleting(function (Product $product): void {
            app(StockUnits::class)->variantsLeaving($product->variants()->pluck('id')->all());
        });
        static::updated(function (Product $product): void {
            if ($product->wasChanged('title')) {
                app(StockUnits::class)->productRenamed($product);
            }
        });

        // The mark «ждёт решения» is its day; the note says what is to be decided (decision of 2026-12-12). Whoever
        // writes - a button, the chat - a note written on a product without the mark sets it, and the mark taken off
        // takes its note along. Nothing is assigned where nothing changes: a row older than the columns saves as before.
        static::saving(function (Product $product): void {
            $note = $product->attention_note;
            $clean = filled($note) ? trim((string) $note) : null;
            if ($clean !== $note) {
                $product->attention_note = $note = $clean;
            }
            if ($note === null || $product->attention_at !== null) {
                return;
            }
            if ($product->isDirty('attention_note') && ! $product->isDirty('attention_at')) {
                $product->attention_at = now();
            } else {
                $product->attention_note = null;
            }
        });

        static::creating(function (Product $product): void {
            if (blank($product->slug)) {
                $base = Str::slug($product->title) ?: 'product';
                $product->slug = Product::query()->where('slug', $base)->exists() ? $base.'-'.Str::lower(Str::random(6)) : $base;
            }

            if (blank($product->canonical_key)) {
                $identity = trim(($product->brand?->name ?? '').' '.($product->model ?: $product->title));
                $base = Str::slug($identity) ?: 'product';
                $product->canonical_key = Product::query()->where('canonical_key', $base)->exists()
                    ? $base.'-'.Str::lower(Str::random(6))
                    : $base;
            }
        });
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** Into another node of the catalog map; the product type follows a category that names one (2026-11-25). */
    public function moveToCategory(Category $category): void
    {
        $this->update(['category_id' => $category->id, 'product_type' => $category->product_type_affinity ?: $this->product_type]);
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function defaultVariant(): HasOne
    {
        return $this->hasOne(ProductVariant::class)->where('is_default', true);
    }

    public function attributes(): HasMany
    {
        return $this->hasMany(AttributeValue::class);
    }

    public function media(): HasMany
    {
        return $this->hasMany(ProductMedia::class)->orderByDesc('is_primary')->orderBy('sort_order');
    }

    public function primaryMedia(): HasOne
    {
        return $this->hasOne(ProductMedia::class)->where('is_primary', true);
    }

    public function catalogMedia(): HasOne
    {
        $selectedVariant = ProductVariant::query()->available()->select('id')
            ->whereColumn('product_variants.product_id', 'product_media.product_id')
            ->orderByDesc('is_default')->orderBy('id')->limit(1);

        return $this->hasOne(ProductMedia::class)
            ->where('type', 'image')
            ->whereIn('verification_status', ['verified', 'source_verified', 'manual'])
            ->where(fn (Builder $query) => $query->where('product_variant_id', $selectedVariant)->orWhereNull('product_variant_id'))
            ->orderByRaw('product_media.product_variant_id IS NULL')
            ->orderByDesc('is_primary')
            ->orderBy('sort_order')->orderBy('id');
    }

    public function sources(): HasMany
    {
        return $this->hasMany(ProductSource::class);
    }

    public function drafts(): HasMany
    {
        return $this->hasMany(ProductDraft::class, 'approved_product_id');
    }

    public function scopeVisibleInCatalog(Builder $query): Builder
    {
        return $query
            ->where($query->getModel()->qualifyColumn('status'), 'published')
            ->where($query->getModel()->qualifyColumn('is_active'), true);
    }

    /** On the storefront: published and not taken off sale. */
    public function isOnSale(): bool
    {
        return $this->status === 'published' && $this->is_active;
    }

    /**
     * Off the storefront with everything kept (operator's decision, 2026-11-11). The same product comes in
     * again, and its card, photos, characteristics and translations were paid for; deleting
     * is for a card that was a mistake.
     */
    public function takeOffSale(): void
    {
        $this->update(['is_active' => false]);
    }

    public function putBackOnSale(): void
    {
        $this->update(['is_active' => true, 'status' => 'published', 'published_at' => $this->published_at ?? now()]);
    }

    /** Products marked as waiting for a decision. */
    public function scopeAwaitingDecision(Builder $query): Builder
    {
        return $query->whereNotNull($query->getModel()->qualifyColumn('attention_at'));
    }

    /**
     * A reminder for whoever runs the shop (decision of 2026-12-12): the product waits for a decision - a count
     * that did not match, a price to think over - and is found in a list of its own until the mark is taken off.
     * A product marked already keeps its day: a changed note is the same wait.
     */
    public function markForAttention(?string $note = null): void
    {
        $this->update(['attention_at' => $this->attention_at ?? now(), 'attention_note' => $note]);
    }

    public function clearAttention(): void
    {
        $this->update(['attention_at' => null]);
    }
}
