<?php

namespace App\Filament\Widgets\Accounting;

use App\Filament\Support\BooksPeriod;
use App\Services\Catalog\StockBooks;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

/** What was sold and earned through the page's period: by day, and by month when the period is long. */
class SalesChart extends ChartWidget
{
    use InteractsWithPageFilters;

    // Shown on the «Учёт» page only, not on the main dashboard.
    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $maxHeight = '320px';

    public function getHeading(): ?string
    {
        return __('Продажи и прибыль за период');
    }

    public function getDescription(): ?string
    {
        return BooksPeriod::label($this->pageFilters);
    }

    protected function getData(): array
    {
        $books = app(StockBooks::class)->series(...BooksPeriod::of($this->pageFilters));

        return [
            'labels' => $books['labels'],
            'datasets' => [
                Palette::series(__('Продано').', '.$books['currency'], $books['sold'], Palette::SOLD),
                Palette::series(__('Прибыль').', '.$books['currency'], $books['profit'], Palette::PROFIT),
            ],
        ];
    }

    /** Both lines are money in one currency, so they share one axis; the pointer reads both at a day. */
    protected function getOptions(): array
    {
        return [
            'interaction' => ['mode' => 'index', 'intersect' => false],
            'scales' => ['y' => ['beginAtZero' => true], 'x' => ['grid' => ['display' => false]]],
        ];
    }

    protected function getType(): string
    {
        return 'line';
    }
}
