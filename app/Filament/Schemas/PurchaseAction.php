<?php

namespace App\Filament\Schemas;

use App\Filament\Resources\Purchases\PurchaseResource;
use App\Filament\Support\ActionErrors;
use App\Filament\Support\ConfigurationOptions;
use App\Filament\Support\NoticeLines;
use App\Filament\Support\SearchHint;
use App\Filament\Support\SiteNotice;
use App\Filament\Support\SupplierSelect;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockUnit;
use App\Services\Catalog\SiteChange;
use App\Services\Catalog\StockUnits;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use Illuminate\Validation\ValidationException;

/**
 * A purchase written in one step (decision of 2026-12-12). Items that came: how many and what each was bought for -
 * they appear in stock with their numbers. Items already in the books: one price, day and supplier for many of them
 * at once. One definition for every place: the product's page, the pages of the stock, the list of products.
 */
final class PurchaseAction
{
    /** Every item of the configuration in stock, or only the ones nobody wrote a purchase price for. */
    public const string ALL = 'all';

    public const string MISSING = 'missing';

    /** «Новая закупка» where no product is at hand: over the list of products and on the pages of the stock. */
    public static function make(): Action
    {
        return self::arrival(Action::make('recordPurchase')->color('gray'), withProduct: true)
            ->action(fn (array $data, mixed $livewire) => self::receive(
                is_numeric($data['variant_id'] ?? null) ? ProductVariant::query()->with('product')->find((int) $data['variant_id']) : null, $data, $livewire));
    }

    /** In the header of a configuration's block on the product page, beside «Продать»; a saved configuration only. */
    public static function forVariant(): Action
    {
        return self::arrival(Action::make('purchaseVariant')->button()->size(Size::Small)->color('gray'), withProduct: false)
            ->modalDescription(fn (array $arguments, Repeater $component): string => implode(' ', array_filter([self::whatHappens(),
                SiteNotice::offSale([ProductVariant::query()->with('product')->find(SaleAction::idOfRow($arguments, $component))?->product])])))
            ->visible(fn (array $arguments, Repeater $component): bool => SaleAction::idOfRow($arguments, $component) !== null)
            ->action(fn (array $data, array $arguments, Repeater $component, mixed $livewire) => self::receive(
                ProductVariant::query()->with('product')->find(SaleAction::idOfRow($arguments, $component)), $data, $livewire));
    }

    /**
     * Over the table of items on the product page: one purchase for the configuration's items in stock - all of
     * them, or the ones without a purchase price. Saved items are written at once; a row not saved yet takes the
     * same in the form and is written with it.
     */
    public static function forRows(): Action
    {
        $rows = fn (Get $get): array => array_filter((array) ($get('stock_units') ?? []), 'is_array');
        $missing = fn (array $rows): array => array_filter($rows, fn (array $row): bool => blank($row['purchase_price'] ?? null));

        return Action::make('describeUnits')->label(__('Указать закупку'))->icon(Heroicon::OutlinedPencilSquare)
            ->button()->size(Size::Small)->color('gray')
            ->visible(fn (Get $get): bool => $rows($get) !== [])
            ->modalHeading(__('Закупка штук в наличии'))
            ->modalDescription(__('Одна цена, дата и поставщик сразу многим штукам. Записывается только заполненное: пустое поле оставляет у штуки то, что было.'))
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitActionLabel(__('Записать закупку'))
            ->schema(fn (Get $get): array => [
                // Asked only when there is a choice: some items have a purchase price and some do not.
                Radio::make('which')->label(__('Каким штукам'))
                    ->options([
                        self::MISSING => __('Только без цены закупки: :count шт.', ['count' => count($missing($rows($get)))]),
                        self::ALL => __('Всем в наличии: :count шт.', ['count' => count($rows($get))]),
                    ])
                    ->default(self::split($rows($get), $missing) ? self::MISSING : self::ALL)->required()
                    ->visible(self::split($rows($get), $missing)),
                ...self::fields(document: false, anyOf: true),
            ])
            ->action(function (array $data, Get $get, Set $set) use ($rows, $missing): void {
                $all = ($data['which'] ?? self::ALL) !== self::MISSING;
                $chosen = $all ? $rows($get) : $missing($rows($get));
                $written = app(StockUnits::class)->describePurchase(
                    StockUnit::query()->whereKey(array_filter(array_column($chosen, 'id'), 'is_numeric'))->inStock()->get(), $data);
                // A row not saved yet is not in the books: it takes the same in the form.
                $given = array_filter(['purchase_price' => $data['purchase_price'] ?? null, 'purchased_at' => $data['purchased_at'] ?? null,
                    'supplier' => $data['supplier'] ?? null], 'filled');
                $state = (array) ($get('stock_units') ?? []);
                foreach ($chosen as $key => $row) {
                    if (! is_numeric($row['id'] ?? null)) {
                        $state[$key] = [...$row, ...$given];
                        $written++;
                    }
                }
                $set('stock_units', $state);
                Notification::make()->success()->title(__('Закупка записана у :count шт.', ['count' => $written]))->send();
            });
    }

