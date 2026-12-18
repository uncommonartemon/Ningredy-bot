<?php

namespace App\Filament\Resources\Products\Tables;

use App\Filament\Resources\Products\ProductResource;
use App\Filament\Schemas\CartAction;
use App\Filament\Schemas\ProductAttentionActions;
use App\Filament\Schemas\ProductCategoryActions;
use App\Filament\Schemas\ProductCommercialAction;
use App\Filament\Schemas\ProductSaleActions;
use App\Filament\Schemas\SaleAction;
use App\Filament\Support\CharacteristicsFilter;
use App\Filament\Support\LocalizedName;
use App\Filament\Support\ProductOptions;
use App\Filament\Support\ProductSearchHint;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Catalog\CatalogMap;
use App\Services\Catalog\ProductSearch;
use App\Services\Products\ProductCondition;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ProductsTable
{
    public static function configure(Table $table): Table
    {
        return $table->modifyQueryUsing(fn ($query) => $query->with(['defaultVariant', 'category.translations', 'brand']))
            ->extraAttributes(['class' => 'products-table-compact'])
            ->reorderableColumns()
            // One search for every place of the admin that looks for a product (ProductSearch): the words in
            // any order, in the name, the model, the brand, the category, a code, an item's serial number
            // or a characteristic. Not in the description (decision of 2026-11-30).
            ->searchable()
            ->searchUsing(fn (Builder $query, string $search): Builder => app(ProductSearch::class)->apply($query, $search))
            ->searchPlaceholder(__('Название, код, серийный номер, характеристика'))
            ->defaultSort('id', 'desc')->columns([
                TextColumn::make('id')->label('#')->sortable()->toggleable(),
                TextColumn::make('title')->label(__('Название'))->sortable()
                    // A product that waits for a decision carries a flag and says for what (decision of 2026-12-12).
                    ->icon(fn (Product $record): ?Heroicon => $record->attention_at === null ? null : Heroicon::Flag)
                    ->iconColor('warning')
                    // Found by something the row does not show - a serial number, a characteristic: the row says by what.
                    ->description(fn (Product $record, HasTable $livewire): ?string => implode(' · ', array_filter([
                        self::waiting($record), ProductSearchHint::for($record, $livewire),
                    ])) ?: null)
                    ->extraCellAttributes(fn (Product $record): array => ['class' => 'products-title-cell'
                        .($record->attention_at === null ? '' : ' products-title-cell-waiting')])
                    ->extraAttributes(fn (Product $record): array => ['title' => $record->title])
                    ->tooltip(fn (Product $record): string => $record->title),
                TextColumn::make('defaultVariant.sku')->label('SKU')->placeholder('—')->copyable()
                    ->extraCellAttributes(['class' => 'products-sku-cell'])
                    ->extraAttributes(fn (Product $record): array => ['title' => $record->defaultVariant?->sku ?? ''])
                    ->tooltip(fn (Product $record): string => implode(' · ', array_filter([
                        $record->defaultVariant?->sku, __('product-table.primary_variant'),
                    ])))->toggleable(),
                TextColumn::make('category.name')->label(__('Категория'))->formatStateUsing(LocalizedName::ofRelation('category'))->sortable()->toggleable(),
                TextColumn::make('defaultVariant.price')->label(__('Цена'))->numeric(decimalPlaces: 2)
                    ->suffix(fn (Product $record): string => filled($record->defaultVariant?->currency) ? ' '.$record->defaultVariant->currency : '')
                    ->tooltip(__('product-table.primary_variant'))->placeholder('—')->alignEnd()
                    // Sorted by the price the row shows, the main configuration's (decision of 2026-12-12); a product
                    // without a price is last either way - it has no place among the prices.
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        $price = ProductVariant::query()->select('price')->whereColumn('product_variants.product_id', 'products.id')
                            ->where('is_default', true)->limit(1);

                        return $query->orderByRaw('('.$price->toSql().') is null', $price->getBindings())->orderBy($price, $direction);
                    })->toggleable(),
                TextColumn::make('visibility')->label(__('product-table.visibility'))->badge()
                    ->state(fn (Product $record): string => $record->status === 'published'
                        ? ($record->is_active ? 'visible' : 'hidden') : $record->status)
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'visible' => __('product-table.visible'), 'hidden' => __('product-table.hidden'),
                        default => ProductOptions::statuses()[$state] ?? __('Черновик'),
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'visible' => 'success', 'draft' => 'warning', default => 'gray',
                    })
                    // Sorted as the badge reads: on the site, hidden from it, then the cards not published, by their state.
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query
                        ->orderByRaw("case when products.status = 'published' and products.is_active = 1 then 0 when products.status = 'published' then 1 else 2 end "
                            .($direction === 'desc' ? 'desc' : 'asc'))
                        ->orderBy('products.status', $direction))->toggleable(),
                // Units on hand across all of the product's offers (operator, 2026-11-08).
                TextColumn::make('variants_sum_quantity')->label(__('На складе, шт.'))->sum('variants', 'quantity')
                    ->numeric()->placeholder('—')->alignEnd()->sortable()->toggleable(),
                TextColumn::make('brand.name')->label(__('Бренд'))->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('model')->label(__('Модель'))->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('product_type')->label(__('Тип'))->badge()
                    ->formatStateUsing(fn (string $state): string => ProductOptions::types()[$state] ?? __('Другая техника'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('variants_count')->label(__('Варианты'))->counts('variants')->badge()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')->label(__('Статус'))->badge()
                    ->formatStateUsing(fn (string $state): string => ProductOptions::statuses()[$state] ?? __('Черновик'))
                    ->color(fn (string $state): string => match ($state) {
                        'published' => 'success', 'archived' => 'gray', default => 'warning',
                    })->toggleable(isToggledHiddenByDefault: true),
                ToggleColumn::make('is_active')->label(__('product-table.show_on_site'))->sortable()->toggleable(isToggledHiddenByDefault: true),
                ToggleColumn::make('is_featured')->label(__('Рекомендуемый'))->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('slug')->label('Slug')->copyable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('canonical_key')->label(__('Ключ дедупликации'))->copyable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('confidence')->label(__('Увер. AI'))->numeric(decimalPlaces: 2)->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('sort_order')->label(__('Порядок'))->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('published_at')->label(__('Публикация'))->dateTime('d.m.Y H:i')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label(__('Создан'))->dateTime('d.m.Y H:i')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')->label(__('Изменён'))->since()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            // What the product is, in the order the storefront filters it: category, brand, condition, price,
            // then the category's characteristics. Where the product stands - on the site, off sale, out of
            // stock - is the tabs above, not a second set of switches here (decision of 2026-12-02).
            ->filters([
                SelectFilter::make('category_id')->label(__('Категория'))
                    ->options(fn (): array => self::categories())
                    // A category lists the kinds under it too, as on the storefront: «Комплектующие» shows the SSDs.
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null) ? $query
                        : $query->whereIn('category_id', Category::treeIdsBySlug((string) Category::query()->whereKey($data['value'])->value('slug'))))
                    // The characteristics below depend on it: another category, other fields, nothing left chosen.
                    // They are emptied field by field: a bare empty array reaches the browser as a list, and a
                    // list loses whatever is chosen in those fields next (CharacteristicsFilter::blank()).
                    ->modifyFormFieldUsing(fn (Select $field): Select => $field->live()
                        ->afterStateUpdated(fn (Set $set) => $set('../characteristics', CharacteristicsFilter::blank()))),
                SelectFilter::make('brand_id')->label(__('Бренд'))->relationship('brand', 'name')->searchable()->preload(),
                SelectFilter::make('condition')->label(__('Состояние'))->options(fn (): array => ProductCondition::options())
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null) ? $query
                        : $query->whereHas('variants', fn (Builder $variant): Builder => $variant->where('condition', $data['value']))),
                Filter::make('price')->columns(2)
                    ->schema([
                        TextInput::make('from')->label(__('Цена от'))->numeric()->minValue(0),
                        TextInput::make('until')->label(__('Цена до'))->numeric()->minValue(0),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => self::priced($data) === [] ? $query
                        : $query->whereHas('variants', fn (Builder $variant): Builder => $variant
                            ->when(isset(self::priced($data)['from']), fn (Builder $price): Builder => $price->where('price', '>=', self::priced($data)['from']))
                            ->when(isset(self::priced($data)['until']), fn (Builder $price): Builder => $price->where('price', '<=', self::priced($data)['until']))))
                    ->indicateUsing(fn (array $data): array => array_values(array_filter([
                        isset(self::priced($data)['from']) ? Indicator::make(__('Цена от').' '.self::priced($data)['from'])->removeField('from') : null,
                        isset(self::priced($data)['until']) ? Indicator::make(__('Цена до').' '.self::priced($data)['until'])->removeField('until') : null,
                    ]))),
                Filter::make('unpriced')->label(__('Без цены'))->toggle()
                    // Asked only when switched on: a filter whose state is not kept counts as on for Filament.
                    ->query(fn (Builder $query, array $data): Builder => ($data['isActive'] ?? false) !== true ? $query
                        : $query->whereDoesntHave('variants', fn (Builder $variant): Builder => $variant->whereNotNull('price'))),
                CharacteristicsFilter::make(),
            ])
            // A block above the list, folded away when not needed: a category brings a dozen characteristic
            // fields, too many for the small filters menu.
            ->filtersLayout(FiltersLayout::AboveContentCollapsible)->filtersFormColumns(['default' => 1, 'md' => 2, 'xl' => 4])->recordActions([ActionGroup::make([
                ProductCommercialAction::make(), SaleAction::forProduct(), ViewAction::make(), EditAction::make(),
                // Two different ways out (operator, 2026-11-11): to sleep and back, or deleted for good.
                // A reminder for oneself (decision of 2026-12-12): the product waits for a decision, and says for what.
                ProductAttentionActions::mark(), ProductAttentionActions::clear(),
                ProductSaleActions::takeOff(), ProductCommercialAction::putBackOnSale(),
                ProductSaleActions::delete(DeleteAction::make()),
            ])])
            // A sale of what is ticked stands by itself (decision of 2026-12-06): it is what a selection is most often made for.
            // A cart to send (decision of 2026-12-17) is put together from a selection too, in the same menu.
            ->toolbarActions([SaleAction::bulk(), ProductSaleActions::bulk([CartAction::bulk(), ...ProductAttentionActions::bulk()]), ProductCategoryActions::bulkMove()])
            ->recordUrl(fn ($record): string => ProductResource::getUrl('edit', ['record' => $record]));
    }

    /** «Ждёт решения с 12.12.2026: по системе 4 шт., нашёл 2» - under the name of a product that waits. */
    private static function waiting(Product $product): ?string
    {
        return $product->attention_at === null ? null
            : ProductAttentionActions::since($product).(filled($product->attention_note) ? ': '.$product->attention_note : '');
    }

    /**
     * The categories as the catalog's map shows them: each with its path («Комплектующие › SSD-накопители»),
     * in the map's order and the interface language. A category the map does not hold - one switched
     * off - still has products to find, so it follows by its name.
     *
     * @return array<int, string>
     */
    public static function categories(): array
    {
        $mapped = app(CatalogMap::class)->options();

        return $mapped + array_diff_key(LocalizedName::options(Category::query()->orderBy('sort_order')->orderBy('id')), $mapped);
    }

    /**
     * The edges of the price filter that were really given: numbers that are not negative.
     *
     * @return array{from?: float, until?: float}
     */
    public static function priced(mixed $data): array
    {
        $edges = [];
        foreach (['from', 'until'] as $edge) {
            $value = is_array($data) ? ($data[$edge] ?? null) : null;
            if (is_numeric($value) && (float) $value >= 0) {
                $edges[$edge] = (float) $value;
            }
        }

        return $edges;
    }
}
