<?php

namespace App\Http\Middleware;

use App\Services\Catalog\Carts;
use App\Services\Catalog\CategoryBoard;
use App\Services\Catalog\CustomerPricing;
use App\Services\Catalog\ShopContacts;
use App\Services\Products\CatalogLocales;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'appName' => config('app.name'),
            // The shop's languages and the ones product text is translated into; a
            // missing translation falls back to the first shop language, then English.
            'catalogLocales' => fn (): array => [
                'storefront' => CatalogLocales::storefrontLocales(),
                'content' => array_keys(CatalogLocales::contentTranslations()),
            ],
            // The kinds of goods for the header's menu (decision of 2026-12-23). A partial reload of the catalog's list
            // does not ask for it.
            'board' => fn (): array => CategoryBoard::forHeader(),
            // How a visitor reaches the shop; null while the shop has set nothing.
            'shop' => fn (): ?array => ShopContacts::forStorefront(),
            // The signed-in customer, for the account link and the mark on their own prices.
            'customer' => function (): ?array {
                $pricing = app(CustomerPricing::class);
                $customer = $pricing->customer();

                return $customer === null ? null : ['name' => $customer->name, 'group' => $pricing->group()?->name];
            },
            // The browser's current cart for the header and the buttons (decision of 2026-12-17): its code, how many
            // pieces it counts, which offers are in it and how many, and when it was read. No cookie, no query.
            'cart' => fn (): array => app(Carts::class)->summary($request),
        ];
    }
}
