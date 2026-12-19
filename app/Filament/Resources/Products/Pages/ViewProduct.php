<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\ProductResource;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewProduct extends ViewRecord
{
    protected static string $resource = ProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('openCatalog')->label(__('Открыть на сайте'))->icon('heroicon-o-arrow-top-right-on-square')
                ->url(fn (): string => route('products.show', $this->record), true)
                // Only a page the site shows: one without a price answers «not found» (decision of 2026-12-19).
                ->visible(fn (): bool => $this->record->isShownOnSite()),
            EditAction::make(),
        ];
    }
}
