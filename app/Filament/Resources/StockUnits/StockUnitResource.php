<?php

namespace App\Filament\Resources\StockUnits;

use App\Filament\Clusters\Stock;
use App\Filament\Resources\LocalizedResource as Resource;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Sales\SaleResource;
use App\Filament\Resources\StockUnits\Pages\ListStockUnits;
use App\Filament\Schemas\OfferAction;
use App\Filament\Schemas\PurchaseAction;
use App\Filament\Schemas\SaleAction;
use App\Filament\Schemas\WriteOffAction;
use App\Filament\Support\ProductFilter;
use App\Filament\Support\SearchHint;
use App\Filament\Support\SiteNotice;
use App\Filament\Support\SupplierSelect;
use App\Models\StockUnit;
use App\Models\Supplier;
use App\Services\Catalog\BooksFile;
use App\Services\Catalog\SiteChange;
use App\Services\Catalog\StockUnits;
use App\Services\Catalog\UnitNumber;
use App\Services\Products\ProductCondition;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Every physical item the shop has or had (operator, 2026-11-11). Units appear and leave with
 * a product's quantity, so there is nothing to create here: this is where the books are
 * filled in and corrected. A unit sold or written off stays here after its product is deleted.
 */
class StockUnitResource extends Resource
{
    protected static ?string $model = StockUnit::class;

    protected static ?string $navigationLabel = 'Единицы склада';

    protected static ?string $modelLabel = 'единица склада';

    protected static ?string $pluralModelLabel = 'единицы склада';

    protected static ?string $cluster = Stock::class;

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'code';

    protected static ?int $globalSearchSort = 3;

    /** By its number, by the serial number on the item, by its product and by who it was bought from. */
    public static function getGloballySearchableAttributes(): array
    {
        return ['code', 'serial_number', 'product_title', 'supplier'];
    }

    /** The letter of a unit names that unit alone (decision of 2026-12-23); its number without the letter is read as every row's is. */
    protected static function applyGlobalSearchWords(Builder $query, string $search): void
    {
        $unit = UnitNumber::marked($search)?->unit();
        $unit === null ? parent::applyGlobalSearchWords($query, $search) : $query->whereKey($unit->id);
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return parent::getGlobalSearchEloquentQuery()->with(['variant', 'sale']);
    }

