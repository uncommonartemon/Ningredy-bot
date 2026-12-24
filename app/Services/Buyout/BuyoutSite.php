<?php

namespace App\Services\Buyout;

use App\Models\AppSetting;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * The buyout page's own facts (decision of 2026-12-23): its host, its name, who buys and how to reach them. Set in the
 * admin («Настройки → Выкуп») or from the chat, apart from the shop's contacts: the two sites have nothing in common.
 */
final class BuyoutSite
{
    public const string SETTING = 'buyout.site';

    /** The languages of the page, the first one at its root. */
    public const array LANGUAGES = ['cs', 'uk', 'en'];

    /** The lines and their longest length. */
    public const array LINES = ['name' => 60, 'legal_name' => 160, 'company_id' => 40, 'legal_address' => 255, 'visits' => 255, 'phone' => 40, 'email' => 160];

    /** Every field, in the order the admin and the chat name them. */
    public const array FIELDS = ['name', 'legal_name', 'company_id', 'legal_address', 'visits', 'phone', 'email', 'closed'];

    /** The configured host, or null while there is no such site. */
    public static function host(): ?string
    {
        return ((string) config('buyout.host')) ?: null;
    }

    /** Whether the request came to the page's domain; `www.` and a final dot are the same domain, and never the shop. */
    public static function serves(Request $request): bool
    {
        return self::isItsHost($request->getHost());
    }

    public static function isItsHost(string $asked): bool
    {
        $host = self::host();

        return $host !== null && in_array(rtrim(strtolower($asked), '.'), [$host, 'www.'.$host], true);
    }

    /** @return array{name: ?string, legal_name: ?string, company_id: ?string, legal_address: ?string, visits: ?string, phone: ?string, email: ?string, closed: bool} */
    public static function get(): array
    {
        $stored = json_decode((string) AppSetting::valueFor(self::SETTING), true);
        $stored = is_array($stored) ? $stored : [];
        $site = [];
        foreach (array_keys(self::LINES) as $field) {
            $site[$field] = is_string($stored[$field] ?? null) && $stored[$field] !== '' ? $stored[$field] : null;
        }

        return [...$site, 'closed' => (bool) ($stored['closed'] ?? false)];
    }

    /**
     * Changes the given fields and leaves the rest; an empty value clears a field. One wrong value and nothing is saved.
     *
     * @param  array<string, mixed>  $changes
     */
    public static function save(array $changes): array
    {
        $site = self::get();
        foreach ($changes as $field => $value) {
            if (! in_array($field, self::FIELDS, true)) {
                throw new InvalidArgumentException('Нет такого поля выкупа: '.$field.'.');
            }
            $site[$field] = $field === 'closed' ? filter_var($value, FILTER_VALIDATE_BOOL) : self::line($field, $value);
        }
        $filled = array_filter($site);
        AppSetting::put(self::SETTING, $filled === [] ? null : json_encode($filled, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $site;
    }

    /**
     * What the page is given. The form is open once the settings name who buys and one way to reach them, and while the
     * shop has not closed it. While no name is set, the page calls itself what it does, in its own language.
     *
     * @return array{name: string, legal: ?string, ico: ?string, address: ?string, visits: ?string, phone: ?string, email: ?string, open: bool}
     */
    public static function forPage(string $lang = 'cs'): array
    {
        $site = self::get();

        return ['name' => $site['name'] ?? (string) trans('buyout.brand', [], $lang), 'legal' => $site['legal_name'], 'ico' => $site['company_id'],
            'address' => $site['legal_address'], 'visits' => $site['visits'], 'phone' => $site['phone'], 'email' => $site['email'],
            'open' => self::isReady($site) && ! $site['closed']];
    }

    /** @param  array<string, mixed>  $site */
    public static function isReady(array $site): bool
    {
        return $site['legal_name'] !== null && ($site['phone'] !== null || $site['email'] !== null);
    }

    /** A number somebody can dial: signs of a phone number only, six to fifteen digits. */
    public static function isPhone(string $text): bool
    {
        $digits = strlen((string) preg_replace('/\D/', '', $text));

        return preg_match('/^\+?[\d\s()\-.\/]+$/u', $text) === 1 && $digits >= 6 && $digits <= 15;
    }

    private static function line(string $field, mixed $value): ?string
    {
        $text = is_scalar($value) ? trim((string) preg_replace('/\s+/u', ' ', (string) $value)) : '';
        if ($text === '') {
            return null;
        }
        if ($field === 'phone' && ! self::isPhone($text)) {
            throw new InvalidArgumentException('Телефон «'.$text.'» не похож на номер телефона.');
        }
        if ($field === 'email' && filter_var($text, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Почта «'.$text.'» не похожа на адрес почты.');
        }

        return mb_substr($text, 0, self::LINES[$field]);
    }
}
