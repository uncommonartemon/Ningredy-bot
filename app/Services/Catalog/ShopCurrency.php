<?php

namespace App\Services\Catalog;

/**
 * The currency the shop sells in, and how money said in words is read (decision of 2026-12-22). «Крон» names four
 * currencies in the world and one in this shop: asked which of them, a person repeated one price in three messages.
 */
final class ShopCurrency
{
    public const string CODE = 'CZK';

    /** For every agent that reads a person's words about money. */
    public const string RULE = 'The shop sells in CZK. An amount called «крон», «кч», «Kč» or "korun", or named without a currency, is in CZK: '
        .'never ask which crowns or which currency. Another currency only when the person names it.';

    /** The code a typed word means; null when the word is not a currency. */
    public static function read(string $word): ?string
    {
        $word = mb_strtolower(trim($word, " \t\n\r."));

        return match (true) {
            preg_match('/^(?:крон[аыу]?|кч|kč|kc|korun[ay]?)$/u', $word) === 1 => self::CODE,
            preg_match('/^[a-z]{3}$/', $word) === 1 => strtoupper($word),
            default => null,
        };
    }
}
