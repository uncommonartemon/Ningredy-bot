<?php

namespace App\Filament\Resources\TelegramUpdates\Pages;

use App\Filament\Resources\NumberedList as ListRecords;
use App\Filament\Resources\TelegramUpdates\TelegramUpdateResource;

class ListTelegramUpdates extends ListRecords
{
    protected static string $resource = TelegramUpdateResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
