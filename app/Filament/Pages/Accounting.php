<?php

namespace App\Filament\Pages;

use App\Filament\Clusters\Stock;
use App\Filament\Widgets\Accounting\BooksChart;
use App\Filament\Widgets\Accounting\BooksStats;
use App\Filament\Widgets\Accounting\RecentSales;
use BackedEnum;
use Filament\Pages\Dashboard;
use Illuminate\Contracts\Support\Htmlable;

/**
 * The accountant's page (operator, 2026-11-11): the shop's own books at a glance. A second
 * dashboard of Filament's own kind, so it is built from native widgets only.
 */
class Accounting extends Dashboard
{
    protected static string $routePath = '/accounting';

    protected static ?string $cluster = Stock::class;

    protected static ?int $navigationSort = 3;

    public static function getNavigationLabel(): string
    {
        return __('Учёт');
    }

    /** A tab of the stock section is a name, as its neighbours are; a dashboard would bring its house along. */
    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return null;
    }

    public function getTitle(): string
    {
        return __('Учёт');
    }

    public function getWidgets(): array
    {
        return [BooksStats::class, BooksChart::class, RecentSales::class];
    }
}
