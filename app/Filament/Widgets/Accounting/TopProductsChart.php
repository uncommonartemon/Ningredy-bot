<?php

namespace App\Filament\Widgets\Accounting;

use App\Filament\Support\BooksPeriod;
use App\Services\Catalog\StockBooks;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Illuminate\Support\Str;

/** The products that brought the most money in the period. */
class TopProductsChart extends ChartWidget
{
    use InteractsWithPageFilters;

    // Shown on the «Учёт» page only, not on the main dashboard.
    protected static bool $isDiscovered = false;

    protected ?string $maxHeight = '260px';

    public function getHeading(): ?string
    {
        return __('Что принесло больше всего');
    }

    public function getDescription(): ?string
    {
        return BooksPeriod::label($this->pageFilters);
    }

    protected function getData(): array
    {
        $books = app(StockBooks::class)->topProducts(...BooksPeriod::of($this->pageFilters));

        return [
            // The count stands in the name: a bar says the money, and how many items made it is read beside it.
            'labels' => array_map(fn (array $row): string => Str::limit($row['title'], 26).' ×'.$row['count'], $books['rows']),
            'datasets' => [Palette::series(__('Продано').', '.$books['currency'], array_column($books['rows'], 'sold'), Palette::SOLD)],
        ];
    }

    protected function getOptions(): array
    {
        return PaymentChart::bars();
    }

    protected function getType(): string
    {
        return 'bar';
    }
}
