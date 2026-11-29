<?php

namespace App\Http\Middleware;

use App\Services\Products\CatalogLocales;
use Closure;
use Illuminate\Http\Request;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Symfony\Component\HttpFoundation\Response;

class SetAdminLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $previous = app()->getLocale();
        $locale = $request->session()->get('admin_locale', 'ru');
        app()->setLocale(is_string($locale) && CatalogLocales::supported($locale) ? $locale : 'ru');
        // On an update of an admin component Livewire replays this middleware through a pipeline
        // that returns at once, before the component is hydrated. Putting the old language back
        // there left everything built while hydrating - the tabs of a list - in Russian
        // (decision of 2026-11-27). The update request belongs to the admin as a whole.
        if (app(HandleRequests::class)->isLivewireRoute()) {
            return $next($request);
        }
        try {
            return $next($request);
        } finally {
            // The admin preference must not leak into the public API or bot.
            app()->setLocale($previous);
        }
    }
}
