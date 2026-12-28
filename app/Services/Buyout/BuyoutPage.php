<?php

namespace App\Services\Buyout;

use App\Models\BuyoutRequest;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Draws the buyout page and its errors, and names what every answer of that site carries. The page is one view in three
 * languages; the admin's preview is the same view with `preview` on.
 */
final class BuyoutPage
{
    /** The files the page names at fixed paths; the design puts them there. The picture of a shared link carries words. */
    private const array PICTURES = ['cs' => '/vykup/og.png', 'uk' => '/vykup/og-uk.png', 'en' => '/vykup/og-en.png'];

    /** The mark of the page: the PNG for search engines, which take no SVG, and as the logo of the structured data. */
    private const array ICONS = ['png' => '/vykup/icon-192.png', 'svg' => '/vykup/icon.svg'];

    /** Whom each line of the help with the model speaks to. What has no line of its own is shown all of them. */
    private const array MODEL_HELP = ['notebook' => ['notebook'], 'mac' => ['notebook', 'computer'], 'phone' => ['phone', 'tablet'],
        'computer' => ['computer'], 'monitor' => ['monitor'], 'component' => ['component']];

    /** What is done before a thing is sent, and with which kinds: «other» may be anything, so it gets everything. */
    private const array PREPARE = ['backup' => [...BuyoutRequest::KINDS_WITH_ACCOUNTS, 'other'], 'accounts' => [...BuyoutRequest::KINDS_WITH_ACCOUNTS, 'other'],
        'reset' => [...BuyoutRequest::KINDS_WITH_ACCOUNTS, 'other'], 'disk' => ['component', 'other'], 'cards' => ['notebook', 'phone', 'tablet', 'other'],
        'battery' => ['notebook', 'phone', 'tablet', 'other'], 'pack' => BuyoutRequest::KINDS, 'photo' => BuyoutRequest::KINDS];

    /**
     * The start page, or with `page` the page of one kind (BuyoutKindPages): the same head, form and thank-you around words of
     * its own.
     *
     * @param  array{old?: array<string, string|list<string>>, errors?: array<string, list<string>>, sent?: array{number: string, link: string, letter: string}|null, started?: ?string, photos_again?: bool}  $state
     */
    public static function show(Request $request, string $lang, array $state = [], int $status = 200, bool $preview = false, ?string $page = null): Response
    {
        $site = BuyoutSite::forPage($lang);
        $base = $preview ? (BuyoutSite::host() === null ? null : 'https://'.BuyoutSite::host()) : BuyoutSite::base($request);
        $texts = self::texts($lang, $site);
        $off = $page !== null && ! in_array(BuyoutKindPages::kind($page), $site['kinds_on'], true);
        $words = self::words($texts, $page, $off);
        $terms = BuyoutTerms::said($site, $lang);
        // The kind the form opens with: none on the start page and none that is not bought. What a visitor sent stands above
        // it, a choice left empty too.
        $kind = $page === null || $off ? '' : BuyoutKindPages::kind($page);
        $chosen = $state['old']['kind'] ?? $kind;
        $chosen = in_array($chosen, $site['kinds_on'], true) ? $chosen : '';
        $stored = BuyoutSite::get();
        // For search engines: only a page that can take an offer, and not the preview, not an answer to a form. A page whose
        // kind is off keeps its address and its links, but is no answer to anybody's search.
        $robots = match (true) {
            $preview, $status !== 200, ($state['sent'] ?? null) !== null, ! BuyoutSite::isReady($stored) => 'noindex, nofollow',
            $off => 'noindex, follow',
            default => null,
        };
        $twins = $base === null ? [] : self::twins($base, $page);

        return self::html($page === null ? 'buyout.page' : 'buyout.kind', [
            'lang' => $lang,
            't' => $texts,
            'site' => $site,
            'terms' => $terms,
            'stepSays' => self::stepSays($terms, $texts),
            'modelHelp' => self::MODEL_HELP,
            'notHelped' => self::notAbout($chosen, self::MODEL_HELP),
            'prepare' => self::PREPARE,
            'notPrepared' => self::notAbout($chosen, self::PREPARE),
            'chosen' => $chosen,
            'closed' => ! $site['open'] && ! $preview,
            'old' => $state['old'] ?? [],
            'errors' => $state['errors'] ?? [],
            'photosAgain' => $state['photos_again'] ?? false,
            'sent' => $state['sent'] ?? null,
            'started' => $state['started'] ?? BuyoutStamp::make(),
            'preview' => $preview,
            'page' => $page,
            'kind' => $kind,
            'off' => $off,
            'words' => $words,
            'home' => self::address($lang, null, $preview),
            'self' => self::address($lang, $page, $preview),
            // Where the language links lead: to the same page, and a preview stays a preview.
            'languages' => self::languages($page, $preview),
            'kindPages' => self::kindPages($texts, $site, $lang, $preview),
            'head' => [
                'title' => $words['title'],
                'description' => $words['description'],
                'robots' => $robots,
                // A canonical address and twins beside `noindex` would be two opposite signs.
                'canonical' => $robots === null ? $twins[$lang] : null,
                'alternates' => $robots === null ? $twins : [],
                'picture' => $base === null ? null : $base.self::PICTURES[$lang],
                'pictureSays' => $texts['hero']['title'].'. '.$texts['map']['title'].'.',
                'icons' => self::ICONS,
                'facts' => $robots === null ? self::facts($stored, $base, $lang, $page, $texts) : null,
            ],
        ], $status);
    }

