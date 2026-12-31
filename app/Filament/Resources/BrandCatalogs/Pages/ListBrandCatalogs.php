<?php

namespace App\Filament\Resources\BrandCatalogs\Pages;

use App\Filament\Resources\BrandCatalogs\BrandCatalogResource;
use App\Filament\Resources\NumberedList as ListRecords;
use Filament\Actions\CreateAction;

class ListBrandCatalogs extends ListRecords
{
    protected static string $resource = BrandCatalogResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
