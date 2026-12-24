<?php

namespace App\Services\Buyout;

use Illuminate\Http\Request;

/**
 * The pages of one kind of goods each (decision of 2026-12-24): what is searched for by its own name has an address of its
 * own. This list is the only one: routes, sitemap, links, the language switch, hreflang, the admin's preview and the tests
 * read it. A page more is an entry here and its words under `pages.<key>` in lang/{cs,uk,en}/buyout.php.
 */
final class BuyoutKindPages
{
    /** `kind` is the one the form opens with, and the one whose switch in the settings turns the page off. */
    private const array PAGES = [
        'notebooks' => ['kind' => 'notebook', 'cs' => 'vykup-notebooku', 'uk' => 'vykup-noutbukiv', 'en' => 'sell-laptop'],
        'phones' => ['kind' => 'phone', 'cs' => 'vykup-mobilu', 'uk' => 'vykup-telefoniv', 'en' => 'sell-phone'],
        'tablets' => ['kind' => 'tablet', 'cs' => 'vykup-tabletu', 'uk' => 'vykup-planshetiv', 'en' => 'sell-tablet'],
        'computers' => ['kind' => 'computer', 'cs' => 'vykup-pocitacu', 'uk' => 'vykup-kompiuteriv', 'en' => 'sell-desktop-pc'],
        'monitors' => ['kind' => 'monitor', 'cs' => 'vykup-monitoru', 'uk' => 'vykup-monitoriv', 'en' => 'sell-monitor'],
        'components' => ['kind' => 'component', 'cs' => 'vykup-pc-komponentu', 'uk' => 'vykup-komplektuyuchykh', 'en' => 'sell-pc-parts'],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::PAGES);
    }

    public static function kind(string $key): string
    {
        return self::PAGES[$key]['kind'];
    }

    /** The address of a page in a language; without a page, of the start page. */
    public static function path(string $lang, ?string $key): string
    {
        return $key === null ? BuyoutPage::path($lang) : rtrim(BuyoutPage::path($lang), '/').'/'.self::PAGES[$key][$lang];
    }

    /**
     * The pages whose kind is bought now.
     *
     * @param  list<string>  $kindsOn
     * @return list<string>
     */
    public static function on(array $kindsOn): array
    {
        return array_keys(array_filter(self::PAGES, fn (array $page): bool => in_array($page['kind'], $kindsOn, true)));
    }

    /**
     * The page a form was sent from, or null for the start page: the form names it, and it is believed only when it is in the
     * list. When more was sent than PHP takes, every field is gone, and the page the browser came from tells it.
     */
    public static function of(Request $request): ?string
    {
        if ($request->request->count() > 0) {
            $named = $request->input('page');

            return is_string($named) && isset(self::PAGES[$named]) ? $named : null;
        }
        $from = (string) parse_url((string) $request->headers->get('referer'), PHP_URL_PATH);
        foreach (self::keys() as $key) {
            foreach (BuyoutSite::LANGUAGES as $lang) {
                if ($from === self::path($lang, $key)) {
                    return $key;
                }
            }
        }

        return null;
    }
}