    /** @return array<string, string> the page in each language, and the one for everybody else: the Czech one */
    public static function twins(string $base, ?string $page): array
    {
        $twins = [];
        foreach (BuyoutSite::LANGUAGES as $lang) {
            $twins[$lang] = $base.BuyoutKindPages::path($lang, $page);
        }

        return [...$twins, 'x-default' => $twins['cs']];
    }

    private static function address(string $lang, ?string $page, bool $preview): string
    {
        return $preview ? route('filament.admin.buyout.preview', array_filter(['lang' => $lang, 'page' => $page])) : BuyoutKindPages::path($lang, $page);
    }

    /** @return array<string, string> */
    private static function languages(?string $page, bool $preview = false): array
    {
        return array_combine(BuyoutSite::LANGUAGES, array_map(fn (string $lang): string => self::address($lang, $page, $preview), BuyoutSite::LANGUAGES));
    }

    /**
     * The links to the pages of the kinds bought now, by their key.
     *
     * @return array<string, array{kind: string, href: string, name: string, more: string}>
     */
    private static function kindPages(array $texts, array $site, string $lang, bool $preview = false): array
    {
        $links = [];
        foreach (BuyoutKindPages::on($site['kinds_on']) as $key) {
            $links[$key] = ['kind' => BuyoutKindPages::kind($key), 'href' => self::address($lang, $key, $preview),
                'name' => $texts['pages'][$key]['h1'], 'more' => $texts['pages'][$key]['more']];
        }

        return $links;
    }

    /**
     * Under each step what the settings say of it; a term nobody set leaves no line (BuyoutTerms).
     *
     * @return array<string, list<string>>
     */
    private static function stepSays(array $terms, array $texts): array
    {
        return array_map(fn (array $said): array => array_values(array_filter($said)), ['describe' => [],
            'offer' => [$terms['reply'], $texts['how']['steps']['offer']['before'], $terms['offer']], 'handover' => [$terms['postage']],
            'payment' => [$texts['how']['steps']['payment']['differs'], $terms['return'], $terms['payout'], $terms['payout_days'], $terms['left']]]);
    }

    /**
     * The lines of a list that are not about the chosen kind, or null when the whole list stands: nothing is chosen, or no line
     * is about it. The same rule is in resources/buyout/kind.js, which follows the choice from there on.
     *
     * @param  array<string, list<string>>  $lines
     * @return list<string>|null
     */
    private static function notAbout(string $kind, array $lines): ?array
    {
        $own = array_filter($lines, fn (array $kinds): bool => in_array($kind, $kinds, true));

        return $own === [] ? null : array_keys(array_diff_key($lines, $own));
    }

