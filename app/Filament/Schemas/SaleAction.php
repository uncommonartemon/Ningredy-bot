<?php

namespace App\Filament\Schemas;

use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Sales\SaleResource;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\CustomerGroupPrice;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\StockUnit;
use App\Services\Catalog\ProductSearch;
use App\Services\Catalog\Sales;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The sale form (decision of 2026-12-06): what went, how many and at what price each, and to
 * whom. One definition for every place a sale is written from - several products ticked in the
 * list, one product's row, the «Продажи» page - and one list of what is known about a buyer,
 * shared with a unit's own «Продана» button and with the sale's card.
 */
final class SaleAction
{
    /** In the choice of where a line's price comes from: the configuration's own price. */
    public const string ORDINARY = 'ordinary';

    /** @return array<string, string> */
    public static function payments(): array
    {
        return [Sale::CASH => __('Наличные'), Sale::CARD => __('Карта'), Sale::TRANSFER => __('Перевод на счёт'), Sale::OTHER => __('Другое')];
    }

    /** On the page of sales: the form opens with one empty line. */
    public static function make(): Action
    {
        return self::form(Action::make('recordSale')->label(__('Новая продажа'))->icon(Heroicon::OutlinedBanknotes))
            ->fillForm(fn (): array => self::state([]));
    }

    /** On a product's row. */
    public static function forProduct(): Action
    {
        return self::form(Action::make('sellProduct')->label(__('Продажа'))->icon(Heroicon::OutlinedBanknotes))
            ->authorize(fn (Product $record): bool => ProductResource::canEdit($record))
            ->fillForm(fn (Product $record): array => self::state([$record]));
    }

    /**
     * On a unit's row in the product's table of units, in place of the bin (decision of 2026-12-08): the form opens
     * with that very unit, so the item that went is the one named, with its own serial number and purchase price.
     * Only a saved unit has the button; a row not saved yet is not an item of the shop.
     */
    public static function forUnit(): Action
    {
        return self::form(Action::make('sellUnit')->label(__('Продать'))->icon(Heroicon::OutlinedBanknotes)->button()->size(Size::Small))
            ->visible(fn (array $arguments, Repeater $component): bool => self::idOfRow($arguments, $component) !== null)
            ->fillForm(function (array $arguments, Repeater $component): array {
                $unit = StockUnit::query()->with('variant')->find(self::idOfRow($arguments, $component));

                return self::opening([['variant_id' => $unit?->product_variant_id, 'quantity' => 1, 'price' => $unit?->variant?->price,
                    'unit_ids' => $unit === null ? [] : [$unit->id]]]);
            });
    }

    /**
     * In the header of a configuration's block on the product page (decision of 2026-12-08): the form opens with a line
     * for that configuration. Only a saved configuration with something in stock has it.
     */
    public static function forVariant(): Action
    {
        return self::form(Action::make('sellVariant')->label(__('Продать'))->icon(Heroicon::OutlinedBanknotes)->button()->size(Size::Small))
            ->visible(fn (array $arguments, Repeater $component): bool => self::idOfRow($arguments, $component) !== null
                && (int) (($component->getRawState() ?? [])[$arguments['item'] ?? '']['quantity'] ?? 0) > 0)
            ->fillForm(function (array $arguments, Repeater $component): array {
                $variant = ProductVariant::query()->find(self::idOfRow($arguments, $component));

                return self::opening([['variant_id' => $variant?->id, 'quantity' => 1, 'price' => $variant?->price, 'unit_ids' => []]]);
            });
    }

    /** The saved record a repeater's row stands for: a unit in the table of units, a configuration in the list of them. */
    public static function idOfRow(array $arguments, Repeater $component): ?int
    {
        $id = ($component->getRawState() ?? [])[$arguments['item'] ?? '']['id'] ?? null;

        return is_numeric($id) ? (int) $id : null;
    }

    /** For the products ticked in the list: a line for each. */
    public static function bulk(): BulkAction
    {
        $action = self::form(BulkAction::make('sellProducts')->label(__('Продажа'))->icon(Heroicon::OutlinedBanknotes))
            ->fillForm(fn (Collection $records): array => self::state($records->all()));
        assert($action instanceof BulkAction);

        return $action->deselectRecordsAfterCompletion();
    }

