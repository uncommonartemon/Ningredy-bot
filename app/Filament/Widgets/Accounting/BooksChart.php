<?php

namespace App\Filament\Widgets\Accounting;

use App\Services\Catalog\StockBooks;
use Filament\Widgets\ChartWidget;

/** Bought, sold and earned by month over the last year, whatever period the page is read for. */
class BooksChart extends ChartWidget
{
    // Shown on the «Учёт» page only, not on the main dashboard.
    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $maxHeight = '320px';

    public function getHeading(): ?string
    {
        return __('Закупки, продажи и прибыль по месяцам');
    }

    protected function getData(): array
    {
        $books = app(StockBooks::class)->monthly();

        return [
            'labels' => $books['labels'],
            'datasets' => [
                Palette::series(__('Куплено').', '.$books['currency'], $books['bought'], Palette::BOUGHT),
                Palette::series(__('Продано').', '.$books['currency'], $books['sold'], Palette::SOLD),
                Palette::series(__('Прибыль').', '.$books['currency'], $books['profit'], Palette::PROFIT),
            ],
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }
}
