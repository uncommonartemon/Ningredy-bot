<?php

namespace App\Services\Catalog;

use App\Models\StockUnit;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The shop's books in numbers (operator's decision, 2026-11-11): what is on the shelf and what it cost, what was bought and sold lately, and what
 * was earned. Everything is counted from the units; a unit without a purchase price is
 * counted apart instead of as a free one. What was bought, sold and earned is counted for a
 * period, the last thirty days unless one is given (decision of 2026-12-06). A unit is bought on
 * the day it came, `StockUnit::CAME_ON`, and the turnover of the current calendar year stands
 * beside the period, whatever it is (decisions of 2026-12-30).
 */
class StockBooks
{
    /**
     * @return array{currency: string, other_currencies: int, in_stock: int, unpriced: int, invested: float, shelf_value: float,
     *     expected_profit: float, bought: float, bought_count: int, bought_by_entry: int, sold: float, sold_count: int, profit: float,
     *     sold_cost: float, sold_unpriced: int, sales_count: int, average_sale: float, written_off: float, written_off_count: int,
     *     written_off_unpriced: int, from: Carbon, until: Carbon,
     *     year: array{year: int, turnover: float, threshold: ?float, left: ?float, state: 'below'|'near'|'passed'|null}}
     */
    public function summary(?CarbonInterface $from = null, ?CarbonInterface $until = null): array
    {
        [$units, $currency, $others] = $this->units();
        [$from, $until] = self::period($from, $until);
        $inStock = $units->where('status', StockUnit::IN_STOCK);
        $priced = $inStock->whereNotNull('purchase_price');
        $bought = $units->filter(fn ($unit): bool => $unit->purchase_price !== null && $unit->came_on !== null
            && Carbon::parse($unit->came_on)->between($from, $until));
        $sold = self::soldIn($units, $from, $until);
        $soldPriced = $sold->filter(fn ($unit): bool => $unit->purchase_price !== null && $unit->sold_price !== null);
        $sales = $sold->pluck('sale_id')->filter()->unique()->count();
        // What left without a sale in the period (decision of 2026-12-12): money paid for items that brought none back.
        $writtenOff = $units->filter(fn ($unit): bool => $unit->status === StockUnit::WRITTEN_OFF && $unit->written_off_at !== null
            && Carbon::parse($unit->written_off_at)->between($from, $until));

        return [
            'currency' => $currency, 'other_currencies' => $others, 'from' => $from, 'until' => $until,
            'sales_count' => $sales, 'average_sale' => $sales > 0 ? (float) $sold->sum('sold_price') / $sales : 0.0,
            'in_stock' => $inStock->count(), 'unpriced' => $inStock->count() - $priced->count(),
            'invested' => (float) $priced->sum('purchase_price'),
            'shelf_value' => (float) $inStock->sum('shelf_price'),
            'expected_profit' => (float) $priced->whereNotNull('shelf_price')->sum(fn ($unit): float => $unit->shelf_price - $unit->purchase_price),
            'bought' => (float) $bought->sum('purchase_price'), 'bought_count' => $bought->count(),
            'bought_by_entry' => $bought->whereNull('purchased_at')->count(),
            'sold' => (float) $sold->sum('sold_price'), 'sold_count' => $sold->count(),
            'profit' => (float) $soldPriced->sum(fn ($unit): float => $unit->sold_price - $unit->purchase_price),
            'sold_cost' => (float) $soldPriced->sum('purchase_price'),
            'sold_unpriced' => $sold->count() - $soldPriced->count(),
            'written_off' => (float) $writtenOff->sum('purchase_price'), 'written_off_count' => $writtenOff->count(),
            'written_off_unpriced' => $writtenOff->whereNull('purchase_price')->count(),
            'year' => self::year($units),
        ];
    }

    /**
     * The turnover of the current calendar year and how it stands to the owner's threshold, when there is one: near it
     * from nine tenths on.
     *
     * @param  Collection<int, object>  $units
     * @return array{year: int, turnover: float, threshold: ?float, left: ?float, state: 'below'|'near'|'passed'|null}
     */
    private static function year(Collection $units): array
    {
        $turnover = round((float) self::soldIn($units, now()->startOfYear(), now()->endOfYear())->sum('sold_price'), 2);
        $threshold = YearThreshold::value();

        return ['year' => now()->year, 'turnover' => $turnover, 'threshold' => $threshold,
            // Below zero it is how much the threshold is passed by.
            'left' => $threshold === null ? null : round($threshold - $turnover, 2),
            'state' => match (true) {
                $threshold === null => null,
                $turnover > $threshold => 'passed',
                $turnover * 10 >= $threshold * 9 => 'near',
                default => 'below',
            }];
    }

