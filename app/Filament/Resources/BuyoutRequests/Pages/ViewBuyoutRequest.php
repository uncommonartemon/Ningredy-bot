<?php

namespace App\Filament\Resources\BuyoutRequests\Pages;

use App\Filament\Resources\BuyoutRequests\BuyoutRequestResource;
use Filament\Resources\Pages\ViewRecord;

class ViewBuyoutRequest extends ViewRecord
{
    protected static string $resource = BuyoutRequestResource::class;

    public function getTitle(): string
    {
        return __('Заявка :number', ['number' => $this->getRecord()->number]);
    }

    protected function getHeaderActions(): array
    {
        return BuyoutRequestResource::answers();
    }
}
