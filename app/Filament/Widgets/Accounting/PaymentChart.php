<?php

namespace App\Filament\Widgets\Accounting;

use App\Filament\Schemas\SaleAction;
use App\Filament\Support\BooksPeriod;
use App\Services\Catalog\StockBooks;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

/** The period's sales by how they were paid: bars to compare, the largest on top. */
class PaymentChart extends ChartWidget
{
    use InteractsWithPageFilters;

    // Shown on the «Учёт» page only, not on the main dashboard.
    protected static bool $isDiscovered = false;

    protected ?string $maxHeight = '260px';

    public function getHeading(): ?string
    {
        return __('Продажи по способу оплаты');
    }

    public function getDescription(): ?string
    {
        return BooksPeriod::label($this->pageFilters);
    }

    protected function getData(): array
    {
        $books = app(StockBooks::class)->byPayment(...BooksPeriod::of($this->pageFilters));
        $names = SaleAction::payments();

        return [
            'labels' => array_map(fn (array $row): string => $names[$row['payment']] ?? __('Не указана'), $books['rows']),
            'datasets' => [Palette::series(__('Продано').', '.$books['currency'], array_column($books['rows'], 'sold'), Palette::SOLD)],
        ];
    }

    protected function getOptions(): array
    {
        return self::bars();
    }

    /**
     * Bars lying on their side, one series: the heading names it, so there is no legend.
     *
     * @return array<string, mixed>
     */
    public static function bars(): array
    {
        return [
            'indexAxis' => 'y',
            'plugins' => ['legend' => ['display' => false]],
            'scales' => ['x' => ['beginAtZero' => true, 'ticks' => ['maxTicksLimit' => 6]], 'y' => ['grid' => ['display' => false]]],
            'maxBarThickness' => 28,
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }
}
