<?php

namespace App\Filament\Pages;

use App\Filament\Clusters\Stock;
use App\Filament\Support\BooksPeriod;
use App\Filament\Widgets\Accounting\BooksChart;
use App\Filament\Widgets\Accounting\BooksStats;
use App\Filament\Widgets\Accounting\PaymentChart;
use App\Filament\Widgets\Accounting\RecentSales;
use App\Filament\Widgets\Accounting\SalesChart;
use App\Filament\Widgets\Accounting\TopProductsChart;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Dashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;

/**
 * The accountant's page (operator, 2026-11-11): the shop's own books at a glance. A second
 * dashboard of Filament's own kind, so it is built from native widgets only. It is read for a
 * period chosen above it (decision of 2026-12-06): what was bought, sold and earned then.
 */
class Accounting extends Dashboard
{
    use HasFiltersForm;

    protected static string $routePath = '/accounting';

    protected static ?string $cluster = Stock::class;

    protected static ?int $navigationSort = 4;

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
        return [BooksStats::class, SalesChart::class, PaymentChart::class, TopProductsChart::class, BooksChart::class, RecentSales::class];
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(3)->columnSpanFull()->schema([
                Select::make('period')->label(__('Период'))->options(BooksPeriod::options())
                    ->default(BooksPeriod::DEFAULT)->selectablePlaceholder(false),
                DatePicker::make('from')->label(__('С'))->maxDate(now())
                    ->visible(fn (Get $get): bool => $get('period') === 'custom'),
                DatePicker::make('until')->label(__('По'))->maxDate(now())
                    ->visible(fn (Get $get): bool => $get('period') === 'custom'),
            ]),
        ]);
    }
}