    /**
     * What a person holding the item wants to know: what it is, what it is sold as, and where it went.
     *
     * @return array<string, string>
     */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return array_filter([
            __('Товар') => $record->product_title,
            __('Продаётся как') => self::soldAs($record),
            __('Серийный номер') => $record->serial_number,
            __('Состояние') => self::statuses()[$record->status] ?? null,
            __('Продажа') => self::saleOf($record),
            __('Списание') => self::writeOffOf($record),
        ], fn (?string $detail): bool => filled($detail));
    }

    /** The list opens on «В наличии»; a unit sold or written off is not there, so the link names the tab of all. */
    public static function getGlobalSearchResultUrl(Model $record): ?string
    {
        return self::getUrl('index', ['tab' => 'all', 'search' => $record->code]);
    }

    /** @return list<Action> */
    public static function getGlobalSearchResultActions(Model $record): array
    {
        $product = $record->variant?->product_id;

        return $product === null ? [] : [
            Action::make('openProduct')->label(__('Открыть товар'))->icon(Heroicon::OutlinedCube)->link()
                ->url(ProductResource::getUrl('edit', ['record' => $product])),
        ];
    }

    /** How many units in stock still lack a purchase price: what the books wait for. */
    public static function getNavigationBadge(): ?string
    {
        $unpriced = StockUnit::query()->inStock()->whereNull('purchase_price')->count();

        return $unpriced > 0 ? (string) $unpriced : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return __('Без цены закупки');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /** @return array<string, string> */
    public static function statuses(): array
    {
        return [StockUnit::IN_STOCK => __('В наличии'), StockUnit::SOLD => __('Продана'), StockUnit::WRITTEN_OFF => __('Списана')];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('serial_number')->label(__('Серийный номер'))->maxLength(255),
            SupplierSelect::make(),
            TextInput::make('purchase_price')->label(__('Цена закупки'))->numeric()->minValue(0),
            DatePicker::make('purchased_at')->label(__('Дата закупки'))->maxDate(now()),
            TextInput::make('purchase_document')->label(__('Документ закупки'))->maxLength(120)
                ->placeholder(__('номер счёта, чека или договора выкупа'))->columnSpanFull(),
            TextInput::make('sold_price')->label(__('Цена продажи'))->numeric()->minValue(0)
                ->visible(fn (?StockUnit $record): bool => $record?->status === StockUnit::SOLD),
            DateTimePicker::make('sold_at')->label(__('Дата продажи'))->seconds(false)->maxDate(now())
                ->visible(fn (?StockUnit $record): bool => $record?->status === StockUnit::SOLD),
            // A write-off is corrected where it is read: the day and the reason of an item that left without a sale.
            TextInput::make('write_off_reason')->label(__('Причина списания'))->maxLength(255)->datalist(WriteOffAction::reasons())
                // A reason once given is not taken away; a write-off older than the rule may stay without one.
                ->required(fn (?StockUnit $record): bool => filled($record?->write_off_reason))
                ->visible(fn (?StockUnit $record): bool => $record?->status === StockUnit::WRITTEN_OFF),
            DateTimePicker::make('written_off_at')->label(__('Дата списания'))->seconds(false)->maxDate(now())
                ->visible(fn (?StockUnit $record): bool => $record?->status === StockUnit::WRITTEN_OFF),
            Textarea::make('note')->label(__('Заметка'))->rows(3)->maxLength(2000)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['variant.product', 'sale']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('code')->label(__('Номер'))->searchable()->sortable()->copyable()->fontFamily(FontFamily::Mono),
                self::productColumn(),
                // What an item in stock is sold as: the offer of its configuration (decision of 2026-12-13). An item that
                // left is sold as nothing; what it went for is its own price of sale. A price of zero is none (decision of
                // 2026-12-19). The table runs wider than a screen of 1440 pixels already, so the price waits behind the
                // columns' button.
                TextColumn::make('offer_condition')->label(__('Продаётся как'))->placeholder('—')
                    ->state(self::soldAs(...)),
                TextColumn::make('offer_price')->label(__('Цена'))->numeric(decimalPlaces: 2)->placeholder('—')->alignEnd()
                    ->state(fn (StockUnit $record): ?float => $record->status === StockUnit::IN_STOCK && $record->variant?->isPriced()
                        ? (float) $record->variant->price : null)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('serial_number')->label(__('Серийный номер'))->searchable()->placeholder('—')->toggleable(),
                self::statusColumn(),
                TextColumn::make('purchase_price')->label(__('Цена закупки'))->numeric(decimalPlaces: 2)->placeholder('—')->alignEnd()->sortable(),
                TextColumn::make('purchased_at')->label(__('Дата закупки'))->date('d.m.Y')->placeholder('—')->sortable(),
                TextColumn::make('supplier')->label(__('Поставщик'))->searchable()->placeholder('—')->toggleable(),
                TextColumn::make('purchase_document')->label(__('Документ закупки'))->searchable()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('sold_price')->label(__('Цена продажи'))->numeric(decimalPlaces: 2)->placeholder('—')->alignEnd()->sortable(),
                TextColumn::make('sold_at')->label(__('Дата продажи'))->date('d.m.Y')->placeholder('—')->sortable(),
                // The deal the unit went in: who bought it is read there.
                TextColumn::make('sale.code')->label(__('Продажа'))->placeholder('—')->fontFamily(FontFamily::Mono)->toggleable()
                    ->description(fn (StockUnit $record): ?string => $record->sale?->buyer_name)
                    ->url(fn (StockUnit $record): ?string => $record->sale === null ? null
                        : SaleResource::getUrl('index', ['search' => $record->sale->code])),
                TextColumn::make('profit')->label(__('Прибыль'))->alignEnd()->placeholder('—')
                    ->state(fn (StockUnit $record): ?float => $record->sold_price === null || $record->purchase_price === null ? null
                        : (float) $record->sold_price - (float) $record->purchase_price)
                    ->numeric(decimalPlaces: 2)
                    ->color(fn (?float $state): string => $state === null ? 'gray' : ($state >= 0 ? 'success' : 'danger')),
                TextColumn::make('note')->label(__('Заметка'))->limit(40)->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->groups([
                Group::make('product_title')->label(__('Товар'))->collapsible(),
                Group::make('supplier')->label(__('Поставщик'))->collapsible(),
            ])
            ->searchPlaceholder(SearchHint::typed(StockUnit::class))
            ->filters([
                ProductFilter::make(),
                Filter::make('unpriced')->label(__('Без цены закупки'))->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereNull('purchase_price')),
                SelectFilter::make('supplier')->label(__('Поставщик'))
                    ->options(fn (): array => Supplier::options()),
            ])
            ->recordActions(self::unitActions())
            // Ticked by a number or a supplier, items are offered otherwise here too, not only on their product's page.
            ->toolbarActions([...self::unitsActions(), OfferAction::bulk()]);
    }

    /** The unit's own copy of its product's name: it is still there when the product is deleted. */
    public static function productColumn(): TextColumn
    {
        return TextColumn::make('product_title')->label(__('Товар'))->searchable()->limit(46)->placeholder('—')
            ->tooltip(fn (StockUnit $record): ?string => $record->product_title)
            ->description(fn (StockUnit $record): ?string => match (true) {
                $record->product_variant_id === null => __('Товар удалён из каталога'),
                // A card that sleeps is still the unit's card: the same product comes in again.
                $record->variant?->product?->isOnSale() === false => trim(__('Снят с продажи').' · '.$record->variant->sku, ' ·'),
                default => $record->variant?->sku,
            })
            ->url(fn (StockUnit $record): ?string => $record->variant?->product_id === null ? null
                : ProductResource::getUrl('edit', ['record' => $record->variant->product_id]));
    }

    public static function statusColumn(): TextColumn
    {
        return TextColumn::make('status')->label(__('Состояние'))->badge()
            ->formatStateUsing(fn (string $state): string => self::statuses()[$state] ?? $state)
            ->color(fn (string $state): string => match ($state) {
                StockUnit::IN_STOCK => 'success', StockUnit::SOLD => 'info', default => 'gray',
            })
            // An item written off says when and why under its badge (decision of 2026-12-12).
            ->description(fn (StockUnit $record): ?string => self::writeOffOf($record))->sortable();
    }

    /** The condition an item in stock is offered in; one that left is offered as nothing. */
    public static function soldAs(StockUnit $record): ?string
    {
        return $record->status === StockUnit::IN_STOCK ? (ProductCondition::options()[(string) $record->variant?->condition] ?? null) : null;
    }

    /** «S-000012 · 12.12.2026»: the sale a unit went in and its day. */
    public static function saleOf(StockUnit $unit): ?string
    {
        return $unit->status !== StockUnit::SOLD ? null
            : (implode(' · ', array_filter([$unit->sale?->code, $unit->sold_at?->format('d.m.Y')])) ?: null);
    }

    /** Where a unit is, in one line: «Продана · S-000012 · 12.12.2026». */
    public static function standingOf(StockUnit $unit): string
    {
        return implode(' · ', array_filter([self::statuses()[$unit->status] ?? $unit->status, self::soldAs($unit), self::saleOf($unit), self::writeOffOf($unit)]));
    }

    /** «12.12.2026 · не найдена при пересчёте»: the day and the reason of a write-off, as much as is known. */
    public static function writeOffOf(StockUnit $unit): ?string
    {
        return $unit->status !== StockUnit::WRITTEN_OFF ? null
            : (implode(' · ', array_filter([$unit->written_off_at?->format('d.m.Y'), $unit->write_off_reason])) ?: null);
    }

    /**
     * What is done with one unit, the same in the stock and in the history of purchases.
     *
     * @return list<Action|ActionGroup>
     */
    public static function unitActions(): array
    {
        return [
            EditAction::make()->modalHeading(fn (StockUnit $record): string => __('Единица :code', ['code' => $record->code])),
            ActionGroup::make([
                Action::make('sell')->label(__('Продана'))->icon(Heroicon::OutlinedBanknotes)
                    ->visible(fn (StockUnit $record): bool => $record->status === StockUnit::IN_STOCK)
                    ->modalDescription(__('Продажа этой штуки. Покупателя и оплату можно дописать позже — в «Продажах».'))
                    ->schema([
                        TextInput::make('sold_price')->label(__('Цена продажи'))->numeric()->minValue(0)->required()
                            ->default(fn (StockUnit $record): ?string => $record->variant?->price),
                        DateTimePicker::make('sold_at')->label(__('Дата продажи'))->seconds(false)->maxDate(now())->default(now())->required(),
                        // The same things a sale of several items is told (decision of 2026-12-06).
                        Fieldset::make(__('Кому и как'))->columns(2)->schema(SaleAction::details(withDate: false)),
                    ])
                    ->action(fn (StockUnit $record, array $data) => app(StockUnits::class)->sell($record, (string) $data['sold_price'], $data['sold_at'], $data)),
                WriteOffAction::forRecord(),
                SiteNotice::on(Action::make('restore'), fn (StockUnit $record): SiteChange => SiteChange::ofUnits([$record->id]))->label(__('Вернуть в наличие'))->icon(Heroicon::OutlinedArrowUturnLeft)->color('gray')
                    // A unit whose product was deleted has no shelf to return to.
                    ->visible(fn (StockUnit $record): bool => $record->status !== StockUnit::IN_STOCK && $record->product_variant_id !== null)
                    ->requiresConfirmation()
                    ->modalDescription(fn (StockUnit $record): string => implode(' ', array_filter([
                        __('Штука снова будет в наличии.'), SiteNotice::offSale([$record->variant?->product])])))
                    ->successNotificationTitle(fn (StockUnit $record): string => __('Единица :code снова в наличии', ['code' => $record->code]))
                    ->action(fn (StockUnit $record) => app(StockUnits::class)->restore($record)),
                // Nothing leaves the history by itself (decision of 2026-11-30), so a row that never was
                // an item - a slip in the quantity - is taken out here, by hand.
                SiteNotice::on(DeleteAction::make(), fn (StockUnit $record): SiteChange => SiteChange::ofUnits([$record->id]))->label(__('Удалить запись'))
                    ->modalHeading(fn (StockUnit $record): string => __('Удалить запись :code?', ['code' => $record->code]))
                    ->modalDescription(__('Только для ошибки: такой штуки не было. Запись исчезнет из закупок и учёта; если она была в наличии, количество товара уменьшится на одну.')),
            ]),
        ];
    }

    /**
     * What is done with the units ticked, the same in the stock and in the history of purchases.
     *
     * @return list<BulkAction>
     */
    public static function unitsActions(): array
    {
        return [PurchaseAction::bulk(), WriteOffAction::bulk()];
    }

    /** The whole list for a spreadsheet, as the chat sends it too (`BooksFile`). */
    public static function downloadAction(): Action
    {
        return Action::make('download')->label(__('Скачать CSV'))->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
            ->action(fn (): StreamedResponse => (new BooksFile(BooksFile::STOCK_UNITS))->download());
    }

    public static function getPages(): array
    {
        return ['index' => ListStockUnits::route('/')];
    }
}
