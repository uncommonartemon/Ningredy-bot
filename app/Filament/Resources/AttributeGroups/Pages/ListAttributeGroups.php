<?php

namespace App\Filament\Resources\AttributeGroups\Pages;

use App\Filament\Concerns\InteractsWithCatalogCleanup;
use App\Filament\Resources\AttributeGroups\AttributeGroupResource;
use App\Filament\Resources\NumberedList as ListRecords;
use Filament\Actions\CreateAction;

class ListAttributeGroups extends ListRecords
{
    use InteractsWithCatalogCleanup;

    protected static string $resource = AttributeGroupResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make(), $this->catalogCleanupAction('attribute_groups')];
    }
}