    /**
     * What is known about the deal besides its lines. `$withDate` is off where the date stands beside the price already.
     * `$onCustomer` is told when a customer of the shop is chosen: the sale form prices its lines for them.
     *
     * @return list<Component>
     */
    public static function details(bool $withDate = true, ?Closure $onCustomer = null): array
    {
        return [
            ...($withDate ? [DateTimePicker::make('sold_at')->label(__('Дата продажи'))->seconds(false)->maxDate(now()->addDay()->startOfDay())->default(now())->required()] : []),
            Select::make('payment_method')->label(__('Оплата'))->options(self::payments()),
            Select::make('customer_id')->label(__('Клиент магазина'))->searchable()
                ->options(fn (): array => Customer::query()->orderBy('name')->limit(500)->get()
                    ->mapWithKeys(fn (Customer $customer): array => [$customer->id => implode(' · ', array_filter([$customer->name, $customer->company, $customer->phone ?: $customer->email]))])->all())
                ->helperText(__('Если покупатель зарегистрирован на сайте; имя и контакт подставятся сами.'))
                ->live()
                ->afterStateUpdated(function (Get $get, Set $set, $state) use ($onCustomer): void {
                    $customer = filled($state) ? Customer::query()->find($state) : null;
                    if ($customer !== null && blank($get('buyer_name'))) {
                        $set('buyer_name', implode(', ', array_filter([$customer->name, $customer->company])));
                    }
                    if ($customer !== null && blank($get('buyer_contact'))) {
                        $set('buyer_contact', $customer->phone ?: $customer->email);
                    }
                    if ($customer !== null && $onCustomer !== null) {
                        $onCustomer($get, $set, $customer);
                    }
                }),
            TextInput::make('buyer_name')->label(__('Покупатель'))->maxLength(255)->placeholder(__('имя или фирма')),
            TextInput::make('buyer_contact')->label(__('Контакт покупателя'))->maxLength(255)->placeholder(__('телефон, почта, Telegram')),
            TextInput::make('document')->label(__('Документ продажи'))->maxLength(120)->placeholder(__('номер чека или счёта')),
            Textarea::make('note')->label(__('Заметка'))->rows(2)->maxLength(2000)->columnSpanFull(),
        ];
    }

