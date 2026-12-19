<?php

namespace App\Models;

use App\Exceptions\CartRefused;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line of a cart (decision of 2026-12-17): an offer - a configuration - and how many pieces of it, one to ninety-nine.
 * Nothing about the offer is kept here: the line is read as the offer stands now, at today's price for whoever looks.
 * A configuration deleted from the shop takes its lines with it (the foreign key). The bounds hold whoever writes -
 * the storefront and the chat's database tool alike - so they live here, not in a form.
 */
class CartItem extends Model
{
    /** The most pieces one line asks for. */
    public const int MOST = 99;

    /** The most lines one cart holds. */
    public const int LINES = 50;

    protected $fillable = ['cart_id', 'product_variant_id', 'quantity'];

    protected $attributes = ['quantity' => 1];

    /** A change of a line is a change of its cart: it keeps the cart from being pruned. */
    protected $touches = ['cart'];

    protected function casts(): array
    {
        return ['quantity' => 'integer'];
    }

    protected static function booted(): void
    {
        static::saving(function (CartItem $item): void {
            $quantity = filter_var($item->getAttributes()['quantity'] ?? null, FILTER_VALIDATE_INT);
            if ($quantity === false || $quantity < 1 || $quantity > self::MOST) {
                throw CartRefused::quantity();
            }
            if (! $item->exists || $item->isDirty(['cart_id', 'product_variant_id'])) {
                $others = self::query()->where('cart_id', $item->cart_id)->when($item->exists, fn ($lines) => $lines->whereKeyNot($item->getKey()));
                if ((clone $others)->where('product_variant_id', $item->product_variant_id)->exists()) {
                    throw CartRefused::twice();
                }
                if ((! $item->exists || $item->isDirty('cart_id')) && $others->count() >= self::LINES) {
                    throw CartRefused::full();
                }
            }
        });
    }

    public function cart(): BelongsTo
    {
        return $this->belongsTo(Cart::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}
