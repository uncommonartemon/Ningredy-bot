<?php

namespace App\Filament\Resources\ProductGalleryRecipeVersions\Pages;

use App\Filament\Resources\ProductGalleryRecipeVersions\ProductGalleryRecipeVersionResource;
use Filament\Resources\Pages\ListRecords;

class ListProductGalleryRecipeVersions extends ListRecords
{
    protected static string $resource = ProductGalleryRecipeVersionResource::class;

    protected function getHeaderActions(): array
    {
        return ProductGalleryRecipeVersionResource::neighbourActions();
    }
}
