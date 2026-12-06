<?php

use App\Http\Controllers\StorefrontNotFound;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Ngrok terminates HTTPS before forwarding the request to Laravel.
        // Trust its forwarded scheme so generated Filament asset URLs stay HTTPS.
        $middleware->trustProxies(at: '*');
        // The storefront's language, written by the page itself (resources/js/i18n.js): plain text the server reads to order by name.
        $middleware->encryptCookies(except: ['catalog_locale']);
        $middleware->web(append: [
            HandleInertiaRequests::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A storefront page that is not there answers with the shop's own page (StorefrontNotFound).
        $exceptions->respond(fn (Response $response, Throwable $e, Request $request): Response => $response->getStatusCode() === 404 && StorefrontNotFound::serves($request)
            ? StorefrontNotFound::page($request) : $response);
    })->create();
