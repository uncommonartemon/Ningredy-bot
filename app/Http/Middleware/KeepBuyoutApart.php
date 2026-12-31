<?php

namespace App\Http\Middleware;

use App\Services\Buyout\BuyoutKindPages;
use App\Services\Buyout\BuyoutLink;
use App\Services\Buyout\BuyoutPage;
use App\Services\Buyout\BuyoutSite;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Two sites live in one application and never mix (decision of 2026-12-23). On the buyout page's host only the routes
 * registered for that host answer; every other address - the shop's pages, its admin, its bot, its health - is that site's
 * own 404, given before any code of the shop runs. On other hosts the page's addresses do not exist: its routes are bound
 * to the domain. The files of public/ are given by the web server, not from here: deploy/nginx/buyout.conf keeps them apart.
 */
class KeepBuyoutApart
{
    public function __construct(private readonly Router $router) {}

    public function handle(Request $request, Closure $next): Response
    {
        self::settleHost($request);
        if (! BuyoutSite::serves($request)) {
            return $next($request);
        }
        $plain = $this->plainAddress($request);
        $response = match (true) {
            $plain !== null => new RedirectResponse($plain, 301),
            $this->isItsOwn($request) => $next($request),
            default => BuyoutPage::error($request, 404),
        };
        // The page knows nobody and remembers nobody, whatever a package adds one day.
        $response->headers->remove('Set-Cookie');

        BuyoutPage::guarded($response);

        // Whatever came of it - the page, a refusal, an error - an address with a key in it is said to nobody.
        return BuyoutLink::isIn($request) ? BuyoutPage::secret($response) : $response;
    }

    /**
     * A request that names a domain in Host came for that domain, whatever else a visitor writes: the tunnel passes
     * X-Forwarded-Host on as it came, and with it the shop and its admin would answer on this page's domain, and this
     * page on the shop's. Only a proxy that put this machine itself into Host is believed about the name it was asked for.
     */
    public static function settleHost(Request $request): void
    {
        if (BuyoutSite::host() !== null && ! self::isThisMachine((string) $request->headers->get('Host'))) {
            $request->headers->remove('X-Forwarded-Host');
        }
    }

    /** Whether Host is no name at all: `localhost` or a bare address, with or without a port. */
    private static function isThisMachine(string $asked): bool
    {
        $host = strtolower(trim((string) preg_replace('/:\d+$/', '', trim($asked)), '[]'));

        return $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP) !== false;
    }

    /**
     * The one spelling of an address asked for with a slash at its end, through /index.php or by the address a form is sent
     * to, or null when it is asked for plainly, leads nowhere, or carries a key: such an address is answered as it is and never
     * repeated in a header. A sent form is never led on: a redirect would lose it.
     */
    private function plainAddress(Request $request): ?string
    {
        if (! in_array($request->getMethod(), ['GET', 'HEAD'], true) || $request->getHost() !== BuyoutSite::host() || BuyoutLink::isIn($request)) {
            return null;
        }
        [$asked, $query] = [...explode('?', $request->getRequestUri(), 2), null];
        $plain = '/'.trim((string) preg_replace('~^/+index\.php(?=/|$)~', '', $asked), '/');
        $page = $plain === '/' ? BuyoutKindPages::plainOf($request) : null;
        if ($page !== null) {
            return BuyoutSite::base($request).$page;
        }
        if ($plain === $asked) {
            return null;
        }
        $meant = Request::create(BuyoutSite::base($request).$plain);

        return BuyoutLink::isIn($meant) || ! $this->isItsOwn($meant) ? null : BuyoutSite::base($request).$plain.($query === null ? '' : '?'.$query);
    }

    private function isItsOwn(Request $request): bool
    {
        try {
            return $this->router->getRoutes()->match($request)->getDomain() === BuyoutSite::host();
        } catch (HttpExceptionInterface) {
            // No route, or none for this method.
            return false;
        }
    }
}
