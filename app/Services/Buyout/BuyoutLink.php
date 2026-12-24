<?php

namespace App\Services\Buyout;

use App\Models\BuyoutRequest;
use Illuminate\Http\Request;

/**
 * The secret address a seller follows a request by (decision of 2026-12-24). Whoever has it sees the request and answers
 * for the seller, so it is treated as a password: 128 random bits, never in a log, a notice, the chat or the report.
 */
final class BuyoutLink
{
    /** The first part of the address of a request's page, and of the thank-you, which shows the link as well. */
    public const string PAGE = 'nabidka';

    public const string SENT = 'hotovo';

    /** Letters and digits only: a messenger cuts a link at a sign it takes for the end of a sentence. */
    public static function make(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function hash(string $key): string
    {
        return hash('sha256', $key);
    }

    /**
     * The request of a key, or null. The table is searched for the hash: how long a search takes then says nothing about
     * how much of a guessed key is right, and a failed query names no key.
     */
    public static function find(string $key): ?BuyoutRequest
    {
        $request = BuyoutRequest::query()->where('link_hash', self::hash($key))->first();

        return $request !== null && hash_equals((string) $request->link_key, $key) ? $request : null;
    }

    public static function path(string $lang, string $key): string
    {
        return rtrim(BuyoutPage::path($lang), '/').'/'.self::PAGE.'/'.$key;
    }

    /** The whole address in the seller's language, for the admin; null while the page has no domain. */
    public static function address(BuyoutRequest $request): ?string
    {
        return BuyoutSite::host() === null || $request->link_key === null ? null
            : 'https://'.BuyoutSite::host().self::path($request->lang, $request->link_key);
    }

    /** Whether the address asked for carries a key, a right one or not. */
    public static function isIn(Request $request): bool
    {
        return preg_match('~^/*(?:(?:uk|en)/+)?(?:'.self::PAGE.'|'.self::SENT.')(?:/|$)~', $request->decodedPath()) === 1;
    }
}
