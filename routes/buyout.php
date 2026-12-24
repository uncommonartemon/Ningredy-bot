<?php

use App\Http\Controllers\Buyout\BuyoutController;
use App\Http\Controllers\Buyout\FollowController;
use App\Services\Buyout\BuyoutKindPages;
use App\Services\Buyout\BuyoutLink;
use App\Services\Buyout\BuyoutSite;
use Illuminate\Support\Facades\Route;

// The buyout page (decision of 2026-12-23): a second site on a domain of its own. No session, no cookie, no CSRF token -
// nobody is signed in there. Without BUYOUT_HOST there are no such addresses.
if (BuyoutSite::host() !== null) {
    Route::domain(BuyoutSite::host())->name('buyout.')->group(function (): void {
        Route::get('/', [BuyoutController::class, 'page'])->defaults('lang', 'cs')->name('page');
        Route::get('/{lang}', [BuyoutController::class, 'page'])->whereIn('lang', ['uk', 'en'])->name('page.in');
        // A page for each kind, at fixed addresses of the list: no free part, so an unknown address stays the site's own 404.
        foreach (BuyoutKindPages::keys() as $page) {
            foreach (BuyoutSite::LANGUAGES as $lang) {
                Route::get(BuyoutKindPages::path($lang, $page), [BuyoutController::class, 'page'])->defaults('lang', $lang)->defaults('page', $page)->name("kind.{$page}.{$lang}");
            }
        }
        Route::post('/', [BuyoutController::class, 'store'])->middleware('throttle:buyout')->name('store');
        // The page of one request, by its secret key alone (decision of 2026-12-24). Any text may stand for the key: a malformed
        // one is looked up and refused like a wrong one.
        Route::middleware('throttle:buyout-link')->group(function (): void {
            Route::get('/'.BuyoutLink::SENT.'/{key}', [BuyoutController::class, 'sent'])->name('sent');
            foreach (['' => 'follow', '/{lang}' => 'follow.in'] as $in => $name) {
                Route::match(['get', 'post'], $in.'/'.BuyoutLink::PAGE.'/{key}', FollowController::class)->whereIn('lang', ['uk', 'en'])->name($name);
            }
        });
        Route::get('/robots.txt', [BuyoutController::class, 'robots'])->name('robots');
        Route::get('/sitemap.xml', [BuyoutController::class, 'sitemap'])->name('sitemap');
    });
}
