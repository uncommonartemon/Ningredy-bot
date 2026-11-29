<?php

namespace App\Services\Catalog;

use App\Models\AppSetting;
use InvalidArgumentException;

/**
 * How a visitor reaches the shop (decision of 2026-11-29): phone, mail, messengers, address,
 * opening hours and the seller's identification. Set in the admin («Настройки → Витрина») or from
 * the chat; the site shows what is filled and nothing at all while nothing is. The storefront
 * audit of 2026-11-28 found a price and stock on every product and no way to act on them.
 */
final class ShopContacts
{
    public const SETTING = 'storefront.contacts';

    /** Plain lines and their longest length. */
    private const LINES = ['address' => 255, 'legal_name' => 160, 'company_id' => 40, 'vat_id' => 40, 'legal_note' => 255];

    /** Every field, in the order the admin and the chat name them. */
    public const FIELDS = ['phone', 'email', 'telegram', 'whatsapp', 'address', 'map_url', 'hours', 'legal_name', 'company_id', 'vat_id', 'legal_note'];

    /**
     * Everything stored: a field nobody filled is null; hours hold only the open days, by ISO
     * weekday (1 Monday … 7 Sunday).
     *
     * @return array{phone: ?string, email: ?string, telegram: ?string, whatsapp: ?string, address: ?string, map_url: ?string, hours: array<int, array{from: string, to: string}>, legal_name: ?string, company_id: ?string, vat_id: ?string, legal_note: ?string}
     */
    public static function get(): array
    {
        $stored = json_decode((string) AppSetting::valueFor(self::SETTING), true);
        $stored = is_array($stored) ? $stored : [];
        $contacts = [];
        foreach (self::FIELDS as $field) {
            $contacts[$field] = $field === 'hours'
                ? (is_array($stored['hours'] ?? null) ? self::hours($stored['hours']) : [])
                : (is_string($stored[$field] ?? null) && $stored[$field] !== '' ? $stored[$field] : null);
        }

        return $contacts;
    }

