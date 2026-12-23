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

    /** Why the storefront does not show a product (`notShownReason()`). */
    public const string NOT_PUBLISHED = 'not_published';

    public const string OFF_SALE = 'off_sale';

    /**
     * On sale, and a configuration has a price, but no configuration with a price is switched on («Активен»): the price
     * is there, and switching that configuration on shows the product. Not «without a price».
     */
    public const string PRICED_VARIANT_INACTIVE = 'priced_variant_inactive';

    public const string NO_PRICE = 'no_price';

    /**
     * On sale, with an active configuration that has a price, and nothing to sell: no units in stock, nor a preorder
     * (decision of 2026-12-23). Nobody took it off: it comes back by itself when units arrive.
     */
    public const string SOLD_OUT = 'sold_out';

    protected $fillable = [
        'translations',
        'category_id', 'brand_id', 'canonical_key', 'product_type', 'status', 'slug',
        'title', 'model', 'description', 'confidence', 'is_active', 'show_sold_out', 'is_featured',
        'sort_order', 'published_at', 'card_attribute_keys', 'attention_at', 'attention_note',
    ];

    protected function casts(): array
    {
        return [
            'translations' => 'array',
            'card_attribute_keys' => 'array',
            'confidence' => 'decimal:4',
            'is_active' => 'boolean',
            'show_sold_out' => 'boolean',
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

    public function sources(): HasMany
    {
        return $this->hasMany(ProductSource::class);
    }

    public function drafts(): HasMany
    {
        return $this->hasMany(ProductDraft::class, 'approved_product_id');
    }

    /**
     * The shop's switch (decision of 2026-11-11): published and not taken off sale. It says what the shop sells, not what
     * the storefront shows: that is `scopeVisibleInCatalog()`.
     */
    public function scopeOnSale(Builder $query): Builder
    {
        return $query
            ->where($query->getModel()->qualifyColumn('status'), 'published')
            ->where($query->getModel()->qualifyColumn('is_active'), true);
    }

    /**
     * What the storefront shows (decisions of 2026-12-19 and 2026-12-23): a product on sale with something to sell - an
     * active configuration with a price that has units in stock or is on preorder (`ProductVariant::scopeSellable()`).
     * A product without a price or without units stays in the admin, in the stock and in the chat, and appears on the
     * site by itself when it gets them; nothing is taken off sale. The ordinary price decides for everyone: a group's
     * price does not show a product that has none.
     *
     * The rare exception is set by hand: with `show_sold_out` a product that has a price stays on the site without
     * units, «out of stock» (`ProductVariant::scopeOffered()` gives the one configuration that stands for it).
     */
    public function scopeVisibleInCatalog(Builder $query): Builder
    {
        return $query->onSale()->whereHas('variants', fn (Builder $variant): Builder => $variant->available()->priced()
            ->where(fn (Builder $shown): Builder => $shown->sellable()->orWhere($query->getModel()->qualifyColumn('show_sold_out'), true)));
    }

    /**
     * Products on sale that the storefront does not show for want of a price: no configuration has one, so they wait
     * for one. A product whose configuration with a price is switched off does not wait for a price
     * (`PRICED_VARIANT_INACTIVE`).
     */
    public function scopeWaitingForPrice(Builder $query): Builder
    {
        return $query->onSale()->whereDoesntHave('variants', fn (Builder $variant): Builder => $variant->priced());
    }

    /**
     * Products on sale that the storefront does not show for want of units (`SOLD_OUT`): a price is there, there is
     * nothing to sell, and nobody asked to show the product all the same. They wait for a purchase.
     */
    public function scopeWaitingForUnits(Builder $query): Builder
    {
        return $query->onSale()->where($query->getModel()->qualifyColumn('show_sold_out'), false)
            ->whereHas('variants', fn (Builder $variant): Builder => $variant->available()->priced())
            ->whereDoesntHave('variants', fn (Builder $variant): Builder => $variant->sellable());
    }

    /**
     * Each product read, in the same query, with the three facts that decide whether the storefront shows it besides
     * the switches: a configuration there is something to sell of (`has_something_to_sell`), an active one with a price
     * (`has_priced_offer`), and one with a price at all, switched on or not (`has_priced_variant`). A list that says
     * for every row whether the site shows it, and why not, asks nothing more per row.
     */
    public function scopeWithPricedOffer(Builder $query): Builder
    {
        return $query->withExists([
            'variants as has_something_to_sell' => fn (Builder $variant): Builder => $variant->sellable(),
            'variants as has_priced_offer' => fn (Builder $variant): Builder => $variant->available()->priced(),
            'variants as has_priced_variant' => fn (Builder $variant): Builder => $variant->priced(),
        ]);
    }

    /**
     * The shop's switch: published and not taken off sale. Whether the storefront shows the product is `isShownOnSite()`;
     * the two differ for a product without a price and for one without units.
     */
    public function isOnSale(): bool
    {
        return $this->status === 'published' && $this->is_active;
    }

    /**
     * Whether there is something to sell of the product (`ProductVariant::scopeSellable()`). Read from
     * `has_something_to_sell` when the query asked for it (`withPricedOffer()`), else asked of the database: loaded
     * configurations may be narrowed by a filter, or older than a save of the form.
     */
    public function hasSomethingToSell(): bool
    {
        if (array_key_exists('has_something_to_sell', $this->attributes)) {
            return (bool) $this->attributes['has_something_to_sell'];
        }

        return $this->variants()->sellable()->exists();
    }

    /**
     * Whether any configuration has units in stock, for sale or not. A sold-out product may have some - on a configuration
     * switched off, without a price or marked «нет» by hand: then no arrival brings it back to the site, that does.
     */
    public function hasUnits(): bool
    {
        return $this->variants()->where('quantity', '>', 0)->exists();
    }

    /**
     * Whether the product has an active configuration with a price, sold out or not. Read from `has_priced_offer` when
     * the query asked for it (`withPricedOffer()`), else asked of the database, as `hasSomethingToSell()` is.
     */
    public function hasPricedOffer(): bool
    {
        if (array_key_exists('has_priced_offer', $this->attributes)) {
            return (bool) $this->attributes['has_priced_offer'];
        }

        return $this->variants()->available()->priced()->exists();
    }

    /**
     * Whether a configuration has a price, switched on or not. Read from `has_priced_variant` when the query asked for
     * it (`withPricedOffer()`), else asked of the database, as `hasSomethingToSell()` is.
     */
    public function hasPricedVariant(): bool
    {
        if (array_key_exists('has_priced_variant', $this->attributes)) {
            return (bool) $this->attributes['has_priced_variant'];
        }

        return $this->variants()->priced()->exists();
    }

    /** Whether the storefront shows the product: the same rule as `scopeVisibleInCatalog()`, for one product. */
    public function isShownOnSite(): bool
    {
        return $this->notShownReason() === null;
    }

    /**
     * Why the storefront does not show the product, or null when it does, in this order: `not_published` (a card not
     * published), `off_sale` (taken off sale), `priced_variant_inactive` (on sale, a configuration has a price but none
     * of those is switched on), `no_price` (on sale, no configuration has a price), and last `sold_out` (on sale, with a
     * price, and nothing to sell; `show_sold_out` keeps such a product on the site). A product that has neither a price
     * nor units is told about its price: units alone would not bring it back.
     */
    public function notShownReason(): ?string
    {
        return match (true) {
            $this->status !== 'published' => self::NOT_PUBLISHED,
            ! $this->is_active => self::OFF_SALE,
            $this->hasSomethingToSell() => null,
            $this->hasPricedOffer() => $this->show_sold_out ? null : self::SOLD_OUT,
            $this->hasPricedVariant() => self::PRICED_VARIANT_INACTIVE,
            default => self::NO_PRICE,
        };
    }

    /**
     * Whether the cure of `$reason` - a price for `no_price`, switching the configuration on for
     * `priced_variant_inactive` - is all the product needs to appear on the site. Without units it is not (decision of
     * 2026-12-23): the product would then wait for them as `sold_out`, so a text that names the cure must name the
     * units too. A preorder needs none, nor does a product shown without units on purpose.
     */
    public function cureShowsIt(string $reason): bool
    {
        return $this->show_sold_out || $this->variants()->get()->contains(fn (ProductVariant $variant): bool => $variant->hasStockToOffer()
            && ($reason === self::PRICED_VARIANT_INACTIVE ? $variant->isPriced() : (bool) $variant->is_active));
    }

    /**
     * The product's place on the storefront as the chat's tools report it: `on_sale` is the shop's switch,
     * `shown_on_site` what the site really shows, and `not_shown_reason` why not.
     *
     * @return array{on_sale: bool, shown_on_site: bool, not_shown_reason: ?string}
     */
    public function siteState(): array
    {
        $reason = $this->notShownReason();

        return ['on_sale' => $this->isOnSale(), 'shown_on_site' => $reason === null, 'not_shown_reason' => $reason];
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
