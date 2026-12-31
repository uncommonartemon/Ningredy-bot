<?php

namespace App\Filament\Resources\ProductGalleryRecipes\Pages;

use App\Filament\Resources\NumberedList as ListRecords;
use App\Filament\Resources\ProductGalleryRecipes\ProductGalleryRecipeResource;

class ListProductGalleryRecipes extends ListRecords
{
    protected static string $resource = ProductGalleryRecipeResource::class;
}
