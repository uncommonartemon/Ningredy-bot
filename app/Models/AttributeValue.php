<?php

namespace App\Models;

use App\Exceptions\CharacteristicRepeatsAColumnException;
use App\Services\Catalog\FilterCell;
use App\Services\Catalog\Measure;
use App\Services\Catalog\RepeatedColumns;
use App\Services\Catalog\TextValue;
use App\Services\Catalog\YesNo;
use App\Services\Products\CatalogLocales;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttributeValue extends Model
{
    protected $fillable = [
        'attribute_definition_id', 'product_id', 'product_variant_id', 'value',
        'normalized_value', 'numeric_value', 'boolean_value', 'unit', 'translations',
    ];

    /** Whether a writer named the translations since the last save: the same ones given again are not a change of the column. */
    private bool $translationsGiven = false;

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
        $read = FilterCell::read($value, $type, $definition?->default_unit, $this->unit);
        $answer = $read['answer'];
        // A number is a number (decision of 2026-12-17): a value of a characteristic of the type `number` that begins
        // with one number is that number, its unit and a note; its cell is the number and the unit, whatever the note
        // says, and its `numeric_value` the number in the characteristic's own unit. What a writer passed beside a
        // value that says otherwise does not stay; a value of another type, or one that is no number, has no number.
        $number = $read['number'];
        $this->boolean_value = $answer;
        $this->numeric_value = $number['numeric'] ?? null;
        // The cell is the value's own (`FilterCell`), whatever a writer passed beside it: a value that is no answer or number
        // any more leaves that cell - «Yes» edited to «RGB» is not «Да», «16 GB» of a characteristic that became text is
        // its own row again.
        $this->normalized_value = $read['cell'];
        // A translation belongs to the English value it was made from. A
        // value edited by hand without a new translation shows in English
        // rather than next to a translation of what it used to say.
        // A writer that gives translations with the new text keeps them, also when they are the ones it had
        // (decision of 2026-12-27): «16GB» corrected to «16 GB» is still «16 ГБ».
        if ($this->exists && ! $this->translationsGiven && ! $this->isDirty('translations')
            && ! self::sameText($value, $this->unit, (string) $this->getOriginal('value'), $this->getOriginal('unit'))) {
            $this->translations = null;
        }
        // The answer alone, in any language and case, is written as the catalog writes it, with its
        // word in every language of the card: a value with a note keeps its own words and translations.
        if ($answer !== null && YesNo::bare($value, $digits)) {
            $this->value = YesNo::word($answer, CatalogLocales::CONTENT_SOURCE);
            $this->translations = YesNo::translations($answer);
        }
        // So is a bare number in a unit said for the characteristic's own (decision of 2026-12-27): «3200 MHz» of one measured in
        // MT/s is «3200 MT/s». A number and a Latin unit need no translation. With a note the words stay as written.
        if ($number !== null && $number['said'] && $number['bare']) {
            $this->value = Measure::label($number['cell'], CatalogLocales::CONTENT_SOURCE, $definition?->default_unit);
            $this->translations = null;
        }
        if ($number !== null && Measure::saidFor($this->unit, $definition?->default_unit)) {
            $this->unit = $definition?->default_unit;
        }
        $this->translationsGiven = false;
    }

    /**
     * Whether two values read as one text, for their translations. A bare number is read with its unit, and a unit in
     * Cyrillic is translated with it (CardTranslationState::valueText()): a new unit is a new text too.
     */
    public static function sameText(string $value, ?string $unit, string $other, ?string $otherUnit): bool
    {
        return $value === $other && ((string) $unit === (string) $otherUnit || preg_match('/^[\d\s.,]+$/', trim($value)) !== 1);
    }

    /**
     * Whether two characteristics of a draft's card say the same under the same name, so the translations of one are the
     * other's. Null for a characteristic the card does not have.
     *
     * @param  ?array<string, mixed>  $one
     * @param  ?array<string, mixed>  $other
     */
    public static function sameSpecification(?array $one, ?array $other): bool
    {
        return ($one['name'] ?? null) === ($other['name'] ?? null) && ($one['value'] ?? null) === ($other['value'] ?? null)
            && self::sameText((string) ($one['value'] ?? ''), $one['unit'] ?? null, (string) ($other['value'] ?? ''), $other['unit'] ?? null);
    }

    /**
     * Translations a writer names are given, whatever they say; the ones it does not name belong to the text they were made from.
     * A value is kept without the spaces and the unseen characters around it, whoever writes it.
     */
    public function setAttribute($key, $value)
    {
        $this->translationsGiven = $this->translationsGiven || $key === 'translations';

        return parent::setAttribute($key, $key === 'value' && is_string($value) ? TextValue::trimmed($value) : $value);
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
