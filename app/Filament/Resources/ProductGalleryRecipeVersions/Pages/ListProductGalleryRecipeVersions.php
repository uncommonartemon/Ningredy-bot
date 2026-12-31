<?php

namespace App\Filament\Resources\ProductGalleryRecipeVersions\Pages;

use App\Filament\Resources\NumberedList as ListRecords;
use App\Filament\Resources\ProductGalleryRecipeVersions\ProductGalleryRecipeVersionResource;

class ListProductGalleryRecipeVersions extends ListRecords
{
    protected static string $resource = ProductGalleryRecipeVersionResource::class;
}
