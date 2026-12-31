<?php

namespace App\Services\Catalog;

use App\Models\AiOperation;
use App\Models\AiRun;
use App\Models\BuyoutRequest;
use App\Models\Product;
use App\Models\ProductDraft;
use App\Models\ProductGalleryRecipeVersion;
use App\Models\ProductSourceAttempt;
use App\Models\Sale;
use App\Models\StockUnit;
use App\Models\TelegramUpdate;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The number of a row of a list, typed into the search of that list (decision of 2026-12-30). «#12» and «№12» mean one
 * thing in every search field of the admin: the row with the number 12 of the list they are typed into, and nothing else.
 * Bare digits are words - a price, a capacity, a model - and beside what the words find the row that has the number stands
 * first. Every list, the search above every page and the pickers of products ask here; no table reads a number by itself.
 *
 * What a number looks like is `UnitNumber`'s answer; one with the letter of a unit is a unit's and no row's. The chat asks
 * `UnitNumber` alone: there «#12» is a product and a unit, and the person is asked.
 */
final readonly class RowNumber
{
    /** The lists that show a number of their rows, and the column it is kept in. The rows of any other have none to type. */
    private const array SHOWN = [
        Product::class => 'id', ProductDraft::class => 'id', StockUnit::class => 'code', Sale::class => 'code', BuyoutRequest::class => 'number',
        AiRun::class => 'id', AiOperation::class => 'id', ProductSourceAttempt::class => 'id', ProductGalleryRecipeVersion::class => 'id',
        TelegramUpdate::class => 'update_id',
    ];

    /** @param  bool  $marked  written with «#» or «№», not as bare digits */
    private function __construct(public int $digits, public bool $marked) {}

    public static function read(?string $typed): ?self
    {
        $number = UnitNumber::read($typed);

        return $number === null || $number->lettered ? null : new self($number->digits, $number->signed);
    }

    /**
     * The column that keeps the number the list shows; null for a list whose rows have none.
     *
     * @param  class-string<Model>  $model
     */
    public static function columnOf(string $model): ?string
    {
        return self::SHOWN[$model] ?? null;
    }

    /**
     * The row of the list that has the number, or null when none has it.
     *
     * @param  class-string<Model>  $model
     */
    public function keyIn(string $model): ?int
    {
        $column = self::columnOf($model);
        if ($column === null) {
            return null;
        }
        $written = match ($model) {
            StockUnit::class => UnitNumber::written($this->digits),
            Sale::class => Sale::codeFor($this->digits),
            BuyoutRequest::class => BuyoutRequest::numberOf($this->digits),
            default => $this->digits,
        };

        return $model::query()->where($column, $written)->value('id');
    }

    /**
     * The whole search of a place that is no table: a number with its mark is its row alone or nothing, bare digits keep
     * the usual search with the row before the others, and any other text is the usual search.
     *
     * @param  Closure(Builder): mixed  $usual  the place's own search
     */
    public static function search(Builder $query, string $typed, Closure $usual): Builder
    {
        $number = self::read($typed);
        $key = $number?->keyIn($query->getModel()::class);
        if ($number?->marked === true) {
            return self::only($query, $key);
        }
        if ($key === null) {
            $usual($query);

            return $query;
        }

        return self::first(self::beside($query, [$key], $usual), [$key]);
    }

    /** That row alone; nothing when there is none. */
    public static function only(Builder $query, ?int $key): Builder
    {
        return $key === null ? $query->whereRaw('1 = 0') : $query->whereKey($key);
    }

    /**
     * What the usual search finds, and the rows the number names.
     *
     * @param  list<int>  $keys
     * @param  Closure(Builder): mixed  $usual
     */
    public static function beside(Builder $query, array $keys, Closure $usual): Builder
    {
        return $query->where(fn (Builder $any): Builder => $any->where(function (Builder $found) use ($usual): void {
            $usual($found);
        })->orWhereIn($any->getModel()->getQualifiedKeyName(), $keys));
    }

    /**
     * The rows the number names stand before the others, in the order they are given.
     *
     * @param  list<int>  $keys
     */
    public static function first(Builder $query, array $keys): Builder
    {
        foreach ($keys as $key) {
            $query->orderByRaw('case when '.$query->getQuery()->getGrammar()->wrap($query->getModel()->getQualifiedKeyName()).' = ? then 0 else 1 end', [$key]);
        }

        return $query;
    }
}
