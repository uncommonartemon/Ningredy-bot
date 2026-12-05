<?php

namespace App\Services\Catalog;

use App\Models\AppSetting;
use InvalidArgumentException;

/**
 * How many products the catalog shows at once and adds with every further portion (decision of
 * 2026-12-05, in place of pages and the visitor's own page size). The shop sets the number in
 * the admin («Настройки → Витрина») or from the chat. The catalog page shows the first portion,
 * adds the next ones by itself while the visitor scrolls and then offers them by a button, so
 * the foot of the page stays reachable.
 */
final class CatalogPortion
{
    public const SETTING = 'storefront.catalog_portion';

    public const DEFAULT = 24;

    public const MIN = 6;

    public const MAX = 60;

    public static function size(): int
    {
        $stored = AppSetting::valueFor(self::SETTING);

        return is_numeric($stored) ? max(self::MIN, min(self::MAX, (int) $stored)) : self::DEFAULT;
    }

    /** Saves the number; one outside the range is refused and nothing changes. */
    public static function save(mixed $size): int
    {
        if (! (is_int($size) || (is_string($size) && ctype_digit(trim($size))))) {
            throw new InvalidArgumentException('Число товаров в порции каталога — целое, от '.self::MIN.' до '.self::MAX.'.');
        }
        $size = (int) $size;
        if ($size < self::MIN || $size > self::MAX) {
            throw new InvalidArgumentException('В порции каталога от '.self::MIN.' до '.self::MAX.' товаров, задано '.$size.'.');
        }
        AppSetting::put(self::SETTING, (string) $size);

        return $size;
    }
}
