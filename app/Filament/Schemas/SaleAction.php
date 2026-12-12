<?php

namespace App\Filament\Schemas;

use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Sales\SaleResource;
use App\Filament\Support\ConfigurationOptions;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\CustomerGroupPrice;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\StockUnit;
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
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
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

    /** @var array{0: \WeakReference<object>, 1: string, 2: array<string, Collection<int, StockUnit>>}|null what the open form's lines would take */
    private static ?array $leaving = null;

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
                        TableColumn::make(__('Закупка за штуку'))->width('9rem'),
                        TableColumn::make(__('Какие именно штуки'))->width('15rem'),
                    ])->compact()
                    ->schema([
                        Select::make('variant_id')->label(__('Товар'))->extraInputAttributes(['aria-label' => __('Товар')])
                            ->required()->searchable()
                            ->searchPrompt(__('Название, код, номер или серийный номер штуки'))
                            ->getSearchResultsUsing(fn (string $search): array => ConfigurationOptions::search($search, inStock: true))
                            ->getOptionLabelUsing(fn ($value): ?string => ConfigurationOptions::label(ProductVariant::query()->with('product')->find($value)))
                            ->live()
                            ->afterStateUpdated(function (Get $get, Set $set, $state): void {
                                $set('price', self::priceOf($state, $get('../../price_source')));
                                $set('unit_ids', []);
                            }),
                        // Told to the form at once: which items go, what they were bought for and what the deal earns follow it.
                        TextInput::make('quantity')->label(__('Количество'))->extraInputAttributes(['aria-label' => __('Количество')])
                            ->integer()->minValue(1)->default(1)->required()->live(onBlur: true),
                        TextInput::make('price')->label(__('Цена за штуку'))->extraInputAttributes(['aria-label' => __('Цена за штуку')])
                            ->numeric()->minValue(0)->required()->live(onBlur: true),
                        // What the items of the line were bought for (decision of 2026-12-12). Known - it is shown, and
                        // it is not the sale's to change. Not written for some of them - the sale asks for it here, at
                        // the moment the profit depends on it, and writes it to those items.
                        TextInput::make('purchase_price')->label(__('Закупка за штуку'))->extraInputAttributes(['aria-label' => __('Закупка за штуку')])
                            ->numeric()->minValue(0)->live(onBlur: true)
                            ->placeholder(fn (TextInput $component, mixed $livewire): ?string => self::purchaseOf(self::unitsOf($component, $livewire)))
                            ->disabled(fn (TextInput $component, mixed $livewire): bool => ! self::unitsOf($component, $livewire)
                                ->contains(fn (StockUnit $unit): bool => $unit->purchase_price === null)),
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
                    ->addActionLabel(__('Добавить товар'))->reorderable(false)->minItems(1)->defaultItems(1)
                    // The sum under the table counts every line: a line added or removed redraws it too.
                    ->partiallyRenderAfterActionsCalled(false),
                // What the deal comes to before it is written: the sum, and what it earns over the purchase.
                Text::make(fn (Get $get, mixed $livewire): string => self::summary((array) ($get('lines') ?? []), $livewire)['text'])->key('saleSummary')
                    ->color(fn (Get $get, mixed $livewire): string => self::summary((array) ($get('lines') ?? []), $livewire)['missing'] > 0 ? 'warning' : 'gray'),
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
                self::$leaving = null;
                $units = $sale->units()->get();
                $unpriced = $units->whereNull('purchase_price')->count();
                $notification = Notification::make()->success()
                    ->title(__('Продажа :code записана', ['code' => $sale->code]))
                    ->body(__(':count шт. на :total', ['count' => $units->count(),
                        'total' => Number::format((float) $units->sum('sold_price'), 2, locale: app()->getLocale()).' '.$sale->currency])
                        // A sale that cannot say what it earned says so at once, where it is still easy to complete.
                        .($unpriced > 0 ? '. '.__('У :count шт. нет цены закупки — прибыль не посчитана. Допишите её: «Указать закупку» в меню строки продажи.', ['count' => $unpriced])
                            : ' · '.__('прибыль :profit', ['profit' => self::money((float) $units->sum(fn (StockUnit $unit): float => (float) $unit->sold_price - (float) $unit->purchase_price))])))
                    ->actions([Action::make('open')->label(__('Открыть продажи'))->url(SaleResource::getUrl('index', ['search' => $sale->code]))]);
                ($unpriced > 0 ? $notification->persistent() : $notification)->send();
            });
    }

    /**
     * The units each line of the open form would take, read once for one state of its lines.
     *
     * @return array<string, Collection<int, StockUnit>>
     */
    private static function leaving(array $lines, mixed $livewire): array
    {
        $state = md5((string) json_encode($lines));
        // Remembered for the page object of this very request and this very state of the lines: the next request
        // is another object, and the books may have changed by then.
        if (self::$leaving === null || self::$leaving[0]->get() !== $livewire || self::$leaving[1] !== $state) {
            self::$leaving = [\WeakReference::create($livewire), $state, app(Sales::class)->leaving($lines)];
        }

        return self::$leaving[2];
    }

    /**
     * The units the line of this field would take.
     *
     * @return Collection<int, StockUnit>
     */
    private static function unitsOf(TextInput $field, mixed $livewire): Collection
    {
        // The field stands in a line of the lines: «…lines.<the line's key>.purchase_price».
        $path = explode('.', $field->getStatePath());
        $line = $path[count($path) - 2] ?? '';
        $lines = data_get($livewire, implode('.', array_slice($path, 0, -2)));

        return self::leaving(is_array($lines) ? $lines : [], $livewire)[$line] ?? new Collection;
    }

    /** What the units were bought for, as a line of the form shows it: the price, the range of prices, or how many have none. */
    private static function purchaseOf(Collection $units): ?string
    {
        if ($units->isEmpty()) {
            return null;
        }
        $unpriced = $units->whereNull('purchase_price')->count();
        if ($unpriced > 0) {
            return __('нет у :count шт.', ['count' => $unpriced]);
        }
        [$least, $most] = [(float) $units->min('purchase_price'), (float) $units->max('purchase_price')];

        return $least === $most ? self::money($least) : self::money($least).'–'.self::money($most);
    }

    /**
     * What the deal comes to as its lines stand: how many items, for how much, what they were bought for and what is
     * earned. Items nobody wrote a purchase price for - neither the books nor the line - are counted apart.
     *
     * @param  array<int|string, mixed>  $lines
     * @return array{text: string, missing: int}
     */
    private static function summary(array $lines, mixed $livewire): array
    {
        [$count, $total, $cost, $missing, $currency] = [0, 0.0, 0.0, 0, null];
        foreach (self::leaving($lines, $livewire) as $key => $units) {
            $line = (array) ($lines[$key] ?? []);
            foreach ($units as $unit) {
                $count++;
                $currency ??= $unit->variant?->currency ?? $unit->currency;
                $total += (float) (is_numeric($line['price'] ?? null) ? $line['price'] : $unit->variant?->price);
                $bought = $unit->purchase_price ?? (is_numeric($line['purchase_price'] ?? null) ? $line['purchase_price'] : null);
                $bought === null ? $missing++ : $cost += (float) $bought;
            }
        }
        if ($count === 0) {
            return ['text' => '', 'missing' => 0];
        }
        $sum = __('Итого: :count шт. на :total', ['count' => $count, 'total' => self::money($total).' '.$currency]);

        return ['missing' => $missing, 'text' => $missing > 0
            ? $sum.'. '.__('У :count шт. нет цены закупки: впишите её в строке, иначе прибыль этой продажи не посчитается.', ['count' => $missing])
            : $sum.' · '.__('закупка :cost', ['cost' => self::money($cost)]).' · '.__('прибыль :profit', ['profit' => self::money($total - $cost)])];
    }

    private static function money(float $amount): string
    {
        return (string) Number::format($amount, maxPrecision: 2, locale: app()->getLocale());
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
                $lines[] = ['variant_id' => $variant->id, 'quantity' => 1, 'price' => $variant->price, 'purchase_price' => null, 'unit_ids' => []];
            }
        }

        return self::opening($lines === [] ? [['variant_id' => null, 'quantity' => 1, 'price' => null, 'purchase_price' => null, 'unit_ids' => []]] : $lines);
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
