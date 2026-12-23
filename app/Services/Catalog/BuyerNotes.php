<?php

namespace App\Services\Catalog;

use App\Models\AppSetting;
use App\Services\Products\CatalogLocales;
use App\Services\Products\ProductCondition;
use InvalidArgumentException;

/**
 * What only the shop can tell a buyer beside a price (decision of 2026-12-23): whether its prices include VAT, what each
 * condition means here, and how the goods are delivered or collected. Set in the admin («Настройки → Витрина») or from the
 * chat; a product's page shows what is filled and has no place for the rest. The words are the shop's own: nothing here
 * has a default, because a default would be a promise nobody made.
 */
final class BuyerNotes
{
    public const SETTING = 'storefront.buyer_notes';

    /** Every field, in the order the admin and the chat name them. */
    public const FIELDS = ['vat', 'conditions', 'delivery'];

    /** A price with VAT and a price without it; anything else is «not said». */
    public const VAT = ['with', 'without'];

    /** One sentence, not a page of terms. */
    public const LENGTH = 200;

    /**
     * Everything stored, the texts by language; what nobody wrote is not among them.
     *
     * @return array{vat: ?string, conditions: array<string, array<string, string>>, delivery: array<string, string>}
     */
    public static function get(): array
    {
        $stored = json_decode((string) AppSetting::valueFor(self::SETTING), true);
        $stored = is_array($stored) ? $stored : [];
        $words = fn (mixed $texts): array => array_filter(array_intersect_key((array) $texts, CatalogLocales::STOREFRONT_OPTIONS),
            fn (mixed $text): bool => is_string($text) && $text !== '');

        return [
            'vat' => in_array($stored['vat'] ?? null, self::VAT, true) ? $stored['vat'] : null,
            'conditions' => array_filter(array_map($words, array_intersect_key((array) ($stored['conditions'] ?? []), array_flip(ProductCondition::VALUES)))),
            'delivery' => $words($stored['delivery'] ?? []),
        ];
    }

    /**
     * Changes what is given and leaves the rest, down to one language of one condition; an empty value clears. Nothing
     * is saved when one value is not what its field holds; the message names it.
     *
     * @param  array<string, mixed>  $changes
     * @return array{vat: ?string, conditions: array<string, array<string, string>>, delivery: array<string, string>}
     */
    public static function save(array $changes): array
    {
        $notes = self::get();
        foreach ($changes as $field => $value) {
            if ($field === 'vat') {
                $notes['vat'] = blank($value) ? null : (in_array($value, self::VAT, true) ? $value
                    : throw new InvalidArgumentException('НДС: нужно with (цены с НДС), without (без НДС) или пусто (не указано).'));
            } elseif ($field === 'delivery') {
                $notes['delivery'] = self::changed($notes['delivery'], $value, 'Доставка и получение');
            } elseif ($field === 'conditions') {
                foreach (is_array($value) ? $value : [] as $condition => $texts) {
                    if (! in_array($condition, ProductCondition::VALUES, true)) {
                        throw new InvalidArgumentException('Нет такого состояния: '.$condition.'. Есть: '.implode(', ', ProductCondition::VALUES).'.');
                    }
                    $notes['conditions'][$condition] = self::changed($notes['conditions'][$condition] ?? [], $texts, 'Состояние '.$condition);
                }
            } else {
                throw new InvalidArgumentException('Нет такого поля: '.$field.'.');
            }
        }
        $notes['conditions'] = array_filter($notes['conditions']);
        $filled = array_filter($notes);
        AppSetting::put(self::SETTING, $filled === [] ? null : json_encode($filled, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $notes;
    }

    /**
     * What a product's page gets: the same, in the languages the site is offered in.
     *
     * @return array{vat: ?string, conditions: array<string, array<string, string>>, delivery: array<string, string>}
     */
    public static function forStorefront(): array
    {
        $notes = self::get();
        $spoken = array_flip(CatalogLocales::storefrontLocales());

        return [
            'vat' => $notes['vat'],
            'conditions' => array_filter(array_map(fn (array $texts): array => array_intersect_key($texts, $spoken), $notes['conditions'])),
            'delivery' => array_intersect_key($notes['delivery'], $spoken),
        ];
    }

    /**
     * @param  array<string, string>  $texts
     * @return array<string, string>
     */
    private static function changed(array $texts, mixed $changes, string $name): array
    {
        foreach (is_array($changes) ? $changes : [] as $locale => $text) {
            if (! array_key_exists($locale, CatalogLocales::STOREFRONT_OPTIONS)) {
                throw new InvalidArgumentException($name.': нет такого языка сайта: '.$locale.'.');
            }
            $line = is_scalar($text) ? trim((string) preg_replace('/\s+/u', ' ', (string) $text)) : '';
            if (mb_strlen($line) > self::LENGTH) {
                throw new InvalidArgumentException($name.' ('.$locale.'): длиннее '.self::LENGTH.' знаков, нужна одна короткая фраза.');
            }
            $texts[$locale] = $line;
        }

        return array_filter($texts, fn (string $text): bool => $text !== '');
    }
}
