<?php

namespace App\Models;

use App\Services\Support\SiteHttps;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A cart with an address of its own (decision of 2026-12-17): `/cart/<code>`. Whoever has the address sees the cart and
 * can change it - the shop puts a set together and sends it, the customer changes it and sends the same address back,
 * as Shopify's cart permalinks and PCPartPicker's part lists do. The code is the cart's only key outside the shop: ten
 * characters drawn from a cryptographic source, from an alphabet without look-alikes (no 0/o, 1/l/i), so it can be read
 * aloud or typed from a screen. Nothing personal is in it; the customer who made it (`customer_id`) and the shop's
 * note (`note`, whom it was put together for) are for the shop only and never reach a page. A cart with neither is a
 * visitor's own, anonymous; the shop's list shows those apart.
 */
class Cart extends Model
{
    use MassPrunable;

    public const string ALPHABET = '23456789abcdefghjkmnpqrstuvwxyz';

    public const int CODE_LENGTH = 10;

    /** A cart nobody opened or changed for half a year goes; an empty one after a week. */
    public const int KEPT_DAYS = 180;

    public const int EMPTY_KEPT_DAYS = 7;

    protected $fillable = ['customer_id', 'note', 'seen_at'];

    /** For the shop only: a page never receives them, whatever turns the cart into an array. */
    protected $hidden = ['customer_id', 'note'];

    protected function casts(): array
    {
        return ['seen_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        // Whoever creates a cart - the storefront, the chat - gets a code from here, and it never changes after.
        static::creating(function (Cart $cart): void {
            $cart->code = self::newCode();
            $cart->seen_at ??= now();
        });
        static::updating(function (Cart $cart): void {
            if ($cart->isDirty('code')) {
                $cart->code = $cart->getOriginal('code');
            }
        });
        // Whom the cart is for, in the shop's words: spaces alone say nothing, so the cart stays a visitor's own.
        static::saving(function (Cart $cart): void {
            $note = is_string($cart->note) ? trim($cart->note) : $cart->note;
            $cart->note = $note === '' ? null : $note;
        });
    }

    /**
     * When the cart was last opened after it was made, as far as it is written (`Carts::seen()`: the first opening at
     * once, later ones once a day); null while nobody opened it. Making it is not opening it.
     */
    public function openedAt(): ?CarbonInterface
    {
        return $this->seen_at !== null && ($this->created_at === null || $this->seen_at->greaterThan($this->created_at)) ? $this->seen_at : null;
    }

    /** A cart nobody named: no customer of the shop and no words of whom it is for - a visitor's own, from the site. */
    public function isAnonymous(): bool
    {
        return $this->customer_id === null && $this->note === null;
    }

    /** @param  Builder<Cart>  $query */
    public function scopeAnonymous(Builder $query): Builder
    {
        return $query->whereNull('customer_id')->whereNull('note');
    }

    /**
     * Carts somebody is named for: the shop's own, put together for somebody, and the carts of customers of the shop.
     *
     * @param  Builder<Cart>  $query
     */
    public function scopeNamed(Builder $query): Builder
    {
        return $query->where(fn (Builder $named): Builder => $named->whereNotNull('customer_id')->orWhereNotNull('note'));
    }

    /** A code nobody has: ten characters of the alphabet, each from `random_int` (a cryptographic source). */
    public static function newCode(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < self::CODE_LENGTH; $i++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
        } while (self::query()->where('code', $code)->exists());

        return $code;
    }

    /** Whether a value can be a cart's code at all: a code that is not is as good as none, and is not looked up. */
    public static function wellFormed(mixed $code): bool
    {
        return is_string($code) && preg_match('/^['.self::ALPHABET.']{'.self::CODE_LENGTH.'}$/D', $code) === 1;
    }

    public function items(): HasMany
    {
        return $this->hasMany(CartItem::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** The cart's address, as it is sent. */
    public function url(): string
    {
        return SiteHttps::address('/cart/'.$this->code);
    }

    /**
     * Carts nobody opened or changed for half a year, and empty ones after a week (`model:prune`, daily). Opening a cart
     * writes `seen_at`, a change of a line touches `updated_at`; a cart is as old as the later of the two. Its lines go
     * with it by the foreign key.
     */
    public function prunable(): Builder
    {
        $quiet = fn (Builder $cart, int $days): Builder => $cart->where('updated_at', '<', now()->subDays($days))
            ->where(fn (Builder $seen): Builder => $seen->whereNull('seen_at')->orWhere('seen_at', '<', now()->subDays($days)));

        return static::query()->where(fn (Builder $cart): Builder => $quiet($cart, self::KEPT_DAYS)
            ->orWhere(fn (Builder $empty): Builder => $quiet($empty, self::EMPTY_KEPT_DAYS)->whereDoesntHave('items')));
    }
}
