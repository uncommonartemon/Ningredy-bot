<?php

namespace App\Services\Catalog;

use App\Models\StockUnit;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * The number of a unit as a person types it or a scanner sends it (decision of 2026-12-23): «U-000642», «u642», «U 642»,
 * «№642», «#642», «000642», «642», and the same key on a Cyrillic layout, «г-000642». The one reader of it for the lists
 * of the admin, its search above every page, the search of products and the chat.
 *
 * A number written with its mark - the letter, «№» or «#» - means a unit wherever it is typed. Bare digits are a price, a
 * capacity and a model just as well: they mean a unit only where the place says so, and `marked` tells the two apart. «#642» is how the bot writes a product's
 * id as well: the chat, where a word is acted on at once, reads `productId` beside the unit and asks which was meant.
 */
final readonly class UnitNumber
{
    /** As many digits as the counter can come to; a longer row of them is a barcode or a serial number. */
    private const int DIGITS = 9;

    /** The letter of the number, and what its key types on a Cyrillic layout. */
    private const string LETTER = '[uг]';

    /**
     * @param  string  $code  as the books write it: U-000642
     * @param  bool  $marked  written with its letter or a sign of a number, not as bare digits
     * @param  bool  $signed  among the marked: with «№» or «#», which begin no name of a model, as a letter does
     * @param  ?int  $productId  the product's id the same text is in the chat: «#642», without the letter of a unit
     */
    private function __construct(public string $code, public bool $marked, public bool $signed, public ?int $productId) {}

    /** What was typed as a unit's number, or null when it is something else. Nothing is said of whether the unit exists. */
    public static function read(?string $typed): ?self
    {
        // A number copied from a window of the admin may carry signs that show nothing: a word joiner holds it in one line.
        $typed = trim((string) preg_replace(['/[\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '/\s+/u'], ['', ' '], mb_scrub((string) $typed)));
        if (preg_match('/^(?<sign>[№#] ?)?(?<letter>'.self::LETTER.' ?[-‐‑‒–—−]? ?)?(?<digits>[0-9]{1,'.self::DIGITS.'})$/iuD', $typed, $read) !== 1
            || (int) $read['digits'] === 0) {
            return null;
        }

        return new self(self::written((int) $read['digits']), $read['sign'].$read['letter'] !== '', $read['sign'] !== '',
            str_starts_with($read['sign'], '#') && $read['letter'] === '' ? (int) $read['digits'] : null);
    }

    /** The same where bare digits are something else: a price, a size, a product's id. */
    public static function marked(?string $typed): ?self
    {
        $number = self::read($typed);

        return $number?->marked === true ? $number : null;
    }

    /** A number of the counter as the books write it. */
    public static function written(int $number): string
    {
        return 'U-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }

    public function unit(): ?StockUnit
    {
        return StockUnit::query()->firstWhere('code', $this->code);
    }

    /**
     * Narrows a list to what the number names: a number with its mark is that row alone, bare digits keep the usual search
     * and add the row to it.
     *
     * @param  int  $key  the row of the list the unit is, or is in
     * @param  Closure(Builder): mixed  $usual  the list's own search
     */
    public function narrow(Builder $query, int $key, Closure $usual): Builder
    {
        return $this->marked ? $query->whereKey($key)
            : $query->where(fn (Builder $any): Builder => $any->where(function (Builder $found) use ($usual): void {
                $usual($found);
            })->orWhere($any->getModel()->getQualifiedKeyName(), $key));
    }

    /** The row the number names stands before the others. */
    public static function first(Builder $query, int $key): Builder
    {
        return $query->orderByRaw('case when '.$query->getQuery()->getGrammar()->wrap($query->getModel()->getQualifiedKeyName()).' = ? then 0 else 1 end', [$key]);
    }
}
