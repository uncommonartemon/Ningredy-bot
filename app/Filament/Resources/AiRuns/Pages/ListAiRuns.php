<?php

namespace App\Filament\Resources\AiRuns\Pages;

use App\Filament\Resources\AiRuns\AiRunResource;
use App\Filament\Resources\NumberedList as ListRecords;

class ListAiRuns extends ListRecords
{
    protected static string $resource = AiRunResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
