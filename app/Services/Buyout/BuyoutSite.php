<?php

namespace App\Services\Buyout;

use App\Models\AppSetting;
use App\Models\BuyoutRequest;
use App\Services\Support\SiteHttps;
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
    public const array LINES = ['name' => 60, 'legal_name' => 160, 'company_id' => 40, 'legal_address' => 255, 'visits' => 255, 'parcels' => 255, 'phone' => 40, 'email' => 160,
        'whatsapp' => 40, 'telegram' => 80];

    /** The terms that are a number, from one to this (decision of 2026-12-24). The page is silent about a term nobody set. */
    public const array NUMBERS = ['reply_hours' => 240, 'offer_days' => 60, 'payout_days' => 30];

    /** The terms that are one of a few: who pays the way to the shop, and the way back when there is no deal. */
    public const array CHOICES = ['postage' => ['seller', 'shop', 'refund'], 'return_cost' => ['shop', 'seller']];

    /** Any of these: how the money is paid, and the kinds that are not bought for the moment. */
    public const array LISTS = ['payout' => ['cash', 'transfer'], 'kinds_off' => BuyoutRequest::KINDS];

    /** Past purchases the page may show: so many at most, and none at all while there are fewer than the second number. */
    public const int MOST_EXAMPLES = 8;

    public const int FEWEST_EXAMPLES = 3;

    public const int EXAMPLE_MODEL = 80;

    public const int EXAMPLE_PRICE = 9_999_999;

    /** Every field, in the order the admin and the chat name them. */
    public const array FIELDS = ['name', 'legal_name', 'company_id', 'legal_address', 'visits', 'parcels', 'phone', 'email', 'whatsapp', 'telegram', 'closed',
        'reply_hours', 'offer_days', 'postage', 'return_cost', 'payout', 'payout_days', 'kinds_off', 'examples'];

    /** The configured host, or null while there is no such site. */
    public static function host(): ?string
    {
        return ((string) config('buyout.host')) ?: null;
    }

    /**
     * The scheme and host every address the site says of itself begins with - in the head, the sitemap, robots.txt and the
     * seller's link. Never those of the visit: a visit over http would name http, and hand out a secret link without TLS.
     * On a developer's machine and in the tests, whose own address is not https, the visit does say it.
     */
    public static function base(Request $request): string
    {
        return app()->environment('local', 'testing') && ! SiteHttps::isOwn() ? $request->getSchemeAndHttpHost() : 'https://'.self::host();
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

    /** @return array<string, mixed> every field of FIELDS: null, false or an empty list where nothing is set */
    public static function get(): array
    {
        $stored = json_decode((string) AppSetting::valueFor(self::SETTING), true);
        $stored = is_array($stored) ? $stored : [];
        $site = [];
        foreach (array_keys(self::LINES) as $field) {
            $site[$field] = is_string($stored[$field] ?? null) && $stored[$field] !== '' ? $stored[$field] : null;
        }

        $site['closed'] = (bool) ($stored['closed'] ?? false);
        foreach (array_keys(self::NUMBERS) as $field) {
            $site[$field] = is_int($stored[$field] ?? null) ? $stored[$field] : null;
        }
        foreach (self::CHOICES as $field => $choices) {
            $site[$field] = in_array($stored[$field] ?? null, $choices, true) ? $stored[$field] : null;
        }
        foreach (self::LISTS as $field => $choices) {
            $site[$field] = array_values(array_intersect($choices, (array) ($stored[$field] ?? [])));
        }

        return [...$site, 'examples' => array_values((array) ($stored['examples'] ?? []))];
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
            $site[$field] = match (true) {
                $field === 'closed' => filter_var($value, FILTER_VALIDATE_BOOL),
                isset(self::NUMBERS[$field]) => self::number($field, $value),
                isset(self::CHOICES[$field]) => self::choice($field, $value),
                isset(self::LISTS[$field]) => self::choices($field, $value),
                $field === 'examples' => self::examples($value),
                default => self::line($field, $value),
            };
        }
        $filled = array_filter($site);
        AppSetting::put(self::SETTING, $filled === [] ? null : json_encode($filled, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $site;
    }

    /**
     * What the page is given. The form is open once the settings name who buys and one way to reach them, and while the
     * shop has not closed it. While no name is set, the page calls itself what it does, in its own language.
     *
     * @return array<string, mixed> name, legal, ico, address, visits, parcels (for a seller who agreed, never on the public page), phone, email, open, kinds_on, and the terms under their own names
     */
    public static function forPage(string $lang = 'cs'): array
    {
        $site = self::get();

        return ['name' => $site['name'] ?? (string) trans('buyout.brand', [], $lang), 'legal' => $site['legal_name'], 'ico' => $site['company_id'],
            'address' => $site['legal_address'], 'visits' => $site['visits'], 'parcels' => $site['parcels'], 'phone' => $site['phone'], 'email' => $site['email'],
            'open' => self::isReady($site) && ! $site['closed'],
            ...array_intersect_key($site, [...self::NUMBERS, ...self::CHOICES, ...self::LISTS, 'whatsapp' => 1, 'telegram' => 1]),
            // The kinds that are bought now, in the order of the form.
            'kinds_on' => array_values(array_diff(BuyoutRequest::KINDS, $site['kinds_off'])),
            // One or two purchases say nothing about what the shop pays; the block waits for three.
            'examples' => count($site['examples']) >= self::FEWEST_EXAMPLES ? $site['examples'] : []];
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

        return match ($field) {
            'whatsapp' => self::whatsapp($text),
            'telegram' => self::telegram($text),
            default => mb_substr($text, 0, self::LINES[$field]),
        };
    }

    /** WhatsApp finds a number only with its country code, and a code is not guessed. */
    private static function whatsapp(string $text): string
    {
        $number = (string) preg_replace('/^00/', '+', $text);
        if (! self::isPhone($number) || ! str_starts_with($number, '+')) {
            throw new InvalidArgumentException('Номер WhatsApp «'.$text.'» нужен целиком, с кодом страны: например, +420 777 000 111.');
        }

        return mb_substr($number, 0, self::LINES['whatsapp']);
    }

    /** The user name alone, however it was given: with @, or as a link. */
    private static function telegram(string $text): string
    {
        $name = (string) preg_replace('~^(?:https?://)?(?:www\.)?(?:t\.me|telegram\.me)/|^@~i', '', $text);
        if (preg_match('/^[a-z]\w{4,31}$/i', $name) !== 1) {
            throw new InvalidArgumentException('Имя в Telegram «'.$text.'» не подходит: нужно имя пользователя, например @vykup_test, от 5 до 32 латинских букв, цифр и «_».');
        }

        return $name;
    }

    private static function number(string $field, mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::NUMBERS[$field]]]);
        if ($number === false) {
            $what = ['reply_hours' => 'Срок ответа в часах', 'offer_days' => 'Срок предложения в днях', 'payout_days' => 'Срок выплаты в рабочих днях'][$field];
            throw new InvalidArgumentException($what.': нужно целое число от 1 до '.self::NUMBERS[$field].'.');
        }

        return $number;
    }

    private static function choice(string $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! in_array($value, self::CHOICES[$field], true)) {
            throw new InvalidArgumentException('Поле '.$field.': такого значения нет. Есть: '.implode(', ', self::CHOICES[$field]).'.');
        }

        return $value;
    }

    /** @return list<string> */
    private static function choices(string $field, mixed $value): array
    {
        $given = is_array($value) ? $value : array_filter([$value], filled(...));
        foreach ($given as $one) {
            if (! in_array($one, self::LISTS[$field], true)) {
                throw new InvalidArgumentException('Поле '.$field.': такого значения нет. Есть: '.implode(', ', self::LISTS[$field]).'.');
            }
        }
        if ($field === 'kinds_off' && array_diff(self::LISTS[$field], $given) === []) {
            throw new InvalidArgumentException('Все виды техники отключены: в форме нечего выбрать. Чтобы не принимать ничего, закройте приём заявок.');
        }

        return array_values(array_intersect(self::LISTS[$field], $given));
    }

    /** @return list<array{model: string, price: int}> */
    private static function examples(mixed $value): array
    {
        $examples = [];
        foreach (is_array($value) ? $value : [] as $row) {
            $said = fn (string $key): string => is_array($row) && is_scalar($row[$key] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', (string) $row[$key])) : '';
            [$model, $price] = [$said('model'), $said('price')];
            if ($model === '' && $price === '') {
                continue;
            }
            $crowns = filter_var($price, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::EXAMPLE_PRICE]]);
            if ($model === '' || mb_strlen($model) > self::EXAMPLE_MODEL || $crowns === false) {
                throw new InvalidArgumentException('Пример покупки «'.($model === '' ? $price : $model).'»: нужны модель до '.self::EXAMPLE_MODEL.' знаков и цена целым числом крон.');
            }
            $examples[] = ['model' => $model, 'price' => $crowns];
        }
        if (count($examples) > self::MOST_EXAMPLES) {
            throw new InvalidArgumentException('Примеров покупок может быть не больше '.self::MOST_EXAMPLES.'.');
        }

        return $examples;
    }
}