    /**
     * @template TAction of Action
     *
     * @param  TAction  $action
     * @return TAction
     */
    private static function form(Action $action): Action
    {
        return $action
            ->modalHeading(__('Продажа'))
            ->modalDescription(__('Что продано и по какой цене за штуку. Количество на сайте уменьшится само, продажа появится в «Продажах» и в учёте.'))
            ->modalWidth(Width::SixExtraLarge)
            ->modalSubmitActionLabel(__('Записать продажу'))
            ->schema([
                // Where a line's price comes from (decision of 2026-12-12): the configuration's own price or the price a
                // group of customers has for it, as that group sees it on the site. A shop without groups has no choice to show.
                Grid::make(['default' => 1, 'md' => 3])->schema([
                    Select::make('price_source')->label(__('Цены'))
                        // A union, not a spread: a group is chosen by its id, and a spread would number the groups anew.
                        ->options(fn (): array => [self::ORDINARY => __('Обычные')] + self::groups())
                        ->default(self::ORDINARY)->selectablePlaceholder(false)
                        ->helperText(__('Обычная цена товара или цена группы клиентов. Цену в строке можно поправить руками.'))
                        ->live()
                        ->afterStateUpdated(fn (Get $get, Set $set, mixed $state, mixed $old) => self::reprice($get, $set, $old, $state)),
                ])->visible(fn (): bool => self::groups() !== []),
                Repeater::make('lines')->label(__('Что продано'))
                    ->table([
                        TableColumn::make(__('Товар')),
                        TableColumn::make(__('Количество'))->width('7rem'),
                        TableColumn::make(__('Цена за штуку'))->width('9rem'),
                        TableColumn::make(__('Какие именно штуки'))->width('15rem'),
                    ])->compact()
                    ->schema([
                        Select::make('variant_id')->label(__('Товар'))->extraInputAttributes(['aria-label' => __('Товар')])
                            ->required()->searchable()
                            ->searchPrompt(__('Название, код, номер или серийный номер штуки'))
                            ->getSearchResultsUsing(fn (string $search): array => self::variants($search))
                            ->getOptionLabelUsing(fn ($value): ?string => self::variantLabel(ProductVariant::query()->with('product')->find($value)))
                            ->live()
                            ->afterStateUpdated(function (Get $get, Set $set, $state): void {
                                $set('price', self::priceOf($state, $get('../../price_source')));
                                $set('unit_ids', []);
                            }),
                        TextInput::make('quantity')->label(__('Количество'))->extraInputAttributes(['aria-label' => __('Количество')])
                            ->integer()->minValue(1)->default(1)->required(),
                        TextInput::make('price')->label(__('Цена за штуку'))->extraInputAttributes(['aria-label' => __('Цена за штуку')])
                            ->numeric()->minValue(0)->required(),
                        // Three near-identical items are three units with their own purchase: naming the one that went keeps the profit true.
                        Select::make('unit_ids')->label(__('Какие именно штуки'))->extraInputAttributes(['aria-label' => __('Какие именно штуки')])
                            ->multiple()->placeholder(__('любые'))
                            ->options(fn (Get $get): array => self::units($get('variant_id')))
                            ->live()
                            ->afterStateUpdated(function (Get $get, Set $set, $state): void {
                                if (count((array) $state) > (int) $get('quantity')) {
                                    $set('quantity', count((array) $state));
                                }
                            }),
                    ])
                    ->addActionLabel(__('Добавить товар'))->reorderable(false)->minItems(1)->defaultItems(1),
                // A customer of a group buys at the group's prices, as on the site; the choice above stays open.
                Fieldset::make(__('Кому и как'))->columns(3)->schema(self::details(onCustomer: function (Get $get, Set $set, Customer $customer): void {
                    $group = $customer->group?->is_active ? (string) $customer->group->id : self::ORDINARY;
                    $from = $get('price_source') ?? self::ORDINARY;
                    if ((string) $from !== $group) {
                        $set('price_source', $group);
                        self::reprice($get, $set, $from, $group);
                    }
                })),
            ])
            ->action(function (array $data, $livewire): void {
                // The form hands its lines over as a plain list, while each line's fields are known to it by the
                // line's own key. The service names a line by its key, so a refusal is shown under that line's field.
                $schema = $livewire->getSchema($livewire->getMountedActionSchemaName());
                $lines = array_values($data['lines'] ?? []);
                $keys = array_keys((array) ($schema->getRawState()['lines'] ?? []));
                try {
                    $sale = app(Sales::class)->record(count($keys) === count($lines) ? array_combine($keys, $lines) : $lines, $data);
                } catch (ValidationException $exception) {
                    throw ValidationException::withMessages(collect($exception->errors())
                        ->mapWithKeys(fn (array $messages, string $field): array => [$schema->getStatePath().'.'.$field => $messages])->all());
                }
                $units = $sale->units()->get();
                Notification::make()->success()
                    ->title(__('Продажа :code записана', ['code' => $sale->code]))
                    ->body(__(':count шт. на :total', ['count' => $units->count(),
                        'total' => Number::format((float) $units->sum('sold_price'), 2, locale: app()->getLocale()).' '.$sale->currency]))
                    ->actions([Action::make('open')->label(__('Открыть продажи'))->url(SaleResource::getUrl('index', ['search' => $sale->code]))])
                    ->send();
            });
    }

    /**
     * The form's first state: a line for each product given - its main configuration, or the first that has stock -
     * and now as the moment of the sale. A form filled by hand does not take its fields' own defaults.
     *
     * @param  array<int, Product>  $products
     * @return array{lines: list<array<string, mixed>>, sold_at: string}
     */
    private static function state(array $products): array
    {
        $lines = [];
        foreach ($products as $product) {
            $variants = $product->variants()->orderByDesc('is_default')->orderBy('id')->get();
            $variant = $variants->firstWhere('quantity', '>', 0) ?? $variants->first();
            if ($variant !== null) {
                $lines[] = ['variant_id' => $variant->id, 'quantity' => 1, 'price' => $variant->price, 'unit_ids' => []];
            }
        }

        return self::opening($lines === [] ? [['variant_id' => null, 'quantity' => 1, 'price' => null, 'unit_ids' => []]] : $lines);
    }

