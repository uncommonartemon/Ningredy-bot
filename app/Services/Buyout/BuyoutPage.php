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

    private const string ICON = '/vykup/icon.svg';

    /** Whom each line of the help with the model speaks to. What has no line of its own is shown all of them. */
    private const array MODEL_HELP = ['notebook' => ['notebook'], 'mac' => ['notebook', 'computer'], 'phone' => ['phone', 'tablet'],
        'computer' => ['computer'], 'monitor' => ['monitor'], 'component' => ['component']];

    /** What is done before a thing is sent, and with which kinds: «other» may be anything, so it gets everything. */
    private const array PREPARE = ['backup' => [...BuyoutRequest::KINDS_WITH_ACCOUNTS, 'other'], 'accounts' => [...BuyoutRequest::KINDS_WITH_ACCOUNTS, 'other'],
        'reset' => [...BuyoutRequest::KINDS_WITH_ACCOUNTS, 'other'], 'cards' => ['notebook', 'phone', 'tablet', 'other'],
        'battery' => ['notebook', 'phone', 'tablet', 'other'], 'pack' => BuyoutRequest::KINDS, 'photo' => BuyoutRequest::KINDS];

    /**
     * @param  array{old?: array<string, string|list<string>>, errors?: array<string, list<string>>, sent?: array{number: string, link: string, letter: string}|null, started?: ?string, photos_again?: bool}  $state
     */
    public static function show(Request $request, string $lang, array $state = [], int $status = 200, bool $preview = false): Response
    {
        $site = BuyoutSite::forPage($lang);
        $base = $preview ? (BuyoutSite::host() === null ? null : 'https://'.BuyoutSite::host()) : $request->getSchemeAndHttpHost();
        $texts = self::texts($lang, $site);
        $public = [];
        foreach (BuyoutSite::LANGUAGES as $language) {
            $public[$language] = $base.self::path($language);
        }

        return self::html('buyout.page', [
            'lang' => $lang,
            't' => $texts,
            'site' => $site,
            'terms' => BuyoutTerms::said($site, $lang),
            'modelHelp' => self::MODEL_HELP,
            'prepare' => self::PREPARE,
            'old' => $state['old'] ?? [],
            'errors' => $state['errors'] ?? [],
            'photosAgain' => $state['photos_again'] ?? false,
            'sent' => $state['sent'] ?? null,
            'started' => $state['started'] ?? BuyoutStamp::make(),
            'preview' => $preview,
            // Where the language links lead: a preview stays a preview.
            'languages' => $preview
                ? array_combine(BuyoutSite::LANGUAGES, array_map(fn (string $language): string => route('filament.admin.buyout.preview', ['lang' => $language]), BuyoutSite::LANGUAGES))
                : array_combine(BuyoutSite::LANGUAGES, array_map(self::path(...), BuyoutSite::LANGUAGES)),
            'head' => [
                // Only the page itself is for search engines: not the preview, not an answer to a form.
                'index' => ! $preview && $status === 200 && ($state['sent'] ?? null) === null,
                'canonical' => $base === null ? null : $public[$lang],
                'alternates' => $base === null ? [] : [...$public, 'x-default' => $public['cs']],
                'picture' => $base === null ? null : $base.self::PICTURES[$lang],
                'icon' => self::ICON,
                'organization' => $base === null ? null : self::organization($site, $public['cs']),
            ],
        ], $status);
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
            'icon' => self::ICON,
            'home' => self::path($lang),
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
                'error' => $key, 'home' => self::path($lang), 'icon' => self::ICON], $status);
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

    /** The language a request asks in: the form's own, else the address, else the page it came from. */
    public static function languageOf(Request $request): string
    {
        $said = [$request->input('lang'), $request->segment(1), explode('/', ltrim((string) parse_url((string) $request->headers->get('referer'), PHP_URL_PATH), '/'))[0]];
        foreach ($said as $lang) {
            if (in_array($lang, BuyoutSite::LANGUAGES, true)) {
                return $lang;
            }
        }

        return 'cs';
    }

    /**
     * The dictionary of a language. Where nobody can come in person yet, the texts that speak of it give way to their
     * `_post` twins, so the view has one key for each place.
     *
     * @return array<string, mixed>
     */
    private static function texts(string $lang, array $site): array
    {
        $texts = (array) trans('buyout', [], $lang);
        if ($site['visits'] === null) {
            foreach (['meta.description', 'hero.lead', 'how.steps.handover.text'] as $key) {
                data_set($texts, $key, data_get($texts, $key.'_post'));
            }
        }

        return $texts;
    }

    /** Who stands behind the page, for search engines: what the settings hold and nothing else. */
    private static function organization(array $site, string $address): ?array
    {
        return $site['legal'] === null ? null : array_filter(['@context' => 'https://schema.org', '@type' => 'Organization', 'name' => $site['name'],
            'legalName' => $site['legal'], 'identifier' => $site['ico'], 'address' => $site['address'], 'telephone' => $site['phone'],
            'email' => $site['email'], 'url' => $address]);
    }

    /** @param  array<string, mixed>  $data */
    private static function html(string $view, array $data, int $status): Response
    {
        return self::guarded(response(view($view, $data)->render(), $status, ['Content-Type' => 'text/html; charset=UTF-8']));
    }
}
