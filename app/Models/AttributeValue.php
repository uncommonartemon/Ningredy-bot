<?php

namespace App\Models;

use App\Exceptions\CharacteristicRepeatsAColumnException;
use App\Services\Catalog\RepeatedColumns;
use App\Services\Catalog\YesNo;
use App\Services\Products\CatalogLocales;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class AttributeValue extends Model
{
    protected $fillable = [
        'attribute_definition_id', 'product_id', 'product_variant_id', 'value',
        'normalized_value', 'numeric_value', 'boolean_value', 'unit', 'translations',
    ];

    protected static function booted(): void
    {
        static::saving(function (AttributeValue $value): void {
            // A characteristic that repeats a column the shop keeps itself never says otherwise than the column, and the
            // condition is never a characteristic (decision of 2026-12-19): whoever writes, the value is refused here.
            if ($value->isDirty(['attribute_definition_id', 'value', 'product_id', 'product_variant_id'])
                && ($refusal = RepeatedColumns::refusal($value->definitionKey(), (string) $value->value,
                    $value->product_id === null ? null : (int) $value->product_id,
                    $value->product_variant_id === null ? null : (int) $value->product_variant_id)) !== null) {
                throw new CharacteristicRepeatsAColumnException($refusal);
            }
            // «Да» and «Нет» are not text (decision of 2026-12-14): a value that begins with a yes/no
            // word is that answer, and its filter cell is the answer whatever the note after it says.
            // Every writer passes here - the card's approval, the admin's form, the chat, the keeper.
            $digits = $value->readsDigits();
            $answer = YesNo::read((string) $value->value, $digits);
            $value->boolean_value = $answer;
            if ($answer !== null) {
                $value->normalized_value = YesNo::key($answer);
            } else {
                // A value that is no answer any more leaves the answer's cell: «Yes» edited to «RGB» is not «Да».
                $given = YesNo::ofKey($value->normalized_value) === null ? $value->normalized_value : null;
                $value->normalized_value = Str::lower(trim($given ?: $value->value));
            }
            // A translation belongs to the English value it was made from. A
            // value edited by hand without a new translation shows in English
            // rather than next to a translation of what it used to say.
            // A bare number is read with its unit, and a unit in Cyrillic is translated with it
            // (CardTranslationState::valueText()): a new unit is a new text too.
            $newUnit = $value->isDirty('unit') && preg_match('/^[\d\s.,]+$/', trim((string) $value->value)) === 1;
            if ($value->exists && ($value->isDirty('value') || $newUnit) && ! $value->isDirty('translations')) {
                $value->translations = null;
            }
            // The answer alone, in any language and case, is written as the catalog writes it, with its
            // word in every language of the card: a value with a note keeps its own words and translations.
            if ($answer !== null && YesNo::bare((string) $value->value, $digits)) {
                $value->value = YesNo::word($answer, CatalogLocales::CONTENT_SOURCE);
                $value->translations = YesNo::translations($answer);
            }
        });
    }

    /** The key of the value's characteristic, read for every value whose characteristic, text or owner changes. */
    private function definitionKey(): ?string
    {
        if ($this->relationLoaded('definition') && (int) $this->definition?->id === (int) $this->attribute_definition_id) {
            return $this->definition->key;
        }
        $key = AttributeDefinition::query()->whereKey($this->attribute_definition_id)->value('key');

        return is_string($key) ? $key : null;
    }

    /** A «1» or a «0» is an answer only of a characteristic of the yes/no type: «Number of slots: 1» is a number. */
    private function readsDigits(): bool
    {
        return in_array(trim((string) $this->value), ['1', '0'], true)
            && AttributeDefinition::query()->whereKey($this->attribute_definition_id)->value('data_type') === 'boolean';
    }

    protected function casts(): array
    {
        return ['numeric_value' => 'decimal:4', 'boolean_value' => 'boolean', 'translations' => 'array'];
    }

    public function definition(): BelongsTo
    {
        return $this->belongsTo(AttributeDefinition::class, 'attribute_definition_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}
