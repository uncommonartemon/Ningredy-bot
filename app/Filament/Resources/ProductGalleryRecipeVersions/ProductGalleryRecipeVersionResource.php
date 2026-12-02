<?php

namespace App\Filament\Resources\ProductGalleryRecipeVersions;

use App\Filament\Clusters\Search;
use App\Filament\Resources\LocalizedResource as Resource;
use App\Filament\Resources\ProductGalleryRecipeVersions\Pages\ListProductGalleryRecipeVersions;
use App\Filament\Resources\ProductGalleryRecipeVersions\Tables\ProductGalleryRecipeVersionsTable;
use App\Models\ProductGalleryRecipeVersion;
use Filament\Tables\Table;

class ProductGalleryRecipeVersionResource extends Resource
{
    protected static ?string $model = ProductGalleryRecipeVersion::class;

    protected static ?string $navigationLabel = 'Версии рецептов';

    protected static ?string $modelLabel = 'версия рецепта';

    protected static ?string $pluralModelLabel = 'версии рецептов';

    protected static ?string $cluster = Search::class;

    protected static ?int $navigationSort = 3;

    public static function table(Table $table): Table
    {
        return ProductGalleryRecipeVersionsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProductGalleryRecipeVersions::route('/'),
        ];
    }
}
