<?php

namespace App\Filament\Resources\Products\Schemas;

use App\Exceptions\CodeHeldByAnotherProductException;
use App\Filament\Resources\Brands\Schemas\BrandForm;
use App\Filament\Resources\Sales\SaleResource;
use App\Filament\Resources\StockUnits\StockUnitResource;
use App\Filament\Schemas\OfferAction;
use App\Filament\Schemas\ProductAttentionActions;
use App\Filament\Schemas\ProductAttributeFields;
use App\Filament\Schemas\ProductPhotoUpload;
use App\Filament\Schemas\ProductTranslations;
use App\Filament\Schemas\PurchaseAction;
use App\Filament\Schemas\RelatedCatalogForms;
use App\Filament\Schemas\SaleAction;
use App\Filament\Schemas\WriteOffAction;
use App\Filament\Support\LocalizedName;
use App\Filament\Support\ProductFilter;
use App\Filament\Support\ProductOptions;
use App\Filament\Support\ProductVariantFormState;
use App\Filament\Support\StockUnitRows;
use App\Filament\Support\SupplierSelect;
use App\Models\Brand;
use App\Models\Category;
use App\Models\CustomerGroup;
use App\Models\CustomerGroupPrice;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockUnit;
use App\Services\Catalog\StockUnits;
use App\Services\Catalog\TitleComposer;
use App\Services\Products\CatalogEditRevision;
use App\Services\Products\ManualProductAttributes;
use App\Services\Products\ProductCondition;
use App\Services\Products\ProductSourceTypes;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ProductForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->dense()->columns(1)->components([
            // A product that waits for a decision says so first, with what is to be decided (decision of 2026-12-12).
            ProductAttentionActions::plate(),
            Grid::make(['default' => 1, 'lg' => 3])
                ->extraAttributes(fn ($livewire): array => method_exists($livewire, 'pollProductAi')
                    && in_array($livewire->productAiStatus, ['queued', 'running'], true)
                    ? ['wire:poll.3s' => 'pollProductAi'] : [])
                ->schema([
                    Section::make(__('Товар'))->schema([
                        TextInput::make('title')->label(__('Название'))->required()->maxLength(255)->columnSpanFull()
                            // The title from the category's template (decision of 2026-11-13), from what is saved.
                            ->hintAction(Action::make('composeTitle')->label(__('Собрать по шаблону'))->icon('heroicon-o-sparkles')
                                ->visible(fn (?Product $record): bool => $record !== null && filled($record->category?->standardSource('title')?->title_parts))
                                ->action(function (Set $set, Product $record): void {
                                    $title = app(TitleComposer::class)->forProduct($record);
                                    if ($title === null) {
                                        Notification::make()->warning()->title(__('Не собралось: у товара нет ни производителя, ни модели, ни кода.'))->send();

                                        return;
                                    }
                                    $set('title', $title);
                                    Notification::make()->success()->title(__('Название собрано. Нажмите «Сохранить», чтобы оставить его.'))->send();
                                })),
                        Select::make('category_id')->label(__('Категория'))->relationship('category', 'name')
                            ->options(fn ($livewire): array => LocalizedName::options(Category::query()->orderBy('sort_order')->orderBy('id')) + (method_exists($livewire, 'getProductAiOptions') ? $livewire->getProductAiOptions('category') : []))
                            ->getOptionLabelUsing(fn ($value, $livewire): ?string => (method_exists($livewire, 'getProductAiOptions') ? ($livewire->getProductAiOptions('category')[$value] ?? null) : null) ?? LocalizedName::of(Category::find($value)))
                            ->searchable()->preload()->required()->live()->createOptionForm(RelatedCatalogForms::category())
                            ->createOptionUsing(fn (array $data): int => RelatedCatalogForms::createCategory($data))
                            ->afterStateUpdated(function (Get $get, Set $set, $state): void {
                                $category = Category::find($state);
                                if ($category?->product_type_affinity) {
                                    $set('product_type', $category->product_type_affinity);
                                }
                                $form = app(ManualProductAttributes::class)->applyCategory(
                                    ['attributes' => $get('attributes') ?? [], 'variants' => $get('variants') ?? []], $state);
                                $set('attributes', $form['attributes']);
                                $set('variants', $form['variants']);
                            }),
                        Select::make('brand_id')->label(__('Бренд'))->relationship('brand', 'name')->searchable()->preload()
                            ->options(fn ($livewire): array => Brand::query()->orderBy('name')->pluck('name', 'id')->all() + (method_exists($livewire, 'getProductAiOptions') ? $livewire->getProductAiOptions('brand') : []))
                            ->getOptionLabelUsing(fn ($value, $livewire): ?string => (method_exists($livewire, 'getProductAiOptions') ? ($livewire->getProductAiOptions('brand')[$value] ?? null) : null) ?? Brand::find($value)?->name)
                            ->createOptionForm([
                                TextInput::make('name')->label(__('Название'))->required()->maxLength(255)->unique(table: Brand::class, column: 'name')
                                    ->rules([fn (): Closure => BrandForm::notAnotherBrand()]),
                                TextInput::make('country')->label(__('Страна'))->maxLength(255),
                            ]),
                        TextInput::make('model')->label(__('Модель'))->maxLength(255),
                        Hidden::make('product_type')->default('other')
                            ->dehydrateStateUsing(function (Get $get, ?string $state): string {
                                $affinity = Category::query()->whereKey($get('category_id'))->value('product_type_affinity');

                                return array_key_exists($affinity ?? '', ProductOptions::types())
                                    ? $affinity
                                    : (array_key_exists($state ?? '', ProductOptions::types()) ? $state : 'other');
                            }),
                    ])->compact()->gridContainer()->columns(['default' => 1, '@md' => 2, '@xl' => 3])
                        ->columnSpan(['default' => 1, 'lg' => 2]),
                    Section::make(__('Публикация'))
                        // The switch below says what the shop sells; a product on sale without a price or without units is
                        // still not on the site (decisions of 2026-12-19 and 2026-12-23), and the section says so, as the
                        // list's badge does. One whose configuration with a price is switched off has its price: the cure
                        // is switching it on.
                        ->description(fn (?Product $record): ?string => match ($record?->exists ? $record->notShownReason() : null) {
                            // Without units the cure alone does not show it (decision of 2026-12-23): both are named.
                            Product::NO_PRICE => $record->cureShowsIt(Product::NO_PRICE)
                                ? __('Не на сайте: нет цены. Укажите цену конфигурации, и товар появится на сайте.')
                                : __('Не на сайте: нет ни цены, ни наличия. Укажите цену конфигурации, и товар появится на сайте, когда будет в наличии.'),
                            Product::PRICED_VARIANT_INACTIVE => $record->cureShowsIt(Product::PRICED_VARIANT_INACTIVE)
                                ? __('Не на сайте: конфигурация с ценой выключена. Включите её («Активен» в дополнительных данных конфигурации), и товар появится на сайте.')
                                : __('Не на сайте: конфигурация с ценой выключена и не в наличии. Включите её («Активен» в дополнительных данных конфигурации), и товар появится на сайте, когда она будет в наличии.'),
                            // With units there no arrival is waited for: they are where nothing is sold from.
                            Product::SOLD_OUT => $record->hasUnits()
                                ? __('Не на сайте: штуки есть, но их конфигурация без цены, выключена или в ней выбрано «Нет». Исправьте это, и товар вернётся на сайт.')
                                : __('Не на сайте: нет в наличии. Товар вернётся на сайт сам, когда придут штуки.'),
                            default => null,
                        })
                        ->schema([
                            Select::make('status')->label(__('Статус'))->options(ProductOptions::statuses())->default('published')->required(),
                            Toggle::make('is_active')->label(__('Показывать в каталоге'))->default(true),
                            Toggle::make('show_sold_out')->label(__('Показывать и без наличия'))
                                ->helperText(__('Товар без штук сам уходит с сайта и возвращается, когда они приходят. Включайте только для редкого исключения.')),
                            Toggle::make('is_featured')->label(__('Рекомендуемый')),
                        ])->compact(),
                    // The product's characteristics directly above its configurations (decision of 2026-12-13).
                    Section::make(__('Характеристики и конфигурации'))
                        ->contained(false)->schema([ProductAttributeFields::forProduct(), self::variants()])->columnSpanFull(),
                    Section::make(__('Описание'))
                        ->compact()->columnSpan(['default' => 1, 'lg' => 2])
                        ->schema([Textarea::make('description')->label(__('Описание'))->hiddenLabel()->rows(3)->autosize()->columnSpanFull()]),
                    Group::make([
                        Section::make(__('Фотографии'))->compact()->collapsed()
                            ->schema([ProductPhotoUpload::multiple()->dehydrated(false)]),
                        Section::make(__('Переводы'))->compact()->schema([ProductTranslations::make()])->collapsed(),
                        Section::make(__('Дополнительно'))->schema([
                            DateTimePicker::make('published_at')->label(__('Дата публикации')),
                            TextInput::make('sort_order')->label(__('Порядок'))->integer()->minValue(0)->default(0),
                        ])->compact()->collapsed(),
                    ])->columnSpan(1),
                ]),
            Section::make(__('Источники'))->schema([
                Repeater::make('sources')->relationship()->label(__('Источники данных'))->hiddenLabel()
                    ->table([
                        TableColumn::make(__('Название'))->width('30%'),
                        TableColumn::make('URL'),
                        TableColumn::make(__('Тип'))->width('8rem'),
                    ])->compact()->schema([
                        TextInput::make('title')->label(__('Название'))->required()->maxLength(500),
                        TextInput::make('url')->label('URL')->url()->required(),
                        Select::make('source_type')->label(__('Тип'))->options(ProductSourceTypes::options())->default('web'),
                    ])->mutateRelationshipDataBeforeCreateUsing(fn (array $data): array => self::sourceData($data))
                    ->mutateRelationshipDataBeforeSaveUsing(fn (array $data): array => self::sourceData($data))
                    ->defaultItems(0)
                    ->addActionLabel(__('Добавить источник'))->columnSpanFull(),
            ])->compact()->columnSpanFull()->collapsed(),
        ]);
    }

    private static function variants(): Repeater
    {
        // The main configuration first, then the others in the order they were made (decision of 2026-12-14): a
        // variant made for some of the items no longer lands above the main one by an accident of the index.
        return Repeater::make('variants')->relationship(modifyQueryUsing: fn (Builder $query): Builder => $query->orderByDesc('is_default')->orderBy('id'))
            ->label(__('Конфигурации'))->hiddenLabel()
            ->schema([
                ProductAttributeFields::make(),
                Group::make([
                    // The block is named by its condition and price (`ProductVariantFormState::label()`): the name follows them.
                    Select::make('condition')->label(__('Состояние'))->options(ProductCondition::options())
                        ->default('new')->required()->live(),
                    // Said where the price is typed, while there is none (decision of 2026-12-19).
                    TextInput::make('price')->label(__('Цена'))->numeric()->minValue(0)->live(onBlur: true)
                        ->helperText(fn (Get $get): ?string => ProductVariant::pricedValue($get('price')) ? null
                            : __('Без цены конфигурация не предлагается на сайте, а товар без единой цены не показывается.')),
                    TextInput::make('currency')->label(__('Валюта'))->default('CZK')->length(3)->live(onBlur: true),
                    // The word follows the items by itself (decision of 2026-12-12); a hint, not a paragraph, in a dense row.
                    Select::make('stock_status')->label(__('Наличие'))->options(ProductOptions::stockStatuses())->default('in_stock')->required()
                        ->hintIcon('heroicon-o-question-mark-circle', tooltip: __('Следует за штуками: ушла последняя — «Нет», пришли — «В наличии». «Предзаказ» и «Уточнить» ставятся вручную.')),
                    TextInput::make('quantity')->label(__('Количество'))->integer()->minValue(0)->default(1)->required()
                        ->live(onBlur: true)
                        ->afterStateUpdated(fn (Get $get, Set $set, mixed $state) => $set('stock_units',
                            StockUnitRows::resize($get('stock_units') ?? [], (int) $state, is_numeric($get('id')) ? (int) $get('id') : null))),
                    Toggle::make('is_default')->label(__('Основной вариант'))->fixIndistinctState()
                        ->default(fn (Get $get): bool => count($get('../../variants') ?? []) <= 1),
                ])->columns(['default' => 1, 'sm' => 2, 'xl' => 3])->columnSpanFull(),
                ...self::groupPrices(),
                self::stockUnits(),
                Section::make(__('Дополнительные данные конфигурации'))->schema([
                    TextInput::make('name')->label(__('Название конфигурации'))->maxLength(255)->live(onBlur: true)
                        ->placeholder(__('Например: 16 GB / 512 GB'))->columnSpanFull(),
                    TextInput::make('sku')->label('SKU')->maxLength(255)
                        ->rules(fn (Get $get): array => [self::codeOfThisProduct($get, 'sku')]),
                    TextInput::make('mpn')->label('MPN')->maxLength(255),
                    TextInput::make('gtin')->label('GTIN')->maxLength(255)
                        ->rules(fn (Get $get): array => [self::codeOfThisProduct($get, 'gtin')]),
                    TextInput::make('color')->label(__('Цвет'))->maxLength(255),
                    TextInput::make('compare_at_price')->label(__('Старая цена'))->numeric()->minValue(0),
                    TextInput::make('warranty_months')->label(__('Гарантия, месяцев'))->integer()->minValue(0),

                    Toggle::make('is_active')->label(__('Активен'))->default(true),
                ])->compact()->columns(['default' => 1, 'md' => 3])->collapsed()->columnSpanFull(),
                Section::make(__('Переводы конфигурации'))->compact()->schema([ProductTranslations::make(configuration: true)])->collapsed(),
            ])->defaultItems(1)->columns(1)
            // The prices for groups are rows of their own; the form shows them as fields of the configuration. A row whose
            // price is no price (zero, decision of 2026-12-19) is none: the field is empty, as the group sees the ordinary price.
            ->mutateRelationshipDataBeforeFillUsing(fn (array $data): array => [...$data, 'group_prices' => isset($data['id'])
                ? CustomerGroupPrice::query()->where('product_variant_id', $data['id'])->pluck('price', 'customer_group_id')
                    ->filter(fn (mixed $price): bool => ProductVariant::pricedValue($price))
                    ->map(fn (mixed $price): string => rtrim(rtrim((string) $price, '0'), '.'))->all()
                : [],
                // A row per unit in stock, as many as the quantity.
                'stock_units' => StockUnitRows::resize(isset($data['id']) ? StockUnitRows::of((int) $data['id']) : [], (int) ($data['quantity'] ?? 0))])
            ->minItems(fn (string $operation): int => $operation === 'create' ? 1 : 0)
            // The last configuration has no bin. The condition stands on the button, not on `deletable()`: a save asks
            // `deletable()` too, of the rows left after the removal, and would keep the removed one (update of 2026-12-30).
            ->deleteAction(fn (Action $action): Action => $action
                ->visible(fn (Repeater $component): bool => count($component->getRawState() ?? []) > 1))
            ->afterStateHydrated(fn (Repeater $component) => $component->rawState(ProductVariantFormState::ensureDefault($component->getRawState() ?? [])))
            ->afterStateUpdated(fn (Repeater $component) => $component->rawState(ProductVariantFormState::ensureDefault($component->getRawState() ?? [])))
            // A configuration in stock is sold from its own block too (decision of 2026-12-08); items that came are
            // written there in one step, and so are items that left without a sale (decisions of 2026-12-12).
            ->extraItemActions([self::followingStock(SaleAction::forVariant()), self::followingStock(PurchaseAction::forVariant()),
                self::followingStock(WriteOffAction::forVariant())])
            ->cloneable()
            ->cloneAction(fn (Action $action): Action => $action->label(__('catalog-form.copy_variant'))
                ->tooltip(__('catalog-form.copy_variant_help'))
                ->action(function (array $arguments, Repeater $component): void {
                    $items = $component->getRawState();
                    $items[$component->generateUuid()] = ProductVariantFormState::copy($items[$arguments['item']]);
                    $component->rawState($items);
                    $component->collapsed(false, shouldMakeComponentCollapsible: false);
                    $component->callAfterStateUpdated();
                }))
            ->itemLabel(fn (array $state): string => ProductVariantFormState::label($state))
            ->addActionLabel(__('Добавить конфигурацию'))->collapsible()->columnSpanFull();
    }

    /**
     * A price field for every group of customers (operator, 2026-11-11): as many prices as
     * there are groups; one left empty means the group sees the ordinary price. Live, a field
     * tells the form when it is left - for a window whose line says what a typed price will do.
     *
     * @return list<Fieldset>
     */
    public static function groupPrices(bool $live = false): array
    {
        $fields = self::groupPriceFields($live);

        return $fields === [] ? [] : [Fieldset::make(__('Цены для групп клиентов'))->schema($fields)
            ->columns(['default' => 1, 'sm' => 2, 'xl' => 3])->columnSpanFull()];
    }

    /**
     * The fields themselves, `group_prices.{id}`: a configuration's block and the window that moves its items into
     * another offer ask for a group's price alike.
     *
     * @return list<TextInput>
     */
    private static function groupPriceFields(bool $live): array
    {
        return CustomerGroup::query()->orderBy('sort_order')->orderBy('id')->get()
            ->map(fn (CustomerGroup $group): TextInput => TextInput::make("group_prices.{$group->id}")
                ->label($group->name.($group->is_active ? '' : ' · '.__('выключена')))
                ->numeric()->minValue(0)->placeholder(__('Как обычная цена'))
                ->when($live, fn (TextInput $field): TextInput => $field->live(onBlur: true)))->all();
    }

    /**
     * A row per physical item in stock (operator, 2026-11-11: three near-identical used drives
     * are three units, each with a number of its own). The rows follow the quantity, and
     * removing a row lowers it.
     */
    private static function stockUnits(): Section
    {
        // No count in the heading: after «Добавить единицу» only the table is drawn again, and a number here went stale.
        return Section::make(__('Единицы на складе'))
            // Short on purpose (decision of 2026-12-12): what the rows are, the three things that happen to an item,
            // and the one trap - a quantity lowered by hand is a sale.
            ->description(__('Каждая штука в наличии — строка со своим номером; на сайте этого не видно. Пришли штуки — «Новая закупка», ушли — «Продать» или «Списать»: кнопки вверху блока и в строке штуки. Сниженное количество записывает штуки проданными по текущей цене, без покупателя.'))
            ->schema([
                Repeater::make('stock_units')->hiddenLabel()
                    ->table([
                        // The supplier's cell holds a name, a cross, an arrow and the button of a new supplier: left to
                        // share what remains, it shrank to one letter in a line. The serial number and the note share the rest.
                        TableColumn::make(__('Номер'))->width('7.5rem'),
                        TableColumn::make(__('Серийный номер')),
                        TableColumn::make(__('Цена закупки'))->width('8rem'),
                        TableColumn::make(__('Дата закупки'))->width('10rem'),
                        TableColumn::make(__('Поставщик'))->width('14rem'),
                        TableColumn::make(__('Заметка')),
                    ])
                    ->schema([
                        Hidden::make('id'),
                        // The number is there the moment the row is: «Добавить единицу» takes the next one.
                        TextInput::make('code')->hiddenLabel()->disabled()->dehydrated()
                            ->default(fn (): string => app(StockUnits::class)->nextCode())->placeholder(__('новая')),
                        TextInput::make('serial_number')->hiddenLabel()->maxLength(255),
                        TextInput::make('purchase_price')->hiddenLabel()->numeric()->minValue(0),
                        DatePicker::make('purchased_at')->hiddenLabel()->maxDate(now()),
                        SupplierSelect::make()->hiddenLabel(),
                        TextInput::make('note')->hiddenLabel()->maxLength(2000),
                    ])
                    // A saved item leaves by a sale from its own row, in place of the bin (decision of 2026-12-08), or
                    // by a write-off beside it (decision of 2026-12-12); the bin stays only for a row not saved yet,
                    // which is not an item of the shop.
                    ->extraItemActions([self::followingStock(SaleAction::forUnit()), self::followingStock(WriteOffAction::forUnit())])
                    ->deleteAction(fn (Action $action): Action => $action
                        ->visible(fn (array $arguments, Repeater $component): bool => SaleAction::idOfRow($arguments, $component) === null))
                    ->compact()->addActionLabel(__('Добавить единицу'))->reorderable(false)->defaultItems(0)
                    // A new configuration opens with one item in stock, and that item has its row at once: the
                    // serial number, the purchase price and the supplier are written where the product is
                    // created (decision of 2026-11-30; the table used to open empty beside a quantity of one).
                    ->default(fn (): array => StockUnitRows::resize([], 1))
                    // A row added is an item that came in, a row taken away is that item out of the stock:
                    // the quantity follows either way.
                    ->afterStateUpdated(fn (Set $set, ?array $state) => $set('quantity', count($state ?? [])))
                    ->belowContent(fn (Get $get): array => self::gone($get('id'))),
            ])
            // One purchase for many items at once (decision of 2026-12-12): a price typed once, not into every row.
            // The section is named by itself, not by its heading: the button is found whatever the language.
            ->key('stockUnitsSection', isInheritable: false)
            // Items of the block sold otherwise - another condition, another price - get an offer of their own
            // (decision of 2026-12-13), beside the purchase that so often is the reason.
            ->headerActions([self::followingStock(PurchaseAction::forRows()), self::followingStock(OfferAction::forRows())])
            // Open by default: the table is what one looks for under the quantity (decision of 2026-11-11).
            // Always there, even with nothing in stock: this is where an item is added (decision of 2026-11-11).
            ->compact()->collapsible()->columnSpanFull();
    }

    /**
     * Where the configuration's items that are no longer in stock went (decision of 2026-12-12). The table above has
     * a row only for an item in stock: an item sold left the page without a trace, and neither its sale nor its
     * purchase price could be found from here. The line says how many were sold and written off; the sold ones open
     * as the product's sales, the written-off ones as its items in the stock's list - in another tab, so the form
     * stays as it is.
     *
     * @return list<Text|Action>
     */
    private static function gone(mixed $variantId): array
    {
        if (! is_numeric($variantId)) {
            return [];
        }
        $gone = StockUnit::query()->where('product_variant_id', $variantId)->where('status', '!=', StockUnit::IN_STOCK)
            ->toBase()->selectRaw('status, count(*) as units')->groupBy('status')->pluck('units', 'status');
        $productId = $gone->isEmpty() ? null : ProductVariant::query()->whereKey($variantId)->value('product_id');
        if ($productId === null) {
            return [];
        }
        $product = ProductFilter::of((int) $productId);
        $count = fn (string $status): int => (int) $gone->get($status, 0);
        $link = fn (string $name, string $status, string $label, string $url): array => $count($status) === 0 ? []
            : [Action::make($name)->label($label)->link()->url($url)->openUrlInNewTab()];

        return [
            Text::make(__('Ушли из наличия:'))->color('gray'),
            ...$link('soldUnits', StockUnit::SOLD, __('продано :count шт.', ['count' => $count(StockUnit::SOLD)]), SaleResource::getUrl('index', $product)),
            ...$link('writtenOffUnits', StockUnit::WRITTEN_OFF, __('списано :count шт.', ['count' => $count(StockUnit::WRITTEN_OFF)]),
                StockUnitResource::getUrl('index', ['tab' => StockUnit::WRITTEN_OFF, ...$product])),
        ];
    }

    /**
     * An action started on the product page that changes the stock past the open form - a sale from the page's
     * header, a configuration's block or an item's row, a purchase, a write-off. Afterwards the rows of saved items
     * are what the books say again (`StockUnitRows::following()`), and when the form was current before the action,
     * the page's revision takes the action in. Saving the form later neither fails nor undoes the action.
     *
     * Before the action's window opens, what the open form says about the items in stock is written (decision of
     * 2026-12-12): a purchase price typed into the rows and not saved yet went with the rows of the items sold, and
     * the sale had no purchase price and no profit. The window then names each item as the rows do.
     */
    public static function followingStock(Action $action): Action
    {
        $formWasCurrent = false;
        $described = false;
        $known = [];
        $said = [];
        $describe = function (HasSchemas $livewire) use (&$described): void {
            if (! $described && $livewire instanceof EditRecord && $livewire->getRecord() instanceof Product && is_array($livewire->data['variants'] ?? null)) {
                app(StockUnits::class)->describe($livewire->getRecord(), self::itemRows($livewire->data['variants']));
                $described = true;
            }
        };

        return $action
            ->beforeFormFilled($describe)
            ->before(function (HasSchemas $livewire) use (&$formWasCurrent, &$known, &$said, $describe): void {
                // An action without a window of its own has not written the rows yet.
                $describe($livewire);
                $formWasCurrent = property_exists($livewire, 'catalogEditRevision') && $livewire instanceof EditRecord
                    && $livewire->catalogEditRevision === app(CatalogEditRevision::class)->fingerprint($livewire->getRecord());
                $product = $livewire instanceof EditRecord && $livewire->getRecord() instanceof Product ? $livewire->getRecord() : null;
                $known = $product === null ? [] : app(StockUnits::class)->inStockOf($product);
                // What the storefront said before: the word follows the items, and the form shows it where it moved.
                $said = $product === null ? [] : $product->variants()->pluck('stock_status', 'id')->all();
            })
            ->after(function (HasSchemas $livewire) use (&$formWasCurrent, &$known, &$said): void {
                if (! $livewire instanceof EditRecord || ! is_array($livewire->data['variants'] ?? null)) {
                    return;
                }
                $livewire->data['variants'] = StockUnitRows::following($livewire->data['variants'], $known, $said);
                if ($formWasCurrent) {
                    $livewire->catalogEditRevision = app(CatalogEditRevision::class)->fingerprint($livewire->getRecord());
                }
            });
    }

    /**
     * The form's rows of saved items, checked as saving the form checks them: what is not a price or a day is said
     * under its own cell, and then nothing is written and the sale form does not open.
     *
     * @param  array<string, mixed>  $variants  the form's configurations
     * @return list<array<string, mixed>>
     */
    private static function itemRows(array $variants): array
    {
        $rows = [];
        $errors = [];
        foreach ($variants as $key => $variant) {
            foreach (is_array($variant) ? (array) ($variant['stock_units'] ?? []) : [] as $row => $item) {
                if (! is_array($item) || ! is_numeric($item['id'] ?? null)) {
                    continue;
                }
                $checked = Validator::make($item, [
                    'serial_number' => ['nullable', 'string', 'max:255'],
                    'purchase_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
                    'purchased_at' => ['nullable', 'date', 'before_or_equal:today'],
                    'note' => ['nullable', 'string', 'max:2000'],
                ], attributes: ['serial_number' => __('Серийный номер'), 'purchase_price' => __('Цена закупки'),
                    'purchased_at' => __('Дата закупки'), 'note' => __('Заметка')]);
                foreach ($checked->errors()->messages() as $field => $messages) {
                    $errors["data.variants.{$key}.stock_units.{$row}.{$field}"] = $messages;
                }
                $rows[] = $item;
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $rows;
    }

    private static function sourceData(array $data): array
    {
        $data['domain'] = parse_url($data['url'], PHP_URL_HOST);

        return $data;
    }

    /**
     * One SKU or EAN in one condition belongs to one product (decision of 2026-12-13): this product's configurations
     * may share it - the same model at another price - and a code another product holds in this condition is named
     * under the field, with that product, before anything is saved.
     */
    private static function codeOfThisProduct(Get $get, string $field): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($get, $field): void {
            $holder = ProductVariant::holderOf($field, $value, $get('condition'), $get('../../id'), $get('id'));
            if ($holder !== null) {
                $fail(CodeHeldByAnotherProductException::describe($field, $holder));
            }
        };
    }
}
