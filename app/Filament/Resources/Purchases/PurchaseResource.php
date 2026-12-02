<?php

namespace App\Filament\Resources\Purchases;

use App\Filament\Resources\LocalizedResource as Resource;
use App\Filament\Resources\Purchases\Pages\ListPurchases;
use App\Filament\Resources\StockUnits\StockUnitResource;
use App\Filament\Resources\Suppliers\SupplierResource;
use App\Models\StockUnit;
use App\Models\Supplier;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as BaseBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Number;

/**
 * The history of purchases (decision of 2026-11-30): every item the shop ever had, newest first -
 * what it is, when, from whom, by which paper and for how much it came, and whether it is still
 * in stock. It reads the units themselves: a unit is a purchase, so there is no second table to
 * keep in step with the first. Nothing leaves this list by itself; a row that was a slip of the
 * hand is deleted here by hand.
 */
class PurchaseResource extends Resource
{
    /** The day a unit came in: the day of its purchase, or, when nobody wrote one, the day it was entered. */
    public const string CAME_ON = 'COALESCE(purchased_at, created_at)';

    protected static ?string $model = StockUnit::class;

    protected static ?string $slug = 'purchases';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?string $navigationLabel = 'Закупки';

    protected static ?string $modelLabel = 'закупка';

    protected static ?string $pluralModelLabel = 'закупки';

    protected static ?int $navigationSort = 4;

    /** Opened from this list by a button, not from the menu. */
    protected static array $holds = [SupplierResource::class];

    public static function canCreate(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return StockUnitResource::form($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('variant.product'))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByRaw(self::CAME_ON.' desc')->orderByDesc('id'))
            ->columns([
                TextColumn::make('came_on')->label(__('Дата'))
                    ->state(fn (StockUnit $record): mixed => $record->purchased_at ?? $record->created_at)->date('d.m.Y')
                    // Said plainly when the date is the day of entering, not of buying.
                    ->description(fn (StockUnit $record): ?string => $record->purchased_at === null ? __('день записи') : null)
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query
                        ->orderByRaw(self::CAME_ON.($direction === 'desc' ? ' desc' : ' asc'))),
                StockUnitResource::productColumn(),
                // Where the item is now stands beside what it is; a sale shows its day and price under the badge,
                // so the first screen answers the page's question without a scroll to the side.
                StockUnitResource::statusColumn()->description(fn (StockUnit $record): ?string => $record->status !== StockUnit::SOLD ? null
                    : trim(($record->sold_at?->format('d.m.Y') ?? '').' · '.($record->sold_price === null ? '' : Number::format((float) $record->sold_price, 2, locale: app()->getLocale())), ' ·')),
                TextColumn::make('supplier')->label(__('Поставщик'))->searchable()->placeholder('—'),
                TextColumn::make('serial_number')->label(__('Серийный номер'))->searchable()->copyable()->placeholder('—'),
                TextColumn::make('purchase_price')->label(__('Цена закупки'))->numeric(decimalPlaces: 2)->placeholder('—')->alignEnd()->sortable()
                    // One sum is one currency: the one most units are priced in, as on the page of the books.
                    ->summarize(Sum::make('total')->label(fn (): string => __('На сумму закупки').', '.self::mainCurrency())->numeric(decimalPlaces: 2)
                        ->query(fn (BaseBuilder $query): BaseBuilder => $query->where('currency', self::mainCurrency()))),
                TextColumn::make('code')->label(__('Номер'))->searchable()->sortable()->copyable()->fontFamily(FontFamily::Mono),
                TextColumn::make('purchase_document')->label(__('Документ закупки'))->searchable()->placeholder('—')->toggleable(),
                TextColumn::make('sold_at')->label(__('Дата продажи'))->date('d.m.Y')->placeholder('—')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('sold_price')->label(__('Цена продажи'))->numeric(decimalPlaces: 2)->placeholder('—')->alignEnd()->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('note')->label(__('Заметка'))->limit(40)->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->groups([
                Group::make('purchased_at')->label(__('Дата закупки'))->date()->collapsible(),
                Group::make('supplier')->label(__('Поставщик'))->collapsible(),
                Group::make('product_title')->label(__('Товар'))->collapsible(),
            ])
            ->filters([
                Filter::make('period')->label(__('Период'))
                    ->schema([DatePicker::make('from')->label(__('С')), DatePicker::make('until')->label(__('По'))])->columns(2)
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when(filled($data['from'] ?? null), fn (Builder $query): Builder => $query
                            ->whereRaw(self::CAME_ON.' >= ?', [Carbon::parse($data['from'])->startOfDay()->toDateTimeString()]))
                        ->when(filled($data['until'] ?? null), fn (Builder $query): Builder => $query
                            ->whereRaw(self::CAME_ON.' < ?', [Carbon::parse($data['until'])->addDay()->startOfDay()->toDateTimeString()])))
                    ->indicateUsing(fn (array $data): array => array_filter([
                        filled($data['from'] ?? null) ? __('С').' '.Carbon::parse($data['from'])->format('d.m.Y') : null,
                        filled($data['until'] ?? null) ? __('По').' '.Carbon::parse($data['until'])->format('d.m.Y') : null,
                    ])),
                SelectFilter::make('supplier')->label(__('Поставщик'))->options(fn (): array => Supplier::options()),
                Filter::make('unpriced')->label(__('Без цены закупки'))->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereNull('purchase_price')),
            ])
            ->recordActions(StockUnitResource::unitActions());
    }

    /** The currency most units are priced in; the shop's own when there are no units yet. */
    public static function mainCurrency(): string
    {
        return (string) (StockUnit::query()->toBase()->selectRaw('currency, count(*) as units')
            ->whereNotNull('currency')->groupBy('currency')->orderByDesc('units')->value('currency') ?? 'CZK');
    }

    public static function getPages(): array
    {
        return ['index' => ListPurchases::route('/')];
    }
}
