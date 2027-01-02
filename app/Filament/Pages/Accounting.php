<?php

namespace App\Filament\Pages;

use App\Filament\Clusters\Stock;
use App\Filament\Resources\Purchases\PurchaseResource;
use App\Filament\Support\BooksPeriod;
use App\Filament\Widgets\Accounting\BooksChart;
use App\Filament\Widgets\Accounting\BooksStats;
use App\Filament\Widgets\Accounting\PaymentChart;
use App\Filament\Widgets\Accounting\RecentSales;
use App\Filament\Widgets\Accounting\SalesChart;
use App\Filament\Widgets\Accounting\TopProductsChart;
use App\Services\Catalog\YearThreshold;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Dashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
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

    protected static ?int $navigationSort = 5;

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

    /** The owner's own number for a year (decision of 2026-12-30); the chat sets the same one (`YearThreshold`). */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('yearThreshold')->label(__('Порог оборота'))->icon(Heroicon::OutlinedFlag)->color('gray')
                ->modalHeading(__('Порог оборота за календарный год'))
                ->modalDescription(__('Ваше число: «Учёт» покажет, сколько до него осталось, и отметит оборот, когда будет набрано девять десятых. Пустое поле — без порога.'))
                ->modalWidth(Width::Medium)
                ->modalSubmitActionLabel(__('Сохранить'))
                ->fillForm(fn (): array => ['threshold' => YearThreshold::value()])
                ->schema([
                    TextInput::make('threshold')->label(__('Сумма за год'))->suffix(PurchaseResource::mainCurrency())
                        ->numeric()->minValue(0.01)->maxValue(YearThreshold::MAX),
                ])
                ->action(function (array $data): void {
                    YearThreshold::save($data['threshold'] ?? null);
                    Notification::make()->success()->title(YearThreshold::value() === null ? __('Порог убран') : __('Порог сохранён'))->send();
                }),
        ];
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
