<?php

namespace App\Services\Catalog;

use App\Models\AppSetting;
use InvalidArgumentException;

/**
 * The owner's own number for the turnover of a calendar year (decision of 2026-12-30): the books say how much is left to
 * it. Nobody's number until it is set, on the page «Учёт» or from the chat; it is in the currency the books are kept in.
 */
final class YearThreshold
{
    public const string SETTING = 'books.year_threshold';

    public const float MAX = 9999999999.99;

    public static function value(): ?float
    {
        $stored = AppSetting::valueFor(self::SETTING);

        return is_numeric($stored) && (float) $stored > 0 ? (float) $stored : null;
    }

    /** Saves the number, or forgets it when nothing is given; anything that is no sum is refused and nothing changes. */
    public static function save(mixed $threshold): ?float
    {
        $given = filled($threshold) ? $threshold : null;
        if ($given !== null && (! is_numeric($given) || (float) $given <= 0 || (float) $given > self::MAX)) {
            throw new InvalidArgumentException('Порог оборота за год — сумма больше нуля и не больше '.number_format(self::MAX, 2, ',', ' ').'.');
        }
        AppSetting::put(self::SETTING, $given === null ? null : (string) round((float) $given, 2));

        return self::value();
    }
}