    /**
     * Money by month, the oldest month first.
     *
     * @return array{labels: list<string>, bought: list<float>, sold: list<float>, profit: list<float>, bought_by_entry: int, currency: string}
     */
    public function monthly(int $months = 12): array
    {
        [$units, $currency] = $this->units();
        $keys = collect(range($months - 1, 0))->map(fn (int $back): string => now()->startOfMonth()->subMonths($back)->format('Y-m'));
        $empty = $keys->mapWithKeys(fn (string $key): array => [$key => 0.0]);
        $bought = $empty->all();
        $sold = $empty->all();
        $profit = $empty->all();
        $byEntry = 0;
        foreach ($units as $unit) {
            $boughtIn = $unit->came_on === null ? null : Carbon::parse($unit->came_on)->format('Y-m');
            if ($unit->purchase_price !== null && isset($bought[$boughtIn])) {
                $bought[$boughtIn] += $unit->purchase_price;
                $byEntry += $unit->purchased_at === null ? 1 : 0;
            }
            $soldIn = $unit->status !== StockUnit::SOLD || $unit->sold_at === null ? null : Carbon::parse($unit->sold_at)->format('Y-m');
            if ($unit->sold_price !== null && isset($sold[$soldIn])) {
                $sold[$soldIn] += $unit->sold_price;
                $profit[$soldIn] += $unit->purchase_price === null ? 0.0 : $unit->sold_price - $unit->purchase_price;
            }
        }

        return ['labels' => $keys->map(fn (string $key): string => Carbon::createFromFormat('!Y-m', $key)->format('m.Y'))->all(),
            'bought' => array_values($bought), 'sold' => array_values($sold), 'profit' => array_values($profit),
            'bought_by_entry' => $byEntry, 'currency' => $currency];
    }

    /**
     * What was sold and earned through the period, step by step: by day up to three months, by month beyond.
     *
     * @return array{labels: list<string>, sold: list<float>, profit: list<float>, count: list<int>, currency: string, by: string}
     */
    public function series(?CarbonInterface $from = null, ?CarbonInterface $until = null): array
    {
        [$units, $currency] = $this->units();
        [$from, $until] = self::period($from, $until);
        $byDay = $from->diffInDays($until) <= 92;
        [$key, $label] = $byDay ? ['Y-m-d', 'd.m'] : ['Y-m', 'm.Y'];
        $steps = [];
        for ($step = $byDay ? $from->copy() : $from->copy()->startOfMonth(); $step->lte($until); $byDay ? $step->addDay() : $step->addMonth()) {
            $steps[$step->format($key)] = ['label' => $step->format($label), 'sold' => 0.0, 'profit' => 0.0, 'count' => 0];
        }
        foreach (self::soldIn($units, $from, $until) as $unit) {
            $at = Carbon::parse($unit->sold_at)->format($key);
            if (isset($steps[$at]) && $unit->sold_price !== null) {
                $steps[$at]['sold'] += $unit->sold_price;
                $steps[$at]['profit'] += $unit->purchase_price === null ? 0.0 : $unit->sold_price - $unit->purchase_price;
                $steps[$at]['count']++;
            }
        }

        return ['labels' => array_column($steps, 'label'), 'sold' => array_column($steps, 'sold'), 'profit' => array_column($steps, 'profit'),
            'count' => array_column($steps, 'count'), 'currency' => $currency, 'by' => $byDay ? 'day' : 'month'];
    }

    /**
     * The period's money by how it was paid, the largest first; a sale nobody said it of stands under an empty name.
     *
     * @return array{currency: string, rows: list<array{payment: string, sold: float, count: int}>}
     */
    public function byPayment(?CarbonInterface $from = null, ?CarbonInterface $until = null): array
    {
        return $this->grouped('payment_method', $from, $until, 'payment');
    }

