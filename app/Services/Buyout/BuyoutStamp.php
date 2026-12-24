<?php

namespace App\Services\Buyout;

/**
 * The signed time the server puts into the form. The page has no session, so this is what tells a person from a machine:
 * nobody fills the form in a few seconds, and a stamp cannot be made up or kept for longer than a day.
 */
final class BuyoutStamp
{
    public const int SOONEST_SECONDS = 4;

    public const int LATEST_SECONDS = 86400;

    public const string GOOD = 'good';

    public const string TOO_SOON = 'too_soon';

    public const string STALE = 'stale';

    public static function make(): string
    {
        return self::signed((string) now()->timestamp);
    }

    /** `good`, `too_soon`, or `stale` for one too old, missing or not signed here. */
    public static function check(mixed $stamp): string
    {
        $time = is_string($stamp) && preg_match('/^(\d{1,12})\.[0-9a-f]{64}$/D', $stamp, $part) === 1 ? $part[1] : null;
        if ($time === null || ! hash_equals(self::signed($time), $stamp)) {
            return self::STALE;
        }
        $age = now()->timestamp - (int) $time;

        return match (true) {
            $age < self::SOONEST_SECONDS => self::TOO_SOON,
            $age > self::LATEST_SECONDS => self::STALE,
            default => self::GOOD,
        };
    }

    private static function signed(string $time): string
    {
        return $time.'.'.hash_hmac('sha256', 'buyout-form|'.$time, (string) config('app.key'));
    }
}
