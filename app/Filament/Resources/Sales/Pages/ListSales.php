<?php

namespace App\Filament\Resources\Sales\Pages;

use App\Filament\Resources\Sales\SaleResource;
use App\Filament\Schemas\SaleAction;
use App\Models\Sale;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListSales extends ListRecords
{
    protected static string $resource = SaleResource::class;

    public function getSubheading(): ?string
    {
        return __('Каждая продажа: что ушло, кому, как оплачено и что заработано. Продажа, отмеченная кнопкой «Продана», уменьшением количества или в чате с ботом, появляется здесь сама — покупателя можно дописать.');
    }

    /** All deals are what the page opens on; the ones nobody named a buyer of are what waits to be completed. */
    public function getTabs(): array
    {
        return [
            'all' => Tab::make(__('Все'))->badge(Sale::query()->count()),
            'unnamed' => Tab::make(__('Без покупателя'))->badge(Sale::query()->whereNull('buyer_name')->count())
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNull('buyer_name')),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [SaleAction::make(), SaleResource::downloadAction()];
    }
}
