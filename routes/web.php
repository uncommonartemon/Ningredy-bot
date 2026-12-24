<?php

use App\Http\Controllers\Account\AccountController;
use App\Http\Controllers\Admin\AdminerController;
use App\Http\Controllers\AdminLocaleController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\SearchEngineController;
use App\Http\Controllers\SearchSuggestController;
use App\Http\Controllers\SmallPhotoController;
use App\Http\Middleware\AdminerAccess;
use App\Services\Products\CatalogLocales;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;

// The start page shows the shop; the catalog with its filters lives at /catalog.
Route::get('/', HomeController::class)->name('home');
Route::get('/search/suggest', SearchSuggestController::class)->middleware('throttle:suggest')->name('search.suggest');
Route::get('/catalog', CatalogController::class)->name('catalog');
Route::get('/products/{product:slug}', ProductController::class)->name('products.show');

// A cart with an address of its own (decision of 2026-12-17): its page, and the answers its panel, the shop's buttons
// and the page's own controls ask for. `/cart/{code}` comes last: the words before it are not codes.
Route::middleware('throttle:cart')->group(function (): void {
    Route::get('/cart', [CartController::class, 'index'])->name('cart');
    Route::get('/cart/state', [CartController::class, 'state'])->name('cart.state');
    Route::post('/cart/items', [CartController::class, 'add'])->name('cart.add');
    Route::post('/cart/fresh', [CartController::class, 'fresh'])->name('cart.fresh');
    Route::post('/cart/{code}/items', [CartController::class, 'addTo'])->name('cart.items.add');
    // Eighteen digits still are an integer of PHP; a longer number is no offer's, and the address is not found.
    Route::put('/cart/{code}/items/{variant}', [CartController::class, 'put'])->where('variant', '\d{1,18}')->name('cart.items.put');
    Route::delete('/cart/{code}/items/{variant}', [CartController::class, 'remove'])->where('variant', '\d{1,18}')->name('cart.items.remove');
    Route::post('/cart/{code}/use', [CartController::class, 'use'])->name('cart.use');
    Route::post('/cart/{code}/take', [CartController::class, 'take'])->name('cart.take');
    Route::get('/cart/{code}', [CartController::class, 'show'])->name('cart.show');
});

// What a search engine asks for before it reads a page: the shop's pages and where not to go. No session, no cookie.
Route::get('/sitemap.xml', [SearchEngineController::class, 'sitemap'])->withoutMiddleware('web')->name('sitemap');
Route::get('/robots.txt', [SearchEngineController::class, 'robots'])->withoutMiddleware('web')->name('robots');

// A small copy of a product's photo that is not on the disk yet: the web server gives the ones that are (SmallPhotos). The
// whole address is taken here, so that a wrong one is refused here and by nothing else under /storage. No session, no cookie.
Route::get('/storage/small/{address}', SmallPhotoController::class)->where('address', '.*')->withoutMiddleware('web')->name('photos.small');

// The shop's accounts: no open sign-up, a customer comes through their group's invitation link.
Route::get('/account', [AccountController::class, 'show'])->name('account');
Route::get('/account/login', [AccountController::class, 'loginForm'])->name('account.login');
Route::post('/account/login', [AccountController::class, 'login']);
Route::post('/account/logout', [AccountController::class, 'logout'])->name('account.logout');
Route::get('/account/join/{code}', [AccountController::class, 'joinForm'])->where('code', '[a-z0-9]{8,40}')->name('account.join');
Route::post('/account/join/{code}', [AccountController::class, 'join'])->where('code', '[a-z0-9]{8,40}');

Route::post('/admin/locale/{locale}', AdminLocaleController::class)
    ->whereIn('locale', array_keys(CatalogLocales::LABELS))->name('admin.locale');

// Adminer carries its own CSRF token on every form.
Route::any('/admin/adminer', AdminerController::class)->middleware(AdminerAccess::class)
    ->withoutMiddleware(ValidateCsrfToken::class)->name('admin.adminer');
