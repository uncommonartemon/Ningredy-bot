<?php

namespace App\Http\Controllers\Buyout;

use App\Models\BuyoutRequest;
use App\Services\Buyout\BuyoutPage;
use App\Services\Buyout\BuyoutPhotos;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** What the buyout page gives to a signed-in admin only (AdminPanelProvider): its preview and the pictures of a request. */
class BuyoutAdminController
{
    /** The same page without its domain: the form is seen and does not send. */
    public function preview(Request $request, string $lang = 'cs', ?string $page = null): Response
    {
        $response = BuyoutPage::show($request, $lang, preview: true, page: $page);
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    public function photo(BuyoutPhotos $photos, int $request, int $photo): Response
    {
        $name = BuyoutRequest::query()->findOrFail($request)->photoNames()[$photo] ?? null;
        abort_if($name === null || ! $photos->disk()->exists($name), 404);

        return $photos->disk()->response($name, headers: ['Content-Type' => 'image/jpeg', 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600', 'X-Robots-Tag' => 'noindex']);
    }
}
