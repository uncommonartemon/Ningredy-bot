<?php

namespace App\Services\Buyout;

/**
 * The shop's terms as sentences of the page (decision of 2026-12-24). A sentence is chosen by the value of a setting and
 * stands in the dictionary, one for each value; a term nobody set gives no sentence, so the page never promises for the shop.
 */
final class BuyoutTerms
{
    /**
     * @param  array<string, mixed>  $site  BuyoutSite::forPage()
     * @return array{reply: ?string, offer: ?string, postage: ?string, return: ?string, payout: ?string, payout_days: ?string, left: ?string}
     */
    public static function said(array $site, string $lang): array
    {
        $text = fn (string $key): string => (string) trans('buyout.terms.'.$key, [], $lang);
        $number = fn (string $key, ?int $count): ?string => $count === null ? null : trans_choice('buyout.terms.'.$key, $count, [], $lang);
        // Cash changes hands in person: where nobody can come, it is not a way to be paid.
        $payout = array_values(array_diff($site['payout'], $site['visits'] === null ? ['cash'] : []));
        $left = array_keys(array_filter(['payout' => $payout === [], 'postage' => $site['postage'] === null]));

        return [
            'reply' => $number('reply', $site['reply_hours']),
            'offer' => $number('offer', $site['offer_days']),
            'postage' => $site['postage'] === null ? null : $text('postage.'.$site['postage']),
            'return' => $site['return_cost'] === null ? null : $text('return.'.$site['return_cost']),
            'payout' => $payout === [] ? null : $text('payout.'.(count($payout) > 1 ? 'both' : $payout[0])),
            'payout_days' => $number('payout_days', $site['payout_days']),
            // What the page cannot say yet comes with the price: that much is always true.
            'left' => $left === [] ? null : $text('left.'.(count($left) > 1 ? 'both' : $left[0])),
        ];
    }
}
