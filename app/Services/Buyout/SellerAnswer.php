<?php

namespace App\Services\Buyout;

use App\Jobs\TellOfSellerAnswer;
use App\Models\BuyoutRequest;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use RuntimeException;

use function Illuminate\Support\defer;

/**
 * What a seller does on the page of a request (decision of 2026-12-24): agrees to the price, declines it, or withdraws the
 * offer. The page may be hours old, open twice, or the shop may be changing the price this second, so the row is written
 * only if it still is what the seller was shown, in one statement.
 */
final class SellerAnswer
{
    public const string AGREE = 'agree';

    public const string DECLINE = 'decline';

    public const string WITHDRAW = 'withdraw';

    public const int REASON = 500;

    /** What the page is told with 409: the request is no longer what the form was made for. The rest is the form itself, 422. */
    public const array MOVED = ['changed', 'price_changed', 'expired', 'arrived'];

    /** Null when it is done, or was done already by the same press; else the key of the sentence in `buyout.follow.errors`. */
    public static function take(Request $request, BuyoutRequest $offer): ?string
    {
        $asked = $request->input('do');
        if (! in_array($asked, [self::AGREE, self::DECLINE, self::WITHDRAW], true)) {
            return 'unclear';
        }
        $named = $request->input('price');
        if (self::isDone($offer, $asked, $named)) {
            return null;
        }
        $moved = self::moved($offer, $asked, $named);
        if ($moved !== null) {
            return $moved;
        }
        $stamp = BuyoutStamp::check($request->input('started'), self::stampOf($offer));
        if ($stamp !== BuyoutStamp::GOOD) {
            return $stamp;
        }
        if ($asked === self::AGREE && $request->input('agreed') !== '1') {
            return 'tick';
        }
        $reason = $asked === self::DECLINE ? self::reason($request) : '';
        if (mb_strlen($reason) > self::REASON) {
            return 'reason_long';
        }

        if (! self::write($offer, $asked, $reason === '' ? null : $reason)) {
            $offer->refresh();

            return self::isDone($offer, $asked, $named) ? null : (self::moved($offer, $asked, $named) ?? 'changed');
        }
        [$id, $price, $again] = [(int) $offer->id, $offer->offer_price, $offer->arrived_at !== null];
        // After the seller has the answer, as with a new request.
        defer(fn () => TellOfSellerAnswer::dispatch($id, $asked, $price, $reason !== '', $again));

        return null;
    }

    /** What the seller typed, as plain lines; longer than allowed is kept a little longer, so that it is refused and shown. */
    public static function reason(Request $request): string
    {
        $typed = $request->input('reason');

        return is_string($typed) ? mb_substr(trim((string) preg_replace('/[^\P{C}\n]+/u', '', str_replace(["\r\n", "\r"], "\n", $typed))), 0, 2000) : '';
    }

    /** The price as the form names it. */
    public static function named(BuyoutRequest $offer): string
    {
        return $offer->offer_price === null ? '' : number_format($offer->offer_price, 2, '.', '');
    }

    /** A stamp of one request's page is good for no other form. */
    public static function stampOf(BuyoutRequest $offer): string
    {
        return 'buyout-request-'.$offer->id;
    }

    /** The same press twice, or a second tab: the request already is where this answer leads. */
    private static function isDone(BuyoutRequest $offer, string $asked, mixed $named): bool
    {
        return $asked === self::AGREE
            ? in_array($offer->status, [BuyoutRequest::AGREED, BuyoutRequest::ARRIVED], true) && $offer->seller_answer === BuyoutRequest::SAID_YES && $named === self::named($offer)
            : $offer->status === BuyoutRequest::WITHDRAWN;
    }

    /** Why this can no longer be answered so, or null. */
    private static function moved(BuyoutRequest $offer, string $asked, mixed $named): ?string
    {
        if ($asked === self::WITHDRAW) {
            return BuyoutProgress::canWithdraw($offer) ? null : ($offer->arrived_at !== null ? 'arrived' : 'changed');
        }

        return match (true) {
            $offer->status !== BuyoutRequest::OFFERED || $offer->offer_price === null => 'changed',
            $named !== self::named($offer) => 'price_changed',
            ! BuyoutProgress::priceHolds($offer) => 'expired',
            default => null,
        };
    }

    private static function write(BuyoutRequest $offer, string $asked, ?string $reason): bool
    {
        $values = match ($asked) {
            // Agreed to another price when the thing is here already: nothing is waited for any more.
            self::AGREE => ['status' => $offer->arrived_at === null ? BuyoutRequest::AGREED : BuyoutRequest::ARRIVED, 'seller_answer' => BuyoutRequest::SAID_YES],
            self::DECLINE => ['status' => BuyoutRequest::WITHDRAWN, 'seller_answer' => BuyoutRequest::SAID_NO],
            self::WITHDRAW => ['status' => BuyoutRequest::WITHDRAWN, 'seller_answer' => BuyoutRequest::TOOK_BACK],
        };
        $still = BuyoutRequest::query()->whereKey($offer->id);
        foreach (['status', 'offer_price', 'offered_at', 'arrived_at'] as $column) {
            $still->where($column, $offer->getRawOriginal($column));
        }
        try {
            return $still->update([...$values, 'seller_reason' => $reason]) === 1;
        } catch (QueryException $exception) {
            // A failed query is told with its values, and the seller's reason is not for the log.
            throw new RuntimeException('A seller\'s answer was not saved: '.($exception->getPrevious()?->getMessage() ?? 'the query failed'));
        }
    }
}
