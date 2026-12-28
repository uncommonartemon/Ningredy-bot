<?php

namespace App\Models;

use App\Models\Concerns\GeneratesCatalogCode;
use App\Services\Catalog\AttributeDictionary;
use App\Services\Catalog\YesNo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class AttributeDefinition extends Model
{
    use GeneratesCatalogCode;

    protected function catalogCodeColumn(): string
    {
        return 'key';
    }

    protected function catalogCodeSource(): string
    {
        return 'label';
    }

    /**
     * Codes that name one sellable item. They stay on the product page but are
     * not storefront filters: a checkbox per part number is the catalog again.
     */
    public const IDENTIFIER_KEYS = ['sku', 'mpn', 'gtin', 'ean', 'upc'];

    public static function filterableByDefault(?string $key): bool
    {
        return ! in_array($key, self::IDENTIFIER_KEYS, true);
    }

    protected $fillable = [
        'key', 'label', 'data_type', 'default_unit', 'is_filterable', 'is_variant', 'sort_order', 'translations', 'attribute_group_id',
        'aliases',
    ];

    protected function casts(): array
    {
        return ['is_filterable' => 'boolean', 'is_variant' => 'boolean', 'translations' => 'array', 'aliases' => 'array'];
    }

    protected static function booted(): void
    {
        // A language's field left empty in the admin is no name at all: the bot fills it later.
        static::saving(function (AttributeDefinition $definition): void {
            if ($definition->isDirty('translations')) {
                $definition->translations = array_filter($definition->translations ?? [],
                    fn (mixed $name): bool => is_string($name) && trim($name) !== '') ?: null;
            }
            // Other names are kept in the dictionary's form, once each, never the characteristic's own key or name.
            if ($definition->isDirty('aliases') || $definition->isDirty('key') || $definition->isDirty('label')) {
                $own = [AttributeDictionary::normalize((string) $definition->key), AttributeDictionary::normalize((string) $definition->label)];
                $definition->aliases = collect((array) ($definition->aliases ?? []))
                    ->filter(fn (mixed $name): bool => is_string($name))
                    ->map(fn (string $name): string => mb_substr(AttributeDictionary::normalize($name), 0, 255))
                    ->filter(fn (string $name): bool => $name !== '' && ! in_array($name, $own, true))
                    ->unique()->values()->all() ?: null;
            }
        });
        // A new type or unit changes how every value of the characteristic reads (decision of 2026-12-17): a number of a
        // text characteristic was no number, «1 TB» of one in GB is 1024. Its values are read again, in the save's own
        // transaction (save()).
        static::updated(function (AttributeDefinition $definition): void {
            if ($definition->wasChanged(['data_type', 'default_unit'])) {
                $definition->readValuesAgain();
            }
        });
        // The dictionary reads every characteristic once per request; any change makes it read them again.
        static::saved(fn () => app(AttributeDictionary::class)->forget());
        static::deleted(fn () => app(AttributeDictionary::class)->forget());
    }

    /** A save that changes the type or the unit writes the characteristic and its values read again, or nothing. */
    public function save(array $options = []): bool
    {
        return $this->exists && $this->isDirty(['data_type', 'default_unit'])
            ? DB::transaction(fn (): bool => parent::save($options))
            : parent::save($options);
    }

    /**
     * Every value read again by the rules of reading - its cell, answer and number - as this characteristic now is.
     * Quietly, in chunks: nobody edited the values, and their texts stay as written (only a bare answer, «1» of a
     * characteristic that became yes/no, is written as the catalog writes answers, and a bare number in a unit said for
     * the new one, «3200 MHz» of a characteristic that is now in MT/s, in that one).
     */
    public function readValuesAgain(): void
    {
        $this->values()->chunkById(500, function ($values): void {
            foreach ($values as $value) {
                $value->read($this);
                if ($value->isDirty()) {
                    $value->timestamps = false;
                    $value->saveQuietly();
                }
            }
        });
    }

    /** What a value of the characteristic is, in the words an agent reads beside its key: «number in MT/s», «yes/no», «text». */
    public function kind(): string
    {
        $unit = trim((string) $this->default_unit);

        return match ($this->data_type) {
            'number' => $unit === '' ? 'number' : 'number in '.$unit,
            'boolean' => 'yes/no',
            default => 'text',
        };
    }

    /** Whether every value is an answer («Yes, 2 slots», «No», «1»): a characteristic is of the yes/no type only then. */
    public function everyValueAnswers(): bool
    {
        return $this->values()->pluck('value')->every(fn (mixed $value): bool => YesNo::read((string) $value, digits: true) !== null);
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class)->withPivot(['is_required', 'sort_order']);
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(AttributeGroup::class, 'attribute_group_id');
    }

    public function values(): HasMany
    {
        return $this->hasMany(AttributeValue::class);
    }
}
