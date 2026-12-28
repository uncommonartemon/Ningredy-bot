<?php

namespace App\Services\Catalog;

/**
 * The filter's cell of a value of a characteristic (`normalized_value`), and the only way to it (decision of 2026-12-27).
 * The saving of a value, the storefront's filter, the admin's list and the reading of a ticked or addressed value all ask
 * here, so a row that is offered is a row that can be ticked: the cell of a cell is the cell itself, for every text and
 * every kind of characteristic.
 *
 * An answer is the answer in any characteristic (`YesNo`), a number of a number characteristic the number and its unit
 * (`Measure`), a text of a text characteristic the text without its final note (`TextValue`). In a number or a yes/no
 * characteristic a value that is neither keeps its whole text: what the note says is why it was not read, and
 * «6000 MHz (XMP; base 4800 MHz)» cut to «6000 mhz» would name the row of the number.
 */
final class FilterCell
{
    /** Before a text whose own small letters, or whose cut to the column, would be read as a number or an answer. */
    private const string UNREAD = '…';

    /**
     * @param  ?string  $type  the characteristic's `data_type`
     * @param  ?string  $own  its unit (`default_unit`)
     * @param  ?string  $unit  the value's own unit, read when the text names none
     */
    public static function of(string $value, ?string $type, ?string $own = null, ?string $unit = null): string
    {
        return self::read($value, $type, $own, $unit)['cell'];
    }

    /**
     * The cell with what it was read from: the answer, or the number as `Measure::read()` gives it.
     *
     * @return array{cell: string, answer: ?bool, number: ?array<string, mixed>}
     */
    public static function read(string $value, ?string $type, ?string $own = null, ?string $unit = null): array
    {
        $value = TextValue::trimmed($value);
        $answer = self::answer($value, $type);
        if ($answer !== null) {
            return ['cell' => YesNo::key($answer), 'answer' => $answer, 'number' => null];
        }
        $number = $type === 'number' ? Measure::read($value, $unit, $own) : null;
        if ($number !== null) {
            // As a cell reads it, without the value's own unit beside it: a lone «b» says no unit, so «5» in B is «5».
            return ['cell' => Measure::cell($number['cell'], null, $own) ?? $number['cell'], 'answer' => null, 'number' => $number];
        }
        // «Yes. (XMP)» without its note would be an answer, «1024 Gb» in small letters a terabyte, a long text cut to the
        // column whatever its beginning says: a text that is neither never takes the cell of one.
        $isRead = fn (string $cell): bool => self::answer($cell, $type) !== null || ($type === 'number' && Measure::read($cell, null, $own) !== null);
        $cell = self::isText($type) ? TextValue::cell($value) : TextValue::whole($value);
        $cell = $isRead($cell) ? TextValue::whole($value) : $cell;

        return ['cell' => $isRead($cell) ? TextValue::whole(self::UNREAD.$cell) : $cell, 'answer' => null, 'number' => null];
    }

    /** The words a value's row is named by, when it is no answer and no number: without the note where the cell has none. */
    public static function bare(string $value, ?string $type): string
    {
        return self::note($value, $type) !== null ? TextValue::bare($value) : TextValue::trimmed($value);
    }

    /** The note of a value that is no part of its cell; null where the whole text is the cell. */
    public static function note(string $value, ?string $type): ?string
    {
        return self::isText($type) && self::answer(TextValue::bare($value), $type) === null ? TextValue::note($value) : null;
    }

    private static function answer(string $value, ?string $type): ?bool
    {
        return YesNo::read($value, digits: $type === 'boolean');
    }

    private static function isText(?string $type): bool
    {
        return ! in_array($type, ['number', 'boolean'], true);
    }
}
