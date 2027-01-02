<?php

namespace App\Services\Catalog;

/**
 * Which computer a memory module goes into, read from the format its card names (decision of 2026-12-28). A card writes the
 * format in the maker's words - «260-pin SO-DIMM», «UDIMM», «Registered DIMM» - and a buyer knows only what stands on their
 * desk. As `PlainColour` knows the words of colours, this class alone knows the words of formats.
 *
 * A format none of whose words is known has no place: a bare «DIMM» may be a desktop's module or a server's, and nothing is
 * guessed for the buyer.
 */
final class ModuleFormat
{
    public const string LAPTOP = 'laptop';

    public const string DESKTOP = 'desktop';

    public const string SERVER = 'server';

    /** place => the words that name its formats. In this order: «unbuffered SO-DIMM» goes into a laptop. */
    private const array WORDS = [
        self::LAPTOP => 'c?so-?dimm|(?:lp)?camm2?',
        self::SERVER => '(?:l|m)?r-?dimm|fb-?dimm|registered',
        self::DESKTOP => 'c?u-?dimm|unbuffered',
    ];

    /** @return self::LAPTOP|self::DESKTOP|self::SERVER|null */
    public static function place(string $written): ?string
    {
        foreach (self::WORDS as $place => $words) {
            if (preg_match('/(?<![\p{L}\d])(?:'.$words.')(?![\p{L}\d])/iu', $written) === 1) {
                return $place;
            }
        }

        return null;
    }

    /** Whether the format is the RDIMM the page names by its word, and not another of a server's. */
    public static function isRegistered(string $written): bool
    {
        return preg_match('/(?<![\p{L}\d])(?:r-?dimm|registered)(?![\p{L}\d])/iu', $written) === 1;
    }

    /**
     * Whether two texts name one format in other words: «260-pin SO-DIMM» and «SODIMM», «Unbuffered DIMM» and «UDIMM». The
     * contacts are a difference only where both name them.
     */
    public static function same(string $one, string $other): bool
    {
        $read = function (string $written): array {
            preg_match('/^(?:(\d{3})-pin )?(.*)$/su', mb_strtolower(trim($written)), $said);

            return [$said[1], preg_replace(['/\bso-?dimm\b/u', '/\b(?:unbuffered |u-?)dimm\b/u', '/\b(?:registered |r-?)dimm\b/u'], ['so-dimm', 'udimm', 'rdimm'], $said[2])];
        };
        [[$pins, $format], [$otherPins, $otherFormat]] = [$read($one), $read($other)];

        return $format === $otherFormat && ($pins === $otherPins || $pins === '' || $otherPins === '');
    }

    /** @return list<string> the places in the order a buyer is asked */
    public static function places(): array
    {
        return [self::LAPTOP, self::DESKTOP, self::SERVER];
    }
}
