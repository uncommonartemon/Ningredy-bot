<?php

namespace App\Http\Middleware;

use App\Services\Buyout\BuyoutLink;
use App\Services\Buyout\BuyoutPage;
use App\Services\Buyout\BuyoutSite;
use App\Services\Support\SiteHttps;
use Closure;
use Illuminate\Http\Request;
use Inertia\Support\Header;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Both sites are https only (decision of 2026-12-30): a visit the proxy in front marks as plain http is led to the same
 * address over https, before any page runs, and every answer carries the headers a browser guards a visitor by. A request
 * without that mark - a check made on the machine itself - is served as it came.
 */
class HttpsOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = SiteHttps::isOnly() && SiteHttps::isMarkedPlain($request) ? $this->moved($request) : $next($request);
        $headers = $response->headers;

        // A page that says more of itself keeps its word: the buyout page is stricter.
        foreach (['X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'strict-origin-when-cross-origin'] as $name => $value) {
            if (! $headers->has($name)) {
                $headers->set($name, $value);
            }
        }
        // The admin and the customers' pages, their sign-in first of all, are not drawn inside another site.
        if ($request->is('admin', 'admin/*', 'account', 'account/*') && ! $headers->has('X-Frame-Options')) {
            $headers->set('X-Frame-Options', 'SAMEORIGIN');
        }
        // A browser believes this over https only.
        if (SiteHttps::isOnly() && $request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age='.max(0, (int) config('https.remember_seconds')));
        }

        return $response;
    }

    /**
     * The same address over https; a sent form goes along with 308. Nobody keeps the answer: a browser or the network in front
     * would go on repeating it after the switch was turned off. A port of plain http has no https behind it and is left out.
     *
     * A page opened over http before asks by Inertia, and its browser blocks a redirect of such a request to another origin: the
     * page would stop answering clicks. It is told to leave instead, in Inertia's own way - for the address it asked for, or, when
     * it was sending something, for the page it stands on. What it was sending is not carried out: the visitor does it again there.
     */
    private function moved(Request $request): Response
    {
        KeepBuyoutApart::settleHost($request);
        $reads = in_array($request->getRealMethod(), ['GET', 'HEAD'], true);
        $asked = 'https://'.$request->getHost().$request->getRequestUri();
        $response = $request->headers->has(Header::INERTIA)
            ? new Response('', 409, [Header::LOCATION => $reads ? $asked : $this->pageOf($request), 'Cache-Control' => 'no-store'])
            : new RedirectResponse($asked, $reads ? 301 : 308, ['Cache-Control' => 'no-store']);
        if (! BuyoutSite::serves($request)) {
            return $response;
        }

        return BuyoutLink::isIn($request) ? BuyoutPage::secret(BuyoutPage::guarded($response)) : BuyoutPage::guarded($response);
    }

    /** The page a request was sent from, over https: the Referer where it is of this very host, else the start page. */
    private function pageOf(Request $request): string
    {
        $from = parse_url((string) $request->headers->get('Referer')) ?: [];
        $own = strtolower($from['host'] ?? '') === $request->getHost();

        return 'https://'.$request->getHost().($own ? ($from['path'] ?? '/').(isset($from['query']) ? '?'.$from['query'] : '') : '/');
    }
}