    /** For the units ticked in a list of the stock: sold ones too - a sale without a purchase price is completed here. */
    public static function bulk(): BulkAction
    {
        return BulkAction::make('describePurchase')->label(__('Указать закупку'))->icon(Heroicon::OutlinedPencilSquare)
            ->modalHeading(__('Закупка отмеченных штук'))
            ->modalDescription(__('Одна цена, дата, поставщик и документ сразу всем отмеченным. Записывается только заполненное: пустое поле оставляет у штуки то, что было.'))
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitActionLabel(__('Записать закупку'))
            ->schema(self::fields(anyOf: true))
            ->action(function (Collection $records, array $data): void {
                $written = app(StockUnits::class)->describePurchase($records, $data);
                Notification::make()->success()->title(__('Закупка записана у :count шт.', ['count' => $written]))->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * What a purchase says: the price of one item, the day, the supplier and the paper. `$anyOf` asks for at least
     * one of them, where nothing is required by itself.
     *
     * @return list<Component>
     */
    public static function fields(bool $document = true, bool $anyOf = false, bool $priceRequired = false): array
    {
        $others = ['purchased_at', 'supplier', ...($document ? ['purchase_document'] : [])];

        $price = TextInput::make('purchase_price')->label(__('Цена закупки за штуку'))->numeric()->minValue(0)->maxValue(9999999999.99)
            ->required($priceRequired);
        if ($anyOf) {
            $price->requiredWithoutAll($others)->validationMessages(['required_without_all' => __('Заполните хотя бы одно поле.')]);
        }

        return [
            $price,
            DatePicker::make('purchased_at')->label(__('Дата закупки'))->maxDate(now()),
            SupplierSelect::make(),
            ...($document ? [TextInput::make('purchase_document')->label(__('Документ закупки'))->maxLength(120)
                ->placeholder(__('номер счёта, чека или договора выкупа'))] : []),
        ];
    }

    /**
     * @template TAction of Action
     *
     * @param  TAction  $action
     * @return TAction
     */
    private static function arrival(Action $action, bool $withProduct): Action
    {
        return $action->label(__('Новая закупка'))->icon(Heroicon::OutlinedInboxArrowDown)
            ->modalHeading(__('Новая закупка'))
            ->modalDescription(self::whatHappens())
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitActionLabel(__('Записать закупку'))
            ->schema([
                ...($withProduct ? [Select::make('variant_id')->label(__('Товар'))->required()->searchable()->columnSpanFull()
                    ->searchPrompt(SearchHint::typed(Product::class))
                    ->getSearchResultsUsing(fn (string $search): array => ConfigurationOptions::search($search))
                    ->getOptionLabelUsing(fn ($value): ?string => ConfigurationOptions::label(ProductVariant::query()->with('product')->find($value)))
                    ->live()->helperText(fn (mixed $state): ?string => is_numeric($state)
                        ? SiteNotice::offSale([ProductVariant::query()->with('product')->find((int) $state)?->product]) : null)] : []),
                TextInput::make('quantity')->label(__('Сколько штук'))->integer()->minValue(1)->maxValue(1000)->default(1)->required(),
                ...self::fields(priceRequired: true),
            ])
            ->fillForm(['quantity' => 1, 'purchased_at' => now()->toDateString()]);
    }

    /** The site is not promised: whether it shows the product depends on more than units, and the report says what came of it. */
    private static function whatHappens(): string
    {
        return __('Сколько штук пришло и за сколько куплена каждая. Штуки появятся в наличии со своими номерами.');
    }

    /** @param  array<string, mixed>  $data */
    private static function receive(?ProductVariant $variant, array $data, mixed $livewire): void
    {
        try {
            if ($variant === null) {
                throw ValidationException::withMessages(['variant_id' => __('Выберите товар.')]);
            }
            $site = SiteChange::ofProducts([$variant->product_id]);
            $units = app(StockUnits::class)->receive($variant, (int) ($data['quantity'] ?? 0), $data);
        } catch (ValidationException $exception) {
            throw ActionErrors::under($livewire, $exception);
        }
        Notification::make()->success()
            ->title(__('Закупка записана: :count шт.', ['count' => $units->count()]))
            ->body(NoticeLines::body([implode(' · ', array_filter([$variant->product?->title, is_numeric($data['purchase_price'] ?? null)
                ? __('по :price', ['price' => Number::format((float) $data['purchase_price'], locale: app()->getLocale()).' '.$variant->currency]) : null])),
                // The first unit brought the product back to the site (decision of 2026-12-23), or it is off sale and stays off it.
                ...SiteNotice::lines($site)]))
            ->actions([...SiteNotice::actions($site), Action::make('open')->label(__('Открыть закупки'))->url(PurchaseResource::getUrl('index'))])
            ->send();
    }

    /**
     * Whether there is a choice to make: some rows have a purchase price and some do not.
     *
     * @param  array<int|string, array<string, mixed>>  $rows
     */
    private static function split(array $rows, callable $missing): bool
    {
        return count($missing($rows)) > 0 && count($missing($rows)) < count($rows);
    }
}
