<?php

namespace App\Http\Controllers;

use App\Http\Middleware\HandleInertiaRequests;
use App\Services\Catalog\Carts;
use App\Services\Catalog\StorefrontHead;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * A storefront address that leads nowhere (decision of 2026-12-05): most often a product taken
 * off sale, opened from an old link in a chat. The visitor got the framework's page in English
 * with nothing to go on; now the shop's own page in their language, with the search and the
 * ways back, keeping the status 404. Drawn by the exception handler (bootstrap/app.php) for an
 * address no route knows and for a 404 a page raises (a product not on sale, an unknown
 * product). A fallback route was not taken: it answered a POST to an unknown address with 405.
 */
class StorefrontNotFound
{
    /** The admin, its requests, the files and the services keep the framework's own answer. */
    public static function serves(Request $request): bool
    {
        return $request->isMethod('GET')
            && ($request->hasHeader('X-Inertia') || ! $request->expectsJson())
            && ! $request->is('admin', 'admin/*', 'livewire*', 'filament/*', 'storage/*', 'build/*', 'search/*', 'api/*', 'telegram/*', 'up');
    }

    public static function page(Request $request): Response
    {
        // A 404 raised before the page's own middleware ran - an address no route knows, an
        // unknown product - has not shared the shop's languages and contacts yet, nor the version
        // of the built page: without it the next visit from this page was refused and loaded
        // again whole. An address no route knows has no session either: nobody is signed in. Its
        // cookies are still sealed, so the cart is not known: the page asks for it itself rather
        // than tell somebody with a cart that it is empty.
        if (Inertia::getShared('catalogLocales') === null) {
            $middleware = app(HandleInertiaRequests::class);
            Inertia::version(fn (): ?string => $middleware->version($request));
            Inertia::share([...$middleware->share($request), ...($request->hasSession() ? [] : ['customer' => null, 'cart' => Carts::unread()])]);
        }

        return Inertia::render('Errors/NotFound')
            ->withViewData('head', app(StorefrontHead::class)->notFound($request))
            ->toResponse($request)->setStatusCode(404);
    }
}
