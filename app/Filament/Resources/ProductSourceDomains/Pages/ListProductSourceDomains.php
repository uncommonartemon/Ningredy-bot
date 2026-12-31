<?php

namespace App\Filament\Resources\ProductSourceDomains\Pages;

use App\Filament\Resources\NumberedList as ListRecords;
use App\Filament\Resources\ProductSourceDomains\ProductSourceDomainResource;
use Filament\Actions\CreateAction;

class ListProductSourceDomains extends ListRecords
{
    protected static string $resource = ProductSourceDomainResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
