<?php

use App\Http\Controllers\Buyout\BuyoutController;
use App\Http\Controllers\StorefrontNotFound;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\HttpsOnly;
use App\Http\Middleware\KeepBuyoutApart;
use App\Services\Buyout\BuyoutLink;
use App\Services\Buyout\BuyoutPage;
use App\Services\Buyout\BuyoutSite;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // The buyout page on its own domain, outside every group: no session, no cookie.
        then: fn () => Route::group([], __DIR__.'/../routes/buyout.php'),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The tunnel (cloudflared, ngrok) ends HTTPS on this very machine: its word on the scheme keeps the addresses HTTPS.
        // Only this machine is believed. With '*' everybody was a proxy, and the visitor's address was whatever the visitor
        // wrote first into X-Forwarded-For - no limit by address held anybody. Now it is the last entry, the tunnel's own.
        $middleware->trustProxies(at: ['127.0.0.0/8', '::1']);
        // Plain http is led to https before anything runs, on both sites, and what both answer passes through there last.
        // Then the two sites are told apart: what follows is already one of them.
        $middleware->prepend([TrustProxies::class, HttpsOnly::class, KeepBuyoutApart::class]);
        // The storefront's language, written by the page itself (resources/js/i18n.js): plain text the server reads to order by name.
        $middleware->encryptCookies(except: ['catalog_locale']);
        $middleware->web(append: [
            HandleInertiaRequests::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->respond(function (Response $response, Throwable $e, Request $request): Response {
            // The buyout page answers with its own words only, whatever went wrong.
            if (BuyoutSite::serves($request)) {
                return match (true) {
                    // Drawn already: the limiter's answer.
                    $e instanceof HttpResponseException => $response,
                    $e instanceof PostTooLargeException && ! BuyoutLink::isIn($request) => BuyoutController::tooLarge($request),
                    default => BuyoutPage::error($request, $response->getStatusCode()),
                };
            }

            // A storefront page that is not there answers with the shop's own page (StorefrontNotFound).
            return $response->getStatusCode() === 404 && StorefrontNotFound::serves($request) ? StorefrontNotFound::page($request) : $response;
        });
    })->create();