    /**
     * The products that brought the most money in the period.
     *
     * @return array{currency: string, rows: list<array{title: string, sold: float, count: int}>}
     */
    public function topProducts(?CarbonInterface $from = null, ?CarbonInterface $until = null, int $most = 8): array
    {
        $top = $this->grouped('product_title', $from, $until, 'title');

        return [...$top, 'rows' => array_slice($top['rows'], 0, $most)];
    }

    /** @return array{currency: string, rows: list<array<string, mixed>>} */
    private function grouped(string $by, ?CarbonInterface $from, ?CarbonInterface $until, string $name): array
    {
        [$units, $currency] = $this->units();
        [$from, $until] = self::period($from, $until);
        $rows = self::soldIn($units, $from, $until)->whereNotNull('sold_price')->groupBy(fn ($unit): string => (string) $unit->{$by})
            ->map(fn (Collection $group, string $key): array => [$name => $key, 'sold' => (float) $group->sum('sold_price'), 'count' => $group->count()])
            ->sortByDesc('sold')->values()->all();

        return ['currency' => $currency, 'rows' => $rows];
    }

    /**
     * The period the books are asked about, whole days: the last thirty days unless said otherwise.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function period(?CarbonInterface $from = null, ?CarbonInterface $until = null): array
    {
        $until = Carbon::instance($until ?? now())->endOfDay();
        $from = Carbon::instance($from ?? $until->copy()->subDays(30))->startOfDay();

        return $from->gt($until) ? [$until->copy()->startOfDay(), $from->copy()->endOfDay()] : [$from, $until];
    }

    /** @param  Collection<int, object>  $units */
    private static function soldIn(Collection $units, Carbon $from, Carbon $until): Collection
    {
        return $units->filter(fn ($unit): bool => $unit->status === StockUnit::SOLD && $unit->sold_at !== null
            && Carbon::parse($unit->sold_at)->between($from, $until));
    }

    /**
     * The units in the shop's main currency, with their configuration's price beside them.
     *
     * @return array{0: Collection<int, object>, 1: string, 2: int}
     */
    private function units(): array
    {
        // A sold unit outlives its product, so the configuration is joined only where it still exists.
        $rows = StockUnit::query()->leftJoin('product_variants', 'product_variants.id', '=', 'stock_units.product_variant_id')
            ->leftJoin('sales', 'sales.id', '=', 'stock_units.sale_id')
            ->select(['stock_units.status', 'stock_units.purchase_price', 'stock_units.purchased_at', 'stock_units.sold_at',
                'stock_units.sold_price', 'stock_units.currency', 'stock_units.sale_id', 'stock_units.product_title', 'stock_units.written_off_at',
                'sales.payment_method', 'product_variants.price as shelf_price', 'product_variants.currency as shelf_currency'])
            ->selectRaw(StockUnit::CAME_ON.' as came_on')->get()
            ->map(fn (StockUnit $unit): object => (object) [
                'sale_id' => $unit->getAttribute('sale_id'), 'product_title' => $unit->getAttribute('product_title') ?? '—',
                'payment_method' => $unit->getAttribute('payment_method'),
                'status' => $unit->status, 'currency' => $unit->getAttribute('shelf_currency') ?: $unit->getAttribute('currency') ?: 'CZK',
                'purchase_price' => $unit->getRawOriginal('purchase_price') === null ? null : (float) $unit->getRawOriginal('purchase_price'),
                'sold_price' => $unit->getRawOriginal('sold_price') === null ? null : (float) $unit->getRawOriginal('sold_price'),
                'shelf_price' => $unit->getAttribute('shelf_price') === null ? null : (float) $unit->getAttribute('shelf_price'),
                'purchased_at' => $unit->getRawOriginal('purchased_at'), 'came_on' => $unit->getRawOriginal('came_on'),
                'sold_at' => $unit->getRawOriginal('sold_at'),
                'written_off_at' => $unit->getRawOriginal('written_off_at'),
            ]);
        // One set of books is one currency: the one most units are priced in.
        $currency = (string) ($rows->countBy('currency')->sortDesc()->keys()->first() ?? 'CZK');

        return [$rows->where('currency', $currency)->values(), $currency, $rows->where('currency', '!=', $currency)->count()];
    }
}