    /** What the page calls itself, in the head and at its top; a kind that is not bought now promises nothing in either. */
    private static function words(array $texts, ?string $page, bool $off): array
    {
        if ($page === null) {
            return ['title' => $texts['meta']['title'], 'description' => $texts['meta']['description']];
        }
        $words = $texts['pages'][$page];

        return $off ? [...$words, 'title' => str_replace(':name', $words['h1'], $texts['kind_page']['off']['title']), 'description' => $texts['kind_page']['off']['text'],
            'lead' => $texts['kind_page']['off']['text']] : $words;
    }

    /**
     * The page of one request (decision of 2026-12-24). It names no person: the link can be passed on.
     *
     * @param  array{error?: ?string, reason?: string, did?: mixed, started?: mixed}  $state
     */
    public static function follow(string $lang, BuyoutRequest $request, array $state = [], int $status = 200): Response
    {
        $site = BuyoutSite::forPage($lang);
        $texts = self::texts($lang, $site);
        $day = BuyoutProgress::lastDay($request);
        $stage = BuyoutProgress::state($request);

        return self::html('buyout.request', [
            'lang' => $lang,
            't' => $texts,
            'site' => $site,
            'icons' => self::ICONS,
            'home' => self::path($lang),
            'kindPages' => self::kindPages($texts, $site, $lang),
            'languages' => array_combine(BuyoutSite::LANGUAGES, array_map(fn (string $language): string => BuyoutLink::path($language, $request->link_key), BuyoutSite::LANGUAGES)),
            // Only these leave the row: the view is not given the person.
            'number' => $request->number,
            'what' => array_filter([$texts['form']['kinds'][$request->kind] ?? null, $texts['form']['conditions'][$request->condition] ?? null,
                $request->quantity > 1 ? trans_choice('buyout.follow.pieces', $request->quantity, [], $lang) : null]),
            'model' => $request->model,
            'sentOn' => BuyoutProgress::day($request->created_at, $lang),
            'stage' => $stage,
            'steps' => BuyoutProgress::steps($request),
            'facts' => BuyoutProgress::facts($request, $site, $lang),
            'price' => $request->offer_price === null || in_array($stage, ['new', 'declined', 'refused', 'withdrawn'], true) ? null : BuyoutProgress::crowns($request->offer_price),
            'named' => SellerAnswer::named($request),
            'until' => $day === null ? null : BuyoutProgress::day($day, $lang),
            'byPost' => $request->handover === BuyoutRequest::POST,
            'message' => $stage === 'new' ? null : $request->seller_message,
            'canWithdraw' => BuyoutProgress::canWithdraw($request),
            'error' => $state['error'] ?? null,
            'did' => $state['did'] ?? null,
            'reason' => $state['reason'] ?? '',
            'started' => $state['started'] ?? BuyoutStamp::make(SellerAnswer::stampOf($request)),
        ], $status);
    }

    /** An error of this site in its own words; it never fails itself, whatever has broken. */
    public static function error(Request $request, int $status): Response
    {
        $lang = self::languageOf($request);
        $key = match (true) {
            $status === 404 => 'missing',
            $status === 429 => 'limited',
            $status === 503 => 'away',
            default => 'broken',
        };
        try {
            return self::html('buyout.error', ['lang' => $lang, 't' => self::texts($lang, $site = BuyoutSite::forPage($lang)), 'site' => $site,
                'error' => $key, 'home' => self::path($lang), 'icons' => self::ICONS], $status);
        } catch (Throwable $exception) {
            report($exception);

            return self::guarded(response('<!DOCTYPE html><html lang="cs"><meta charset="utf-8"><title>Chyba</title><p>Stránku se nepodařilo zobrazit. Zkuste to prosím později.</p></html>',
                $status, ['Content-Type' => 'text/html; charset=UTF-8']));
        }
    }

    /**
     * What every answer carries: only the site's own files, no script or style written into the page, no other site around
     * it. The page needs neither `blob:` nor `data:`: a picked picture is shown on a canvas.
     */
    public static function guarded(Response $response): Response
    {
        $response->headers->set('Content-Security-Policy', implode('; ', ["default-src 'none'", "script-src 'self'", "style-src 'self'",
            "img-src 'self'", "font-src 'self'", "connect-src 'self'", "form-action 'self'", "base-uri 'none'", "frame-ancestors 'none'"]));
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }

