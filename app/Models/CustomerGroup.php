<?php

namespace App\Models;

use App\Services\Support\SiteHttps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Customers who see prices of their own (operator, 2026-11-11). Its invitation link is the
 * only way to sign up: whoever opens it becomes a customer of this group.
 */
class CustomerGroup extends Model
{
    protected $fillable = ['name', 'invite_code', 'is_active', 'registration_open', 'note', 'sort_order'];

    protected $attributes = ['is_active' => true, 'registration_open' => true, 'sort_order' => 0];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'registration_open' => 'boolean', 'sort_order' => 'integer'];
    }

    protected static function booted(): void
    {
        static::creating(function (CustomerGroup $group): void {
            $group->name = trim((string) $group->name);
            if (blank($group->invite_code)) {
                $group->invite_code = self::newInviteCode();
            }
        });
    }

    public static function newInviteCode(): string
    {
        return Str::lower(Str::random(24));
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    public function prices(): HasMany
    {
        return $this->hasMany(CustomerGroupPrice::class);
    }

    /**
     * The link a new customer of this group signs up through, at the address the shop is reached by from outside: it is
     * copied in the admin and sent from the chat, and is the same in both (decision of 2026-12-22).
     */
    public function inviteUrl(): string
    {
        $path = '/account/join/'.$this->invite_code;

        return ($base = AppSetting::publicAddress()) === null ? SiteHttps::address($path) : $base.$path;
    }

    /** Replaces the link: the one sent before leads nowhere from now on, and whoever signed up by it stays in the group. */
    public function renewInvitation(): void
    {
        $this->update(['invite_code' => self::newInviteCode()]);
    }

    /** Whether the link still lets someone in. */
    public function acceptsRegistration(): bool
    {
        return $this->is_active && $this->registration_open;
    }
}
