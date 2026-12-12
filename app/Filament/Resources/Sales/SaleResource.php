<?php

namespace App\Filament\Resources\Sales;

use App\Filament\Clusters\Stock;
use App\Filament\Resources\LocalizedResource as Resource;
use App\Filament\Resources\Purchases\PurchaseResource;
use App\Filament\Resources\Sales\Pages\ListSales;
use App\Filament\Resources\StockUnits\StockUnitResource;
use App\Filament\Schemas\SaleAction;
use App\Filament\Support\ProductFilter;
use App\Models\Sale;
use App\Models\StockUnit;
use App\Services\Catalog\Sales;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn as EntryColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as BaseBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Every deal of the shop (decision of 2026-12-06), newest first: what went, to whom, how it
 * was paid and what it earned. A sale is written by the sale form, and by itself when a unit
 * is sold any other way; here it is read, completed and, when it did not happen, cancelled.
 */
class SaleResource extends Resource
{
    protected static ?string $model = Sale::class;

    protected static ?string $navigationLabel = 'Продажи';

    protected static ?string $modelLabel = 'продажа';

    protected static ?string $pluralModelLabel = 'продажи';

    protected static ?string $cluster = Stock::class;

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'code';

    protected static ?int $globalSearchSort = 4;

    /** By its number, by the buyer and by the paper it was sold with. */
    public static function getGloballySearchableAttributes(): array
    {
        return ['code', 'buyer_name', 'buyer_contact', 'document'];
    }