    /**
     * Changes the given fields and leaves the rest: an empty value clears a field. Nothing is
     * saved when one value is not what its field holds; the message names it.
     *
     * @param  array<string, mixed>  $changes
     */
    public static function save(array $changes): array
    {
        $contacts = self::get();
        foreach ($changes as $field => $value) {
            if (! in_array($field, self::FIELDS, true)) {
                throw new InvalidArgumentException('Нет такого поля контактов: '.$field.'.');
            }
            $contacts[$field] = $field === 'hours' ? self::hours(is_array($value) ? $value : [], strict: true) : self::line($field, $value);
        }
        $filled = array_filter($contacts, fn (mixed $value): bool => $value !== null && $value !== []);
        AppSetting::put(self::SETTING, $filled === [] ? null : json_encode($filled, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $contacts;
    }

    /**
     * What the site shows, or null while there is nothing to show. The ways to write or call come
     * in the order a product page offers them: Telegram, WhatsApp, phone, mail.
     *
     * @return array{channels: list<array{kind: string, text: string, href: string}>, address: ?string, map_url: ?string, hours: list<array{day: int, from: string, to: string}>, legal: ?array{name: ?string, company_id: ?string, vat_id: ?string, note: ?string}}|null
     */
    public static function forStorefront(): ?array
    {
        $contacts = self::get();
        $channels = array_values(array_filter([
            $contacts['telegram'] ? ['kind' => 'telegram', 'text' => '@'.$contacts['telegram'], 'href' => 'https://t.me/'.$contacts['telegram']] : null,
            $contacts['whatsapp'] ? ['kind' => 'whatsapp', 'text' => '+'.$contacts['whatsapp'], 'href' => 'https://wa.me/'.$contacts['whatsapp']] : null,
            $contacts['phone'] ? ['kind' => 'phone', 'text' => $contacts['phone'], 'href' => 'tel:'.preg_replace('/[^\d+]/', '', $contacts['phone'])] : null,
            $contacts['email'] ? ['kind' => 'email', 'text' => $contacts['email'], 'href' => 'mailto:'.$contacts['email']] : null,
        ]));
        $legal = array_filter(['name' => $contacts['legal_name'], 'company_id' => $contacts['company_id'],
            'vat_id' => $contacts['vat_id'], 'note' => $contacts['legal_note']]);
        if ($channels === [] && $contacts['address'] === null && $contacts['hours'] === [] && $legal === []) {
            return null;
        }

        return [
            'channels' => $channels,
            'address' => $contacts['address'],
            // A link to a map is a detail of the address, not a thing by itself.
            'map_url' => $contacts['address'] === null ? null : $contacts['map_url'],
            'hours' => array_map(fn (int $day, array $open): array => ['day' => $day, ...$open], array_keys($contacts['hours']), $contacts['hours']),
            'legal' => $legal === [] ? null : ['name' => null, 'company_id' => null, 'vat_id' => null, 'note' => null, ...$legal],
        ];
    }

    private static function line(string $field, mixed $value): ?string
    {
        $text = is_scalar($value) ? trim((string) preg_replace('/\s+/u', ' ', (string) $value)) : '';
        if ($text === '') {
            return null;
        }

        return match ($field) {
            'phone' => self::phone($text),
            'email' => filter_var($text, FILTER_VALIDATE_EMAIL) !== false ? mb_strtolower($text)
                : throw new InvalidArgumentException('Почта «'.$text.'» не похожа на адрес почты.'),
            'telegram' => preg_match('~^(?:https?://)?(?:t\.me|telegram\.me)/([A-Za-z][A-Za-z0-9_]{3,31})/?$|^@?([A-Za-z][A-Za-z0-9_]{3,31})$~', $text, $name) === 1
                ? ($name[1] ?: $name[2])
                : throw new InvalidArgumentException('Telegram «'.$text.'»: нужно имя пользователя (@shop) или ссылка t.me/shop.'),
            'whatsapp' => preg_match('/^\d{8,15}$/', $digits = (string) preg_replace('/[\s()+\-.]/', '', $text)) === 1 ? $digits
                : throw new InvalidArgumentException('WhatsApp «'.$text.'»: нужен номер в международном формате, например +420 777 123 456.'),
            'map_url' => filter_var($text, FILTER_VALIDATE_URL) !== false && preg_match('~^https?://~i', $text) === 1 && mb_strlen($text) <= 500 ? $text
                : throw new InvalidArgumentException('Ссылка на карту должна начинаться с http:// или https://.'),
            default => mb_substr($text, 0, self::LINES[$field]),
        };
    }

    /** A phone stays as the shop writes it; it only has to be a number someone can dial. */
    private static function phone(string $text): string
    {
        $digits = (string) preg_replace('/\D/', '', $text);
        if (preg_match('/^\+?[\d\s()\-.]+$/', $text) !== 1 || strlen($digits) < 6 || strlen($digits) > 15) {
            throw new InvalidArgumentException('Телефон «'.$text.'» не похож на номер телефона.');
        }

        return mb_substr($text, 0, 40);
    }

    /**
     * The open days by ISO weekday. Read from what the admin form holds (a day's row with its
     * switch), what the chat sends (a list of {days, from, to}) or what is stored.
     *
     * @param  array<int|string, mixed>  $rows
     * @return array<int, array{from: string, to: string}>
     */
    private static function hours(array $rows, bool $strict = false): array
    {
        $open = [];
        foreach ($rows as $key => $row) {
            if (! is_array($row) || (array_key_exists('open', $row) && ! $row['open'])) {
                continue;
            }
            $days = isset($row['days']) ? (array) $row['days'] : [$row['day'] ?? $key];
            $from = self::time($row['from'] ?? null);
            $to = self::time($row['to'] ?? null);
            foreach ($days as $day) {
                $valid = is_numeric($day) && (int) $day >= 1 && (int) $day <= 7 && $from !== null && $to !== null && $from < $to;
                if (! $valid && $strict) {
                    throw new InvalidArgumentException('Часы работы: у дня '.(is_scalar($day) ? $day : '?').' нужны время открытия и закрытия (например 10:00 и 18:00), закрытие позже открытия; дни — от 1 (понедельник) до 7 (воскресенье).');
                }
                if ($valid) {
                    $open[(int) $day] = ['from' => $from, 'to' => $to];
                }
            }
        }
        ksort($open);

        return $open;
    }

    private static function time(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::\d\d)?$/', trim($value), $part) === 1
            ? str_pad($part[1], 2, '0', STR_PAD_LEFT).':'.$part[2] : null;
    }
}
