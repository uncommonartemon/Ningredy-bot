<?php

namespace App\Filament\Resources\StockUnits\Pages;

use App\Filament\Pages\Accounting;
use App\Filament\Resources\Purchases\PurchaseResource;
use App\Filament\Resources\StockUnits\StockUnitResource;
use App\Models\StockUnit;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

class ListStockUnits extends ListRecords
{
    protected static string $resource = StockUnitResource::class;

    /** Where a unit is now; the stock is what the page opens on. */
    public function getTabs(): array
    {
        $count = fn (string $status): int => StockUnit::query()->where('status', $status)->count();

        return [
            'in_stock' => Tab::make(__('В наличии'))->badge($count(StockUnit::IN_STOCK))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', StockUnit::IN_STOCK)),
            'sold' => Tab::make(__('Проданы'))->badge($count(StockUnit::SOLD))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', StockUnit::SOLD)),
            'written_off' => Tab::make(__('Списаны'))->badge($count(StockUnit::WRITTEN_OFF))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', StockUnit::WRITTEN_OFF)),
            'all' => Tab::make(__('Все')),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'in_stock';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('purchases')->label(__('Закупки'))->icon(Heroicon::OutlinedClipboardDocumentList)->color('gray')->url(PurchaseResource::getUrl()),
            Action::make('books')->label(__('Учёт'))->icon(Heroicon::OutlinedBanknotes)->color('gray')->url(Accounting::getUrl()),
            StockUnitResource::downloadAction(),
        ];
    }
}
