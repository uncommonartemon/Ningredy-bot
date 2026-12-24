<?php

namespace App\Http\Controllers\Buyout;

use App\Services\Buyout\BuyoutLink;
use App\Services\Buyout\BuyoutPage;
use App\Services\Buyout\BuyoutStamp;
use App\Services\Buyout\SellerAnswer;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page a seller follows a request by, and the answers sent from it (decision of 2026-12-24). Opening it changes nothing,
 * so a messenger that opens every link for a preview does no harm. The address is the proof; there is no session here.
 */
class FollowController
{
    public function __invoke(Request $request): Response
    {
        $key = (string) $request->route('key');
        // The address alone says the language: the page is often opened from another one.
        $lang = (string) $request->route('lang', 'cs');
        $offer = BuyoutLink::find($key);
        if ($offer === null) {
            return BuyoutPage::error($request, 404);
        }
        if ($request->isMethodSafe()) {
            return BuyoutPage::follow($lang, $offer);
        }
        $error = SellerAnswer::take($request, $offer);
        if ($error === null) {
            return redirect()->to(BuyoutLink::path($lang, $key), 303);
        }
        $stamp = $request->input('started');

        // The page as the request is now, with what was typed. A stamp that is still good is kept, as in the main form.
        return BuyoutPage::follow($lang, $offer, ['error' => $error, 'did' => $request->input('do'), 'reason' => SellerAnswer::reason($request),
            'started' => BuyoutStamp::check($stamp, SellerAnswer::stampOf($offer)) === BuyoutStamp::STALE ? null : $stamp,
        ], in_array($error, SellerAnswer::MOVED, true) ? 409 : 422);
    }
}
