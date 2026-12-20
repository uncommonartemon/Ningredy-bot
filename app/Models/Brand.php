<?php

namespace App\Models;

use App\Models\Concerns\GeneratesCatalogCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use RuntimeException;

class Brand extends Model
{
    use GeneratesCatalogCode;

    protected $fillable = ['name', 'slug', 'country', 'country_translations', 'website_url', 'is_active', 'aliases'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'country_translations' => 'array', 'aliases' => 'array'];
    }

    protected static function booted(): void
    {
        static::saving(function (Brand $brand): void {
            // A translation belongs to the country it was made from; the names' schedule makes new ones.
            if ($brand->exists && $brand->isDirty('country') && ! $brand->isDirty('country_translations')) {
                $brand->country_translations = null;
            }
            if ($brand->isDirty('country_translations')) {
                $brand->country_translations = array_filter($brand->country_translations ?? [],
                    fn (mixed $name): bool => is_string($name) && trim($name) !== '') ?: null;
            }
            // Other spellings are kept as written, once each, never the brand's own name (decision of 2026-12-19).
            if ($brand->isDirty('aliases') || $brand->isDirty('name')) {
                $own = self::spelling((string) $brand->name);
                $brand->aliases = collect((array) ($brand->aliases ?? []))
                    ->filter(fn (mixed $name): bool => is_string($name))
                    ->map(fn (string $name): string => mb_substr(trim((string) preg_replace('/\s+/u', ' ', $name)), 0, 255))
                    ->filter(fn (string $name): bool => $name !== '' && self::spelling($name) !== $own)
                    ->unique(fn (string $name): string => self::spelling($name))->values()->all() ?: null;
            }
            // One maker is one brand, whoever writes - the form, the chat, a list of corrections: a name another brand
            // already answers to is that brand, not a second one.
            if ($brand->isDirty('name') || $brand->isDirty('aliases')) {
                foreach ([(string) $brand->name, ...((array) ($brand->aliases ?? []))] as $name) {
                    $other = self::spelledAs($name, $brand->exists ? (int) $brand->id : null);
                    if ($other !== null) {
                        throw new RuntimeException(__('«:name» — это бренд «:other»: один производитель — один бренд.', ['name' => $name, 'other' => $other->name]));
                    }
                }
            }
        });
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * The brand a name means, as the catalog keeps it: its own name or another spelling it was given, written in any
     * letter case and with any signs between the words; a name nobody spells so becomes a brand of its own. Whoever
     * names a brand - an approved card, the chat - names one from the list (decision of 2026-12-19). Nothing is guessed
     * by likeness: «Western Digital Corp» is not «Western Digital».
     */
    public static function named(?string $name): ?self
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $name));
        if ($name === '') {
            return null;
        }

        // A new brand gets the address its name makes, as cards always made it.
        return self::spelledAs($name) ?? self::query()->create(['name' => mb_substr($name, 0, 255),
            'slug' => mb_substr(self::spelling($name), 0, 255), 'is_active' => true]);
    }

    /** Whether this brand is written so: its name, its address (cards were matched by it) or one of its other spellings. */
    public function spells(string $name): bool
    {
        $spelling = self::spelling($name);

        return $spelling !== '' && ($spelling === (string) $this->slug
            || in_array($spelling, array_map(self::spelling(...), [(string) $this->name, ...((array) ($this->aliases ?? []))]), true));
    }

    /** The brand that answers to a name, the oldest of them; null when none does. */
    public static function spelledAs(string $name, ?int $except = null): ?self
    {
        $spelling = self::spelling($name);
        if ($spelling === '') {
            return null;
        }

        return self::query()->when($except !== null, fn ($query) => $query->whereKeyNot($except))->orderBy('id')->get()
            ->first(fn (self $brand): bool => $brand->spells($name));
    }

    /** What two writings of one brand name have in common: the address a name makes, as cards were matched before. */
    private static function spelling(string $name): string
    {
        $name = trim($name);

        return $name === '' ? '' : (Str::slug($name) ?: 'brand-'.sha1(Str::lower($name)));
    }
}
