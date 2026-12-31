<?php

namespace App\Filament\Resources\ProductSourceAttempts\Pages;

use App\Filament\Resources\NumberedList as ListRecords;
use App\Filament\Resources\ProductSourceAttempts\ProductSourceAttemptResource;

class ListProductSourceAttempts extends ListRecords
{
    protected static string $resource = ProductSourceAttemptResource::class;
}