    /**
     * What an answer that carries a request's key adds: no copy of it is kept on the way, no search engine takes it, and the
     * address does not travel on in a Referer, not even to this site's own files.
     */
    public static function secret(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');

        return $response;
    }

    public static function path(string $lang): string
    {
        return $lang === 'cs' ? '/' : '/'.$lang;
    }

    /**
     * The language a request asks in: the form's own, else the address, else the page it came from. The query is asked only
     * when no field came: a form that was too large has nothing else left (BuyoutKindPages::sendTo).
     */
    public static function languageOf(Request $request): string
    {
        $said = [$request->request->count() > 0 ? $request->post('lang') : $request->query('lang'), $request->segment(1), explode('/', ltrim((string) parse_url((string) $request->headers->get('referer'), PHP_URL_PATH), '/'))[0]];
        foreach ($said as $lang) {
            if (in_array($lang, BuyoutSite::LANGUAGES, true)) {
                return $lang;
            }
        }

        return 'cs';
    }

    /**
     * The dictionary of a language. Where nobody can come in person yet, the texts that speak of it give way to their
     * `_post` twins, so the view has one key for each place. The lead names the kinds that are bought now and no other.
     *
     * @return array<string, mixed>
     */
    private static function texts(string $lang, array $site): array
    {
        $texts = (array) trans('buyout', [], $lang);
        $kinds = array_values(array_intersect_key($texts['what']['items'], array_flip($site['kinds_on'])));
        if ($kinds === []) {
            // Only «other» is left, and it has no name.
            $texts['hero']['lead'] = $texts['hero']['lead_any'];
            $texts['hero']['lead_post'] = $texts['hero']['lead_any_post'];
        }
        if ($site['visits'] === null) {
            foreach (['meta.description', 'hero.lead', 'how.steps.handover.text'] as $key) {
                data_set($texts, $key, data_get($texts, $key.'_post'));
            }
        }
        $kinds = array_map(mb_lcfirst(...), $kinds);
        $last = array_pop($kinds);
        $texts['hero']['lead'] = str_replace(':kinds', $kinds === [] ? (string) $last : implode(', ', $kinds).$texts['what']['and'].$last, $texts['hero']['lead']);

        return $texts;
    }

    /**
     * Who stands behind the site and where the page is in it, for search engines: what the settings hold and nothing else.
     *
     * @param  array<string, mixed>  $stored  BuyoutSite::get(): the name as it is set, not the one the page falls back to
     */
    private static function facts(array $stored, string $base, string $lang, ?string $page, array $texts): array
    {
        $start = $base.self::path('cs');
        $buyer = $base.'/#organization';
        $graph = [array_filter(['@type' => 'Organization', '@id' => $buyer, 'name' => $stored['name'] ?? $stored['legal_name'], 'legalName' => $stored['legal_name'],
            'identifier' => $stored['company_id'], 'address' => $stored['legal_address'], 'telephone' => $stored['phone'], 'email' => $stored['email'],
            'url' => $start, 'logo' => $base.self::ICONS['png']])];
        if ($page === null && $lang === 'cs' && $stored['name'] !== null) {
            // The name of a site is read at the root of its domain only.
            $graph[] = ['@type' => 'WebSite', '@id' => $base.'/#website', 'name' => $stored['name'], 'url' => $start, 'inLanguage' => $lang, 'publisher' => ['@id' => $buyer]];
        }
        if ($page !== null) {
            $crumb = fn (int $place, string $name, string $path): array => ['@type' => 'ListItem', 'position' => $place, 'name' => $name, 'item' => $base.$path];
            $graph[] = ['@type' => 'BreadcrumbList', 'itemListElement' => [$crumb(1, $texts['kind_page']['home'], self::path($lang)),
                $crumb(2, $texts['pages'][$page]['h1'], BuyoutKindPages::path($lang, $page))]];
        }

        return ['@context' => 'https://schema.org', '@graph' => $graph];
    }

    /** @param  array<string, mixed>  $data */
    private static function html(string $view, array $data, int $status): Response
    {
        return self::guarded(response(view($view, $data)->render(), $status, ['Content-Type' => 'text/html; charset=UTF-8']));
    }
}