    /** @return array<string, string> */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return array_filter([
            __('Дата') => $record->sold_at?->format('d.m.Y'),
            __('Покупатель') => $record->buyer_name,
            __('Что продано') => implode(', ', array_slice($record->contents(), 0, 2)),
        ], fn (?string $detail): bool => filled($detail));
    }

    public static function getGlobalSearchResultUrl(Model $record): ?string
    {
        return self::getUrl('index', ['search' => $record->code]);
    }

    /** A sale is written by the sale form, which is the page's own button. */
    public static function canCreate(): bool
    {
        return false;
    }

    /** The sale's card: who and how, and the two prices of each unit - bought for and sold for. Which units it has is changed where units are. */
    public static function form(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            ...SaleAction::details(),
            Repeater::make('units')->relationship()->label(__('Штуки и цены'))->columnSpanFull()
                ->table([
                    TableColumn::make(__('Номер'))->width('8rem'),
                    TableColumn::make(__('Товар')),
                    TableColumn::make(__('Цена закупки'))->width('9rem'),
                    TableColumn::make(__('Цена продажи'))->width('9rem'),
                ])->compact()
                ->schema([
                    TextInput::make('code')->label(__('Номер'))->disabled()->dehydrated(false),
                    TextInput::make('product_title')->label(__('Товар'))->disabled()->dehydrated(false),
                    // What an item was bought for is written here too (decision of 2026-12-12): the card is where a
                    // sale without a purchase price is noticed, and the profit is read from this pair of prices.
                    TextInput::make('purchase_price')->label(__('Цена закупки'))->extraInputAttributes(['aria-label' => __('Цена закупки')])
                        ->numeric()->minValue(0),
                    TextInput::make('sold_price')->label(__('Цена продажи'))->extraInputAttributes(['aria-label' => __('Цена продажи')])
                        ->numeric()->minValue(0)->required(),
                ])
                ->addable(false)->deletable(false)->reorderable(false)
                ->helperText(__('Вернуть одну штуку в наличие можно в «Единицах склада»; всю продажу — кнопкой «Отменить продажу».')),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            TextEntry::make('sold_at')->label(__('Дата продажи'))->dateTime('d.m.Y H:i'),
            TextEntry::make('payment_method')->label(__('Оплата'))->placeholder('—')
                ->formatStateUsing(fn (?string $state): ?string => SaleAction::payments()[$state] ?? $state),
            TextEntry::make('document')->label(__('Документ продажи'))->placeholder('—')->copyable(),
            TextEntry::make('buyer_name')->label(__('Покупатель'))->placeholder('—'),
            TextEntry::make('buyer_contact')->label(__('Контакт покупателя'))->placeholder('—')->copyable(),
            TextEntry::make('customer.name')->label(__('Клиент магазина'))->placeholder('—'),
            TextEntry::make('note')->label(__('Заметка'))->placeholder('—')->columnSpanFull(),
            RepeatableEntry::make('units')->label(__('Штуки и цены'))->columnSpanFull()
                ->table([
                    EntryColumn::make(__('Номер'))->width('7.5rem'),
                    EntryColumn::make(__('Товар')),
                    EntryColumn::make(__('Серийный номер')),
                    EntryColumn::make(__('Цена закупки')),
                    EntryColumn::make(__('Цена продажи')),
                ])
                ->schema([
                    TextEntry::make('code')->fontFamily(FontFamily::Mono)
                        ->url(fn (StockUnit $record): string => StockUnitResource::getUrl('index', ['tab' => 'all', 'search' => $record->code])),
                    TextEntry::make('product_title')->placeholder('—'),
                    TextEntry::make('serial_number')->placeholder('—'),
                    TextEntry::make('purchase_price')->numeric(decimalPlaces: 2)->placeholder('—'),
                    TextEntry::make('sold_price')->numeric(decimalPlaces: 2)->placeholder('—'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withMoney()->with('units'))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('sold_at')->orderByDesc('id'))
            ->columns([
                // When, and under it the sale's number. The search of this column also looks at what stands
                // under other columns: the number, the paper and the buyer's contact.
                TextColumn::make('sold_at')->label(__('Дата'))->dateTime('d.m.Y H:i')->sortable()
                    ->description(fn (Sale $record): ?string => $record->code)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(fn (Builder $any): Builder => $any
                        ->where('code', 'like', "%{$search}%")->orWhere('document', 'like', "%{$search}%")->orWhere('buyer_contact', 'like', "%{$search}%"))),
                // The widest column: names are long, and a deal is recognised by what went in it.
                TextColumn::make('contents')->label(__('Что продано'))->extraHeaderAttributes(['style' => 'min-width: 15rem'])
                    ->state(fn (Sale $record): array => array_map(fn (string $line): string => Str::limit($line, 64), $record->contents()))
                    ->listWithLineBreaks()->limitList(3)->expandableLimitedList()->wrap()
                    // Found by what went as well: the product's name, a unit's number or its serial number.
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('units', fn (Builder $unit): Builder => $unit
                        ->where(fn (Builder $any): Builder => $any->where('product_title', 'like', "%{$search}%")
                            ->orWhere('code', 'like', "%{$search}%")->orWhere('serial_number', 'like', "%{$search}%")))),
                // The money stands beside what was sold: it is what the page is opened for.
                TextColumn::make('total')->label(__('Сумма'))->numeric(decimalPlaces: 2)->alignEnd()->sortable()
                    // One sum is one currency: the one most units are priced in, as on the page of the books.
                    ->summarize(Sum::make('total')->label(fn (): string => __('На сумму').', '.PurchaseResource::mainCurrency())->numeric(decimalPlaces: 2)
                        ->query(fn (BaseBuilder $query): BaseBuilder => $query->where('currency', PurchaseResource::mainCurrency()))),
                TextColumn::make('profit')->label(__('Прибыль'))->numeric(decimalPlaces: 2)->alignEnd()->sortable()->placeholder('—')
                    ->color(fn (mixed $state): string => $state === null ? 'gray' : ((float) $state >= 0 ? 'success' : 'danger'))
                    ->summarize(Sum::make('profit')->label(__('Прибыль'))->numeric(decimalPlaces: 2)
                        ->query(fn (BaseBuilder $query): BaseBuilder => $query->where('currency', PurchaseResource::mainCurrency()))),
                TextColumn::make('buyer_name')->label(__('Покупатель'))->searchable()->placeholder('—')
                    ->description(fn (Sale $record): ?string => $record->buyer_contact),
                // How it was paid and by which paper, together: the paper is the number of that payment's receipt or invoice.
                TextColumn::make('payment_method')->label(__('Оплата'))->badge()->color('gray')->placeholder('—')
                    ->formatStateUsing(fn (?string $state): ?string => SaleAction::payments()[$state] ?? $state)
                    ->description(fn (Sale $record): ?string => $record->document),
                TextColumn::make('units_count')->label(__('Штук'))->alignEnd()->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('note')->label(__('Заметка'))->limit(40)->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Filter::make('period')->label(__('Период'))
                    ->schema([DatePicker::make('from')->label(__('С')), DatePicker::make('until')->label(__('По'))])->columns(2)
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when(filled($data['from'] ?? null), fn (Builder $query): Builder => $query
                            ->where('sold_at', '>=', Carbon::parse($data['from'])->startOfDay()))
                        ->when(filled($data['until'] ?? null), fn (Builder $query): Builder => $query
                            ->where('sold_at', '<', Carbon::parse($data['until'])->addDay()->startOfDay())))
                    ->indicateUsing(fn (array $data): array => array_filter([
                        filled($data['from'] ?? null) ? __('С').' '.Carbon::parse($data['from'])->format('d.m.Y') : null,
                        filled($data['until'] ?? null) ? __('По').' '.Carbon::parse($data['until'])->format('d.m.Y') : null,
                    ])),
                SelectFilter::make('payment_method')->label(__('Оплата'))->options(SaleAction::payments()),
                // The deals an item of the product went in.
                ProductFilter::make(fn (Builder $query, Builder $variants): Builder => $query
                    ->whereHas('units', fn (Builder $unit): Builder => $unit->whereIn('product_variant_id', $variants))),
            ])
            ->recordActions([
                // The row is wide with what was sold, so its buttons are pictures with a hint; a press on the row opens the card.
                ViewAction::make()->iconButton()->modalHeading(fn (Sale $record): string => __('Продажа :code', ['code' => $record->code])),
                EditAction::make()->iconButton()->modalHeading(fn (Sale $record): string => __('Продажа :code', ['code' => $record->code])),
                ActionGroup::make([self::completePurchaseAction(), self::cancelAction()]),
            ])
            ->recordAction('view')
            ->searchPlaceholder(__('Номер, товар, покупатель, документ'));
    }

    /**
     * A sale written without a purchase price is completed from its own row (decision of 2026-12-12): one price for
     * its items that have none, and the sale says what it earned. Shown only on a sale that waits for it.
     */
    public static function completePurchaseAction(): Action
    {
        $unpriced = fn (Sale $record): int => $record->units()->whereNull('purchase_price')->count();

        return Action::make('completePurchase')->label(__('Указать закупку'))->icon(Heroicon::OutlinedPencilSquare)
            ->visible(fn (Sale $record): bool => $unpriced($record) > 0)
            ->modalHeading(fn (Sale $record): string => __('Закупка продажи :code', ['code' => $record->code]))
            ->modalDescription(fn (Sale $record): string => __('Запишется штукам этой продажи, у которых цены закупки нет: :count шт. Разные цены закупки вписываются по штукам в карточке продажи.', ['count' => $unpriced($record)]))
            ->modalSubmitActionLabel(__('Записать закупку'))
            ->schema([TextInput::make('purchase_price')->label(__('Цена закупки за штуку'))->numeric()->minValue(0)->maxValue(9999999999.99)->required()])
            ->action(function (Sale $record, array $data): void {
                $written = app(Sales::class)->completePurchase($record, $data['purchase_price']);
                Notification::make()->success()->title(__('Закупка записана у :count шт.', ['count' => $written]))->send();
            });
    }

    /** A sale that did not happen. It says what comes back and what cannot before it runs. */
    public static function cancelAction(): Action
    {
        return Action::make('cancelSale')->label(__('Отменить продажу'))->icon(Heroicon::OutlinedArrowUturnLeft)->color('danger')
            ->requiresConfirmation()
            ->modalHeading(fn (Sale $record): string => __('Отменить продажу :code?', ['code' => $record->code]))
            ->modalDescription(function (Sale $record): string {
                $returning = $record->units()->whereNotNull('product_variant_id')->count();
                $staying = $record->units()->whereNull('product_variant_id')->count();

                return __('Штук вернётся в наличие: :count, количество на сайте вырастет. Запись о продаже исчезнет.', ['count' => $returning])
                    .($staying > 0 ? ' '.__('Штук, чей товар удалён из каталога: :count — им некуда вернуться, они останутся проданными в этой продаже.', ['count' => $staying]) : '');
            })
            ->modalSubmitActionLabel(__('Отменить продажу'))
            ->action(function (Sale $record): void {
                $code = $record->code;
                $result = app(Sales::class)->cancel($record);
                Notification::make()->success()
                    ->title($result['kept'] > 0 ? __('Продажа :code: штуки возвращены, кроме тех, чей товар удалён', ['code' => $code])
                        : __('Продажа :code отменена', ['code' => $code]))
                    ->body(__('Вернулось в наличие: :count', ['count' => $result['returned']]))->send();
            });
    }

    /** Every unit sold, with its sale beside it, for a spreadsheet: semicolons and a byte order mark, as Excel opens it. */
    public static function downloadAction(): Action
    {
        return Action::make('download')->label(__('Скачать CSV'))->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
            ->action(fn (): StreamedResponse => response()->streamDownload(function (): void {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, ['sale', 'sold_at', 'buyer', 'buyer_contact', 'payment', 'document', 'unit', 'product', 'serial_number',
                    'purchase_price', 'sold_price', 'profit', 'currency', 'note'], ';');
                Sale::query()->with('units')->orderBy('id')->chunk(200, function ($sales) use ($out): void {
                    foreach ($sales as $sale) {
                        foreach ($sale->units as $unit) {
                            fputcsv($out, [$sale->code, $sale->sold_at?->format('Y-m-d H:i'), $sale->buyer_name, $sale->buyer_contact,
                                $sale->payment_method, $sale->document, $unit->code, $unit->product_title, $unit->serial_number,
                                $unit->purchase_price, $unit->sold_price,
                                $unit->purchase_price === null || $unit->sold_price === null ? null
                                    : number_format((float) $unit->sold_price - (float) $unit->purchase_price, 2, '.', ''),
                                $sale->currency ?? $unit->currency, $sale->note], ';');
                        }
                    }
                });
                fclose($out);
            }, 'sales-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']));
    }

    public static function getPages(): array
    {
        return ['index' => ListSales::route('/')];
    }
}
