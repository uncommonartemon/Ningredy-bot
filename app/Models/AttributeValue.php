<?php

namespace App\Models;

use App\Exceptions\CharacteristicRepeatsAColumnException;
use App\Services\Catalog\Measure;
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
        // Every writer passes here - the card's approval, the admin's form, the chat, the keeper.
        static::saving(function (AttributeValue $value): void {
            $definition = AttributeDefinition::query()->whereKey($value->attribute_definition_id)->first(['id', 'key', 'data_type', 'default_unit']);
            // A characteristic that repeats a column the shop keeps itself never says otherwise than the column, and the
            // condition is never a characteristic (decision of 2026-12-19): whoever writes, the value is refused here.
            if ($value->isDirty(['attribute_definition_id', 'value', 'product_id', 'product_variant_id'])
                && ($refusal = RepeatedColumns::refusal($definition?->key, (string) $value->value,
                    $value->product_id === null ? null : (int) $value->product_id,
                    $value->product_variant_id === null ? null : (int) $value->product_variant_id)) !== null) {
                throw new CharacteristicRepeatsAColumnException($refusal);
            }
            $value->read($definition);
        });
    }

    /**
     * The value read by the rules of reading, whoever writes it: its filter cell (`normalized_value`), its answer and
     * its number, by the type and the unit of its characteristic.
     */
    public function read(?AttributeDefinition $definition): void
    {
        $value = (string) $this->value;
        $type = $definition?->data_type;
        // «Да» and «Нет» are not text (decision of 2026-12-14): a value that begins with a yes/no
        // word is that answer, and its filter cell is the answer whatever the note after it says.
        $digits = $type === 'boolean' && in_array(trim($value), ['1', '0'], true);
        $answer = YesNo::read($value, $digits);
        // A number is a number (decision of 2026-12-17): a value of a characteristic of the type `number` that begins
        // with one number is that number, its unit and a note; its cell is the number and the unit, whatever the note
        // says, and its `numeric_value` the number in the characteristic's own unit. What a writer passed beside a
        // value that says otherwise does not stay; a value of another type, or one that is no number, has no number.
        $number = $answer === null && $type === 'number' ? Measure::read($value, $this->unit, $definition?->default_unit) : null;
        $this->boolean_value = $answer;
        $this->numeric_value = $number['numeric'] ?? null;
        if ($answer !== null) {
            $this->normalized_value = YesNo::key($answer);
        } elseif ($number !== null) {
            $this->normalized_value = $number['cell'];
        } else {
            // A value that is no answer or number any more leaves that cell: «Yes» edited to «RGB» is not «Да», and
            // «16 GB» of a characteristic that became text is its own row again. A text's cell is the text itself, as
            // long as the column holds, whatever cell a writer passed beside it.
            $this->normalized_value = mb_substr(Str::lower(trim($value)), 0, 255);
        }
        // A translation belongs to the English value it was made from. A
        // value edited by hand without a new translation shows in English
        // rather than next to a translation of what it used to say.
        // A bare number is read with its unit, and a unit in Cyrillic is translated with it
        // (CardTranslationState::valueText()): a new unit is a new text too.
        $newUnit = $this->isDirty('unit') && preg_match('/^[\d\s.,]+$/', trim($value)) === 1;
        if ($this->exists && ($this->isDirty('value') || $newUnit) && ! $this->isDirty('translations')) {
            $this->translations = null;
        }
        // The answer alone, in any language and case, is written as the catalog writes it, with its
        // word in every language of the card: a value with a note keeps its own words and translations.
        if ($answer !== null && YesNo::bare($value, $digits)) {
            $this->value = YesNo::word($answer, CatalogLocales::CONTENT_SOURCE);
            $this->translations = YesNo::translations($answer);
        }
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
