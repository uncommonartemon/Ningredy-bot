<?php

namespace App\Http\Controllers;

use App\Services\Catalog\StorefrontSitemap;
use App\Services\Support\SiteHttps;
use Illuminate\Http\Response;

/**
 * The two files a search engine asks a site for before it reads a page (decision of 2026-12-11):
 * the list of the shop's pages and where not to go. Both name the host the request came to, so
 * a second installation names its own; neither starts a session or sets a cookie.
 */
class SearchEngineController extends Controller
{
    public function sitemap(StorefrontSitemap $sitemap): Response
    {
        return response($sitemap->xml(), 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    /**
     * The storefront is open; the admin, a customer's account and the search's own requests are
     * not pages to find. A filtered catalog is not closed here: it asks not to be indexed in its
     * own head, and a closed page would hide that from the reader.
     */
    public function robots(): Response
    {
        return response(implode("\n", [
            'User-agent: *',
            'Disallow: /admin',
            'Disallow: /account',
            'Disallow: /search/',
            '',
            'Sitemap: '.SiteHttps::address('/sitemap.xml'),
            '',
        ]), 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
