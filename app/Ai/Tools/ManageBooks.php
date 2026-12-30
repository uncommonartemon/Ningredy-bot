<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\ReadsCalendarDays;
use App\Ai\Tools\Concerns\RecordsOperations;
use App\Exceptions\RefusedInTheChat;
use App\Models\TelegramUpdate;
use App\Services\Catalog\StockBooks;
use App\Services\Catalog\YearThreshold;
use App\Services\Telegram\TelegramDatabaseOperator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;
use Throwable;

/**
 * The books in numbers in the chat (decision of 2026-12-30): what the page «Учёт» shows, counted by the same `StockBooks`,
 * and the owner's own threshold for the turnover of a calendar year.
 */
class ManageBooks implements Tool
{
    use ReadsCalendarDays;
    use RecordsOperations;

    public function __construct(private readonly TelegramUpdate $update) {}

    public function description(): Stringable|string
    {
        return 'The shop\'s books in numbers, the same figures as the admin\'s page «Учёт» («сколько заработали за ноябрь», «на сколько закупили», «какой оборот за год», '
            .'«сколько осталось до порога»). action=show counts what was bought, sold, earned and written off from `from` to `until`, both days whole, the last '
            .'thirty days when none is named, and what is in stock now. Today is '.now()->toDateString().'. bought is what came in the period: a unit without a '
            .'purchase date is counted on the day it was entered, and bought_dated_by_entry says how many are - say so beside the sum when it is above zero. '
            .'year is the turnover of the current calendar year, whatever period was asked: the sales of the year, cancelled ones aside, with the owner\'s '
            .'`threshold` when one is set, how much is `left` to it, and `state`: below, near (nine tenths reached) or passed. '
            .'action=set_year_threshold writes that threshold («порог оборота 1 500 000», «убери порог» = 0). It is the owner\'s own number: never propose one, '
            .'name no law and give no advice about it.';
    }

    public function handle(Request $request): Stringable|string
    {
        try {
            app(TelegramDatabaseOperator::class)->assertAuthorized($this->update);

            return $this->json(match ((string) $request->string('action')) {
                'show' => ['ok' => true, ...self::shown(...self::days($request))],
                'set_year_threshold' => $this->setThreshold($request['year_threshold'] ?? null),
                default => ['ok' => false, 'error' => 'Unknown action.'],
            });
        } catch (RefusedInTheChat $refused) {
            return $this->json(['ok' => false, 'problems' => $refused->problems]);
        } catch (Throwable $exception) {
            return $this->json(['ok' => false, 'error' => mb_substr($exception->getMessage(), 0, 800)]);
        }
    }

    /** @return array<string, mixed> */
    private static function shown(mixed $from, mixed $until): array
    {
        $books = app(StockBooks::class)->summary($from, $until);

        return [
            'currency' => $books['currency'], 'from' => $books['from']->toDateString(), 'until' => $books['until']->toDateString(),
            'in_period' => [
                'bought' => $books['bought'], 'bought_units' => $books['bought_count'], 'bought_dated_by_entry' => $books['bought_by_entry'],
                'sold' => $books['sold'], 'sold_units' => $books['sold_count'], 'sales' => $books['sales_count'],
                'profit' => $books['profit'], 'sold_without_purchase_price' => $books['sold_unpriced'],
                'written_off' => $books['written_off'], 'written_off_units' => $books['written_off_count'],
            ],
            'in_stock_now' => ['units' => $books['in_stock'], 'without_purchase_price' => $books['unpriced'], 'invested' => $books['invested'],
                'at_site_prices' => $books['shelf_value']],
            'year' => $books['year'],
        ];
    }

    /** @return array<string, mixed> */
    private function setThreshold(mixed $threshold): array
    {
        if (! is_numeric($threshold)) {
            throw RefusedInTheChat::because('no_threshold', 'year_threshold is the sum itself, 0 to have none. Ask which it is.');
        }

        return $this->recordOperation($this->update, class_basename(self::class), 'set_year_threshold', ['year_threshold' => $threshold],
            function () use ($threshold): array {
                $before = YearThreshold::value();
                YearThreshold::save((float) $threshold === 0.0 ? null : $threshold);

                return ['threshold_before' => $before, 'year' => app(StockBooks::class)->summary()['year']];
            });
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['show', 'set_year_threshold'])->required(),
            'from' => $schema->string()->max(10)->description('For show: the first day of the period, YYYY-MM-DD.'),
            'until' => $schema->string()->max(10)->description('For show: the last day of the period, YYYY-MM-DD. Omit for up to now.'),
            'year_threshold' => $schema->number()->min(0)->max(YearThreshold::MAX)->description('For set_year_threshold: the sum the person named; 0 removes it.'),
        ];
    }
}
