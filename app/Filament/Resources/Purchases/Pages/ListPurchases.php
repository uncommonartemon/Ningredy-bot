<?php

namespace App\Filament\Resources\Purchases\Pages;

use App\Filament\Resources\NumberedList as ListRecords;
use App\Filament\Resources\Purchases\PurchaseResource;
use App\Filament\Resources\StockUnits\StockUnitResource;
use App\Filament\Schemas\PurchaseAction;
use App\Filament\Support\PutsBackOnSale;
use App\Models\StockUnit;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListPurchases extends ListRecords
{
    use PutsBackOnSale;

    protected static string $resource = PurchaseResource::class;

    public function getSubheading(): ?string
    {
        return __('Каждая штука, которая была в магазине: что, когда, у кого и за сколько куплена и где она сейчас. Сама запись отсюда не пропадает.');
    }

    /** The whole history is what the page opens on; an item is either still here or gone. */
    public function getTabs(): array
    {
        return [
            'all' => Tab::make(__('Все'))->badge(StockUnit::query()->count()),
            'in_stock' => Tab::make(__('В наличии'))->badge(StockUnit::query()->inStock()->count())
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', StockUnit::IN_STOCK)),
            'gone' => Tab::make(__('Нет в наличии'))->badge(StockUnit::query()->where('status', '!=', StockUnit::IN_STOCK)->count())
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', '!=', StockUnit::IN_STOCK)),
        ];
    }

    protected function rowOfUnit(StockUnit $unit): ?int
    {
        return $unit->id;
    }

    protected function tabOfUnit(StockUnit $unit): string
    {
        return $unit->status === StockUnit::IN_STOCK ? 'in_stock' : 'gone';
    }

    protected function getHeaderActions(): array
    {
        return [PurchaseAction::make(), StockUnitResource::downloadAction()];
    }
}
