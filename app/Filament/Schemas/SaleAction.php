<?php

namespace App\Filament\Schemas;

use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Sales\SaleResource;
use App\Filament\Support\ConfigurationOptions;
use App\Filament\Support\CustomerSelect;
use App\Filament\Support\NoticeLines;
use App\Filament\Support\SearchHint;
use App\Filament\Support\SiteNotice;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\CustomerGroupPrice;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\StockUnit;
use App\Services\Catalog\Carts;
use App\Services\Catalog\CustomerPricing;
use App\Services\Catalog\Sales;
use App\Services\Catalog\SiteChange;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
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
use Filament\Schemas\Schema;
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
 * list, one product's row, the «Продажи» page, a cart's row - and one list of what is known about
 * a buyer, shared with a unit's own «Продана» button and with the sale's card. A cart's address
 * pasted at the top fills the lines from that cart (decision of 2026-12-17).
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
     * On a cart's row in the list of carts (decision of 2026-12-17): the form opens filled from that cart, as if its
     * address had been pasted into the field at the top - with its customer and the lines it can give.
     */
    public static function forCart(): Action
    {
        return self::form(Action::make('sellCart')->label(__('Продажа'))->icon(Heroicon::OutlinedBanknotes))
            ->mountUsing(function (Schema $schema, Cart $record): void {
                $schema->fill([...self::state([]), 'cart' => app(Carts::class)->address($record)]);
                $schema->getComponent('cart')?->callAfterStateUpdated();
            });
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
            CustomerSelect::make()
                ->helperText(__('Если покупатель зарегистрирован на сайте; имя и контакт подставятся сами.'))
                ->live()
                ->afterStateUpdated(fn (Get $get, Set $set, $state) => self::chosen($get, $set,
                    filled($state) ? Customer::query()->find($state) : null, $onCustomer)),
            TextInput::make('buyer_name')->label(__('Покупатель'))->maxLength(255)->placeholder(__('имя или фирма')),
            TextInput::make('buyer_contact')->label(__('Контакт покупателя'))->maxLength(255)->placeholder(__('телефон, почта, Telegram')),
            TextInput::make('document')->label(__('Документ продажи'))->maxLength(120)->placeholder(__('номер чека или счёта')),
            Textarea::make('note')->label(__('Заметка'))->rows(2)->maxLength(2000)->columnSpanFull(),
        ];
    }

    /**
     * A customer of the shop chosen for the deal - by hand, or by a cart of theirs: their name and contact fill what is
     * still empty, and the form is told (`$onCustomer`).
     */
    private static function chosen(Get $get, Set $set, ?Customer $customer, ?Closure $onCustomer): void
    {
        if ($customer === null) {
            return;
        }
        if (blank($get('buyer_name'))) {
            $set('buyer_name', implode(', ', array_filter([$customer->name, $customer->company])));
        }
        if (blank($get('buyer_contact'))) {
            $set('buyer_contact', $customer->phone ?: $customer->email);
        }
        if ($onCustomer !== null) {
            $onCustomer($get, $set, $customer);
        }
    }

    /** A customer of a group buys at the group's prices, as they see them on the site; the choice of prices stays open. */
    private static function pricedFor(Get $get, Set $set, Customer $customer): void
    {
        $group = CustomerPricing::groupOf($customer);
        $to = $group === null ? self::ORDINARY : (string) $group->id;
        $from = $get('price_source') ?? self::ORDINARY;
        if ((string) $from !== $to) {
            $set('price_source', $to);
            self::reprice($get, $set, $from, $to);
        }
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
                Grid::make(['default' => 1, 'md' => 3])->schema([
                    // A cart a customer sent, or one the shop put together (decision of 2026-12-17): its address or code
                    // fills the lines. The field is not part of the sale; nothing is written until the sale is.
                    TextInput::make('cart')->label(__('Корзина по ссылке'))
                        ->placeholder(__('адрес или код корзины'))
                        ->dehydrated(false)->columnSpan(['md' => 2])
                        ->live(debounce: 600)
                        ->afterStateUpdated(fn (Get $get, Set $set, mixed $state) => self::takeCart($get, $set, $state))
                        ->belowContent(fn (Get $get): array => self::cartSaid($get)),
                    // Where a line's price comes from (decision of 2026-12-12): the configuration's own price or the price a
                    // group of customers has for it, as that group sees it on the site. A shop without groups has no choice to show.
                    Select::make('price_source')->label(__('Цены'))
                        // A union, not a spread: a group is chosen by its id, and a spread would number the groups anew.
                        ->options(fn (): array => [self::ORDINARY => __('Обычные')] + self::groups())
                        ->default(self::ORDINARY)->selectablePlaceholder(false)
                        ->helperText(__('Обычная цена товара или цена группы клиентов. Цену в строке можно поправить руками.'))
                        ->live()
                        ->afterStateUpdated(fn (Get $get, Set $set, mixed $state, mixed $old) => self::reprice($get, $set, $old, $state))
                        ->visible(fn (): bool => self::groups() !== []),
                ]),
                // What taking the cart said, kept for the field to show until another cart is taken.
                Hidden::make('cart_taken')->dehydrated(false),
                Hidden::make('cart_missing')->dehydrated(false),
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
                            ->searchPrompt(SearchHint::typed(Product::class))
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
                            ->options(fn (Get $get): array => ConfigurationOptions::units($get('variant_id')))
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
                Fieldset::make(__('Кому и как'))->columns(3)->schema(self::details(onCustomer: self::pricedFor(...))),
            ])
            ->action(function (array $data, $livewire): void {
                // The form hands its lines over as a plain list, while each line's fields are known to it by the
                // line's own key. The service names a line by its key, so a refusal is shown under that line's field.
                $schema = $livewire->getSchema($livewire->getMountedActionSchemaName());
                $lines = array_values($data['lines'] ?? []);
                $keys = array_keys((array) ($schema->getRawState()['lines'] ?? []));
                $site = SiteChange::ofLines($lines);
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
                    ->body(NoticeLines::body([__(':count шт. на :total', ['count' => $units->count(),
                        'total' => Number::format((float) $units->sum('sold_price'), 2, locale: app()->getLocale()).' '.$sale->currency])
                        // A sale that cannot say what it earned says so at once, where it is still easy to complete.
                        .($unpriced > 0 ? '. '.__('У :count шт. нет цены закупки — прибыль не посчитана. Допишите её: «Указать закупку» в меню строки продажи.', ['count' => $unpriced])
                            : ' · '.__('прибыль :profit', ['profit' => self::money((float) $units->sum(fn (StockUnit $unit): float => (float) $unit->sold_price - (float) $unit->purchase_price))])),
                        // The last unit took its product off the site (decision of 2026-12-23).
                        ...SiteNotice::lines($site)]))
                    ->actions([Action::make('open')->label(__('Открыть продажи'))->url(SaleResource::getUrl('index', ['search' => $sale->code]))]);
                ($unpriced > 0 ? $notification->persistent() : $notification)->send();
            });
    }

    /**
     * A cart's address pasted at the top (decision of 2026-12-17): the cart's customer is chosen as by hand - and with them
     * their group's prices - and the cart's lines join the form at the prices of the source chosen, no more of each than
     * is in stock. An untouched empty line gives way; a line typed already stays, and the same configuration in both is
     * one line with the larger quantity. What could not be taken is said under the field, product by product. Neither
     * the cart nor the stock changes here.
     */
    private static function takeCart(Get $get, Set $set, mixed $typed): void
    {
        [$taken, $missing] = ['', []];
        $cart = blank($typed) ? null : Carts::byAddress($typed);
        if (filled($typed) && $cart === null) {
            $missing[] = __('По этому адресу корзины нет.');
        }
        if ($cart !== null) {
            $customer = $cart->customer;
            if ($customer !== null && (string) $get('customer_id') !== (string) $customer->id) {
                $set('customer_id', $customer->id);
                self::chosen($get, $set, $customer, self::pricedFor(...));
            }
            $sale = app(Carts::class)->forSale($cart);
            $lines = (array) ($get('lines') ?? []);
            if ($sale['lines'] !== []) {
                $lines = array_filter($lines, fn (mixed $line): bool => ! self::untouched($line));
            }
            $source = $get('price_source') ?? self::ORDINARY;
            foreach ($sale['lines'] as $line) {
                $same = array_key_first(array_filter($lines, fn (mixed $own): bool => is_array($own) && (int) ($own['variant_id'] ?? 0) === $line['variant_id']));
                if ($same !== null) {
                    $lines[$same]['quantity'] = max((int) ($lines[$same]['quantity'] ?? 0), $line['quantity']);

                    continue;
                }
                $lines[(string) Str::uuid()] = ['variant_id' => $line['variant_id'], 'quantity' => $line['quantity'],
                    'price' => self::priceOf($line['variant_id'], $source), 'purchase_price' => null, 'unit_ids' => []];
            }
            // The lines are written back whole, and the form reads a price it already had as a number: every line's
            // price is written the same way, so one column does not show «14787» beside «14990,00».
            $set('lines', array_map(fn (mixed $line): mixed => is_array($line) && is_numeric($line['price'] ?? null)
                ? [...$line, 'price' => number_format((float) $line['price'], 2, '.', '')] : $line, $lines));
            foreach ($sale['refused'] as $line) {
                $missing[] = match ($line['reason']) {
                    'off_sale' => __(':title — снят с продажи', ['title' => Carts::title($line)]),
                    'no_price' => __(':title — без цены', ['title' => Carts::title($line)]),
                    'sold_out' => __(':title — нет в наличии', ['title' => Carts::title($line)]),
                    default => __(':title — в наличии :left шт. из :asked', ['title' => Carts::title($line), 'left' => $line['units'], 'asked' => $line['asked']]),
                };
            }
            $taken = $sale['lines'] === [] ? ($sale['refused'] === [] ? __('Корзина пуста.') : '')
                : __('Из корзины взято: :count шт.', ['count' => array_sum(array_column($sale['lines'], 'quantity'))]);
        }
        $set('cart_taken', $taken);
        $set('cart_missing', implode("\n", $missing));
    }

    /** @return list<Text> what taking the cart said: what was taken, then each thing that was not */
    private static function cartSaid(Get $get): array
    {
        $taken = (string) $get('cart_taken');
        $missing = array_filter(explode("\n", (string) $get('cart_missing')), 'filled');

        return [
            ...($taken === '' ? [] : [Text::make($taken)->color('gray')]),
            ...array_map(fn (string $line): Text => Text::make($line)->color('warning'), array_values($missing)),
        ];
    }

    /** A line nobody has touched: the empty one a form opens with. */
    private static function untouched(mixed $line): bool
    {
        return is_array($line) && blank($line['variant_id'] ?? null) && blank($line['price'] ?? null)
            && blank($line['purchase_price'] ?? null) && blank($line['unit_ids'] ?? null) && in_array((string) ($line['quantity'] ?? '1'), ['', '1'], true);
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

    /**
     * One item's price by the source chosen: the group's price for the configuration where it has one, otherwise the
     * ordinary one. A group's price that is no price - zero - is none (decision of 2026-12-19), as the site reads it.
     */
    private static function priceOf(mixed $variantId, mixed $source): mixed
    {
        if (! is_numeric($variantId)) {
            return null;
        }
        $own = is_numeric($source) ? CustomerGroupPrice::query()->where('customer_group_id', (int) $source)
            ->where('product_variant_id', (int) $variantId)->value('price') : null;

        return ProductVariant::pricedValue($own) ? $own : ProductVariant::query()->whereKey((int) $variantId)->value('price');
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
}
