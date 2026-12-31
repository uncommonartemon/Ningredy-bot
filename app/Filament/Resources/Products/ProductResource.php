<?php

namespace App\Filament\Resources\Products;

use App\Filament\Resources\LocalizedResource as Resource;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\Pages\ViewProduct;
use App\Filament\Resources\Products\RelationManagers\MediaRelationManager;
use App\Filament\Resources\Products\Schemas\ProductForm;
use App\Filament\Resources\Products\Schemas\ProductInfolist;
use App\Filament\Resources\Products\Tables\ProductsTable;
use App\Filament\Support\LocalizedName;
use App\Models\Product;
use App\Services\Catalog\ProductSearch;
use BackedEnum;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Number;

class ProductResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static ?string $navigationLabel = 'Товары';

    protected static ?string $modelLabel = 'товар';

    protected static ?string $pluralModelLabel = 'товары';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'title';

    protected static ?int $globalSearchSort = 1;

    /** What was last typed into the search above the page: the results say what they were found by. */
    private static string $searched = '';

    /** The name stands for «a product can be searched for»; the words are looked for by ProductSearch. */
    public static function getGloballySearchableAttributes(): array
    {
        return ['title'];
    }

    /** The same search as the list of products has: one definition, the same products for the same words. */
    protected static function applyGlobalSearchAttributeConstraints(Builder $query, string $search): void
    {
        self::$searched = $search;
        app(ProductSearch::class)->apply($query, $search);
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return parent::getGlobalSearchEloquentQuery()->with(['brand', 'category.translations', 'variants']);
    }

    /** What is on sale first, then the newest; ordered after the search, so the product whose number was typed stands before all. */
    public static function modifyGlobalSearchQuery(Builder $query, string $search): void
    {
        $query->orderByDesc('is_active')->orderByDesc('id');
    }

    /**
     * What the product is, beside its name: its category, code, price and stock, and what the
     * words found it by when that is none of these.
     *
     * @return array<string, string>
     */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        $variant = $record->variants->firstWhere('is_default', true) ?? $record->variants->first();
        $found = app(ProductSearch::class)->reasons(new Collection([$record]), self::$searched)[$record->getKey()] ?? null;

        return array_filter([
            __('Номер') => '№'.$record->getKey(),
            __('Категория') => LocalizedName::of($record->category),
            'SKU' => $variant?->sku,
            __('Цена') => $variant?->price === null ? null
                : Number::format((float) $variant->price, 2, locale: app()->getLocale()).' '.$variant->currency,
            __('На складе, шт.') => (string) $record->variants->sum('quantity'),
            __('Найден по') => $found,
        ], fn (?string $detail): bool => filled($detail));
    }

    /** How many products wait for a decision: the reminder is seen from any page of the admin (decision of 2026-12-12). */
    public static function getNavigationBadge(): ?string
    {
        $waiting = Product::query()->awaitingDecision()->count();

        return $waiting > 0 ? (string) $waiting : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return __('Ждут решения');
    }

    public static function form(Schema $schema): Schema
    {
        return ProductForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return ProductInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ProductsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            MediaRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProducts::route('/'),
            'create' => CreateProduct::route('/create'),
            'view' => ViewProduct::route('/{record}'),
            'edit' => EditProduct::route('/{record}/edit'),
        ];
    }
}
