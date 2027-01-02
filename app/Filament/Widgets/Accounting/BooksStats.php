<?php

namespace App\Filament\Widgets\Accounting;

use App\Filament\Resources\Purchases\PurchaseResource;
use App\Filament\Resources\Sales\SaleResource;
use App\Filament\Resources\StockUnits\StockUnitResource;
use App\Filament\Support\BooksPeriod;
use App\Models\StockUnit;
use App\Services\Catalog\StockBooks;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** The books at a glance: what is on the shelf and what it cost now, and what the page's period brought. */
class BooksStats extends StatsOverviewWidget
{
    use InteractsWithPageFilters;

    // Shown on the «Учёт» page only, not on the main dashboard.
    protected static bool $isDiscovered = false;

    protected function getColumns(): int
    {
        return 4;
    }

    protected function getStats(): array
    {
        $books = app(StockBooks::class)->summary(...BooksPeriod::of($this->pageFilters));
        $money = fn (float $amount): string => number_format($amount, 0, ',', ' ').' '.$books['currency'];
        $units = StockUnitResource::getUrl();

        return [
            Stat::make(__('В наличии, шт.'), (string) $books['in_stock'])
                ->description($books['unpriced'] > 0
                    ? __('Без цены закупки: :count', ['count' => $books['unpriced']]) : __('У всех указана цена закупки'))
                ->color($books['unpriced'] > 0 ? 'warning' : 'success')->url($units),
            Stat::make(__('Вложено в товар'), $money($books['invested']))
                ->description(__('Сумма закупки того, что в наличии'))->color('gray')->url($units),
            Stat::make(__('Продажная стоимость остатка'), $money($books['shelf_value']))
                ->description(__('По текущим ценам сайта'))->color('gray'),
            Stat::make(__('Ожидаемая прибыль'), $money($books['expected_profit']))
                ->description(__('Цена сайта минус закупка, по единицам с ценой закупки'))
                ->color($books['expected_profit'] >= 0 ? 'success' : 'danger'),
            Stat::make(__('Куплено за период'), $money($books['bought']))
                // What the figure stands on: a unit nobody wrote a purchase date for is counted on the day it was entered.
                ->description(__('Единиц: :count', ['count' => $books['bought_count']])
                    .($books['bought_by_entry'] > 0 ? ' · '.__('по дню записи, без даты закупки: :count', ['count' => $books['bought_by_entry']]) : ''))
                ->color('info')->url(PurchaseResource::getUrl()),
            Stat::make(__('Продано за период'), $money($books['sold']))
                ->description(__('Продаж: :sales · единиц: :count · средний чек :average',
                    ['sales' => $books['sales_count'], 'count' => $books['sold_count'], 'average' => $money($books['average_sale'])]))
                ->color('info')->url(SaleResource::getUrl()),
            Stat::make(__('Прибыль за период'), $money($books['profit']))
                ->description($books['sold_unpriced'] > 0
                    ? __('Без цены закупки продано: :count, в прибыль не вошли', ['count' => $books['sold_unpriced']])
                    : __('Продажа минус закупка'))
                ->color($books['profit'] >= 0 ? 'success' : 'danger'),
            Stat::make(__('Наценка за период'),
                $books['sold_cost'] > 0 ? sprintf('%+d %%', (int) round(100 * $books['profit'] / $books['sold_cost'])) : '—')
                ->description(__('Прибыль к закупке проданного'))
                ->color($books['sold_cost'] > 0 && $books['profit'] < 0 ? 'danger' : 'gray'),
            self::year($books['year'], $money),
            // Shown only when something was written off in the period (decision of 2026-12-12): the money paid for
            // items that left without a sale. It stands apart from the profit, which counts sales alone.
            ...($books['written_off_count'] === 0 ? [] : [
                Stat::make(__('Списано за период'), $money($books['written_off']))
                    ->description(__('Единиц: :count · закупка списанного, в прибыль не входит', ['count' => $books['written_off_count']])
                        .($books['written_off_unpriced'] > 0 ? ' · '.__('без цены закупки: :count', ['count' => $books['written_off_unpriced']]) : ''))
                    ->color('danger')->url(StockUnitResource::getUrl('index', ['tab' => StockUnit::WRITTEN_OFF])),
            ]),
        ];
    }

    /**
     * The turnover of the calendar year, whatever period the page is read for (decision of 2026-12-30), and how much is
     * left to the owner's threshold when one is set.
     *
     * @param  array{year: int, turnover: float, threshold: ?float, left: ?float, state: ?string}  $year
     * @param  callable(float): string  $money
     */
    private static function year(array $year, callable $money): Stat
    {
        // A sum in a sentence is not broken between its thousands.
        $whole = fn (float $sum): string => str_replace(' ', "\u{A0}", $money($sum));
        $marked = in_array($year['state'], ['near', 'passed'], true);

        return Stat::make(__('Оборот за :year год', ['year' => $year['year']]), $money($year['turnover']))
            ->description(match ($year['state']) {
                null => __('Все продажи с 1 января'),
                'passed' => __('Порог :threshold пройден, сверх него :over', ['threshold' => $whole($year['threshold']), 'over' => $whole(-$year['left'])]),
                default => __('До порога :threshold осталось :left', ['threshold' => $whole($year['threshold']), 'left' => $whole($year['left'])]),
            })
            ->descriptionIcon($marked ? Heroicon::OutlinedExclamationTriangle : null, IconPosition::Before)
            ->color(match ($year['state']) {
                'passed' => 'danger', 'near' => 'warning', default => 'gray',
            });
    }
}
