<?php

namespace App\Filament\Resources\Sales\Pages;

use App\Filament\Resources\NumberedList as ListRecords;
use App\Filament\Resources\Sales\SaleResource;
use App\Filament\Schemas\SaleAction;
use App\Filament\Support\PutsBackOnSale;
use App\Models\Sale;
use App\Models\StockUnit;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListSales extends ListRecords
{
    use PutsBackOnSale;

    protected static string $resource = SaleResource::class;

    public function getSubheading(): ?string
    {
        return __('Каждая продажа: что ушло, кому, как оплачено и что заработано. Продажа, отмеченная кнопкой «Продана», уменьшением количества или в чате с ботом, появляется здесь сама — покупателя можно дописать.');
    }

    /**
     * All deals are what the page opens on; the ones nobody named a buyer of, and the ones that cannot say what they
     * earned because an item of theirs has no purchase price (decision of 2026-12-12), are what waits to be completed.
     */
    public function getTabs(): array
    {
        $unpriced = fn (): int => Sale::query()->withoutPurchase()->count();

        return [
            'all' => Tab::make(__('Все'))->badge(Sale::query()->count()),
            'unnamed' => Tab::make(__('Без покупателя'))->badge(Sale::query()->whereNull('buyer_name')->count())
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNull('buyer_name')),
            'unpriced' => Tab::make(__('Без закупки'))->badge($unpriced)->badgeColor(fn (): string => $unpriced() > 0 ? 'warning' : 'gray')
                ->modifyQueryUsing(fn (Builder $query) => $query->withoutPurchase()),
        ];
    }

    /** A sale is found by any of the units that went in it. */
    protected function rowOfUnit(StockUnit $unit): ?int
    {
        return $unit->sale_id;
    }

    protected function tabOfUnit(StockUnit $unit): string
    {
        return 'all';
    }

    /** «#12» is a sale here; a unit with that number is named with the sale it went in (decision of 2026-12-30). */
    protected function unitInstead(StockUnit $unit): ?string
    {
        return $unit->sale === null ? __('Единица :code не продана', ['code' => $unit->code])
            : __('Штука :code — в продаже :sale', ['code' => $unit->code, 'sale' => $unit->sale->code]);
    }

    protected function getHeaderActions(): array
    {
        return [SaleAction::make(), SaleResource::downloadAction()];
    }
}
