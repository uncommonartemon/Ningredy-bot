<?php

namespace App\Services\Buyout;

use App\Models\BuyoutRequest;
use Carbon\CarbonInterface;

/**
 * Where a request stands, as its seller sees it (decision of 2026-12-24): one state, the line of steps with the current one
 * marked, and what the settings say at that step. Nothing here names the person: the link can be passed on.
 */
final class BuyoutProgress
{
    /** The way of a request that ends in a purchase. */
    private const array WAY = ['sent', 'looking', 'offered', 'agreed', 'arrived', 'bought'];

    /** @var array<string, string> the step each state of that way stands at */
    private const array AT = ['new' => 'looking', 'offered' => 'offered', 'expired' => 'offered', 'agreed' => 'agreed', 'arrived' => 'arrived', 'bought' => 'bought'];

    /** The last day a named price stands, or null when the shop has set no such term. */
    public static function lastDay(BuyoutRequest $request): ?CarbonInterface
    {
        $days = BuyoutSite::get()['offer_days'];

        return $days === null || $request->offered_at === null ? null : $request->offered_at->copy()->addDays($days)->endOfDay();
    }

    public static function priceHolds(BuyoutRequest $request): bool
    {
        return self::lastDay($request)?->isPast() !== true;
    }

    /** A thing that is with the shop is not withdrawn by a button: it has to be sent back. */
    public static function canWithdraw(BuyoutRequest $request): bool
    {
        return $request->arrived_at === null && in_array($request->status, [BuyoutRequest::NEW, BuyoutRequest::OFFERED, BuyoutRequest::AGREED], true);
    }

    /** new, offered, again (another price after the check), expired, agreed, arrived, bought, declined, refused, withdrawn */
    public static function state(BuyoutRequest $request): string
    {
        return match ($request->status) {
            BuyoutRequest::OFFERED => match (true) {
                // Marked as offered with no price written: there is nothing here to agree to.
                $request->offer_price === null => 'new',
                ! self::priceHolds($request) => 'expired',
                default => $request->arrived_at === null ? 'offered' : 'again',
            },
            BuyoutRequest::AGREED => 'agreed',
            BuyoutRequest::ARRIVED => 'arrived',
            BuyoutRequest::BOUGHT => 'bought',
            BuyoutRequest::DECLINED => 'declined',
            BuyoutRequest::WITHDRAWN => $request->seller_answer === BuyoutRequest::SAID_NO ? 'refused' : 'withdrawn',
            default => 'new',
        };
    }

    /** @return array<string, string> step => done, now, next, or end for the last step of a request that came to nothing */
    public static function steps(BuyoutRequest $request): array
    {
        $state = self::state($request);
        $been = ['sent' => 'done', 'looking' => 'done'];
        if (in_array($state, ['declined', 'refused', 'withdrawn'], true)) {
            return [...$been, ...($request->offered_at === null ? [] : ['offered' => 'done']), ...($request->arrived_at === null ? [] : ['arrived' => 'done']), $state => 'end'];
        }
        // A price named anew when the thing is already here comes after it, not before.
        if ($request->status === BuyoutRequest::OFFERED && $state !== 'new' && $request->arrived_at !== null) {
            return [...$been, 'arrived' => 'done', 'again' => 'now', 'bought' => 'next'];
        }
        $now = array_search(self::AT[$state], self::WAY, true);

        return array_combine(self::WAY, array_map(fn (int $place): string => $place <=> $now ? ($place < $now ? 'done' : 'next') : 'now', array_keys(self::WAY)));
    }

    /**
     * What is said under the state's own sentence: the shop's terms that belong to it, those that are set.
     *
     * @param  array<string, mixed>  $site  BuyoutSite::forPage()
     * @return list<string>
     */
    public static function facts(BuyoutRequest $request, array $site, string $lang): array
    {
        $terms = BuyoutTerms::said($site, $lang);
        $money = [$terms['payout'], $terms['payout_days']];

        return array_values(array_filter(match (self::state($request)) {
            'new' => [$terms['reply']],
            'again' => [$terms['return']],
            'agreed' => [$request->handover === BuyoutRequest::POST ? $terms['postage'] : null, ...$money,
                $terms['payout'] === null ? (string) trans('buyout.terms.left.payout', [], $lang) : null],
            'arrived' => [...$money, $terms['return']],
            'declined', 'refused' => [$request->arrived_at === null ? null : $terms['return']],
            default => [],
        }));
    }

    /** A price of the shop in crowns, with hard spaces; the small part only when there is one. */
    public static function crowns(float $price): string
    {
        return number_format($price, $price === floor($price) ? 0 : 2, ',', "\u{00A0}")."\u{00A0}Kč";
    }

    /** A day in words, as a sentence of the language takes it: «15. ledna 2027». */
    public static function day(CarbonInterface $day, string $lang): string
    {
        return str_replace(' ', "\u{00A0}", $day->copy()->locale($lang)->isoFormat($lang === 'cs' ? 'D. MMMM YYYY' : 'D MMMM YYYY'));
    }
}
