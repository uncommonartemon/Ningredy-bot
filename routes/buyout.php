<?php

use App\Http\Controllers\Buyout\BuyoutController;
use App\Services\Buyout\BuyoutSite;
use Illuminate\Support\Facades\Route;

// The buyout page (decision of 2026-12-23): a second site on a domain of its own. No session, no cookie, no CSRF token -
// nobody is signed in there. Without BUYOUT_HOST there are no such addresses.
if (BuyoutSite::host() !== null) {
    Route::domain(BuyoutSite::host())->name('buyout.')->group(function (): void {
        Route::get('/', [BuyoutController::class, 'page'])->defaults('lang', 'cs')->name('page');
        Route::get('/{lang}', [BuyoutController::class, 'page'])->whereIn('lang', ['uk', 'en'])->name('page.in');
        Route::post('/', [BuyoutController::class, 'store'])->middleware('throttle:buyout')->name('store');
        Route::get('/hotovo/{number}', [BuyoutController::class, 'sent'])->where('number', 'V-\d{6,}')->name('sent');
        Route::get('/robots.txt', [BuyoutController::class, 'robots'])->name('robots');
        Route::get('/sitemap.xml', [BuyoutController::class, 'sitemap'])->name('sitemap');
    });
}