    /**
     * What every sale form opens with besides its lines: now as the moment of the sale, and ordinary prices.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{lines: list<array<string, mixed>>, sold_at: string, price_source: string}
     */
    private static function opening(array $lines): array
    {
        return ['lines' => $lines, 'sold_at' => now()->format('Y-m-d H:i:s'), 'price_source' => self::ORDINARY];
    }

    /** @return array<int, string> the groups of customers a sale may take its prices from */
    private static function groups(): array
    {
        return CustomerGroup::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->pluck('name', 'id')
            ->map(fn (string $name): string => __('Группа «:name»', ['name' => $name]))->all();
    }

    /** One item's price by the source chosen: the group's price for the configuration where it has one, otherwise the ordinary one. */
    private static function priceOf(mixed $variantId, mixed $source): mixed
    {
        if (! is_numeric($variantId)) {
            return null;
        }
        $own = is_numeric($source) ? CustomerGroupPrice::query()->where('customer_group_id', (int) $source)
            ->where('product_variant_id', (int) $variantId)->value('price') : null;

        return $own ?? ProductVariant::query()->whereKey((int) $variantId)->value('price');
    }

    /**
     * The source of prices changed: each line takes its new price, except a line whose price was typed by hand -
     * one that is not what the source before gave it.
     */
    private static function reprice(Get $get, Set $set, mixed $from, mixed $to): void
    {
        foreach ((array) ($get('lines') ?? []) as $key => $line) {
            if (! is_array($line) || ! is_numeric($line['variant_id'] ?? null)) {
                continue;
            }
            $given = self::priceOf($line['variant_id'], $from);
            if (blank($line['price'] ?? null) || ($given !== null && is_numeric($line['price']) && (float) $line['price'] === (float) $given)) {
                $set("lines.{$key}.price", self::priceOf($line['variant_id'], $to));
            }
        }
    }

    /**
     * Configurations in stock of the products the words name, found the way every search of the admin finds a product.
     *
     * @return array<int, string>
     */
    private static function variants(string $search): array
    {
        $inStock = fn (Builder $variants): Builder => $variants->where('quantity', '>', 0);
        $products = app(ProductSearch::class)->apply(Product::query(), $search)->whereHas('variants', $inStock)
            ->orderByDesc('products.id')->limit(25)->pluck('products.id');

        return $inStock(ProductVariant::query())->with('product')->whereIn('product_id', $products)
            ->orderByDesc('product_id')->orderByDesc('is_default')->orderBy('id')->get()
            ->mapWithKeys(fn (ProductVariant $variant): array => [$variant->id => (string) self::variantLabel($variant)])->all();
    }

    private static function variantLabel(?ProductVariant $variant): ?string
    {
        if ($variant === null) {
            return null;
        }
        $name = $variant->name === ProductVariant::DEFAULT_NAME ? null : $variant->name;

        return implode(' · ', array_filter([$variant->product?->title ?? '#'.$variant->id, $name, $variant->color, $variant->sku]))
            .' — '.__('в наличии :count', ['count' => (int) $variant->quantity])
            .($variant->price === null ? '' : ', '.Number::format((float) $variant->price, locale: app()->getLocale()).' '.$variant->currency);
    }

    /**
     * A configuration's units in stock, each by its number and what tells it from its neighbours: serial number,
     * the note written about it (a used one in better shape), purchase price.
     *
     * @return array<int, string>
     */
    private static function units(mixed $variantId): array
    {
        if (! is_numeric($variantId)) {
            return [];
        }

        return StockUnit::query()->where('product_variant_id', (int) $variantId)->inStock()->orderBy('id')->get()
            ->mapWithKeys(fn (StockUnit $unit): array => [$unit->id => implode(' · ', array_filter([
                $unit->code, $unit->serial_number, Str::limit((string) $unit->note, 40),
                $unit->purchase_price === null ? null : __('закупка :price', ['price' => Number::format((float) $unit->purchase_price, locale: app()->getLocale())]),
            ]))])->all();
    }
}
